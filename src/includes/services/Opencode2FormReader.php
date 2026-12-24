<?php
declare(strict_types=1);

/**
 * <module_context>
 *     <name>Opencode2FormReader</name>
 *     <description>The question forms of one OpenCode 2 server (docs/specs/WEB_CHAT_QUESTIONS.md, "Backend: the interface of OpenCode 2").
 *     open() lists every open form of the folder, stateOf() reads one form, reply() and cancel() send the one answer or the one decline,
 *     and belongs() says whether the session of a form is this conversation, a sub-agent of it, or neither.</description>
 *     <dependencies>Opencode2ServerClient (the loopback calls with the login of the workspace).</dependencies>
 *     <constraints>Host side only. It sends no more than the one call that it is asked for and never repeats a call. WRITE_PROVEN is true:
 *     the answer and the decline were checked on the test server (check 1 of the spec). With false, the chat sends no answer. A
 *     reader remembers the sessions that it read for as long as it lives, so build one for each request.</constraints>
 * </module_context>
 */

namespace AICliAgents\Services;

final class Opencode2FormReader
{
    /** True: the answer and the decline were checked against OpenCode 2.6.7 on the test server (spec, check 1). */
    public const WRITE_PROVEN = true;
    /** How many parents of a session are followed. */
    public const MAX_LEVELS = 5;

    private const ID_RE = '/^[A-Za-z0-9_-]{1,80}$/D';

    /** @var array<string,?array<string,mixed>> the data of the sessions read in this request */
    private array $sessions = [];

    /**
     * Every open form of the folder of the server, in the order of the server. Null: no usable reply (no answer, another status than 200,
     * or a body that is not a list of forms).
     *
     * @param array{port:int,password:string} $server
     * @return ?list<array<string,mixed>>
     */
    public function open(array $server): ?array
    {
        $r = Opencode2ServerClient::get($server, '/api/form');
        if ($r === null || $r['status'] !== 200 || !is_array($r['json']) || !is_array($r['json']['data'] ?? null)) return null;
        $forms = [];
        foreach ($r['json']['data'] as $form) {
            if (is_array($form)) $forms[] = $form;
        }
        return $forms;
    }

    /**
     * The state of one form. `gone`: the server does not know it (404). `unknown`: no usable reply.
     *
     * @param array{port:int,password:string} $server
     * @return array{state:string}
     */
    public function stateOf(array $server, string $session, string $form): array
    {
        if (preg_match(self::ID_RE, $session) !== 1 || preg_match('/^frm_[A-Za-z0-9]{1,64}$/D', $form) !== 1) return ['state' => 'unknown'];
        $r = Opencode2ServerClient::get($server, self::formPath($session, $form));
        if ($r === null) return ['state' => 'unknown'];
        if ($r['status'] === 404) return ['state' => 'gone'];
        if ($r['status'] !== 200) return ['state' => 'unknown'];
        $status = $r['json']['data']['state']['status'] ?? null;
        return ['state' => in_array($status, ['pending', 'answered', 'cancelled'], true) ? (string)$status : 'unknown'];
    }

    /**
     * The one answer. The body is exactly {"answer": {...}}.
     *
     * @param array{port:int,password:string} $server
     * @param array<string,mixed> $answer
     * @return ?array{status:int,tag:string,message:string} null: no reply
     */
    public function reply(array $server, string $session, string $form, array $answer): ?array
    {
        $r = Opencode2ServerClient::post($server, self::formPath($session, $form) . '/reply', ['answer' => (object)$answer]);
        return self::result($r);
    }

    /**
     * Close the form without an answer. The text goes to the agent as the reason.
     *
     * @param array{port:int,password:string} $server
     * @return ?array{status:int,tag:string,message:string} null: no reply
     */
    public function cancel(array $server, string $session, string $form, string $message): ?array
    {
        $r = Opencode2ServerClient::delete($server, self::formPath($session, $form) . '?message=' . rawurlencode($message));
        return self::result($r);
    }

    /**
     * Does the session of a form belong to this conversation? `main`: it is the conversation. `sub`: it is a sub-agent of it, at most
     * MAX_LEVELS levels down. `no`: anything else, also a session of another folder or one with no parent field.
     *
     * @param array{port:int,password:string} $server
     * @return 'main'|'sub'|'no'
     */
    public function belongs(array $server, string $session, string $conversation, string $folder): string
    {
        $relation = $this->relation($server, $session, $conversation, $folder);
        return $relation === 'main' || $relation === 'sub' ? $relation : 'no';
    }

    /**
     * Like belongs(), but it tells apart a session that is surely elsewhere (`other`) from a session that cannot be read (`unknown`: the
     * server gave no data for it, or for a parent on the way up). A caller that must not miss a question treats `unknown` as `here`.
     *
     * @param array{port:int,password:string} $server
     * @return 'main'|'sub'|'other'|'unknown'
     */
    public function relation(array $server, string $session, string $conversation, string $folder): string
    {
        if (rtrim($folder, '/') === '' || $conversation === '' || preg_match(self::ID_RE, $session) !== 1) return 'unknown';
        $data = $this->session($server, $session);
        if ($data === null) return 'unknown';
        $dir = (string)($data['location']['directory'] ?? $data['directory'] ?? '');
        if ($dir === '' || !self::sameFolder($dir, $folder)) return 'other';
        if ($session === $conversation) return 'main';
        $current = $data;
        for ($level = 1; $level <= self::MAX_LEVELS; $level++) {
            $parent = self::parentOf($current);
            if ($parent === '') return 'other';
            if ($parent === $conversation) return 'sub';
            $current = $this->session($server, $parent);
            if ($current === null) return 'unknown';
        }
        return 'other';
    }

    /**
     * Are two folder names one folder? The saved path of a workspace can be /mnt/user/<share>/..., while the agent runs in the pool path
     * of a cache-only share. The plugin's own path helper gives the real place. A folder is never walked.
     */
    public static function sameFolder(string $a, string $b): bool
    {
        $a = rtrim($a, '/');
        $b = rtrim($b, '/');
        if ($a === '' || $b === '') return false;
        if ($a === $b) return true;
        try {
            $ra = rtrim(PoolPathService::resolvePoolPath($a) ?? $a, '/');
            $rb = rtrim(PoolPathService::resolvePoolPath($b) ?? $b, '/');
        } catch (\Throwable $e) {
            return false;
        }
        return $ra === $rb;
    }

    /** @return string the first text value of the parent field of a session, or '' */
    private static function parentOf(array $data): string
    {
        foreach (['parentID', 'parentId', 'parent_id'] as $name) {
            $v = $data[$name] ?? null;
            if (is_string($v) && preg_match(self::ID_RE, $v) === 1) return $v;
        }
        return '';
    }

    /**
     * @param array{port:int,password:string} $server
     * @return ?array<string,mixed>
     */
    private function session(array $server, string $id): ?array
    {
        if (array_key_exists($id, $this->sessions)) return $this->sessions[$id];
        $r = Opencode2ServerClient::get($server, '/api/session/' . rawurlencode($id));
        $data = ($r !== null && $r['status'] === 200 && is_array($r['json']['data'] ?? null)) ? $r['json']['data'] : null;
        return $this->sessions[$id] = $data;
    }

    private static function formPath(string $session, string $form): string
    {
        return '/api/session/' . rawurlencode($session) . '/form/' . rawurlencode($form);
    }

    /**
     * @param ?array{status:int,body:string,json:?array} $r
     * @return ?array{status:int,tag:string,message:string}
     */
    private static function result(?array $r): ?array
    {
        if ($r === null) return null;
        $json = is_array($r['json']) ? $r['json'] : [];
        return [
            'status' => (int)$r['status'],
            'tag' => is_string($json['_tag'] ?? null) ? $json['_tag'] : '',
            'message' => is_string($json['message'] ?? null) ? $json['message'] : '',
        ];
    }
}
