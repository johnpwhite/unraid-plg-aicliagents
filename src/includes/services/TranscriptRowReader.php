<?php
declare(strict_types=1);

namespace AICliAgents\Services;

/**
 * Reads one row of a JSON-lines transcript in pieces, with bounded memory (#1437).
 *
 * A pasted picture is a text value of hundreds of KiB inside the row. The reader never keeps such a value:
 * LongValueSkipper replaces each very long text value by a marker object while the row passes through, and the
 * reader decodes only the small JSON that is left. Real text has its own limit ($keepLimit). The skipped data has a
 * separate budget ($skipBudget), so one broken or huge row cannot use unbounded time. The reader keeps no state
 * between calls.
 */
final class TranscriptRowReader
{
    public const PIECE_BYTES = 65536;
    private const JSON_DEPTH = 64;

    /**
     * Read the row that starts at the position of the handle.
     *
     * Status:
     * - `eof`: nothing to read. The position is unchanged.
     * - `partial`: the file ends before the line end (the row is half written). The position is back at the start.
     * - `row`: a whole row. `row` is the decoded array, or null when the JSON is broken. The position is after the line end.
     * - `long`: the real text of the row is over $keepLimit, or the row is nested too deep to decode.
     *   `complete` tells whether the line end was reached. When it was not, the position is where the reading
     *   stopped and the caller skips on to the line end later.
     * - `budget`: the skip budget ran out before the line end. The position is where the reading stopped.
     *
     * @param resource $handle
     * @return array{status:string,row:?array<string,mixed>,consumed:int,kept:int,skipped:int,complete:bool}
     */
    public static function read($handle, int $keepLimit, int $skipBudget): array
    {
        $start = ftell($handle);
        if (!is_int($start)) return self::result('eof', null, 0, 0, 0, false);
        $skipper = new LongValueSkipper($keepLimit);
        $consumed = 0;

        while (true) {
            $chunk = fread($handle, self::PIECE_BYTES);
            if ($chunk === false || $chunk === '') {
                if ($consumed === 0) return self::result('eof', null, 0, 0, 0, false);
                if ($skipper->overflowed()) return self::result('long', null, $consumed, 0, $skipper->skipped(), false);
                @fseek($handle, $start);
                return self::result('partial', null, $consumed, $skipper->kept(), $skipper->skipped(), false);
            }
            $newline = strpos($chunk, "\n");
            $complete = $newline !== false;
            $consumed += $complete ? $newline + 1 : strlen($chunk);
            $skipper->feed($complete ? substr($chunk, 0, $newline) : $chunk);
            unset($chunk);

            if ($complete) {
                @fseek($handle, $start + $consumed);
                if ($skipper->overflowed()) return self::result('long', null, $consumed, 0, $skipper->skipped(), true);
                $row = json_decode($skipper->finish(), true, self::JSON_DEPTH);
                // A row nested too deep is not shown as nothing: it gets the notice of a row that is too long.
                if ($row === null && json_last_error() === JSON_ERROR_DEPTH) {
                    return self::result('long', null, $consumed, $skipper->kept(), $skipper->skipped(), true);
                }
                return self::result('row', is_array($row) ? $row : null, $consumed, $skipper->kept(), $skipper->skipped(), true);
            }
            if ($skipper->skipped() > $skipBudget) {
                // The piece is read whole, so the position is at its end: the caller goes on from here.
                return self::result('budget', null, $consumed, $skipper->kept(), $skipper->skipped(), false);
            }
        }
    }

    /**
     * Skip to the end of the current line without keeping anything. Returns whether the line end was reached and
     * how many bytes were passed. Stops when $budget bytes were passed (then the position is where it stopped).
     *
     * @param resource $handle
     * @return array{complete:bool,consumed:int}
     */
    public static function skipLine($handle, int $budget): array
    {
        $start = ftell($handle);
        if (!is_int($start)) return ['complete' => false, 'consumed' => 0];
        $consumed = 0;
        while ($consumed < $budget) {
            $chunk = fread($handle, self::PIECE_BYTES);
            if ($chunk === false || $chunk === '') break;
            $newline = strpos($chunk, "\n");
            if ($newline !== false) {
                $consumed += $newline + 1;
                @fseek($handle, $start + $consumed);
                return ['complete' => true, 'consumed' => $consumed];
            }
            $consumed += strlen($chunk);
        }
        return ['complete' => false, 'consumed' => $consumed];
    }

    /** @return array{status:string,row:?array<string,mixed>,consumed:int,kept:int,skipped:int,complete:bool} */
    private static function result(string $status, ?array $row, int $consumed, int $kept, int $skipped, bool $complete): array
    {
        return ['status' => $status, 'row' => $row, 'consumed' => $consumed, 'kept' => $kept, 'skipped' => $skipped, 'complete' => $complete];
    }
}
