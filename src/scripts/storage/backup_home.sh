#!/bin/bash
source "$(dirname "${BASH_SOURCE[0]}")/resolve_paths.sh" || { echo 'resolve_paths.sh missing' >&2; exit 1; }
# shellcheck source=sqlite_copy.sh
source "$(dirname "${BASH_SOURCE[0]}")/sqlite_copy.sh" || { echo 'sqlite_copy.sh missing' >&2; exit 1; }
# backup_home.sh — HOME_BACKUP.md: the step functions behind the supervisor's
# `backup` op (aicli-supervisor.sh:_op_backup_home). SOURCED by
# aicli-supervisor.sh, so it shares that process's SUP_LOCK_FD, lifecycle_log,
# home_mount/home_persist_path (resolve_paths.sh) and job_ledger_* helpers
# (queue_helpers.sh) without re-deriving any of them. Also safe to source
# standalone (a bash unit test) — it self-sources both files when they were
# not already loaded.
#
# Entry point: _backup_home_execute <user> <reason> <job_id>
# Runs inside a background subshell spawned by _op_backup_home; every failure
# path ends with `exit 1` (ends the subshell cleanly — never the supervisor),
# success ends with `exit 0`. The exit code becomes the job's ledger exit via
# _wait_op_child + _job_finalize.
#
# What it does NOT do: the R2 pre-flight (target resolves, free space, entity
# not halted) — that runs once, synchronously, in
# StorageHandler::backupHome() BEFORE the job is even enqueued. This script
# re-checks only that the target is STILL there (a UD device could vanish
# between enqueue and the tick actually running).

SUPERVISOR_DIR="${SUPERVISOR_DIR:-${MOUNT_ROOT}/supervisor}"
STORAGE_DIR="${STORAGE_DIR:-/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/storage}"
AICLI_PLUGIN_ENTRY="${AICLI_PLUGIN_ENTRY:-/usr/local/emhttp/plugins/unraid-aicliagents/src/includes/AICliAgentsManager.php}"
EVENT_APPEND_PHP="${EVENT_APPEND_PHP:-/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/event-append.php}"

# Standalone-test safety net: when this file is sourced on its own (a bash
# unit test), pull in the path resolver + queue helpers it needs. Sourced by
# the real supervisor, both are already loaded — this is then a no-op.
if ! declare -f home_mount >/dev/null 2>&1; then
    _bk_resolve="$(dirname "${BASH_SOURCE[0]}")/resolve_paths.sh"
    # shellcheck disable=SC1090
    [ -f "$_bk_resolve" ] && source "$_bk_resolve" 2>/dev/null || true
    unset _bk_resolve
fi
if ! declare -f job_ledger_set_phase >/dev/null 2>&1; then
    _bk_qh="$(dirname "${BASH_SOURCE[0]}")/../supervisor/queue_helpers.sh"
    # shellcheck disable=SC1090
    [ -f "$_bk_qh" ] && source "$_bk_qh" 2>/dev/null || true
    unset _bk_qh
fi
if ! declare -f _backup_target_check >/dev/null 2>&1; then
    # #749: the network-place checks (mounted, write probe). One file, also used by the PHP pre-flight.
    _bk_rt="$(dirname "${BASH_SOURCE[0]}")/remote_target.sh"
    [ -f "$_bk_rt" ] || _bk_rt="$STORAGE_DIR/remote_target.sh"
    # shellcheck disable=SC1090
    [ -f "$_bk_rt" ] && source "$_bk_rt" 2>/dev/null || true
    unset _bk_rt
fi
if ! declare -f _backup_target_check >/dev/null 2>&1; then
    # The checks file is missing: refuse a network place (fail closed), pass a local one.
    _backup_target_check() {
        RT_REASON=""
        case "${1:-}" in
            /mnt/remotes/*) RT_REASON="The backup place ${1} is on a network share, and the plugin cannot check the share."; return 1 ;;
        esac
        return 0
    }
    _backup_target_mounted() { case "${1:-}" in /mnt/remotes/*) return 1 ;; esac; return 0; }
fi
if ! declare -f lifecycle_log >/dev/null 2>&1; then
    lifecycle_log() { true; }
fi
if ! declare -f log_info >/dev/null 2>&1; then
    log_info()  { printf '%s [INFO ] [backup_home] %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*" >&2; }
    log_warn()  { printf '%s [WARN ] [backup_home] %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*" >&2; }
    log_error() { printf '%s [ERROR] [backup_home] %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*" >&2; }
fi

# ---------------------------------------------------------------------------
# Options sidecar (StorageHandler::backupHome writes it; SupervisorService
# owns the path shape — mirrored here so a unit test can point SUPERVISOR_DIR
# at a tmpdir and this still finds it).
# ---------------------------------------------------------------------------

_backup_options_path() {
    printf '%s/backup-opts/%s.json' "$SUPERVISOR_DIR" "${1:-}"
}

# _backup_delete_options <job_id> — best-effort cleanup once the job is terminal.
_backup_delete_options() {
    rm -f "$(_backup_options_path "${1:-}")" 2>/dev/null || true
}

# _backup_load_options <job_id> — reads the sidecar via
# SupervisorService::readBackupOptions() (the single PHP source of truth for
# its shape) and fills the globals BK_TARGET, BK_QUIESCE, BK_KEEP, BK_NUDGE
# (each a scalar) and BK_EXCLUDES (an array). Returns 1 when the sidecar is
# missing/corrupt or has no target.
_backup_load_options() {
    local job_id="${1:-}"
    BK_TARGET=""; BK_QUIESCE="cold"; BK_KEEP=5; BK_NUDGE="0"; BK_EXCLUDES=()
    [ -n "$job_id" ] || return 1
    command -v php >/dev/null 2>&1 || return 1
    local out
    out="$(AICLI_BK_JOB="$job_id" AICLI_PLUGIN_ENTRY="$AICLI_PLUGIN_ENTRY" php -d display_errors=0 -r '
        $_SERVER["DOCUMENT_ROOT"] = "/usr/local/emhttp";
        require_once (string)getenv("AICLI_PLUGIN_ENTRY");
        $jobId = (string)getenv("AICLI_BK_JOB");
        $opts = \AICliAgents\Services\SupervisorService::readBackupOptions($jobId);
        if (empty($opts)) { exit(1); }
        echo ($opts["target"] ?? "") . "\t" . ($opts["quiesce"] ?? "cold") . "\t"
            . (int)($opts["keep"] ?? 5) . "\t" . (!empty($opts["nudge_working"]) ? "1" : "0") . "\n";
        foreach ((array)($opts["excludes"] ?? []) as $e) {
            if (is_string($e) && $e !== "") echo $e . "\n";
        }
    ' 2>/dev/null)"
    local rc=$?
    [ "$rc" -eq 0 ] && [ -n "$out" ] || return 1

    local first_line
    first_line="$(printf '%s\n' "$out" | head -1)"
    IFS=$'\t' read -r BK_TARGET BK_QUIESCE BK_KEEP BK_NUDGE <<< "$first_line"
    case "$BK_QUIESCE" in cold|warm) : ;; *) BK_QUIESCE="cold" ;; esac
    case "$BK_KEEP" in ''|*[!0-9]*) BK_KEEP=5 ;; esac
    [ "$BK_KEEP" -ge 1 ] || BK_KEEP=1

    local line
    while IFS= read -r line; do
        [ -n "$line" ] && BK_EXCLUDES+=("$line")
    done < <(printf '%s\n' "$out" | tail -n +2)

    [ -n "$BK_TARGET" ]
}

# ---------------------------------------------------------------------------
# Hosting mode — the bash mirror of StoragePathResolver::homeHostingMode().
# ---------------------------------------------------------------------------

# _backup_hosting_mode <user> -> "layers" | "direct"
_backup_hosting_mode() {
    local id="${1:-}" persist
    persist="$(home_persist_path "$id" 2>/dev/null)"
    # #580 (F4): exact matcher (detect_backend.sh) — a prefix glob let "bob" see the
    # layers of "bob_smith" and pick the wrong hosting mode.
    if [ -n "$persist" ] && declare -f _entity_has_layers >/dev/null 2>&1; then
        [ "$(_entity_has_layers "$persist" home "$id")" = "1" ] && { printf 'layers'; return 0; }
        printf 'direct'; return 0
    fi
    if [ -n "$persist" ] && compgen -G "${persist}/home_${id}_*.sqsh" > /dev/null 2>&1; then
        printf 'layers'
    else
        printf 'direct'
    fi
}

# ---------------------------------------------------------------------------
# Close / relaunch — PHP bridges into UpgradeRelaunchService. $user travels
# via env, NEVER spliced into the php -r script body (SECURITY, matches
# _close_home_for_consolidate / _relaunch_home_sessions above).
# ---------------------------------------------------------------------------

# _backup_close_home <user> -> the closed-set JSON array (echoed), "[]" on
# any failure or when php is unavailable. Never aborts the caller.
_backup_close_home() {
    local user="${1:-}"
    case "$user" in ''|*[!A-Za-z0-9._-]*) printf '[]'; return 0 ;; esac
    case "$user" in *..*) printf '[]'; return 0 ;; esac
    command -v php >/dev/null 2>&1 || { printf '[]'; return 0; }
    AICLI_BK_CLOSE_USER="$user" AICLI_PLUGIN_ENTRY="$AICLI_PLUGIN_ENTRY" php -d display_errors=0 -r '
        $_SERVER["DOCUMENT_ROOT"] = "/usr/local/emhttp";
        require_once (string)getenv("AICLI_PLUGIN_ENTRY");
        $u = (string)getenv("AICLI_BK_CLOSE_USER");
        if (method_exists("\AICliAgents\Services\UpgradeRelaunchService", "closeHomeSet")) {
            $closed = \AICliAgents\Services\UpgradeRelaunchService::closeHomeSet($u);
            echo json_encode(is_array($closed) ? $closed : []);
        } else {
            echo "[]";
        }
    ' 2>/dev/null || printf '[]'
}

# _backup_relaunch_home <user> <nudge:0|1> [origin] — relaunch the closed set,
# resumed, and (when nudge=1) send one Continue nudge to every entry the close
# phase recorded working:true, once its pane accepts input. Drops SUP_LOCK_FD
# first (see _relaunch_home_sessions) — relaunchHomeSet spawns long-lived
# ttyd+tmux. [origin] defaults to "backup_relaunch" (HOME_BACKUP.md); passed
# through to relaunchHomeSet()'s `started` event tag so the drawer's
# stopped->started handler skips it (see TerminalService's continuedBy map).
# HOME_RESTORE.md's _restore_relaunch_home is a thin wrapper over this same
# function with origin "restore_relaunch" — the close/relaunch mechanics are
# identical, only the tag differs.
_backup_relaunch_home() {
    local user="${1:-}" nudge="${2:-0}" origin="${3:-backup_relaunch}"
    case "$user" in ''|*[!A-Za-z0-9._-]*) return 0 ;; esac
    case "$user" in *..*) return 0 ;; esac
    command -v php >/dev/null 2>&1 || return 0
    ( [ -n "${SUP_LOCK_FD:-}" ] && exec {SUP_LOCK_FD}>&- 2>/dev/null
      AICLI_BK_RELAUNCH_USER="$user" AICLI_BK_NUDGE="$nudge" AICLI_BK_ORIGIN="$origin" AICLI_PLUGIN_ENTRY="$AICLI_PLUGIN_ENTRY" \
      php -d display_errors=0 -r '
        $_SERVER["DOCUMENT_ROOT"] = "/usr/local/emhttp";
        require_once (string)getenv("AICLI_PLUGIN_ENTRY");
        $u = (string)getenv("AICLI_BK_RELAUNCH_USER");
        $nudgeOn = getenv("AICLI_BK_NUDGE") === "1";
        $origin = (string)getenv("AICLI_BK_ORIGIN");
        if ($origin === "") { $origin = "backup_relaunch"; }
        if (method_exists("\AICliAgents\Services\UpgradeRelaunchService", "relaunchHomeSet")) {
            $nudger = null; $ready = null;
            if ($nudgeOn && class_exists("\AICliAgents\Services\TmuxService")) {
                $nudger = ["\AICliAgents\Services\WorkspaceOverrides", "restartContinueNudge"];
                $ready  = ["\AICliAgents\Services\TmuxService", "paneAcceptsInput"];
            }
            \AICliAgents\Services\UpgradeRelaunchService::relaunchHomeSet(
                $u, null, null, null, null, $nudger, $ready, null, $origin
            );
        }
    ' ) 2>/dev/null || true
    declare -f _publish_storage_status >/dev/null 2>&1 && _publish_storage_status
}

# _backup_bake_home <user> — bake the home's ZRAM upper into a durable .sqsh
# layer (R5, layer-stack homes only). A separate function (not inlined into
# the orchestrator) so a unit test can stub it instead of running the real
# storagectl.sh against fixture layers. Returns storagectl's exit status.
_backup_bake_home() {
    local user="${1:-}"
    local persist; persist="$(home_persist_path "$user" 2>/dev/null)"
    local out rc
    out="$(bash "${STORAGE_DIR}/storagectl.sh" bake --type home --id "$user" --persist "$persist" 2>/dev/null)"
    rc=$?
    # Any non-zero exit fails the backup. An exit 2 is never "saved enough" for a
    # backup: bake_lock_held / sqlite_backup_deferred wrote no layer (#357).
    [ "$rc" -eq 0 ] || return "$rc"
    case "$out" in *bake_skipped_concurrent*) : ;; *) return 0 ;; esac
    # #357: another bake of this home was running, so this one skipped. That
    # bake saves the changes, but the copy must start only after it lands. Wait
    # for the entity lock with a non-blocking poll and a deadline (never a
    # blocking flock); if it stays held, fail the backup rather than copy a
    # layer set that is still changing.
    _backup_wait_entity_lock "$user" "${AICLI_BACKUP_BAKE_WAIT_S:-600}"
}

# _backup_wait_entity_lock <user> <wait_s> — 0 as soon as nobody holds the
# home's storage lock, 2 if it is still held after <wait_s> seconds.
_backup_wait_entity_lock() {
    local user="${1:-}" wait_s="${2:-600}" lock deadline
    case "$wait_s" in ''|*[!0-9]*) wait_s=600 ;; esac
    lock="${AICLI_LOCK_DIR:-/var/run}/aicli-bake-home-${user//[^a-zA-Z0-9_-]/_}.lock"
    [ -e "$lock" ] || return 0
    deadline=$((SECONDS + wait_s))
    while ! ( exec 7>"$lock"; flock -n 7 ) 2>/dev/null; do
        [ "$SECONDS" -lt "$deadline" ] || return 2
        sleep 1
    done
    return 0
}

# ---------------------------------------------------------------------------
# Ledger — durable storage.backup.started|finished|failed events, via the
# existing generic CLI tee (event-append.php) rather than a bespoke bridge.
# ---------------------------------------------------------------------------

# _backup_ledger <kind> <user> <summary> [data_json]
# _backup_write_last_record <user> <kind> <summary> <data_json> — durable per-user
# record of the last run (finished or failed) at
# ${PLUGIN_BASE}/backup-last-<user>.json, so the
# Settings card and Health know the outcome and the target even when the run
# used a target override or the setting changed afterwards. Atomic (tmp + mv).
_backup_write_last_record() {
    # "${4:-{}}" is NOT a default of {}: bash ends the expansion at the first
    # "}", so a given payload got a stray "}" and json_decode dropped it
    # (HOME_BACKUP.md 2026-09-29: every record had "data": []).
    local user="${1:-}" kind="${2:-}" summary="${3:-}" data_json="${4-}"
    [ -n "$data_json" ] || data_json='{}'
    [ -n "$user" ] || return 0
    command -v php >/dev/null 2>&1 || return 0
    local dir="${AICLI_BACKUP_LAST_DIR:-${PLUGIN_BASE}}" tmp
    [ -d "$dir" ] || return 0
    tmp="$dir/.backup-last-$user.$$.tmp"
    if AICLI_BK_REC_USER="$user" AICLI_BK_REC_KIND="$kind" AICLI_BK_REC_SUMMARY="$summary" \
       AICLI_BK_REC_DATA="$data_json" AICLI_BK_REC_TARGET="${BK_TARGET:-}" AICLI_BK_REC_WARM="${warm:-0}" \
       php -d display_errors=0 -r '
        $data = json_decode((string)getenv("AICLI_BK_REC_DATA"), true);
        $rec = [
            "user"    => (string)getenv("AICLI_BK_REC_USER"),
            "ok"      => getenv("AICLI_BK_REC_KIND") === "storage.backup.finished",
            "at"      => gmdate("Y-m-d\TH:i:s\Z"),
            "target"  => (string)getenv("AICLI_BK_REC_TARGET"),
            "warm"    => getenv("AICLI_BK_REC_WARM") === "1",
            "summary" => (string)getenv("AICLI_BK_REC_SUMMARY"),
            "data"    => is_array($data) ? $data : [],
        ];
        echo json_encode($rec, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    ' > "$tmp" 2>/dev/null; then
        mv -f "$tmp" "$dir/backup-last-$user.json" 2>/dev/null || rm -f "$tmp"
    else
        rm -f "$tmp" 2>/dev/null
    fi
}
_backup_ledger() {
    local kind="${1:-}" user="${2:-}" summary="${3:-}" data_json="${4-}"
    [ -n "$data_json" ] || data_json='{}'
    case "$kind" in
        storage.backup.finished|storage.backup.failed) _backup_write_last_record "$user" "$kind" "$summary" "$data_json" ;;
    esac
    command -v php >/dev/null 2>&1 || return 0
    [ -f "$EVENT_APPEND_PHP" ] || return 0
    php -d display_errors=0 "$EVENT_APPEND_PHP" \
        --kind="$kind" \
        --subject="$(printf '{"user":"%s"}' "$user")" \
        --summary="$summary" \
        --data="$data_json" >/dev/null 2>&1 || true
}

# ---------------------------------------------------------------------------
# Snapshot layout: <target>/aicli-home-backup/<user>/<UTC ts>/{tree/,backup.json}
# plus a `latest` symlink. Retention keeps the newest N, oldest first removed,
# never the one `latest` points to (which is always the newest anyway).
# ---------------------------------------------------------------------------

_backup_base_dir() { printf '%s/aicli-home-backup/%s' "${1:-}" "${2:-}"; }

# _backup_new_snapshot_dir <target> <user> -> a fresh UTC-timestamped path.
# The name has one-second resolution. When a snapshot of that second already
# exists (a safety snapshot minted right after the backup it restores, or two
# backups in one second), wait for the next second so the new snapshot never
# lands on top of an existing one.
_backup_new_snapshot_dir() {
    local base ts n=0
    base="$(_backup_base_dir "${1:-}" "${2:-}")"
    while :; do
        ts="$(date -u +%Y%m%dT%H%M%SZ)"
        [ -e "$base/$ts" ] && [ "$n" -lt 5 ] || break
        n=$((n + 1)); sleep 1
    done
    printf '%s/%s' "$base" "$ts"
}

# _backup_latest_snapshot_dir <target> <user> -> the `latest` symlink's
# resolved absolute path, or "" when there is no previous snapshot.
_backup_latest_snapshot_dir() {
    local link; link="$(_backup_base_dir "${1:-}" "${2:-}")/latest"
    [ -e "$link" ] || { printf ''; return 0; }
    if [ -L "$link" ]; then
        readlink -f "$link" 2>/dev/null
    else
        printf '%s' "$link"
    fi
}

# _backup_write_excludes_file <out_file> <pattern>...
_backup_write_excludes_file() {
    local out_file="${1:-}"; shift || true
    : > "$out_file"
    local p
    for p in "$@"; do
        printf '%s\n' "$p" >> "$out_file"
    done
}

# _backup_rsync_copy <src_home> <tree_dst> <prev_snapshot_dir_or_empty> <exclude_file> [strict|warm]
# Sets BK_RSYNC_FILES / BK_RSYNC_BYTES from rsync --stats, BK_RSYNC_RC to
# rsync's exit status and BK_RSYNC_ERR to the last error line. Returns rsync's
# exit status (0 = ok). In warm mode exit 24 ("some source files vanished")
# returns 0: a running session deletes files while the copy runs, and the
# warm verify that follows checks the copy (#1137).
_backup_rsync_copy() {
    local src="${1:-}" dst="${2:-}" prev="${3:-}" exclude_file="${4:-}" mode="${5:-strict}"
    BK_RSYNC_FILES=0; BK_RSYNC_BYTES=0; BK_RSYNC_RC=0; BK_RSYNC_ERR=""
    mkdir -p "$dst" 2>/dev/null || return 1

    local link_dest_arg=()
    if [ -n "$prev" ] && [ -d "${prev}/tree" ]; then
        link_dest_arg=(--link-dest="${prev}/tree")
    fi

    local out rc
    out="$(ionice -c3 nice -n19 rsync -a --numeric-ids --delete --stats \
        --exclude-from="$exclude_file" "${link_dest_arg[@]}" \
        "${src%/}/" "${dst%/}/" 2>&1)"
    rc=$?

    # file_count is the size of the snapshot tree (every regular file rsync
    # lists), not the number it had to transfer: with --link-dest a second run
    # transfers a handful of files while the tree still holds every file.
    local files bytes transferred
    files="$(printf '%s\n' "$out" | grep -oP 'Number of files:\s*[0-9,]+\s*\(reg:\s*\K[0-9,]+' | tr -d ',' | head -1)"
    transferred="$(printf '%s\n' "$out" | grep -oP 'Number of (regular )?files transferred:\s*\K[0-9,]+' | tr -d ',' | head -1)"
    [ -n "$files" ] || files="$transferred"
    BK_RSYNC_TRANSFERRED="${transferred:-0}"
    bytes="$(printf '%s\n' "$out" | grep -oP 'Total (transferred )?file size:\s*\K[0-9,]+' | tr -d ',' | head -1)"
    [ -n "$files" ] && BK_RSYNC_FILES="$files"
    [ -n "$bytes" ] && BK_RSYNC_BYTES="$bytes"

    BK_RSYNC_RC=$rc
    if [ "$rc" -ne 0 ]; then
        # The last rsync error line, for the debug log: the supervisor sends
        # stderr to /dev/null, so the tail below alone was lost (#1137).
        BK_RSYNC_ERR="$(printf '%s\n' "$out" | grep -E '^rsync( error)?:|vanished|failed' | tail -n 1 | cut -c1-300)"
        # Bash-native tail (no external `tail` dependency/dialect to worry about).
        printf '%s\n' "${out: -2000}" >&2
        if [ "$rc" -eq 24 ] && [ "$mode" = "warm" ]; then
            return 0
        fi
    fi
    return "$rc"
}

# _backup_verify <src_home> <tree_dst> <exclude_file> [mode:strict|warm] [copy_start_epoch]
#
# A second, --checksum --delete dry-run pass compares the home with the copy.
# HOME_BACKUP.md "2026-09-29 — warm backups always failed at Verifying":
#
# - strict (cold mode, and the restore's safety snapshot): the home is
#   quiesced, so the pass must report ZERO differences.
# - warm: the sessions keep running, so files written after the copy began
#   always differ. A difference is a LIVE CHANGE (not a copy error) when the
#   home's entry changed at or after <copy_start_epoch>: its mtime or ctime,
#   a new entry under a directory that is itself new since then, a gone file
#   (it vanished from the home between the scan and the stat), or — for an
#   entry the copy holds and the home no longer has — the nearest remaining
#   parent folder changed since then. Every other difference is a copy error.
#
# Sets BK_VERIFY_MODE, BK_VERIFY_RC (rsync's exit), BK_VERIFY_LIVE_COUNT,
# BK_VERIFY_BAD_COUNT, BK_VERIFY_LIVE_PATHS (every live-change path, relative
# to the home), BK_VERIFY_BAD_LINES (the first 20 "<itemize code> <path>"
# lines of copy errors). Returns 0 = verified, 1 = differs, 2 = the pass
# itself could not run (rsync failed).
BK_VERIFY_SAMPLE_MAX=20
BK_VERIFY_MODE="strict"; BK_VERIFY_RC=0; BK_VERIFY_LIVE_COUNT=0; BK_VERIFY_BAD_COUNT=0
BK_VERIFY_LIVE_PATHS=(); BK_VERIFY_BAD_LINES=(); BK_SQLITE_OK=(); BK_SQLITE_LIVE=()
_backup_verify() {
    local src="${1:-}" dst="${2:-}" exclude_file="${3:-}" mode="${4:-strict}" start="${5:-0}"
    case "$mode" in warm) : ;; *) mode="strict" ;; esac
    case "$start" in ''|*[!0-9]*) start=0 ;; esac
    BK_VERIFY_MODE="$mode"; BK_VERIFY_RC=0
    BK_VERIFY_LIVE_COUNT=0; BK_VERIFY_BAD_COUNT=0
    BK_VERIFY_LIVE_PATHS=(); BK_VERIFY_BAD_LINES=()

    local out rc
    # --out-format '%i %n' (not the default '%i %n%L'): a symbolic link line
    # must not carry " -> target" after its name.
    out="$(rsync -a --dry-run --checksum --delete --itemize-changes --out-format='%i %n' \
        --exclude-from="$exclude_file" "${src%/}/" "${dst%/}/" 2>/dev/null)"
    rc=$?
    BK_VERIFY_RC=$rc
    # rsync exit 24 = "some source files vanished": normal for a live home.
    # Any other non-zero exit means the pass did not see the whole home, so
    # an empty list proves nothing.
    if [ "$rc" -ne 0 ] && ! { [ "$rc" -eq 24 ] && [ "$mode" = "warm" ]; }; then
        return 2
    fi

    local -a codes=() paths=()
    local line
    while IFS= read -r line; do
        [ -n "$line" ] || continue
        [ "${#line}" -gt 12 ] || continue
        codes+=("${line:0:11}")
        paths+=("${line:12}")
    done <<< "$out"
    [ "${#codes[@]}" -gt 0 ] || return 0

    local i
    if [ "$mode" = "strict" ]; then
        BK_VERIFY_BAD_COUNT="${#codes[@]}"
        for (( i = 0; i < ${#codes[@]} && i < BK_VERIFY_SAMPLE_MAX; i++ )); do
            BK_VERIFY_BAD_LINES+=("${codes[$i]} ${paths[$i]}")
        done
        return 1
    fi

    # Warm: one batched stat of each listed path and each of its parent
    # folders (never one process per file). "%Y %Z %n" = mtime ctime name.
    local -A times=() want=()
    local p d
    for p in "${paths[@]}"; do
        p="${p%/}"; [ -n "$p" ] || p="."
        want["$p"]=1
        d="$p"
        while [ "$d" != "." ]; do
            case "$d" in */*) d="${d%/*}" ;; *) d="." ;; esac
            want["$d"]=1
        done
    done
    local rec m c n
    while IFS= read -r -d '' rec; do
        m="${rec%% *}"; rec="${rec#* }"
        c="${rec%% *}"; n="${rec#* }"
        times["$n"]="$m $c"
    done < <(cd "${src%/}/" 2>/dev/null && printf '%s\0' "${!want[@]}" \
                | xargs -0 -r stat --printf '%Y %Z %n\0' -- 2>/dev/null)

    # _bv_changed <rel> -> 0 when the home's entry changed at/after start.
    _bv_changed() {
        local t="${times[$1]:-}"
        [ -n "$t" ] || return 1
        [ "${t%% *}" -ge "$start" ] || [ "${t##* }" -ge "$start" ]
    }

    local code live new_dirs="" anc
    for (( i = 0; i < ${#codes[@]}; i++ )); do
        code="${codes[$i]}"; p="${paths[$i]%/}"; [ -n "$p" ] || p="."
        live=0
        if [ "${code:0:9}" = "*deleting" ]; then
            # In the copy, not in the home: the nearest folder the home
            # still has must have changed since the copy began.
            anc="$p"
            while [ "$anc" != "." ]; do
                case "$anc" in */*) anc="${anc%/*}" ;; *) anc="." ;; esac
                [ -n "${times[$anc]:-}" ] && break
            done
            _bv_changed "$anc" && live=1
        elif [ -z "${times[$p]:-}" ]; then
            # Listed by the pass, gone at the stat: it changed while we looked.
            live=1
        elif _bv_changed "$p"; then
            live=1
        elif [ "${code:2:9}" = "+++++++++" ] && [ -n "$new_dirs" ]; then
            # A new entry inside a folder that is itself new since the copy
            # began (a folder moved into place keeps its files' old ctime).
            case "$new_dirs" in *$'\n'"${p%/*}"$'\n'*) live=1 ;; esac
            if [ "$live" -eq 0 ]; then
                anc="$p"
                while [ "$anc" != "." ]; do
                    case "$anc" in */*) anc="${anc%/*}" ;; *) anc="." ;; esac
                    case "$new_dirs" in *$'\n'"$anc"$'\n'*) live=1; break ;; esac
                done
            fi
        fi
        if [ "$live" -eq 1 ]; then
            BK_VERIFY_LIVE_COUNT=$((BK_VERIFY_LIVE_COUNT + 1))
            BK_VERIFY_LIVE_PATHS+=("$p")
            [ "${code:1:1}" = "d" ] && [ "${code:2:9}" = "+++++++++" ] && new_dirs="${new_dirs:-$'\n'}${p}"$'\n'
        else
            BK_VERIFY_BAD_COUNT=$((BK_VERIFY_BAD_COUNT + 1))
            [ "${#BK_VERIFY_BAD_LINES[@]}" -lt "$BK_VERIFY_SAMPLE_MAX" ] && BK_VERIFY_BAD_LINES+=("$code ${paths[$i]}")
        fi
    done
    unset -f _bv_changed
    [ "$BK_VERIFY_BAD_COUNT" -eq 0 ]
}

# _backup_count_words <n> <singular> <plural> -> "1 file" / "3 files".
_backup_count_words() {
    if [ "${1:-0}" = "1" ]; then printf '1 %s' "$2"; else printf '%s %s' "${1:-0}" "$3"; fi
}

# _backup_verify_reason -> the plain-words cause of the last failed
# _backup_verify (read by the ledger, the last-run record and the tray).
_backup_verify_reason() {
    if [ "${BK_VERIFY_BAD_COUNT:-0}" -eq 0 ]; then
        printf 'the check could not read the whole home (rsync code %s)' "${BK_VERIFY_RC:-?}"
    elif [ "${BK_VERIFY_MODE:-strict}" = "warm" ]; then
        if [ "${BK_VERIFY_BAD_COUNT}" = "1" ]; then
            printf '1 file differs from the home and was not changed during the backup'
        else
            printf '%s files differ from the home and were not changed during the backup' "$BK_VERIFY_BAD_COUNT"
        fi
    else
        if [ "${BK_VERIFY_BAD_COUNT}" = "1" ]; then
            printf '1 file differs from the home'
        else
            printf '%s files differ from the home' "$BK_VERIFY_BAD_COUNT"
        fi
    fi
}

# _backup_json_str <text> -> the text as one JSON string (quotes included),
# cut to 200 characters. Control characters become a space.
_backup_json_str() {
    local s="${1:-}"
    s="${s:0:200}"
    s="${s//\\/\\\\}"; s="${s//\"/\\\"}"
    s="${s//[$'\001'-$'\037']/ }"
    printf '"%s"' "$s"
}

# _backup_json_list <item>... -> a JSON array of strings (each capped).
_backup_json_list() {
    local out="[" sep="" x
    for x in "$@"; do out+="$sep$(_backup_json_str "$x")"; sep=","; done
    printf '%s]' "$out"
}

# _backup_debug_log <LEVEL> <message> — one line in the plugin's debug log,
# the file the Debug Console shows (DiagnosticsService::debugLogPath()).
_backup_debug_log() {
    local dir="${AICLI_DEBUG_LOG_DIR:-${MOUNT_ROOT}}"
    [ -d "$dir" ] || return 0
    printf '[%s] [%s] [HomeBackup] %s%s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "${1:-INFO}" \
        "${AICLI_TRACE_ID:+[t:$AICLI_TRACE_ID] }" "${2:-}" >> "$dir/debug.log" 2>/dev/null || true
}

# _backup_log_verify <entity> <outcome:passed|failed> — write the verify
# result to the debug log and the lifecycle log: the counts, and the first
# 20 paths of each kind (with rsync's change codes for a copy error), so the
# tray's "Check the Debug Console log" leads to the files.
_backup_log_verify() {
    local entity="${1:-}" outcome="${2:-failed}" x
    local -a live_sample=("${BK_VERIFY_LIVE_PATHS[@]:0:$BK_VERIFY_SAMPLE_MAX}")
    if [ "$outcome" = "failed" ]; then
        _backup_debug_log "ERROR" "Backup of $entity: verify failed: $(_backup_verify_reason) (mode ${BK_VERIFY_MODE:-strict}, rsync code ${BK_VERIFY_RC:-0}). The snapshot was removed."
        for x in "${BK_VERIFY_BAD_LINES[@]}"; do
            _backup_debug_log "ERROR" "Backup of $entity: differs: ${x:0:240}"
        done
        [ "${BK_VERIFY_BAD_COUNT:-0}" -gt "${#BK_VERIFY_BAD_LINES[@]}" ] && \
            _backup_debug_log "ERROR" "Backup of $entity: $(( BK_VERIFY_BAD_COUNT - ${#BK_VERIFY_BAD_LINES[@]} )) more differences not listed."
    fi
    if [ "${BK_VERIFY_LIVE_COUNT:-0}" -gt 0 ]; then
        _backup_debug_log "INFO" "Backup of $entity: $(_backup_count_words "$BK_VERIFY_LIVE_COUNT" file files) changed during the backup (the sessions kept running). First ${#live_sample[@]}: $(printf '%s, ' "${live_sample[@]}" | cut -c1-2000)"
    fi
    local level="info" event="backup_verify_passed"
    [ "$outcome" = "failed" ] && { level="error"; event="backup_verify_failed"; }
    lifecycle_log "$level" "supervisor" "$event" \
        "{\"entity\":\"$entity\",\"mode\":\"${BK_VERIFY_MODE:-strict}\",\"rsync_rc\":${BK_VERIFY_RC:-0},\"differ_count\":${BK_VERIFY_BAD_COUNT:-0},\"changed_during_backup\":${BK_VERIFY_LIVE_COUNT:-0},\"differ_sample\":$(_backup_json_list "${BK_VERIFY_BAD_LINES[@]}"),\"changed_sample\":$(_backup_json_list "${live_sample[@]}")}" 2>/dev/null || true
}

# _backup_sqlite_fixup <src_home> <tree_dst> — warm mode only, after a
# passed verify. A SQLite database that the sessions wrote during the copy
# can be torn in the copy: its file and its -wal/-journal were copied at
# different moments. For each such database (a live-change path, or the
# database whose -wal/-shm/-journal is one, with the "SQLite format 3"
# header), copy it again through the SQLite Online Backup API (the same call
# the bake uses, sqlite_backup_all in common.sh; Forgejo #306: each
# dot-command is its own argument), check it with PRAGMA quick_check, put it
# in place of the file copy and remove the copy's -wal/-shm/-journal (the new
# file is complete on its own; an old -wal next to it would be replayed).
# Sets BK_SQLITE_OK (databases copied by the backup API) and BK_SQLITE_LIVE
# (databases that keep the live file copy, because sqlite3 is missing or the
# backup failed). Never fails the backup.
_backup_sqlite_fixup() {
    local src="${1%/}" tree="${2%/}"
    BK_SQLITE_OK=(); BK_SQLITE_LIVE=()
    [ "${#BK_VERIFY_LIVE_PATHS[@]}" -gt 0 ] || return 0
    local -A seen=()
    local p db
    for p in "${BK_VERIFY_LIVE_PATHS[@]}"; do
        db="$p"
        case "$db" in *-wal|*-shm) db="${db%-???}" ;; *-journal) db="${db%-journal}" ;; esac
        [ -n "${seen[$db]:-}" ] && continue
        seen["$db"]=1
        [ -f "$src/$db" ] && [ ! -L "$src/$db" ] && [ -f "$tree/$db" ] || continue
        head -c 16 "$src/$db" 2>/dev/null | grep -qa 'SQLite format 3' || continue
        if _backup_sqlite_copy "$src/$db" "$tree/$db"; then
            BK_SQLITE_OK+=("$db")
        else
            BK_SQLITE_LIVE+=("$db")
        fi
    done
    return 0
}

# Redact a detached snapshot tree before it becomes a backup or restore safety copy.
_backup_secret_guard_scrub() {
    local user="${1:-}" tree="${2:-}" cli="${AICLI_SECRET_GUARD_CLI:-${STORAGE_DIR}/secret-guard.php}"
    local limit output rc scan_timeout
    BK_SECRET_GUARD_REASON_CODE='tool_error'
    BK_SECRET_GUARD_FILE_COUNT=0
    BK_SECRET_GUARD_REASON='The secret check did not finish because its check program had an error. The backup may contain unchecked secrets. Open the Debug Console, then run it again'
    [ -f "$cli" ] && [ -d "$tree" ] || return 1
    # #1070: BK_LIVE_ROOT names the live home the tree was copied from, so the
    # clean-scan cache also checks that the live file is unchanged since its scan.
    if ! limit="$(php "$cli" limit snapshot 2>/dev/null)" || [[ ! "$limit" =~ ^[0-9]+$ ]]; then
        return 1
    fi
    scan_timeout=$((limit + 30))
    if output="$(AICLI_SECRET_GUARD_LIVE_ROOT="${BK_LIVE_ROOT:-}" timeout --kill-after=5 "$scan_timeout" php "$cli" scrub-snapshot-backup "$tree" "$user" "${@:3}" 2>/dev/null)"; then
        BK_SECRET_GUARD_REASON_CODE=''
        BK_SECRET_GUARD_REASON=''
        return 0
    else
        rc=$?
    fi
    case "$output" in
        secret_found:*)
            limit="${output#secret_found:}"
            if [[ "$limit" =~ ^[1-9][0-9]*$ ]]; then
                BK_SECRET_GUARD_REASON_CODE='secret_found'
                BK_SECRET_GUARD_FILE_COUNT="$limit"
                BK_SECRET_GUARD_REASON="The backup stopped because $(_backup_count_words "$limit" 'home file' 'home files') look like they hold secrets. The copy could expose them. Open the Secret Guard notice in the Activity tray for file details. Move the secrets into the workspace's secrets, then run the backup again"
            fi
            ;;
        file_unreadable)
            BK_SECRET_GUARD_REASON_CODE='file_unreadable'
            BK_SECRET_GUARD_REASON='A home file could not be read or checked, so the backup may not be safe. Open Home Storage → Backups, fix access to the home, then run the backup again'
            ;;
        timeout)
            BK_SECRET_GUARD_REASON_CODE='timeout'
            BK_SECRET_GUARD_REASON='The secret check did not finish before its time limit. The backup may contain unchecked secrets. Increase the Secret check time limit for saves and backups in Settings → Security, then run it again'
            ;;
    esac
    if ((rc == 124)); then
        BK_SECRET_GUARD_REASON_CODE='timeout'
        BK_SECRET_GUARD_REASON='The secret check did not finish before its time limit. The backup may contain unchecked secrets. Increase the Secret check time limit for saves and backups in Settings → Security, then run it again'
    fi
    return 1
}

# _backup_sqlite_copy <live_db> <snapshot_db> — 0 when the snapshot's file
# now holds a checked Online Backup copy of the live database.
_backup_sqlite_copy() {
    local live="${1:-}" dest="${2:-}"
    command -v sqlite3 >/dev/null 2>&1 || return 1
    case "$dest" in *"'"*) return 1 ;; esac   # the .backup argument is single-quoted
    local tmp="${dest}.aicli-sqlite.$$"
    rm -f "$tmp" "$tmp-wal" "$tmp-shm" "$tmp-journal" 2>/dev/null
    if ! _sqlite_copy_live "$live" "$tmp" 2>/dev/null \
       || [ ! -s "$tmp" ] || ! head -c 16 "$tmp" 2>/dev/null | grep -qa 'SQLite format 3' \
       || [ "$(timeout "$(($(_sqlite_copy_seconds "$tmp") + 30))" sqlite3 "$tmp" 'PRAGMA quick_check;' 2>/dev/null)" != "ok" ]; then
        rm -f "$tmp" "$tmp-wal" "$tmp-shm" "$tmp-journal" 2>/dev/null
        return 1
    fi
    rm -f "$tmp-wal" "$tmp-shm" "$tmp-journal" 2>/dev/null
    chown --reference="$live" "$tmp" 2>/dev/null || true
    chmod --reference="$live" "$tmp" 2>/dev/null || true
    # mv gives the path a new inode, so a hard link the copy shares with the
    # previous snapshot (--link-dest) keeps its old content.
    mv -f "$tmp" "$dest" 2>/dev/null || { rm -f "$tmp"; return 1; }
    rm -f "$dest-wal" "$dest-shm" "$dest-journal" 2>/dev/null
    return 0
}

# _backup_update_latest <target> <user> <snap_dir> — atomic-enough symlink
# swap (ln -sfn replaces the old target in one syscall).
_backup_update_latest() {
    local base; base="$(_backup_base_dir "${1:-}" "${2:-}")"
    mkdir -p "$base" 2>/dev/null || true
    ln -sfn "$(basename "${3:-}")" "$base/latest" 2>/dev/null || true
}

# _backup_prune <target> <user> <keep> [protect_dir] — remove the oldest snapshot
# dirs beyond <keep>, never the newest (== the one `latest` points to). Also removes
# the folders that a killed job left unfinished; they do not count in <keep> (#1377).
# [protect_dir] (#582) is a snapshot that must stay: a restore passes the snapshot
# it is copying from, so the safety snapshot's prune cannot delete the source of
# the restore. A protected snapshot is skipped, not replaced by another one.
#
# Pure bash globbing + `sort`, deliberately NOT `find -regex`: the UTC
# timestamp directory name (YYYYMMDDTHHMMSSZ) sorts correctly as a plain
# string, so nothing more than a glob + a shape filter is needed, and it
# avoids depending on a particular `find` build's regex dialect.
_backup_prune() {
    local base keep="${3:-5}"
    base="$(_backup_base_dir "${1:-}" "${2:-}")"
    # #749: on a network place that is not mounted, the folder is an empty local
    # folder. Its list says nothing about the real snapshots. Decide nothing.
    if ! _backup_target_mounted "${1:-}"; then
        log_warn "Backup prune skipped: the network place ${1:-} is not mounted"
        return 0
    fi
    [ -d "$base" ] || return 0
    case "$keep" in ''|*[!0-9]*) keep=5 ;; esac
    [ "$keep" -ge 1 ] || keep=1

    local names=() unfinished=() entry name
    shopt -s nullglob
    # R-133: "Delete snapshot" moves a snapshot to .deleting-<name>-<hex> and then
    # removes it. A crash or a failed rmdir leaves that tree, and no list or prune
    # sees it (the dot name matches no snapshot shape). Sweep them here. rm -rf
    # never follows a symbolic link; only a real directory directly in $base counts.
    for entry in "$base"/.deleting-*; do
        [ -d "$entry" ] && [ ! -L "$entry" ] || continue
        rm -rf -- "$entry" 2>/dev/null || true
    done
    for entry in "$base"/*/; do
        entry="${entry%/}"
        name="$(basename "$entry")"
        case "$name" in
            [0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9]T[0-9][0-9][0-9][0-9][0-9][0-9]Z)
                # #1377: a killed job leaves its folder with no backup.json and with its .excludes file, which a
                # finished job removes. It is not a backup, so it must not push a good one out.
                if [ ! -f "$entry/backup.json" ] && [ -f "$entry.excludes" ]; then
                    unfinished+=("$name")
                else
                    names+=("$name")
                fi
                ;;
        esac
    done
    shopt -u nullglob

    local dirs=() line
    while IFS= read -r line; do
        [ -n "$line" ] && dirs+=("$base/$line")
    done < <(printf '%s\n' "${names[@]}" | sort)

    local total="${#dirs[@]}"
    local protect_real="" i
    if [ -n "${4:-}" ]; then
        protect_real="$(readlink -f -- "${4%/}" 2>/dev/null || printf '%s' "${4%/}")"
    fi
    # An unfinished folder older than the newest backup is waste. A newer one can belong to a job that runs now.
    if [ "$total" -gt 0 ]; then
        local newest; newest="$(basename "${dirs[$((total - 1))]}")"
        for name in "${unfinished[@]}"; do
            [[ "$name" < "$newest" ]] || continue
            rm -rf -- "${base:?}/$name" "${base:?}/$name.excludes" 2>/dev/null || true
        done
    fi
    local remove=$(( total - keep ))
    [ "$remove" -gt 0 ] || return 0
    for (( i = 0; i < remove; i++ )); do
        if [ -n "$protect_real" ] && \
           [ "$(readlink -f -- "${dirs[$i]}" 2>/dev/null || printf '%s' "${dirs[$i]}")" = "$protect_real" ]; then
            continue
        fi
        rm -rf "${dirs[$i]}" 2>/dev/null || true
    done
}

# _backup_write_manifest <snap_dir> <user> <hosting> <quiesce> <warm:0|1> \
#     <closed_json> <started_iso> <finished_iso> <file_count> <bytes> \
#     <excludes_file> [label]
# Writes backup.json atomically (tmp + rename), via php for correct JSON
# encoding of the sessions array. Returns php's exit status. [label] is
# optional and additive (HOME_RESTORE.md): a restore's own safety snapshot
# passes "pre-restore" so the snapshot list can mark it; a normal backup
# passes nothing and the field is omitted, unchanged from before.
_backup_write_manifest() {
    local snap_dir="${1:-}" user="${2:-}" hosting="${3:-}" quiesce="${4:-}" warm="${5:-0}"
    local closed_json="${6:-[]}" started_iso="${7:-}" finished_iso="${8:-}"
    local file_count="${9:-0}" bytes="${10:-0}" excludes_file="${11:-}" label="${12:-}"
    command -v php >/dev/null 2>&1 || return 1
    AICLI_BK_SNAP="$snap_dir" AICLI_BK_USER="$user" AICLI_BK_HOSTING="$hosting" \
    AICLI_BK_QUIESCE="$quiesce" AICLI_BK_WARM="$warm" AICLI_BK_CLOSED="$closed_json" \
    AICLI_BK_STARTED="$started_iso" AICLI_BK_FINISHED="$finished_iso" \
    AICLI_BK_FILES="$file_count" AICLI_BK_BYTES="$bytes" AICLI_BK_EXCLUDES_FILE="$excludes_file" \
    AICLI_BK_LABEL="$label" \
    AICLI_BK_VERIFY_MODE="${BK_VERIFY_MODE:-strict}" AICLI_BK_CHANGED="${BK_VERIFY_LIVE_COUNT:-0}" \
    AICLI_BK_CHANGED_SAMPLE="$(printf '%s\n' "${BK_VERIFY_LIVE_PATHS[@]:0:${BK_VERIFY_SAMPLE_MAX:-20}}")" \
    AICLI_BK_SQLITE_OK="$(printf '%s\n' "${BK_SQLITE_OK[@]}")" \
    AICLI_BK_SQLITE_LIVE="$(printf '%s\n' "${BK_SQLITE_LIVE[@]}")" \
    php -d display_errors=0 -r '
        $excludes = [];
        $ef = (string)getenv("AICLI_BK_EXCLUDES_FILE");
        if ($ef !== "" && is_file($ef)) {
            foreach (file($ef, FILE_IGNORE_NEW_LINES) ?: [] as $l) { if ($l !== "") $excludes[] = $l; }
        }
        $closed = json_decode((string)getenv("AICLI_BK_CLOSED"), true);
        if (!is_array($closed)) { $closed = []; }
        $manifest = [
            "version"      => 1,
            "user"         => (string)getenv("AICLI_BK_USER"),
            "hosting_mode" => (string)getenv("AICLI_BK_HOSTING"),
            "quiesce"      => (string)getenv("AICLI_BK_QUIESCE"),
            "warm"         => getenv("AICLI_BK_WARM") === "1",
            "started_at"   => (string)getenv("AICLI_BK_STARTED"),
            "finished_at"  => (string)getenv("AICLI_BK_FINISHED"),
            "file_count"   => (int)getenv("AICLI_BK_FILES"),
            "bytes"        => (int)getenv("AICLI_BK_BYTES"),
            "excludes"     => $excludes,
            "sessions"     => $closed,
        ];
        // HOME_BACKUP.md 2026-09-29: what the verify pass found. A warm
        // backup lists the files the running sessions changed during it,
        // and which SQLite databases were copied through the backup API
        // (consistent) or kept as a live file copy.
        $lines = static function (string $env): array {
            return array_values(array_filter(explode("\n", (string)getenv($env)), static fn($l) => $l !== ""));
        };
        $manifest["verify"] = [
            "mode"                         => (string)getenv("AICLI_BK_VERIFY_MODE"),
            "changed_during_backup"        => (int)getenv("AICLI_BK_CHANGED"),
            "changed_during_backup_sample" => $lines("AICLI_BK_CHANGED_SAMPLE"),
            "sqlite_backed_up"             => $lines("AICLI_BK_SQLITE_OK"),
            "sqlite_copied_live"           => $lines("AICLI_BK_SQLITE_LIVE"),
        ];
        $label = (string)getenv("AICLI_BK_LABEL");
        if ($label !== "") { $manifest["label"] = $label; }
        $dest = rtrim((string)getenv("AICLI_BK_SNAP"), "/") . "/backup.json";
        $tmp = $dest . ".tmp." . getmypid();
        if (file_put_contents($tmp, json_encode($manifest, JSON_PRETTY_PRINT)) === false) { exit(1); }
        if (!rename($tmp, $dest)) { @unlink($tmp); exit(1); }
        exit(0);
    ' 2>/dev/null
    return $?
}

# ---------------------------------------------------------------------------
# Orchestrator — called by _op_backup_home (aicli-supervisor.sh) inside a
# background subshell. Every exit here ends that subshell only.
# ---------------------------------------------------------------------------

# _backup_on_abort — #581: the supervisor (watchdog ceiling or stop) sent TERM to
# the whole job group. Remove the partial snapshot, record the failure and open
# the closed sessions again, as every other failure path does. The state it needs
# is in the _BK_ABORT_* globals set by _backup_home_execute.
_backup_on_abort() {
    trap '' TERM INT HUP
    if [ -n "${_BK_ABORT_SNAP:-}" ]; then
        rm -rf "$_BK_ABORT_SNAP" "${_BK_ABORT_SNAP}.excludes" 2>/dev/null
    fi
    lifecycle_log "error" "supervisor" "backup_aborted" "{\"entity\":\"home/${_BK_ABORT_USER:-}\"}" 2>/dev/null || true
    _backup_ledger "storage.backup.failed" "${_BK_ABORT_USER:-}" "home backup of ${_BK_ABORT_USER:-} failed: the backup was stopped before it finished" \
        "$(printf '{"cause":"aborted","job_id":"%s","reason":"the backup was stopped before it finished"}' "${_BK_ABORT_JOB:-}")"
    if [ "${_BK_ABORT_WARM:-1}" -eq 0 ]; then
        job_ledger_set_phase "${_BK_ABORT_JOB:-}" "relaunching" 2>/dev/null || true
        _backup_relaunch_home "${_BK_ABORT_USER:-}" "${BK_NUDGE:-0}"
    fi
    exit 143
}

# _backup_relaunch_after_kill <user> <job_id> — #581: the supervisor calls this when
# the backup job died of KILL, so its own cleanup trap could not finish. A cold
# backup closed the sessions: open them again. A warm backup closed nothing. Reads
# the options sidecar (still there) for the quiesce mode and the nudge flag.
_backup_relaunch_after_kill() {
    local user="${1:-}" job_id="${2:-}"
    _backup_load_options "$job_id" || return 0
    [ "$BK_QUIESCE" = "warm" ] && return 0
    _backup_relaunch_home "$user" "$BK_NUDGE"
}

# _backup_home_execute <user> <reason> <job_id>
_backup_home_execute() {
    local user="${1:-}" reason="${2:-user_backup_home}" job_id="${3:-}"
    local entity="home/${user}"
    _BK_ABORT_SNAP=""; _BK_ABORT_USER="$user"; _BK_ABORT_JOB="$job_id"; _BK_ABORT_WARM=1
    trap '_backup_on_abort' TERM INT HUP

    if ! _backup_load_options "$job_id"; then
        lifecycle_log "error" "supervisor" "backup_no_options" "{\"entity\":\"$entity\"}" 2>/dev/null || true
        _backup_ledger "storage.backup.failed" "$user" "home backup of $user failed: no backup options" '{"cause":"no_options"}'
        exit 1
    fi

    job_ledger_set_phase "$job_id" "pre-flight" 2>/dev/null || true
    _backup_ledger "storage.backup.started" "$user" "home backup of $user started" \
        "$(printf '{"target":"%s","quiesce":"%s","reason":"%s"}' "$BK_TARGET" "$BK_QUIESCE" "$reason")"

    # Defensive re-check: the full R2 pre-flight already ran, synchronously,
    # in StorageHandler::backupHome() before this job was even enqueued. Only
    # re-verify the target is STILL there (a UD device can vanish between the
    # click and this tick actually running).
    #
    # #749 comes first: a network place (for example /mnt/remotes/stor01-Backup-Apps) must
    # be mounted and must take a small write now. Else the copy would go to an empty
    # local folder, and the reason would be hidden behind "target unavailable".
    if ! _backup_target_check "$BK_TARGET" backup; then
        lifecycle_log "error" "supervisor" "backup_preflight_failed" \
            "{\"entity\":\"$entity\",\"reason\":\"target_not_ready\"}" 2>/dev/null || true
        _backup_ledger "storage.backup.failed" "$user" "home backup of $user failed: $RT_REASON" \
            "$(printf '{"cause":"target_not_ready","reason":%s}' "$(_backup_json_str "$RT_REASON")")"
        exit 1
    fi
    if [ ! -d "$BK_TARGET" ] || [ ! -w "$BK_TARGET" ]; then
        lifecycle_log "error" "supervisor" "backup_preflight_failed" \
            "{\"entity\":\"$entity\",\"reason\":\"target_unavailable\"}" 2>/dev/null || true
        _backup_ledger "storage.backup.failed" "$user" "home backup of $user failed: target unavailable" '{"cause":"target_unavailable"}'
        exit 1
    fi

    local home_mnt hosting warm=0
    home_mnt="$(home_mount "$user" 2>/dev/null)"
    hosting="$(_backup_hosting_mode "$user")"
    [ "$BK_QUIESCE" = "warm" ] && warm=1
    _BK_ABORT_WARM="$warm"

    # R3/R4: cold mode closes every session, recording {sessionId, agentId,
    # workspacePath, hadResume, working}. R7: warm mode never closes anything.
    local closed_json="[]"
    if [ "$warm" -eq 0 ]; then
        job_ledger_set_phase "$job_id" "closing" 2>/dev/null || true
        closed_json="$(_backup_close_home "$user")"
        [ -n "$closed_json" ] || closed_json="[]"
    fi

    # R5: bake the upper when the home is a layer stack — cold mode only
    # (R7: warm mode never bakes, even on a layer-stack home).
    if [ "$warm" -eq 0 ] && [ "$hosting" = "layers" ]; then
        job_ledger_set_phase "$job_id" "baking" 2>/dev/null || true
        if ! _backup_bake_home "$user"; then
            lifecycle_log "error" "supervisor" "backup_bake_failed" "{\"entity\":\"$entity\"}" 2>/dev/null || true
            _backup_ledger "storage.backup.failed" "$user" "home backup of $user failed: bake failed" '{"cause":"bake_failed"}'
            if [ "$warm" -eq 0 ]; then
                job_ledger_set_phase "$job_id" "relaunching" 2>/dev/null || true
                _backup_relaunch_home "$user" "$BK_NUDGE"
            fi
            exit 1
        fi
    fi

    job_ledger_set_phase "$job_id" "copying" 2>/dev/null || true
    local snap_dir prev_dir excludes_file started_iso
    snap_dir="$(_backup_new_snapshot_dir "$BK_TARGET" "$user")"
    prev_dir="$(_backup_latest_snapshot_dir "$BK_TARGET" "$user")"
    if ! mkdir -p "$snap_dir" 2>/dev/null; then
        _backup_ledger "storage.backup.failed" "$user" "home backup of $user failed: could not create the snapshot directory" '{"cause":"mkdir_failed"}'
        if [ "$warm" -eq 0 ]; then
            job_ledger_set_phase "$job_id" "relaunching" 2>/dev/null || true
            _backup_relaunch_home "$user" "$BK_NUDGE"
        fi
        exit 1
    fi
    chmod 0700 "$snap_dir" 2>/dev/null || true
    _BK_ABORT_SNAP="$snap_dir"
    excludes_file="${snap_dir}.excludes"
    _backup_write_excludes_file "$excludes_file" "${BK_EXCLUDES[@]}"
    started_iso="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
    # Warm verify: a home entry that changed at or after this second is a
    # live change, not a copy error (HOME_BACKUP.md 2026-09-29).
    local copy_start_epoch; copy_start_epoch="$(date +%s)"

    local copy_mode=strict
    [ "$warm" -eq 1 ] && copy_mode=warm
    if ! _backup_rsync_copy "$home_mnt" "$snap_dir/tree" "$prev_dir" "$excludes_file" "$copy_mode"; then
        rm -rf "$snap_dir" 2>/dev/null || true
        rm -f "$excludes_file" 2>/dev/null || true
        lifecycle_log "error" "supervisor" "backup_rsync_failed" "{\"entity\":\"$entity\",\"rsync_rc\":${BK_RSYNC_RC:-0}}" 2>/dev/null || true
        _backup_debug_log "ERROR" "Backup of $entity: the copy failed (rsync exit ${BK_RSYNC_RC:-?}${BK_RSYNC_ERR:+: $BK_RSYNC_ERR}). The snapshot was removed."
        _backup_ledger "storage.backup.failed" "$user" "home backup of $user failed: copy failed" \
            "$(printf '{"cause":"rsync_failed","job_id":"%s","reason":"the copy of the home failed"}' "$job_id")"
        if [ "$warm" -eq 0 ]; then
            job_ledger_set_phase "$job_id" "relaunching" 2>/dev/null || true
            _backup_relaunch_home "$user" "$BK_NUDGE"
        fi
        exit 1
    fi

    job_ledger_set_phase "$job_id" "verifying" 2>/dev/null || true
    local verify_mode="strict"
    [ "$warm" -eq 1 ] && verify_mode="warm"
    BK_SQLITE_OK=(); BK_SQLITE_LIVE=()
    if ! _backup_verify "$home_mnt" "$snap_dir/tree" "$excludes_file" "$verify_mode" "$copy_start_epoch"; then
        rm -rf "$snap_dir" 2>/dev/null || true
        rm -f "$excludes_file" 2>/dev/null || true
        _backup_log_verify "$entity" "failed"
        local verify_reason; verify_reason="$(_backup_verify_reason)"
        _backup_ledger "storage.backup.failed" "$user" "home backup of $user failed: verify found differences ($verify_reason)" \
            "$(printf '{"cause":"verify_failed","job_id":"%s","reason":"%s","differ_count":%s,"changed_during_backup":%s}' \
                "$job_id" "$verify_reason" "${BK_VERIFY_BAD_COUNT:-0}" "${BK_VERIFY_LIVE_COUNT:-0}")"
        if [ "$warm" -eq 0 ]; then
            job_ledger_set_phase "$job_id" "relaunching" 2>/dev/null || true
            _backup_relaunch_home "$user" "$BK_NUDGE"
        fi
        exit 1
    fi
    if [ "$warm" -eq 1 ]; then
        _backup_sqlite_fixup "$home_mnt" "$snap_dir/tree"
        [ "${#BK_SQLITE_OK[@]}" -gt 0 ] && \
            _backup_debug_log "INFO" "Backup of $entity: copied ${#BK_SQLITE_OK[@]} database(s) that changed during the backup again through the SQLite backup API: $(printf '%s, ' "${BK_SQLITE_OK[@]}" | cut -c1-1000)"
        [ "${#BK_SQLITE_LIVE[@]}" -gt 0 ] && \
            _backup_debug_log "WARN" "Backup of $entity: ${#BK_SQLITE_LIVE[@]} database(s) changed during the backup and could not be copied through the SQLite backup API; the snapshot holds a live file copy that can be inconsistent: $(printf '%s, ' "${BK_SQLITE_LIVE[@]}" | cut -c1-1000)"
    fi
    if php "${AICLI_SECRET_GUARD_CLI:-${STORAGE_DIR}/secret-guard.php}" policy secretSnapshot "$user" >/dev/null 2>&1; then
        if [ "${#BK_SQLITE_LIVE[@]}" -gt 0 ]; then
            rm -rf "$snap_dir" 2>/dev/null || true
            rm -f "$excludes_file" 2>/dev/null || true
            lifecycle_log "error" "supervisor" "backup_secret_guard_sqlite_copy_failed" "{\"entity\":\"$entity\",\"database_count\":${#BK_SQLITE_LIVE[@]}}" 2>/dev/null || true
            _backup_ledger "storage.backup.failed" "$user" "home backup of $user failed: an agent wrote to its database all the time, so there was no good copy of it ($(basename "${BK_SQLITE_LIVE[0]}")). Close the workspaces of that agent and start the backup again" '{"cause":"secret_guard_sqlite_copy_failed"}'
            if [ "$warm" -eq 0 ]; then job_ledger_set_phase "$job_id" "relaunching" 2>/dev/null || true; _backup_relaunch_home "$user" "$BK_NUDGE"; fi
            exit 1
        fi
    fi
    if ! BK_LIVE_ROOT="$home_mnt" _backup_secret_guard_scrub "$user" "$snap_dir/tree" "${BK_SQLITE_LIVE[@]:-}"; then
        rm -rf "$snap_dir" 2>/dev/null || true
        rm -f "$excludes_file" 2>/dev/null || true
        local guard_reason="${BK_SECRET_GUARD_REASON:-The secret check did not finish because its check program had an error. The backup may contain unchecked secrets. Open the Debug Console, then run it again}"
        local guard_reason_json; guard_reason_json="$(_backup_json_str "$guard_reason")"
        local guard_summary="The backup stopped: $guard_reason."
        lifecycle_log "error" "supervisor" "backup_secret_guard_failed" \
            "{\"entity\":\"$entity\",\"reason_code\":\"${BK_SECRET_GUARD_REASON_CODE:-tool_error}\",\"file_count\":${BK_SECRET_GUARD_FILE_COUNT:-0},\"reason\":$guard_reason_json}" 2>/dev/null || true
        _backup_debug_log "ERROR" "Home backup of $entity stopped: $guard_reason."
        _backup_ledger "storage.backup.failed" "$user" "$guard_summary" \
            "{\"cause\":\"secret_guard_failed\",\"job_id\":\"$job_id\",\"reason_code\":\"${BK_SECRET_GUARD_REASON_CODE:-tool_error}\",\"file_count\":${BK_SECRET_GUARD_FILE_COUNT:-0},\"reason\":$guard_reason_json}"
        if [ "$warm" -eq 0 ]; then job_ledger_set_phase "$job_id" "relaunching" 2>/dev/null || true; _backup_relaunch_home "$user" "$BK_NUDGE"; fi
        exit 1
    fi
    _backup_log_verify "$entity" "passed"

    local finished_iso; finished_iso="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
    if ! _backup_write_manifest "$snap_dir" "$user" "$hosting" "$BK_QUIESCE" "$warm" "$closed_json" \
            "$started_iso" "$finished_iso" "${BK_RSYNC_FILES:-0}" "${BK_RSYNC_BYTES:-0}" "$excludes_file"; then
        log_warn "Home backup for $entity: could not write backup.json (the snapshot tree is still on disk at $snap_dir)"
    fi
    php "${AICLI_SECRET_GUARD_CLI:-${STORAGE_DIR}/secret-guard.php}" save-complete "$user" >/dev/null 2>&1 || true
    rm -f "$excludes_file" 2>/dev/null || true
    _BK_ABORT_SNAP=""

    # R9: only after a SUCCESSFUL snapshot does `latest` move and pruning run.
    _backup_update_latest "$BK_TARGET" "$user" "$snap_dir"
    _backup_prune "$BK_TARGET" "$user" "$BK_KEEP"

    if [ "$warm" -eq 0 ]; then
        job_ledger_set_phase "$job_id" "relaunching" 2>/dev/null || true
        _backup_relaunch_home "$user" "$BK_NUDGE"
    fi

    local changed_note=""
    [ "${BK_VERIFY_LIVE_COUNT:-0}" -gt 0 ] && \
        changed_note=", $(_backup_count_words "$BK_VERIFY_LIVE_COUNT" file files) changed during the backup"
    _backup_ledger "storage.backup.finished" "$user" \
        "home backup of $user finished (${BK_RSYNC_FILES:-0} files, $(( ${BK_RSYNC_BYTES:-0} / 1048576 )) MB${changed_note}) → $snap_dir" \
        "$(printf '{"path":"%s","bytes":%s,"files":%s,"job_id":"%s","changed_during_backup":%s,"sqlite_copied_live":%s}' \
            "$snap_dir" "${BK_RSYNC_BYTES:-0}" "${BK_RSYNC_FILES:-0}" "$job_id" "${BK_VERIFY_LIVE_COUNT:-0}" "${#BK_SQLITE_LIVE[@]}")"
    exit 0
}

# ===========================================================================
# docs/specs/HOME_RESTORE.md — put a backup snapshot back into a user's home.
# Reuses the step functions above (hosting mode, close, bake, snapshot copy/
# verify/manifest/prune, relaunch) — a restore's own steps are only the
# rsync-back-into-the-home direction and the safety-snapshot-then-copy order.
# ===========================================================================

# ---------------------------------------------------------------------------
# Options sidecar — mirrors _backup_load_options above but reads
# SupervisorService::readRestoreOptions() into a distinct set of globals
# (RS_*), from a distinct sidecar directory (restore-opts/, not backup-opts/)
# so a backup job id and a restore job id can never collide.
# ---------------------------------------------------------------------------

_restore_options_path() {
    printf '%s/restore-opts/%s.json' "$SUPERVISOR_DIR" "${1:-}"
}

# _restore_delete_options <job_id> — best-effort cleanup once the job is terminal.
_restore_delete_options() {
    rm -f "$(_restore_options_path "${1:-}")" 2>/dev/null || true
}

# _restore_load_options <job_id> — fills RS_SNAPSHOT, RS_MODE ('replace'|
# 'merge'), RS_SAFETY ('0'|'1'), RS_TARGET (the safety-snapshot target, or
# '' when RS_SAFETY=0), RS_KEEP and RS_EXCLUDES (an array). Returns 1 when
# the sidecar is missing/corrupt or has no snapshot.
_restore_load_options() {
    local job_id="${1:-}"
    RS_SNAPSHOT=""; RS_MODE="replace"; RS_SAFETY="1"; RS_TARGET=""; RS_KEEP=5; RS_EXCLUDES=()
    [ -n "$job_id" ] || return 1
    command -v php >/dev/null 2>&1 || return 1
    local out
    out="$(AICLI_RS_JOB="$job_id" AICLI_PLUGIN_ENTRY="$AICLI_PLUGIN_ENTRY" php -d display_errors=0 -r '
        $_SERVER["DOCUMENT_ROOT"] = "/usr/local/emhttp";
        require_once (string)getenv("AICLI_PLUGIN_ENTRY");
        $jobId = (string)getenv("AICLI_RS_JOB");
        $opts = \AICliAgents\Services\SupervisorService::readRestoreOptions($jobId);
        if (empty($opts)) { exit(1); }
        echo ($opts["snapshot"] ?? "") . "\t" . ($opts["mode"] ?? "replace") . "\t"
            . (!empty($opts["safety_snapshot"]) ? "1" : "0") . "\t" . ($opts["target"] ?? "") . "\t"
            . (int)($opts["keep"] ?? 5) . "\n";
        foreach ((array)($opts["excludes"] ?? []) as $e) {
            if (is_string($e) && $e !== "") echo $e . "\n";
        }
    ' 2>/dev/null)"
    local rc=$?
    [ "$rc" -eq 0 ] && [ -n "$out" ] || return 1

    local first_line
    first_line="$(printf '%s\n' "$out" | head -1)"
    IFS=$'\t' read -r RS_SNAPSHOT RS_MODE RS_SAFETY RS_TARGET RS_KEEP <<< "$first_line"
    case "$RS_MODE" in replace|merge) : ;; *) RS_MODE="replace" ;; esac
    case "$RS_SAFETY" in 0|1) : ;; *) RS_SAFETY="1" ;; esac
    case "$RS_KEEP" in ''|*[!0-9]*) RS_KEEP=5 ;; esac
    [ "$RS_KEEP" -ge 1 ] || RS_KEEP=1

    local line
    while IFS= read -r line; do
        [ -n "$line" ] && RS_EXCLUDES+=("$line")
    done < <(printf '%s\n' "$out" | tail -n +2)

    [ -n "$RS_SNAPSHOT" ]
}

# _restore_relaunch_home <user> <nudge:0|1> — thin wrapper over
# _backup_relaunch_home with origin "restore_relaunch" (HOME_RESTORE.md R8),
# so the `started` event's continuedBy tag reads "restore", not "backup".
_restore_relaunch_home() {
    _backup_relaunch_home "${1:-}" "${2:-0}" "restore_relaunch"
}

# ---------------------------------------------------------------------------
# Safety snapshot — HOME_RESTORE.md: a normal cold snapshot of the CURRENT
# home, labelled "pre-restore", taken to the SAME target/base dir a regular
# backup would use for this user (so it appears in that same snapshot list
# and counts toward the SAME retention). Reuses every backup plumbing
# function directly — only the label and the caller are new.
# ---------------------------------------------------------------------------

# _restore_safety_snapshot <user> <home_mnt> — sets RS_SAFETY_PATH to the new
# snapshot dir on success (empty on any failure or when disabled). Returns
# 0 = made (or disabled), 1 = failed (the restore must not proceed).
_restore_safety_snapshot() {
    local user="${1:-}" home_mnt="${2:-}"
    RS_SAFETY_PATH=""
    [ "$RS_SAFETY" = "1" ] || return 0
    [ -n "$RS_TARGET" ] && [ -d "$RS_TARGET" ] && [ -w "$RS_TARGET" ] || return 1

    local snap_dir prev_dir excludes_file started_iso finished_iso
    snap_dir="$(_backup_new_snapshot_dir "$RS_TARGET" "$user")"
    prev_dir="$(_backup_latest_snapshot_dir "$RS_TARGET" "$user")"
    mkdir -p "$snap_dir" 2>/dev/null || return 1
    chmod 0700 "$snap_dir" 2>/dev/null || true
    _RS_ABORT_SNAP="$snap_dir"
    excludes_file="${snap_dir}.excludes"
    _backup_write_excludes_file "$excludes_file" "${RS_EXCLUDES[@]}"
    started_iso="$(date -u +%Y-%m-%dT%H:%M:%SZ)"

    if ! _backup_rsync_copy "$home_mnt" "$snap_dir/tree" "$prev_dir" "$excludes_file"; then
        rm -rf "$snap_dir" 2>/dev/null || true
        rm -f "$excludes_file" 2>/dev/null || true
        return 1
    fi
    BK_SQLITE_OK=(); BK_SQLITE_LIVE=()
    if ! _backup_verify "$home_mnt" "$snap_dir/tree" "$excludes_file" "strict"; then
        rm -rf "$snap_dir" 2>/dev/null || true
        rm -f "$excludes_file" 2>/dev/null || true
        _backup_log_verify "home/$user" "failed"
        return 1
    fi
    if ! BK_LIVE_ROOT="$home_mnt" _backup_secret_guard_scrub "$user" "$snap_dir/tree"; then
        rm -rf "$snap_dir" 2>/dev/null || true
        rm -f "$excludes_file" 2>/dev/null || true
        return 1
    fi
    finished_iso="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
    _backup_write_manifest "$snap_dir" "$user" "$(_backup_hosting_mode "$user")" "cold" "0" "[]" \
        "$started_iso" "$finished_iso" "${BK_RSYNC_FILES:-0}" "${BK_RSYNC_BYTES:-0}" "$excludes_file" "pre-restore"
    php "${AICLI_SECRET_GUARD_CLI:-${STORAGE_DIR}/secret-guard.php}" save-complete "$user" >/dev/null 2>&1 || true
    rm -f "$excludes_file" 2>/dev/null || true

    # A labelled safety snapshot is a normal snapshot for retention purposes
    # (HOME_RESTORE.md: "a labelled snapshot also counts for retention like
    # any other") — it becomes the new `latest` and prune runs exactly as a
    # regular backup's does.
    _RS_ABORT_SNAP=""
    _backup_update_latest "$RS_TARGET" "$user" "$snap_dir"
    # #582: the snapshot being restored must survive this prune. It may be the
    # oldest one, and the new safety snapshot pushes the count over the limit.
    _backup_prune "$RS_TARGET" "$user" "${RS_KEEP:-5}" "$RS_SNAPSHOT"
    RS_SAFETY_PATH="$snap_dir"
    return 0
}

# ---------------------------------------------------------------------------
# Restoring — rsync the snapshot's tree/ back into the mounted home, and
# verify. Sets BK_RSYNC_FILES/BK_RSYNC_BYTES via _backup_rsync_copy's own
# --stats parsing (unused here but harmless to leave set).
# ---------------------------------------------------------------------------

# _restore_protect_file <snapshot_dir> — R-093: print the path of a temp file that
# holds the exclude patterns the snapshot's backup used (backup.json "excludes").
# A replace restore runs rsync --delete: a folder the backup left out is not in
# the snapshot tree, so --delete would remove it from the home. Passing the same
# patterns as --exclude protects those paths (an excluded path is neither copied
# nor deleted). Prints nothing when the snapshot recorded no excludes.
_restore_protect_file() {
    local snap_dir="${1:-}" manifest f
    manifest="${snap_dir%/}/backup.json"
    [ -f "$manifest" ] || return 0
    command -v jq >/dev/null 2>&1 || return 0
    f="$(mktemp "${TMPDIR:-/tmp}/aicli-restore-protect.XXXXXX" 2>/dev/null)" || return 0
    jq -r '(.excludes // [])[] | strings | select(length > 0)' "$manifest" > "$f" 2>/dev/null || true
    if [ -s "$f" ]; then printf '%s' "$f"; else rm -f "$f" 2>/dev/null || true; fi
}

# _restore_rsync_copy <snapshot_tree> <home_mnt> <mode:replace|merge> [protect_file]
# replace: --delete, the home ends up identical to the snapshot tree, except the
#          paths in <protect_file> (R-093), which stay as they are.
# merge:   no --delete, nothing in the home is removed.
_restore_rsync_copy() {
    local src_tree="${1:-}" dst_home="${2:-}" mode="${3:-replace}" protect="${4:-}"
    local delete_arg=() protect_arg=()
    [ "$mode" = "replace" ] && delete_arg=(--delete)
    if [ "$mode" = "replace" ] && [ -n "$protect" ] && [ -s "$protect" ]; then protect_arg=(--exclude-from="$protect"); fi
    local out rc
    out="$(ionice -c3 nice -n19 rsync -a --numeric-ids "${delete_arg[@]}" "${protect_arg[@]}" \
        "${src_tree%/}/" "${dst_home%/}/" 2>&1)"
    rc=$?
    if [ "$rc" -ne 0 ]; then
        printf '%s\n' "${out: -2000}" >&2
    fi
    return "$rc"
}

# _restore_verify <snapshot_tree> <home_mnt> <mode:replace|merge> — a second,
# --checksum dry-run pass. replace: must report ZERO differences (matching
# --delete, so a stray extra file in the home would also show up). merge: no
# --delete on the dry run either (nothing was meant to be removed); only a
# '>f' (content differs) line on a file the snapshot HOLDS is a real problem
# — an extra file the snapshot never had is expected to remain untouched.
# Returns 0 = verified, 1 = differs.
_restore_verify() {
    local src_tree="${1:-}" dst_home="${2:-}" mode="${3:-replace}" protect="${4:-}"
    local delete_arg=() protect_arg=()
    [ "$mode" = "replace" ] && delete_arg=(--delete)
    if [ "$mode" = "replace" ] && [ -n "$protect" ] && [ -s "$protect" ]; then protect_arg=(--exclude-from="$protect"); fi
    local diff
    diff="$(rsync -a --dry-run --checksum --itemize-changes "${delete_arg[@]}" "${protect_arg[@]}" \
        "${src_tree%/}/" "${dst_home%/}/" 2>/dev/null | grep -v '^$')"
    if [ "$mode" = "merge" ]; then
        diff="$(printf '%s\n' "$diff" | grep '^>f' || true)"
    fi
    [ -z "$diff" ]
}

# ---------------------------------------------------------------------------
# Ledger + durable per-user record — distinct file/kinds from backup's
# (restore-last-<user>.json, storage.restore.*), same atomic tmp+mv pattern.
# ---------------------------------------------------------------------------

# _restore_write_last_record <user> <ok:0|1> <snapshot> <mode> <safety_path> <cause> <summary>
_restore_write_last_record() {
    local user="${1:-}" ok="${2:-0}" snapshot="${3:-}" mode="${4:-}" safety_path="${5:-}" cause="${6:-}" summary="${7:-}"
    [ -n "$user" ] || return 0
    command -v php >/dev/null 2>&1 || return 0
    local dir="${PLUGIN_BASE}" tmp
    [ -d "$dir" ] || return 0
    tmp="$dir/.restore-last-$user.$$.tmp"
    if AICLI_RS_REC_USER="$user" AICLI_RS_REC_OK="$ok" AICLI_RS_REC_SNAPSHOT="$snapshot" \
       AICLI_RS_REC_MODE="$mode" AICLI_RS_REC_SAFETY="$safety_path" AICLI_RS_REC_CAUSE="$cause" \
       AICLI_RS_REC_SUMMARY="$summary" \
       php -d display_errors=0 -r '
        $rec = [
            "user"                 => (string)getenv("AICLI_RS_REC_USER"),
            "ok"                   => getenv("AICLI_RS_REC_OK") === "1",
            "at"                   => gmdate("Y-m-d\TH:i:s\Z"),
            "snapshot"             => (string)getenv("AICLI_RS_REC_SNAPSHOT"),
            "mode"                 => (string)getenv("AICLI_RS_REC_MODE"),
            "safety_snapshot_path" => (string)getenv("AICLI_RS_REC_SAFETY"),
            "cause"                => (string)getenv("AICLI_RS_REC_CAUSE"),
            "summary"              => (string)getenv("AICLI_RS_REC_SUMMARY"),
        ];
        echo json_encode($rec, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    ' > "$tmp" 2>/dev/null; then
        mv -f "$tmp" "$dir/restore-last-$user.json" 2>/dev/null || rm -f "$tmp"
    else
        rm -f "$tmp" 2>/dev/null
    fi
}

# _restore_ledger <kind> <user> <summary> [data_json]
_restore_ledger() {
    local kind="${1:-}" user="${2:-}" summary="${3:-}" data_json="${4-}"
    [ -n "$data_json" ] || data_json='{}'
    command -v php >/dev/null 2>&1 || return 0
    [ -f "$EVENT_APPEND_PHP" ] || return 0
    php -d display_errors=0 "$EVENT_APPEND_PHP" \
        --kind="$kind" \
        --subject="$(printf '{"user":"%s"}' "$user")" \
        --summary="$summary" \
        --data="$data_json" >/dev/null 2>&1 || true
}

# ---------------------------------------------------------------------------
# Orchestrator — called by _op_restore_home (aicli-supervisor.sh) inside a
# background subshell. Every exit here ends that subshell only. Steps (also
# the job-ledger "phase" tokens the tray reads): pre-flight, closing,
# safety-snapshot, restoring, verifying, baking, relaunching.
# ---------------------------------------------------------------------------

# _restore_on_abort — #581: the supervisor sent TERM to the whole job group (watchdog
# ceiling or stop). The home may be half written, so say so, keep the safety
# snapshot path in the record, and open the closed sessions again.
_restore_on_abort() {
    trap '' TERM INT HUP
    if [ -n "${_RS_ABORT_SNAP:-}" ]; then
        rm -rf "$_RS_ABORT_SNAP" "${_RS_ABORT_SNAP}.excludes" 2>/dev/null
    fi
    local u="${_RS_ABORT_USER:-}" sp="${RS_SAFETY_PATH:-}"
    lifecycle_log "error" "supervisor" "restore_aborted" "{\"entity\":\"home/${u}\"}" 2>/dev/null || true
    _restore_ledger "storage.restore.failed" "$u" "home restore of $u failed: the restore was stopped before it finished" \
        "$(printf '{"cause":"aborted","safety_snapshot_path":"%s"}' "$sp")"
    _restore_write_last_record "$u" "0" "${RS_SNAPSHOT:-}" "${RS_MODE:-}" "$sp" "aborted" "home restore of $u failed: the restore was stopped before it finished"
    job_ledger_set_phase "${_RS_ABORT_JOB:-}" "relaunching" 2>/dev/null || true
    _restore_relaunch_home "$u" "1"
    exit 143
}

# _restore_home_execute <user> <reason> <job_id>
_restore_home_execute() {
    local user="${1:-}" reason="${2:-user_restore_home}" job_id="${3:-}"
    local entity="home/${user}"
    _RS_ABORT_SNAP=""; _RS_ABORT_USER="$user"; _RS_ABORT_JOB="$job_id"; RS_SAFETY_PATH=""
    trap '_restore_on_abort' TERM INT HUP

    if ! _restore_load_options "$job_id"; then
        lifecycle_log "error" "supervisor" "restore_no_options" "{\"entity\":\"$entity\"}" 2>/dev/null || true
        _restore_ledger "storage.restore.failed" "$user" "home restore of $user failed: no restore options" '{"cause":"no_options"}'
        _restore_write_last_record "$user" "0" "" "" "" "no_options" "home restore of $user failed: no restore options"
        exit 1
    fi

    job_ledger_set_phase "$job_id" "pre-flight" 2>/dev/null || true
    _restore_ledger "storage.restore.started" "$user" "home restore of $user started" \
        "$(printf '{"snapshot":"%s","mode":"%s","reason":"%s"}' "$RS_SNAPSHOT" "$RS_MODE" "$reason")"

    # Defensive re-check: the full R3 pre-flight already ran, synchronously,
    # in StorageHandler::restoreHome() before this job was even enqueued. Only
    # re-verify the snapshot and the home mount are STILL there (either could
    # vanish between the click and this tick actually running).
    #
    # #749 comes first: a snapshot on a network place needs a mounted share that answers. The
    # safety snapshot is written to the backup place, so that place must take a write too.
    local rs_reason=""
    if ! _backup_target_check "$RS_SNAPSHOT" restore; then
        rs_reason="$RT_REASON"
    elif [ "$RS_SAFETY" = "1" ] && [ -n "$RS_TARGET" ] && ! _backup_target_check "$RS_TARGET" backup; then
        rs_reason="$RT_REASON"
    fi
    if [ -n "$rs_reason" ]; then
        lifecycle_log "error" "supervisor" "restore_preflight_failed" \
            "{\"entity\":\"$entity\",\"cause\":\"target_not_ready\"}" 2>/dev/null || true
        _restore_ledger "storage.restore.failed" "$user" "home restore of $user failed: $rs_reason" \
            "$(printf '{"cause":"target_not_ready","reason":%s}' "$(_backup_json_str "$rs_reason")")"
        _restore_write_last_record "$user" "0" "$RS_SNAPSHOT" "$RS_MODE" "" "target_not_ready" "home restore of $user failed: $rs_reason"
        exit 1
    fi
    if [ ! -d "$RS_SNAPSHOT" ] || [ ! -d "$RS_SNAPSHOT/tree" ]; then
        lifecycle_log "error" "supervisor" "restore_preflight_failed" \
            "{\"entity\":\"$entity\",\"cause\":\"snapshot_unavailable\"}" 2>/dev/null || true
        _restore_ledger "storage.restore.failed" "$user" "home restore of $user failed: the snapshot is no longer available" '{"cause":"snapshot_unavailable"}'
        _restore_write_last_record "$user" "0" "$RS_SNAPSHOT" "$RS_MODE" "" "snapshot_unavailable" "home restore of $user failed: the snapshot is no longer available"
        exit 1
    fi
    local home_mnt
    home_mnt="$(home_mount "$user" 2>/dev/null)"
    if [ -z "$home_mnt" ] || [ ! -d "$home_mnt" ]; then
        lifecycle_log "error" "supervisor" "restore_preflight_failed" \
            "{\"entity\":\"$entity\",\"cause\":\"home_unavailable\"}" 2>/dev/null || true
        _restore_ledger "storage.restore.failed" "$user" "home restore of $user failed: the home is no longer mounted" '{"cause":"home_unavailable"}'
        _restore_write_last_record "$user" "0" "$RS_SNAPSHOT" "$RS_MODE" "" "home_unavailable" "home restore of $user failed: the home is no longer mounted"
        exit 1
    fi

    # R3/R4: a restore always closes every session first (cold only — there
    # is no warm restore). Reuses the SAME close phase a backup uses.
    job_ledger_set_phase "$job_id" "closing" 2>/dev/null || true
    _backup_close_home "$user" >/dev/null

    # R4: the safety snapshot (unless the operator turned it off). A failure
    # here means the restore does NOT proceed (the whole point was
    # reversibility) — but the sessions are still relaunched (R5).
    local safety_path=""
    if [ "$RS_SAFETY" = "1" ]; then
        job_ledger_set_phase "$job_id" "safety-snapshot" 2>/dev/null || true
        if ! _restore_safety_snapshot "$user" "$home_mnt"; then
            lifecycle_log "error" "supervisor" "restore_safety_snapshot_failed" "{\"entity\":\"$entity\"}" 2>/dev/null || true
            _restore_ledger "storage.restore.failed" "$user" "home restore of $user failed: the safety snapshot could not be made" '{"cause":"safety_snapshot_failed"}'
            _restore_write_last_record "$user" "0" "$RS_SNAPSHOT" "$RS_MODE" "" "safety_snapshot_failed" "home restore of $user failed: the safety snapshot could not be made"
            job_ledger_set_phase "$job_id" "relaunching" 2>/dev/null || true
            _restore_relaunch_home "$user" "1"
            exit 1
        fi
        safety_path="$RS_SAFETY_PATH"
    fi

    job_ledger_set_phase "$job_id" "restoring" 2>/dev/null || true
    # R-093: paths the backup left out stay in the home on a replace restore.
    local protect_file=""
    [ "$RS_MODE" = "replace" ] && protect_file="$(_restore_protect_file "$RS_SNAPSHOT")"
    if ! _restore_rsync_copy "$RS_SNAPSHOT/tree" "$home_mnt" "$RS_MODE" "$protect_file"; then
        [ -z "$protect_file" ] || rm -f "$protect_file" 2>/dev/null || true
        lifecycle_log "error" "supervisor" "restore_rsync_failed" "{\"entity\":\"$entity\"}" 2>/dev/null || true
        _restore_ledger "storage.restore.failed" "$user" "home restore of $user failed: copy failed" \
            "$(printf '{"cause":"rsync_failed","safety_snapshot_path":"%s"}' "$safety_path")"
        _restore_write_last_record "$user" "0" "$RS_SNAPSHOT" "$RS_MODE" "$safety_path" "rsync_failed" "home restore of $user failed: copy failed"
        job_ledger_set_phase "$job_id" "relaunching" 2>/dev/null || true
        _restore_relaunch_home "$user" "1"
        exit 1
    fi

    job_ledger_set_phase "$job_id" "verifying" 2>/dev/null || true
    local verify_rc=0
    _restore_verify "$RS_SNAPSHOT/tree" "$home_mnt" "$RS_MODE" "$protect_file" || verify_rc=1
    [ -z "$protect_file" ] || rm -f "$protect_file" 2>/dev/null || true
    if [ "$verify_rc" -ne 0 ]; then
        lifecycle_log "error" "supervisor" "restore_verify_failed" "{\"entity\":\"$entity\"}" 2>/dev/null || true
        _restore_ledger "storage.restore.failed" "$user" "home restore of $user failed: verify found differences" \
            "$(printf '{"cause":"verify_failed","safety_snapshot_path":"%s"}' "$safety_path")"
        _restore_write_last_record "$user" "0" "$RS_SNAPSHOT" "$RS_MODE" "$safety_path" "verify_failed" "home restore of $user failed: verify found differences"
        job_ledger_set_phase "$job_id" "relaunching" 2>/dev/null || true
        _restore_relaunch_home "$user" "1"
        exit 1
    fi

    # R4: bake when the home is a layer stack, so the restored state is
    # durable too (a directly hosted home has nothing to bake — the rsync
    # above IS the durable state already).
    local hosting; hosting="$(_backup_hosting_mode "$user")"
    if [ "$hosting" = "layers" ]; then
        job_ledger_set_phase "$job_id" "baking" 2>/dev/null || true
        if ! _backup_bake_home "$user"; then
            lifecycle_log "error" "supervisor" "restore_bake_failed" "{\"entity\":\"$entity\"}" 2>/dev/null || true
            _restore_ledger "storage.restore.failed" "$user" "home restore of $user failed: bake failed" \
                "$(printf '{"cause":"bake_failed","safety_snapshot_path":"%s"}' "$safety_path")"
            _restore_write_last_record "$user" "0" "$RS_SNAPSHOT" "$RS_MODE" "$safety_path" "bake_failed" "home restore of $user failed: bake failed"
            job_ledger_set_phase "$job_id" "relaunching" 2>/dev/null || true
            _restore_relaunch_home "$user" "1"
            exit 1
        fi
    fi

    job_ledger_set_phase "$job_id" "relaunching" 2>/dev/null || true
    _restore_relaunch_home "$user" "1"

    _restore_ledger "storage.restore.finished" "$user" "home restore of $user finished from $RS_SNAPSHOT" \
        "$(printf '{"snapshot":"%s","mode":"%s","safety_snapshot_path":"%s"}' "$RS_SNAPSHOT" "$RS_MODE" "$safety_path")"
    _restore_write_last_record "$user" "1" "$RS_SNAPSHOT" "$RS_MODE" "$safety_path" "" "home restore of $user finished from $RS_SNAPSHOT"
    exit 0
}
