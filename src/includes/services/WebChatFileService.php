<?php
declare(strict_types=1);

/**
 * <module_context>
 *     <name>WebChatFileService</name>
 *     <description>The file server of the chat message box (docs/specs/WEB_CHAT_ADD_MENU.md, "How a file gets to the server"). A person adds a
 *     picture or a file to a chat message. The file goes in pieces to the folder chat-files of the workspace that the person has open, under a
 *     new name that no other file has. The service keeps a list of these files for each workspace (waiting, sent), checks every piece, tells the
 *     message queue which files belong to a message, builds the text block that names the files for the agent, reads that block back, and removes
 *     the files that the rules of the spec allow to go.</description>
 *     <dependencies>WorkspaceBindingService (the binding), UtilityHandler::saveFileChunk (the writer of the pieces), PictureTypeCheck (the real type
 *     of a picture), GuardPolicy and FeatureSwitches (the settings), AtomicWriteService (the list), SecretPaths (the state folder).</dependencies>
 *     <constraints>Person only: the actor must be human. Every action is bound to the open conversation. A file lands only in chat-files of the
 *     folder of the workspace, never through a link, never over an existing file, with a cleaned name. The browser never names a folder or a path.
 *     A file is removed only when the list, the folder and the file all pass the checks of deleteStored(). A folder is never removed. The list lock
 *     is non-blocking with a deadline. Tests inject every dependency, so no live workspace or folder is touched.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

use Closure;

final class WebChatFileService
{
    public const FOLDER = 'chat-files';
    public const MAX_FILES = 10;
    public const MAX_WAITING = 30;
    public const MAX_CHUNKS = 2000;
    public const MAX_NAME_CHARS = 255;
    public const CHUNK_BYTES = 1048576;
    /** A file that was added and never sent is removed after this time (seconds). */
    public const UNSENT_SECONDS = 86400;
    public const BLOCK_HEADER = 'Files from the person, for this message:';
    /** The list keeps this many sent files. An older row leaves the list; its file stays on the disk. */
    public const MAX_SENT_ROWS = 300;

    /** With days set, this many rows may stay in the short form. */
    private const MAX_SHORT_ROWS = 1500;
    private const LOCK_WAIT_SECONDS = 1.0;
    private const MAX_LIST_BYTES = 524288;
    private const MIN_FREE_BYTES = 1048576;
    private const STORED_RE = '/^\d{8}-\d{6}-[0-9a-f]{4}-[A-Za-z0-9._-]{1,80}$/D';

    public const WORDS_PERSON = 'Only a person can add files to a chat message.';
    public const WORDS_OFF = 'Adding files from chat is off for this workspace. A person can turn it on in Rights and protections.';
    public const WORDS_UPLOAD_OFF = 'Upload is turned off in Settings (Workspace tools).';
    public const WORDS_EMPTY = 'This file is empty. Choose another file.';
    public const WORDS_NOT_MOUNTED = 'The disk of this workspace is not available. Start the array, then try again.';
    public const WORDS_NOT_FOLDER = 'The folder chat-files of this workspace is not a normal folder. Rename it, then try again.';
    public const WORDS_UNKNOWN_ID = 'A file of this message is no longer on the server. Remove it and add it again.';
    public const WORDS_USED = 'This file is already in a message that you sent.';
    public const WORDS_TOO_MANY_WAITING = 'Too many files wait in this workspace. Send or remove some, then add this one again.';
    public const WORDS_BUSY = 'The list of chat files is busy. Try again.';
    public const WORDS_ORDER = 'Chunk received out of order. Restart the upload.';
    public const WORDS_REFRESH = 'This workspace is not ready. Refresh the chat.';
    public const WORDS_CHANGED = 'The conversation changed. Refresh the chat.';

    private WorkspaceBindingService $bindings;
    /** @var Closure():array<string,mixed> */
    private Closure $actorLookup;
    /** @var Closure(string):array{chatFiles:bool,upload:bool,keepDays:int} */
    private Closure $settingsLookup;
    /** @var Closure():int */
    private Closure $clock;
    /** @var Closure():string */
    private Closure $stateDirectory;
    /** @var Closure(string,string,string,string,int,int):array<string,mixed> */
    private Closure $writer;
    /** @var Closure():array{max_file_bytes:int,chunk_bytes:int} */
    private Closure $limitsLookup;
    /** @var Closure(string):string */
    private Closure $folderLookup;
    /** @var Closure():string the private folder for the parts of the uploads (outside every workspace) */
    private Closure $partDirectory;
    /** @var bool true when the folder for the parts is the one that the plugin chooses (disk, or RAM with a limit) */
    private bool $ownPartFolder;
    /** @var ?Closure():array{path:string,disk:bool} the choice of the folder for the parts (a test can set it) */
    private ?Closure $partChoice;

    public function __construct(
        ?WorkspaceBindingService $bindings = null,
        ?callable $actorLookup = null,
        ?callable $settingsLookup = null,
        ?callable $clock = null,
        ?callable $stateDirectory = null,
        ?callable $writer = null,
        ?callable $limitsLookup = null,
        ?callable $folderLookup = null,
        ?callable $partDirectory = null,
        ?callable $partFolderChoice = null
    ) {
        $this->partChoice = $partFolderChoice !== null ? Closure::fromCallable($partFolderChoice) : null;
        $this->bindings = $bindings ?? new WorkspaceBindingService();
        $this->actorLookup = $actorLookup !== null ? Closure::fromCallable($actorLookup) : static fn(): array => EventActor::current();
        $this->settingsLookup = $settingsLookup !== null ? Closure::fromCallable($settingsLookup) : static fn(string $ws): array => self::effectiveSettings($ws);
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : static fn(): int => time();
        $this->stateDirectory = $stateDirectory !== null ? Closure::fromCallable($stateDirectory) : static fn(): string => self::defaultStateDirectory();
        $this->ownPartFolder = $partDirectory === null;
        $this->partDirectory = $partDirectory !== null ? Closure::fromCallable($partDirectory) : static fn(): string => UploadChunkWriter::partFolder()['path'];
        $this->writer = $writer !== null ? Closure::fromCallable($writer) : function (string $dir, string $stored, string $b64, string $uploadId, int $index, int $total): array {
            $limit = (int)($this->limits()['max_file_bytes'] ?? 0);
            $folder = $this->partFolderChoice();
            return self::writeChunk($folder['path'], $dir, $stored, $b64, $uploadId, $index, $total, $limit, true, $folder['disk'] ? null : UploadChunkWriter::RAM_LIMIT);
        };
        $this->limitsLookup = $limitsLookup !== null ? Closure::fromCallable($limitsLookup) : static fn(): array => self::defaultLimits();
        $this->folderLookup = $folderLookup !== null ? Closure::fromCallable($folderLookup) : static function (string $ws): string {
            $record = SpawnService::findRecord($ws);
            return $record !== null ? (string)($record['path'] ?? '') : '';
        };
    }

    // ------------------------------------------------------------------ the three actions of the page

    /**
     * The files of this workspace that were added and not sent, the oldest first, with the limits for the page.
     *
     * @return array<string,mixed> ChatFilesReply, or {status:'error', message}
     */
    public function drafts(string $routeWorkspaceId, string $requestedWorkspaceId, string $conversationId, int $bindingRevision, int $runtimeEpoch): array
    {
        if (!$this->isPerson()) return self::error(self::WORDS_PERSON);
        $binding = $this->checkedBinding($routeWorkspaceId, $requestedWorkspaceId, $conversationId, $bindingRevision, $runtimeEpoch);
        if (isset($binding['error'])) return self::error((string)$binding['error']);
        $ws = (string)$binding['workspaceId'];
        $folder = self::folderOf($binding);
        $settings = $this->settings($ws);
        $reason = $this->offReason($settings);
        $limits = $this->limits();

        $files = [];
        if ($reason === '') {
            $now = ($this->clock)();
            $result = $this->mutate($ws, function (array &$rows) use ($now, $settings, $folder): array {
                $before = count($rows);
                $this->expire($rows, $now, (int)$settings['keepDays'], $folder);
                $out = [];
                foreach ($rows as $row) {
                    if (($row['state'] ?? '') === 'draft') $out[] = self::chatFile($row);
                }
                return ['status' => 'ok', 'files' => $out, '_save' => count($rows) !== $before];
            });
            if (($result['status'] ?? '') === 'ok') $files = (array)$result['files'];
        }
        return [
            'status' => 'ok',
            'allowed' => $reason === '',
            'reason' => $reason,
            'maxFiles' => self::MAX_FILES,
            'maxFileBytes' => $this->effectiveMaxFileBytes(),
            'chunkBytes' => $limits['chunk_bytes'],
            'drafts' => $files,
        ];
    }

    /**
     * One piece of one file. Piece 0 makes the list row and the stored name. The last piece finishes the file.
     *
     * @return array<string,mixed> {status:'ok', complete:false} | {status:'ok', complete:true, file:ChatFile} | {status:'error', message}
     */
    public function put(
        string $routeWorkspaceId,
        string $requestedWorkspaceId,
        string $conversationId,
        int $bindingRevision,
        int $runtimeEpoch,
        string $uploadId,
        string $name,
        int $chunkIndex,
        int $totalChunks,
        string $filedata
    ): array {
        if (!$this->isPerson()) return self::error(self::WORDS_PERSON);
        if (preg_match('/^[0-9a-f]{16}$/D', $uploadId) !== 1 || $totalChunks < 1 || $totalChunks > self::MAX_CHUNKS
            || $chunkIndex < 0 || $chunkIndex >= $totalChunks) {
            return self::error('The plugin could not read this upload. Add the file again.');
        }
        if (self::length($name) > self::MAX_NAME_CHARS) return self::error('This file name is too long. Rename the file, then try again.');
        $binding = $this->checkedBinding($routeWorkspaceId, $requestedWorkspaceId, $conversationId, $bindingRevision, $runtimeEpoch);
        if (isset($binding['error'])) return self::error((string)$binding['error']);
        $ws = (string)$binding['workspaceId'];
        $settings = $this->settings($ws);
        $reason = $this->offReason($settings);
        if ($reason !== '') return self::error($reason);
        $limits = $this->limits();

        // The piece: URL-safe base64, at most one chunk of raw bytes.
        if ($filedata === '') return self::error(self::WORDS_EMPTY);
        if (strlen($filedata) > intdiv($limits['chunk_bytes'] * 4, 3) + 16) return self::error('This piece is too large. Reload the page, then add the file again.');
        $b64 = \AICliAgents\Handlers\UtilityHandler::fromBase64Url($filedata);
        $raw = base64_decode($b64, true);
        if ($raw === false) return self::error('The server could not read this piece. Try again.');
        if ($raw === '') return self::error(self::WORDS_EMPTY);
        $length = strlen($raw);
        if ($length > $limits['chunk_bytes']) return self::error('This piece is too large. Reload the page, then add the file again.');
        unset($raw);

        $folder = self::folderOf($binding);
        $dir = $this->prepareFolder($folder, $chunkIndex === 0);
        if (isset($dir['error'])) return self::error((string)$dir['error']);
        $target = (string)$dir['dir'];
        $now = ($this->clock)();

        // Step 1, under the list lock: the row.
        $step = $this->mutate($ws, function (array &$rows) use ($uploadId, $name, $chunkIndex, $totalChunks, $folder, $now, $settings, $length, $limits): array {
            $this->expire($rows, $now, (int)$settings['keepDays'], $folder);
            $index = self::indexOfUpload($rows, $uploadId);
            // The reply of the last piece was lost and the page sends it again: the file is finished, so the answer is the same file.
            if ($index !== null && ($rows[$index]['state'] ?? '') === 'draft' && (int)($rows[$index]['total'] ?? 0) === $totalChunks
                && $chunkIndex === $totalChunks - 1 && ($rows[$index]['folder'] ?? '') === $folder
                && self::onDisk($folder, (string)$rows[$index]['stored'])) {
                return ['status' => 'ok', 'done' => true, 'file' => self::chatFile($rows[$index]), '_save' => true];
            }
            if ($chunkIndex === 0) {
                if ($index !== null) {
                    // The page starts this upload again: the old part goes.
                    $this->deleteParts($rows[$index], $folder);
                    array_splice($rows, $index, 1);
                }
                $waiting = 0;
                foreach ($rows as $row) if (($row['state'] ?? '') !== 'sent') $waiting++;
                if ($waiting >= self::MAX_WAITING) return ['status' => 'error', 'message' => self::WORDS_TOO_MANY_WAITING, '_save' => true];
                $stored = date('Ymd-His', $now) . '-' . substr($uploadId, 0, 4) . '-' . self::cleanName($name);
                $dest = $folder . '/' . self::FOLDER . '/' . $stored;
                if (@lstat($dest) !== false) {
                    return ['status' => 'error', 'message' => 'A file with this name is already in the folder chat-files. Add the file again.', '_save' => true];
                }
                $limit = $limits['max_file_bytes'];
                if ($limit > 0 && $length > $limit) return ['status' => 'error', 'message' => self::tooLarge($limit), '_save' => true];
                $row = [
                    'id' => bin2hex(random_bytes(16)),
                    'uploadId' => $uploadId,
                    'name' => self::displayName($name),
                    'stored' => $stored,
                    'folder' => $folder,
                    'size' => 0,
                    'picture' => false,
                    'width' => null,
                    'height' => null,
                    'state' => 'uploading',
                    'requestId' => '',
                    'createdAt' => $now,
                    'next' => 0,
                    'total' => $totalChunks,
                    'received' => 0,
                ];
                $rows[] = $row;
                return ['status' => 'ok', 'row' => $row, '_save' => true];
            }
            if ($index === null || ($rows[$index]['state'] ?? '') !== 'uploading' || (int)($rows[$index]['total'] ?? 0) !== $totalChunks
                || ($rows[$index]['folder'] ?? '') !== $folder) {
                return ['status' => 'error', 'message' => 'This upload is not known any more. Add the file again.'];
            }
            if ((int)($rows[$index]['next'] ?? 0) !== $chunkIndex) {
                $this->deleteParts($rows[$index], $folder);
                array_splice($rows, $index, 1);
                return ['status' => 'error', 'message' => self::WORDS_ORDER, '_save' => true];
            }
            $received = (int)($rows[$index]['received'] ?? 0) + $length;
            $limit = $limits['max_file_bytes'];
            if ($limit > 0 && $received > $limit) {
                $this->deleteParts($rows[$index], $folder);
                array_splice($rows, $index, 1);
                return ['status' => 'error', 'message' => self::tooLarge($limit), '_save' => true];
            }
            return ['status' => 'ok', 'row' => $rows[$index]];
        });
        if (($step['status'] ?? '') !== 'ok') return self::error((string)($step['message'] ?? self::WORDS_BUSY));
        if (!empty($step['done'])) return ['status' => 'ok', 'complete' => true, 'file' => $step['file']];
        /** @var array<string,mixed> $row */
        $row = $step['row'];

        // Step 2: the disk, then the piece itself. The last piece must not replace a file.
        $free = @disk_free_space($target);
        if ($free !== false && $free < $length + self::MIN_FREE_BYTES) {
            return $this->failPiece($ws, $row, $folder, $chunkIndex === 0, 'the disk is full');
        }
        if ($chunkIndex + 1 === $totalChunks && @lstat($target . '/' . $row['stored']) !== false) {
            $this->dropRow($ws, (string)$row['id'], $folder);
            return self::error('A file with this name is already in the folder chat-files. Add the file again.');
        }
        try {
            $written = ($this->writer)($target, (string)$row['stored'], $b64, $uploadId, $chunkIndex, $totalChunks);
        } catch (\Throwable $e) {
            $written = ['status' => 'error', 'message' => 'Failed to write chunk to disk'];
        }
        if (($written['status'] ?? '') !== 'ok') {
            return $this->mapWriterError($ws, $row, $folder, (string)($written['message'] ?? ''), $limits['max_file_bytes'], $target);
        }

        // Step 3, under the list lock: move on, or finish the file.
        if ($chunkIndex + 1 < $totalChunks) {
            $done = $this->mutate($ws, static function (array &$rows) use ($uploadId, $chunkIndex, $length): array {
                $index = self::indexOfUpload($rows, $uploadId);
                if ($index === null) return ['status' => 'error', 'message' => 'This upload is not known any more. Add the file again.'];
                $rows[$index]['next'] = $chunkIndex + 1;
                $rows[$index]['received'] = (int)($rows[$index]['received'] ?? 0) + $length;
                return ['status' => 'ok', '_save' => true];
            });
            if (($done['status'] ?? '') !== 'ok') return self::error((string)($done['message'] ?? self::WORDS_BUSY));
            return ['status' => 'ok', 'complete' => false];
        }
        return $this->finish($ws, $row, $folder, $target);
    }

    /**
     * Remove one file of this feature that was not sent. A file that is gone already is not an error. A sent file is refused.
     *
     * @return array<string,mixed>
     */
    public function remove(string $routeWorkspaceId, string $requestedWorkspaceId, string $conversationId, int $bindingRevision, int $runtimeEpoch, string $fileId): array
    {
        if (!$this->isPerson()) return self::error('Only a person can remove files from a chat message.');
        if (preg_match('/^[a-f0-9]{32}$/D', $fileId) !== 1) return self::error('This file could not be found. Refresh the chat.');
        $binding = $this->checkedBinding($routeWorkspaceId, $requestedWorkspaceId, $conversationId, $bindingRevision, $runtimeEpoch);
        if (isset($binding['error'])) return self::error((string)$binding['error']);
        $ws = (string)$binding['workspaceId'];
        $folder = self::folderOf($binding);
        $result = $this->mutate($ws, function (array &$rows) use ($fileId, $folder): array {
            foreach ($rows as $index => $row) {
                if (($row['id'] ?? '') !== $fileId) continue;
                if (($row['state'] ?? '') === 'sent') {
                    return ['status' => 'error', 'message' => 'This file was sent with a message. It stays in the folder chat-files.'];
                }
                $this->deleteStored($row, $folder);
                $this->deleteParts($row, $folder);
                array_splice($rows, $index, 1);
                return ['status' => 'ok', '_save' => true];
            }
            return ['status' => 'ok'];
        });
        if (($result['status'] ?? '') !== 'ok') return self::error((string)($result['message'] ?? self::WORDS_BUSY));
        return ['status' => 'ok'];
    }

    // ------------------------------------------------------------------ for the message queue

    /**
     * Tie the files to one message. All of them must be files of this workspace, in this folder, not sent by another message, and on the
     * disk. The same request id may claim again and gets the same files. Nothing changes when one file fails.
     *
     * @param list<string> $fileIds
     * @return array{ok:bool,files:list<array<string,mixed>>,message:string,fresh?:bool} `fresh`: this call made the claim (a repeat of the same request id does not)
     */
    public function claim(string $workspaceId, string $folder, array $fileIds, string $requestId): array
    {
        $fail = static fn(string $message): array => ['ok' => false, 'files' => [], 'message' => $message];
        $folder = rtrim($folder, '/');
        if ($folder === '' || count($fileIds) < 1 || count($fileIds) > self::MAX_FILES || count(array_unique($fileIds)) !== count($fileIds)) {
            return $fail('Add the files again, then send the message.');
        }
        foreach ($fileIds as $id) {
            if (!is_string($id) || preg_match('/^[a-f0-9]{32}$/D', $id) !== 1) return $fail('Add the files again, then send the message.');
        }
        $settings = $this->settings($workspaceId);
        $reason = $this->offReason($settings);
        if ($reason !== '') return $fail($reason);
        $now = ($this->clock)();
        $result = $this->mutate($workspaceId, function (array &$rows) use ($fileIds, $folder, $requestId, $now): array {
            $picked = [];
            foreach ($fileIds as $id) {
                $found = null;
                foreach ($rows as $index => $row) {
                    if (($row['id'] ?? '') === $id) { $found = $index; break; }
                }
                if ($found === null) return ['status' => 'error', 'message' => self::WORDS_UNKNOWN_ID];
                $row = $rows[$found];
                $state = (string)($row['state'] ?? '');
                $mine = $state === 'sent' && $requestId !== '' && ($row['requestId'] ?? '') === $requestId;
                if ($state !== 'draft' && !$mine) return ['status' => 'error', 'message' => $state === 'sent' ? self::WORDS_USED : self::WORDS_UNKNOWN_ID];
                if (($row['folder'] ?? '') !== $folder || !self::onDisk($folder, (string)$row['stored'])) {
                    return ['status' => 'error', 'message' => self::WORDS_UNKNOWN_ID];
                }
                $picked[] = $found;
            }
            $files = [];
            $fresh = false;
            foreach ($picked as $index) {
                if (($rows[$index]['state'] ?? '') === 'draft') {
                    $fresh = true;
                    $rows[$index]['state'] = 'sent';
                    $rows[$index]['requestId'] = $requestId;
                    $rows[$index]['sentAt'] = $now;
                }
                $files[] = self::sentFile($rows[$index]);
            }
            return ['status' => 'ok', 'files' => $files, 'fresh' => $fresh, '_save' => true];
        });
        if (($result['status'] ?? '') !== 'ok') return $fail((string)($result['message'] ?? self::WORDS_BUSY));
        return ['ok' => true, 'files' => array_values((array)$result['files']), 'message' => '', 'fresh' => !empty($result['fresh'])];
    }

    /** The queue refused the message: the files that this request claimed go back to waiting. */
    public function unclaim(string $workspaceId, string $requestId): void
    {
        if ($requestId === '') return;
        $result = $this->mutate($workspaceId, function (array &$rows) use ($requestId): array {
            $n = self::applyUnclaim($rows, $requestId);
            return ['status' => 'ok', '_save' => $n > 0];
        });
        if (($result['status'] ?? '') !== 'ok') $this->deferPending($workspaceId, 'unclaim', $requestId);
    }

    /** @param list<array<string,mixed>> $rows */
    private static function applyUnclaim(array &$rows, string $requestId): int
    {
        $n = 0;
        foreach ($rows as &$row) {
            if (($row['state'] ?? '') !== 'sent' || ($row['requestId'] ?? '') !== $requestId) continue;
            $row['state'] = 'draft';
            $row['requestId'] = '';
            unset($row['sentAt']);
            $n++;
        }
        unset($row);
        return $n;
    }

    /** Cancel of a message that did not go out: its files are removed. */
    public function release(string $workspaceId, string $requestId): void
    {
        if ($requestId === '') return;
        $folder = $this->currentFolder($workspaceId);
        $result = $this->mutate($workspaceId, function (array &$rows) use ($requestId, $folder): array {
            $n = $this->applyRelease($rows, $requestId, $folder);
            return ['status' => 'ok', '_save' => $n > 0];
        });
        if (($result['status'] ?? '') !== 'ok') $this->deferPending($workspaceId, 'release', $requestId);
    }

    /** @param list<array<string,mixed>> $rows */
    private function applyRelease(array &$rows, string $requestId, string $folder): int
    {
        $n = 0;
        foreach ($rows as $index => $row) {
            if (($row['state'] ?? '') !== 'sent' || ($row['requestId'] ?? '') !== $requestId) continue;
            if ($folder !== '') $this->deleteStored($row, $folder);
            unset($rows[$index]);
            $n++;
        }
        $rows = array_values($rows);
        return $n;
    }

    /**
     * The list was busy, so a cancel or a refusal could not change it. The wish is written to a small file of its own. The next change
     * of the list does it first, under the lock. The file holds one line for each wish: the action and the request id.
     */
    private function deferPending(string $ws, string $action, string $requestId): void
    {
        if (!self::validWorkspaceId($ws) || preg_match('/^[A-Za-z0-9_.:-]{1,80}$/D', $requestId) !== 1) return;
        try {
            $directory = rtrim((string)($this->stateDirectory)(), '/');
        } catch (\Throwable $e) {
            return;
        }
        if ($directory === '' || is_link($directory) || !is_dir($directory)) return;
        $file = $directory . '/' . $ws . '.pending';
        if (is_link($file)) return;
        $oldUmask = umask(0077);
        $h = @fopen($file, 'a');
        umask($oldUmask);
        if (!is_resource($h)) return;
        $deadline = microtime(true) + 0.5;
        while (!@flock($h, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) { fclose($h); return; }
            usleep(10000);
        }
        fwrite($h, $action . ' ' . $requestId . "\n");
        @flock($h, LOCK_UN);
        fclose($h);
    }

    /** The list could not be saved: the wishes of the work file go back to the file of the wishes. */
    private function returnPending(string $file, string $work): void
    {
        $pending = substr($file, 0, -5) . '.pending';
        if (is_link($pending) || is_link($work) || !is_file($work)) return;
        $lines = @file_get_contents($work);
        if (is_string($lines) && @file_put_contents($pending, $lines, FILE_APPEND) !== false) @unlink($work);
    }

    /** Do the wishes of deferPending(), inside the list lock. Returns true when a row changed. @param list<array<string,mixed>> $rows */
    private function applyPending(string $file, array &$rows, string $ws, string &$workFile = ''): bool
    {
        $pending = substr($file, 0, -5) . '.pending';
        $work = $pending . '.work';
        if (is_link($pending) || is_link($work)) return false;
        // A work file that an earlier call left behind (it stopped before it finished) is done first.
        if (is_file($work)) {
            if (is_file($pending)) {
                $more = @file_get_contents($pending);
                if (is_string($more) && @file_put_contents($work, $more, FILE_APPEND) !== false) @unlink($pending);
            }
        } elseif (!is_file($pending) || !@rename($pending, $work)) {
            return false;
        }
        $workFile = $work;
        $lines = @file($work, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $folder = $this->currentFolder($ws);
        $changed = false;
        foreach ($lines as $line) {
            if (preg_match('/^(unclaim|release) ([A-Za-z0-9_.:-]{1,80})$/D', $line, $m) !== 1) continue;
            $n = $m[1] === 'unclaim' ? self::applyUnclaim($rows, $m[2]) : $this->applyRelease($rows, $m[2], $folder);
            if ($n > 0) $changed = true;
        }
        return $changed;
    }

    /**
     * The name of the first file that is gone from the folder, or null when all are there.
     *
     * @param list<array<string,mixed>> $files SentFile rows
     */
    public function missing(string $folder, array $files): ?string
    {
        $folder = rtrim($folder, '/');
        foreach ($files as $file) {
            if (!is_array($file)) continue;
            if (!self::onDisk($folder, (string)($file['stored'] ?? ''))) {
                $name = trim((string)($file['name'] ?? ''));
                return $name !== '' ? $name : (string)($file['stored'] ?? 'a file');
            }
        }
        return null;
    }

    /**
     * The text block that names the files for the agent. The caller puts one empty line before it, when the message has words.
     *
     * @param list<array<string,mixed>> $files SentFile rows
     */
    public function block(string $folder, array $files): string
    {
        $folder = rtrim($folder, '/');
        $lines = [self::BLOCK_HEADER];
        foreach ($files as $file) {
            if (!is_array($file)) continue;
            $path = $folder . '/' . self::FOLDER . '/' . (string)($file['stored'] ?? '');
            $kind = !empty($file['picture']) ? '(picture)' : '(file, ' . self::sizeText((int)($file['size'] ?? 0)) . ')';
            $lines[] = '- ' . $path . ' ' . $kind;
        }
        return implode("\n", $lines);
    }

    /**
     * Read the block back from a message. Pure: no disk, no setting. It counts only at the very end, only in the exact form of block(), and
     * only for paths inside chat-files of this folder. Anything else gives null.
     *
     * @return array{text:string,files:list<array{path:string,stored:string,picture:bool}>}|null
     */
    public function parseBlock(string $text, string $folder): ?array
    {
        $folder = rtrim($folder, '/');
        if ($folder === '' || $folder[0] !== '/') return null;
        $text = rtrim($text, " \t\r\n");
        $needle = self::BLOCK_HEADER . "\n";
        $at = strrpos($text, $needle);
        if ($at === false) return null;
        if ($at !== 0 && substr($text, $at - 2, 2) !== "\n\n") return null;
        $words = $at === 0 ? '' : substr($text, 0, $at - 2);
        $lines = explode("\n", substr($text, $at + strlen($needle)));
        if (count($lines) < 1 || count($lines) > self::MAX_FILES) return null;
        $prefix = '- ' . $folder . '/' . self::FOLDER . '/';
        $files = [];
        foreach ($lines as $line) {
            if (!str_starts_with($line, $prefix)) return null;
            $rest = substr($line, strlen($prefix));
            if (preg_match('/^(\d{8}-\d{6}-[0-9a-f]{4}-[A-Za-z0-9._-]{1,80}) (\(picture\)|\(file, \d+\.\d (?:KB|MB)\))$/D', $rest, $m) !== 1) return null;
            $files[] = ['path' => $folder . '/' . self::FOLDER . '/' . $m[1], 'stored' => $m[1], 'picture' => $m[2] === '(picture)'];
        }
        return ['text' => $words, 'files' => $files];
    }

    /**
     * The clean-up for the workspaces that live: files that were never sent go after 24 hours, and sent files go after the number of days
     * of the setting. The lists of workspaces that are gone are removed by ChatStateSweep. No list of live workspaces: nothing goes.
     *
     * @param list<string> $liveIds
     * @return int how many files it removed
     */
    public function sweep(array $liveIds, int $now): int
    {
        $removed = 0;
        try {
            UploadChunkWriter::sweepParts((string)($this->partDirectory)(), $now);
            if ($this->ownPartFolder) UploadChunkWriter::sweepParts(rtrim(SecretPaths::stateRoot(), '/') . '/chat-file-parts', $now);
        } catch (\Throwable $e) {
            // The clean-up is best effort.
        }
        foreach ($liveIds as $ws) {
            if (!is_string($ws) || !self::validWorkspaceId($ws)) continue;
            try {
                $settings = $this->settings($ws);
                $folder = $this->currentFolder($ws);
                if ($folder === '') continue;
                $result = $this->mutate($ws, function (array &$rows) use ($now, $settings, $folder): array {
                    $before = count($rows);
                    $n = $this->expire($rows, $now, (int)$settings['keepDays'], $folder);
                    return ['status' => 'ok', 'removed' => $n, '_save' => count($rows) !== $before];
                });
                $removed += (int)($result['removed'] ?? 0);
            } catch (\Throwable $e) {
                // The clean-up is best effort.
            }
        }
        return $removed;
    }

    // ------------------------------------------------------------------ the writer of the pieces

    /**
     * Write one piece with the one shared writer (UploadChunkWriter). The parts grow in the private folder $partDir, outside every
     * workspace. The finished file is placed in $dir by a hard link or by a copy into a new exclusive file.
     *
     * @return array{status:string,message?:string,filename?:string,bytes?:int,complete?:bool}
     */
    public static function writeChunk(string $partDir, string $dir, string $stored, string $b64, string $uploadId, int $index, int $total, int $maxBytes = 0, bool $linkIntoPlace = true, ?int $partLimit = null): array
    {
        $real = \AICliAgents\Services\ValidationService::validatePath(rtrim($dir, '/'));
        if ($real === false) return ['status' => 'error', 'message' => 'Path validation failed: ' . $dir];
        if (preg_match(self::STORED_RE, $stored) !== 1) return ['status' => 'error', 'message' => 'Invalid filename'];
        if (!StorageMountService::isBackingMountAvailable($real)) return ['status' => 'error', 'message' => 'Target storage is not mounted'];
        return UploadChunkWriter::write($partDir, $dir, $stored, $b64, $uploadId, $index, $total, $maxBytes, $linkIntoPlace, $partLimit, false, false, dirname(rtrim($dir, '/')));
    }

    // ------------------------------------------------------------------ pure helpers

    /** A name that is one safe word of A-Z a-z 0-9 . _ - for every agent, at most 80 characters, the ending kept. */
    public static function cleanName(string $name): string
    {
        $name = str_replace("\0", '', $name);
        $clean = @preg_replace('/[^A-Za-z0-9._-]/u', '_', $name);
        if (!is_string($clean)) $clean = (string)preg_replace('/[^A-Za-z0-9._-]/', '_', $name);
        // The clean-up of the upload code removes an old name with ".part-" in it, so a name never holds it.
        $clean = (string)preg_replace('/\.part-/i', '_part-', $clean);
        $clean = (string)preg_replace('/\.{2,}/', '.', $clean);
        $clean = ltrim($clean, '.');
        if ($clean === '') return 'file';
        if (strlen($clean) > 80) {
            $dot = strrpos($clean, '.');
            $ending = ($dot !== false && strlen($clean) - $dot <= 12) ? substr($clean, $dot) : '';
            $clean = substr($clean, 0, 80 - strlen($ending)) . $ending;
            // The cut can leave a dot next to the dot of the ending.
            $clean = (string)preg_replace('/\.{2,}/', '.', $clean);
            $clean = ltrim($clean, '.');
            if ($clean === '') return 'file';
        }
        return $clean;
    }

    /** The size of a file in words: one decimal, KB or MB. */
    public static function sizeText(int $bytes): string
    {
        if ($bytes >= 1048576) return sprintf('%.1f MB', $bytes / 1048576);
        return sprintf('%.1f KB', $bytes / 1024);
    }

    /** The name that the person sees: the original name without control characters, at most 255 characters. */
    private static function displayName(string $name): string
    {
        $name = (string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', $name);
        $name = trim($name);
        if ($name === '') return 'file';
        return function_exists('mb_substr') ? mb_substr($name, 0, self::MAX_NAME_CHARS) : substr($name, 0, self::MAX_NAME_CHARS);
    }

    private static function length(string $text): int
    {
        return function_exists('mb_strlen') ? (int)mb_strlen($text) : strlen($text);
    }

    private static function tooLarge(int $limit): string
    {
        $mb = $limit >= 1048576 ? (string)(int)round($limit / 1048576) . ' MB' : (string)$limit . ' bytes';
        return 'This file is larger than the limit of ' . $mb . '. A person can change the limit in Settings.';
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private static function chatFile(array $row): array
    {
        return [
            'fileId' => (string)$row['id'],
            'name' => (string)$row['name'],
            'stored' => (string)$row['stored'],
            'size' => (int)($row['size'] ?? 0),
            'picture' => !empty($row['picture']),
            'width' => isset($row['width']) ? (int)$row['width'] : null,
            'height' => isset($row['height']) ? (int)$row['height'] : null,
        ];
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private static function sentFile(array $row): array
    {
        return [
            'fileId' => (string)$row['id'],
            'name' => (string)$row['name'],
            'stored' => (string)$row['stored'],
            'picture' => !empty($row['picture']),
            'size' => (int)($row['size'] ?? 0),
        ];
    }

    /** A regular file inside chat-files of the folder, no link, and the folder itself is no link. */
    private static function onDisk(string $folder, string $stored): bool
    {
        if (preg_match(self::STORED_RE, $stored) !== 1) return false;
        $dir = rtrim($folder, '/') . '/' . self::FOLDER;
        $d = @lstat($dir);
        if ($d === false || ((int)$d['mode'] & 0170000) !== 0040000) return false;
        $f = @lstat($dir . '/' . $stored);
        return $f !== false && ((int)$f['mode'] & 0170000) === 0100000;
    }

    /** @param list<array<string,mixed>> $rows */
    private static function indexOfUpload(array $rows, string $uploadId): ?int
    {
        foreach ($rows as $index => $row) {
            if (($row['uploadId'] ?? '') === $uploadId) return $index;
        }
        return null;
    }

    private static function validWorkspaceId(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $id) === 1;
    }

    /** @param array<string,mixed> $binding */
    private static function folderOf(array $binding): string
    {
        return rtrim((string)($binding['workspacePath'] ?? ''), '/');
    }

    /** @return array{status:string,message:string} */
    private static function error(string $message): array
    {
        return ['status' => 'error', 'message' => $message];
    }

    // ------------------------------------------------------------------ checks and settings

    private function isPerson(): bool
    {
        try {
            $actor = ($this->actorLookup)();
            return is_array($actor) && ($actor['type'] ?? '') === 'human';
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** @return array<string,mixed> the binding, or ['error' => sentence] */
    private function checkedBinding(string $route, string $requested, string $conversationId, int $revision, int $epoch): array
    {
        if ($conversationId === '' || $revision < 1 || $epoch < 1) return ['error' => self::WORDS_REFRESH];
        $binding = $this->bindings->read($route, $requested, $conversationId, $revision, $epoch, true);
        if (($binding['status'] ?? '') !== 'ok'
            || ($binding['state'] ?? '') !== 'bound'
            || (string)($binding['conversationId'] ?? '') !== $conversationId
            || ($binding['bindingRevision'] ?? null) !== $revision
            || ($binding['runtimeEpoch'] ?? null) !== $epoch) {
            return ['error' => self::WORDS_CHANGED];
        }
        $workspace = (string)($binding['workspaceId'] ?? '');
        $path = (string)($binding['workspacePath'] ?? '');
        if (!self::validWorkspaceId($workspace) || $path === '' || $path[0] !== '/') return ['error' => self::WORDS_REFRESH];
        return $binding;
    }

    /** @return array{chatFiles:bool,upload:bool,keepDays:int} */
    private function settings(string $ws): array
    {
        try {
            $s = ($this->settingsLookup)($ws);
        } catch (\Throwable $e) {
            $s = [];
        }
        $days = (int)($s['keepDays'] ?? 0);
        return [
            'chatFiles' => !empty($s['chatFiles']),
            'upload' => !empty($s['upload']),
            'keepDays' => in_array($days, [30, 90, 365], true) ? $days : 0,
        ];
    }

    /** @param array{chatFiles:bool,upload:bool,keepDays:int} $settings */
    private function offReason(array $settings): string
    {
        if (!$settings['chatFiles']) return self::WORDS_OFF;
        if (!$settings['upload']) return self::WORDS_UPLOAD_OFF;
        return '';
    }

    /** @return array{path:string,disk:bool} where the parts of an upload go now */
    private function partFolderChoice(): array
    {
        if ($this->partChoice !== null) return ($this->partChoice)();
        return $this->ownPartFolder ? UploadChunkWriter::partFolder() : ['path' => (string)($this->partDirectory)(), 'disk' => true];
    }

    /** The most bytes of one file that the server takes now: the setting, and the small RAM folder when the parts have no disk folder. 0 = no limit. */
    private function effectiveMaxFileBytes(): int
    {
        $max = $this->limits()['max_file_bytes'];
        try {
            $choice = $this->partFolderChoice();
        } catch (\Throwable $e) {
            return $max;
        }
        if (!empty($choice['disk'])) return $max;
        return $max > 0 ? min($max, UploadChunkWriter::RAM_LIMIT) : UploadChunkWriter::RAM_LIMIT;
    }

    /** @return array{max_file_bytes:int,chunk_bytes:int} */
    private function limits(): array
    {
        try {
            $l = ($this->limitsLookup)();
        } catch (\Throwable $e) {
            $l = [];
        }
        $max = (int)($l['max_file_bytes'] ?? 0);
        $chunk = (int)($l['chunk_bytes'] ?? self::CHUNK_BYTES);
        if ($chunk < 65536) $chunk = 65536;
        return ['max_file_bytes' => max(0, $max), 'chunk_bytes' => min(self::CHUNK_BYTES, $chunk)];
    }

    private function currentFolder(string $ws): string
    {
        try {
            return rtrim((string)($this->folderLookup)($ws), '/');
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** @return array{chatFiles:bool,upload:bool,keepDays:int} */
    private static function effectiveSettings(string $ws): array
    {
        try {
            $config = ConfigService::getConfig();
            $record = SpawnService::findRecord($ws) ?? ['id' => $ws];
            $effective = GuardPolicy::effectiveForLaunch($record, $config);
            $days = (int)($config['chat_files_keep_days'] ?? 0);
            return [
                'chatFiles' => !empty($effective['chatFiles']),
                'upload' => FeatureSwitches::enabled('upload', $config),
                'keepDays' => in_array($days, [30, 90, 365], true) ? $days : 0,
            ];
        } catch (\Throwable $e) {
            return ['chatFiles' => false, 'upload' => false, 'keepDays' => 0];
        }
    }

    /** @return array{max_file_bytes:int,chunk_bytes:int} */
    private static function defaultLimits(): array
    {
        $l = \AICliAgents\Handlers\UtilityHandler::getUploadLimits();
        return ['max_file_bytes' => (int)($l['max_file_bytes'] ?? 0), 'chunk_bytes' => (int)($l['chunk_bytes'] ?? self::CHUNK_BYTES)];
    }

    private static function defaultStateDirectory(): string
    {
        $root = rtrim(SecretPaths::stateRoot(), '/');
        return $root === '' ? '' : $root . '/chat-files';
    }

    // ------------------------------------------------------------------ the folder and the file

    /**
     * The folder chat-files of the workspace. It is made only on the first piece. A link or a file with that name is refused. When the
     * plugin makes the folder, it also writes .gitignore (one line, *), so the files do not go into a commit by accident.
     *
     * @return array{dir:string}|array{error:string}
     */
    private function prepareFolder(string $folder, bool $mayCreate): array
    {
        if (!is_dir($folder)) return ['error' => self::WORDS_NOT_MOUNTED];
        $dir = $folder . '/' . self::FOLDER;
        $s = @lstat($dir);
        if ($s !== false) {
            if (((int)$s['mode'] & 0170000) !== 0040000) return ['error' => self::WORDS_NOT_FOLDER];
            return ['dir' => $dir];
        }
        if (!$mayCreate) return ['error' => 'The folder chat-files is gone. Add the file again.'];
        error_clear_last();
        $made = @mkdir($dir, 0755);
        if (!$made && !is_dir($dir)) {
            $cause = is_writable($folder) ? 'the disk is full or the folder is read only' : 'the folder of the workspace cannot be written';
            return ['error' => self::saveFailed($cause)];
        }
        $again = @lstat($dir);
        if ($again === false || ((int)$again['mode'] & 0170000) !== 0040000) return ['error' => self::WORDS_NOT_FOLDER];
        @chmod($dir, 0755);
        self::matchOwner($dir, $folder);
        // Only the plugin that made the folder writes .gitignore. A folder that was there before is not changed.
        if ($made) {
            $ignore = $dir . '/.gitignore';
            // Exclusive create: a name that is taken, or a link, is never opened.
            $h = @fopen($ignore, 'xb');
            if (is_resource($h)) {
                fwrite($h, "*\n");
                fclose($h);
                self::matchOwner($ignore, $folder);
            }
        }
        return ['dir' => $dir];
    }

    private static function saveFailed(string $cause): string
    {
        return 'The server could not save the file: ' . $cause . '. Free some space or check the folder, then try again.';
    }

    /** The file and the folder get the owner and group of the workspace folder. Only root can do it. */
    private static function matchOwner(string $path, string $like): void
    {
        UploadChunkWriter::matchOwner($path, $like);
    }

    /**
     * Remove the stored file of one row when every check holds: the folder is the folder of this workspace, the name has the form that the
     * plugin makes, chat-files is a real folder, the entry is a normal file and no link, and its real path is directly inside. A folder is
     * never removed.
     *
     * @param array<string,mixed> $row
     */
    private function deleteStored(array $row, string $currentFolder): bool
    {
        $folder = rtrim($currentFolder, '/');
        $stored = (string)($row['stored'] ?? '');
        if ($folder === '' || ($row['folder'] ?? '') !== $folder || preg_match(self::STORED_RE, $stored) !== 1) return false;
        return self::unlinkInside($folder, $stored);
    }

    /** The part file of an upload that did not finish, with the same checks. @param array<string,mixed> $row */
    private function deleteParts(array $row, string $currentFolder): void
    {
        $folder = rtrim($currentFolder, '/');
        $stored = (string)($row['stored'] ?? '');
        $uploadId = (string)($row['uploadId'] ?? '');
        if (preg_match('/^[0-9a-f]{16}$/D', $uploadId) === 1) {
            try {
                $parts = rtrim((string)($this->partDirectory)(), '/');
            } catch (\Throwable $e) {
                $parts = '';
            }
            if ($parts !== '' && !is_link($parts)) {
                @unlink($parts . '/' . $uploadId . '.part');
                @unlink($parts . '/' . $uploadId . '.idx');
            }
        }
        if ($folder === '' || ($row['folder'] ?? '') !== $folder || preg_match(self::STORED_RE, $stored) !== 1
            || preg_match('/^[0-9a-f]{16}$/D', $uploadId) !== 1) return;
        self::unlinkInside($folder, $stored . '.part-' . $uploadId);
        self::unlinkInside($folder, $stored . '.part-' . $uploadId . '.idx');
    }

    private static function unlinkInside(string $folder, string $leaf): bool
    {
        $dir = $folder . '/' . self::FOLDER;
        $d = @lstat($dir);
        if ($d === false || ((int)$d['mode'] & 0170000) !== 0040000) return false;
        $path = $dir . '/' . $leaf;
        $f = @lstat($path);
        if ($f === false) return true;
        if (((int)$f['mode'] & 0170000) !== 0100000) return false;
        $realDir = realpath($dir);
        $realFile = realpath($path);
        if ($realDir === false || $realFile === false || dirname($realFile) !== $realDir) return false;
        return @unlink($path);
    }

    // ------------------------------------------------------------------ the end of a file

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function finish(string $ws, array $row, string $folder, string $target): array
    {
        $path = $target . '/' . $row['stored'];
        $s = @lstat($path);
        if ($s === false || ((int)$s['mode'] & 0170000) !== 0100000) {
            $this->dropRow($ws, (string)$row['id'], $folder);
            return self::error(self::saveFailed('the file is not on the disk'));
        }
        $size = (int)$s['size'];
        if ($size === 0) {
            self::unlinkInside($folder, (string)$row['stored']);
            $this->dropRow($ws, (string)$row['id'], $folder);
            return self::error(self::WORDS_EMPTY);
        }
        $limit = $this->limits()['max_file_bytes'];
        if ($limit > 0 && $size > $limit) {
            self::unlinkInside($folder, (string)$row['stored']);
            $this->dropRow($ws, (string)$row['id'], $folder);
            return self::error(self::tooLarge($limit));
        }
        $head = '';
        $h = @fopen($path, 'rb');
        if (is_resource($h)) {
            $read = fread($h, PictureTypeCheck::HEAD_BYTES);
            fclose($h);
            $head = is_string($read) ? $read : '';
        }
        $kind = PictureTypeCheck::inspect($head);
        $picture = $kind !== null && $size <= PictureTypeCheck::MAX_BYTES && PictureTypeCheck::sizeAllowed($kind['width'], $kind['height']);
        // The writer set the mode and the owner before the file came into place. No call here follows a name that an agent can change.
        $done = $this->mutate($ws, static function (array &$rows) use ($row, $size, $picture, $kind): array {
            $index = self::indexOfUpload($rows, (string)$row['uploadId']);
            if ($index === null) return ['status' => 'error', 'orphan' => true, 'message' => 'This upload is not known any more. Add the file again.'];
            $rows[$index]['state'] = 'draft';
            $rows[$index]['size'] = $size;
            $rows[$index]['picture'] = $picture;
            $rows[$index]['width'] = $picture ? $kind['width'] : null;
            $rows[$index]['height'] = $picture ? $kind['height'] : null;
            $rows[$index]['next'] = (int)($rows[$index]['total'] ?? 1);
            $rows[$index]['received'] = $size;
            return ['status' => 'ok', 'file' => self::chatFile($rows[$index]), '_save' => true];
        });
        if (($done['status'] ?? '') !== 'ok') {
            // The row went while the last piece was written (a removal): the finished file has no row, so it goes too.
            if (!empty($done['orphan'])) self::unlinkInside($folder, (string)$row['stored']);
            return self::error((string)($done['message'] ?? self::WORDS_BUSY));
        }
        return ['status' => 'ok', 'complete' => true, 'file' => $done['file']];
    }

    /** A row that cannot go on: remove it, and its parts. */
    private function dropRow(string $ws, string $id, string $folder): void
    {
        $this->mutate($ws, function (array &$rows) use ($id, $folder): array {
            foreach ($rows as $index => $row) {
                if (($row['id'] ?? '') !== $id) continue;
                $this->deleteParts($row, $folder);
                array_splice($rows, $index, 1);
                return ['status' => 'ok', '_save' => true];
            }
            return ['status' => 'ok'];
        });
    }

    /** @param array<string,mixed> $row @return array{status:string,message:string} */
    private function failPiece(string $ws, array $row, string $folder, bool $first, string $cause): array
    {
        if ($first) $this->dropRow($ws, (string)$row['id'], $folder);
        return self::error(self::saveFailed($cause));
    }

    /**
     * The words of the writer (the upload code of the terminal) become the words of this feature.
     *
     * @param array<string,mixed> $row
     * @return array{status:string,message:string}
     */
    private function mapWriterError(string $ws, array $row, string $folder, string $message, int $limit, string $target): array
    {
        $lower = strtolower($message);
        if (str_contains($lower, 'out of order') || str_contains($lower, 'invalid chunk index')) {
            $this->dropRow($ws, (string)$row['id'], $folder);
            return self::error(self::WORDS_ORDER);
        }
        if (str_contains($lower, 'larger than the configured limit')) {
            $this->dropRow($ws, (string)$row['id'], $folder);
            return self::error(self::tooLarge($limit));
        }
        if ($message === UploadChunkWriter::ramWords() || $message === UploadChunkWriter::WORDS_NO_SPACE) {
            // The writer says why in plain words. The person gets them as they are.
            $this->dropRow($ws, (string)$row['id'], $folder);
            return self::error($message);
        }
        if (str_contains($lower, 'not mounted')) {
            $this->dropRow($ws, (string)$row['id'], $folder);
            return self::error(self::WORDS_NOT_MOUNTED);
        }
        $free = @disk_free_space($target);
        $full = ($free !== false && $free < self::MIN_FREE_BYTES) || str_contains($lower, 'write chunk');
        $cause = $full ? 'the disk is full or cannot be written' : 'the folder cannot be written';
        // A failed piece leaves the part in an unknown state. The page starts the file again.
        $this->dropRow($ws, (string)$row['id'], $folder);
        return self::error(self::saveFailed($cause));
    }

    // ------------------------------------------------------------------ the list

    /**
     * Expire rows. Files that were never sent go after 24 hours. Sent files go after the days of the setting (0 = never). A row whose folder
     * is not the folder of this workspace is dropped, and its file stays. Returns how many files were removed from the disk.
     *
     * @param list<array<string,mixed>> $rows
     */
    private function expire(array &$rows, int $now, int $keepDays, string $currentFolder): int
    {
        if ($currentFolder === '') return 0;
        $removed = 0;
        $kept = [];
        foreach ($rows as $row) {
            $state = (string)($row['state'] ?? '');
            $age = $now - (int)($row['createdAt'] ?? $now);
            $due = false;
            if ($state !== 'sent') {
                $due = $age >= self::UNSENT_SECONDS;
            } elseif ($keepDays > 0) {
                $sentAt = (int)($row['sentAt'] ?? $row['createdAt'] ?? $now);
                $due = $now - $sentAt >= $keepDays * 86400;
            }
            if (!$due) { $kept[] = $row; continue; }
            if (($row['folder'] ?? '') === $currentFolder) {
                if ($state !== 'sent') $this->deleteParts($row, $currentFolder);
                if ($this->deleteStored($row, $currentFolder)) $removed++;
            }
        }
        $rows = $kept;
        // The days come first. Then the list is cut. With Never, an older row leaves the list and its file stays. With days set, the row
        // stays in a short form (it holds no more than the file needs), so its file still goes on time.
        self::capSentRows($rows, self::MAX_SENT_ROWS, $keepDays > 0);
        return $removed;
    }

    /**
     * Change the list of one workspace under its private, bounded lock. The callback gets the rows and answers with a result that holds
     * `_save` when the rows changed. A `message` with status error is passed on; the rows are still saved when `_save` is set.
     *
     * @param callable(list<array<string,mixed>>&):array<string,mixed> $change
     * @return array<string,mixed>
     */
    private function mutate(string $ws, callable $change): array
    {
        if (!self::validWorkspaceId($ws)) return self::error('This workspace is not available.');
        try {
            $directory = rtrim((string)($this->stateDirectory)(), '/');
        } catch (\Throwable $e) {
            $directory = '';
        }
        if ($directory === '' || is_link($directory)) return self::error('The plugin could not save the list of files. Try again.');
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) return self::error('The plugin could not save the list of files. Try again.');
        @chmod($directory, 0700);
        $file = $directory . '/' . $ws . '.json';
        $lockPath = $directory . '/' . $ws . '.lock';
        if (is_link($file) || is_link($lockPath)) return self::error('The plugin could not save the list of files. Try again.');

        $oldUmask = umask(0077);
        $lock = @fopen($lockPath, 'c');
        umask($oldUmask);
        if (!is_resource($lock)) return self::error('The plugin could not save the list of files. Try again.');
        @chmod($lockPath, 0600);
        $deadline = microtime(true) + self::LOCK_WAIT_SECONDS;
        while (!@flock($lock, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                fclose($lock);
                return self::error(self::WORDS_BUSY);
            }
            usleep(10000);
        }
        try {
            $rows = self::readRows($file);
            $work = '';
            $wishes = $this->applyPending($file, $rows, $ws, $work);
            $result = $change($rows);
            $saved = true;
            if (!empty($result['_save']) || $wishes) $saved = $this->writeRows($file, $rows);
            // The wishes are removed only when the list is saved. Otherwise they go back to wait for the next change.
            if ($work !== '') {
                if ($saved) @unlink($work); else $this->returnPending($file, $work);
            }
            if (!$saved) return self::error('The plugin could not save the list of files. Try again.');
            unset($result['_save']);
            return $result;
        } catch (\Throwable $e) {
            if (isset($work) && $work !== '') $this->returnPending($file, $work);
            return self::error('The plugin could not save the list of files. Try again.');
        } finally {
            @flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** #1573: the path of a picture that a person added to a message of this workspace, or null. Read only, with no lock: a list is written as a whole. */
    public function sentPicture(string $ws, string $fileId, string $folder): ?string
    {
        if (!self::validWorkspaceId($ws) || preg_match('/^[a-f0-9]{32}$/D', $fileId) !== 1) return null;
        try {
            $directory = rtrim((string)($this->stateDirectory)(), '/');
        } catch (\Throwable $e) {
            return null;
        }
        if ($directory === '' || is_link($directory)) return null;
        $folder = rtrim($folder, '/');
        foreach (self::readRows($directory . '/' . $ws . '.json') as $row) {
            if ($row['id'] !== $fileId || empty($row['picture']) || rtrim((string)$row['folder'], '/') !== $folder || $row['state'] === 'uploading') continue;
            return self::onDisk($folder, $row['stored']) ? $folder . '/' . self::FOLDER . '/' . $row['stored'] : null;
        }
        return null;
    }

    /** @return list<array<string,mixed>> */
    private static function readRows(string $file): array
    {
        if (is_link($file) || !is_file($file) || (int)@filesize($file) > self::MAX_LIST_BYTES) return [];
        $json = @file_get_contents($file);
        $data = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($data) || !is_array($data['files'] ?? null)) return [];
        $rows = [];
        foreach ($data['files'] as $row) {
            if (!is_array($row)) continue;
            if (!is_string($row['id'] ?? null) || preg_match('/^[a-f0-9]{32}$/D', $row['id']) !== 1) continue;
            if (!is_string($row['uploadId'] ?? null) || preg_match('/^[0-9a-f]{16}$/D', $row['uploadId']) !== 1) continue;
            if (!is_string($row['stored'] ?? null) || preg_match(self::STORED_RE, $row['stored']) !== 1) continue;
            if (!is_string($row['name'] ?? null) || !is_string($row['folder'] ?? null)) continue;
            if (!in_array($row['state'] ?? null, ['uploading', 'draft', 'sent'], true)) continue;
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * A sent file needs its row only for a short time (a repeat of the same message gets the same files). Only the newest rows stay in the
     * list. With days set, an older row stays in a short form, so its file goes on time. With Never, an older row leaves the list and its
     * file stays on the disk. Files that wait are never cut here.
     *
     * @param list<array<string,mixed>> $rows
     */
    private static function capSentRows(array &$rows, int $keep = self::MAX_SENT_ROWS, bool $short = false): int
    {
        $sent = [];
        foreach ($rows as $i => $row) {
            if (($row['state'] ?? '') === 'sent') $sent[$i] = (int)($row['sentAt'] ?? $row['createdAt'] ?? 0);
        }
        $extra = count($sent) - $keep;
        if ($extra <= 0) return 0;
        asort($sent, SORT_NUMERIC);
        $drop = array_slice(array_keys($sent), 0, $extra);
        foreach ($drop as $i) {
            if ($short && !empty($rows[$i]['short'])) continue;
            if ($short && self::shortRowCount($rows) < self::MAX_SHORT_ROWS) {
                $row = $rows[$i];
                $rows[$i] = [
                    'id' => $row['id'], 'uploadId' => $row['uploadId'], 'name' => 'file', 'stored' => $row['stored'], 'folder' => $row['folder'],
                    'state' => 'sent', 'createdAt' => $row['createdAt'] ?? 0, 'sentAt' => $row['sentAt'] ?? $row['createdAt'] ?? 0, 'short' => true,
                ];
                continue;
            }
            unset($rows[$i]);
        }
        $rows = array_values($rows);
        return $extra;
    }

    /** @param array<int,array<string,mixed>> $rows */
    private static function shortRowCount(array $rows): int
    {
        $n = 0;
        foreach ($rows as $row) {
            if (!empty($row['short'])) $n++;
        }
        return $n;
    }

    /** @param list<array<string,mixed>> $rows */
    private function writeRows(string $file, array $rows): bool
    {
        $json = json_encode(['format' => 1, 'files' => array_values($rows)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        // A list that is too large drops its oldest sent rows, so it never stops the next upload.
        $keep = self::MAX_SENT_ROWS;
        while (is_string($json) && strlen($json) > self::MAX_LIST_BYTES && $keep > 0) {
            $keep = intdiv($keep, 2);
            self::capSentRows($rows, $keep);
            $json = json_encode(['format' => 1, 'files' => array_values($rows)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        if (!is_string($json) || strlen($json) > self::MAX_LIST_BYTES) return false;
        return AtomicWriteService::write($file, $json, 0600);
    }
}
