#!/bin/bash
source "$(dirname "${BASH_SOURCE[0]}")/../storage/resolve_paths.sh" || { echo 'resolve_paths.sh missing' >&2; exit 1; }
# aicli-supervisor.sh — Storage Durability Supervisor daemon
#
# Phase 3.2: reconcile + drain + bake triggers wired.
#
# Usage:
#   aicli-supervisor.sh              — start daemon (fork-ready; caller should nohup+disown)
#   aicli-supervisor.sh start        — explicit start alias (same behaviour)
#   aicli-supervisor.sh stop         — send TERM to running instance; wait; KILL if needed
#   aicli-supervisor.sh status       — print status JSON to stdout; exit 0=running 1=stopped
#   aicli-supervisor.sh --status     — alias for status

set -u

# ---------------------------------------------------------------------------
# Paths
# ---------------------------------------------------------------------------
SCRIPT_PATH="/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/supervisor/aicli-supervisor.sh"
RESOLVE_SH="/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/storage/resolve_paths.sh"
QUEUE_HELPERS_SH="/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/supervisor/queue_helpers.sh"
STORAGE_DIR="/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/storage"
GENERATION_SH="/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/installer/generation.sh"

PIDFILE="/var/run/aicli-supervisor.pid"
TICKFILE="/var/run/aicli-supervisor.tick"
WORKFILE="/var/run/aicli-supervisor.work.json"

# Bug #757: dedicated single-instance lock file. NEVER unlinked (it's on tmpfs,
# so a reboot clears it — which is correct). flock-on-an-fd of this file is the
# ONLY mutex; the pidfile is just the "who is the active PID" record. The lock fd
# ($SUP_LOCK_FD, assigned by `exec {SUP_LOCK_FD}>"$LOCKFILE"` in _do_start) is
# inherited by forked children — the heartbeat subshell and the spawned
# commit_stack.sh/consolidate_layers.sh work children MUST close it (else an
# orphaned child of a crashed supervisor keeps the lock held and no new
# supervisor can take over — the deadlock that v2026.05.12.04 hit and got
# reverted for).
LOCKFILE="/var/run/aicli-supervisor.lock"
SUP_LOCK_FD=""

# Status file lives in tmpfs — read by React UI.
STATUS_DIR="${MOUNT_ROOT}"
STATUSFILE="${STATUS_DIR}/supervisor.status.json"

# Supervisor-specific directories under tmpfs
SUPERVISOR_DIR="${STATUS_DIR}/supervisor"
HALTS_DIR="${SUPERVISOR_DIR}/halts"
CONSOLIDATE_FAILS_DIR="${SUPERVISOR_DIR}/consolidate-fails"
QUEUE_DIR="${SUPERVISOR_DIR}/queue"
# S-08 (#1353): job ledger + deferred-retry holding pen. JOBS_DIR is consumed by
# queue_helpers.sh (sourced below — it honours a pre-set value, same as QUEUE_DIR).
JOBS_DIR="${SUPERVISOR_DIR}/jobs"
JOB_RETRY_DIR="${SUPERVISOR_DIR}/jobs-retry"
ORPHAN_LOCK_DIR="/var/run"

# Bug #55: short-lived smoke-only gate used to observe a deliberately dead
# supervisor without racing page-load/health-poll self-healing. Exact content +
# a 120-second TTL ensure a leaked marker fails open automatically.
SUPPRESS_START_FILE="${AICLI_SUPERVISOR_START_SUPPRESS_FILE:-${SUPERVISOR_DIR}/.health-test-suppress-start}"
SUPPRESS_START_MAGIC="aicli-health-smoke-v1"
SUPPRESS_START_MAX_AGE=120

DAEMON_VERSION="3.2.0"

# Config key — defaults (overridden by sourcing the cfg below)
# WP #748 Phase 1 (A/B/C): raised cadence defaults to reduce Flash wear.
SUPERVISOR_TICK="${supervisor_tick_seconds:-5}"
BAKE_SCHEDULE_MINUTES="${bake_schedule_minutes:-120}"
DIRTY_SOFT_MB="${dirty_threshold_soft_mb:-1024}"
DIRTY_SOFT_PCT="${dirty_threshold_soft_pct:-12.5}"
DIRTY_HARD_MB="${dirty_threshold_hard_mb:-2048}"
DIRTY_HARD_PCT="${dirty_threshold_hard_pct:-25}"
DIRTY_CRITICAL_MB="${dirty_threshold_critical_mb:-4096}"
DIRTY_CRITICAL_PCT="${dirty_threshold_critical_pct:-50}"
EMERGENCY_BAKE_COMP="${emergency_bake_compression:-lz4}"
# S-08 (#1353): total wall-clock budget for a deferred (target_not_mounted /
# bake_lock_held) mount job's requeue-with-backoff before it FAILS + notifies.
# UD devices mount udev-driven up to ~2 min after array start; 300 s covers
# that with margin. cfg key: storage_target_wait_s.
STORAGE_TARGET_WAIT_S="${storage_target_wait_s:-300}"
# S-10 (#1354): retention window for retired layers under <persist>/.graduated/
# after a graduate-to-passthrough migration (the rollback copies). Reaped by
# _op_reconcile once older than this. cfg key: graduated_retention_days.
GRADUATED_RETENTION_DAYS="${graduated_retention_days:-14}"
# #374 (HOME_STORAGE_LIFECYCLE.md "2026-09-30 — the SQLite stage folder"): an
# automatic bake (schedule, dirty pressure) of an entity whose last bake did
# not save waits before the next try: BAKE_BACKOFF_BASE_S after the first miss,
# doubled after each further miss, at most BAKE_BACKOFF_CAP_S. cfg keys:
# bake_backoff_base_seconds, bake_backoff_cap_seconds.
BAKE_BACKOFF_BASE_S="${bake_backoff_base_seconds:-120}"
BAKE_BACKOFF_CAP_S="${bake_backoff_cap_seconds:-1800}"
# PLUGIN_EVENT_LEDGER_AND_SUBSCRIPTIONS.md (2026-09-11): the event ledger's
# circular-log cap, in EVENTS (not chunks — the ledger writes 1 000-event
# chunks; see EventLedger::CHUNK_SIZE). Reaped by _op_reconcile via
# _events_ledger_sweep. cfg key: event_ledger_max_events.
EVENT_LEDGER_MAX_EVENTS="${event_ledger_max_events:-20000}"
# S-10: total wall-clock budget for a deferred graduate job's requeue-with-backoff
# (60→300→600 s capped) before it FAILS + notifies. A graduate legitimately waits
# out long busy sessions, so the cap is 24 h — storage_target_wait_s does NOT apply.
GRADUATE_WAIT_CAP_S=86400
# OP#1381: total wall-clock budget for a deferred USER-INITIATED consolidate/bake
# (reason user_consolidate / user_persist) that keeps deferring mount_busy — the
# overlay is still held open by a live session. Requeued with 15→60→120 s backoff
# until the overlay frees (the last session closes → reconcile/session-close path
# re-enqueues, and this matures the parked retry) or this budget elapses, then it
# FAILS + notifies AND auto-relaunches the closed sessions in the BACKGROUND so the
# user is never stranded waiting for the UI (the close phase already closes the
# sessions itself — it no longer waits for the user to close the workspace — so the
# old "generous 1 h" rationale is obsolete; a stuck consolidate gives up fast and
# restores the user's sessions headlessly). cfg key: user_consolidate_wait_cap_s.
USER_CONSOLIDATE_WAIT_CAP_S="${user_consolidate_wait_cap_s:-180}"
# Phase 5: the old count-based consolidate thresholds (consolidate_layer_threshold_*)
# are gone — home consolidation is now driven by the storagectl `status` policy
# (layers >= consolidate_max_layers-2, or space pressure). See _check_consolidate_policy.

# Notify rate-limit state (in-memory per boot)
_LAST_HARD_NOTIFY=0
_LAST_CRITICAL_NOTIFY=0

# ---------------------------------------------------------------------------
# Source canonical path resolver (provides lifecycle_log, path functions)
# ---------------------------------------------------------------------------
# shellcheck source=../storage/resolve_paths.sh
if [ -f "$RESOLVE_SH" ]; then
    # shellcheck disable=SC1090
    source "$RESOLVE_SH" 2>/dev/null || true
    # SIDE_BY_SIDE_AGENT_INSTALLS.md Phase 3: aicli_gc_agent_generations, for the
    # periodic superseded-version sweep. It needs resolve_paths.sh's agent_*
    # helpers, so it is sourced here, after them, and never before.
    # shellcheck disable=SC1090
    [ -f "$GENERATION_SH" ] && source "$GENERATION_SH" 2>/dev/null || true
else
    lifecycle_log() { true; }
    agent_persist_path() { echo "${PLUGIN_BASE}"; }
    home_persist_path() { echo "${PLUGIN_BASE}/persistence"; }
    manifest_path() { echo "${PLUGIN_BASE}/layer_manifest.json"; }
    zram_upper() { echo "${MOUNT_ROOT}/zram_upper/${1}s/${2}/upper"; }
    home_live_upper() { zram_upper home "${1:-root}"; }
    home_uppers_live() {
        local d u
        for d in "${MOUNT_ROOT}"/zram_upper/homes/*/upper; do
            [ -d "$d" ] || continue
            u="${d%/upper}"; printf '%s\t%s\n' "${u##*/}" "$d"
        done
    }
fi

# _entity_upper_for_supervisor <type> <id> — #372: the upper a bake of this
# entity will read. A home: the upper of its LIVE mount (zram or disk; the
# policy mode is only for a new mount). An agent: its zram upper, as before.
_entity_upper_for_supervisor() {
    if [ "${1:-}" = "home" ]; then
        home_live_upper "${2:-}"
    else
        zram_upper "${1:-}" "${2:-}"
    fi
}

# F6 (WP#1331): the SINGLE manifest writer (reconcile's recovered-layer record).
# shellcheck source=../storage/manifest_write.sh
[ -f "$STORAGE_DIR/manifest_write.sh" ] && { source "$STORAGE_DIR/manifest_write.sh" 2>/dev/null || true; }

# #580 (F3): layer_files_of / layer_name_is_of — the EXACT layer matcher (bob never
# matches bob_smith). Functions only; no side effects on source.
# shellcheck source=../storage/detect_backend.sh
[ -f "$STORAGE_DIR/detect_backend.sh" ] && { source "$STORAGE_DIR/detect_backend.sh" 2>/dev/null || true; }

# ---------------------------------------------------------------------------
# Source queue helpers
# ---------------------------------------------------------------------------
# shellcheck source=queue_helpers.sh
if [ -f "$QUEUE_HELPERS_SH" ]; then
    # shellcheck disable=SC1090
    source "$QUEUE_HELPERS_SH" 2>/dev/null || true
fi

# HOME_BACKUP.md: the home-backup op's step functions (pre-flight re-check,
# close/bake/rsync/verify/manifest/prune/relaunch) live in their own file —
# sourced here (not exec'd) so they share this process's SUPERVISOR_DIR,
# SUP_LOCK_FD, lifecycle_log, and queue_helpers.sh job_ledger_* functions
# without re-deriving any of them.
# shellcheck source=../storage/backup_home.sh
[ -f "$STORAGE_DIR/backup_home.sh" ] && { source "$STORAGE_DIR/backup_home.sh" 2>/dev/null || true; }

# #392: keep a copy of the system log on the flash drive (_syslog_keep_tick).
# Sourced from the folder of this script first, then the installed path.
_SYSLOG_KEEP_SH="$(cd "$(dirname "${BASH_SOURCE[0]}")" 2>/dev/null && pwd)/syslog-keep.sh"
[ -f "$_SYSLOG_KEEP_SH" ] || _SYSLOG_KEEP_SH="/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/supervisor/syslog-keep.sh"
# shellcheck source=syslog-keep.sh
[ -f "$_SYSLOG_KEEP_SH" ] && { source "$_SYSLOG_KEEP_SH" 2>/dev/null || true; }

# #393: warn early when the boot disk fills (_pool_space_tick).
_POOL_SPACE_SH="$(cd "$(dirname "${BASH_SOURCE[0]}")" 2>/dev/null && pwd)/pool-space.sh"
[ -f "$_POOL_SPACE_SH" ] || _POOL_SPACE_SH="/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/supervisor/pool-space.sh"
# shellcheck source=pool-space.sh
[ -f "$_POOL_SPACE_SH" ] && { source "$_POOL_SPACE_SH" 2>/dev/null || true; }

# ---------------------------------------------------------------------------
# Logging helpers (stderr only — stdout is reserved for --status JSON)
# ---------------------------------------------------------------------------
_log() {
    local level="$1"; shift
    printf '%s [%s] [Supervisor] %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$level" "$*" >&2
}
log_info()  { _log INFO  "$@"; }
log_warn()  { _log WARN  "$@"; }
log_error() { _log ERROR "$@"; }

# _supervisor_start_suppressed — true only for a fresh, exact smoke marker.
# A stale/invalid marker is removed and cannot strand production self-healing.
_supervisor_start_suppressed() {
    [ -f "$SUPPRESS_START_FILE" ] || return 1
    local marker age now mtime
    marker="$(cat "$SUPPRESS_START_FILE" 2>/dev/null || true)"
    now=$(date +%s)
    mtime=$(stat -c '%Y' "$SUPPRESS_START_FILE" 2>/dev/null || echo 0)
    age=$(( now - mtime ))
    if [ "$marker" = "$SUPPRESS_START_MAGIC" ] && [ "$age" -ge 0 ] \
       && [ "$age" -le "$SUPPRESS_START_MAX_AGE" ]; then
        return 0
    fi
    rm -f "$SUPPRESS_START_FILE" 2>/dev/null || true
    return 1
}

# ---------------------------------------------------------------------------
# Atomic JSON write helper
# Writes content atomically: tmp file -> fsync -> rename
# Usage: _atomic_json_write <dest_path> <json_content>
# ---------------------------------------------------------------------------
_atomic_json_write() {
    local dest="$1"
    local json="$2"
    local tmp="${dest}.tmp.$$.$(date +%s)"
    local dir
    dir="$(dirname "$dest")"
    [ -d "$dir" ] || mkdir -p "$dir" 2>/dev/null

    printf '%s\n' "$json" > "$tmp" 2>/dev/null || return 1
    sync "$tmp" 2>/dev/null || sync 2>/dev/null || true
    mv -f "$tmp" "$dest" 2>/dev/null || { rm -f "$tmp" 2>/dev/null; return 1; }
    return 0
}

# ---------------------------------------------------------------------------
# Build the idle work-state JSON
# ---------------------------------------------------------------------------
_idle_work_json() {
    local queue_depth="${1:-0}"
    local last_completed="${2:-null}"
    printf '{"state":"idle","op":null,"op_kind":null,"entity":null,"op_started_at":null,"op_max_duration_s":null,"child_pid":null,"queue_depth":%d,"last_completed_at":%s,"errors":[]}' \
        "$queue_depth" "$last_completed"
}

# ---------------------------------------------------------------------------
# Build the running work-state JSON
# ---------------------------------------------------------------------------
_running_work_json() {
    local op="$1"
    local entity="$2"
    local child_pid="$3"
    local started_at="$4"
    local max_dur="$5"
    local queue_depth="${6:-0}"
    printf '{"state":"running","op":"%s","op_kind":null,"entity":"%s","op_started_at":%d,"op_max_duration_s":%d,"child_pid":%s,"queue_depth":%d,"last_completed_at":null,"errors":[]}' \
        "$op" "$entity" "$started_at" "$max_dur" "$child_pid" "$queue_depth"
}

# ---------------------------------------------------------------------------
# Build the supervisor status JSON (written to STATUSFILE on state changes)
# ---------------------------------------------------------------------------
_status_json() {
    local state="${1:-idle}"
    local op="${2:-null}"
    local entity="${3:-null}"
    local queue="${4:-0}"
    local last_completed="${5:-null}"
    local now
    now="$(date +%s)"

    local op_json="null"
    [ "$op" != "null" ] && op_json="\"${op}\""
    local entity_json="null"
    [ "$entity" != "null" ] && entity_json="\"${entity}\""

    printf '{"daemon_version":"%s","state":"%s","op":%s,"entity":%s,"queue_depth":%d,"last_completed_at":%s,"tick_at":%d,"errors":[]}' \
        "$DAEMON_VERSION" "$state" "$op_json" "$entity_json" "$queue" "$last_completed" "$now"
}

# ---------------------------------------------------------------------------
# PID file helpers
# ---------------------------------------------------------------------------
_read_pidfile() {
    [ -f "$PIDFILE" ] || return 1
    local pid
    pid="$(cat "$PIDFILE" 2>/dev/null)" || return 1
    [ -n "$pid" ] || return 1
    echo "$pid"
}

_pid_alive() {
    local pid="$1"
    kill -0 "$pid" 2>/dev/null
}

_pidfile_valid() {
    local pid
    pid="$(_read_pidfile)" || return 1
    _pid_alive "$pid" || return 1
    local cmdline
    cmdline="$(tr '\0' ' ' < "/proc/$pid/cmdline" 2>/dev/null)" || return 1
    echo "$cmdline" | grep -qF "$SCRIPT_PATH" || return 1
    return 0
}

# ---------------------------------------------------------------------------
# Halt file helpers
# ---------------------------------------------------------------------------
# _halt_path <entity> [kind]
_halt_path() {
    local entity="${1:-}"
    local kind="${2:-}"
    local safe_entity
    safe_entity=$(printf '%s' "$entity" | tr '/ ' '__')
    if [ -n "$kind" ]; then
        echo "${HALTS_DIR}/${safe_entity}:${kind}"
    else
        echo "${HALTS_DIR}/${safe_entity}"
    fi
}

_write_halt() {
    local entity="${1:-}"
    local kind="${2:-}"
    local reason="${3:-unknown}"
    local path
    path="$(_halt_path "$entity" "$kind")"
    mkdir -p "$HALTS_DIR" 2>/dev/null || true
    printf '%s\n' "$reason" > "$path" 2>/dev/null || true
}

_halt_exists() {
    local entity="${1:-}"
    local kind="${2:-}"
    local path
    path="$(_halt_path "$entity" "$kind")"
    [ -f "$path" ]
}

# _entity_halt_blocks_op <entity> <op> — true when a halt of the entity must stop this op (#1147).
# Halts are written as <entity>:<kind>, so a check of the bare name alone never sees a real halt.
#   corrupt_layers, path_drift   the saved layers are not trusted: bake, consolidate, graduate, backup
#                                and restore are skipped
#   consolidate-disabled         stops only consolidate (two merges failed), nothing else
#   a bare <entity> marker       an old-style halt: stops every op, as before
_entity_halt_blocks_op() {
    local entity="${1:-}" op="${2:-}"
    _halt_exists "$entity" && return 0
    case "$op" in
        bake|consolidate|graduate|backup|restore)
            _halt_exists "$entity" "corrupt_layers" && return 0
            _halt_exists "$entity" "path_drift" && return 0
            ;;
    esac
    if [ "$op" = "consolidate" ]; then
        _halt_exists "$entity" "consolidate-disabled" && return 0
    fi
    return 1
}

# _halt_gate_blocks <entity> <op> <reason> — true when a queued op is skipped because of a halt.
# A person's own click on consolidate or persist always runs. The reason user_halt_retry lets only the
# op haltretry run (the layer check of a halted entity); it opens nothing else.
_halt_gate_blocks() {
    local entity="${1:-}" op="${2:-}" reason="${3:-}"
    case "$reason" in
        user_consolidate|user_persist) return 1 ;;
    esac
    if [ "$reason" = "user_halt_retry" ] && [ "$op" = "haltretry" ]; then
        return 1
    fi
    _entity_halt_blocks_op "$entity" "$op"
}

# ---------------------------------------------------------------------------
# Notification helper
# Rate-limit: one notification per (entity, event) per boot.
# The rate-limit file is ${MOUNT_ROOT}/supervisor/.notified/<key>
# ---------------------------------------------------------------------------
_NOTIFIED_DIR="${SUPERVISOR_DIR}/.notified"

# _op_plain_name <op> — the name of a storage job for a notice text (#1315). A code word never reaches a person.
_op_plain_name() {
    case "${1:-}" in
        bake|persist)  printf 'save of changes' ;;
        consolidate)   printf 'storage tidy-up' ;;
        graduate)      printf 'move to plain folders' ;;
        backup)        printf 'backup' ;;
        restore)       printf 'restore' ;;
        mount)         printf 'storage mount' ;;
        *)             printf 'storage job' ;;
    esac
}

_supervisor_notify() {
    local severity="${1:-warning}"  # warning or critical
    local subject="${2:-AICliAgents Supervisor}"
    local message="${3:-}"
    local rate_key="${4:-}"         # unique key for per-boot rate-limit
    local rate_limit_seconds="${5:-3600}"  # default: 1 per hour
    local link="${6:-}"             # optional page address: a click on the notice opens it (notify -l)
    local notice_key="${7:-}"       # #1310: the key of the notice in the router table (docs/specs/NOTICE_ROUTING.md)

    mkdir -p "$_NOTIFIED_DIR" 2>/dev/null || true

    if [ -n "$rate_key" ]; then
        # Sanitise: replace '/' with '_' so entity IDs (e.g. home/smokeuser)
        # don't create sub-directories under _NOTIFIED_DIR that were never mkdir'd.
        local sanitised_key="${rate_key//\//_}"
        local notified_file="${_NOTIFIED_DIR}/${sanitised_key}"
        if [ -f "$notified_file" ]; then
            local last_notify
            last_notify=$(cat "$notified_file" 2>/dev/null || echo 0)
            local now
            now=$(date +%s)
            local age=$(( now - last_notify ))
            if [ "$age" -lt "$rate_limit_seconds" ]; then
                return 0  # rate-limited
            fi
        fi
        date +%s > "$notified_file" || _log "WARN" "_supervisor_notify: failed to write rate-limit file $notified_file"
    fi

    # #1310: one router decides the push (the server setting notice_push_level) and writes the sticky
    # tray notice. #1319: the importance map and the -d text rules live in resolve_paths.sh.
    aicli_notice_send "$notice_key" "$severity" "$subject" "$message" "$link" "$rate_key"

    lifecycle_log "info" "supervisor" "notification_fired" \
        "{\"severity\":\"$severity\",\"subject\":\"$subject\",\"rate_key\":\"$rate_key\"}" 2>/dev/null || true
}

# ---------------------------------------------------------------------------
# Consolidate failure counter helpers
# ---------------------------------------------------------------------------
_consolidate_fail_path() {
    local entity="${1:-}"
    local safe_entity
    safe_entity=$(printf '%s' "$entity" | tr '/ ' '__')
    echo "${CONSOLIDATE_FAILS_DIR}/${safe_entity}"
}

_consolidate_fail_count() {
    local entity="${1:-}"
    local path
    path="$(_consolidate_fail_path "$entity")"
    if [ -f "$path" ]; then
        cat "$path" 2>/dev/null || echo 0
    else
        echo 0
    fi
}

_consolidate_fail_increment() {
    local entity="${1:-}"
    local path
    path="$(_consolidate_fail_path "$entity")"
    mkdir -p "$CONSOLIDATE_FAILS_DIR" 2>/dev/null || true
    local count
    count=$(_consolidate_fail_count "$entity")
    count=$(( count + 1 ))
    printf '%d\n' "$count" > "$path" 2>/dev/null || true
    echo "$count"
}

_consolidate_fail_reset() {
    local entity="${1:-}"
    local path
    path="$(_consolidate_fail_path "$entity")"
    rm -f "$path" 2>/dev/null || true
}

# ---------------------------------------------------------------------------
# Manifest reader helpers (bash — reads JSON without jq)
# ---------------------------------------------------------------------------

# _manifest_read <mpath>
# S-04 (#1352): single read seam for the grep-based helpers below — prefers the
# SHARED-locked read (manifest_read_locked from manifest_write.sh, sourced above)
# so reconcile/escalation never observe a torn mid-write manifest; plain cat
# fallback when the helper is unavailable (degraded source) — never blocking.
_manifest_read() {
    local mpath="${1:-}"
    [ -f "$mpath" ] || return 0
    if declare -f manifest_read_locked >/dev/null 2>&1; then
        manifest_read_locked "$mpath" 2>/dev/null || true
    else
        cat "$mpath" 2>/dev/null || true
    fi
}

# Does one immutable manifest snapshot still contain this exact entity?
# Reconcile captures its entity list before taking per-entity locks. A wipe may
# legitimately remove an entity while reconcile waits, so every entity must be
# re-confirmed from a fresh locked snapshot before expected layers are checked.
_manifest_has_entity() {
    local entity="${1:-}" manifest_json="${2:-}"
    [ -n "$entity" ] && [ -n "$manifest_json" ] || return 1
    printf '%s' "$manifest_json" | php -d display_errors=0 -r '
        $m = json_decode(stream_get_contents(STDIN), true);
        exit(is_array($m) && array_key_exists($argv[1], $m["entities"] ?? []) ? 0 : 1);
    ' "$entity" 2>/dev/null
}

# _manifest_get_entities
# Echoes a newline-separated list of entity keys from the manifest.
_manifest_get_entities() {
    local mpath
    mpath="$(manifest_path 2>/dev/null || echo "${PLUGIN_BASE}/layer_manifest.json")"
    [ -f "$mpath" ] || return 0
    # Extract entity keys from JSON: "home/root": { ... }
    _manifest_read "$mpath" | grep -oP '(?<="entities"\s{0,4}:\s{0,4}\{)[^}]*' 2>/dev/null | \
        grep -oP '"[^"]+"\s*:' 2>/dev/null | \
        tr -d '":' | \
        tr -d ' ' | \
        grep -v '^$' || true
}

# _manifest_entity_layers <entity>
# Echoes a newline-separated list of filenames from the manifest for the entity.
_manifest_entity_layers() {
    local entity="${1:-}"
    local mpath
    mpath="$(manifest_path 2>/dev/null || echo "${PLUGIN_BASE}/layer_manifest.json")"
    [ -f "$mpath" ] || return 0
    # Extract filenames from expected_layers for this entity
    # Look for the entity block and extract filenames
    local in_entity=0
    local depth=0
    # Simple extraction: after entity key, grab filename values
    _manifest_read "$mpath" | grep -oP "\"filename\":\s*\"\K[^\"]*" 2>/dev/null | head -100 || true
}

# _manifest_entity_persist_path <entity> [manifest_json]
#
# When a snapshot is supplied, read from that exact snapshot. Reconcile takes one
# shared-locked snapshot per pass so the entity list, persistence path, filenames,
# and hashes can never come from different manifest generations.
_manifest_entity_persist_path() {
    local entity="${1:-}"
    local manifest_json="${2:-}"
    if [ -z "$manifest_json" ]; then
        local mpath
        mpath="$(manifest_path 2>/dev/null || echo "${PLUGIN_BASE}/layer_manifest.json")"
        [ -f "$mpath" ] || return 0
        manifest_json="$(_manifest_read "$mpath")"
    fi
    [ -n "$manifest_json" ] || return 0
    printf '%s' "$manifest_json" | php -d display_errors=0 -r '
        $m = json_decode(stream_get_contents(STDIN), true);
        $path = $m["entities"][$argv[1]]["current_persistence_path"] ?? "";
        if (is_string($path)) echo $path;
    ' "$entity" 2>/dev/null || true
}

# _manifest_entity_layer_records <entity> <manifest_json>
# Emits filename<TAB>sha256 from one entity in one immutable manifest snapshot.
# This replaces the old regex lookup, which independently re-read the live
# manifest for every layer and could pair a disk hash with a different manifest
# generation.
_manifest_entity_layer_records() {
    local entity="${1:-}"
    local manifest_json="${2:-}"
    [ -n "$manifest_json" ] || return 0
    printf '%s' "$manifest_json" | php -d display_errors=0 -r '
        $m = json_decode(stream_get_contents(STDIN), true);
        foreach (($m["entities"][$argv[1]]["expected_layers"] ?? []) as $layer) {
            $filename = $layer["filename"] ?? "";
            $sha256 = $layer["sha256"] ?? "";
            if (is_string($filename) && $filename !== "" && strpos($filename, "\t") === false) {
                echo $filename, "\t", (is_string($sha256) ? $sha256 : ""), PHP_EOL;
            }
        }
    ' "$entity" 2>/dev/null || true
}

# _verify_layer_sha256 <path> <expected_sha256>
# Return 0=verified, 1=confirmed stable mismatch, 2=inconclusive/transient.
#
# A mismatch is destructive evidence: it creates a persistent storage halt. Do
# not accept one read as proof. Pin the file identity (device, inode, size,
# mtime, ctime) around the read, then repeat a mismatching hash. Only two equal
# mismatches against one stable identity are confirmed corruption. This filters
# transient reads and makes a concurrently replaced layer an explicit retry,
# rather than falsely accusing the replacement of corruption.
_verify_layer_sha256() {
    local path="${1:-}"
    local expected="${2:-}"
    _LAYER_VERIFY_ACTUAL=""
    _LAYER_VERIFY_IDENTITY=""

    [ -f "$path" ] && [ -n "$expected" ] || return 2

    local identity_before identity_after identity_final actual_first actual_second
    identity_before=$(stat -Lc '%d:%i:%s:%Y:%Z' "$path" 2>/dev/null) || return 2
    actual_first=$(sha256sum "$path" 2>/dev/null | awk '{print $1}') || return 2
    identity_after=$(stat -Lc '%d:%i:%s:%Y:%Z' "$path" 2>/dev/null) || return 2
    _LAYER_VERIFY_ACTUAL="$actual_first"
    _LAYER_VERIFY_IDENTITY="$identity_after"

    [ -n "$actual_first" ] || return 2
    [ "$identity_before" = "$identity_after" ] || return 2
    [ "$actual_first" = "$expected" ] && return 0

    actual_second=$(sha256sum "$path" 2>/dev/null | awk '{print $1}') || return 2
    identity_final=$(stat -Lc '%d:%i:%s:%Y:%Z' "$path" 2>/dev/null) || return 2
    _LAYER_VERIFY_ACTUAL="$actual_second"
    _LAYER_VERIFY_IDENTITY="$identity_final"

    [ -n "$actual_second" ] || return 2
    [ "$identity_after" = "$identity_final" ] || return 2
    [ "$actual_second" = "$expected" ] && return 2
    [ "$actual_first" = "$actual_second" ] || return 2
    return 1
}

# ---------------------------------------------------------------------------
# Verified-layer cache (#337 follow-up, smoke 49)
# ---------------------------------------------------------------------------
# _op_reconcile runs on EVERY 5 s tick, and it used to re-hash every flash layer
# every time. With 95 layers (7 GB) on .4 that took ~20 s, so the supervisor
# spent most of its life in sha256sum and a queued job waited ~20 s behind it —
# the release gate's 20 s drain window (smoke 49) failed. A layer is immutable
# once written: re-hash it only when its identity (device, inode, size, mtime,
# ctime) or its expected hash changed, or when its last full verification is
# older than LAYER_VERIFY_MAX_AGE (default 24 h, which still catches silent
# media corruption once a day). The cache lives on tmpfs (cleared at boot), so
# a supervisor restart does not re-hash everything either. Only a VERIFIED
# result (rc 0) is ever cached; a mismatch or an inconclusive read is re-checked
# on the next tick exactly as before.
LAYER_VERIFY_CACHE="${AICLI_LAYER_VERIFY_CACHE:-${SUPERVISOR_DIR}/layer-verify.cache}"
LAYER_VERIFY_MAX_AGE="${AICLI_LAYER_VERIFY_MAX_AGE:-86400}"
declare -A _LAYER_VERIFIED=()
_LAYER_VERIFY_CACHE_LOADED=0

_layer_verify_cache_load() {
    [ "$_LAYER_VERIFY_CACHE_LOADED" = "1" ] && return 0
    _LAYER_VERIFY_CACHE_LOADED=1
    [ -f "$LAYER_VERIFY_CACHE" ] || return 0
    local exp ident epoch path
    while IFS=$'\t' read -r exp ident epoch path; do
        [ -n "$path" ] && [ -n "$exp" ] || continue
        _LAYER_VERIFIED["$path"]="$exp"$'\t'"$ident"$'\t'"$epoch"
    done < "$LAYER_VERIFY_CACHE"
}

_layer_verify_cache_save() {
    local tmp="${LAYER_VERIFY_CACHE}.tmp.$$" p
    mkdir -p "$(dirname "$LAYER_VERIFY_CACHE")" 2>/dev/null || true
    {
        for p in "${!_LAYER_VERIFIED[@]}"; do
            printf '%s\t%s\n' "${_LAYER_VERIFIED[$p]}" "$p"
        done
    } > "$tmp" 2>/dev/null && mv -f "$tmp" "$LAYER_VERIFY_CACHE" 2>/dev/null || rm -f "$tmp" 2>/dev/null
    return 0
}

# _verify_layer_cached <path> <expected_sha256> — same return codes as
# _verify_layer_sha256; returns 0 without reading the file when a fresh
# verification of this exact identity and expected hash is cached.
_verify_layer_cached() {
    local path="${1:-}" expected="${2:-}" ident entry now
    _layer_verify_cache_load
    ident=$(stat -Lc '%d:%i:%s:%Y:%Z' "$path" 2>/dev/null) || ident=""
    now=$(date +%s)
    entry="${_LAYER_VERIFIED[$path]:-}"
    if [ -n "$ident" ] && [ -n "$entry" ]; then
        local c_exp c_ident c_epoch
        IFS=$'\t' read -r c_exp c_ident c_epoch <<<"$entry"
        if [ "$c_exp" = "$expected" ] && [ "$c_ident" = "$ident" ] \
           && [ $(( now - ${c_epoch:-0} )) -lt "$LAYER_VERIFY_MAX_AGE" ]; then
            _LAYER_VERIFY_ACTUAL="$expected"
            _LAYER_VERIFY_IDENTITY="$ident"
            return 0
        fi
    fi
    _verify_layer_sha256 "$path" "$expected"
    local rc=$?
    if [ "$rc" -eq 0 ] && [ -n "$_LAYER_VERIFY_IDENTITY" ]; then
        _LAYER_VERIFIED["$path"]="$expected"$'\t'"$_LAYER_VERIFY_IDENTITY"$'\t'"$now"
        _layer_verify_cache_save
    else
        unset '_LAYER_VERIFIED[$path]'
    fi
    return "$rc"
}

# _manifest_last_known_good <entity>
_manifest_last_known_good() {
    local entity="${1:-}"
    local mpath
    mpath="$(manifest_path 2>/dev/null || echo "${PLUGIN_BASE}/layer_manifest.json")"
    [ -f "$mpath" ] || return 0
    _manifest_read "$mpath" | grep -A10 "\"${entity}\"" 2>/dev/null | \
        grep -oP '"last_known_good_at":\s*"\K[^"]*' | head -1 || true
}

# ---------------------------------------------------------------------------
# Layer file glob helper
# ---------------------------------------------------------------------------
_glob_layers() {
    local type="${1:-}"
    local id="${2:-}"
    local persist_path="${3:-}"
    [ -d "$persist_path" ] || return 0
    local safe_id
    safe_id=$(printf '%s' "$id" | sed 's/[^A-Za-z0-9._-]/_/g')
    # #580 (F3): exact matcher. A prefix glob let "bob" claim bob_smith's layers.
    local found
    if ! declare -f layer_files_of >/dev/null 2>&1; then
        # Matcher file missing (broken install): never report "no layers" — that halts.
        shopt -s nullglob
        local files=("$persist_path/${type}_${safe_id}_"*.sqsh)
        shopt -u nullglob
        for f in "${files[@]:-}"; do [ -f "$f" ] && echo "$f"; done
        return 0
    fi
    found="$(layer_files_of "$persist_path" "$type" "$id")"
    if [ -z "$found" ] && [ "$safe_id" != "$id" ]; then
        found="$(layer_files_of "$persist_path" "$type" "$safe_id")"
    fi
    while IFS= read -r f; do
        [ -n "$f" ] && [ -f "$f" ] && echo "$f"
    done <<< "$found"
}

# F1 (WP#1325): echo ONLY the contents of the intent's "delete":[ ... ] array, so a
# membership test can't match the "keep" field. The supervisor does not source
# common.sh; this MUST mirror common.sh _intent_delete_segment. Layer basenames
# never contain '[' or ']'.
_intent_delete_segment() {
    case "$1" in
        *'"delete":['*) : ;;
        *) return 0 ;;
    esac
    local _seg="${1#*\"delete\":[}"
    printf '%s' "${_seg%%]*}"
}

# _intent_keep_name <intent_json> — the intent's "keep" layer basename ("" if none).
_intent_keep_name() {
    printf '%s' "$1" | grep -oE '"keep":"[^"]*"' | head -1 | cut -d'"' -f4
}

# _intent_old_layer_is_dead <intent_json> <layer_basename> <persist_path> [manifest_layer...]
# 0 when the intent's delete plan names <layer_basename>, its keep layer is in the
# manifest list given and is on disk. Then the old layer holds only data the keep
# layer already has (or data deleted before the merge) and must not be recorded
# again. A graduate intent (keep "") never matches. (#595, R-017)
_intent_old_layer_is_dead() {
    local json="$1" name="$2" persist="$3"; shift 3
    local keep m
    keep="$(_intent_keep_name "$json")"
    [ -n "$keep" ] || return 1
    case "$(_intent_delete_segment "$json")" in *"\"$name\""*) : ;; *) return 1 ;; esac
    [ -f "${persist%/}/$keep" ] || return 1
    for m in "$@"; do [ "$m" = "$keep" ] && return 0; done
    return 1
}

# _intent_plan_complete <intent_json> <persist_path> [manifest_layer...]
# 0 when the intent has a keep layer that is in the manifest list and on disk and
# no layer of its delete plan is left on disk. (#595, R-017)
_intent_plan_complete() {
    local json="$1" persist="$2"; shift 2
    local keep m ok=0 bn
    keep="$(_intent_keep_name "$json")"
    [ -n "$keep" ] || return 1
    case "$json" in *'"delete":['*) : ;; *) return 1 ;; esac
    [ -f "${persist%/}/$keep" ] || return 1
    for m in "$@"; do [ "$m" = "$keep" ] && ok=1; done
    [ "$ok" -eq 1 ] || return 1
    while IFS= read -r bn; do
        [ -n "$bn" ] || continue
        [ -e "${persist%/}/$bn" ] && return 1
    done < <(_intent_delete_segment "$json" | grep -oE '"[^"]+"' | tr -d '"')
    return 0
}

# _reconcile_finish_intent <entity> <persist_path> <intent_json> <intent_file> [manifest_layer...]
# #595 (R-017): an interrupted consolidate leaves its write-ahead intent, the new
# layer in the manifest and some old layers on disk. Each old layer the delete
# plan names is dead data: retire it (the next check would otherwise record it
# again and bring its deleted files back). When the plan is complete, clear the
# intent. Returns 0 when it changed anything (the caller lists the disk again).
# The caller holds the per-entity storage lock.
_reconcile_finish_intent() {
    local entity="$1" persist="$2" json="$3" ifile="$4"; shift 4
    local type="${entity%%/*}" id="${entity#*/}" f bn changed=1
    while IFS= read -r f; do
        [ -n "$f" ] || continue
        bn="$(basename "$f")"
        _intent_old_layer_is_dead "$json" "$bn" "$persist" "$@" || continue
        # Only a layer the manifest does not name (the caller's list is the manifest).
        local listed=0 m
        for m in "$@"; do [ "$m" = "$bn" ] && listed=1; done
        [ "$listed" -eq 0 ] || continue
        log_info "Reconcile: leftover old layer $bn of an interrupted $entity merge — finishing the delete (write-ahead intent)"
        ( source "${AICLI_STORAGE_COMMON_SH:-${STORAGE_DIR}/common.sh}" >/dev/null 2>&1 \
            && layer_retire_file "$f" "${MOUNT_ROOT}/mnt/${bn%.sqsh}" ) || true
        lifecycle_log "info" "supervisor" "reconcile_intent_delete_finished" \
            "{\"entity\":\"$entity\",\"filename\":\"$bn\"}" 2>/dev/null || true
        changed=0
    done < <(_glob_layers "$type" "$id" "$persist" 2>/dev/null)
    if _intent_plan_complete "$json" "$persist" "$@"; then
        rm -f "$ifile" 2>/dev/null || true
        log_info "Reconcile: write-ahead intent of $entity is complete — cleared"
        lifecycle_log "info" "supervisor" "reconcile_intent_cleared" \
            "{\"entity\":\"$entity\"}" 2>/dev/null || true
        changed=0
    fi
    return "$changed"
}

# ---------------------------------------------------------------------------
# Op max duration calculation
# ---------------------------------------------------------------------------
_bake_max_duration() {
    local upper_dir="${1:-}"
    local du_bytes=0
    if [ -d "$upper_dir" ]; then
        du_bytes=$(du -sb "$upper_dir" 2>/dev/null | awk '{print $1}' || echo 0)
    fi
    local threshold=$(( 100 * 1024 * 1024 ))  # 100 MB
    if [ "$du_bytes" -ge "$threshold" ]; then
        echo 1800  # 30 min for large delta
    else
        echo 600   # 10 min for small delta
    fi
}

_consolidate_max_duration() {
    local persist_path="${1:-}"
    local type="${2:-}"
    local id="${3:-}"
    local du_bytes=0
    if [ -d "$persist_path" ]; then
        du_bytes=$(du -sb "$persist_path" 2>/dev/null | awk '{print $1}' || echo 0)
    fi
    local threshold=$(( 500 * 1024 * 1024 ))  # 500 MB
    if [ "$du_bytes" -ge "$threshold" ]; then
        echo 7200  # 2 h for large
    else
        echo 3600  # 1 h for small
    fi
}

# ---------------------------------------------------------------------------
# TERM/INT signal handler
# ---------------------------------------------------------------------------
_STOPPING=0
# Wake flag — set by SIGUSR1 (SupervisorService::wake(), sent from the session-
# close path) so the inter-tick sleep breaks early and the deferred-consolidate
# resume check runs the MOMENT a workspace closes instead of up to one full tick
# (5 s) later. Idempotent: many closes in a row just keep it set.
_WAKE=0
_HEARTBEAT_PID=""
_CHILD_PID=""
_CHILD_OP=""
_CHILD_ENTITY=""
_CHILD_STARTED_AT=0
_CHILD_MAX_DURATION=0
# #581: seconds a stopped op gets to clean up (TERM) before KILL. Backup and restore
# run a cleanup trap that opens the closed sessions again, so they get longer.
_op_term_grace() {
    case "${_CHILD_OP:-}" in backup|restore) echo 120 ;; *) echo 10 ;; esac
}
_LAST_COMPLETED_AT="null"
# S-08 (#1353): the LAST op handler's child exit code + (mount) defer reason —
# consumed by the job-ledger finaliser in _work_tick. The handlers keep their
# own logging/escalation behaviour unchanged; these are additive records.
_OP_EXIT=""
_OP_DEFER_REASON=""
# H1 fix: carries req_job from the dispatch loop into _op_consolidate's
# success/failure callsites so _clear/_relaunch can read the epoch from the
# ledger (keyed by job_id) instead of a per-entity sidecar.
_CURRENT_JOB_ID=""
# R-025 (#603): the tracked job this supervisor runs right now (any op). The
# orphan sweep never ends this one.
_RUNNING_JOB_ID=""

_on_term() {
    _STOPPING=1
}

# SIGUSR1 = "wake now". Sent to the MAIN supervisor pid only (never the process
# group — the heartbeat subshell has no trap and would take the default-kill).
_on_wake() {
    _WAKE=1
}

# Re-assert pidfile ownership. The live supervisor holds the single-instance
# lock, so $$ is the canonical owner. If the pidfile was removed or now names a
# different PID (observed when a hot-swap upgrade's "stop old supervisor" step
# raced this instance's start and deleted the pidfile), rewrite it. Without this
# the pidfile-based backstop (SupervisorService::isRunning + the _do_start fast
# path) can't see the live supervisor and respawns it endlessly — a respawn
# storm, amplified by every open workspace's status poll. Called each work tick
# so a transient loss self-corrects within one tick instead of becoming a storm.
# Test: tests/unit/supervisor_pidfile_selfheal_test.sh.
# _write_pidfile — atomically (tmp + rename) record $$ as the pidfile owner.
# OP#1381: a plain `printf >$PIDFILE` truncates-then-writes; if the process is
# killed between truncate and write the pidfile is left EMPTY — the exact wedged
# state observed on .4 (2 procs, empty pidfile, empty status). rename is atomic on
# the same tmpfs, so a reader never sees a half-written/empty pidfile. We hold the
# single-instance lock, so we are the only legitimate writer; the .tmp name is
# PID-suffixed so even a racing loser (which never reaches here) couldn't collide.
_write_pidfile() {
    local tmp="${PIDFILE}.tmp.$$"
    printf '%d\n' "$$" > "$tmp" 2>/dev/null || return 1
    mv -f "$tmp" "$PIDFILE" 2>/dev/null || { rm -f "$tmp" 2>/dev/null; return 1; }
    return 0
}

_ensure_pidfile() {
    if [ ! -f "$PIDFILE" ] || [ "$(cat "$PIDFILE" 2>/dev/null)" != "$$" ]; then
        _write_pidfile
    fi
}

# ---------------------------------------------------------------------------
# Heartbeat loop — runs as a background subshell, independent of work loop
# ---------------------------------------------------------------------------
_run_heartbeat() {
    # CRITICAL (Bug #757): drop the inherited single-instance lock fd so an
    # orphaned heartbeat (its parent supervisor crashed) does NOT keep the lock
    # held — a fresh `start` must be able to acquire it and take over. This is
    # exactly what the reverted v2026.05.12.04 flock attempt missed.
    [ -n "${SUP_LOCK_FD:-}" ] && exec {SUP_LOCK_FD}>&- 2>/dev/null
    while true; do
        touch "$TICKFILE" 2>/dev/null || true
        sleep 5
    done
}

# ---------------------------------------------------------------------------
# #581: stop an op child AND everything it started. Each op child leads its own
# process group (set -m at the spawn), so one signal to -PID reaches rsync,
# storagectl and the other grandchildren. Signalling only the direct child left
# them running as orphans. TERM first, then KILL when the leader is still alive
# after <grace> seconds. The leader's own TERM trap (backup and restore) removes
# the partial snapshot and opens the closed sessions again within the grace.
# ---------------------------------------------------------------------------
_terminate_op_tree() {
    local pid="$1" grace="${2:-10}" waited=0
    kill -TERM -- "-$pid" 2>/dev/null || true
    kill -TERM "$pid" 2>/dev/null || true
    while [ "$waited" -lt "$grace" ]; do
        _pid_alive "$pid" || return 0
        sleep 1
        waited=$(( waited + 1 ))
    done
    if _pid_alive "$pid" 2>/dev/null; then
        kill -KILL -- "-$pid" 2>/dev/null || true
        kill -KILL "$pid" 2>/dev/null || true
    fi
    return 0
}

# ---------------------------------------------------------------------------
# Watchdog: check if current child has exceeded its duration ceiling
# ---------------------------------------------------------------------------
_watchdog_check_child() {
    [ -n "$_CHILD_PID" ] || return 0
    _pid_alive "$_CHILD_PID" || return 0
    [ "$_CHILD_MAX_DURATION" -gt 0 ] || return 0

    local now
    now=$(date +%s)
    local elapsed=$(( now - _CHILD_STARTED_AT ))

    if [ "$elapsed" -gt "$_CHILD_MAX_DURATION" ]; then
        log_warn "Op $_CHILD_OP for $_CHILD_ENTITY exceeded ceiling (${elapsed}s > ${_CHILD_MAX_DURATION}s). Sending TERM."
        lifecycle_log "warn" "supervisor" "op_exceeded_ceiling" \
            "{\"op\":\"$_CHILD_OP\",\"entity\":\"$_CHILD_ENTITY\",\"elapsed\":$elapsed,\"ceiling\":$_CHILD_MAX_DURATION}" 2>/dev/null || true

        _terminate_op_tree "$_CHILD_PID" "$(_op_term_grace)"

        local _lbl _opw _mins
        _lbl="$(aicli_entity_label "$_CHILD_ENTITY")"
        _opw="$(_op_plain_name "$_CHILD_OP")"
        _mins="$(aicli_minutes_text "$elapsed")"
        _supervisor_notify "warning" "AICliAgents: the ${_opw} for ${_lbl} took too long" \
            "The ${_opw} for ${_lbl} ran for ${_mins}. That is longer than its time limit, so the plugin stopped it before it finished. Try it again from the Storage tab. Check the debug log if this comes again." \
            "op_timeout_${_CHILD_ENTITY}_${_CHILD_OP}" 3600 "" "op_timeout"

        if [ "$_CHILD_OP" = "consolidate" ]; then
            local count
            count=$(_consolidate_fail_increment "$_CHILD_ENTITY")
            lifecycle_log "warn" "supervisor" "consolidate_kill_counted" \
                "{\"entity\":\"$_CHILD_ENTITY\",\"fail_count\":$count}" 2>/dev/null || true
            if [ "$count" -ge 2 ]; then
                _write_halt "$_CHILD_ENTITY" "consolidate-disabled" "Two consecutive consolidate kills"
                _supervisor_notify "critical" "AICliAgents: the automatic storage tidy-up for ${_lbl} is paused" \
                    "The storage tidy-up for ${_lbl} failed twice, so the plugin paused it. Without tidy-ups the saved layers keep growing and use more of the boot disk. Open the Storage tab and run the tidy-up by hand to start it again." \
                    "consolidate_disabled_${_CHILD_ENTITY}" 86400 "" "consolidation_disabled"
                lifecycle_log "critical" "supervisor" "consolidate_auto_disabled" \
                    "{\"entity\":\"$_CHILD_ENTITY\",\"fail_count\":$count}" 2>/dev/null || true
            fi
        fi

        _CHILD_PID=""
        _CHILD_OP=""
        _CHILD_ENTITY=""
    fi
}

# ---------------------------------------------------------------------------
# Reconcile handler
# Runs unconditionally at the top of every tick.
# Budget: op_max_duration_s=30 (we don't spawn a child — must complete inline)
# ---------------------------------------------------------------------------
# ---------------------------------------------------------------------------
# #175: reap an op child without mistaking a trapped signal for its exit.
# The supervisor traps USR1 ("wake now" — SupervisorService::wake()). A signal
# arriving while an op handler is blocked in `wait` makes wait return
# 128+signum WITH THE CHILD STILL RUNNING. The handlers recorded that (138)
# as the child's exit code — on 2026-09-04 a live home bake was declared
# bake_failed while it completed minutes later, the fail counter moved toward
# auto-disabling consolidation, and the orphaned child ran on concurrently,
# invisible to the watchdog (the handler clears _CHILD_PID after "failure").
# Loop until the child is actually gone, and enforce the op ceiling INLINE via
# _watchdog_check_child — the tick-start watchdog can never fire while the
# loop is blocked here, so this is the only place the ceiling can act.
# Result lands in _WAIT_OP_RC (not stdout: a $() subshell could not `wait`
# for the parent's child).
_WAIT_OP_RC=0
_wait_op_child() {
    local child_pid="$1"
    local rc
    while :; do
        wait "$child_pid" 2>/dev/null
        rc=$?
        if [ "$rc" -le 128 ] || ! _pid_alive "$child_pid" 2>/dev/null; then
            _WAIT_OP_RC="$rc"
            return 0
        fi
        # Trapped-signal interruption; the child is still alive. Enforce the
        # ceiling (TERM→KILL + notify when exceeded; no-op below it), then
        # resume waiting for the real exit.
        _watchdog_check_child
    done
}

# ---------------------------------------------------------------------------
# #174: per-entity reconcile log de-duplication. The reconcile pass runs every
# tick (~7 s) and used to log an identical per-entity status line each time —
# thousands of reconcile_ok / reconcile_halt_persisted / reconcile_skipped_locked
# lines a day that buried real events. Emit only on STATE CHANGE per
# (event, entity), plus a proof-of-life re-emit at most hourly carrying a
# "repeats" count of the suppressed lines, so a silent log still reads as
# healthy-and-deduped rather than dead. Cache is in-memory (the reconcile pass
# runs in the long-lived supervisor process); a supervisor restart re-emits one
# line per entity, which is desirable.
declare -gA _RECON_LOG_STATE
_RECONCILE_REEMIT_S=3600

# _reconcile_log_dedup <level> <event> <entity> <state> <json>
_reconcile_log_dedup() {
    local level="$1" event="$2" entity="$3" state="$4" json="$5"
    local key="${event}|${entity}"
    local now
    now=$(date +%s)
    local prev="${_RECON_LOG_STATE[$key]:-}"
    local pstate="" pepoch=0 pcount=0
    if [ -n "$prev" ]; then
        pstate="${prev%%|*}"
        local _rest="${prev#*|}"
        pepoch="${_rest%%|*}"
        pcount="${_rest##*|}"
    fi
    if [ "$state" = "$pstate" ] && [ $(( now - pepoch )) -lt "$_RECONCILE_REEMIT_S" ]; then
        _RECON_LOG_STATE[$key]="${state}|${pepoch}|$(( pcount + 1 ))"
        return 0
    fi
    local suffix=""
    if [ "$state" = "$pstate" ] && [ "$pcount" -gt 0 ]; then
        suffix=",\"repeats\":$(( pcount + 1 ))"
    fi
    lifecycle_log "$level" "supervisor" "$event" "${json%\}}$suffix}" 2>/dev/null || true
    _RECON_LOG_STATE[$key]="${state}|${now}|0"
}

# _pending_release_tick — #512: run pending_release_sweep (common.sh) when its
# RAM list has items, or every AICLI_PENDING_SWEEP_EVERY_S (300) seconds over the
# persistence folders, where a parked .pending-delete.* layer survives a reboot.
_pending_release_tick() {
    local list="${AICLI_PENDING_RELEASE_LIST:-${MOUNT_ROOT}/.pending_release}"
    local stamp="${AICLI_PENDING_SWEEP_STAMP:-${MOUNT_ROOT}/.pending_release_swept}"
    local every="${AICLI_PENDING_SWEEP_EVERY_S:-300}" now last=0 id
    local dirs=()
    now="$(date +%s)"
    [ -f "$stamp" ] && last="$(cat "$stamp" 2>/dev/null)"
    case "$last" in ''|*[!0-9]*) last=0 ;; esac
    if [ ! -s "$list" ] && [ $((now - last)) -lt "$every" ]; then
        return 0
    fi
    printf '%s\n' "$now" > "$stamp" 2>/dev/null || true
    dirs+=("$(agent_persist_path 2>/dev/null || true)")
    for id in $(_manifest_home_ids 2>/dev/null); do
        dirs+=("$(home_persist_path "$id" 2>/dev/null || true)")
    done
    ( source "${AICLI_STORAGE_COMMON_SH:-${STORAGE_DIR}/common.sh}" >/dev/null 2>&1 \
        && pending_release_sweep "${dirs[@]}" >/dev/null 2>&1 ) || true
}

# _manifest_heal_missing_homes — #568: a home that has layer files in its persist
# folder but no manifest entry is never listed by the manifest keys, so the pass
# below would skip it for ever and the scheduled save would too. Look at the homes
# found on disk (the configured user and every other home in the persist folder),
# and record each missing one again from its layers (#569 rebuild). The rebuild
# runs under the same per-entity lock a bake takes; a held lock means "try next
# tick". Also restores a missing or damaged manifest file (from .bak or the layers).
_manifest_heal_missing_homes() {
    declare -f manifest_homes_missing >/dev/null 2>&1 || return 0
    declare -f manifest_rebuild_entity >/dev/null 2>&1 || return 0
    local ids id lockid rc start_ns
    # #914: the time this pass started. A home removed after it (a smoke teardown, a
    # wipe) is not recorded again: the layers the pass saw are on their way out.
    start_ns="$(date +%s%N 2>/dev/null || echo 0)"
    ids="$(manifest_homes_missing 2>/dev/null || true)"
    [ -n "$ids" ] || return 0
    while IFS= read -r id; do
        [ -n "$id" ] || continue
        lockid="${id//[^a-zA-Z0-9_-]/_}"
        rc=0
        (
            # Its own descriptor, never fd 9 (Bug #757 keeps fd 9 off the supervisor mutex).
            exec {_heal_fd}>"${AICLI_BAKE_LOCK_DIR:-/var/run}/aicli-bake-home-${lockid}.lock" || exit 2
            flock -n "$_heal_fd" || exit 3
            if entity_removed_since home "$id" "$start_ns"; then exit 4; fi
            manifest_rebuild_entity home "$id" || exit 1
            # Removed while the rebuild ran: take the entry out again.
            if entity_removed_since home "$id" "$start_ns"; then
                manifest_remove_entity home "$id" || true
                exit 4
            fi
            exit 0
        ) || rc=$?
        case "$rc" in
            4)
                log_info "Reconcile: home/$id was removed while the manifest check ran — not recorded again"
                ;;
            0)
                log_warn "Reconcile: home/$id had layers but no manifest entry — recorded again from the layers"
                lifecycle_log "warn" "supervisor" "manifest_entry_restored" \
                    "{\"entity\":\"home/$id\"}" 2>/dev/null || true
                ;;
            3)
                log_info "Reconcile: home/$id has no manifest entry but its storage lock is held — will retry next tick"
                ;;
            *)
                _reconcile_log_dedup warn manifest_entry_restore_failed "home/$id" "failed" \
                    "{\"entity\":\"home/$id\",\"reason\":\"no usable layer or manifest damaged\"}"
                ;;
        esac
    done <<< "$ids"
}

# _retention_persist_dirs — R-090: one persist folder per line, no repeats: the
# agent folder, the root home folder and the folder of EVERY home in the
# manifest. The retention reaping (orphan tmp files, .graduated copies) walks
# these. It used to walk only the agent and root folders, so the retired copies
# of any other user's home were never reaped.
# #1002: the reconcile pass hands over the home ids it already parsed (one argument, may be empty),
# so the whole pass starts php once. With no argument the ids are read from the manifest.
_retention_persist_dirs() {
    local _seen=$'\n' _d _hid _given=0
    [ $# -gt 0 ] && _given=1
    for _d in "$(agent_persist_path 2>/dev/null || true)" "$(home_persist_path root 2>/dev/null || true)"; do
        [ -n "$_d" ] || continue
        case "$_seen" in *$'\n'"$_d"$'\n'*) continue ;; esac
        _seen="${_seen}${_d}"$'\n'; printf '%s\n' "$_d"
    done
    while IFS= read -r _hid; do
        [ -n "$_hid" ] || continue
        _d="$(home_persist_path "$_hid" 2>/dev/null || true)"
        [ -n "$_d" ] || continue
        case "$_seen" in *$'\n'"$_d"$'\n'*) continue ;; esac
        _seen="${_seen}${_d}"$'\n'; printf '%s\n' "$_d"
    done < <(if [ "$_given" = "1" ]; then printf '%s\n' "$1"; else _manifest_home_ids 2>/dev/null; fi)
    return 0
}

# _reconcile_recover_untracked_layer <type> <id> <persist_path> <filename> <scratch_mount>
# A loop mount can fail briefly while the kernel releases a loop device. Retry
# once before treating a valid untracked layer as unreadable user data.
_reconcile_recover_untracked_layer() {
    local type="$1" id="$2" persist_path="$3" act_file="$4" scratch_mnt="$5"
    local full_path="${persist_path%/}/${act_file}" sample_ok=0 attempt sha256="" file_bytes=0
    mkdir -p "$scratch_mnt" 2>/dev/null || true
    for attempt in 1 2; do
        if mount -o loop,ro "$full_path" "$scratch_mnt" 2>/dev/null; then
            find "$scratch_mnt" -type f 2>/dev/null | head -5 | while IFS= read -r sample_f; do
                head -c 1 "$sample_f" >/dev/null 2>&1 || true
            done
            sample_ok=1
            umount "$scratch_mnt" 2>/dev/null || true
            break
        fi
        [ "$attempt" -eq 2 ] || sleep 1
    done
    rmdir "$scratch_mnt" 2>/dev/null || true

    if [ "$sample_ok" -eq 1 ]; then
        sha256=$(sha256sum "$full_path" 2>/dev/null | awk '{print $1}' || echo "")
        file_bytes=$(stat -c '%s' "$full_path" 2>/dev/null || echo 0)
        manifest_record_layer "$type" "$id" "$persist_path" "$act_file" "recovered" || true
        lifecycle_log "info" "supervisor" "reconcile_recovered_layer" \
            "{\"entity\":\"$type/$id\",\"filename\":\"$act_file\",\"sha256\":\"$sha256\",\"bytes\":$file_bytes}" 2>/dev/null || true
    else
        local untracked_dir="${persist_path%/}/.untracked"
        mkdir -p "$untracked_dir" 2>/dev/null || true
        mv -f "$full_path" "$untracked_dir/" 2>/dev/null || true
        log_error "Reconcile: quarantined unreadable layer $act_file to .untracked/"
        lifecycle_log "critical" "supervisor" "reconcile_quarantined_layer" \
            "{\"entity\":\"$type/$id\",\"filename\":\"$act_file\",\"quarantine_dir\":\"$untracked_dir\"}" 2>/dev/null || true
    fi
}

# _manifest_facts_dump <manifest_json> (#1002)
# ONE php start prints every fact _op_reconcile needs from a manifest snapshot, fields split by
# the unit separator (US, 0x1f), which `read` does not collapse (a tab would swallow empty fields):
#   K<US>entity                          every entity key, in manifest order
#   E<US>entity<US>persistence_path      only for an entity with a plain key and path
#   L<US>entity<US>filename<US>sha256    one for each expected layer with a plain filename
# An entity without an E line takes the old per-entity php path (_manifest_entity_persist_path).
_manifest_facts_dump() {
    local manifest_json="${1:-}"
    [ -n "$manifest_json" ] || return 0
    printf '%s' "$manifest_json" | php -d display_errors=0 -r '
        $m = json_decode(stream_get_contents(STDIN), true);
        if (!is_array($m)) exit;
        $us = "\x1f";
        foreach (($m["entities"] ?? []) as $k => $e) {
            $k = (string)$k;
            echo "K", $us, $k, PHP_EOL;
            $p = is_array($e) ? ($e["current_persistence_path"] ?? "") : "";
            if ($k === "" || strpbrk($k, "\t\n\x1f") !== false || !is_string($p) || strpbrk($p, "\n\x1f") !== false) continue;
            echo "E", $us, $k, $us, $p, PHP_EOL;
            foreach ((is_array($e) ? ($e["expected_layers"] ?? []) : []) as $l) {
                $fn = is_array($l) ? ($l["filename"] ?? "") : "";
                $sha = is_array($l) ? ($l["sha256"] ?? "") : "";
                if (is_string($fn) && $fn !== "" && strpbrk($fn, "\t\n\x1f") === false) {
                    echo "L", $us, $k, $us, $fn, $us, (is_string($sha) && strpbrk($sha, "\t\n\x1f") === false ? $sha : ""), PHP_EOL;
                }
            }
        }
    ' 2>/dev/null || true
}

# _reconcile_missing_halt_cause_gone <entity> <persist_path> <layer records>
# GitHub #36: true when the corrupt_layers halt of <entity> was written for a missing
# layer and every layer of the manifest ("file<TAB>sha" lines) is a file on disk now.
# Any other halt reason (a sha256 mismatch) or any layer still missing: false.
_reconcile_missing_halt_cause_gone() {
    local entity="$1" persist="$2" records="$3" hpath reason fname _sha n=0
    hpath="$(_halt_path "$entity" "corrupt_layers")"
    reason="$(head -n1 "$hpath" 2>/dev/null || true)"
    case "$reason" in
        "Expected layer "*) ;;
        *) return 1 ;;
    esac
    [ -n "$persist" ] || return 1
    while IFS=$'\t' read -r fname _sha; do
        [ -n "$fname" ] || continue
        [ -f "${persist%/}/$fname" ] || return 1
        n=$((n + 1))
    done <<< "$records"
    [ "$n" -gt 0 ]
}

_op_reconcile() {
    local mpath
    mpath="$(manifest_path 2>/dev/null || echo "${PLUGIN_BASE}/layer_manifest.json")"
    _manifest_heal_missing_homes
    [ -f "$mpath" ] || return 0

    # One shared-locked manifest generation governs this whole pass. Previously
    # the entity list, persistence path, layer list, and each expected hash were
    # independent reads of the live file. A writer between those reads could
    # manufacture a mismatch from two individually valid generations.
    local manifest_snapshot=""
    manifest_snapshot="$(_manifest_read "$mpath")"
    [ -n "$manifest_snapshot" ] || return 0

    # Read entities from the captured snapshot using PHP to avoid bash JSON
    # parsing complexity. Fall back to empty if PHP is unavailable.
    # #1002: ONE php start for the whole pass. The facts of every entity (persist path, expected
    # layers and hashes) are read into arrays here; the per-entity code below reads shell variables.
    local entities_json=""
    local -A _rc_has=() _rc_path=() _rc_layers=()
    if command -v php >/dev/null 2>&1; then
        local _rc_dump _rc_kind _rc_a _rc_b _rc_c
        _rc_dump="$(_manifest_facts_dump "$manifest_snapshot")"
        while IFS=$'\x1f' read -r _rc_kind _rc_a _rc_b _rc_c; do
            case "$_rc_kind" in
                K) entities_json+="$_rc_a"$'\n' ;;
                E) _rc_has["$_rc_a"]=1; _rc_path["$_rc_a"]="$_rc_b" ;;
                L) _rc_layers["$_rc_a"]+="$_rc_b"$'\t'"$_rc_c"$'\n' ;;
            esac
        done <<< "$_rc_dump"
    fi

    [ -n "$entities_json" ] || return 0

    local reconcile_start
    reconcile_start=$(date +%s)
    local max_budget=30

    local entity
    while IFS= read -r entity; do
        [ -n "$entity" ] || continue

        # Check budget
        local now
        now=$(date +%s)
        if [ $(( now - reconcile_start )) -ge "$max_budget" ]; then
            log_warn "Reconcile budget exhausted (${max_budget}s). Resuming next tick."
            break
        fi

        # Parse type and id
        local type id
        type=$(echo "$entity" | cut -d/ -f1)
        id=$(echo "$entity" | cut -d/ -f2-)
        [ -n "$type" ] && [ -n "$id" ] || continue

        # Determine persist path
        local persist_path=""
        if [ "$type" = "home" ]; then
            persist_path="$(home_persist_path "$id" 2>/dev/null)"
        else
            persist_path="$(agent_persist_path 2>/dev/null)"
        fi
        [ -n "$persist_path" ] || continue

        # GitHub #36: at boot the plg starts the supervisor before the array and
        # pools are mounted. A persist path on a pool that is not mounted yet has
        # no layer files, so the missing-layer check below wrote a durable
        # corrupt_layers halt and a "Missing layer detected" notification for
        # every layer, although nothing was lost (BootIntegrityService already
        # calls this state "unavailable"). Wait for the mount instead; one
        # deduped line (state change, then hourly) records the wait.
        if declare -f aicli_persist_path_mounted >/dev/null 2>&1 \
           && ! aicli_persist_path_mounted "$persist_path"; then
            _reconcile_log_dedup info reconcile_waiting_for_mount "$entity" "persist_unmounted" \
                "{\"entity\":\"$entity\",\"persist_path\":\"$persist_path\"}"
            continue
        fi

        # Race guard: hold the shared per-entity storage lock for this entity's
        # reconcile pass. A bake (commit_stack.sh) or consolidate
        # (consolidate_layers.sh) takes the same lock while it mutates the
        # persistence directory + manifest — and mid-operation the on-disk
        # layer set legitimately differs from the manifest. Without this guard
        # the untracked-layer logic below quarantines those in-flight layers
        # to .untracked/, actively losing freshly-baked data. flock -n: if a
        # bake/consolidate holds it, skip this entity this tick. Holding it
        # (not just probing) for the whole entity body closes the TOCTOU.
        # fd 8 is reassigned each iteration; the previous entity's lock is
        # released by this exec, and the post-loop `exec 8>&-` closes the last.
        local _rec_lock_id="${id//[^a-zA-Z0-9_-]/_}"
        exec 8>"/var/run/aicli-bake-${type}-${_rec_lock_id}.lock"
        if ! flock -n 8; then
            log_info "Reconcile: $entity — storage lock held (bake/consolidate in flight), skipping this tick"
            _reconcile_log_dedup info reconcile_skipped_locked "$entity" "locked" \
                "{\"entity\":\"$entity\"}"
            continue
        fi
        # #357: say who holds the lock. A bake that meets this lock reads the
        # owner record: "reconcile" is not a bake, so the bake WAITS for this
        # short check and then saves, instead of skipping and reporting success.
        # The check keeps the lock for the whole entity body (the untracked-layer
        # quarantine below must not see a bake's half-written layer set), so a
        # shorter or shared lock would reopen that race.
        printf 'op=reconcile pid=%s since=%s\n' "$$" "$(date +%s)" \
            > "/var/run/aicli-bake-${type}-${_rec_lock_id}.lock.owner" 2>/dev/null || true

        # #99: the pass-wide snapshot predates this entity lock. Refresh it
        # now, while holding the same lock used by bake/consolidate/wipe. This
        # prevents a completed deletion or layer change from being compared
        # against stale expected_layers and turned into a false durable halt.
        local entity_manifest_snapshot=""
        entity_manifest_snapshot="$(_manifest_read "$mpath")"
        # #1002: while the locked re-read is byte-identical to the pass snapshot (the normal case),
        # the facts parsed once above are exact, and the three php starts are not needed.
        local _rc_same=0
        [ "${_rc_has[$entity]:-}" = "1" ] && [ "$entity_manifest_snapshot" = "$manifest_snapshot" ] && _rc_same=1
        if [ "$_rc_same" != "1" ] && ! _manifest_has_entity "$entity" "$entity_manifest_snapshot"; then
            log_info "Reconcile: $entity disappeared before its locked check — skipping stale snapshot entry"
            lifecycle_log "info" "supervisor" "reconcile_skipped_removed" \
                "{\"entity\":\"$entity\"}" 2>/dev/null || true
            continue
        fi

        # Check manifest path against current config (path drift). Follow-on 1b:
        # an EXPLICIT migration (FileStorage::migratePath) transiently changes the
        # config path while the manifest still records the old one — that drift is
        # expected and bracketed by .migration_inprogress.json, so the supervisor must
        # NOT discover-and-halt on it mid-migration. The classifier remains the
        # drift authority for UNexpected runtime drift (no marker present).
        # F4 (WP#1327): the marker is mtime-BOUNDED — a leaked marker (kill-mid-
        # migration; not a `finally`) must NOT disable path_drift protection for the
        # rest of the uptime. A marker older than the window is treated as stale/gone.
        local _mig_marker="${MOUNT_ROOT}/.migration_inprogress.json"
        local _mig_fresh=0
        if [ -f "$_mig_marker" ] && [ -n "$(find "$_mig_marker" -mmin -30 2>/dev/null)" ]; then
            _mig_fresh=1
        fi
        local manifest_stored_path
        if [ "$_rc_same" = "1" ]; then
            manifest_stored_path="${_rc_path[$entity]:-}"
        else
            manifest_stored_path=$(_manifest_entity_persist_path "$entity" "$entity_manifest_snapshot")
        fi
        if [ -n "$manifest_stored_path" ] && [ "$manifest_stored_path" != "$persist_path" ] \
           && [ "$_mig_fresh" = "0" ]; then
            _write_halt "$entity" "path_drift" "Manifest path $manifest_stored_path != current $persist_path"
            local _lbl
            _lbl="$(aicli_entity_label "$entity")"
            _supervisor_notify "critical" "AICliAgents: the saved storage of ${_lbl} is in a different place than the settings say" \
                "The saved layers of ${_lbl} are not where the plugin settings point. The plugin stopped saving it, so that it does not overwrite anything, until you decide. Open the Storage tab to see both places. Move the storage back, or change the setting back." \
                "path_drift_${entity}" 3600 "" "storage_path_drift"
            lifecycle_log "critical" "supervisor" "reconcile_halted_entity" \
                "{\"entity\":\"$entity\",\"reason\":\"path_drift\",\"manifest_path\":\"$manifest_stored_path\",\"current_path\":\"$persist_path\"}" 2>/dev/null || true
            continue
        fi

        # A corruption halt is durable until the user completes an explicit
        # verified repair. Do not repeatedly rewrite the marker, notify again,
        # and then claim reconcile_ok on later ticks.
        # GitHub #36: a halt whose cause is gone has an exit. A missing-layer halt
        # written before the pool was mounted (older code) or for a layer that was
        # restored is cleared when every layer of the manifest is on disk again.
        # The checks below then run as usual and halt again if anything is wrong.
        # A sha256-mismatch halt is never cleared here: that one waits for a repair.
        if _halt_exists "$entity" "corrupt_layers"; then
            if [ "$_rc_same" = "1" ] \
               && _reconcile_missing_halt_cause_gone "$entity" "$persist_path" "${_rc_layers[$entity]:-}"; then
                rm -f "$(_halt_path "$entity" "corrupt_layers")" 2>/dev/null || true
                log_info "Reconcile: $entity — all manifest layers are on disk again, corrupt_layers halt cleared"
                lifecycle_log "info" "supervisor" "reconcile_halt_cleared" \
                    "{\"entity\":\"$entity\",\"reason\":\"corrupt_layers\",\"cause\":\"missing_layer_restored\"}" 2>/dev/null || true
            else
                _reconcile_log_dedup warn reconcile_halt_persisted "$entity" "halted:corrupt_layers" \
                    "{\"entity\":\"$entity\",\"reason\":\"corrupt_layers\"}"
                continue
            fi
        fi

        # Get expected layers and their hashes from the same manifest snapshot.
        local expected_files=()
        local expected_sha256s=()
        if command -v php >/dev/null 2>&1; then
            local layer_filename layer_sha256
            while IFS=$'\t' read -r layer_filename layer_sha256; do
                [ -n "$layer_filename" ] || continue
                expected_files+=("$layer_filename")
                expected_sha256s+=("$layer_sha256")
            done < <(if [ "$_rc_same" = "1" ]; then printf '%s' "${_rc_layers[$entity]:-}"; else _manifest_entity_layer_records "$entity" "$entity_manifest_snapshot"; fi)
        fi

        # Get actual files on disk
        local actual_files=()
        while IFS= read -r f; do
            [ -n "$f" ] && actual_files+=("$(basename "$f")")
        done < <(_glob_layers "$type" "$id" "$persist_path" 2>/dev/null)

        # Follow-on 4: read the write-ahead INTENT once (if a crashed consolidate left
        # one on the persist path) so a missing layer that was an INTENTIONAL prune is
        # not halted on. Membership is anchored to the intent's "delete" array via
        # _intent_delete_segment (F1/WP#1325) — mirrors common.sh; the supervisor does
        # not source common.sh.
        local _intent_json=""
        local _intent_file="${persist_path%/}/.aicli-intent-${type}-${id}.json"
        [ -f "$_intent_file" ] && _intent_json="$(cat "$_intent_file" 2>/dev/null || true)"

        # S-10 (#1354): graduate-intent crash recovery. op_graduate's write-ahead
        # intent ({"op":"graduate",...}) survives a crash in one of two windows
        # around the manifest authority flip; resolve it deterministically here
        # (we hold the per-entity bake lock for this entity, so no op can race):
        #   • retired layer(s) STILL in the persist root → the move never happened:
        #     layers stay authoritative; just clear the stale intent.
        #   • layers gone + passthrough dir POPULATED (the rsync was verified
        #     BEFORE the intent was written) → complete FORWARD: flip the manifest
        #     backend (one locked write) + clear the intent.
        #   • layers gone + passthrough dir empty + .graduated/ holds the copy →
        #     roll BACK: restore the layer(s) from .graduated/ + clear the intent.
        case "$_intent_json" in
            *'"op":"graduate"'*)
                local _gr_safe_id="${id//[^a-zA-Z0-9_-]/_}"
                local _gr_pt_dir="${persist_path%/}/passthrough/${type}s/${id}"
                local _gr_retire_dir="${persist_path%/}/.graduated/${type}_${_gr_safe_id}"
                local _gr_seg _gr_bn _gr_present=0 _gr_missing=0
                _gr_seg="$(_intent_delete_segment "$_intent_json")"
                while IFS= read -r _gr_bn; do
                    [ -n "$_gr_bn" ] || continue
                    if [ -f "${persist_path%/}/${_gr_bn}" ]; then _gr_present=1; else _gr_missing=1; fi
                done < <(printf '%s' "$_gr_seg" | grep -oE '"[^"]+"' | tr -d '"')
                # #496 (CONVERT_LAYERED_TO_PLAIN_FOLDERS.md R8): a home conversion
                # intent carries "mode", its own retire folder (on a work disk in
                # staged mode), the writable layer and the copy. It moves SEVERAL
                # layers, so "some layer still present" is not proof that nothing
                # moved. Finish forward only when the plain copy was verified (the
                # marker is written after the verify); otherwise put everything back.
                local _gr_mode _gr_field
                _gr_mode="$(printf '%s' "$_intent_json" | grep -oE '"mode":"[a-z]+"' | cut -d'"' -f4)"
                if [ -n "$_gr_mode" ]; then
                    _gr_field() { printf '%s' "$_intent_json" | grep -oE "\"$1\":\"[^\"]*\"" | head -1 | cut -d'"' -f4; }
                    local _gr_r _gr_u _gr_c _gr_ver _gr_p
                    _gr_r="$(_gr_field retire)"; [ -n "$_gr_r" ] && _gr_retire_dir="$_gr_r"
                    # BOOT_DISK_SPACE.md R3: an agent conversion keeps its plain copy in
                    # a version folder (.versions/<id>/<gen>), not at passthrough/agents/<id>.
                    _gr_p="$(_gr_field pt_dir)"; [ -n "$_gr_p" ] && _gr_pt_dir="$_gr_p"
                    _gr_u="$(_gr_field upper)"; _gr_c="$(_gr_field copy)"
                    _gr_ver="${persist_path%/}/.graduate_verified_${type}_${_gr_safe_id}"
                    if [ "$_gr_missing" -eq 0 ]; then
                        log_info "Reconcile: conversion intent for $entity but every layer is in place — nothing moved; clearing the intent"
                        rm -f "$_intent_file" "$_gr_ver" 2>/dev/null || true
                        lifecycle_log "info" "supervisor" "graduate_intent_cleared_flash" "{\"entity\":\"$entity\",\"mode\":\"$_gr_mode\"}" 2>/dev/null || true
                    elif [ -f "$_gr_ver" ] && [ -d "$_gr_pt_dir" ] && [ -n "$(find "$_gr_pt_dir" -mindepth 1 -print -quit 2>/dev/null)" ]; then
                        log_info "Reconcile: conversion intent for $entity with a verified plain copy — finishing forward"
                        if declare -f manifest_set_backend >/dev/null 2>&1 \
                            && manifest_set_backend "$type" "$id" "passthrough"; then
                            rm -f "$_intent_file" "$_gr_ver" "${persist_path%/}/.graduate_staging_${type}_${_gr_safe_id}" 2>/dev/null || true
                            [ "$_gr_mode" = "staged" ] && [ -n "$_gr_c" ] && [ "$_gr_c" != "$_gr_pt_dir" ] && rm -rf "$_gr_c" 2>/dev/null
                            # #579 (F2): the switch is done and the intent is gone, so the
                            # parked RAM writable layer is no longer needed. Without this
                            # it stays in RAM for ever (the converter removes it after
                            # clear_intent; a crash skipped that).
                            [ -n "$_gr_u" ] && [ -d "$_gr_u.convert-keep" ] && rm -rf "$_gr_u.convert-keep" 2>/dev/null
                            lifecycle_log "info" "supervisor" "graduate_intent_completed_forward" "{\"entity\":\"$entity\",\"mode\":\"$_gr_mode\"}" 2>/dev/null || true
                        else
                            log_warn "Reconcile: conversion forward manifest write failed for $entity — will retry next tick"
                        fi
                    elif [ ! -d "$_gr_retire_dir" ]; then
                        # Staged mode: the work disk (a pool) is not mounted yet.
                        log_warn "Reconcile: conversion intent for $entity waits for its work folder $_gr_retire_dir (array or pool not mounted) — retry next tick"
                    else
                        # #505: the shared rollback checks the room first and moves
                        # nothing when the layers cannot fit; the intent then stays
                        # open (the home stays closed) and the next tick tries again.
                        log_warn "Reconcile: conversion intent for $entity without a verified plain copy — putting the layers back"
                        rm -f "$_gr_ver" 2>/dev/null || true
                        local _gr_rb=0
                        ( source "${AICLI_STORAGE_COMMON_SH:-${STORAGE_DIR}/common.sh}" >/dev/null 2>&1 \
                            && convert_rollback "$persist_path" "$_gr_pt_dir" "$_gr_retire_dir" "$_gr_u" ) || _gr_rb=$?
                        if [ "$_gr_rb" -eq 0 ]; then
                            if [ "$type" = "agent" ]; then
                                # Drop the stable link of the plain layout the conversion made.
                                ( source "${AICLI_STORAGE_COMMON_SH:-${STORAGE_DIR}/common.sh}" >/dev/null 2>&1 \
                                    && agent_convert_unlink_layout "$persist_path" "$id" "$(basename "$_gr_pt_dir")" ) || true
                            fi
                            rm -f "$_intent_file" "${persist_path%/}/.graduate_staging_${type}_${_gr_safe_id}" 2>/dev/null || true
                            lifecycle_log "warn" "supervisor" "graduate_intent_rolled_back" "{\"entity\":\"$entity\",\"mode\":\"$_gr_mode\"}" 2>/dev/null || true
                        else
                            log_error "Reconcile: rollback of the conversion of $entity not done (rc=$_gr_rb: 3 = too little room on $persist_path) — the layers stay in $_gr_retire_dir, the home stays closed, retry next tick"
                            lifecycle_log "error" "supervisor" "graduate_intent_rollback_waiting" "{\"entity\":\"$entity\",\"rc\":$_gr_rb}" 2>/dev/null || true
                        fi
                    fi
                    continue
                fi
                if [ "$_gr_present" -eq 1 ]; then
                    log_info "Reconcile: graduate intent for $entity but layers still on disk — move never happened; clearing stale intent (flash authoritative)"
                    rm -f "$_intent_file" 2>/dev/null || true
                    lifecycle_log "info" "supervisor" "graduate_intent_cleared_flash" \
                        "{\"entity\":\"$entity\"}" 2>/dev/null || true
                elif [ -d "$_gr_pt_dir" ] && [ -n "$(find "$_gr_pt_dir" -mindepth 1 -print -quit 2>/dev/null)" ]; then
                    log_info "Reconcile: graduate intent for $entity with populated passthrough dir — completing the migration forward"
                    if declare -f manifest_set_backend >/dev/null 2>&1 \
                        && manifest_set_backend "$type" "$id" "passthrough"; then
                        rm -f "$_intent_file" "${persist_path%/}/.graduate_staging_${type}_${_gr_safe_id}" 2>/dev/null || true
                        lifecycle_log "info" "supervisor" "graduate_intent_completed_forward" \
                            "{\"entity\":\"$entity\",\"pt_dir\":\"$_gr_pt_dir\"}" 2>/dev/null || true
                    else
                        log_warn "Reconcile: graduate forward-completion manifest write failed for $entity — will retry next tick"
                    fi
                elif [ -d "$_gr_retire_dir" ] && [ -n "$(find "$_gr_retire_dir" -name '*.sqsh' -print -quit 2>/dev/null)" ]; then
                    log_warn "Reconcile: graduate intent for $entity with empty passthrough dir — rolling back layers from .graduated/"
                    mv -f "$_gr_retire_dir"/*.sqsh "${persist_path%/}/" 2>/dev/null || true
                    rm -f "$_intent_file" 2>/dev/null || true
                    lifecycle_log "warn" "supervisor" "graduate_intent_rolled_back" \
                        "{\"entity\":\"$entity\"}" 2>/dev/null || true
                else
                    log_error "Reconcile: graduate intent for $entity but no layers, no passthrough copy, no .graduated copy — leaving intent for manual diagnosis"
                    lifecycle_log "error" "supervisor" "graduate_intent_unresolvable" \
                        "{\"entity\":\"$entity\"}" 2>/dev/null || true
                fi
                # The manifest/disk state changed (or needs another tick) — re-run
                # this entity's missing/untracked checks against fresh state next tick.
                continue
                ;;
        esac

        # #595 (R-017): finish the delete of an interrupted consolidate BEFORE the
        # untracked-layer check below would record the old layers again.
        if [ -n "$_intent_json" ] && _reconcile_finish_intent "$entity" "$persist_path" "$_intent_json" "$_intent_file" "${expected_files[@]:-}"; then
            actual_files=()
            while IFS= read -r f; do
                [ -n "$f" ] && actual_files+=("$(basename "$f")")
            done < <(_glob_layers "$type" "$id" "$persist_path" 2>/dev/null)
        fi

        # Check for files in manifest but not on disk (missing layers)
        local has_missing=0
        for exp_file in "${expected_files[@]:-}"; do
            [ -n "$exp_file" ] || continue
            local found=0
            for act_file in "${actual_files[@]:-}"; do
                [ "$act_file" = "$exp_file" ] && found=1 && break
            done
            if [ "$found" -eq 0 ]; then
                # Intentional prune from an interrupted consolidate → benign (the kept
                # consolidated layer holds its data). The intent is the primary signal;
                # the boot-integrity heuristics are the backstop. Anchored to the
                # "delete" plan so the kept layer's own loss is never masked (F1).
                case "$(_intent_delete_segment "$_intent_json")" in
                    *"\"$exp_file\""*)
                        log_info "Reconcile: missing layer $exp_file for $entity is an intentional prune (write-ahead intent) — benign, not halting"
                        lifecycle_log "info" "supervisor" "reconcile_intent_pruned" \
                            "{\"entity\":\"$entity\",\"filename\":\"$exp_file\"}" 2>/dev/null || true
                        continue
                        ;;
                esac
                has_missing=1
                log_error "Reconcile: missing layer $exp_file for entity $entity"
                _write_halt "$entity" "corrupt_layers" "Expected layer $exp_file not found on disk"
                local _lbl
                _lbl="$(aicli_entity_label "$entity")"
                _supervisor_notify "critical" "AICliAgents: a saved layer of ${_lbl} is missing" \
                    "A saved file of ${_lbl} is missing from the storage folder, so the changes saved in it may be lost. The plugin stopped saving it. Open the Storage tab to see what is left. Do not delete anything there until you have checked a backup." \
                    "missing_layer_${entity}_${exp_file}" 3600 "" "missing_layer"
                lifecycle_log "critical" "supervisor" "reconcile_halted_entity" \
                    "{\"entity\":\"$entity\",\"reason\":\"missing_layer\",\"filename\":\"$exp_file\"}" 2>/dev/null || true
            fi
        done
        [ "$has_missing" -eq 0 ] || continue

        # Check for files on disk but not in manifest (untracked — attempt recovery)
        for act_file in "${actual_files[@]:-}"; do
            [ -n "$act_file" ] || continue
            local in_manifest=0
            for exp_file in "${expected_files[@]:-}"; do
                [ "$act_file" = "$exp_file" ] && in_manifest=1 && break
            done
            if [ "$in_manifest" -eq 0 ]; then
                log_info "Reconcile: untracked layer $act_file for $entity — attempting recovery"
                # F27: give a transient loop-mount failure one retry before quarantine.
                _reconcile_recover_untracked_layer "$type" "$id" "$persist_path" "$act_file" \
                    "${MOUNT_ROOT}/.reconcile_verify_$$"
            fi
        done

        # Sha256 verification for expected layers (budget-aware: only if time
        # permits). A corruption verdict requires two identical mismatches while
        # the file identity stays fixed. Changed identity or contradictory reads
        # are deferred to the next tick and are never reported as healthy.
        local integrity_verdict=0
        now=$(date +%s)
        if [ $(( now - reconcile_start )) -lt $(( max_budget - 5 )) ]; then
            local layer_index
            for layer_index in "${!expected_files[@]}"; do
                exp_file="${expected_files[$layer_index]}"
                [ -n "$exp_file" ] || continue
                local full_path="${persist_path}/${exp_file}"
                [ -f "$full_path" ] || continue

                local expected_sha256="${expected_sha256s[$layer_index]:-}"
                # Skip verification if sha256 in manifest is placeholder/smoke
                [ -n "$expected_sha256" ] || continue
                [ "$expected_sha256" = "smoke" ] && continue
                [ "${#expected_sha256}" -lt 32 ] && continue

                _verify_layer_cached "$full_path" "$expected_sha256"
                local verify_rc=$?
                if [ "$verify_rc" -eq 1 ]; then
                    integrity_verdict=1
                    log_error "Reconcile: confirmed sha256 mismatch for $exp_file (expected $expected_sha256, got $_LAYER_VERIFY_ACTUAL, identity $_LAYER_VERIFY_IDENTITY)"
                    _write_halt "$entity" "corrupt_layers" "confirmed sha256 mismatch for $exp_file"
                    local _lbl
                    _lbl="$(aicli_entity_label "$entity")"
                    _supervisor_notify "critical" "AICliAgents: a saved layer of ${_lbl} is damaged" \
                        "A saved file of ${_lbl} does not match its check and is damaged. The plugin stopped saving it so the damage does not spread. Open the Storage tab to restore it from a backup. Do not delete anything there until you have checked the backup." \
                        "sha256_mismatch_${entity}_${exp_file}" 3600 "" "layer_corruption"
                    lifecycle_log "critical" "supervisor" "reconcile_halted_entity" \
                        "{\"entity\":\"$entity\",\"reason\":\"sha256_mismatch\",\"filename\":\"$exp_file\",\"expected_sha256\":\"$expected_sha256\",\"actual_sha256\":\"$_LAYER_VERIFY_ACTUAL\",\"identity\":\"$_LAYER_VERIFY_IDENTITY\"}" 2>/dev/null || true
                    break
                elif [ "$verify_rc" -eq 2 ]; then
                    integrity_verdict=2
                    log_warn "Reconcile: inconclusive sha256 verification for $exp_file; stable confirmation not obtained — retrying next tick"
                    lifecycle_log "warn" "supervisor" "reconcile_verify_inconclusive" \
                        "{\"entity\":\"$entity\",\"filename\":\"$exp_file\",\"expected_sha256\":\"$expected_sha256\",\"observed_sha256\":\"$_LAYER_VERIFY_ACTUAL\",\"identity\":\"$_LAYER_VERIFY_IDENTITY\"}" 2>/dev/null || true
                    break
                fi
            done
        fi

        [ "$integrity_verdict" -eq 0 ] || continue

        _reconcile_log_dedup info reconcile_ok "$entity" "ok:${#actual_files[@]}" \
            "{\"entity\":\"$entity\",\"active_count\":${#actual_files[@]}}"

    done <<< "$entities_json"

    # Release the last entity's per-entity storage lock (fd 8 was reassigned
    # per iteration; close it so the final entity's lock isn't held until the
    # next reconcile tick).
    { exec 8>&-; } 2>/dev/null || true

    # Cleanup: orphaned .tmp.* tempfiles in any persist path (older than 1 hour)
    local persist_dirs=()
    local _rc_home_ids=""
    _rc_home_ids="$(printf '%s' "$entities_json" | sed -n 's#^home/##p')"
    mapfile -t persist_dirs < <(_retention_persist_dirs "$_rc_home_ids")

    local now_epoch
    now_epoch=$(date +%s)
    for pdir in "${persist_dirs[@]:-}"; do
        [ -d "$pdir" ] || continue
        while IFS= read -r tmp_file; do
            [ -f "$tmp_file" ] || continue
            local file_mtime
            file_mtime=$(stat -c '%Y' "$tmp_file" 2>/dev/null || echo "$now_epoch")
            local age=$(( now_epoch - file_mtime ))
            if [ "$age" -gt 3600 ]; then
                rm -f "$tmp_file" 2>/dev/null || true
                log_info "Reconcile: cleaned orphan tempfile $(basename "$tmp_file") (age ${age}s)"
                lifecycle_log "info" "supervisor" "reconcile_orphan_tmp_cleaned" \
                    "{\"file\":\"$tmp_file\",\"age_s\":$age}" 2>/dev/null || true
            fi
        done < <(find "$pdir" -maxdepth 1 -name '.*.tmp.*' -o -name '*.tmp.*' 2>/dev/null | grep '\.tmp\.' || true)
    done

    # S-10 (#1354): reap retired layer copies under <persist>/.graduated/ once
    # older than the retention window (cfg graduated_retention_days, default 14).
    # These are the post-graduation rollback copies — moved there, never deleted,
    # by op_graduate; after the window they are genuinely garbage.
    local _gr_ret_days="$GRADUATED_RETENTION_DAYS"
    case "$_gr_ret_days" in ''|*[!0-9]*) _gr_ret_days=14 ;; esac
    local _gr_old
    for pdir in "${persist_dirs[@]:-}"; do
        [ -d "$pdir/.graduated" ] || continue
        while IFS= read -r _gr_old; do
            [ -n "$_gr_old" ] || continue
            case "$_gr_old" in */.graduated/*) : ;; *) continue ;; esac   # belt-and-braces
            rm -rf "$_gr_old" 2>/dev/null || true
            log_info "Reconcile: reaped graduated-layer retention copy $(basename "$_gr_old") (older than ${_gr_ret_days}d)"
            lifecycle_log "info" "supervisor" "graduated_retention_reaped" \
                "{\"path\":\"$_gr_old\",\"retention_days\":$_gr_ret_days}" 2>/dev/null || true
        done < <(find "$pdir/.graduated" -mindepth 1 -maxdepth 1 -mtime "+$_gr_ret_days" 2>/dev/null)
        rmdir "$pdir/.graduated" 2>/dev/null || true
    done

    # #496 R4: a staged conversion keeps the retired layers in a WORK folder on
    # another disk, which the loop above never sees. op_graduate records each
    # such folder in RETIRED_LIST; reap it after the same window. A folder whose
    # disk is not mounted (array stopped) keeps its line for a later tick.
    local _rl="${AICLI_RETIRED_LIST:-${PLUGIN_BASE}/retired_dirs.list}" _rl_keep _rl_d
    if [ -s "$_rl" ]; then
        _rl_keep=""
        while IFS= read -r _rl_d; do
            [ -n "$_rl_d" ] || continue
            case "$_rl_d" in */retired/*) : ;; *) continue ;; esac   # only what op_graduate wrote
            if [ ! -d "$(dirname "$_rl_d")" ]; then
                _rl_keep="${_rl_keep}${_rl_d}"$'\n'; continue
            fi
            [ -d "$_rl_d" ] || continue
            if [ -n "$(find "$_rl_d" -maxdepth 0 -mtime "+$_gr_ret_days" 2>/dev/null)" ]; then
                rm -rf "$_rl_d" 2>/dev/null || true
                log_info "Reconcile: reaped retired layers in the work folder $_rl_d (older than ${_gr_ret_days}d)"
                lifecycle_log "info" "supervisor" "graduated_retention_reaped" \
                    "{\"path\":\"$_rl_d\",\"retention_days\":$_gr_ret_days}" 2>/dev/null || true
            else
                _rl_keep="${_rl_keep}${_rl_d}"$'\n'
            fi
        done < "$_rl"
        printf '%s' "$_rl_keep" > "$_rl.tmp" 2>/dev/null && mv -f "$_rl.tmp" "$_rl" 2>/dev/null || true
    fi

    # S-03 (#1352): reap EXPIRED defer-reason markers (older than the TTL —
    # cfg defer_marker_ttl_h, default 24 h). Readers already ignore stale markers;
    # this removes the on-disk residue so it can't outlive the diagnostic window.
    local ttl_h
    ttl_h=""
    if declare -f _rp_read_cfg >/dev/null 2>&1; then
        ttl_h="$(_rp_read_cfg 'defer_marker_ttl_h' 2>/dev/null)"
    fi
    [ -n "${AICLI_DEFER_MARKER_TTL_H:-}" ] && ttl_h="$AICLI_DEFER_MARKER_TTL_H"
    case "$ttl_h" in ''|*[!0-9]*) ttl_h=24 ;; esac
    find "$MOUNT_ROOT" -maxdepth 1 -name '.bake_defer_reason_*' \
        -mmin "+$(( ttl_h * 60 ))" -delete 2>/dev/null || true

    # Feature #1382 (finding 4): reap GENUINELY-abandoned loop devices — a loop
    # bound to a DELETED plugin .sqsh backing file that is NOT a mount source in
    # /proc/mounts. This is the residue left by the now-fixed do_wipe loop-
    # teardown bug: after a consolidate/bake the old layer .sqsh is deleted, but
    # if its loop was never detached it lingers on the deleted inode.
    #
    # SAFETY: NEVER detach a MOUNTED loop — an in-use deleted lower is benign
    # deleted-but-open Unix semantics (the layer .sqsh is still squashfs-mounted
    # on the loop and an agent overlay references that mountpoint as a lower; it
    # clears on the overlay's next remount/close). Those are skipped here and
    # (correctly) no longer flagged by the refined I5 invariant. The mounted test
    # is EXACT-TOKEN on /proc/mounts field 1 (awk $1==dev) — a bare substring
    # grep would false-match /dev/loop12 inside /dev/loop124 and wrongly spare a
    # genuine orphan. Best-effort, idempotent, fault-isolated; needs losetup.
    if command -v losetup >/dev/null 2>&1; then
        local _lp_line _lp_dev
        while IFS= read -r _lp_line; do
            [ -n "$_lp_line" ] || continue
            case "$_lp_line" in *unraid-aicliagents*) : ;; *) continue ;; esac
            case "$_lp_line" in *'(deleted)'*) : ;; *) continue ;; esac
            _lp_dev="${_lp_line%%:*}"
            [ -n "$_lp_dev" ] || continue
            # Skip if the loop device is a mount SOURCE (field 1) in /proc/mounts.
            if awk -v d="$_lp_dev" '$1==d{f=1} END{exit !f}' /proc/mounts 2>/dev/null; then
                continue
            fi
            if losetup -d "$_lp_dev" 2>/dev/null; then
                local _lp_name="${_lp_dev##*/}"
                local _lp_autoclear="/sys/block/${_lp_name}/loop/autoclear"
                if losetup "$_lp_dev" >/dev/null 2>&1 \
                    && [ -r "$_lp_autoclear" ] \
                    && [ "$(tr -d '[:space:]' < "$_lp_autoclear" 2>/dev/null)" = "1" ]; then
                    log_info "Reconcile: detach pending for busy loop $_lp_dev (kernel autoclear armed)"
                    lifecycle_log "info" "supervisor" "reconcile_orphan_loop_autoclear" \
                        "{\"loop\":\"$_lp_dev\"}" 2>/dev/null || true
                else
                    log_info "Reconcile: reaped abandoned loop $_lp_dev (deleted backing, not mounted)"
                    lifecycle_log "info" "supervisor" "reconcile_orphan_loop_reaped" \
                        "{\"loop\":\"$_lp_dev\"}" 2>/dev/null || true
                fi
            fi
        done < <(losetup -a 2>/dev/null || true)
    fi

    # #512: finish what the no-lazy-unmount rule left: kept layer/scratch mounts
    # get a real umount try, and parked .pending-delete.* layer files go once no
    # loop reads them. Runs when the RAM list has items, and every 5 minutes to
    # find parked files after a reboot (the RAM list is gone then).
    _pending_release_tick

    # S-08 (#1353): reap terminal job-ledger entries (done 1 h, failed/deferred 24 h)
    # + orphaned retry pen entries.
    _reap_job_ledger

    # 1a.7 (PLUGIN_EVENT_LEDGER_AND_SUBSCRIPTIONS.md): unlink event-ledger
    # chunks beyond the configured cap.
    _events_ledger_sweep

    # Forgejo #244: unlink expired busy-bake cooldown markers.
    _bake_cooldown_marker_sweep
}

# ---------------------------------------------------------------------------
# #443: the history of completed saves and merges, for "about N min left".
# One small file per op and entity on the flash drive, so a restart keeps it.
# Content: "<duration_s> <input_bytes or 0> <finished_at>".
# KEEP IN SYNC with StorageJobProgressService::historyPath (same name rule).
# ---------------------------------------------------------------------------
_run_history_file() {
    local op="${1:-}" type="${2:-}" id="${3:-}"
    printf '%s/run-history/%s_%s_%s\n' "${PLUGIN_BASE:-${AICLI_FLASH_ROOT:-}}" \
        "${op//[^a-z]/}" "${type//[^A-Za-z0-9._-]/_}" "${id//[^A-Za-z0-9._-]/_}"
}

# _run_history_record <op> <type> <id> <duration_s> [bytes]
# A run under 15 seconds gives no useful estimate and is not kept. Never fails the job.
_run_history_record() {
    local op="${1:-}" type="${2:-}" id="${3:-}" dur="${4:-}" bytes="${5:-0}" f
    case "$dur" in ''|*[!0-9]*) return 0 ;; esac
    case "$bytes" in ''|*[!0-9]*) bytes=0 ;; esac
    [ "$dur" -ge 15 ] || return 0
    f="$(_run_history_file "$op" "$type" "$id")"
    mkdir -p "$(dirname "$f")" 2>/dev/null || return 0
    printf '%s %s %s\n' "$dur" "$bytes" "$(date +%s)" > "$f.tmp" 2>/dev/null && mv -f "$f.tmp" "$f" 2>/dev/null || rm -f "$f.tmp" 2>/dev/null
    return 0
}

# _bake_measure_input <upper_dir> <out_file>
# #443: measure the bytes the save will pack, in the background, for "120 MB of 340 MB".
# Cheap by design: du runs at the lowest priority and is stopped after 20 seconds. A
# measure that does not finish leaves no file, and the card shows the percent only.
_bake_measure_input() {
    local upper="${1:-}" out="${2:-}"
    [ -n "$upper" ] && [ -d "$upper" ] && [ -n "$out" ] || return 0
    (
        [ -n "${SUP_LOCK_FD:-}" ] && exec {SUP_LOCK_FD}>&- 2>/dev/null
        local n
        n="$(nice -n 19 timeout 20 du -sb "$upper" 2>/dev/null | awk 'NR==1{print $1}')"
        case "$n" in ''|*[!0-9]*) exit 0 ;; esac
        printf '%s' "$n" > "$out.tmp" 2>/dev/null && mv -f "$out.tmp" "$out" 2>/dev/null
    ) >/dev/null 2>&1 &
    return 0
}

# Read a bounded secret-guard limit from its PHP settings service. This keeps
# the supervisor's outer job ceiling above the scrubber's own deadline.
_secret_guard_limit_seconds() {
    local scope="${1:-}" sweeper="${2:-${AICLI_SECRET_GUARD_SWEEPER:-${STORAGE_DIR:-/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/storage}/secret-guard.php}}"
    local default min max configured
    case "$scope" in
        sweep) default=300; min=60; max=3600 ;;
        snapshot) default=1800; min=60; max=7200 ;;
        *) printf '300\n'; return 0 ;;
    esac
    configured="$default"
    if [ -f "$sweeper" ] && command -v php >/dev/null 2>&1; then
        configured="$(if [ -n "${SUP_LOCK_FD:-}" ]; then exec {SUP_LOCK_FD}>&-; fi
            timeout 20 php -d display_errors=0 "$sweeper" limit "$scope" 2>/dev/null)" || configured="$default"
    fi
    case "$configured" in ''|*[!0-9]*) configured="$default" ;; esac
    if [ "$configured" -lt "$min" ] || [ "$configured" -gt "$max" ]; then configured="$default"; fi
    printf '%s\n' "$configured"
}

# ---------------------------------------------------------------------------
# Op handler: bake
# Spawns a child process running commit_stack.sh. Writes work.json.
# ---------------------------------------------------------------------------
_op_bake() {
    local type="${1:-}"
    local id="${2:-}"
    local reason="${3:-scheduled}"
    local compression="${4:-xz}"

    local persist_path=""
    if [ "$type" = "home" ]; then
        persist_path="$(home_persist_path "$id" 2>/dev/null)"
    else
        persist_path="$(agent_persist_path 2>/dev/null)"
    fi

    local upper_dir
    upper_dir="$(_entity_upper_for_supervisor "$type" "$id" 2>/dev/null)"   # #372: the live upper

    local max_dur
    max_dur=$(_bake_max_duration "$upper_dir")
    if [ "$type" = "home" ]; then
        local snapshot_limit snapshot_ceiling
        snapshot_limit="$(_secret_guard_limit_seconds snapshot)"
        snapshot_ceiling=$((snapshot_limit + 30))
        [ "$max_dur" -ge "$snapshot_ceiling" ] || max_dur="$snapshot_ceiling"
    fi

    local entity="${type}/${id}"
    local started_at
    started_at=$(date +%s)

    log_info "Starting bake: $entity (reason=$reason, compression=$compression)"
    lifecycle_log "info" "supervisor" "bake_start" \
        "{\"entity\":\"$entity\",\"reason\":\"$reason\",\"compression\":\"$compression\"}" 2>/dev/null || true

    # Spawn child — in a subshell that drops the inherited single-instance lock
    # fd FIRST (Bug #757): if the supervisor crashes mid-bake, the orphaned bake
    # must not keep the lock held (a bake can run for minutes). The `exec`
    # replaces the subshell with storagectl (Phase 5: it dispatches to op_bake),
    # so $! and the watchdog's kill -0/-TERM/-KILL still target the right PID.
    # #443: mksquashfs writes its percentage to this file every 5 seconds, so the
    # upgrade can show how far the save is. KEEP IN SYNC with
    # SupervisorService::bakePercentPath (same name rule for type and id).
    local bake_pct_file="${MOUNT_ROOT}/bake-pct-${type//[^a-z]/}-${id//[^A-Za-z0-9._-]/_}"
    rm -f "$bake_pct_file" 2>/dev/null || true
    # #443: the size of the input, for "120 MB of 340 MB". KEEP IN SYNC with
    # StorageJobProgressService::inputBytesPath.
    local bake_bytes_file="${MOUNT_ROOT}/bake-bytes-${type//[^a-z]/}-${id//[^A-Za-z0-9._-]/_}"
    rm -f "$bake_bytes_file" 2>/dev/null || true
    _bake_measure_input "$upper_dir" "$bake_bytes_file"
    set -m   # #581: the job runs in its own process group, so the watchdog can signal the whole tree
    (
        [ -n "${SUP_LOCK_FD:-}" ] && exec {SUP_LOCK_FD}>&- 2>/dev/null
        export MKSQUASHFS_ARGS="-comp $compression"
        # Forgejo #445: the bake tells an automatic trigger from a person's
        # Persist, so a busy home on a disk upper skips the pointless copy.
        export AICLI_BAKE_REASON="$reason"
        export AICLI_BAKE_PCT_FILE="$bake_pct_file"
        exec bash "${STORAGE_DIR}/storagectl.sh" bake --type "$type" --id "$id" --persist "$persist_path" >/dev/null 2>&1
    ) &
    local child_pid=$!
    set +m

    _CHILD_PID="$child_pid"
    _CHILD_OP="bake"
    _CHILD_ENTITY="$entity"
    _CHILD_STARTED_AT="$started_at"
    _CHILD_MAX_DURATION="$max_dur"

    local qdepth
    qdepth="$(queue_depth 2>/dev/null || echo 0)"
    local work_json
    work_json="$(_running_work_json "bake" "$entity" "$child_pid" "$started_at" "$max_dur" "$qdepth")"
    _atomic_json_write "$WORKFILE" "$work_json" || true
    _atomic_json_write "$STATUSFILE" "$(_status_json running bake "$entity" "$qdepth" "$_LAST_COMPLETED_AT")" || true

    # Wait for child (#175: immune to trapped-signal interruption; ceiling
    # enforced inline via the watchdog while blocked here)
    _wait_op_child "$child_pid"
    local exit_code="$_WAIT_OP_RC"
    _OP_EXIT="$exit_code"   # S-08: recorded verbatim in the job ledger (if tracked)
    rm -f "$bake_pct_file" 2>/dev/null || true   # #443: the percentage belongs to this bake only

    _CHILD_PID=""
    _CHILD_OP=""
    _CHILD_ENTITY=""

    local now
    now=$(date +%s)
    _LAST_COMPLETED_AT="$now"

    # #443: keep the duration (and size) of a completed save for the next estimate.
    if [ "$exit_code" -eq 0 ]; then
        _run_history_record bake "$type" "$id" "$((now - started_at))" "$(cat "$bake_bytes_file" 2>/dev/null)"
    fi
    rm -f "$bake_bytes_file" "$bake_bytes_file.tmp" 2>/dev/null || true

    # #357: an exit 2 whose defer reason says no layer was written is NOT a
    # completed bake. Log it as bake_not_saved; _job_finalize reads the same
    # marker and requeues a user Persist (bake_lock_held is in its retry set).
    local _bk_reason=""
    if [ "$exit_code" -eq 2 ]; then
        local _bk_safe_id="${id//[^a-zA-Z0-9_-]/_}"
        _bk_reason="$(head -1 "${MOUNT_ROOT}/.bake_defer_reason_${type}_${_bk_safe_id}" 2>/dev/null | tr -d '\n')"
    fi
    # #374: record the result for the automatic-bake backoff (every caller;
    # a saved result clears it).
    _bake_backoff_record "$type" "$id" "$exit_code" "$_bk_reason"
    if [ "$exit_code" -eq 2 ] && ! _bake_result_saved 2 "$_bk_reason"; then
        log_warn "Bake NOT saved: $entity (exit=2, reason=$_bk_reason) — the changes stay in RAM until the next bake"
        lifecycle_log "warn" "supervisor" "bake_not_saved" \
            "{\"entity\":\"$entity\",\"exit_code\":$exit_code,\"defer_reason\":\"$_bk_reason\"}" 2>/dev/null || true
        # #388: a bake that cannot save for lack of space is told to the person.
        [ "$_bk_reason" = "no_space" ] && { _bake_no_space_alert "$type" "$id" || true; }
    elif [ "$exit_code" -eq 0 ] || [ "$exit_code" -eq 2 ]; then
        log_info "Bake completed: $entity (exit=$exit_code)"
        # #388: a saved bake closes the "not enough space" tray entry.
        _bake_no_space_clear "$type" "$id" || true
        lifecycle_log "info" "supervisor" "bake_ok" \
            "{\"entity\":\"$entity\",\"exit_code\":$exit_code}" 2>/dev/null || true
    else
        # WP #922: splice debug.log tail into the failure event for diagnostics
        # that survive /tmp rotation. commit_stack.sh's failure trap (in
        # common.sh) writes the tail to a per-entity file we drain here.
        local safe_type safe_id stderr_tail tail_path
        safe_type=$(printf '%s' "$type" | tr -c 'A-Za-z0-9_.-' '_')
        safe_id=$(printf '%s' "$id"     | tr -c 'A-Za-z0-9_.-' '_')
        tail_path="${MOUNT_ROOT}/.stderr_tail_${safe_type}_${safe_id}.txt"
        stderr_tail=""
        if [ -f "$tail_path" ]; then
            stderr_tail=$(head -c 2000 "$tail_path" 2>/dev/null \
                | tr -d '\r' \
                | sed 's/\\/\\\\/g; s/"/\\"/g; s/\t/    /g' \
                | tr '\n' ' ')
            rm -f "$tail_path" 2>/dev/null || true
        fi

        log_error "Bake failed: $entity (exit=$exit_code)"
        lifecycle_log "error" "supervisor" "bake_failed" \
            "{\"entity\":\"$entity\",\"exit_code\":$exit_code,\"stderr_tail\":\"$stderr_tail\"}" 2>/dev/null || true
    fi
}

# #388 (docs/specs/HARD_STOP_RESILIENCE.md R1): a bake that cannot save for lack
# of space must not stay silent. The supervisor sends ONE warning per 6 hours
# for that home and shows one Activity tray entry (status waiting) until a bake
# of that home succeeds. The supervisor cannot call PHP in-process, so the tray
# entry is made by a short php child, like _publish_storage_status. All of it
# is best effort.
AICLI_MANAGER_PHP="${AICLI_MANAGER_PHP:-/usr/local/emhttp/plugins/unraid-aicliagents/src/includes/AICliAgentsManager.php}"

# _bake_no_space_tray <open|close> <id> <need_mb> <free_mb> — create/finish the
# tray entry bake_no_space_<id>. Skipped in a sandboxed test run (AICLI_JOBS_DIR
# set), without php, or without the manager include.
_bake_no_space_tray() {
    [ -z "${AICLI_JOBS_DIR:-}" ] || return 0
    [ -f "$AICLI_MANAGER_PHP" ] || return 0
    command -v php >/dev/null 2>&1 || return 0
    local safe_id="${2//[^a-zA-Z0-9_-]/_}"
    (
        if [ -n "${SUP_LOCK_FD:-}" ]; then
            exec {SUP_LOCK_FD}>&-
        fi
        timeout 20 php -d display_errors=0 -r '
            require_once $argv[1];
            \AICliAgents\Services\EventActor::$override = ["type" => "system"];
            $op = "bake_no_space_" . $argv[3];
            if ($argv[2] === "open") {
                \AICliAgents\Services\ActivityService::register($op, "storage", "Not enough boot disk space to save the home",
                    ["meta" => ["entity" => "home/" . $argv[3], "need_mb" => $argv[4], "free_mb" => $argv[5]]]);
                \AICliAgents\Services\ActivityService::wait($op, "Your changes are in RAM and not saved. Free some space on the boot disk, then save again");
            } else {
                \AICliAgents\Services\ActivityService::finish($op);
            }' -- "$AICLI_MANAGER_PHP" "$1" "$safe_id" "${3:-0}" "${4:-unknown}" >/dev/null 2>&1
    ) || true
}

# _bake_no_space_alert <type> <id> — the bake of <type>/<id> was deferred for
# no_space. Notify (once per 6 hours) and make the tray entry (once, until a
# bake succeeds).
_bake_no_space_alert() {
    local type="${1:-}" id="${2:-}" safe_id need="0" free="unknown" f
    [ -n "$id" ] || return 0
    safe_id="${id//[^a-zA-Z0-9_-]/_}"
    f="${MOUNT_ROOT}/.bake_no_space_${type}_${safe_id}"
    [ -f "$f" ] && read -r need free < "$f" 2>/dev/null
    _supervisor_notify "warning" "AICliAgents: not enough boot disk space to save the home" \
        "Saving '$id' needs about ${need} MB of free space on the boot disk and only ${free} MB is free. Nothing was saved; your changes stay in RAM and are lost if the server restarts. Free some space (Storage, Boot disk space, shows what uses it), then save again." \
        "bake_no_space_${id}" 21600 "" "bake_no_space"
    mkdir -p "$_NOTIFIED_DIR" 2>/dev/null || true
    if [ ! -f "${_NOTIFIED_DIR}/tray_bake_no_space_${safe_id}" ]; then
        : > "${_NOTIFIED_DIR}/tray_bake_no_space_${safe_id}" 2>/dev/null || true
        _bake_no_space_tray open "$id" "$need" "$free"
    fi
    return 0
}

# _bake_no_space_clear <type> <id> — a bake of <type>/<id> was saved: finish the
# tray entry and forget the figures. A cheap file test when nothing is open.
_bake_no_space_clear() {
    local type="${1:-}" id="${2:-}" safe_id
    safe_id="${id//[^a-zA-Z0-9_-]/_}"
    rm -f "${MOUNT_ROOT}/.bake_no_space_${type}_${safe_id}" 2>/dev/null || true
    [ -f "${_NOTIFIED_DIR}/tray_bake_no_space_${safe_id}" ] || return 0
    rm -f "${_NOTIFIED_DIR}/tray_bake_no_space_${safe_id}" 2>/dev/null || true
    _bake_no_space_tray close "$id"
    return 0
}

# ---------------------------------------------------------------------------
# Only an explicit workflow may close sessions to consolidate. Policy maintenance
# must wait for natural idle; its storagectl call also has a mount-busy guard.
_consolidate_reason_closes_home() {
    case "${1:-}" in
        user_consolidate|pre_migrate|post_migrate) return 0 ;;
        *) return 1 ;;
    esac
}

# Op handler: consolidate
# Spawns a child process running consolidate_layers.sh.
# ---------------------------------------------------------------------------
_op_consolidate() {
    local type="${1:-}"
    local id="${2:-}"
    local reason="${3:-threshold}"

    local entity="${type}/${id}"

    # Check if consolidate is disabled for this entity
    if _halt_exists "$entity" "consolidate-disabled"; then
        log_warn "Consolidate disabled for $entity — skipping. Use 'Resume' in the UI to re-enable."
        return 0
    fi

    local persist_path=""
    if [ "$type" = "home" ]; then
        persist_path="$(home_persist_path "$id" 2>/dev/null)"
    else
        persist_path="$(agent_persist_path 2>/dev/null)"
    fi

    local max_dur
    max_dur=$(_consolidate_max_duration "$persist_path" "$type" "$id")

    local started_at
    started_at=$(date +%s)

    log_info "Starting consolidate: $entity (reason=$reason)"
    lifecycle_log "info" "supervisor" "consolidate_start" \
        "{\"entity\":\"$entity\",\"reason\":\"$reason\"}" 2>/dev/null || true

    # User-requested consolidation and migration are explicit close/resume workflows.
    # Automatic policy work is maintenance and must never terminate live sessions.
    if [ "$type" = "home" ] && _consolidate_reason_closes_home "$reason"; then
        log_info "Consolidate close phase: closing sessions for home/$id"
        [ -n "$_CURRENT_JOB_ID" ] && job_ledger_set_phase "$_CURRENT_JOB_ID" "closing" 2>/dev/null
        _close_home_for_consolidate "$id"
    fi
    # Forgejo #454: the child sets its own phases through this job id.
    export AICLI_JOB_ID="${_CURRENT_JOB_ID:-}"

    # Spawn child — subshell drops the inherited single-instance lock fd FIRST
    # (Bug #757); see _op_bake. A consolidate can run for many minutes; an
    # orphaned one must not block a fresh supervisor.
    # #443: the write of the new layer reports its mksquashfs percentage to this file, the
    # same file a save uses (SupervisorService::bakePercentPath), so the card and the tray
    # read one place. The merge also writes it to its task-status file (#454).
    local consol_pct_file="${MOUNT_ROOT}/bake-pct-${type//[^a-z]/}-${id//[^A-Za-z0-9._-]/_}"
    rm -f "$consol_pct_file" 2>/dev/null || true
    set -m   # #581: the job runs in its own process group, so the watchdog can signal the whole tree
    (
        [ -n "${SUP_LOCK_FD:-}" ] && exec {SUP_LOCK_FD}>&- 2>/dev/null
        export AICLI_BAKE_PCT_FILE="$consol_pct_file"
        exec bash "${STORAGE_DIR}/storagectl.sh" consolidate --type "$type" --id "$id" --persist "$persist_path" >/dev/null 2>&1
    ) &
    local child_pid=$!
    set +m

    _CHILD_PID="$child_pid"
    _CHILD_OP="consolidate"
    _CHILD_ENTITY="$entity"
    _CHILD_STARTED_AT="$started_at"
    _CHILD_MAX_DURATION="$max_dur"

    local qdepth
    qdepth="$(queue_depth 2>/dev/null || echo 0)"
    local work_json
    work_json="$(_running_work_json "consolidate" "$entity" "$child_pid" "$started_at" "$max_dur" "$qdepth")"
    _atomic_json_write "$WORKFILE" "$work_json" || true
    _atomic_json_write "$STATUSFILE" "$(_status_json running consolidate "$entity" "$qdepth" "$_LAST_COMPLETED_AT")" || true

    # Wait for child (#175: immune to trapped-signal interruption; ceiling
    # enforced inline via the watchdog while blocked here)
    _wait_op_child "$child_pid"
    local exit_code="$_WAIT_OP_RC"
    _OP_EXIT="$exit_code"   # S-08: recorded verbatim in the job ledger (if tracked)

    _CHILD_PID=""
    _CHILD_OP=""
    _CHILD_ENTITY=""

    local now
    now=$(date +%s)
    _LAST_COMPLETED_AT="$now"
    rm -f "$consol_pct_file" 2>/dev/null || true   # #443: the percentage belongs to this merge only

    if [ "$exit_code" -eq 0 ]; then
        # #443: keep the duration of a completed merge for the next estimate.
        _run_history_record consolidate "$type" "$id" "$((now - started_at))" 0
        # Reset failure counter on success
        _consolidate_fail_reset "$entity"
        log_info "Consolidate completed: $entity"
        lifecycle_log "info" "supervisor" "consolidate_ok" \
            "{\"entity\":\"$entity\"}" 2>/dev/null || true
        # HOME_CONSOLIDATE_CLOSE_RELAUNCH R3: a successful home consolidate
        # auto-relaunches the sessions the manual consolidate closed (resumed,
        # across all the user's agents). Only on success (not exit 2 defer / not
        # failure), keyed by the consolidate id = the user. No-op if no manifest.
        if [ "$type" = "home" ]; then
            [ -n "$_CURRENT_JOB_ID" ] && job_ledger_set_phase "$_CURRENT_JOB_ID" "relaunching" 2>/dev/null
            _relaunch_home_sessions "$id" "$_CURRENT_JOB_ID"
        fi
    elif [ "$exit_code" -eq 2 ]; then
        # WP #922: exit 2 = deferred (mount busy / writes during bake). Not a
        # failure — the script declined to proceed because a session was holding
        # the merged mount open. Don't increment fail count, don't escalate.
        # Reset the counter too — a clean defer should clear any prior counter
        # state since "we couldn't try" is different from "we tried and failed".
        _consolidate_fail_reset "$entity"
        log_info "Consolidate deferred (busy): $entity — will retry next tick"
        lifecycle_log "info" "supervisor" "consolidate_deferred" \
            "{\"entity\":\"$entity\"}" 2>/dev/null || true
    else
        # Increment failure counter
        local fail_count
        fail_count=$(_consolidate_fail_increment "$entity")

        # WP #922: splice the script's debug.log tail into the lifecycle event
        # so the cause survives even if /tmp/.../debug.log rotates before
        # someone investigates. The tail was written by common.sh's failure
        # trap. We escape for JSON and cap at 2KB to keep the lifecycle log
        # compact.
        local safe_type safe_id stderr_tail tail_path
        safe_type=$(printf '%s' "$type" | tr -c 'A-Za-z0-9_.-' '_')
        safe_id=$(printf '%s' "$id"     | tr -c 'A-Za-z0-9_.-' '_')
        tail_path="${MOUNT_ROOT}/.stderr_tail_${safe_type}_${safe_id}.txt"
        stderr_tail=""
        if [ -f "$tail_path" ]; then
            stderr_tail=$(head -c 2000 "$tail_path" 2>/dev/null \
                | tr -d '\r' \
                | sed 's/\\/\\\\/g; s/"/\\"/g; s/\t/    /g' \
                | tr '\n' ' ')
            rm -f "$tail_path" 2>/dev/null || true
        fi

        log_error "Consolidate failed: $entity (exit=$exit_code, fail_count=$fail_count)"
        lifecycle_log "error" "supervisor" "consolidate_failed" \
            "{\"entity\":\"$entity\",\"exit_code\":$exit_code,\"fail_count\":$fail_count,\"stderr_tail\":\"$stderr_tail\"}" 2>/dev/null || true

        # HOME_CONSOLIDATE_INPROGRESS_GUARD R4: a FAILED home consolidate is a
        # terminal outcome (unlike exit 2 = deferred, which retries) — clear the
        # per-user start guard so the user can launch sessions again. We do NOT
        # relaunch on failure (the home may be in a bad state); the user starts
        # manually. id == the user for a home consolidate.
        if [ "$type" = "home" ]; then
            _clear_home_consolidating "$id" "$_CURRENT_JOB_ID"
        fi

        if [ "$fail_count" -ge 2 ]; then
            _write_halt "$entity" "consolidate-disabled" "Two consecutive consolidate failures"
            local _lbl
            _lbl="$(aicli_entity_label "$entity")"
            _supervisor_notify "critical" "AICliAgents: the automatic storage tidy-up for ${_lbl} is paused" \
                "The storage tidy-up for ${_lbl} failed twice, so the plugin paused it. Without tidy-ups the saved layers keep growing and use more of the boot disk. Open the Storage tab and run the tidy-up by hand to start it again." \
                "consolidate_disabled_${entity}" 86400 "" "consolidation_disabled"
            lifecycle_log "critical" "supervisor" "consolidate_auto_disabled" \
                "{\"entity\":\"$entity\",\"fail_count\":$fail_count}" 2>/dev/null || true
        fi
    fi

}

# ---------------------------------------------------------------------------
# S-08 (#1353): Op handler: mount — async storage job model.
#
# Mirrors _op_bake's child pattern (subshell drops the single-instance lock fd,
# exec's storagectl, watchdog ceiling) for the `mount` verb. Mounts are user-
# facing (a workspace open is waiting on them) so they arrive at priority 05
# (user-click tier). Watchdog ceiling: 120 s (a cold mount assembles the lower
# stack + zram; 10-30 s typical, 120 s is the hard cap from the S-08 report).
#
# Entity-lock discipline: a queued mount must not race a bake/consolidate of
# the same entity. The supervisor itself runs ONE op at a time, so the only
# raceable writer is an out-of-band bake (shutdown fallback, install-bg). We
# PROBE the shared per-entity bake lock (/var/run/aicli-bake-<type>-<id>.lock,
# same probe storagectl's _lock_held uses) and defer-requeue when held —
# never grab it (op_bake's own post-bake op_mount remount would self-deadlock
# if op_mount required the bake lock; op_mount's mount-op lock + busy-arbiter
# already make the remount itself safe by construction).
#
# Sets _OP_EXIT + _OP_DEFER_REASON for the job-ledger finaliser.
# ---------------------------------------------------------------------------
_MOUNT_MAX_DURATION_S=120

# Backoff schedule for deferred mount requeues: attempt 1 → 10 s, 2 → 30 s,
# 3+ → 60 s (capped), until STORAGE_TARGET_WAIT_S total elapsed. Pure.
_mount_retry_delay() {
    case "${1:-1}" in
        1) echo 10 ;;
        2) echo 30 ;;
        *) echo 60 ;;
    esac
}

# ---- #350: upgrade activation retry state ------------------------------------
# docs/specs/UPGRADE_ACTIVATION_WITHOUT_CLOSED_SET.md "2026-09-29".
# Before: an activation mount that FAILED (exit 1) parked no retry. The sweep
# (_check_pending_agent_upgrades) queued it again on the next tick, so it ran
# every 7-8 s with no backoff and logged three lines each time (codex-cli on
# .4: 717 failures in 90 minutes). Now every try that does not succeed parks a
# retry with a growing delay, the log shows one line per change of outcome, and
# after UPGRADE_ACTIVATION_MAX_FAILURES failures in a row the activation halts.
# A session close (UpgradeRelaunchService::nudgeActivation) or a new install
# (schedulePendingActivation) arms it again. A defer (exit 2: the old version
# is still held) never halts: holders can run for days.
UPGRADE_ACTIVATION_MAX_FAILURES="${UPGRADE_ACTIVATION_MAX_FAILURES:-6}"

# Delay before retry N: 15 → 30 → 60 → 120 → 300 → 600 s (capped). Pure.
_upgrade_activation_retry_delay() {
    case "${1:-1}" in
        1) echo 15 ;;
        2) echo 30 ;;
        3) echo 60 ;;
        4) echo 120 ;;
        5) echo 300 ;;
        *) echo 600 ;;
    esac
}

# The state file for one activation job: key=value lines (tries, fails,
# outcome, halted). It sits beside the job's .retry file; only *.retry files
# are re-enqueued, so the pen never reads it as a job.
_ua_state_file() { printf '%s/%s.activation' "$JOB_RETRY_DIR" "$1"; }
_ua_state_get() {
    local f; f="$(_ua_state_file "$1")"
    [ -f "$f" ] || return 0
    sed -n "s/^$2=//p" "$f" 2>/dev/null | head -1
}
# _ua_state_set <job_id> <tries> <fails> <outcome> <halted>
_ua_state_set() {
    local f tmp; f="$(_ua_state_file "$1")"; tmp="$f.tmp.$$"
    mkdir -p "$JOB_RETRY_DIR" 2>/dev/null || true
    printf 'tries=%s\nfails=%s\noutcome=%s\nhalted=%s\n' "$2" "$3" "$4" "$5" > "$tmp" 2>/dev/null \
        && mv -f "$tmp" "$f" 2>/dev/null
}
_ua_state_clear() { rm -f "$(_ua_state_file "$1")" 2>/dev/null || true; }

# _ua_outcome <exit_code> <defer_reason> — the outcome word for one try.
_ua_outcome() {
    case "$1" in
        0) echo "done" ;;
        2) echo "deferred:${2:-unknown}" ;;
        *) echo "failed:$1" ;;
    esac
}

# _finalize_upgrade_activation <job_id> <type> <id> <exit_code> <defer> <priority> <trace>
# Sets UA_STATE (done|deferred|failed) and UA_ATTEMPT for the job ledger.
_finalize_upgrade_activation() {
    local job_id="$1" type="$2" id="$3" rc="$4" defer="$5" priority="${6:-1}" trace="${7:-}"
    local entity="${type}/${id}" outcome prev tries fails now delay
    outcome="$(_ua_outcome "$rc" "$defer")"
    prev="$(_ua_state_get "$job_id" outcome)"
    tries="$(_ua_state_get "$job_id" tries)"; case "$tries" in ''|*[!0-9]*) tries=0 ;; esac
    fails="$(_ua_state_get "$job_id" fails)"; case "$fails" in ''|*[!0-9]*) fails=0 ;; esac
    tries=$(( tries + 1 ))
    UA_ATTEMPT="$tries"
    if [ "$rc" -eq 0 ]; then
        UA_STATE="done"
        _ua_state_clear "$job_id"
        return 0
    fi
    case "$outcome" in failed:*) fails=$(( fails + 1 )) ;; *) fails=0 ;; esac
    if [ "$fails" -ge "$UPGRADE_ACTIVATION_MAX_FAILURES" ]; then
        UA_STATE="failed"
        _ua_state_set "$job_id" "$tries" "$fails" "$outcome" 1
        rm -f "$JOB_RETRY_DIR/${job_id}.retry" 2>/dev/null || true
        log_warn "Upgrade activation for $entity failed $fails times in a row ($outcome) — halted until a session of the agent closes or the agent is installed again"
        lifecycle_log "warn" "supervisor" "upgrade_activation_halted" \
            "{\"entity\":\"$entity\",\"job_id\":\"$job_id\",\"attempt\":$tries,\"failures\":$fails,\"outcome\":\"$outcome\"}" 2>/dev/null || true
        _supervisor_notify "warning" "AICliAgents: Agent update not activated" \
            "The new version of $id is installed, but switching to it failed $fails times ($outcome). Workspaces keep the version they run. Close the workspaces of $id, or install the agent again, to try once more." \
            "upgrade_activation_halted_${entity}" 3600 "" "agent_update_not_activated"
        return 0
    fi
    [ "$rc" -eq 2 ] && UA_STATE="deferred" || UA_STATE="failed"
    delay="$(_upgrade_activation_retry_delay "$tries")"
    now=$(date +%s)
    mkdir -p "$JOB_RETRY_DIR" 2>/dev/null || true
    local trace_kv=""
    [ -n "$trace" ] && trace_kv=",\"trace\":\"$trace\""
    _atomic_json_write "$JOB_RETRY_DIR/${job_id}.retry" \
        "$(printf '{"job_id":"%s","type":"%s","id":"%s","op":"mount","reason":"upgrade_relaunch","priority":%d,"retry_at":%d%s}' \
            "$job_id" "$type" "$id" "$priority" "$(( now + delay ))" "$trace_kv")" || true
    _ua_state_set "$job_id" "$tries" "$fails" "$outcome" 0
    # One line per change of outcome, not one per try.
    if [ "$outcome" != "$prev" ]; then
        lifecycle_log "info" "supervisor" "upgrade_activation_requeued" \
            "{\"entity\":\"$entity\",\"job_id\":\"$job_id\",\"attempt\":$tries,\"retry_in_s\":$delay,\"outcome\":\"$outcome\",\"defer_reason\":\"$defer\"}" 2>/dev/null || true
        log_info "Upgrade activation for $entity: $outcome — retry #$(( tries + 1 )) in ${delay}s (the delay grows to 600s; later tries with the same result are not logged)"
    fi
    return 0
}

# _ua_quiet_retry <job_id> — true when this activation try is a retry: its
# start and a repeated outcome are then not logged again.
_ua_quiet_retry() {
    local t; t="$(_ua_state_get "$1" tries)"
    case "$t" in ''|*[!0-9]*|0) return 1 ;; esac
    return 0
}

# #350: the supervisor is a production daemon. A smoke test that restarts it
# (bash aicli-supervisor.sh start) passes on its own environment, and the smoke
# exports AICLI_ITEST_BACKEND=flash. effective_backend then read EVERY
# plain-folder agent as a layer stack, and the activation mount of codex-cli
# took the layer path ("No lower layers found ... empty stack") for hours.
# Test hooks never apply to the daemon: drop them at start.
# #353 (2026-09-29): the smoke harness also exports SMOKE_* (SMOKE_REPORT_JSON
# and others). No production script reads SMOKE_*, so drop them too.
# _SCRUBBED_TEST_HOOKS holds the number of variables dropped. The start command
# uses it to re-exec the script: `unset` changes only what children inherit,
# so /proc/<pid>/environ of the daemon, and every global that the script
# computed from the environment while it was sourced, still show the test
# values. A re-exec starts the daemon with a clean environment (same pid).
_SCRUBBED_TEST_HOOKS=0
_scrub_test_hook_env() {
    local v
    _SCRUBBED_TEST_HOOKS=0
    for v in $(compgen -e); do
        case "$v" in
            AICLI_ITEST_*|SMOKE_*)
                unset "$v"
                _SCRUBBED_TEST_HOOKS=$((_SCRUBBED_TEST_HOOKS + 1))
                ;;
        esac
    done
    return 0
}

_op_mount() {
    local type="${1:-}"
    local id="${2:-}"
    local reason="${3:-workspace_open}"

    local persist_path=""
    if [ "$type" = "home" ]; then
        persist_path="$(home_persist_path "$id" 2>/dev/null)"
    else
        persist_path="$(agent_persist_path 2>/dev/null)"
    fi

    local entity="${type}/${id}"
    _OP_EXIT=""
    _OP_DEFER_REASON=""

    # A recovered workspace may supersede an old forced-upgrade closed set
    # while its durable mount retry is still queued. Never activate that stale
    # job after the manifest has been retired: doing so can disturb the healthy
    # replacement sessions that made the old job obsolete.
    if [ "$type" = "agent" ] && [ "$reason" = "upgrade_relaunch" ] \
        && ! _has_pending_agent_upgrade "$id"; then
        log_info "Skipping obsolete upgrade activation: $entity (manifest retired)"
        lifecycle_log "info" "supervisor" "upgrade_activation_superseded" \
            "{\"entity\":\"$entity\"}" 2>/dev/null || true
        _OP_EXIT=0
        return 0
    fi

    # The migration owns agent storage until it finishes. Keep upgrade
    # activation jobs queued for the next tick instead of starting a workspace
    # against a layer or plain folder while its representation is changing.
    if [ "$type" = "agent" ] && [ "$reason" = "upgrade_relaunch" ] \
        && _backend_migration_active; then
        log_info "Upgrade activation deferred for $entity — storage migration is active"
        lifecycle_log "info" "supervisor" "upgrade_activation_deferred_storage_migration" \
            "{\"entity\":\"$entity\"}" 2>/dev/null || true
        _OP_EXIT=2
        _OP_DEFER_REASON="storage_migration"
        return 0
    fi

    # Entity-lock probe: bake/consolidate in flight for this entity → defer.
    local _lock_id="${id//[^a-zA-Z0-9_-]/_}"
    local bake_lock="/var/run/aicli-bake-${type}-${_lock_id}.lock"
    if [ -e "$bake_lock" ] && ! ( exec 7>"$bake_lock"; flock -n 7 ) 2>/dev/null; then
        log_info "Mount deferred for $entity — entity bake lock held (bake/consolidate in flight)"
        lifecycle_log "info" "supervisor" "mount_deferred_bake_lock" \
            "{\"entity\":\"$entity\"}" 2>/dev/null || true
        _OP_EXIT=2
        _OP_DEFER_REASON="bake_lock_held"
        return 0
    fi

    local started_at
    started_at=$(date +%s)

    # #350: an activation retry logs its start and its outcome only when the
    # outcome changes (_finalize_upgrade_activation logs the change).
    local ua_job="" ua_quiet=0 ua_prev=""
    if [ "$type" = "agent" ] && [ "$reason" = "upgrade_relaunch" ]; then
        ua_job="upgrade-agent-${id//[^A-Za-z0-9._-]/_}"
        if _ua_quiet_retry "$ua_job"; then
            ua_quiet=1
            ua_prev="$(_ua_state_get "$ua_job" outcome)"
        fi
    fi

    if [ "$ua_quiet" -ne 1 ]; then
        log_info "Starting mount: $entity (reason=$reason)"
        lifecycle_log "info" "supervisor" "mount_start" \
            "{\"entity\":\"$entity\",\"reason\":\"$reason\"}" 2>/dev/null || true
    fi

    # Spawn child — subshell drops the inherited single-instance lock fd FIRST
    # (Bug #757); see _op_bake. op_mount defaults --owner to the id for homes,
    # so no owner threading is needed here.
    set -m   # #581: the job runs in its own process group, so the watchdog can signal the whole tree
    (
        [ -n "${SUP_LOCK_FD:-}" ] && exec {SUP_LOCK_FD}>&- 2>/dev/null
        # The probe above already found the lock free, and a mount job that
        # defers is requeued with backoff: do not also wait inside storagectl
        # and hold the work loop (AICLI_MOUNT_LOCK_WAIT_S=0 = probe once).
        AICLI_MOUNT_LOCK_WAIT_S=0 exec bash "${STORAGE_DIR}/storagectl.sh" mount --type "$type" --id "$id" --persist "$persist_path" >/dev/null 2>&1
    ) &
    local child_pid=$!
    set +m

    _CHILD_PID="$child_pid"
    _CHILD_OP="mount"
    _CHILD_ENTITY="$entity"
    _CHILD_STARTED_AT="$started_at"
    _CHILD_MAX_DURATION="$_MOUNT_MAX_DURATION_S"

    local qdepth
    qdepth="$(queue_depth 2>/dev/null || echo 0)"
    _atomic_json_write "$WORKFILE" "$(_running_work_json "mount" "$entity" "$child_pid" "$started_at" "$_MOUNT_MAX_DURATION_S" "$qdepth")" || true
    _atomic_json_write "$STATUSFILE" "$(_status_json running mount "$entity" "$qdepth" "$_LAST_COMPLETED_AT")" || true

    # Wait for child (#175: immune to trapped-signal interruption; ceiling
    # enforced inline via the watchdog while blocked here)
    _wait_op_child "$child_pid"
    local exit_code="$_WAIT_OP_RC"
    _OP_EXIT="$exit_code"

    _CHILD_PID=""
    _CHILD_OP=""
    _CHILD_ENTITY=""

    local now
    now=$(date +%s)
    _LAST_COMPLETED_AT="$now"

    # On a defer (exit 2) read the op's reason marker (written by _op_defer in
    # the ops library; head -1, never reinterpreted).
    if [ "$exit_code" -eq 2 ]; then
        # Marker path mirrors storagectl's _read_defer_reason (type is home|agent,
        # id sanitised exactly like commit_stack's _LOCK_ID).
        local safe_id marker
        safe_id="${id//[^a-zA-Z0-9_-]/_}"
        marker="${MOUNT_ROOT}/.bake_defer_reason_${type}_${safe_id}"
        [ -f "$marker" ] && _OP_DEFER_REASON="$(head -1 "$marker" 2>/dev/null | tr -d '\n')"
    fi

    if [ "$exit_code" -eq 0 ]; then
        if [ "$type" = "agent" ] && [ "$reason" = "upgrade_relaunch" ]; then
            if ! _relaunch_pending_agent_upgrade "$id"; then
                exit_code=1
                _OP_EXIT=1
            fi
        fi
    fi

    if [ "$exit_code" -eq 0 ]; then
        log_info "Mount completed: $entity"
        lifecycle_log "info" "supervisor" "mount_ok" \
            "{\"entity\":\"$entity\"}" 2>/dev/null || true
    elif [ "$ua_quiet" -eq 1 ] && [ "$(_ua_outcome "$exit_code" "${_OP_DEFER_REASON:-}")" = "$ua_prev" ]; then
        :   # #350: the same outcome as the last try — already logged once
    elif [ "$exit_code" -eq 2 ]; then
        log_info "Mount deferred: $entity (reason=${_OP_DEFER_REASON:-unknown})"
        lifecycle_log "info" "supervisor" "mount_deferred" \
            "{\"entity\":\"$entity\",\"defer_reason\":\"${_OP_DEFER_REASON:-}\"}" 2>/dev/null || true
    else
        log_error "Mount failed: $entity (exit=$exit_code)"
        lifecycle_log "error" "supervisor" "mount_failed" \
            "{\"entity\":\"$entity\",\"exit_code\":$exit_code}" 2>/dev/null || true
    fi
}

# ---------------------------------------------------------------------------
# S-10 (#1354): Op handler: graduate — migrate a flash entity to passthrough.
#
# Mirrors _op_bake's child pattern (subshell drops the single-instance lock fd,
# exec's storagectl graduate, watchdog ceiling). User-initiated from the Storage
# tab recommendation → priority 05 (user tier). Ceiling 7200 s: the op chains
# flush + consolidate + rsync of a whole home. op_graduate serialises itself on
# the per-entity bake lock for its destructive phase (and defers exit-2 when a
# bake holds it), so no lock probe is needed here.
# Sets _OP_EXIT + _OP_DEFER_REASON for the job-ledger finaliser.
# ---------------------------------------------------------------------------
_GRADUATE_MAX_DURATION_S=7200

# Backoff schedule for deferred graduate requeues: attempt 1 → 60 s, 2 → 300 s,
# 3+ → 600 s (capped), until GRADUATE_WAIT_CAP_S (24 h) total elapsed. Pure.
_graduate_retry_delay() {
    case "${1:-1}" in
        1) echo 60 ;;
        2) echo 300 ;;
        *) echo 600 ;;
    esac
}

# OP#1381: backoff schedule for a deferred user-initiated consolidate/bake whose
# overlay is still busy. Shorter than graduate's — a user who clicked Consolidate
# wants it to land as soon as the workspace closes, so the early retries are tight;
# the cap (USER_CONSOLIDATE_WAIT_CAP_S) bounds the total wait.
_user_consolidate_retry_delay() {
    case "${1:-1}" in
        1) echo 15 ;;
        2) echo 60 ;;
        *) echo 120 ;;
    esac
}

_op_graduate() {
    local type="${1:-}"
    local id="${2:-}"
    local reason="${3:-user_graduate}"

    local persist_path=""
    if [ "$type" = "home" ]; then
        persist_path="$(home_persist_path "$id" 2>/dev/null)"
    else
        persist_path="$(agent_persist_path 2>/dev/null)"
    fi

    local entity="${type}/${id}"
    _OP_EXIT=""
    _OP_DEFER_REASON=""

    local started_at
    started_at=$(date +%s)

    log_info "Starting graduate: $entity (reason=$reason)"
    lifecycle_log "info" "supervisor" "graduate_start" \
        "{\"entity\":\"$entity\",\"reason\":\"$reason\"}" 2>/dev/null || true

    # #496 (CONVERT_LAYERED_TO_PLAIN_FOLDERS.md): "Convert to plain folders" is an
    # explicit close/resume workflow, the same as a user tidy-up: close every
    # session of the home first, relaunch them after a successful conversion.
    local closes_home=0
    if [ "$type" = "home" ] && [ "$reason" = "user_convert" ]; then
        closes_home=1
        log_info "Convert close phase: closing sessions for home/$id"
        [ -n "$_CURRENT_JOB_ID" ] && job_ledger_set_phase "$_CURRENT_JOB_ID" "closing" 2>/dev/null
        _close_home_for_consolidate "$id"
    fi
    # BOOT_DISK_SPACE.md R3: "Convert agents to plain folders" closes only the
    # sessions of this one agent and opens them again afterwards.
    local closes_agent=0
    if [ "$type" = "agent" ] && [ "$reason" = "user_convert" ]; then
        closes_agent=1
        log_info "Convert close phase: closing sessions for agent/$id"
        [ -n "$_CURRENT_JOB_ID" ] && job_ledger_set_phase "$_CURRENT_JOB_ID" "closing" 2>/dev/null
        _close_agent_for_convert "$id"
    fi
    # The child sets its own phases (checking, copying, freeing, copying-back,
    # switching) through this job id.
    export AICLI_JOB_ID="${_CURRENT_JOB_ID:-}"

    # Spawn child — subshell drops the inherited single-instance lock fd FIRST
    # (Bug #757); see _op_bake.
    set -m   # #581: the job runs in its own process group, so the watchdog can signal the whole tree
    (
        [ -n "${SUP_LOCK_FD:-}" ] && exec {SUP_LOCK_FD}>&- 2>/dev/null
        AICLI_GRADUATE_REASON="$reason" exec bash "${STORAGE_DIR}/storagectl.sh" graduate --type "$type" --id "$id" --persist "$persist_path" >/dev/null 2>&1
    ) &
    local child_pid=$!
    set +m

    _CHILD_PID="$child_pid"
    _CHILD_OP="graduate"
    _CHILD_ENTITY="$entity"
    _CHILD_STARTED_AT="$started_at"
    _CHILD_MAX_DURATION="$_GRADUATE_MAX_DURATION_S"

    local qdepth
    qdepth="$(queue_depth 2>/dev/null || echo 0)"
    _atomic_json_write "$WORKFILE" "$(_running_work_json "graduate" "$entity" "$child_pid" "$started_at" "$_GRADUATE_MAX_DURATION_S" "$qdepth")" || true
    _atomic_json_write "$STATUSFILE" "$(_status_json running graduate "$entity" "$qdepth" "$_LAST_COMPLETED_AT")" || true

    # Wait for child (#175: immune to trapped-signal interruption; ceiling
    # enforced inline via the watchdog while blocked here)
    _wait_op_child "$child_pid"
    local exit_code="$_WAIT_OP_RC"
    _OP_EXIT="$exit_code"

    _CHILD_PID=""
    _CHILD_OP=""
    _CHILD_ENTITY=""

    local now
    now=$(date +%s)
    _LAST_COMPLETED_AT="$now"

    # Read the op's reason marker on a defer (exit 2) or precondition (exit 4).
    if [ "$exit_code" -eq 2 ] || [ "$exit_code" -eq 4 ]; then
        local safe_id marker
        safe_id="${id//[^a-zA-Z0-9_-]/_}"
        marker="${MOUNT_ROOT}/.bake_defer_reason_${type}_${safe_id}"
        [ -f "$marker" ] && _OP_DEFER_REASON="$(head -1 "$marker" 2>/dev/null | tr -d '\n')"
    fi

    if [ "$exit_code" -eq 0 ]; then
        log_info "Graduate completed: $entity"
        lifecycle_log "info" "supervisor" "graduate_ok" \
            "{\"entity\":\"$entity\"}" 2>/dev/null || true
        if [ "$type" = "home" ]; then
            _supervisor_notify "normal" "AICliAgents: Home is now plain folders" \
                "The home of $id is now plain folders. It no longer needs tidy-ups. The old layers are kept for ${GRADUATED_RETENTION_DAYS} days." \
                "graduate_ok_${entity}" 3600 "" "convert_done"
        elif [ "$closes_agent" -eq 1 ]; then
            _supervisor_notify "normal" "AICliAgents: Agent is now plain folders" \
                "The agent $id is now plain folders. It starts faster and needs no merges. The old layers are kept for ${GRADUATED_RETENTION_DAYS} days; you can remove them sooner in Storage, Boot disk space." \
                "graduate_ok_${entity}" 3600 "" "convert_done"
        else
            local _lbl
            _lbl="$(aicli_entity_label "$entity")"
            _supervisor_notify "normal" "AICliAgents: storage is now plain folders" \
                "The storage of ${_lbl} now uses plain folders, not compressed layers. The old layers are kept for ${GRADUATED_RETENTION_DAYS} days." \
                "graduate_ok_${entity}" 3600 "" "convert_done"
        fi
        if [ "$closes_home" -eq 1 ]; then
            [ -n "$_CURRENT_JOB_ID" ] && job_ledger_set_phase "$_CURRENT_JOB_ID" "relaunching" 2>/dev/null
            _relaunch_home_sessions "$id" "$_CURRENT_JOB_ID"
        fi
        if [ "$closes_agent" -eq 1 ]; then
            [ -n "$_CURRENT_JOB_ID" ] && job_ledger_set_phase "$_CURRENT_JOB_ID" "relaunching" 2>/dev/null
            _relaunch_agent_convert_set "$id"
        fi
    elif [ "$exit_code" -eq 2 ]; then
        log_info "Graduate deferred: $entity (reason=${_OP_DEFER_REASON:-unknown})"
        lifecycle_log "info" "supervisor" "graduate_deferred" \
            "{\"entity\":\"$entity\",\"defer_reason\":\"${_OP_DEFER_REASON:-}\"}" 2>/dev/null || true
    elif [ "$exit_code" -eq 4 ] && [ "${_OP_DEFER_REASON:-}" = "entity_removed" ]; then
        # #920: the home was removed while the move ran. Nothing to say and no
        # session to open again: the home is gone on purpose.
        log_info "Graduate stopped: $entity was removed while it ran"
        lifecycle_log "info" "supervisor" "graduate_skipped_removed" \
            "{\"entity\":\"$entity\"}" 2>/dev/null || true
        # The start guard of a "Convert to plain folders" job goes too (it is
        # cleared in _relaunch_home_sessions, which a removed home skips).
        [ "$closes_home" -eq 1 ] && _clear_home_consolidating "$id" "$_CURRENT_JOB_ID"
    elif [ "$exit_code" -eq 4 ]; then
        log_warn "Graduate precondition failed: $entity (reason=${_OP_DEFER_REASON:-unknown})"
        lifecycle_log "warn" "supervisor" "graduate_precondition_failed" \
            "{\"entity\":\"$entity\",\"defer_reason\":\"${_OP_DEFER_REASON:-}\"}" 2>/dev/null || true
        local _lbl _lblc
        _lbl="$(aicli_entity_label "$entity")"
        _lblc="$(aicli_entity_label_cap "$entity")"
        if [ "$closes_home" -eq 1 ]; then
            _supervisor_notify "warning" "AICliAgents: ${_lbl} was not converted" \
                "${_lblc} was not converted to plain folders. Nothing was changed. Try again from the Storage tab when no workspace uses it." \
                "graduate_refused_${entity}" 3600 "" "convert_failed"
        fi
        if [ "$closes_agent" -eq 1 ]; then
            _supervisor_notify "warning" "AICliAgents: ${_lbl} was not converted" \
                "${_lblc} was not converted to plain folders. Nothing was changed. Its workspaces open again. Try again from the Storage tab later." \
                "graduate_refused_${entity}" 3600 "" "convert_failed"
            _relaunch_agent_convert_set "$id"
        fi
    fi
    # Refused: the home was not changed and will not be. Open its sessions again.
    # #501: NOT on a deferral (exit 2): the job retries, and a reopened workspace
    # would hold the home again. Relaunching there also lifted the start guard, so
    # every retry closed the workspace, deferred and reopened it (prod02,
    # 2026-10-14). The guard keeps the workspaces closed while the job is deferred;
    # if the retry budget runs out the job fails and the guard goes stale.
    if [ "$closes_home" -eq 1 ] && [ "$exit_code" -eq 4 ] && [ "${_OP_DEFER_REASON:-}" != "entity_removed" ]; then
        [ -n "$_CURRENT_JOB_ID" ] && job_ledger_set_phase "$_CURRENT_JOB_ID" "relaunching" 2>/dev/null
        _relaunch_home_sessions "$id" "$_CURRENT_JOB_ID"
    fi
    if [ "$exit_code" -ne 0 ] && [ "$exit_code" -ne 2 ] && [ "$exit_code" -ne 4 ]; then
        log_error "Graduate failed: $entity (exit=$exit_code)"
        lifecycle_log "error" "supervisor" "graduate_failed" \
            "{\"entity\":\"$entity\",\"exit_code\":$exit_code}" 2>/dev/null || true
        # A failed conversion put the layers back or never touched them: let the
        # user start sessions again, the same as a failed user tidy-up.
        [ "$closes_home" -eq 1 ] && _clear_home_consolidating "$id" "$_CURRENT_JOB_ID"
        # A failed agent conversion put the layers back or never touched them:
        # open its workspaces again.
        [ "$closes_agent" -eq 1 ] && _relaunch_agent_convert_set "$id"
        local _lbl
        _lbl="$(aicli_entity_label "$entity")"
        _supervisor_notify "warning" "AICliAgents: the move of ${_lbl} to plain folders failed" \
            "The move of ${_lbl} to plain folders failed. Nothing changed: your data stays where it was. Try again from the Storage tab. The debug log has the details." \
            "graduate_failed_${entity}" 3600 "" "convert_failed"
    fi
}

# Op handler: backup (HOME_BACKUP.md). The heavy lifting (close/bake/rsync/
# verify/manifest/prune/relaunch) lives in the sourced backup_home.sh
# function _backup_home_execute — this wrapper only owns the job-ledger/
# work-state/watchdog bookkeeping every op handler owns, mirroring _op_bake
# and _op_consolidate above. Only ever dispatched for type=home.
# ---------------------------------------------------------------------------
_op_backup_home() {
    local type="${1:-home}"
    local id="${2:-}"
    local reason="${3:-user_backup_home}"
    local job_id="${4:-}"

    local entity="home/${id}"
    _OP_EXIT=""
    _OP_DEFER_REASON=""

    if [ -z "$id" ] || ! declare -f _backup_home_execute >/dev/null 2>&1; then
        log_error "Home backup for $entity cannot run: missing id or backup_home.sh not loaded"
        _OP_EXIT=1
        return 0
    fi
    if [ -z "$job_id" ]; then
        # backup is always enqueued tracked (StorageHandler::backupHome mints
        # its own job id before enqueueing) — an untracked request has no
        # options sidecar to read and cannot run.
        log_error "Home backup for $entity has no job id — refusing (no options to read)"
        _OP_EXIT=1
        return 0
    fi

    local started_at
    started_at=$(date +%s)
    local max_dur="${BACKUP_MAX_DURATION_S:-3600}"
    local snapshot_limit snapshot_ceiling
    snapshot_limit="$(_secret_guard_limit_seconds snapshot)"
    snapshot_ceiling=$((snapshot_limit + 30))
    [ "$max_dur" -ge "$snapshot_ceiling" ] || max_dur="$snapshot_ceiling"

    log_info "Starting home backup: $entity (reason=$reason, job=$job_id)"
    lifecycle_log "info" "supervisor" "backup_start" \
        "{\"entity\":\"$entity\",\"reason\":\"$reason\",\"job_id\":\"$job_id\"}" 2>/dev/null || true

    # Background subshell (not exec — _backup_home_execute is a sourced bash
    # function, not a separate program) so the watchdog's kill -0/-TERM/-KILL
    # and _wait_op_child still target a real PID, and an orphaned run does not
    # keep the single-instance lock fd held (Bug #757 pattern; see _op_bake).
    set -m   # #581: the job runs in its own process group, so the watchdog can signal the whole tree
    (
        [ -n "${SUP_LOCK_FD:-}" ] && exec {SUP_LOCK_FD}>&- 2>/dev/null
        _backup_home_execute "$id" "$reason" "$job_id"
    ) &
    local child_pid=$!
    set +m

    _CHILD_PID="$child_pid"
    _CHILD_OP="backup"
    _CHILD_ENTITY="$entity"
    _CHILD_STARTED_AT="$started_at"
    _CHILD_MAX_DURATION="$max_dur"

    local qdepth
    qdepth="$(queue_depth 2>/dev/null || echo 0)"
    _atomic_json_write "$WORKFILE" "$(_running_work_json "backup" "$entity" "$child_pid" "$started_at" "$max_dur" "$qdepth")" || true
    _atomic_json_write "$STATUSFILE" "$(_status_json running backup "$entity" "$qdepth" "$_LAST_COMPLETED_AT")" || true

    _wait_op_child "$child_pid"
    local exit_code="$_WAIT_OP_RC"
    _OP_EXIT="$exit_code"

    _CHILD_PID=""
    _CHILD_OP=""
    _CHILD_ENTITY=""

    local now
    now=$(date +%s)
    _LAST_COMPLETED_AT="$now"

    if [ "$exit_code" -eq 0 ]; then
        log_info "Home backup completed: $entity"
        lifecycle_log "info" "supervisor" "backup_ok" "{\"entity\":\"$entity\",\"job_id\":\"$job_id\"}" 2>/dev/null || true
    else
        log_error "Home backup failed: $entity (exit=$exit_code)"
        lifecycle_log "error" "supervisor" "backup_failed" \
            "{\"entity\":\"$entity\",\"job_id\":\"$job_id\",\"exit_code\":$exit_code}" 2>/dev/null || true
        # #581: exit 137 = the job was killed (KILL) before its own cleanup finished.
        # Open the closed sessions again from here. A repeat call is a no-op.
        if [ "$exit_code" -eq 137 ] && declare -f _backup_relaunch_after_kill >/dev/null 2>&1; then
            _backup_relaunch_after_kill "$id" "$job_id"
        fi
    fi
    # The options sidecar has done its job either way — never leak it.
    declare -f _backup_delete_options >/dev/null 2>&1 && _backup_delete_options "$job_id"
}

# Op handler: historymove / historyback (docs/specs/BOOT_DISK_SPACE.md R6, #539), and
# removeold (R4, #552: Remove old versions; runner remove-old-versions.php).
# Moves old conversation sessions of a home to a pool folder, or brings them
# back. The work is in scripts/storage/history-move.php (HistoryJobService::run):
# it reads the job options file, copies and checks each file, writes a progress
# file and a result file that the Activity tray reads. This wrapper owns only
# the job-ledger/work-state bookkeeping every op handler owns. Exit 0 = done,
# any other exit = failed (the reason is in the result file). Never deferred.
# ---------------------------------------------------------------------------
# #1198: the file that holds the stderr of a storage runner. SupervisorService::runnerStderrPath uses the same name.
_history_stderr_path() {
    local dir="${AICLI_HISTORY_STATE_DIR:-${AICLI_STATE_ROOT:-$STATUS_DIR}/history}"
    local safe
    safe="$(printf '%s' "${1:-}" | tr -c 'A-Za-z0-9._-' '_')"
    printf '%s/%s.stderr\n' "${dir%/}" "$safe"
}

_op_history() {
    local op="${1:-historymove}"
    local type="${2:-home}"
    local id="${3:-}"
    local reason="${4:-user_history}"
    local job_id="${5:-}"

    local entity="${type}/${id}"
    _OP_EXIT=""
    _OP_DEFER_REASON=""

    local runner="${STORAGE_DIR:-}/history-move.php"
    [ "$op" = "removeold" ] && runner="${STORAGE_DIR:-}/remove-old-versions.php"
    [ "$op" = "cleantmp" ] && runner="${STORAGE_DIR:-}/clean-agent-tmp.php"   # AGENT_TEMP_FOLDER.md R5
    [ "$op" = "migratepath" ] && runner="${STORAGE_DIR:-}/migrate-paths.php"   # STORAGE_TARGET_PICKER.md, #652: the path move runs here, not in the web request
    [ "$op" = "haltretry" ] && runner="${STORAGE_DIR:-}/halt-retry.php"   # #1131: the layer check for a halt runs here, not in the web request
    if [ -z "$id" ] || [ -z "$job_id" ] || [ ! -f "$runner" ] || ! command -v php >/dev/null 2>&1; then
        log_error "History job for $entity cannot run: missing id, job id, runner or php"
        _OP_EXIT=1
        return 0
    fi

    local started_at
    started_at=$(date +%s)
    local max_dur="${HISTORY_MAX_DURATION_S:-21600}"

    local err_file
    err_file="$(_history_stderr_path "$job_id")"
    mkdir -p "$(dirname "$err_file")" 2>/dev/null || true
    : > "$err_file" 2>/dev/null || true

    log_info "Starting $op: $entity (reason=$reason, job=$job_id)"
    lifecycle_log "info" "supervisor" "${op}_start" \
        "{\"entity\":\"$entity\",\"reason\":\"$reason\",\"job_id\":\"$job_id\"}" 2>/dev/null || true

    # Background subshell, like _op_backup_home: the watchdog and _wait_op_child
    # need a real PID, and the child must not hold the single-instance lock fd.
    set -m   # #581: the job runs in its own process group, so the watchdog can signal the whole tree
    (
        [ -n "${SUP_LOCK_FD:-}" ] && exec {SUP_LOCK_FD}>&- 2>/dev/null
        exec nice -n 10 php -d display_errors=stderr -d log_errors=1 "$runner" "$job_id" 2>>"$err_file"   # #1198: a fatal error must reach the stderr file, not only phplog
    ) &
    local child_pid=$!
    set +m

    _CHILD_PID="$child_pid"
    _CHILD_OP="$op"
    _CHILD_ENTITY="$entity"
    _CHILD_STARTED_AT="$started_at"
    _CHILD_MAX_DURATION="$max_dur"

    local qdepth
    qdepth="$(queue_depth 2>/dev/null || echo 0)"
    _atomic_json_write "$WORKFILE" "$(_running_work_json "$op" "$entity" "$child_pid" "$started_at" "$max_dur" "$qdepth")" || true
    _atomic_json_write "$STATUSFILE" "$(_status_json running "$op" "$entity" "$qdepth" "$_LAST_COMPLETED_AT")" || true

    _wait_op_child "$child_pid"
    local exit_code="$_WAIT_OP_RC"
    _OP_EXIT="$exit_code"

    _CHILD_PID=""
    _CHILD_OP=""
    _CHILD_ENTITY=""
    _LAST_COMPLETED_AT=$(date +%s)

    if [ "$exit_code" -eq 0 ]; then
        log_info "History job done: $op $entity"
        lifecycle_log "info" "supervisor" "${op}_ok" "{\"entity\":\"$entity\",\"job_id\":\"$job_id\"}" 2>/dev/null || true
    else
        log_error "History job failed: $op $entity (exit=$exit_code)"
        lifecycle_log "error" "supervisor" "${op}_failed" \
            "{\"entity\":\"$entity\",\"job_id\":\"$job_id\",\"exit_code\":$exit_code}" 2>/dev/null || true
    fi
}

# ---------------------------------------------------------------------------
# Op handler: restore (HOME_RESTORE.md). The heavy lifting (close/safety-
# snapshot/rsync/verify/bake/relaunch) lives in the sourced backup_home.sh
# function _restore_home_execute — this wrapper only owns the job-ledger/
# work-state/watchdog bookkeeping every op handler owns, mirroring
# _op_backup_home just above. Only ever dispatched for type=home.
# ---------------------------------------------------------------------------
_op_restore_home() {
    local type="${1:-home}"
    local id="${2:-}"
    local reason="${3:-user_restore_home}"
    local job_id="${4:-}"

    local entity="home/${id}"
    _OP_EXIT=""
    _OP_DEFER_REASON=""

    if [ -z "$id" ] || ! declare -f _restore_home_execute >/dev/null 2>&1; then
        log_error "Home restore for $entity cannot run: missing id or backup_home.sh not loaded"
        _OP_EXIT=1
        return 0
    fi
    if [ -z "$job_id" ]; then
        # restore is always enqueued tracked (StorageHandler::restoreHome mints
        # its own job id before enqueueing) — an untracked request has no
        # options sidecar to read and cannot run.
        log_error "Home restore for $entity has no job id — refusing (no options to read)"
        _OP_EXIT=1
        return 0
    fi

    local started_at
    started_at=$(date +%s)
    local max_dur="${RESTORE_MAX_DURATION_S:-3600}"

    log_info "Starting home restore: $entity (reason=$reason, job=$job_id)"
    lifecycle_log "info" "supervisor" "restore_start" \
        "{\"entity\":\"$entity\",\"reason\":\"$reason\",\"job_id\":\"$job_id\"}" 2>/dev/null || true

    # Background subshell (not exec — _restore_home_execute is a sourced bash
    # function, not a separate program) so the watchdog's kill -0/-TERM/-KILL
    # and _wait_op_child still target a real PID, and an orphaned run does not
    # keep the single-instance lock fd held (Bug #757 pattern; see _op_bake).
    set -m   # #581: the job runs in its own process group, so the watchdog can signal the whole tree
    (
        [ -n "${SUP_LOCK_FD:-}" ] && exec {SUP_LOCK_FD}>&- 2>/dev/null
        _restore_home_execute "$id" "$reason" "$job_id"
    ) &
    local child_pid=$!
    set +m

    _CHILD_PID="$child_pid"
    _CHILD_OP="restore"
    _CHILD_ENTITY="$entity"
    _CHILD_STARTED_AT="$started_at"
    _CHILD_MAX_DURATION="$max_dur"

    local qdepth
    qdepth="$(queue_depth 2>/dev/null || echo 0)"
    _atomic_json_write "$WORKFILE" "$(_running_work_json "restore" "$entity" "$child_pid" "$started_at" "$max_dur" "$qdepth")" || true
    _atomic_json_write "$STATUSFILE" "$(_status_json running restore "$entity" "$qdepth" "$_LAST_COMPLETED_AT")" || true

    _wait_op_child "$child_pid"
    local exit_code="$_WAIT_OP_RC"
    _OP_EXIT="$exit_code"

    _CHILD_PID=""
    _CHILD_OP=""
    _CHILD_ENTITY=""

    local now
    now=$(date +%s)
    _LAST_COMPLETED_AT="$now"

    if [ "$exit_code" -eq 0 ]; then
        log_info "Home restore completed: $entity"
        lifecycle_log "info" "supervisor" "restore_ok" "{\"entity\":\"$entity\",\"job_id\":\"$job_id\"}" 2>/dev/null || true
    else
        log_error "Home restore failed: $entity (exit=$exit_code)"
        lifecycle_log "error" "supervisor" "restore_failed" \
            "{\"entity\":\"$entity\",\"job_id\":\"$job_id\",\"exit_code\":$exit_code}" 2>/dev/null || true
        # #581: exit 137 = killed before the job's own cleanup finished. Open the
        # closed sessions again from here. A repeat call is a no-op.
        if [ "$exit_code" -eq 137 ] && declare -f _restore_relaunch_home >/dev/null 2>&1; then
            _restore_relaunch_home "$id" "1"
        fi
    fi
    # The options sidecar has done its job either way — never leak it.
    declare -f _restore_delete_options >/dev/null 2>&1 && _restore_delete_options "$job_id"
}

# ---------------------------------------------------------------------------
# docs/specs/EVENT_FIRST_RECONCILIATION.md 1b.3/1b.4: the supervisor publishes
# storage figures and maintenance state, for the first time. Same pattern as
# sync-activity.php/activity-sweep.php (a short-lived PHP child, spawned
# in the background so it can never block the tick).
# ---------------------------------------------------------------------------
AICLI_PUBLISH_STORAGE_STATUS_PHP="${AICLI_PUBLISH_STORAGE_STATUS_PHP:-/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/supervisor/publish-storage-status.php}"

# _publish_storage_status — push the full aicli_storage_status snapshot
# (figures + `maintenance`) after a job finalizes or a maintenance marker
# changes. Gated exactly like _job_activity_push: skipped in a sandboxed/unit
# test run (AICLI_JOBS_DIR set), skipped if the script is absent (container
# tests) or php is missing. Backgrounded — never blocks the tick.
_publish_storage_status() {
    [ -z "${AICLI_JOBS_DIR:-}" ] || return 0
    [ -f "$AICLI_PUBLISH_STORAGE_STATUS_PHP" ] || return 0
    command -v php >/dev/null 2>&1 || return 0
    # #1470: the child drops the single-instance lock first. A php child that kept it open held the
    # lock after the supervisor stopped, and the next supervisor start gave up after 10 s.
    (
        if [ -n "${SUP_LOCK_FD:-}" ]; then exec {SUP_LOCK_FD}>&-; fi
        exec php -d display_errors=0 "$AICLI_PUBLISH_STORAGE_STATUS_PHP" >/dev/null 2>&1
    ) >/dev/null 2>&1 &
}

# ---------------------------------------------------------------------------
# S-08 (#1353): job-ledger transitions + deferred-retry pen.
# ---------------------------------------------------------------------------

# _job_mark_running <job_id> <op> <type> <id> <reason> <trace>
_job_mark_running() {
    local job_id="$1" op="$2" type="$3" id="$4" reason="$5" trace="$6"
    declare -f job_ledger_write >/dev/null 2>&1 || return 0
    job_ledger_write "$job_id" "$op" "$type" "$id" "running" "" "" \
        "$(job_ledger_field "$job_id" attempt 2>/dev/null)" \
        "$(job_ledger_field "$job_id" queued_at 2>/dev/null)" \
        "$(date +%s)" "" "$reason" "$trace" || true
    # HOME_STORAGE_CARD_JOB_STATE.md (Forgejo #247): the job just turned RUNNING.
    # Publish the snapshot now (not only at the outcome, 1b.3) so the home card
    # shows "Saving…" and locks its buttons at once, on every device — also for
    # a job nobody clicked (a scheduled or supervisor-started bake).
    _publish_storage_status
}

# _job_finalize <job_id> <op> <type> <id> <reason> <trace> <priority>
# Terminal/retry transition after the op handler ran. Reads _OP_EXIT /
# _OP_DEFER_REASON. Mount jobs deferred for a TRANSIENT target condition
# (target_not_mounted: UD device not mounted yet; bake_lock_held: entity busy)
# are re-queued with 10→30→60 s backoff until STORAGE_TARGET_WAIT_S total
# elapsed, then FAILED + dynamix notify (S-02's deferred re-queue half).
# Any other defer is recorded as state=deferred (a mount_busy defer kept the
# live overlay — the entity IS usable; the PHP/UI side resolves via status).
_job_finalize() {
    local job_id="$1" op="$2" type="$3" id="$4" reason="$5" trace="$6" priority="${7:-5}"
    declare -f job_ledger_write >/dev/null 2>&1 || return 0

    local exit_code="${_OP_EXIT:-1}"
    case "$exit_code" in ''|*[!0-9]*) exit_code=1 ;; esac
    local defer="${_OP_DEFER_REASON:-}"
    local entity="${type}/${id}"

    # bake/consolidate defers also leave a reason marker — record it.
    if [ -z "$defer" ] && { [ "$exit_code" -eq 2 ] || [ "$exit_code" -eq 4 ]; }; then
        local safe_id="${id//[^a-zA-Z0-9_-]/_}"
        local marker="${MOUNT_ROOT}/.bake_defer_reason_${type}_${safe_id}"
        [ -f "$marker" ] && defer="$(head -1 "$marker" 2>/dev/null | tr -d '\n')"
    fi

    local attempt queued_at started_at now
    attempt="$(job_ledger_field "$job_id" attempt 2>/dev/null)"
    case "$attempt" in ''|*[!0-9]*) attempt=1 ;; esac
    queued_at="$(job_ledger_field "$job_id" queued_at 2>/dev/null)"
    started_at="$(job_ledger_field "$job_id" started_at 2>/dev/null)"
    # H1' fix: read the epoch written at enqueue time so the defer-finalize ledger
    # rewrite preserves it; without this the 13-arg write emits no 14th arg so the
    # next queue_enqueue re-enqueue (7-arg) finds no epoch and
    # clearHomeConsolidating(user, null) clears unconditionally (cross-clear).
    local prev_epoch
    prev_epoch="$(job_ledger_field "$job_id" consolidate_epoch 2>/dev/null)"
    now=$(date +%s)
    case "$queued_at" in ''|*[!0-9]*) queued_at="$now" ;; esac

    local state="failed"
    if [ "$op" = "mount" ] && [ "$reason" = "upgrade_relaunch" ]; then
        # #350: every try that does not succeed parks a retry with a growing
        # delay; repeated failures halt. See _finalize_upgrade_activation.
        UA_STATE="failed"; UA_ATTEMPT="$attempt"
        _finalize_upgrade_activation "$job_id" "$type" "$id" "$exit_code" "$defer" "$priority" "$trace"
        state="$UA_STATE"; attempt="$UA_ATTEMPT"
    elif [ "$exit_code" -eq 0 ]; then
        state="done"
    elif [ "$exit_code" -eq 2 ]; then
        state="deferred"
        if [ "$op" = "graduate" ]; then
            # S-10 (#1354): EVERY graduate defer is requeued — the op is a one-shot
            # migration that should eventually complete once the entity goes idle
            # (mount_busy / bake_lock_held / upper_not_empty / bake_landed…).
            # Backoff 60→300→600 s capped; total budget GRADUATE_WAIT_CAP_S (24 h),
            # NOT storage_target_wait_s, then failed + notify.
            local g_elapsed=$(( now - queued_at ))
            local g_cap="$GRADUATE_WAIT_CAP_S"
            case "$g_cap" in ''|*[!0-9]*) g_cap=86400 ;; esac
            # #501: a conversion a person started keeps that person's workspaces
            # closed while it waits, so it waits minutes, not a day
            # (cfg user_convert_wait_cap_s, default 600). Then it fails and the
            # workspaces open again; nothing was changed.
            if [ "$reason" = "user_convert" ]; then
                g_cap="${user_convert_wait_cap_s:-600}"
                case "$g_cap" in ''|*[!0-9]*) g_cap=600 ;; esac
            fi
            if [ "$g_elapsed" -ge "$g_cap" ] && [ "$reason" = "user_convert" ]; then
                state="failed"
                log_warn "Convert job $job_id for $entity still deferred after ${g_elapsed}s (${defer}) — giving up, opening the workspaces again"
                local _lbl _lblc _mins
                _lbl="$(aicli_entity_label "$entity")"
                _lblc="$(aicli_entity_label_cap "$entity")"
                _mins="$(aicli_minutes_text "$g_elapsed")"
                _supervisor_notify "warning" "AICliAgents: ${_lbl} was not converted" \
                    "${_lblc} could not be converted to plain folders: it stayed busy for ${_mins}. Nothing was changed, and its workspaces open again. Try again later from the Storage tab." \
                    "graduate_wait_timeout_${entity}" 3600 "" "convert_failed"
                lifecycle_log "warn" "supervisor" "graduate_job_wait_exhausted" \
                    "{\"entity\":\"$entity\",\"job_id\":\"$job_id\",\"elapsed_s\":$g_elapsed,\"cap_s\":$g_cap,\"defer_reason\":\"$defer\"}" 2>/dev/null || true
                [ "$type" = "home" ] && _relaunch_home_sessions "$id" "$job_id"
                [ "$type" = "agent" ] && _relaunch_agent_convert_set "$id"
            elif [ "$g_elapsed" -ge "$g_cap" ]; then
                state="failed"
                log_warn "Graduate job $job_id for $entity exhausted its 24 h wait budget (${g_elapsed}s >= ${g_cap}s) — failing"
                local _lbl
                _lbl="$(aicli_entity_label "$entity")"
                _supervisor_notify "warning" "AICliAgents: the move of ${_lbl} to plain folders timed out" \
                    "The move of ${_lbl} to plain folders waited 24 hours and did not start, because the storage stayed busy. Nothing changed. Try again from the Storage tab when no workspace uses it." \
                    "graduate_wait_timeout_${entity}" 3600 "" "convert_failed"
                lifecycle_log "warn" "supervisor" "graduate_job_wait_exhausted" \
                    "{\"entity\":\"$entity\",\"job_id\":\"$job_id\",\"elapsed_s\":$g_elapsed,\"cap_s\":$g_cap,\"defer_reason\":\"$defer\"}" 2>/dev/null || true
            else
                local g_delay g_retry_at
                g_delay="$(_graduate_retry_delay "$attempt")"
                g_retry_at=$(( now + g_delay ))
                mkdir -p "$JOB_RETRY_DIR" 2>/dev/null || true
                local g_trace_kv=""
                [ -n "$trace" ] && g_trace_kv=",\"trace\":\"$trace\""
                _atomic_json_write "$JOB_RETRY_DIR/${job_id}.retry" \
                    "$(printf '{"job_id":"%s","type":"%s","id":"%s","op":"%s","reason":"%s","priority":%d,"retry_at":%d%s}' \
                        "$job_id" "$type" "$id" "$op" "$reason" "$priority" "$g_retry_at" "$g_trace_kv")" || true
                attempt=$(( attempt + 1 ))
                lifecycle_log "info" "supervisor" "graduate_job_requeued" \
                    "{\"entity\":\"$entity\",\"job_id\":\"$job_id\",\"attempt\":$attempt,\"retry_in_s\":$g_delay,\"defer_reason\":\"$defer\"}" 2>/dev/null || true
                log_info "Graduate job $job_id deferred ($defer) — retry #$attempt in ${g_delay}s"
            fi
        elif { [ "$op" = "consolidate" ] || [ "$op" = "bake" ]; } \
             && { [ "$reason" = "user_consolidate" ] || [ "$reason" = "user_persist" ]; } \
             && { [ "$defer" = "mount_busy" ] || [ "$defer" = "bake_lock_held" ] || [ "$defer" = "upper_not_empty" ] || [ "$defer" = "busy_cooldown" ]; }; then
            # Forgejo #233: busy_cooldown (storage_ops.sh's bash_bake_busy_cooldown
            # throttle — "still busy, and we already persisted within the last
            # 30 min, so skip a redundant bake") was missing from this list. A
            # job whose SECOND attempt deferred with busy_cooldown (common: the
            # first attempt's mount-refresh hit mount_busy, and by the time the
            # retry fires the cooldown window from that same persist is still
            # open) matched none of this function's branches, fell through with
            # no retry scheduled, and was stranded in state=deferred forever —
            # confirmed live 2026-09-16: job bake-home-root-*-cc3dff sat dead for
            # 35+ minutes, including a 9-minute stretch with every session on
            # the home closed, because nothing was ever going to re-enqueue it.
            # OP#1381: a USER-INITIATED consolidate/bake that deferred because the
            # overlay is still held open (mount_busy / a racing bake's lock /
            # writes-during-bake) is a one-shot the user explicitly asked for — it
            # must eventually LAND once the workspace closes, not die terminal as a
            # plain `deferred` record. Park it on the retry pen (same machinery as
            # mount/graduate): _check_job_retries re-enqueues it when retry_at
            # passes, and the session-close path re-enqueues immediately when the
            # last session for the entity closes. Backoff 15→60→120 s; total budget
            # USER_CONSOLIDATE_WAIT_CAP_S (3 min default — deliberately short,
            # #44/Fix 3b: a stuck consolidate gives up fast and restores
            # sessions headlessly rather than leaving the user stranded),
            # then FAILED + notify. A genuinely
            # still-busy entity just keeps deferring on each retry (no tight loop —
            # the backoff bounds the cadence).
            local uc_elapsed=$(( now - queued_at ))
            local uc_cap="$USER_CONSOLIDATE_WAIT_CAP_S"
            case "$uc_cap" in ''|*[!0-9]*) uc_cap=3600 ;; esac
            if [ "$uc_elapsed" -ge "$uc_cap" ] && [ "$op" = "bake" ] \
               && { [ "$defer" = "busy_cooldown" ] || [ "$defer" = "mount_busy" ]; }; then
                # Forgejo #248: a user Persist that kept deferring for these two
                # reasons did NOT fail. busy_cooldown = this home was saved less
                # than 30 min ago; mount_busy = the new layer is already on disk
                # (#231). Only the release of the old copy's RAM waits for the open
                # sessions, and the idle bake does that on its own. It used to end
                # as FAILED with a warning notice and a tray line reading
                # "storage job failed (exit 2), reason: busy_cooldown" (John,
                # 2026-09-18). End it as DONE; defer_reason stays on the record so
                # the tray can say, in plain words, that the data was already saved.
                state="done"
                exit_code=0
                log_info "User $op job $job_id for $entity: data already saved; RAM release waits for idle ($defer, ${uc_elapsed}s) — done"
                lifecycle_log "info" "supervisor" "user_persist_already_saved" \
                    "{\"entity\":\"$entity\",\"job_id\":\"$job_id\",\"elapsed_s\":$uc_elapsed,\"defer_reason\":\"$defer\"}" 2>/dev/null || true
            elif [ "$uc_elapsed" -ge "$uc_cap" ]; then
                state="failed"
                log_warn "User $op job $job_id for $entity kept deferring ($defer) past its ${uc_cap}s wait budget (${uc_elapsed}s) — failing"
                local _lbl
                _lbl="$(aicli_entity_label "$entity")"
                _supervisor_notify "warning" "AICliAgents: the storage tidy-up of ${_lbl} did not run" \
                    "The tidy-up of ${_lbl} that you asked for did not run, because a workspace kept the storage busy. Nothing changed. Close the workspace, then try again from the Storage tab." \
                    "user_consolidate_wait_timeout_${entity}" 3600 "" "consolidate_incomplete"
                lifecycle_log "warn" "supervisor" "user_consolidate_wait_exhausted" \
                    "{\"entity\":\"$entity\",\"job_id\":\"$job_id\",\"op\":\"$op\",\"elapsed_s\":$uc_elapsed,\"cap_s\":$uc_cap,\"defer_reason\":\"$defer\"}" 2>/dev/null || true
                # HOME_CONSOLIDATE give-up: the user must NEVER be stranded waiting
                # for the UI. Relaunch the closed sessions in the BACKGROUND
                # (headless) AND clear the per-user start guard — _relaunch_home_sessions
                # clears the marker (epoch-aware) then resumes the closed set, exactly
                # like the success path (~line 1204). The consolidate didn't land
                # (data is untouched; it will retry on the next trigger), but the
                # user gets their sessions back without opening the tab. Only home
                # consolidates set the marker / have a closed-set manifest; the retry
                # path (else below) must NOT relaunch — sessions must stay closed so
                # the bake can land on the next idle window.
                if [ "$op" = "consolidate" ] && [ "$type" = "home" ]; then
                    _relaunch_home_sessions "$id" "$job_id"
                fi
            else
                local uc_delay uc_retry_at
                uc_delay="$(_user_consolidate_retry_delay "$attempt")"
                uc_retry_at=$(( now + uc_delay ))
                mkdir -p "$JOB_RETRY_DIR" 2>/dev/null || true
                local uc_trace_kv=""
                [ -n "$trace" ] && uc_trace_kv=",\"trace\":\"$trace\""
                _atomic_json_write "$JOB_RETRY_DIR/${job_id}.retry" \
                    "$(printf '{"job_id":"%s","type":"%s","id":"%s","op":"%s","reason":"%s","priority":%d,"retry_at":%d%s}' \
                        "$job_id" "$type" "$id" "$op" "$reason" "$priority" "$uc_retry_at" "$uc_trace_kv")" || true
                attempt=$(( attempt + 1 ))
                lifecycle_log "info" "supervisor" "user_consolidate_requeued" \
                    "{\"entity\":\"$entity\",\"job_id\":\"$job_id\",\"op\":\"$op\",\"attempt\":$attempt,\"retry_in_s\":$uc_delay,\"defer_reason\":\"$defer\"}" 2>/dev/null || true
                log_info "User $op job $job_id deferred ($defer) — retry #$attempt in ${uc_delay}s (until overlay frees or ${uc_cap}s cap)"
            fi
        elif [ "$op" = "mount" ] && { [ "$defer" = "target_not_mounted" ] || [ "$defer" = "bake_lock_held" ]; }; then
            local elapsed=$(( now - queued_at ))
            local wait_cap="$STORAGE_TARGET_WAIT_S"
            case "$wait_cap" in ''|*[!0-9]*) wait_cap=300 ;; esac
            if [ "$elapsed" -ge "$wait_cap" ]; then
                state="failed"
                log_warn "Mount job $job_id for $entity exhausted storage_target_wait_s (${elapsed}s >= ${wait_cap}s) — failing"
                local _lbl _mins
                _lbl="$(aicli_entity_label "$entity")"
                _mins="$(aicli_minutes_text "$wait_cap")"
                _supervisor_notify "warning" "AICliAgents: the storage folder for ${_lbl} did not appear, so the workspace cannot open" \
                    "The storage folder for ${_lbl} did not appear within ${_mins}, so its workspace cannot open. Check that the disk or pool is started, then open the workspace again." \
                    "mount_wait_timeout_${entity}" 3600 "" "storage_target_timeout"
                lifecycle_log "warn" "supervisor" "mount_job_wait_exhausted" \
                    "{\"entity\":\"$entity\",\"job_id\":\"$job_id\",\"elapsed_s\":$elapsed,\"cap_s\":$wait_cap,\"defer_reason\":\"$defer\"}" 2>/dev/null || true
            else
                # Park a retry: re-enqueued by _check_job_retries once retry_at passes.
                local delay retry_at
                delay="$(_mount_retry_delay "$attempt")"
                retry_at=$(( now + delay ))
                mkdir -p "$JOB_RETRY_DIR" 2>/dev/null || true
                local trace_kv=""
                [ -n "$trace" ] && trace_kv=",\"trace\":\"$trace\""
                _atomic_json_write "$JOB_RETRY_DIR/${job_id}.retry" \
                    "$(printf '{"job_id":"%s","type":"%s","id":"%s","op":"%s","reason":"%s","priority":%d,"retry_at":%d%s}' \
                        "$job_id" "$type" "$id" "$op" "$reason" "$priority" "$retry_at" "$trace_kv")" || true
                attempt=$(( attempt + 1 ))
                lifecycle_log "info" "supervisor" "mount_job_requeued" \
                    "{\"entity\":\"$entity\",\"job_id\":\"$job_id\",\"attempt\":$attempt,\"retry_in_s\":$delay,\"defer_reason\":\"$defer\"}" 2>/dev/null || true
                log_info "Mount job $job_id deferred ($defer) — retry #$attempt in ${delay}s"
            fi
        fi
    fi

    job_ledger_write "$job_id" "$op" "$type" "$id" "$state" "$exit_code" "$defer" \
        "$attempt" "$queued_at" "$started_at" "$now" "$reason" "$trace" "$prev_epoch" || true

    # docs/specs/EVENT_FIRST_RECONCILIATION.md 1b.3: every job outcome — done,
    # failed, deferred, requeued — publishes the storage snapshot, not only a
    # user-clicked one. Figures move without waiting for a browser poll.
    _publish_storage_status
}

# _check_job_retries — re-enqueue parked deferred jobs whose retry_at passed.
# Crash-safe (R-089): the job is queued BEFORE the .retry file is removed. A
# crash between the two can queue the job twice, never loses it.
_check_job_retries() {
    [ -d "$JOB_RETRY_DIR" ] || return 0
    local f now
    now=$(date +%s)
    for f in "$JOB_RETRY_DIR"/*.retry; do
        [ -f "$f" ] || continue
        local retry_at
        retry_at="$(queue_read_field "$f" retry_at 2>/dev/null)"
        case "$retry_at" in ''|*[!0-9]*) retry_at=0 ;; esac
        [ "$now" -ge "$retry_at" ] || continue
        local r_job r_type r_id r_op r_reason r_trace r_prio
        r_job="$(queue_read_field "$f" job_id 2>/dev/null)"
        r_type="$(queue_read_field "$f" type 2>/dev/null)"
        r_id="$(queue_read_field "$f" id 2>/dev/null)"
        r_op="$(queue_read_field "$f" op 2>/dev/null)"
        r_reason="$(queue_read_field "$f" reason 2>/dev/null)"
        r_trace="$(queue_read_field "$f" trace 2>/dev/null)"
        r_prio="$(queue_read_field "$f" priority 2>/dev/null)"
        case "$r_prio" in ''|*[!0-9]*) r_prio=5 ;; esac
        # R-089: a file with no usable fields can never be queued; drop it.
        if ! { [ -n "$r_type" ] && [ -n "$r_id" ] && [ -n "$r_op" ]; }; then
            rm -f "$f" 2>/dev/null || true
            continue
        fi
        # R-089: queue first, then remove the file. A failed enqueue keeps the
        # file, so the next tick tries again. A crash between the two steps can
        # queue the job twice, never lose it.
        if ! queue_enqueue "$r_prio" "$r_type" "$r_id" "$r_op" "$r_reason" "$r_trace" "$r_job" 2>/dev/null; then
            log_warn "Job retry for $r_type/$r_id (job=$r_job) could not be queued — kept for the next tick"
            continue
        fi
        rm -f "$f" 2>/dev/null || true
        log_info "Job retry matured: re-enqueued $r_op for $r_type/$r_id (job=$r_job)"
    done
}

# OP#1381 / Bug #1384: self-contained overlay busy-arbiter for every supervisor
# policy and resume path.
#
# The supervisor does NOT source common.sh (see the _intent_delete_segment note),
# so home_mount_in_use is not reliably in scope here — calling it bare would error
# (127) and READ AS IDLE, which would let a parked user-consolidate resume while a
# session is still live (exactly the data-unsafe remount-under-session the storage
# layer guards against). This mirrors common.sh::home_mount_in_use EXACTLY (fuser
# fast-path + the ttyd AICLI_HOME=<mount> argv scan) but stands alone here. If a
# real home_mount_in_use IS in scope (e.g. a test stubs it), prefer that.
#
# Returns 0 (busy) / 1 (idle). Best-effort; a probe error is treated as BUSY
# (fail-safe: never resume on an indeterminate result).
_supervisor_overlay_busy() {
    local mnt="$1"
    [ -n "$mnt" ] || return 0   # no mount -> can't prove idle -> treat as busy
    if declare -f home_mount_in_use >/dev/null 2>&1; then
        home_mount_in_use "$mnt" && return 0
        return 1
    fi
    # Fast path: any open fd / cwd / exe / mmap physically on the fs.
    fuser -sm "$mnt" 2>/dev/null && return 0
    # Live interactive session: a ttyd whose argv carries AICLI_HOME=<mount>.
    local _pid
    for _pid in $(pgrep -x ttyd 2>/dev/null); do
        if tr '\0' '\n' < "/proc/$_pid/cmdline" 2>/dev/null | grep -qxF "AICLI_HOME=$mnt"; then
            return 0
        fi
    done
    return 1
}

# Compatibility name retained for focused unit tests and older sourced callers.
_overlay_busy_for_resume() { _supervisor_overlay_busy "$@"; }

# OP#1381: overlay-free early-resume for parked user consolidate/bake retries.
#
# The backoff timer in _check_job_retries is the SAFETY NET — it will eventually
# re-enqueue a deferred user consolidate/bake. This function is the FAST PATH: the
# moment the entity's overlay goes idle (the last live session for it closed → no
# fuser handle, no ttyd carrying its mount), there is no reason to keep waiting out
# the backoff. We pull such a parked retry's retry_at forward to now so the very
# next _check_job_retries (same tick, called right after this) matures it. We do
# NOT enqueue here ourselves — keeping a SINGLE enqueue path (the crash-safe
# rm-before-enqueue in _check_job_retries) avoids any double-enqueue race.
#
# Only USER-INITIATED consolidate/bake parked retries are eligible (reason
# user_consolidate / user_persist); mount/graduate retries keep their own cadence.
# A still-busy entity is left alone (its timer keeps it on backoff — no tight loop).
_check_deferred_consolidate_resume() {
    [ -d "$JOB_RETRY_DIR" ] || return 0
    local f now
    now=$(date +%s)
    for f in "$JOB_RETRY_DIR"/*.retry; do
        [ -f "$f" ] || continue
        local r_op r_reason r_type r_id
        r_op="$(queue_read_field "$f" op 2>/dev/null)"
        r_reason="$(queue_read_field "$f" reason 2>/dev/null)"
        # Eligible: user consolidate/bake retries (OP#1381) and parked upgrade
        # activations (UPGRADE_ACTIVATION_WITHOUT_CLOSED_SET.md §Event fallback —
        # the moment the agent mount goes idle the layer swap runs on THIS tick
        # instead of waiting out the 10→30→60 s backoff).
        local r_kind=""
        case "$r_op:$r_reason" in
            consolidate:user_consolidate|consolidate:user_persist|bake:user_consolidate|bake:user_persist) r_kind="user" ;;
            mount:upgrade_relaunch) r_kind="upgrade" ;;
            *) continue ;;
        esac
        r_type="$(queue_read_field "$f" type 2>/dev/null)"
        r_id="$(queue_read_field "$f" id 2>/dev/null)"
        [ -n "$r_type" ] && [ -n "$r_id" ] || continue
        # #350: only a WAIT (the old version still held) ends when the mount
        # goes idle. A try that FAILED keeps its backoff: an idle mount does not
        # make it succeed, and pulling it forward on every tick was the 7-8 s loop.
        if [ "$r_kind" = "upgrade" ]; then
            case "$(_ua_state_get "$(basename "$f" .retry)" outcome)" in failed:*) continue ;; esac
        fi

        # Already mature? Leave it for _check_job_retries — nothing to pull forward.
        local r_retry_at
        r_retry_at="$(queue_read_field "$f" retry_at 2>/dev/null)"
        case "$r_retry_at" in ''|*[!0-9]*) r_retry_at=0 ;; esac
        [ "$now" -lt "$r_retry_at" ] || continue

        # Idle probe via the self-contained supervisor-scope arbiter (mirrors
        # common.sh::home_mount_in_use — fuser + ttyd AICLI_HOME scan). Homes probe
        # the overlay mount; agents probe the agent mount base. If the probe can't
        # prove idle, it returns BUSY (fail-safe) and we leave the backoff intact —
        # never a tight loop, never a resume-under-session.
        local mnt=""
        if [ "$r_type" = "home" ]; then
            mnt="$(home_mount "$r_id" 2>/dev/null)"
        elif declare -f agent_mount >/dev/null 2>&1; then
            mnt="$(agent_mount "$r_id" 2>/dev/null)"
        fi
        _supervisor_overlay_busy "$mnt" && continue

        # Overlay is idle — pull the retry forward so the next _check_job_retries
        # (this same tick) matures it. Rewrite the .retry with retry_at=now,
        # preserving every other field. Atomic (tmp + rename).
        local r_job r_trace r_prio
        r_job="$(queue_read_field "$f" job_id 2>/dev/null)"
        r_trace="$(queue_read_field "$f" trace 2>/dev/null)"
        r_prio="$(queue_read_field "$f" priority 2>/dev/null)"
        case "$r_prio" in ''|*[!0-9]*) r_prio=5 ;; esac
        local rt_trace_kv=""
        [ -n "$r_trace" ] && rt_trace_kv=",\"trace\":\"$r_trace\""
        _atomic_json_write "$f" \
            "$(printf '{"job_id":"%s","type":"%s","id":"%s","op":"%s","reason":"%s","priority":%d,"retry_at":%d%s}' \
                "$r_job" "$r_type" "$r_id" "$r_op" "$r_reason" "$r_prio" "$now" "$rt_trace_kv")" || true
        if [ "$r_kind" = "upgrade" ]; then
            lifecycle_log "info" "supervisor" "upgrade_activation_resume_on_idle" \
                "{\"entity\":\"${r_type}/${r_id}\",\"job_id\":\"$r_job\"}" 2>/dev/null || true
        else
            lifecycle_log "info" "supervisor" "user_consolidate_resume_on_idle" \
                "{\"entity\":\"${r_type}/${r_id}\",\"job_id\":\"$r_job\",\"op\":\"$r_op\"}" 2>/dev/null || true
        fi
        log_info "Overlay idle for ${r_type}/${r_id} — pulling parked $r_op (job=$r_job) forward for immediate retry"
    done
}

# _reap_job_ledger — prune terminal ledger entries: done after 1 h,
# failed/deferred after 24 h (mtime of the last transition). Orphaned .retry
# files whose ledger entry is gone are dropped too. Called from _op_reconcile.
_reap_job_ledger() {
    [ -d "$JOBS_DIR" ] || return 0
    local f state now mtime age
    now=$(date +%s)
    for f in "$JOBS_DIR"/*.json; do
        [ -f "$f" ] || continue
        state="$(queue_read_field "$f" state 2>/dev/null)"
        mtime=$(stat -c '%Y' "$f" 2>/dev/null || echo "$now")
        age=$(( now - mtime ))
        case "$state" in
            done)              [ "$age" -gt 3600 ]  && rm -f "$f" 2>/dev/null ;;
            failed|deferred)   [ "$age" -gt 86400 ] && rm -f "$f" 2>/dev/null ;;
            queued|running)    : ;;  # active — never reaped here
            *)                 [ "$age" -gt 86400 ] && rm -f "$f" 2>/dev/null ;;
        esac
    done
    if [ -d "$JOB_RETRY_DIR" ]; then
        for f in "$JOB_RETRY_DIR"/*.retry; do
            [ -f "$f" ] || continue
            local jid
            jid="$(queue_read_field "$f" job_id 2>/dev/null)"
            if [ -n "$jid" ] && [ ! -f "$JOBS_DIR/${jid}.json" ]; then
                rm -f "$f" 2>/dev/null || true
            fi
        done
    fi
}

# _job_runner_alive <job_id> — 0 when some process other than this shell has the
# job id as one exact argument (the history, old-version and temp-folder runners
# get it that way: `php runner.php <job_id>`). A dead supervisor leaves such a
# runner behind; the runner keeps the job real until it ends. /proc is read with
# no pgrep, so this shell never matches itself.
_job_runner_alive() {
    local want="${1:-}" p arg
    [ -n "$want" ] || return 1
    for p in /proc/[0-9]*; do
        [ "${p#/proc/}" = "$$" ] && continue
        [ "${p#/proc/}" = "${BASHPID:-$$}" ] && continue
        [ -r "$p/cmdline" ] || continue
        while IFS= read -r -d '' arg; do
            [ "$arg" = "$want" ] && return 0
        done < "$p/cmdline" 2>/dev/null
    done
    return 1
}

# _reap_orphan_running_jobs [grace_s] — R-025 (#603) and F1 (#587). The
# supervisor runs one job at a time, in this process. A ledger entry in state
# "running" that is not the job in hand, and that no runner process serves, is
# the leftover of a supervisor that died mid-job (kill -9, out of memory, an
# installer restart). Nothing else ever ends it: the Home card stays locked and
# the Activity tray row stays alive. Mark it failed (reason supervisor_restart).
# An entry that changed less than <grace_s> seconds ago is left alone (default
# 30; start-up passes 0). A history runner that outlived the supervisor keeps
# its entry until it ends. Prints how many entries it ended.
# _reap_orphan_can_requeue <op> <job_id> <attempt> — #942. True when an orphaned
# running job may run once more: its op is in REAP_REQUEUE_OPS (default: backup,
# which takes a new snapshot and so is safe to repeat), it is on its first
# attempt, and a backup still has its options file. Consolidate, restore and the
# history moves are not repeated: a half-done run must be looked at first.
_reap_orphan_can_requeue() {
    local op="$1" jid="$2" attempt="$3"
    case " ${REAP_REQUEUE_OPS-backup} " in *" $op "*) : ;; *) return 1 ;; esac
    [ "$attempt" -lt 2 ] 2>/dev/null || return 1
    if [ "$op" = "backup" ]; then
        declare -f _backup_options_path >/dev/null 2>&1 || return 1
        [ -f "$(_backup_options_path "$jid")" ] || return 1
    fi
    return 0
}

_reap_orphan_running_jobs() {
    local grace="${1:-30}" f jid state now updated age n=0
    local ent op type id attempt queued_at started_at trace epoch jreason trace_kv
    [ -d "$JOBS_DIR" ] || { echo 0; return 0; }
    declare -f job_ledger_write >/dev/null 2>&1 || { echo 0; return 0; }
    now=$(date +%s)
    for f in "$JOBS_DIR"/*.json; do
        [ -f "$f" ] || continue
        state="$(queue_read_field "$f" state 2>/dev/null)"
        [ "$state" = "running" ] || continue
        jid="$(basename "$f" .json)"
        [ "$jid" = "${_RUNNING_JOB_ID:-}" ] && continue
        updated="$(queue_read_field "$f" updated_at 2>/dev/null)"
        case "$updated" in ''|*[!0-9]*) updated="$(stat -c '%Y' "$f" 2>/dev/null || echo "$now")" ;; esac
        age=$(( now - updated ))
        [ "$age" -ge "$grace" ] || continue
        _job_runner_alive "$jid" && continue
        ent="$(queue_read_field "$f" entity 2>/dev/null)"
        op="$(queue_read_field "$f" op 2>/dev/null)"
        type="${ent%%/*}"; id="${ent#*/}"
        attempt="$(queue_read_field "$f" attempt 2>/dev/null)"
        queued_at="$(queue_read_field "$f" queued_at 2>/dev/null)"
        started_at="$(queue_read_field "$f" started_at 2>/dev/null)"
        trace="$(queue_read_field "$f" trace 2>/dev/null)"
        epoch="$(queue_read_field "$f" consolidate_epoch 2>/dev/null)"
        case "$attempt" in ''|*[!0-9]*) attempt=1 ;; esac
        # #942: a job that is safe to repeat (a backup takes a new snapshot) is
        # queued once more with the same job id, so a plugin update, kill or
        # out-of-memory restart during the run does not lose the day's backup.
        # The scheduled-backup wait sees the job still active and gets the
        # result of the second run. A second orphan of the same job fails.
        if _reap_orphan_can_requeue "$op" "$jid" "$attempt"; then
            jreason="$(queue_read_field "$f" reason 2>/dev/null)"
            mkdir -p "$JOB_RETRY_DIR" 2>/dev/null || true
            trace_kv=""
            [ -n "$trace" ] && trace_kv=",\"trace\":\"$trace\""
            if _atomic_json_write "$JOB_RETRY_DIR/${jid}.retry" \
                "$(printf '{"job_id":"%s","type":"%s","id":"%s","op":"%s","reason":"%s","priority":%d,"retry_at":%d%s}' \
                    "$jid" "$type" "$id" "$op" "$jreason" 5 "$(( now + ${REAP_REQUEUE_DELAY_S:-60} ))" "$trace_kv")" \
               && job_ledger_write "$jid" "$op" "$type" "$id" "queued" "" "supervisor_restart" \
                    "$(( attempt + 1 ))" "$queued_at" "" "" "$jreason" "$trace" "$epoch"; then
                n=$((n + 1))
                log_warn "Job $jid ($ent, op=$op) was running when the supervisor stopped — queued again (attempt $(( attempt + 1 )))"
                lifecycle_log "warn" "supervisor" "job_orphan_requeued" \
                    "{\"job_id\":\"$jid\",\"entity\":\"$ent\",\"op\":\"$op\",\"attempt\":$(( attempt + 1 ))}" 2>/dev/null || true
                continue
            fi
            rm -f "$JOB_RETRY_DIR/${jid}.retry" 2>/dev/null || true
        fi
        job_ledger_write "$jid" "$op" "$type" "$id" "failed" "1" "" \
            "$attempt" "$queued_at" "$started_at" "$now" "supervisor_restart" "$trace" "$epoch" || continue
        n=$((n + 1))
        log_warn "Job $jid ($ent, op=$op) was running when the supervisor stopped — marked failed (supervisor_restart)"
        lifecycle_log "warn" "supervisor" "job_orphan_failed" \
            "{\"job_id\":\"$jid\",\"entity\":\"$ent\",\"op\":\"$op\"}" 2>/dev/null || true
        # #942: a failed backup leaves a result record that says why, so the
        # Settings card and the scheduled-backup wait report the cause.
        if [ "$op" = "backup" ] && declare -f _backup_ledger >/dev/null 2>&1; then
            _backup_ledger "storage.backup.failed" "$id" \
                "home backup of $id failed: the plugin restarted while the backup ran" \
                "{\"cause\":\"supervisor_restart\",\"job_id\":\"$jid\",\"attempt\":$attempt}"
            declare -f _backup_delete_options >/dev/null 2>&1 && _backup_delete_options "$jid"
        fi
    done
    [ "$n" -gt 0 ] && _publish_storage_status
    echo "$n"
}

# _reap_orphan_queued_jobs [grace_s] — R-025 (#603), the "queued" half. A ledger
# entry in state "queued" is served by a request file in the queue folder (its
# JSON carries "job":"<id>") or, after a defer, by a retry file in the retry
# pen. An entry with neither can never run: the request was lost (the queue
# folder was emptied, or the supervisor stopped between the pop and the ledger
# update). Nothing else ends it, so the Home card keeps waiting for ever. Mark
# it failed (reason queue_entry_lost). An entry that changed less than <grace_s>
# seconds ago is left alone: a request is written just before its ledger entry.
# Prints how many entries it ended.
_reap_orphan_queued_jobs() {
    local grace="${1:-60}" f jid state now updated age n=0 served r
    local ent op type id attempt queued_at trace epoch
    [ -d "$JOBS_DIR" ] || { echo 0; return 0; }
    declare -f job_ledger_write >/dev/null 2>&1 || { echo 0; return 0; }
    now=$(date +%s)
    for f in "$JOBS_DIR"/*.json; do
        [ -f "$f" ] || continue
        state="$(queue_read_field "$f" state 2>/dev/null)"
        [ "$state" = "queued" ] || continue
        jid="$(basename "$f" .json)"
        [ "$jid" = "${_RUNNING_JOB_ID:-}" ] && continue
        updated="$(queue_read_field "$f" updated_at 2>/dev/null)"
        case "$updated" in ''|*[!0-9]*) updated="$(stat -c '%Y' "$f" 2>/dev/null || echo "$now")" ;; esac
        age=$(( now - updated ))
        [ "$age" -ge "$grace" ] || continue
        [ -f "${JOB_RETRY_DIR:-/nonexistent}/${jid}.retry" ] && continue
        served=0
        for r in "$QUEUE_DIR"/*.req; do
            [ -f "$r" ] || continue
            if grep -qF "\"job\":\"$jid\"" "$r" 2>/dev/null; then served=1; break; fi
        done
        [ "$served" -eq 0 ] || continue
        ent="$(queue_read_field "$f" entity 2>/dev/null)"
        op="$(queue_read_field "$f" op 2>/dev/null)"
        type="${ent%%/*}"; id="${ent#*/}"
        attempt="$(queue_read_field "$f" attempt 2>/dev/null)"
        queued_at="$(queue_read_field "$f" queued_at 2>/dev/null)"
        trace="$(queue_read_field "$f" trace 2>/dev/null)"
        epoch="$(queue_read_field "$f" consolidate_epoch 2>/dev/null)"
        job_ledger_write "$jid" "$op" "$type" "$id" "failed" "1" "" \
            "$attempt" "$queued_at" "" "$now" "queue_entry_lost" "$trace" "$epoch" || continue
        n=$((n + 1))
        log_warn "Job $jid ($ent, op=$op) was queued but no request or retry file serves it — marked failed (queue_entry_lost)"
        lifecycle_log "warn" "supervisor" "job_orphan_queued_failed" \
            "{\"job_id\":\"$jid\",\"entity\":\"$ent\",\"op\":\"$op\"}" 2>/dev/null || true
    done
    [ "$n" -gt 0 ] && _publish_storage_status
    echo "$n"
}

# _bake_cooldown_marker_sweep — Forgejo #244. storage_ops.sh writes
# `.bake_busy_cooldown_<type>_<id>` (an epoch) when it persists a BUSY home, and
# removes it only on that home's next idle bake. A home that is deleted first
# (every smoke-test home, or an operator's deleted user home) never bakes again,
# so its marker stayed until reboot — 52 of them on .4 on 2026-09-17.
# A marker whose epoch is older than the cooldown means exactly the same to
# storage_ops.sh as no marker at all (`now - last >= cooldown` either way), so
# unlinking an EXPIRED one can never change a bake decision. A live one is kept.
# $1 (test seam) overrides the directory. Called from _op_reconcile.
_bake_cooldown_marker_sweep() {
    local dir="${1:-${MOUNT_ROOT}}"
    [ -d "$dir" ] || return 0
    local cooldown="${AICLI_BUSY_BAKE_COOLDOWN_SEC:-1800}"
    case "$cooldown" in ''|*[!0-9]*) cooldown=1800 ;; esac
    local now f last
    now=$(date +%s)
    for f in "$dir"/.bake_busy_cooldown_*; do
        [ -f "$f" ] || continue
        last=$(cat "$f" 2>/dev/null || echo 0)
        # storage_ops.sh reads a non-numeric marker as 0, i.e. as expired.
        case "$last" in ''|*[!0-9]*) last=0 ;; esac
        if [ $(( now - last )) -ge "$cooldown" ]; then
            rm -f "$f"
        fi
    done
    return 0
}

# _events_ledger_sweep — 1a.7 (PLUGIN_EVENT_LEDGER_AND_SUBSCRIPTIONS.md):
# unlink the oldest event-ledger chunk(s) while more than the configured cap
# remain. EventLedger writes 1 000-event chunks named by the seq of their
# first event (see EventLedger::CHUNK_SIZE); this never rewrites a chunk,
# only unlinks whole ones, so the overshoot is at most one chunk. Cheap: a
# sorted glob and a count, no PHP child. Called from _op_reconcile.
# $1 (test seam) overrides the ledger directory; default is the real one.
_events_ledger_sweep() {
    local dir="${1:-${MOUNT_ROOT}/events}"
    [ -d "$dir" ] || return 0

    local max_events="${EVENT_LEDGER_MAX_EVENTS:-20000}"
    case "$max_events" in ''|*[!0-9]*) max_events=20000 ;; esac
    local chunk_size=1000
    local max_chunks=$(( (max_events + chunk_size - 1) / chunk_size ))
    [ "$max_chunks" -ge 1 ] || max_chunks=1

    local sorted f base
    sorted=$(
        for f in "$dir"/[0-9]*.jsonl; do
            [ -f "$f" ] || continue
            base="$(basename "$f" .jsonl)"
            case "$base" in ''|*[!0-9]*) continue ;; esac
            printf '%s %s\n' "$base" "$f"
        done | sort -n -k1,1
    )
    [ -n "$sorted" ] || return 0

    local count
    count=$(printf '%s\n' "$sorted" | grep -c .)
    local excess=$(( count - max_chunks ))
    [ "$excess" -gt 0 ] || return 0

    local _seq path
    while IFS=' ' read -r _seq path; do
        [ -n "$path" ] || continue
        rm -f "$path" 2>/dev/null || true
        log_info "Events ledger sweep: unlinked $path (over cap: $count chunks > $max_chunks)"
    done < <(printf '%s\n' "$sorted" | head -n "$excess")
}

# ---------------------------------------------------------------------------
# Dirty-pressure watchdog
# Called every tick. Computes total dirty bytes; enqueues bakes at thresholds.
# ---------------------------------------------------------------------------
# _zram_fs_used_bytes <dir> (#1002) — bytes used on the filesystem MOUNTED at <dir>, from one statfs
# (`stat -f`), whatever the number of files. Returns 1 (no answer) when <dir> is not a mountpoint
# (then statfs would describe the parent filesystem) or the statfs fails. The mount test is a bash
# read of /proc/mounts, so no program starts for it.
# Note: the zram upper is ONE filesystem for all homes (initialize_zram.sh mounts one device at
# zram_upper; each home keeps its upper in homes/<id>/upper), so this is the total, not a size for
# one home.
_zram_fs_used_bytes() {
    local dir="${1%/}" _dev mp _rest found=0 bs blocks bfree
    [ -n "$dir" ] || return 1
    while read -r _dev mp _rest; do
        [ "$mp" = "$dir" ] && found=1
    done < "${AICLI_PROC_MOUNTS:-/proc/mounts}"
    [ "$found" = "1" ] || return 1
    read -r bs blocks bfree < <(stat -f -c '%S %b %f' "$dir" 2>/dev/null) || return 1
    case "${bs}${blocks}${bfree}" in ''|*[!0-9]*) return 1 ;; esac
    printf '%s\n' $(( (blocks - bfree) * bs ))
}

_check_dirty_pressure() {
    local zram_base
    zram_base="${ZRAM_BASE:-${MOUNT_ROOT}/zram_upper}"
    [ -d "$zram_base" ] || return 0

    local total_bytes=0
    local entity_sizes=()  # "bytes:type:id" tuples

    # #1002: the `du -sb` walk below reads every file of every upper, every tick. The zram upper is a
    # filesystem of its own, so one statfs tells what it holds in total. When that is far below the soft
    # limit (a quarter of it: room for sparse files, whose apparent size du counts and statfs does not),
    # no total can reach a limit and the walk is skipped. At or above that, or when the answer is
    # missing (not a mountpoint, statfs failed), the walk runs exactly as before.
    local _soft_gate=$(( DIRTY_SOFT_MB * 1024 * 1024 / 4 )) _fs_used=""
    if [ "$_soft_gate" -gt 0 ] && _fs_used="$(_zram_fs_used_bytes "$zram_base")" && [ "$_fs_used" -lt "$_soft_gate" ]; then
        return 0
    fi

    # WP #748 J — agents are single-layer-per-install under J; their ZRAM upper
    # is always empty outside an install (which bakes via consolidate, not the
    # supervisor). So the dirty-pressure walk is home-only — if dirt ever does
    # appear in an agent's upper, the supervisor should NOT paper over it by
    # enqueueing a delta-bake (that would re-introduce multi-layer agents).
    # #372 (HOME_STORAGE_LIFECYCLE.md "2026-09-30 — the live mount wins"): walk
    # the upper each home REALLY uses (home_uppers_live: the live mount's own
    # upper, then unmounted zram uppers), not every zram folder. A zram folder
    # whose home is mounted on a disk upper is not the live one, and measuring
    # it read 0 while the real changes sat elsewhere. This is RAM pressure, so
    # only an upper in zram counts; a disk upper uses no RAM and the scheduled
    # bake (_check_schedule_trigger) saves it.
    local entity_type="home" entity_id upper_dir du_bytes
    while IFS=$'\t' read -r entity_id upper_dir; do
        [ -n "$entity_id" ] && [ -n "$upper_dir" ] || continue
        case "$upper_dir" in "$zram_base"/*) : ;; *) continue ;; esac
        [ -d "$upper_dir" ] || continue
        du_bytes=$(du -sb "$upper_dir" 2>/dev/null | awk '{print $1}' || echo 0)
        [ "${du_bytes:-0}" -gt 0 ] || continue
        total_bytes=$(( total_bytes + du_bytes ))
        entity_sizes+=("${du_bytes}:${entity_type}:${entity_id}")
    done < <(home_uppers_live 2>/dev/null)

    [ "$total_bytes" -gt 0 ] || return 0

    # Convert thresholds to bytes
    local soft_bytes=$(( DIRTY_SOFT_MB * 1024 * 1024 ))
    local hard_bytes=$(( DIRTY_HARD_MB * 1024 * 1024 ))
    local critical_bytes=$(( DIRTY_CRITICAL_MB * 1024 * 1024 ))

    local now
    now=$(date +%s)

    if [ "$total_bytes" -ge "$critical_bytes" ]; then
        # Critical: all of hard + write global halt + persistent notification
        lifecycle_log "warn" "supervisor" "dirty_pressure_critical" \
            "{\"total_bytes\":$total_bytes,\"threshold_bytes\":$critical_bytes}" 2>/dev/null || true

        # Write global halt
        local global_halt="${HALTS_DIR}/_global:critical_pressure"
        mkdir -p "$HALTS_DIR" 2>/dev/null || true
        printf '%d\n' "$now" > "$global_halt" 2>/dev/null || true

        # Rate-limited notification (once per 30 min)
        if [ $(( now - _LAST_CRITICAL_NOTIFY )) -ge 1800 ]; then
            _LAST_CRITICAL_NOTIFY=$now
            local total_mb=$(( total_bytes / 1024 / 1024 ))
            _supervisor_notify "critical" "AICliAgents: too many unsaved changes in memory" \
                "${total_mb} MB of changes are in memory and not saved yet. If the server restarts now, they are lost. Open workspaces keep running, but new workspaces cannot start. Close workspaces you do not need and wait for the plugin to save. Check the Storage tab if this does not clear." \
                "_global_critical_pressure" 1800 "" "storage_pressure_critical"
        fi

        # Sort by size descending, enqueue bake for each
        local sorted_entities
        sorted_entities=$(printf '%s\n' "${entity_sizes[@]:-}" | sort -t: -k1 -rn 2>/dev/null || true)
        while IFS=: read -r du_b etype eid; do
            [ -n "$etype" ] && [ -n "$eid" ] || continue
            _auto_bake_enqueue 50 "$etype" "$eid" "dirty_pressure_critical" || true
        done <<< "$sorted_entities"

    elif [ "$total_bytes" -ge "$hard_bytes" ]; then
        # Hard: all of soft + Unraid notification
        lifecycle_log "warn" "supervisor" "dirty_pressure_hard" \
            "{\"total_bytes\":$total_bytes,\"threshold_bytes\":$hard_bytes}" 2>/dev/null || true

        if [ $(( now - _LAST_HARD_NOTIFY )) -ge 1800 ]; then
            _LAST_HARD_NOTIFY=$now
            local total_mb=$(( total_bytes / 1024 / 1024 ))
            _supervisor_notify "warning" "AICliAgents: High storage pressure" \
                "${total_mb} MB of changes are in memory and not saved yet. The plugin is saving them now. Close sessions you do not need to help it." \
                "_global_hard_pressure" 1800 "" "storage_pressure_high"
        fi

        local sorted_entities
        sorted_entities=$(printf '%s\n' "${entity_sizes[@]:-}" | sort -t: -k1 -rn 2>/dev/null || true)
        while IFS=: read -r du_b etype eid; do
            [ -n "$etype" ] && [ -n "$eid" ] || continue
            _auto_bake_enqueue 50 "$etype" "$eid" "dirty_pressure_hard" || true
        done <<< "$sorted_entities"

    elif [ "$total_bytes" -ge "$soft_bytes" ]; then
        # Soft: enqueue bake for every dirty entity, largest first, lz4 compression
        lifecycle_log "info" "supervisor" "dirty_pressure_soft" \
            "{\"total_bytes\":$total_bytes,\"threshold_bytes\":$soft_bytes}" 2>/dev/null || true

        local sorted_entities
        sorted_entities=$(printf '%s\n' "${entity_sizes[@]:-}" | sort -t: -k1 -rn 2>/dev/null || true)
        while IFS=: read -r du_b etype eid; do
            [ -n "$etype" ] && [ -n "$eid" ] || continue
            _auto_bake_enqueue 50 "$etype" "$eid" "dirty_pressure_soft" || true
        done <<< "$sorted_entities"
    fi
}

# ---------------------------------------------------------------------------
# #374 (HOME_STORAGE_LIFECYCLE.md "2026-09-30 — the SQLite stage folder"):
# backoff for automatic bakes that do not save.
#
# On .4 (2026-09-30) the root home's scheduled bake ended without a save every
# time, and the schedule enqueued it again on each tick (every 30 s to 3 min),
# so each try copied 2.5 GB of databases again. Now a bake result that did not
# save (a failure, or an exit 2 that wrote no layer) makes the AUTOMATIC
# triggers (schedule, dirty pressure) wait: BAKE_BACKOFF_BASE_S, doubled after
# each further miss, at most BAKE_BACKOFF_CAP_S. A saved result clears the
# wait. The log says it once per state change: when the wait starts or its
# reason changes, and when a save clears it. A person's Persist and the other
# explicit callers are never held back.
# ---------------------------------------------------------------------------

# The bake defer reasons that wrote NO layer. KEEP IN SYNC with
# AICLI_NOT_SAVED_DEFER_REASONS in src/scripts/storage/common.sh (the
# supervisor does not source common.sh; tests/unit/stage_leak_test.sh checks).
SUP_NOT_SAVED_DEFER_REASONS="bake_lock_held sqlite_backup_deferred no_space"

# _bake_result_saved <exit> <defer_reason> — 0 when the changes are on durable
# storage: exit 0, or exit 2 with a reason that still wrote the layer.
_bake_result_saved() {
    local ex="${1:-1}" reason="${2:-}"
    [ "$ex" = "0" ] && return 0
    [ "$ex" = "2" ] || return 1
    case " $SUP_NOT_SAVED_DEFER_REASONS " in *" $reason "*) return 1 ;; esac
    return 0
}

# _bake_backoff_file <type> <id> — the backoff state file ("<next_epoch>
# <misses> <reason>"). Read at call time: tests move SUPERVISOR_DIR.
_bake_backoff_file() {
    printf '%s/bake-backoff/%s_%s\n' "$SUPERVISOR_DIR" "${1:-}" "$(printf '%s' "${2:-}" | tr -c 'A-Za-z0-9_.-' '_')"
}

# _bake_backoff_active <type> <id> [now] — 0 while the entity waits out a backoff.
_bake_backoff_active() {
    local f next now="${3:-}"
    [ -n "$now" ] || now="$(date +%s)"
    f="$(_bake_backoff_file "$1" "$2")"
    [ -f "$f" ] || return 1
    read -r next _ _ < "$f" 2>/dev/null || return 1
    case "$next" in ''|*[!0-9]*) return 1 ;; esac
    [ "$now" -lt "$next" ]
}

# #572: the defer reasons of a bake that skipped because the home is busy
# (cooldown, or a durable disk upper). Such a skip is a good result, but it is
# no save: the scheduler must not queue the home again before the cooldown ends.
_bake_reason_is_busy_skip() {
    case "${1:-}" in busy_cooldown|upper_on_disk) return 0 ;; esac
    return 1
}

# _bake_attempt_file <type> <id> — "<next_epoch>": the time the scheduler may
# queue this home again after a busy skip. NOT a save time.
_bake_attempt_file() {
    printf '%s/bake-attempt/%s_%s\n' "$SUPERVISOR_DIR" "${1:-}" "$(printf '%s' "${2:-}" | tr -c 'A-Za-z0-9_.-' '_')"
}

_bake_attempt_record() {
    local f cd="${AICLI_BUSY_BAKE_COOLDOWN_SEC:-1800}"
    case "$cd" in ''|*[!0-9]*) cd=1800 ;; esac
    f="$(_bake_attempt_file "$1" "$2")"
    mkdir -p "${f%/*}" 2>/dev/null || true
    printf '%s\n' "$(( ${3:-$(date +%s)} + cd ))" > "$f" 2>/dev/null || true
}

# _bake_attempt_active <type> <id> [now] — 0 while a busy skip holds the schedule back.
_bake_attempt_active() {
    local f next now="${3:-}"
    [ -n "$now" ] || now="$(date +%s)"
    f="$(_bake_attempt_file "$1" "$2")"
    [ -f "$f" ] || return 1
    read -r next < "$f" 2>/dev/null || return 1
    case "$next" in ''|*[!0-9]*) return 1 ;; esac
    [ "$now" -lt "$next" ]
}
# _bake_backoff_record <type> <id> <exit> <defer_reason> [now] — after each bake.
_bake_backoff_record() {
    local type="${1:-}" id="${2:-}" ex="${3:-1}" reason="${4:-}" now="${5:-}"
    local f entity prev_misses=0 prev_reason="" misses wait base cap i
    [ -n "$type" ] && [ -n "$id" ] || return 0
    [ -n "$now" ] || now="$(date +%s)"
    entity="$type/$id"
    f="$(_bake_backoff_file "$type" "$id")"
    [ -f "$f" ] && read -r _ prev_misses prev_reason < "$f" 2>/dev/null
    case "$prev_misses" in ''|*[!0-9]*) prev_misses=0 ;; esac
    if _bake_result_saved "$ex" "$reason"; then
        # #572: a busy skip saved nothing new and is not a real save. Remember the
        # attempt so the scheduler waits out the cooldown; any other saved result
        # clears it.
        if [ "$ex" = "2" ] && _bake_reason_is_busy_skip "$reason"; then
            _bake_attempt_record "$type" "$id" "$now"
        else
            rm -f "$(_bake_attempt_file "$type" "$id")" 2>/dev/null || true
        fi
        if [ -f "$f" ]; then
            rm -f "$f" 2>/dev/null || true
            log_info "Automatic saves of $entity run on the normal schedule again: this save completed after $prev_misses save(s) that did not."
            lifecycle_log "info" "supervisor" "bake_backoff_cleared" \
                "{\"entity\":\"$entity\",\"misses\":$prev_misses}" 2>/dev/null || true
        fi
        return 0
    fi
    [ -n "$reason" ] || reason="exit_$ex"
    base="$BAKE_BACKOFF_BASE_S"; cap="$BAKE_BACKOFF_CAP_S"
    case "$base" in ''|*[!0-9]*) base=120 ;; esac
    case "$cap" in ''|*[!0-9]*) cap=1800 ;; esac
    [ "$base" -ge 1 ] || base=1
    [ "$cap" -ge "$base" ] || cap="$base"
    misses=$((prev_misses + 1))
    wait="$base"
    i=1
    while [ "$i" -lt "$misses" ] && [ "$wait" -lt "$cap" ]; do
        wait=$((wait * 2)); i=$((i + 1))
    done
    [ "$wait" -le "$cap" ] || wait="$cap"
    mkdir -p "${f%/*}" 2>/dev/null || true
    printf '%s %s %s\n' "$((now + wait))" "$misses" "$reason" > "$f" 2>/dev/null || true
    if [ "$prev_misses" -eq 0 ] || [ "$reason" != "$prev_reason" ]; then
        log_warn "Automatic saves of $entity wait ${wait}s: the last save did not complete (reason=$reason). While this repeats, the wait doubles up to ${cap}s."
        lifecycle_log "warn" "supervisor" "bake_backoff" \
            "{\"entity\":\"$entity\",\"reason\":\"$reason\",\"misses\":$misses,\"wait_s\":$wait,\"cap_s\":$cap}" 2>/dev/null || true
    fi
    return 0
}

# _auto_bake_queued <type> <id> — 0 when a bake of this entity is in the queue.
_auto_bake_queued() {
    local safe_id f
    safe_id="$(printf '%s' "${2:-}" | tr '/ ' '__')"
    for f in "${QUEUE_DIR}"/[0-9]*_[0-9]*_"${1:-}"_"${safe_id}"_bake.req; do
        [ -f "$f" ] && return 0
    done
    return 1
}

# _auto_bake_enqueue <priority> <type> <id> <reason> — enqueue an AUTOMATIC
# bake. Returns 1 (and enqueues nothing) while the entity waits out a backoff
# or already has a bake in the queue.
_auto_bake_enqueue() {
    local prio="${1:-99}" type="${2:-}" id="${3:-}" reason="${4:-schedule}"
    [ -n "$type" ] && [ -n "$id" ] || return 1
    _bake_backoff_active "$type" "$id" && return 1
    # #572: after a busy skip wait out the cooldown, but never hold back a home
    # that is idle now (an idle bake saves and trims at once).
    if [ "$type" = "home" ] && _bake_attempt_active "$type" "$id" && ! _policy_consolidate_home_is_idle "$id"; then
        return 1
    fi
    _auto_bake_queued "$type" "$id" && return 1
    queue_enqueue "$prio" "$type" "$id" "bake" "$reason" 2>/dev/null || true
    return 0
}

# ---------------------------------------------------------------------------
# Schedule trigger: enqueue bakes for entities past their schedule window
# ---------------------------------------------------------------------------
_check_schedule_trigger() {
    local mpath
    mpath="$(manifest_path 2>/dev/null || echo "${PLUGIN_BASE}/layer_manifest.json")"
    [ -f "$mpath" ] || return 0

    local now
    now=$(date +%s)
    local schedule_interval=$(( BAKE_SCHEDULE_MINUTES * 60 ))

    # Read all entities and their last_known_good_at via PHP
    [ "$(command -v php)" ] || return 0

    local entity_data
    # R-088: the manifest path goes in through the environment, never into the
    # php source (a single quote in the persist path was PHP injection).
    entity_data=$(AICLI_MANIFEST_FILE="$mpath" php -d display_errors=0 -r '
        $m = json_decode(@file_get_contents(getenv("AICLI_MANIFEST_FILE")), true);
        if (!is_array($m)) exit;
        foreach ($m["entities"] ?? [] as $k => $v) {
            $lkg = $v["last_known_good_at"] ?? "";
            echo $k . "\t" . $lkg . PHP_EOL;
        }
    ' 2>/dev/null || true)

    [ -n "$entity_data" ] || return 0

    while IFS=$'\t' read -r entity last_known_good; do
        [ -n "$entity" ] || continue

        local last_epoch=0
        if [ -n "$last_known_good" ] && [ "$last_known_good" != "null" ]; then
            last_epoch=$(date -d "$last_known_good" +%s 2>/dev/null || echo 0)
        fi

        local age=$(( now - last_epoch ))
        if [ "$age" -ge "$schedule_interval" ]; then
            local type id
            type=$(echo "$entity" | cut -d/ -f1)
            id=$(echo "$entity" | cut -d/ -f2-)
            [ -n "$type" ] && [ -n "$id" ] || continue

            # WP #748 J — schedule-bake is home-only. Agents bake on install
            # /upgrade via consolidate; the scheduled cadence is a safety-net for
            # the home overlay's accumulated dirty writes, not for immutable
            # agent layers. Skipping agents structurally (vs. relying on the
            # empty-upper guard below) prevents an out-of-band agent-dirty state
            # from ever triggering a delta-bake.
            [ "$type" = "home" ] || continue

            # Check if there are any dirty bytes for this entity (only bake if needed)
            local upper_dir
            upper_dir="$(_entity_upper_for_supervisor "$type" "$id" 2>/dev/null || true)"   # #372: the live upper (zram or disk)
            # #374: _auto_bake_enqueue skips a home that waits out a backoff
            # (its last bake did not save) or already has a bake in the queue.
            if [ -d "$upper_dir" ] && [ -n "$(ls -A "$upper_dir" 2>/dev/null)" ]; then
                if _auto_bake_enqueue 99 "$type" "$id" "schedule"; then
                    lifecycle_log "info" "supervisor" "schedule_bake_enqueued" \
                        "{\"entity\":\"$entity\",\"age_s\":$age,\"threshold_s\":$schedule_interval}" 2>/dev/null || true
                fi
            fi
        fi
    done <<< "$entity_data"
}

# ---------------------------------------------------------------------------
# Phase 5: homes-only policy-driven consolidate enqueue.
#
# Replaces the old count>=5 auto-consolidate that lived in PHP
# StorageMountService::commitChanges. Each tick, for every HOME entity in the
# manifest, ask storagectl for the consolidate verdict and enqueue a low-priority
# consolidate when the policy recommends it (stack near the overlay ceiling, or
# persist under space pressure). Agents are excluded — storagectl omits the verdict
# for them and they collapse to one layer per install anyway.
#
# queue_enqueue does NOT dedup (filenames carry a unique epoch), so we skip the
# enqueue when a consolidate for this entity is already pending — otherwise a home
# parked at the threshold would pile up one .req per tick until the op drains.
# ---------------------------------------------------------------------------
_policy_consolidate_home_is_idle() {
    local id="${1:-}" mnt
    mnt="$(home_mount "$id" 2>/dev/null || true)"
    ! _supervisor_overlay_busy "$mnt"
}

# _queue_pop_runnable: queue_pop_next, but a consolidate that cannot run is dropped
# and the next entry is taken in the same tick (GitHub #35). _op_consolidate returns
# at once for a home with the consolidate-disabled halt. A request left in the queue
# for such a home (for example from before the halt) used up the tick, and the
# entries behind it, such as a scheduled bake, waited one tick for each. A user
# Consolidate (reason user_consolidate) is kept: it removes the halt. A tracked job
# is kept too: the normal path records it in the ledger. At most 8 drops a tick.
_queue_pop_runnable() {
    local f t i o r j n=0
    while [ "$n" -lt 8 ]; do
        f="$(queue_pop_next 2>/dev/null || true)"
        [ -n "$f" ] && [ -f "$f" ] || return 0
        o="$(queue_read_field "$f" "op" 2>/dev/null || true)"
        if [ "$o" = "consolidate" ]; then
            t="$(queue_read_field "$f" "type" 2>/dev/null || true)"
            i="$(queue_read_field "$f" "id" 2>/dev/null || true)"
            r="$(queue_read_field "$f" "reason" 2>/dev/null || true)"
            j="$(queue_read_field "$f" "job" 2>/dev/null || true)"
            if [ "$r" != "user_consolidate" ] && [ -z "$j" ] && [ -n "$t" ] && [ -n "$i" ] \
               && _halt_exists "$t/$i" "consolidate-disabled"; then
                rm -f "$f" 2>/dev/null || true
                lifecycle_log "info" "supervisor" "consolidate_request_dropped" \
                    "{\"entity\":\"$t/$i\",\"reason\":\"consolidate_disabled\"}" 2>/dev/null || true
                n=$((n + 1))
                continue
            fi
        fi
        printf '%s\n' "$f"
        return 0
    done
    return 0
}

_check_consolidate_policy() {
    local mpath
    mpath="$(manifest_path 2>/dev/null || echo "${PLUGIN_BASE}/layer_manifest.json")"
    [ -f "$mpath" ] || return 0
    [ "$(command -v php)" ] || return 0

    # #1002: the same list the reclaim escalation reads, parsed once for each tick.
    local home_ids
    home_ids="$(_manifest_home_ids)"
    [ -n "$home_ids" ] || return 0

    local id persist json reason safe_id existing
    while IFS= read -r id; do
        [ -n "$id" ] || continue
        # GitHub #35: two failed merges write the consolidate-disabled halt, and
        # _op_consolidate then skips every policy request. Queueing one anyway
        # made a loop: each tick queued a request, the pop removed it unrun, and
        # the next tick queued it again. That wrote consolidate_policy_enqueued
        # to the lifecycle log on the boot flash every tick, and because the pop
        # takes one item per tick (lowest prefix first), the priority-99 schedule
        # bake of the same home was never popped. A user Consolidate removes the
        # halt and the policy queues again. One deduped line (state change, then
        # hourly) records the skip.
        if _halt_exists "home/$id" "consolidate-disabled"; then
            _reconcile_log_dedup info consolidate_policy_skipped "home/$id" "consolidate_disabled" \
                "{\"entity\":\"home/$id\",\"reason\":\"consolidate_disabled\"}"
            continue
        fi
        persist="$(home_persist_path "$id" 2>/dev/null || true)"
        [ -n "$persist" ] || continue

        json="$(_home_status_json "$id" "$persist")"
        # The consolidate object is emitted only for homes; "recommended":true appears
        # nowhere else in the status JSON, so a substring test is unambiguous.
        case "$json" in
            *'"recommended":true'*) : ;;
            *) continue ;;
        esac
        # #496: a layered home on a non-USB disk gets "Convert to plain folders",
        # not a merge. A merge there builds a second copy of the home on the same
        # disk and is the job that cannot fit (prod02, 2026-10-14).
        case "$json" in
            *'"convert_offer":true'*)
                log_info "Consolidate policy: home/$id can convert to plain folders — no merge queued"
                continue ;;
        esac

        # Policy maintenance waits for natural idle. Explicit user consolidation
        # has its own confirmed close/resume path and does not come through here.
        if ! _policy_consolidate_home_is_idle "$id"; then
            log_info "Consolidate policy: waiting for home/$id to become idle"
            continue
        fi

        # Skip if a consolidate is already queued for this entity (no per-tick pile-up).
        safe_id="$(printf '%s' "$id" | tr '/ ' '__')"
        existing="$(ls "${QUEUE_DIR}"/*_home_"${safe_id}"_consolidate.req 2>/dev/null | head -1)"
        [ -n "$existing" ] && continue

        # `defer_reason` can't false-match: its key is `defer_reason`, not `reason`.
        reason="$(printf '%s' "$json" | grep -oP '"reason":"\K[^"]+' | head -1)"
        [ -n "$reason" ] || reason="policy"
        queue_enqueue 90 "home" "$id" "consolidate" "policy:${reason}" 2>/dev/null || true
        lifecycle_log "info" "supervisor" "consolidate_policy_enqueued" \
            "{\"entity\":\"home/$id\",\"reason\":\"$reason\"}" 2>/dev/null || true
        log_info "Consolidate policy: enqueued home/$id (reason=$reason)"
    done <<< "$home_ids"
}

# ---------------------------------------------------------------------------
# WP #1262 / issue #44: reclaim-wait notification.
#
# The reclaim/consolidate-at-idle path only runs when a home is idle (the
# post-bake reclaim and _check_consolidate_policy both defer on a live session).
# A permanently-connected session would therefore defer reclaim FOREVER, letting
# the ZRAM upper grow unbounded and the delta stack march to the hard ceiling.
# When a home is BUSY (live session) AND storagectl recommends consolidation,
# notify the user and wait. Automatic maintenance never closes sessions; the home
# reaches idle only through a user close or an explicit confirmed workflow.
# Below threshold or while idle, no warning is needed. This path is only active
# when consolidation is actually recommended, never for a routine bake.
# ---------------------------------------------------------------------------

# Injectable clock so the state machine is unit-testable without faking date(1).
_now_epoch() { date +%s; }

# Echo newline-separated home ids from the manifest (homes only).
# #1002: per-tick memos. _work_tick sets _TICK_ID once for each pass; outside a tick (tests, other
# callers) it is empty and nothing is cached.
declare -A _HOME_STATUS_CACHE=()
_HOME_STATUS_CACHE_TICK=""
_HOME_IDS_CACHE=""
_HOME_IDS_CACHE_TICK=""

# _home_status_json <id> <persist> — `storagectl.sh status` of one home, at most once for each tick
# (the consolidate policy and the reclaim escalation both read the same answer).
_home_status_json() {
    local id="$1" persist="$2" key
    key="${id}"$'\x1f'"${persist}"
    if [ -n "${_TICK_ID:-}" ]; then
        if [ "$_HOME_STATUS_CACHE_TICK" != "$_TICK_ID" ]; then _HOME_STATUS_CACHE=(); _HOME_STATUS_CACHE_TICK="$_TICK_ID"; fi
        if [ -n "${_HOME_STATUS_CACHE[$key]+x}" ]; then printf '%s' "${_HOME_STATUS_CACHE[$key]}"; return 0; fi
    fi
    local json
    json="$(bash "${STORAGE_DIR}/storagectl.sh" status --type home --id "$id" --persist "$persist" 2>/dev/null)"
    [ -n "${_TICK_ID:-}" ] && _HOME_STATUS_CACHE["$key"]="$json"
    printf '%s' "$json"
}

_manifest_home_ids() {
    if [ -n "${_TICK_ID:-}" ] && [ "$_HOME_IDS_CACHE_TICK" = "$_TICK_ID" ]; then
        [ -n "$_HOME_IDS_CACHE" ] && printf '%s\n' "$_HOME_IDS_CACHE"
        return 0
    fi
    local _ids
    _ids="$(_manifest_home_ids_read)"
    if [ -n "${_TICK_ID:-}" ]; then _HOME_IDS_CACHE="$_ids"; _HOME_IDS_CACHE_TICK="$_TICK_ID"; fi
    [ -n "$_ids" ] && printf '%s\n' "$_ids"
    return 0
}

_manifest_home_ids_read() {
    local mpath
    mpath="$(manifest_path 2>/dev/null || echo "${PLUGIN_BASE}/layer_manifest.json")"
    [ -f "$mpath" ] || return 0
    [ "$(command -v php)" ] || return 0
    AICLI_MANIFEST_FILE="$mpath" php -d display_errors=0 -r '
        $m = json_decode(@file_get_contents(getenv("AICLI_MANIFEST_FILE")), true);
        if (!is_array($m)) exit;
        foreach ($m["entities"] ?? [] as $k => $v) {
            if (strpos($k, "home/") === 0) echo substr($k, 5) . PHP_EOL;
        }
    ' 2>/dev/null || true
}

# _home_reclaim_recommended <id> <persist> — return 0 if storagectl recommends
# consolidate/reclaim for this home; sets _RECLAIM_REASON to the verdict reason.
# Same signal _check_consolidate_policy uses (consolidate.recommended), so the
# escalation arms on exactly the same threshold that the (deferred) consolidate
# is already waiting on.
_home_reclaim_recommended() {
    local id="$1" persist="$2" json
    _RECLAIM_REASON=""
    json="$(_home_status_json "$id" "$persist")"
    case "$json" in
        *'"recommended":true'*) : ;;
        *) return 1 ;;
    esac
    _RECLAIM_REASON="$(printf '%s' "$json" | grep -oP '"reason":"\K[^"]+' | head -1)"
    [ -n "$_RECLAIM_REASON" ] || _RECLAIM_REASON="policy"
    return 0
}

# Compatibility close bridge retained for explicit callers and its injection
# contract. Automatic maintenance never invokes it (issue #44).
_force_close_home_sessions() {
    local user="$1"
    [ -n "$user" ] || return 0
    case "$user" in ''|*[!A-Za-z0-9._-]*) return 0 ;; esac
    case "$user" in *..*) return 0 ;; esac
    [ "$(command -v php)" ] || return 0
    AICLI_CLOSE_USER="$user" php -d display_errors=0 -r '
        $_SERVER["DOCUMENT_ROOT"]="/usr/local/emhttp";
        require_once "/usr/local/emhttp/plugins/unraid-aicliagents/src/includes/AICliAgentsManager.php";
        if (method_exists("\AICliAgents\Services\TerminalService","forceCloseHome")) {
            \AICliAgents\Services\TerminalService::forceCloseHome((string)getenv("AICLI_CLOSE_USER"));
        }
    ' 2>/dev/null || true
}

# _close_home_for_consolidate <user> — run TerminalService::forceCloseHome for the
# given user. Called ONCE per home consolidate job (before the mount-busy check) so
# the home's ttyds and all sessions (including unregistered reconnect sessions) are
# torn down before storagectl consolidate runs. User travels via env — SECURITY:
# never splice $user into the php -r script body. Best-effort; never aborts the tick.
_close_home_for_consolidate() {
    local user="$1"
    [ -n "$user" ] || return 0
    case "$user" in ''|*[!A-Za-z0-9._-]*) return 0 ;; esac
    case "$user" in *..*) return 0 ;; esac
    [ "$(command -v php)" ] || return 0
    AICLI_CLOSE_USER="$user" php -d display_errors=1 -r '
        $_SERVER["DOCUMENT_ROOT"]="/usr/local/emhttp";
        require_once "/usr/local/emhttp/plugins/unraid-aicliagents/src/includes/AICliAgentsManager.php";
        $th="/usr/local/emhttp/plugins/unraid-aicliagents/src/includes/handlers/TerminalHandler.php";
        if (file_exists($th)) { require_once $th; }
        if (method_exists("\AICliAgents\Services\TerminalService","forceCloseHome")) {
            \AICliAgents\Services\TerminalService::forceCloseHome((string)getenv("AICLI_CLOSE_USER"));
        }
    ' || true
}

# _close_agent_for_convert <agent_id> — BOOT_DISK_SPACE.md R3: close the sessions of
# ONE agent for its conversion to plain folders and record them in the conversion
# manifest (UpgradeRelaunchService::closeAgentSetForConvert). The id travels via env,
# never spliced into the php script. Best-effort; never aborts the tick.
_close_agent_for_convert() {
    local agent_id="$1"
    case "$agent_id" in ''|*[!a-z0-9-]*) return 0 ;; esac
    [ "$(command -v php)" ] || return 0
    AICLI_CONVERT_AGENT="$agent_id" php -d display_errors=1 -r '
        $_SERVER["DOCUMENT_ROOT"]="/usr/local/emhttp";
        require_once "/usr/local/emhttp/plugins/unraid-aicliagents/src/includes/AICliAgentsManager.php";
        $th="/usr/local/emhttp/plugins/unraid-aicliagents/src/includes/handlers/TerminalHandler.php";
        if (file_exists($th)) { require_once $th; }
        \AICliAgents\Services\UpgradeRelaunchService::closeAgentSetForConvert((string)getenv("AICLI_CONVERT_AGENT"));
    ' || true
}

# _relaunch_agent_convert_set <agent_id> — open the sessions closed for the agent's
# conversion again (resumed), with the Continue nudge for a session that was
# working. relaunchConvertSet deletes the manifest, so a repeat call is a no-op.
# Runs in a subshell without the supervisor lock fd (see _relaunch_home_sessions).
_relaunch_agent_convert_set() {
    local agent_id="$1"
    case "$agent_id" in ''|*[!a-z0-9-]*) return 0 ;; esac
    [ "$(command -v php)" ] || return 0
    ( [ -n "${SUP_LOCK_FD:-}" ] && exec {SUP_LOCK_FD}>&- 2>/dev/null
      AICLI_RELAUNCH_AGENT="$agent_id" php -d display_errors=0 -r '
        $_SERVER["DOCUMENT_ROOT"]="/usr/local/emhttp";
        require_once "/usr/local/emhttp/plugins/unraid-aicliagents/src/includes/AICliAgentsManager.php";
        $nudger = null; $ready = null;
        $cfg = function_exists("getAICliConfig") ? getAICliConfig() : [];
        $continueOn = ((string)($cfg["auto_continue_on_restart"] ?? "1")) !== "0";
        if ($continueOn && class_exists("\AICliAgents\Services\TmuxService")) {
            $nudger = ["\AICliAgents\Services\WorkspaceOverrides", "restartContinueNudge"];
            $ready  = ["\AICliAgents\Services\TmuxService", "paneAcceptsInput"];
        }
        \AICliAgents\Services\UpgradeRelaunchService::relaunchConvertSet(
            (string)getenv("AICLI_RELAUNCH_AGENT"), null, null, null, null, $nudger, $ready
        );
    ' ) 2>/dev/null || true
}

# _clear_home_consolidating <user> [job_id] — clear the HOME_CONSOLIDATE_INPROGRESS_GUARD
# (R4) per-user marker so TerminalHandler::start unblocks once the consolidate is
# DONE — whether it succeeded, failed, or finally gave up. Without this, the start
# guard would only unwedge via the staleness fallback (600 s). The user travels via
# env (no interpolation into php -r) — SECURITY: never splice $user into the script.
# R3.2 (H1 fix): reads the epoch from the job ledger (keyed by job_id — per-job, not
# per-entity), so each job reads its own epoch back; sidecar removed. Best-effort;
# never aborts the tick.
_clear_home_consolidating() {
    local user="$1"
    local job_id="${2:-}"
    [ -n "$user" ] || return 0
    case "$user" in ''|*[!A-Za-z0-9._-]*) return 0 ;; esac
    case "$user" in *..*) return 0 ;; esac
    [ "$(command -v php)" ] || return 0
    local epoch=""
    if [ -n "$job_id" ] && declare -f job_ledger_field >/dev/null 2>&1; then
        epoch="$(job_ledger_field "$job_id" consolidate_epoch 2>/dev/null)"
    fi
    AICLI_CLEAR_USER="$user" AICLI_CONSOLIDATE_EPOCH="$epoch" php -d display_errors=0 -r '
        $_SERVER["DOCUMENT_ROOT"]="/usr/local/emhttp";
        require_once "/usr/local/emhttp/plugins/unraid-aicliagents/src/includes/AICliAgentsManager.php";
        if (method_exists("\AICliAgents\Services\ConsolidateState","clearHomeConsolidating")) {
            $epoch = (string)getenv("AICLI_CONSOLIDATE_EPOCH");
            \AICliAgents\Services\ConsolidateState::clearHomeConsolidating(
                (string)getenv("AICLI_CLEAR_USER"),
                $epoch !== "" ? $epoch : null
            );
        }
    ' 2>/dev/null || true
    # docs/specs/EVENT_FIRST_RECONCILIATION.md 1b.4: the consolidate marker
    # just cleared — publish so the maintenance banner drops without a poll.
    _publish_storage_status
}

# _relaunch_home_sessions <user> [job_id] — relaunch exactly the sessions that the manual
# home consolidate closed (per-user manifest, per-entry agentId), resumed. Fired
# ONLY from the consolidate-success path (HOME_CONSOLIDATE_CLOSE_RELAUNCH R3).
# relaunchHomeSet deletes the manifest, so a repeat tick is a no-op. Best-effort.
# Also clears the HOME_CONSOLIDATE_INPROGRESS_GUARD marker (R4) so `start`
# unblocks at the same instant the relaunch fires.
# R3.2 (H1 fix): reads the epoch from the job ledger (per-job — not per-entity sidecar).
_relaunch_home_sessions() {
    local user="$1"
    local job_id="${2:-}"
    [ -n "$user" ] || return 0
    case "$user" in ''|*[!A-Za-z0-9._-]*) return 0 ;; esac
    case "$user" in *..*) return 0 ;; esac
    [ "$(command -v php)" ] || return 0
    local epoch=""
    if [ -n "$job_id" ] && declare -f job_ledger_field >/dev/null 2>&1; then
        epoch="$(job_ledger_field "$job_id" consolidate_epoch 2>/dev/null)"
    fi
    # R3.5: Drop the single-instance lock fd BEFORE spawning php (which calls
    # UpgradeRelaunchService::relaunchHomeSet → spawns long-lived ttyd + tmux).
    # Must run in a subshell so the supervisor's own flock is NOT released.
    # Without this, orphaned ttyd/tmux inherit $SUP_LOCK_FD and hold the OFD
    # alive after the supervisor exits — every subsequent `start` blocks for 10s
    # then exits as a loser, writing no pidfile (smoke symptom: pidfile not found).
    ( [ -n "${SUP_LOCK_FD:-}" ] && exec {SUP_LOCK_FD}>&- 2>/dev/null
      AICLI_RELAUNCH_USER="$user" AICLI_CONSOLIDATE_EPOCH="$epoch" php -d display_errors=0 -r '
        $_SERVER["DOCUMENT_ROOT"]="/usr/local/emhttp";
        require_once "/usr/local/emhttp/plugins/unraid-aicliagents/src/includes/AICliAgentsManager.php";
        if (method_exists("\AICliAgents\Services\ConsolidateState","clearHomeConsolidating")) {
            $epoch = (string)getenv("AICLI_CONSOLIDATE_EPOCH");
            \AICliAgents\Services\ConsolidateState::clearHomeConsolidating(
                (string)getenv("AICLI_RELAUNCH_USER"),
                $epoch !== "" ? $epoch : null
            );
        }
        if (method_exists("\AICliAgents\Services\UpgradeRelaunchService","relaunchHomeSet")) {
            // CONSOLIDATE_RELAUNCH_CLOSED_SET.md (2026-09-17): send one Continue to
            // each resumed session that was working, exactly as an upgrade/reload
            // relaunch does, when auto_continue_on_restart is on. Mirrors the
            // backup relaunch (_backup_relaunch_home).
            $nudger = null; $ready = null;
            $cfg = function_exists("getAICliConfig") ? getAICliConfig() : [];
            $continueOn = ((string)($cfg["auto_continue_on_restart"] ?? "1")) !== "0";
            if ($continueOn && class_exists("\AICliAgents\Services\TmuxService")) {
                $nudger = ["\AICliAgents\Services\WorkspaceOverrides", "restartContinueNudge"];
                $ready  = ["\AICliAgents\Services\TmuxService", "paneAcceptsInput"];
            }
            \AICliAgents\Services\UpgradeRelaunchService::relaunchHomeSet(
                (string)getenv("AICLI_RELAUNCH_USER"), null, null, null, null, $nudger, $ready, null, "consolidate_relaunch"
            );
        }
    ' ) 2>/dev/null || true
    # docs/specs/EVENT_FIRST_RECONCILIATION.md 1b.4: the consolidate marker
    # just cleared here too — publish so the maintenance banner drops without
    # waiting for a poll.
    _publish_storage_status
}

# STORAGE_RECLAIM_NOTICE.md R2. The home is idle but the tidy-up is still recommended.
# Rewrites the marker once as "busy":0 + idle_since, then keeps it. Returns 0 to keep
# the marker, 1 to let the caller remove it (idle for over RECLAIM_IDLE_GRACE seconds).
RECLAIM_IDLE_GRACE="${RECLAIM_IDLE_GRACE:-600}"
_reclaim_keep_while_idle() {
    local state_file="$1" id="$2" now="$3" idle_since started reason
    idle_since="$(sed -n 's/.*"idle_since":\([0-9]*\).*/\1/p' "$state_file" 2>/dev/null | head -1)"
    if [ -z "$idle_since" ]; then
        started="$(sed -n 's/.*"started_at":\([0-9]*\).*/\1/p' "$state_file" 2>/dev/null | head -1)"
        reason="$(sed -n 's/.*"reason":"\([^"]*\)".*/\1/p' "$state_file" 2>/dev/null | head -1)"
        _atomic_json_write "$state_file" \
            "$(printf '{"entity":"home/%s","reason":"%s","started_at":%d,"state":"waiting","busy":0,"idle_since":%d}' \
                "$id" "${reason:-$_RECLAIM_REASON}" "${started:-$now}" "$now")" || true
        lifecycle_log "info" "supervisor" "reclaim_home_idle" "{\"entity\":\"home/$id\"}" 2>/dev/null || true
        _publish_storage_status
        return 0
    fi
    [ $(( now - idle_since )) -le "$RECLAIM_IDLE_GRACE" ] && return 0
    return 1
}

# The wait-state machine. See block comment above. Stub-overridable helpers:
# _now_epoch, _manifest_home_ids, home_persist_path, home_mount,
# _home_reclaim_recommended and _supervisor_overlay_busy.
_check_force_reclaim_escalation() {
    local esc_dir="${SUPERVISOR_DIR}/escalation"

    local ids
    ids="$(_manifest_home_ids)"
    [ -n "$ids" ] || return 0

    local now
    now="$(_now_epoch)"

    local id
    while IFS= read -r id; do
        [ -n "$id" ] || continue
        local safe_id state_file persist mnt
        safe_id="$(printf '%s' "$id" | tr '/ ' '__')"
        state_file="${esc_dir}/home_${safe_id}.json"
        persist="$(home_persist_path "$id" 2>/dev/null)"
        mnt="$(home_mount "$id" 2>/dev/null)"

        local recommended=0 busy=0
        if [ -n "$persist" ] && _home_reclaim_recommended "$id" "$persist"; then recommended=1; fi
        # GitHub #35: with merges disabled for this home nothing will run, so a "waiting"
        # banner would never end. Stand down until a user Consolidate removes the halt.
        if [ "$recommended" -eq 1 ] && _halt_exists "home/$id" "consolidate-disabled"; then recommended=0; fi
        if [ -n "$mnt" ] && _supervisor_overlay_busy "$mnt"; then busy=1; fi

        if [ "$recommended" -eq 1 ] && [ "$busy" -eq 1 ]; then
            if [ ! -f "$state_file" ]; then
                # Record the wait + notify the user once.
                mkdir -p "$esc_dir" 2>/dev/null || true
                _atomic_json_write "$state_file" \
                    "$(printf '{"entity":"home/%s","reason":"%s","started_at":%d,"state":"waiting","busy":1}' \
                        "$id" "$_RECLAIM_REASON" "$now")" || true
                _supervisor_notify "warning" "AICliAgents: storage maintenance waiting" \
                    "Home '$id' needs storage maintenance but has live sessions. Maintenance will wait; close those sessions when convenient." \
                    "force_reclaim_${id}" 3600 "" "maintenance_waiting"
                lifecycle_log "warn" "supervisor" "reclaim_waiting_for_idle" \
                    "{\"entity\":\"home/$id\",\"reason\":\"$_RECLAIM_REASON\"}" 2>/dev/null || true
                log_info "Storage maintenance waiting for home/$id to become idle (reason=$_RECLAIM_REASON)"
                # docs/specs/EVENT_FIRST_RECONCILIATION.md 1b.4: the maintenance
                # marker just appeared — publish it on aicli_storage_status.
                _publish_storage_status
            else
                # Normalize an old countdown/closing state left in /tmp by a
                # previous plugin version. It must not retain auto-close semantics.
                local prior_state prior_started
                prior_state="$(sed -n 's/.*"state":"\([^"]*\)".*/\1/p' "$state_file" 2>/dev/null | head -1)"
                prior_started="$(sed -n 's/.*"started_at":\([0-9]*\).*/\1/p' "$state_file" 2>/dev/null | head -1)"
                if [ "$prior_state" != "waiting" ]; then
                    _atomic_json_write "$state_file" \
                        "$(printf '{"entity":"home/%s","reason":"%s","started_at":%d,"state":"waiting","busy":1}' \
                            "$id" "$_RECLAIM_REASON" "$now")" || true
                    _publish_storage_status
                elif ! grep -q '"busy":1' "$state_file" 2>/dev/null; then
                    # A workspace opened again while the tidy-up was starting: same
                    # episode (keep started_at), but the home is busy once more.
                    _atomic_json_write "$state_file" \
                        "$(printf '{"entity":"home/%s","reason":"%s","started_at":%d,"state":"waiting","busy":1}' \
                            "$id" "$_RECLAIM_REASON" "${prior_started:-$now}")" || true
                    _publish_storage_status
                fi
            fi
        else
            # STORAGE_RECLAIM_NOTICE.md R2: the last workspace closing does NOT end the
            # wait. While the tidy-up is still recommended, the marker stays (now
            # "busy":0) so the banner and the tray entry stay up until it is done.
            # It stands down when pressure clears (the tidy-up finished) or, as a
            # safety net, 10 minutes after the home went idle with nothing started.
            if [ -f "$state_file" ] && [ "$recommended" -eq 1 ] && [ "$busy" -eq 0 ] \
               && _reclaim_keep_while_idle "$state_file" "$id" "$now"; then
                :
            elif [ -f "$state_file" ]; then
                rm -f "$state_file" 2>/dev/null || true
                lifecycle_log "info" "supervisor" "force_reclaim_cleared" \
                    "{\"entity\":\"home/$id\",\"recommended\":$recommended,\"busy\":$busy}" 2>/dev/null || true
                log_info "Force-reclaim stood down for home/$id (recommended=$recommended busy=$busy)"
                # docs/specs/EVENT_FIRST_RECONCILIATION.md 1b.4: the marker just
                # cleared — publish so a stale "waiting" banner does not outlive it.
                _publish_storage_status
            fi
        fi
    done <<< "$ids"
}

# #72 — complete a deferred agent upgrade only after storagectl has activated
# the newly baked layer. The relaunch service consumes the exact closed set and
# removes its manifest; setInstallStatus(100) is deliberately last so browsers
# cannot reopen a retired ttyd during the activation gap.
# True while ANY activation barrier exists for the agent: a retained closed set
# (sessions to relaunch) OR a pending-activation record (a baked layer that is
# not live yet, written by install-bg when nothing was closed — see
# UPGRADE_ACTIVATION_WITHOUT_CLOSED_SET.md). Before that record existed an
# upgrade with no session to close was dropped here as "superseded" and its new
# layer never activated.
_has_pending_agent_upgrade() {
    local agent_id="$1"
    case "$agent_id" in ''|*[!a-z0-9-]*) return 1 ;; esac
    [ "$(command -v php)" ] || return 1
    ( if [ -n "${SUP_LOCK_FD:-}" ]; then exec {SUP_LOCK_FD}>&-; fi
      AICLI_RELAUNCH_AGENT="$agent_id" timeout 30 php -d display_errors=0 -r '
        $_SERVER["DOCUMENT_ROOT"]="/usr/local/emhttp";
        require_once "/usr/local/emhttp/plugins/unraid-aicliagents/src/includes/AICliAgentsManager.php";
        exit(\AICliAgents\Services\UpgradeRelaunchService::activationPending(
            (string)getenv("AICLI_RELAUNCH_AGENT")
        ) ? 0 : 1);
    ' ) >/dev/null 2>&1
    # Ended by the time limit (124, or 137 after a kill): no answer. Say "pending", so the job is not dropped.
    case "$?" in 0|124|137) return 0 ;; *) return 1 ;; esac
}

_relaunch_pending_agent_upgrade() {
    local agent_id="$1"
    case "$agent_id" in ''|*[!a-z0-9-]*) return 1 ;; esac
    [ "$(command -v php)" ] || return 1

    ( [ -n "${SUP_LOCK_FD:-}" ] && exec {SUP_LOCK_FD}>&- 2>/dev/null
      AICLI_RELAUNCH_AGENT="$agent_id" php -d display_errors=0 -r '
        $_SERVER["DOCUMENT_ROOT"]="/usr/local/emhttp";
        require_once "/usr/local/emhttp/plugins/unraid-aicliagents/src/includes/AICliAgentsManager.php";
        $agent = (string)getenv("AICLI_RELAUNCH_AGENT");
        $hasClosedSet = \AICliAgents\Services\UpgradeRelaunchService::hasPendingAgentUpgrade($agent);
        $hasPending   = \AICliAgents\Services\UpgradeRelaunchService::hasPendingActivation($agent);
        if (!$hasClosedSet && !$hasPending) exit(0);
        // 2026-09-03 wedge: the manifest is written at session-close time, so it
        // exists while install-bg is still running. Consuming it then relaunches
        // the closed set onto the OLD binary mid-install and strands the upgrade
        // at 99%. Leave the manifest for the post-install activation instead.
        if (\AICliAgents\Services\UpgradeRelaunchService::activationBlocked($agent)) {
            \AICliAgents\Services\LifecycleLogService::log(
                \AICliAgents\Services\LifecycleLogService::LEVEL_INFO,
                "supervisor", "upgrade_activation_deferred_install_running",
                ["agent" => $agent]
            );
            exit(0);
        }
        // The mount succeeded, so the newest layer is live now. Relaunch the
        // closed set when there is one, then publish 100% exactly once and clear
        // the pending-activation record (UPGRADE_ACTIVATION_WITHOUT_CLOSED_SET.md:
        // an upgrade that closed nothing has nothing to relaunch but still needs
        // this completion — it finishes the tray entry parked in `waiting`).
        if ($hasClosedSet) {
            $result = \AICliAgents\Services\UpgradeRelaunchService::relaunchClosedSet($agent);
            \AICliAgents\Services\LifecycleLogService::log(
                \AICliAgents\Services\LifecycleLogService::LEVEL_INFO,
                "installer", "deferred_upgrade_relaunch_complete",
                ["agent"=>$agent, "relaunched"=>$result["relaunched"], "skipped"=>$result["skipped"]]
            );
        }
        \AICliAgents\Services\UpgradeRelaunchService::completeActivation($agent);
    ' ) 2>/dev/null
}

# #71: start safely queued upgrades only after all sessions have closed on
# their own. Run in a subshell and close the supervisor lifetime lock there so
# a spawned install job can never inherit and pin the singleton lock.
_check_queued_agent_upgrades() {
    [ "$(command -v php)" ] || return 0
    (
        if [ -n "${SUP_LOCK_FD:-}" ]; then
            exec {SUP_LOCK_FD}>&-
        fi
        timeout 15 php -d display_errors=0 -r '
            $_SERVER["DOCUMENT_ROOT"]="/usr/local/emhttp";
            require_once "/usr/local/emhttp/plugins/unraid-aicliagents/src/includes/AICliAgentsManager.php";
            \AICliAgents\Services\PendingAgentUpgradeService::processAllReady();
            \AICliAgents\Services\WhenStoppedQueue::processReady();
            \AICliAgents\Services\ArchiveRuleService::tick();
        ' >/dev/null 2>&1
    ) || true
}

# Self-heal the crash window between install-bg retaining a manifest and
# enqueuing its activation job. A stable job id plus queue/retry checks makes
# this idempotent; mount_busy retries live in the supervisor retry pen.
# 2026-09-03 wedge: a manifest also exists while its install-bg is still
# RUNNING (it is written at session-close time). activationBlocked() filters
# those out so a live install is never mistaken for crash residue — enqueueing
# activation then relaunches the closed set onto the old binary mid-install.
_check_pending_agent_upgrades() {
    [ "$(command -v php)" ] || return 0
    local ids
    ids="$(if [ -n "${SUP_LOCK_FD:-}" ]; then exec {SUP_LOCK_FD}>&-; fi
        timeout 30 php -d display_errors=0 -r '
        $_SERVER["DOCUMENT_ROOT"]="/usr/local/emhttp";
        require_once "/usr/local/emhttp/plugins/unraid-aicliagents/src/includes/AICliAgentsManager.php";
        // Closed-set manifests, plus pending-activation records without a closed
        // set (UPGRADE_ACTIVATION_WITHOUT_CLOSED_SET.md). The reconcile completes
        // any record whose layer is already live instead of queueing a mount
        // that a live session would make defer forever.
        $ids = \AICliAgents\Services\UpgradeRelaunchService::pendingAgentIds();
        foreach (\AICliAgents\Services\UpgradeRelaunchService::reconcilePendingActivations() as $id) $ids[] = $id;
        foreach (array_values(array_unique($ids)) as $id) {
            if (\AICliAgents\Services\UpgradeRelaunchService::activationBlocked($id)) continue;
            echo $id, PHP_EOL;
        }
    ' 2>/dev/null)"
    [ -n "$ids" ] || return 0

    local id safe job_id
    while IFS= read -r id; do
        case "$id" in ''|*[!a-z0-9-]*) continue ;; esac
        safe="${id//[^A-Za-z0-9._-]/_}"
        job_id="upgrade-agent-$safe"
        [ -f "$JOB_RETRY_DIR/${job_id}.retry" ] && continue
        # #350: a halted activation waits for a session close or a new install.
        [ "$(_ua_state_get "$job_id" halted)" = "1" ] && continue
        if ls "$QUEUE_DIR"/*_agent_${safe}_mount.req >/dev/null 2>&1; then
            continue
        fi
        queue_enqueue 1 agent "$id" mount upgrade_relaunch "" "$job_id" >/dev/null 2>&1 || true
    done <<< "$ids"
}

# #86: browser-independent restart of saved drawer workspaces. The PHP service
# owns the grace period, upgrade barriers and bounded retry state.
_check_saved_workspace_restarts() {
    [ "$(command -v php)" ] || return 0
    local reconciler="/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/supervisor/reconcile-autolaunch.php"
    [ -f "$reconciler" ] || return 0
    (
        if [ -n "${SUP_LOCK_FD:-}" ]; then
            exec {SUP_LOCK_FD}>&-
        fi
        timeout 20 php -d display_errors=0 "$reconciler" >/dev/null 2>&1
    ) || true
}

# docs/specs/EVENT_FIRST_RECONCILIATION.md "Rules for the supervisor tick":
# a 30 s sweep runs ActivityService::sweep() through a PHP child (same pattern
# as _check_saved_workspace_restarts above) — the watchdog (stall/timeout/
# done-pruning), the orphan storage-job finish, and the stale install-marker
# reap now all run with no browser open at all. Rate-limited with a last-run
# epoch, like _relay_drain_tick; bounded with `timeout` so it can never stall
# the work tick.
# FEATURE_SWITCHES.md (#1010): is a feature switch of the plugin config on? A switch that is on today stays on when its key is
# absent or anything but 0, so an older config file keeps today's behaviour. It reads the config file on each call (a tick that
# is rate-limited calls this only after its rate check). Usage: _feature_switch_on relay_enabled
_feature_switch_on() {
    local key="$1" cfg="${AICLI_CONFIG_FILE:-${PLUGIN_BASE}/unraid-aicliagents.cfg}" v=""
    [ -r "$cfg" ] || return 0
    v="$(grep -E "^${key}=" "$cfg" 2>/dev/null | tail -1)"
    v="${v#*=}"; v="${v//[\"\' ]/}"; v="${v%$'\r'}"
    [ "$v" != "0" ]
}

_ACTIVITY_SWEEP_LAST=0
_activity_sweep_tick() {
    [ "$(command -v php)" ] || return 0
    local now; now=$(date +%s)
    [ $(( now - _ACTIVITY_SWEEP_LAST )) -ge 30 ] || return 0
    _ACTIVITY_SWEEP_LAST="$now"
    local sweeper="/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/supervisor/activity-sweep.php"
    [ -f "$sweeper" ] || return 0
    (
        if [ -n "${SUP_LOCK_FD:-}" ]; then
            exec {SUP_LOCK_FD}>&-
        fi
        timeout 20 php -d display_errors=0 "$sweeper" >/dev/null 2>&1
    ) || true
}

# SECRET_GUARD.md (#1017): check whether any live home is due for a redaction
# sweep. The PHP service applies the configured per-home interval and settings.
# The sweep runs in the BACKGROUND (#1062), like the agent generation sweep. Run
# inline, it held the work loop for up to 25 s per tick, so a queued job was not
# picked up within 20 s (release-gate smoke 49). A home that needed more than
# 25 s was killed every time, never advanced its interval, and was swept again
# 30 s later. The outer time limit follows the configured sweep deadline, with
# 30 s of margin. A sweep still running when the next one is due is
# skipped; runDueSweep also refuses a second run with its own lock.
_SECRET_GUARD_SWEEP_LAST=0
_SECRET_GUARD_SWEEP_PID=""
_secret_guard_sweep_tick() {
    [ "$(command -v php)" ] || return 0
    local now; now=$(date +%s)
    [ $(( now - _SECRET_GUARD_SWEEP_LAST )) -ge 30 ] || return 0
    if [ -n "$_SECRET_GUARD_SWEEP_PID" ] && kill -0 "$_SECRET_GUARD_SWEEP_PID" 2>/dev/null; then
        return 0
    fi
    _SECRET_GUARD_SWEEP_LAST="$now"
    local sweeper="${AICLI_SECRET_GUARD_SWEEPER:-/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/storage/secret-guard.php}"
    [ -f "$sweeper" ] || return 0
    # #1214: the one launcher of the sweep. It sets the lowest CPU and I/O priority (docs/specs/SECRET_GUARD.md, "Sweep speed").
    local runner="${AICLI_SECRET_GUARD_RUNNER:-$(dirname "$sweeper")/secret-guard-sweep.sh}"
    [ -f "$runner" ] || runner="/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/storage/secret-guard-sweep.sh"
    [ -f "$runner" ] || return 0
    local sweep_limit sweep_timeout
    sweep_limit="$(_secret_guard_limit_seconds sweep "$sweeper")"
    sweep_timeout=$((sweep_limit + 30))
    # The subshell closes the lock fd, then REPLACES itself with the sweep (exec).
    # Without exec it stayed a copy of the supervisor (same command line) for the
    # whole sweep, so a process count of the supervisor saw a third instance
    # (release-gate smoke 118, 21 Nov 2026).
    (
        if [ -n "${SUP_LOCK_FD:-}" ]; then
            exec {SUP_LOCK_FD}>&-
        fi
        exec timeout "$sweep_timeout" bash "$runner" "$sweeper" >/dev/null 2>&1
    ) >/dev/null 2>&1 &
    _SECRET_GUARD_SWEEP_PID=$!
    return 0
}

# SCHEDULED_CONTINUE.md (#234): fire due scheduled Continues. Same 30s cadence and
# lock-drop + timeout wrapper as _activity_sweep_tick (never stall the queue).
_SCHEDULED_CONTINUE_LAST=0
_scheduled_continue_tick() {
    [ "$(command -v php)" ] || return 0
    _feature_switch_on scheduled_continue_enabled || return 0   # FEATURE_SWITCHES.md (#1010)
    local now; now=$(date +%s)
    [ $(( now - _SCHEDULED_CONTINUE_LAST )) -ge 30 ] || return 0
    _SCHEDULED_CONTINUE_LAST="$now"
    local ticker="/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/supervisor/scheduled-continue.php"
    [ -f "$ticker" ] || return 0
    (
        if [ -n "${SUP_LOCK_FD:-}" ]; then
            exec {SUP_LOCK_FD}>&-
        fi
        timeout 20 php -d display_errors=0 "$ticker" >/dev/null 2>&1
    ) || true
}

# CODEX_REMOTE_APP.md R14 (#974): the self-check of the ChatGPT Remote device keys. It runs at once when the supervisor
# starts (the first tick) and then every 60 s. It removes a key whose restrict or forced command is missing, for example
# after Unraid rebuilt the root key list. Same lock-drop + timeout wrapper as _spawn_sweep_tick.
_CODEX_REMOTE_SELFCHECK_LAST=0
_codex_remote_selfcheck_tick() {
    [ "$(command -v php)" ] || return 0
    local now; now=$(date +%s)
    [ $(( now - _CODEX_REMOTE_SELFCHECK_LAST )) -ge 60 ] || return 0
    _CODEX_REMOTE_SELFCHECK_LAST="$now"
    local ctl="/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/codex-remote-ctl.php"
    [ -f "$ctl" ] || return 0
    (
        if [ -n "${SUP_LOCK_FD:-}" ]; then
            exec {SUP_LOCK_FD}>&-
        fi
        timeout 45 php -d display_errors=0 "$ctl" selfcheck >/dev/null 2>&1
    ) || true
}

# AGENT_SPAWN_WORKSPACE.md R14: close each helper workspace that reported its task, once its pane is idle.
# Same 30 s cadence and lock-drop + timeout wrapper as _scheduled_continue_tick.
_SPAWN_SWEEP_LAST=0
_spawn_sweep_tick() {
    [ "$(command -v php)" ] || return 0
    local now; now=$(date +%s)
    [ $(( now - _SPAWN_SWEEP_LAST )) -ge 30 ] || return 0
    _SPAWN_SWEEP_LAST="$now"
    local sweeper="/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/supervisor/spawn-sweep.php"
    [ -f "$sweeper" ] || return 0
    (
        if [ -n "${SUP_LOCK_FD:-}" ]; then
            exec {SUP_LOCK_FD}>&-
        fi
        # #1216: lowest CPU and disk priority; the sweep returns early when nothing is due.
        _low=""
        command -v nice >/dev/null 2>&1 && _low="nice -n 19"
        command -v ionice >/dev/null 2>&1 && _low="$_low ionice -c3"
        # shellcheck disable=SC2086
        timeout 60 $_low php -d display_errors=0 "$sweeper" >/dev/null 2>&1
    ) || true
}

# AGENT_BACKGROUND_JOBS.md (#1076): dispatch queued CI jobs from the host context,
# reconcile durable job records and deliver notices only after TmuxService's
# readiness check. The child drops the supervisor lock and has a hard limit so
# job recovery never stalls this tick.
_BACKGROUND_JOBS_LAST=0
_background_jobs_tick() {
    [ "$(command -v php)" ] || return 0
    local now; now=$(date +%s)
    [ $(( now - _BACKGROUND_JOBS_LAST )) -ge 15 ] || return 0
    _BACKGROUND_JOBS_LAST="$now"
    local worker="/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/supervisor/background-jobs.php"
    [ -f "$worker" ] || return 0
    (
        if [ -n "${SUP_LOCK_FD:-}" ]; then
            exec {SUP_LOCK_FD}>&-
        fi
        timeout 20 php -d display_errors=0 "$worker" >/dev/null 2>&1
    ) || true
}

# STAY_LOGGED_IN.md (#1506): end stay-logged-in logins whose time is over. Runs at most once a minute, and only when the list file exists.
_STAY_LOGIN_LAST=0
_stay_login_tick() {
    [ "$(command -v php)" ] || return 0
    local now; now=$(date +%s)
    [ $(( now - _STAY_LOGIN_LAST )) -ge 60 ] || return 0
    local list="${AICLI_STATE_ROOT:-$STATUS_DIR}/stay-login.json"
    [ -f "$list" ] || return 0
    _STAY_LOGIN_LAST="$now"
    local worker="/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/supervisor/stay-login.php"
    [ -f "$worker" ] || return 0
    (
        if [ -n "${SUP_LOCK_FD:-}" ]; then
            exec {SUP_LOCK_FD}>&-
        fi
        timeout 30 php -d display_errors=0 "$worker" >/dev/null 2>&1
    ) || true
}

# SCHEDULED_CONTINUE.md / Forgejo #288: inspect every running terminal for a
# verified provider quota message, not only the browser's selected workspace.
# The PHP service has its own last-poll guard as well, so a duplicate wake or a
# second supervisor invocation cannot turn this into a faster capture loop.
_QUOTA_DETECT_LAST=0
_quota_detect_tick() {
    [ "$(command -v php)" ] || return 0
    # FEATURE_SWITCHES.md (#1010): with the switch off nothing reads a terminal. The queue of held input is still drained
    # (NOTEBOOK_COMMENT_DELIVERY.md R7: Notebook comments wait in it), so the worker runs with --drain-only.
    local drain_only=""
    _feature_switch_on quota_detection_enabled || drain_only="--drain-only"
    local now; now=$(date +%s)
    [ $(( now - _QUOTA_DETECT_LAST )) -ge 30 ] || return 0
    _QUOTA_DETECT_LAST="$now"
    local detector="/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/supervisor/quota-detect.php"
    [ -f "$detector" ] || return 0
    (
        if [ -n "${SUP_LOCK_FD:-}" ]; then
            exec {SUP_LOCK_FD}>&-
        fi
        timeout 20 php -d display_errors=0 "$detector" $drain_only >/dev/null 2>&1
    ) || true
}

# ---------------------------------------------------------------------------
# Superseded agent version sweep (SIDE_BY_SIDE_AGENT_INSTALLS.md Phase 3, R4)
# ---------------------------------------------------------------------------
# Since Phase 3 an agent upgrade leaves the previous version mounted for as long
# as a session is still running it. op_mount sweeps on every activation and on
# every launch of an already-current agent, which covers the common case — but
# both of those need SOMETHING to happen. A box where the last workspace of an
# upgraded agent is closed and nothing is opened afterwards would hold that
# version's overlay and its writable layer indefinitely, and on this hardware
# that is 255-450 MB of a flash device with roughly 6 GB free.
#
# So the supervisor sweeps too, every 5 minutes, with no browser open and
# nothing else happening. The sweep only ever releases a version that no live
# process names, so an idle tick on a healthy box does nothing and costs one
# /proc scan per installed agent.
_AGENT_GEN_SWEEP_LAST=0
_AGENT_GEN_SWEEP_PID=""
# The sweep runs in the BACKGROUND (2026-09-24). Since #318 it also covers
# plain-folder agents, whose release step is a real umount with its own
# timeout, and it scans /proc once per agent. Run inline, the first sweep —
# which fires on the first tick after a supervisor start — held the work loop
# long enough that a queued job was not picked up within 20 s (release-gate
# smoke 49, twice). A sweep still running when the next one is due is skipped.
_agent_generation_sweep_tick() {
    local now; now=$(date +%s)
    [ $(( now - _AGENT_GEN_SWEEP_LAST )) -ge 300 ] || return 0
    if [ -n "$_AGENT_GEN_SWEEP_PID" ] && kill -0 "$_AGENT_GEN_SWEEP_PID" 2>/dev/null; then
        return 0
    fi
    _AGENT_GEN_SWEEP_LAST="$now"
    _agent_generation_sweep_run &
    _AGENT_GEN_SWEEP_PID=$!
    return 0
}

_agent_generation_sweep_run() {
    # A background child must not keep the supervisor's singleton lock alive.
    [ -n "${SUP_LOCK_FD:-}" ] && exec {SUP_LOCK_FD}>&- 2>/dev/null

    declare -f aicli_gc_agent_generations >/dev/null 2>&1 || return 0
    declare -f agent_base >/dev/null 2>&1 || return 0

    local versions_root agent_dir agent_id persist seen=" "
    versions_root="$(agent_base)/.versions"
    persist="$(agent_persist_path 2>/dev/null)" || return 0
    [ -n "$persist" ] || return 0

    # 2026-09-24 (#318): a plain-directory agent on the old layout has version
    # directories on flash but no agents/.versions/<id> yet; list both roots.
    for agent_dir in "$versions_root"/*/ "$persist/passthrough/agents/.versions"/*/; do
        [ -d "$agent_dir" ] || continue
        agent_id="$(basename -- "${agent_dir%/}")"
        case "$agent_id" in .*) continue ;; esac
        case "$seen" in *" $agent_id "*) continue ;; esac
        seen="$seen$agent_id "
        # Called directly, in THIS shell. `timeout bash -c '...'` would start a
        # new shell with none of these functions defined: it would exit 127 and,
        # with the failure swallowed, the sweep would quietly never run. The
        # umount inside the reaper carries its own timeout instead, which is the
        # only step that can block.
        aicli_gc_agent_generations "$agent_id" "$persist" 0 >/dev/null 2>&1 || true
    done

    # #338 (SIDE_BY_SIDE_AGENT_INSTALLS.md "2026-09-26 — #338 agent layer
    # retention", migration 2): the one-time consolidation of an IDLE layered
    # agent's long stack into one base. At most one agent per sweep — each is a
    # full package write — and a failed one waits 6 hours before it is tried
    # again (aicli_agent_rebase_wanted reads the marker).
    declare -f aicli_agent_rebase_wanted >/dev/null 2>&1 || return 0
    # Smallest package first (the largest layer of its stack estimates it), so
    # each pack frees room for the next; storagectl itself refuses a pack whose
    # base would not fit (exit 2, reason no_space) — that is not a failure.
    local due="" est rc f b
    for agent_dir in "$versions_root"/*/; do
        [ -d "$agent_dir" ] || continue
        agent_id="$(basename -- "${agent_dir%/}")"
        case "$agent_id" in .*) continue ;; esac
        aicli_agent_rebase_wanted "$agent_id" "$persist" >/dev/null 2>&1 || continue
        est=0
        for f in "$persist"/agent_"${agent_id}"_*.sqsh; do
            [ -f "$f" ] || continue
            b="$(stat -c '%s' "$f" 2>/dev/null || echo 0)"
            [ "$b" -gt "$est" ] 2>/dev/null && est="$b"
        done
        due="$due$est $agent_id"$'\n'
    done
    agent_id="$(printf '%s' "$due" | grep . | sort -n | head -1 | awk '{print $2}')"
    [ -n "$agent_id" ] || return 0
    timeout 1800 bash "${STORAGE_DIR}/storagectl.sh" rebase --type agent --id "$agent_id" --persist "$persist" >/dev/null 2>&1
    rc=$?
    if [ "$rc" -ne 0 ] && [ "$rc" -ne 2 ]; then
        touch "${MOUNT_ROOT}/.agent_rebase_failed_${agent_id}" 2>/dev/null || true
    fi
    return 0
}

# ---------------------------------------------------------------------------
# Relay DM re-drain — deliver any deferred direct-message notice to live sessions
# ---------------------------------------------------------------------------
# The plugin queues a Relay DM notice when the recipient pane is mid-decision (a
# menu / unsent input), then re-delivers it on the drawer poll. That poll only
# runs while a Manager browser tab is FOCUSED — background tabs throttle their
# timers — so a notice to a live but backgrounded workspace waited until the user
# opened it. This server-side tick re-drains regardless of any browser.
# docs/specs/EVENT_FIRST_RECONCILIATION.md 1b.7: rate-limited to the tick rate
# (5 s) while any pending queue file exists, 30 s otherwise — enqueuePendingRelay
# also wakes the supervisor on arrival, so this cadence is the backstop, not the
# only path to a fast drain. Runs the plugin's own relay-agent.php drain-all
# (readiness-gated per session); best-effort with a hard timeout so it can
# NEVER stall the work tick.

# _relay_pending_exists — true when at least one session has a non-empty
# deferred-relay queue file. Mirrors TmuxService::relayPendingDir(): a
# per-user path under AICLI_RELAY_STATE_DIR when the test/CLI hook is set,
# else a glob across every user's own relay/pending dir (this box is normally
# single-tenant, but the glob costs nothing when there is only one match).
_relay_pending_exists() {
    local f
    if [ -n "${AICLI_RELAY_STATE_DIR:-}" ]; then
        for f in "${AICLI_RELAY_STATE_DIR}"/pending/*.json "${AICLI_RELAY_STATE_DIR}"/pending/*.continue; do
            [ -f "$f" ] && return 0
        done
        return 1
    fi
    # #791: a *.continue marker (a continue message that stayed unsent) also needs the 5 s cadence.
    for f in "${MOUNT_ROOT}"/work/*/home/relay/pending/*.json "${MOUNT_ROOT}"/work/*/home/relay/pending/*.continue; do
        [ -f "$f" ] && return 0
    done
    return 1
}

_RELAY_DRAIN_LAST=0
_relay_drain_tick() {
    [ "$(command -v php)" ] || return 0
    _feature_switch_on relay_enabled || return 0   # FEATURE_SWITCHES.md (#1010)
    local now interval; now=$(date +%s); interval=30
    _relay_pending_exists && interval=5
    [ $(( now - _RELAY_DRAIN_LAST )) -ge "$interval" ] || return 0
    _RELAY_DRAIN_LAST="$now"
    # #1470: the lock fd is closed for the child (a child that lives on keeps the lock after a stop).
    (
        if [ -n "${SUP_LOCK_FD:-}" ]; then exec {SUP_LOCK_FD}>&-; fi
        timeout 20 php -d display_errors=0 \
            "/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/relay-agent.php" drain-all \
            >/dev/null 2>&1
    ) || true
}

# Person prompts have their own queue and sender. This tick never passes prompt
# text to a Relay notice adapter. The queue marks work without storing text in
# the marker, so the supervisor can wake it every 5 seconds while it is pending.
_person_prompt_queue_pending() {
    local f
    for f in "${MOUNT_ROOT}/web-chat-queue/pending/"*.work; do
        [ -f "$f" ] && [ ! -L "$f" ] && return 0
    done
    return 1
}

_PERSON_PROMPT_QUEUE_LAST=0
_person_prompt_queue_tick() {
    [ "$(command -v php)" ] || return 0
    _person_prompt_queue_pending || return 0
    local now; now=$(date +%s)
    [ $(( now - _PERSON_PROMPT_QUEUE_LAST )) -ge 5 ] || return 0
    _PERSON_PROMPT_QUEUE_LAST="$now"
    # #1470: the lock fd is closed for the child.
    (
        if [ -n "${SUP_LOCK_FD:-}" ]; then exec {SUP_LOCK_FD}>&-; fi
        timeout 20 php -d display_errors=0 \
            "/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/person-prompt-queue.php" drain-all \
            >/dev/null 2>&1
    ) || true
}

# ---------------------------------------------------------------------------
# Relay linked boxes — send each peer's outbox, refresh hello + contacts
# ---------------------------------------------------------------------------
# docs/specs/RELAY_LINKED_BOXES.md §3. Does nothing until a box is paired: the
# peer file on flash holds no "peer_" row. Network calls can take up to 10 s
# each, so the sync runs in the background with a hard timeout, and a new run
# starts only when the previous one has ended. It never stalls the work tick.
_RELAY_PEER_LAST=0
_RELAY_PEER_PID=""
_relay_peer_tick() {
    [ "$(command -v php)" ] || return 0
    _feature_switch_on relay_enabled || return 0   # FEATURE_SWITCHES.md (#1010)
    # #1009: the file is in the flash data folder; an install that is not migrated yet has it at the old path.
    local peers="${AICLI_RELAY_PEERS_FILE:-${PLUGIN_BASE}/data/relay-peers.json}"
    [ -n "${AICLI_RELAY_PEERS_FILE:-}" ] || [ -e "$peers" ] || peers="${PLUGIN_BASE}/relay-peers.json"
    [ -s "$peers" ] || return 0
    grep -q '"peer_' "$peers" 2>/dev/null || return 0
    local now; now=$(date +%s)
    [ $(( now - _RELAY_PEER_LAST )) -ge 15 ] || return 0
    if [ -n "$_RELAY_PEER_PID" ] && kill -0 "$_RELAY_PEER_PID" 2>/dev/null; then return 0; fi
    _RELAY_PEER_LAST="$now"
    # #1470: the lock fd is closed for the child (it runs up to 60 s in the background).
    (
        if [ -n "${SUP_LOCK_FD:-}" ]; then exec {SUP_LOCK_FD}>&-; fi
        exec timeout 60 php -d display_errors=0 \
            "/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/relay-agent.php" peer-sync \
            >/dev/null 2>&1
    ) >/dev/null 2>&1 &
    _RELAY_PEER_PID=$!
}

# ---------------------------------------------------------------------------
# Relay orphan sweep (#546) — every 10 minutes
# ---------------------------------------------------------------------------
# A closed session's Relay subscription used to live until the next reboot and
# kept a ghost contact in the list. relay-agent.php sweep-orphans removes only a
# subscription that is older than 10 minutes, has no workspace, no live process,
# no topic-owner role, no remote client and no message history. Message history
# is never touched. Runs detached with a hard timeout.
_RELAY_SWEEP_LAST=0
_RELAY_SWEEP_PID=""
_relay_sweep_tick() {
    [ "$(command -v php)" ] || return 0
    local now; now=$(date +%s)
    [ $(( now - _RELAY_SWEEP_LAST )) -ge 600 ] || return 0
    if [ -n "$_RELAY_SWEEP_PID" ] && kill -0 "$_RELAY_SWEEP_PID" 2>/dev/null; then return 0; fi
    _RELAY_SWEEP_LAST="$now"
    # #1470: the lock fd is closed for the child. This sweep runs on the first tick of EVERY supervisor
    # start, so a child that kept the lock open blocked the start that followed a stop.
    (
        if [ -n "${SUP_LOCK_FD:-}" ]; then exec {SUP_LOCK_FD}>&-; fi
        exec timeout 60 php -d display_errors=0 \
            "/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/relay-agent.php" sweep-orphans \
            >/dev/null 2>&1
    ) >/dev/null 2>&1 &
    _RELAY_SWEEP_PID=$!
}

# ---------------------------------------------------------------------------
# Relay HTTP listener ownership audit (#331)
# ---------------------------------------------------------------------------
# A listener from an older plugin generation kept 0.0.0.0:8237 open for 8 days
# on .4 while the setting said "off", because only the listener named in the
# pidfile was ever stopped. Every 30 s, relay-http-up.sh audit scans /proc for
# this plugin's relay-http-server.php processes (any generation) and stops each
# one that is not the current, wanted listener. It is bash only: with no
# listener running it is one /proc scan. #337: when the listener is turned on
# and none runs (it crashed, or someone stopped it), the audit starts it again,
# detached, and logs the restart; a failed restart backs off for 5 minutes.
# Exit 4 means the wanted state is not known yet (first tick after a boot or an
# update from an older version), so the PHP reconcile reads the settings once
# and records it. The lock fd is dropped first, as in
# _check_saved_workspace_restarts; the spawn helper also closes every other
# inherited fd, so a listener this starts holds none of the supervisor's.
_RELAY_HTTP_AUDIT_LAST=0
_relay_http_audit_tick() {
    local now; now=$(date +%s)
    [ $(( now - _RELAY_HTTP_AUDIT_LAST )) -ge 30 ] || return 0
    _RELAY_HTTP_AUDIT_LAST="$now"
    local up="${AICLI_RELAY_HTTP_UP_SCRIPT:-/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/relay-http-up.sh}"
    [ -f "$up" ] || return 0
    (
        if [ -n "${SUP_LOCK_FD:-}" ]; then
            exec {SUP_LOCK_FD}>&-
        fi
        timeout 20 bash "$up" audit >/dev/null 2>&1
        if [ "$?" = "4" ] && command -v php >/dev/null 2>&1; then
            timeout 30 php -d display_errors=0 \
                "/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/relay-agent.php" http-listener-reconcile \
                >/dev/null 2>&1
        fi
    ) || true
}

# RESPONSIVE_PRIORITY.md R4: keep the terminal responsive. Every 300 s (and on the first
# tick after the supervisor starts) run priority.sh auto. It does nothing when the setting
# is off. Unraid restarts nginx and php-fpm on some settings changes, and the new processes
# start at nice 0, so the raise has to be repeated. Never blocks the tick: the lock fd is
# closed for the child and `timeout` bounds it.
_PRIORITY_LAST=0
_priority_tick() {
    local now interval="${AICLI_PRIORITY_INTERVAL:-300}" script
    now="$(date +%s)"
    [ $(( now - _PRIORITY_LAST )) -ge "$interval" ] || return 0
    _PRIORITY_LAST="$now"
    script="${AICLI_PRIORITY_SH:-$(dirname "$SCRIPT_PATH")/../priority.sh}"
    [ -f "$script" ] || return 0
    (
        [ -n "${SUP_LOCK_FD:-}" ] && exec {SUP_LOCK_FD}>&-
        timeout 30 bash "$script" auto >/dev/null 2>&1
    ) || true
}

# ---------------------------------------------------------------------------
# AGENT_TEMP_FOLDER.md R16 (#1585): every 300 s look how full the memory disk "/" is. The script warns the person and the
# workspace. It runs in the background and has a time limit, so a slow measure never blocks the tick.
_RAM_DISK_LAST=0
_ram_disk_tick() {
    local now interval="${AICLI_RAM_DISK_INTERVAL:-300}" script
    now="$(date +%s)"
    [ $(( now - _RAM_DISK_LAST )) -ge "$interval" ] || return 0
    _RAM_DISK_LAST="$now"
    script="${AICLI_RAM_DISK_PHP:-$(dirname "$SCRIPT_PATH")/ram-disk-check.php}"
    [ -f "$script" ] || return 0
    (
        [ -n "${SUP_LOCK_FD:-}" ] && exec {SUP_LOCK_FD}>&-
        nice -n 19 timeout 60 php -d log_errors=0 "$script" >/dev/null 2>&1 &
    ) || true
}

# ---------------------------------------------------------------------------
# _backend_migration_active — report whether engine conversion owns storage.
_backend_migration_active() {
    local status_file="${AICLI_BACKEND_MIGRATE_STATUS:-${AICLI_STATE_ROOT:-$STATUS_DIR}/backend-migration-status.json}"
    [ -f "$status_file" ] || return 1
    # The status writer puts these fields first in a single-line JSON object.
    # Read them directly so the supervisor does not depend on jq.
    local status phase
    status="$(sed -n '1s/^{[[:space:]]*"status"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p' "$status_file" 2>/dev/null)"
    phase="$(sed -n '1s/^{[[:space:]]*"status"[[:space:]]*:[[:space:]]*"[^"]*"[[:space:]]*,[[:space:]]*"phase"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p' "$status_file" 2>/dev/null)"
    case "$status:$phase" in
        queued:*|running:*|*:rolling_back) return 0 ;;
        *) return 1 ;;
    esac
}

# Work loop — one iteration, called every tick
# ---------------------------------------------------------------------------
_work_tick() {
    # #1002: a new tick id empties the per-tick memos (home ids, storagectl status).
    _TICK_ID=$(( ${_TICK_ID:-0} + 1 ))

    # Step 0 (storm guard): re-assert the pidfile if it was lost or stolen, so the
    # pidfile-based backstop always sees us and never respawn-storms the supervisor.
    _ensure_pidfile

    # Step 0a (Bug #757): respawn the heartbeat if it died — otherwise the main
    # loop stays alive but $TICKFILE goes stale and the box looks supervisor-less.
    if [ -n "${_HEARTBEAT_PID:-}" ] && ! _pid_alive "$_HEARTBEAT_PID" 2>/dev/null; then
        _run_heartbeat &
        _HEARTBEAT_PID="$!"
        log_warn "Heartbeat process died — respawned (pid $_HEARTBEAT_PID)."
        lifecycle_log "warn" "supervisor" "heartbeat_respawned" "{\"pid\":$_HEARTBEAT_PID}" 2>/dev/null || true
    fi

    # Step 0: Check for wedged child (watchdog)
    _watchdog_check_child

    # A global storage-engine migration owns the entity data until it completes.
    # Keep the supervisor's storage passes parked while its status is queued or
    # running; a queued job stays in place and runs on a later tick.
    local backend_migration_active=0
    _backend_migration_active && backend_migration_active=1

    # Step 1: Reconcile manifest with filesystem (unconditional, every tick)
    if [ "$backend_migration_active" -eq 0 ]; then
        _op_reconcile
    fi

    # Step 1a (#71): admit non-destructive queued upgrades at a session-free
    # boundary. This raises the install barrier before its second empty check.
    if [ "$backend_migration_active" -eq 0 ]; then
        _check_queued_agent_upgrades
    fi

    # Step 1b (#72): ensure every retained agent-upgrade closed set has one
    # backoff-managed activation job, even if install-bg crashed after writing it.
    if [ "$backend_migration_active" -eq 0 ]; then
        _check_pending_agent_upgrades
    fi

    # Step 1c (#86): recreate crashed saved workspaces without needing a browser.
    _check_saved_workspace_restarts

    # Step 1d: EVENT_FIRST_RECONCILIATION.md — the activity watchdog sweep,
    # rate-limited to 30 s internally, runs with no browser open.
    _activity_sweep_tick
    _secret_guard_sweep_tick
    _scheduled_continue_tick
    _quota_detect_tick
    _spawn_sweep_tick
    _background_jobs_tick
    _stay_login_tick
    _codex_remote_selfcheck_tick

    # Step 1d2: #392 — keep the system log on flash (acts every 300 s).
    declare -f _syslog_keep_tick >/dev/null 2>&1 && { _syslog_keep_tick || true; }

    # Step 1d3: #393 — warn when the boot disk fills (acts every 300 s).
    declare -f _pool_space_tick >/dev/null 2>&1 && { _pool_space_tick || true; }

    # Step 1d4: RESPONSIVE_PRIORITY.md — keep the terminal responsive (acts every 300 s, only when the setting is on).
    _priority_tick
    _ram_disk_tick

    # Refresh after the non-storage checks. A migration can be queued while
    # those checks run, so do not start any storage pass from a stale reading.
    if [ "$backend_migration_active" -eq 0 ] && _backend_migration_active; then
        backend_migration_active=1
    fi

    # Step 1e: SIDE_BY_SIDE_AGENT_INSTALLS.md Phase 3 — release superseded agent
    # versions once nothing is running them, rate-limited to 5 min internally.
    if [ "$backend_migration_active" -eq 0 ]; then
        _agent_generation_sweep_tick
    fi

    # Step 2: Check dirty-pressure thresholds (may enqueue bakes)
    if [ "$backend_migration_active" -eq 0 ]; then
        _check_dirty_pressure

        # Step 3: Check schedule trigger (may enqueue bakes)
        _check_schedule_trigger

        # Step 3b: Phase 5 — homes-only policy-driven consolidate enqueue (replaces the
        # old count>=5 PHP trigger). Enqueues a consolidate when storagectl recommends it.
        _check_consolidate_policy

        # Step 3c: WP #1262 (#6) — force-reclaim escalation. When a home is busy AND
        # consolidation is recommended (so the Step-3b consolidate keeps deferring on
        # the live session), arm a user-warned countdown; at the deadline force-close
        # the home's sessions so it reaches idle and the deferred consolidate runs.
        _check_force_reclaim_escalation

        # Step 3c2: OP#1381 — overlay-free early-resume. Pull any parked USER
        # consolidate/bake retry forward to now if its entity overlay has gone idle,
        # so the _check_job_retries below matures it THIS tick (the moment the
        # workspace closed) instead of waiting out the backoff. The backoff timer in
        # _check_job_retries remains the safety net for a still-busy entity.
        _check_deferred_consolidate_resume

        # Step 3d: S-08 (#1353) — mature parked job retries (deferred mounts with
        # backoff) back into the queue.
        _check_job_retries

        # Step 3e: R-025 (#603) — end ledger entries a dead supervisor left "running".
        _reap_orphan_running_jobs 30 >/dev/null
        _reap_orphan_queued_jobs 60 >/dev/null
    fi

    # Step 4: Pop and process one queue item
    local qdepth
    qdepth="$(queue_depth 2>/dev/null || echo 0)"

    local next_req
    # Check again before dequeue. A migration can be queued after the tick's
    # initial status read while non-storage service checks run.
    if [ "$backend_migration_active" -eq 0 ] && _backend_migration_active; then
        backend_migration_active=1
    fi
    if [ "$backend_migration_active" -eq 0 ]; then
        next_req="$(_queue_pop_runnable 2>/dev/null || true)"
    else
        next_req=""
    fi

    if [ -n "$next_req" ] && [ -f "$next_req" ]; then
        local req_type req_id req_op req_reason req_trace req_job req_prio
        req_type="$(queue_read_field "$next_req" "type" 2>/dev/null || true)"
        req_id="$(queue_read_field "$next_req" "id" 2>/dev/null || true)"
        req_op="$(queue_read_field "$next_req" "op" 2>/dev/null || true)"
        req_reason="$(queue_read_field "$next_req" "reason" 2>/dev/null || true)"
        # S-08: additive "job" key — ledger transitions only when present + valid.
        req_job="$(queue_read_field "$next_req" "job" 2>/dev/null || true)"
        if declare -f job_id_valid >/dev/null 2>&1; then
            job_id_valid "$req_job" || req_job=""
        else
            req_job=""
        fi
        # Original priority (2-digit filename prefix) — preserved on requeue.
        req_prio="$(basename "$next_req" 2>/dev/null | cut -c1-2)"
        case "$req_prio" in ''|*[!0-9]*) req_prio=5 ;; esac
        # R-06 (#1370): adopt the enqueuer's trace id (additive "trace" key in the
        # entry JSON); generate a per-op 8-hex id when absent so supervisor-
        # originated ops (schedule / dirty-pressure) are joinable too.
        req_trace="$(queue_read_field "$next_req" "trace" 2>/dev/null || true)"
        case "$req_trace" in *[!a-z0-9]*) req_trace="" ;; esac
        if [ -z "$req_trace" ] || [ "${#req_trace}" -lt 4 ] || [ "${#req_trace}" -gt 16 ]; then
            req_trace="$(tr -dc 'a-f0-9' < /dev/urandom 2>/dev/null | head -c 8)"
            [ -n "$req_trace" ] || req_trace="$(printf 'op%06x' $(( $(date +%s) % 16777216 )))"
        fi

        # Delete the queue file before processing (prevents double-processing on crash)
        rm -f "$next_req" 2>/dev/null || true

        if [ -n "$req_type" ] && [ -n "$req_id" ] && [ -n "$req_op" ]; then
            local entity="${req_type}/${req_id}"

            # Check for entity halt before processing (skip if halted, unless user-clicked).
            # #1147: the gate reads the real halt file names (<entity>:<kind>) and the kinds that block this op.
            if _halt_gate_blocks "$entity" "$req_op" "$req_reason" 2>/dev/null; then
                log_warn "Skipping $req_op for $entity (entity is halted)"
                lifecycle_log "warn" "supervisor" "op_skipped_halted" \
                    "{\"entity\":\"$entity\",\"op\":\"$req_op\"}" 2>/dev/null || true
                # S-08: a tracked job skipped on halt is terminal-failed (the halt
                # itself is the diagnosis; the ledger records why nothing ran).
                if [ -n "$req_job" ]; then
                    _OP_EXIT=1; _OP_DEFER_REASON=""
                    _job_finalize "$req_job" "$req_op" "$req_type" "$req_id" "halted" "$req_trace" "$req_prio"
                fi
            else
                # User-clicked consolidate resets failure counter
                if [ "$req_reason" = "user_consolidate" ]; then
                    _consolidate_fail_reset "$entity"
                    rm -f "$(_halt_path "$entity" "consolidate-disabled")" 2>/dev/null || true
                fi

                # Determine compression for this op
                local compression="xz"
                if [ "$req_reason" = "dirty_pressure_soft" ] || \
                   [ "$req_reason" = "dirty_pressure_hard" ] || \
                   [ "$req_reason" = "dirty_pressure_critical" ]; then
                    compression="$EMERGENCY_BAKE_COMP"
                fi

                # S-08: tracked job → ledger goes running before the op spawns.
                _RUNNING_JOB_ID="$req_job"
                if [ -n "$req_job" ]; then
                    _job_mark_running "$req_job" "$req_op" "$req_type" "$req_id" "$req_reason" "$req_trace"
                fi
                _OP_EXIT=""
                _OP_DEFER_REASON=""

                # R-06: exported for the spawned storagectl child (subshell env is
                # inherited through the exec); cleared right after the op so ids
                # never bleed into the next tick's op or the reconcile pass.
                export AICLI_TRACE_ID="$req_trace"
                case "$req_op" in
                    bake)
                        _op_bake "$req_type" "$req_id" "$req_reason" "$compression"
                        ;;
                    consolidate)
                        _CURRENT_JOB_ID="$req_job"
                        _op_consolidate "$req_type" "$req_id" "$req_reason"
                        _CURRENT_JOB_ID=""
                        ;;
                    mount)
                        _op_mount "$req_type" "$req_id" "$req_reason"
                        ;;
                    graduate)
                        _CURRENT_JOB_ID="$req_job"
                        _op_graduate "$req_type" "$req_id" "$req_reason"
                        _CURRENT_JOB_ID=""
                        ;;
                    backup)
                        _op_backup_home "$req_type" "$req_id" "$req_reason" "$req_job"
                        ;;
                    historymove|historyback|removeold|cleantmp|migratepath)
                        _op_history "$req_op" "$req_type" "$req_id" "$req_reason" "$req_job"
                        ;;
                    haltretry)
                        # #1131: the layer check of a halted entity (a person pressed "Check layers again").
                        _op_history "$req_op" "$req_type" "$req_id" "$req_reason" "$req_job"
                        ;;
                    restore)
                        _op_restore_home "$req_type" "$req_id" "$req_reason" "$req_job"
                        ;;
                    *)
                        log_warn "Unknown op: $req_op (ignored)"
                        _OP_EXIT=64
                        ;;
                esac
                unset AICLI_TRACE_ID

                # S-08: terminal/retry ledger transition (records the exit verbatim).
                if [ -n "$req_job" ]; then
                    _job_finalize "$req_job" "$req_op" "$req_type" "$req_id" "$req_reason" "$req_trace" "$req_prio"
                fi
                _RUNNING_JOB_ID=""
            fi
        fi
    fi

    # Write idle work state
    qdepth="$(queue_depth 2>/dev/null || echo 0)"
    local last_c="null"
    [ "$_LAST_COMPLETED_AT" != "null" ] && [ -n "$_LAST_COMPLETED_AT" ] && last_c="$_LAST_COMPLETED_AT"

    local idle_json
    idle_json="$(_idle_work_json "$qdepth" "$last_c")"
    _atomic_json_write "$WORKFILE" "$idle_json" || true

    local status_json
    status_json="$(_status_json idle null null "$qdepth" "$last_c")"
    _atomic_json_write "$STATUSFILE" "$status_json" || true
}

# ---------------------------------------------------------------------------
# start — acquire lock, run heartbeat + work loop
# ---------------------------------------------------------------------------
_do_start() {
    if _supervisor_start_suppressed; then
        log_info "Supervisor start suppressed by fresh health-smoke marker"
        return 0
    fi

    # Issue #761 (GitHub #10): event/stopping stops the supervisor before the
    # array goes down. A page load or AJAX request (ensureHealthy) used to start
    # a new one seconds later. It baked, remounted the home and auto-launched
    # workspaces from the pool while emhttpd was unmounting it. Storage on flash
    # keeps its supervisor through an array stop.
    if declare -f aicli_blocked_by_array_stop >/dev/null 2>&1 \
       && { aicli_blocked_by_array_stop "$(agent_persist_path)" \
            || aicli_blocked_by_array_stop "$(home_persist_path root)"; }; then
        log_info "Supervisor start refused: the array is stopping and plugin storage is on it"
        lifecycle_log "info" "supervisor" "supervisor_start_refused_array_stopping" "{}" 2>/dev/null || true
        return 0
    fi
    # #853: during a reboot or power-off, a page request must not start the
    # supervisor again (on 2026-10-30 it reconciled every agent and mounted the
    # home 3 s after event/stopping had stopped it).
    if declare -f aicli_system_shutting_down >/dev/null 2>&1 && aicli_system_shutting_down; then
        log_info "Supervisor start refused: the server is shutting down"
        lifecycle_log "info" "supervisor" "supervisor_start_refused_shutdown" "{}" 2>/dev/null || true
        return 0
    fi

    mkdir -p "$STATUS_DIR" 2>/dev/null || true
    mkdir -p "$SUPERVISOR_DIR" 2>/dev/null || true
    mkdir -p "$HALTS_DIR" 2>/dev/null || true
    mkdir -p "$CONSOLIDATE_FAILS_DIR" 2>/dev/null || true
    mkdir -p "$QUEUE_DIR" 2>/dev/null || true
    mkdir -p "$JOBS_DIR" 2>/dev/null || true
    mkdir -p "$JOB_RETRY_DIR" 2>/dev/null || true

    # ---- Single-instance mutex (Bug #757) ---------------------------------
    # The dedicated lock file ($LOCKFILE) is the ONLY mutex. flock-on-an-fd is
    # auto-released by the kernel when this process AND every fd-inheriting
    # descendant exits — that is why the heartbeat subshell and the spawned
    # commit_stack.sh/consolidate_layers.sh work children close $SUP_LOCK_FD
    # (see _run_heartbeat / _op_bake / _op_consolidate). A previous attempt that
    # forgot that deadlocked the stop->start cycle (v2026.05.12.04, reverted).
    #
    # Fast path: if the pidfile already names a live supervisor, skip even
    # opening the lock (no pointless 10 s flock -w wait when a backstop fires
    # while a supervisor is obviously up). A live supervisor ALWAYS holds the
    # lock, so once past the flock below, any pidfile we find is from a DEAD
    # predecessor.
    if _pidfile_valid 2>/dev/null; then
        local existing_pid
        existing_pid="$(_read_pidfile)"
        log_warn "Another supervisor instance is running (pid $existing_pid). Exiting."
        lifecycle_log "info" "supervisor" "supervisor_lock_held" "{\"existing_pid\":$existing_pid}" 2>/dev/null || true
        exit 0
    fi

    exec {SUP_LOCK_FD}>"$LOCKFILE" 2>/dev/null || {
        log_error "Cannot open lock file $LOCKFILE — exiting (degraded)."
        exit 1
    }
    # flock -w 10 (blocking, 10 s) not -n: if the holder is a live supervisor
    # that is staying up, we give up after 10 s and exit 0 (a harmless,
    # backgrounded loser). If the holder is being stopped (cleanup.sh stop, then
    # a racing PLG-INLINE start), it releases within a few seconds and we take
    # over — this is what makes the upgrade hand-off and stop->start race robust.
    if ! flock -w 10 "$SUP_LOCK_FD" 2>/dev/null; then
        log_warn "Another supervisor holds the lock (waited 10 s). Exiting cleanly."
        lifecycle_log "info" "supervisor" "supervisor_lock_held" "{\"reason\":\"flock_busy\"}" 2>/dev/null || true
        exit 0
    fi
    # --- We are THE supervisor from here. $SUP_LOCK_FD stays open for life. --

    # Stale pidfile: if present it is from a DEAD supervisor (a live one would
    # hold the lock above, so we would have exited). Just take ownership.
    if [ -f "$PIDFILE" ]; then
        local stale_pid
        stale_pid="$(cat "$PIDFILE" 2>/dev/null || echo 0)"
        log_warn "Stale pidfile (pid $stale_pid). Taking ownership."
        lifecycle_log "info" "supervisor" "supervisor_pidfile_stale" "{\"stale_pid\":$stale_pid}" 2>/dev/null || true
    fi
    # #1470: the heartbeat file is fresh from the first moment. With an old one, a page load or the
    # health check took a supervisor that still cleaned up for a stuck one and killed it.
    touch "$TICKFILE" 2>/dev/null || true
    _write_pidfile || log_warn "Initial pidfile write failed — _ensure_pidfile will retry each tick."

    trap '_on_term' TERM INT
    trap '_on_wake' USR1

    # ---- Reap orphaned children of a crashed predecessor (Bug #513/#578/#757)
    # A LIVE full supervisor cannot coexist (it would hold the lock above, so we
    # would be the loser and have exited). The only things to clean up are
    # ORPHANS of a *crashed* predecessor: its heartbeat subshell (its cmdline
    # still shows "...aicli-supervisor.sh start") and any in-flight
    # storagectl bake/consolidate work child (Phase 5: the supervisor now execs
    # storagectl directly, so the work-child cmdline is storagectl.sh, not the old
    # commit_stack.sh / consolidate_layers.sh). We identify orphans by
    # PPid==1 (reparented to init) — never touch a process with a live parent.
    # Path-anchored cmdline match only (VM-safety guard: never a bare agent-name
    # pgrep that could match a qemu cmdline). This REPLACES the old "kill every
    # ...aicli-supervisor.sh start that is not me" reaper, whose dueling-reaper
    # failure class (two starters SIGKILLing each other) is now impossible. Benign
    # side-effect: a sibling `start` currently blocked in `flock -w 10` is also
    # PPid==1 and may be reaped here instead of timing out — fine, it was going to
    # exit as a loser anyway.
    local _self_script="/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/supervisor/aicli-supervisor.sh"
    _find_orphan_children() {
        { pgrep -f "$_self_script start" 2>/dev/null
          pgrep -f "/src/scripts/storage/storagectl.sh bake " 2>/dev/null
          pgrep -f "/src/scripts/storage/storagectl.sh consolidate " 2>/dev/null
          pgrep -f "/src/scripts/storage/storagectl.sh mount " 2>/dev/null
        } | sort -un | while read -r _pid; do
            [ -n "$_pid" ] || continue
            [ "$_pid" = "$$" ] && continue
            local _ppid _state
            _ppid="$(awk '/^PPid:/{print $2; exit}' "/proc/$_pid/status" 2>/dev/null || echo '')"
            [ "$_ppid" = "1" ] || continue          # only TRUE orphans
            _state="$(awk '/^State:/{print $2; exit}' "/proc/$_pid/status" 2>/dev/null || echo '')"
            [ "$_state" = "Z" ] && continue
            echo "$_pid"
        done
    }
    local _orphans
    _orphans="$(_find_orphan_children)"
    if [ -n "$_orphans" ]; then
        log_warn "Orphan supervisor child process(es) detected: $_orphans. Reaping before start."
        lifecycle_log "warn" "supervisor" "supervisor_orphan_detected" \
            "{\"orphan_pids\":\"$(echo "$_orphans" | tr '\n' ' ')\"}" 2>/dev/null || true
        echo "$_orphans" | xargs -r kill -15 2>/dev/null || true
        local _waited=0
        while [ "$_waited" -lt 5 ]; do
            [ -z "$(_find_orphan_children)" ] && break
            sleep 1
            _waited=$((_waited + 1))
        done
        local _stubborn
        _stubborn="$(_find_orphan_children)"
        if [ -n "$_stubborn" ]; then
            echo "$_stubborn" | xargs -r kill -9 2>/dev/null || true
            sleep 1
        fi
        local _final
        _final="$(_find_orphan_children)"
        if [ -n "$_final" ]; then
            log_warn "Stubborn orphan child(ren) survived SIGKILL: $_final. Continuing as registered owner."
            lifecycle_log "warn" "supervisor" "supervisor_orphan_unkillable" \
                "{\"stubborn_pids\":\"$(echo "$_final" | tr '\n' ' ')\"}" 2>/dev/null || true
        fi
    fi

    # Load config overrides if available
    local cfg_file="${PLUGIN_BASE}/unraid-aicliagents.cfg"
    if [ -f "$cfg_file" ]; then
        # Read specific keys safely
        local _v
        _v=$(grep -oP '^supervisor_tick_seconds="?\K[^"]*(?="?$)' "$cfg_file" 2>/dev/null | head -1)
        [ -n "$_v" ] && SUPERVISOR_TICK="$_v"
        _v=$(grep -oP '^bake_schedule_minutes="?\K[^"]*(?="?$)' "$cfg_file" 2>/dev/null | head -1)
        [ -n "$_v" ] && BAKE_SCHEDULE_MINUTES="$_v"
        _v=$(grep -oP '^dirty_threshold_soft_mb="?\K[^"]*(?="?$)' "$cfg_file" 2>/dev/null | head -1)
        [ -n "$_v" ] && DIRTY_SOFT_MB="$_v"
        _v=$(grep -oP '^dirty_threshold_hard_mb="?\K[^"]*(?="?$)' "$cfg_file" 2>/dev/null | head -1)
        [ -n "$_v" ] && DIRTY_HARD_MB="$_v"
        _v=$(grep -oP '^dirty_threshold_critical_mb="?\K[^"]*(?="?$)' "$cfg_file" 2>/dev/null | head -1)
        [ -n "$_v" ] && DIRTY_CRITICAL_MB="$_v"
        _v=$(grep -oP '^emergency_bake_compression="?\K[^"]*(?="?$)' "$cfg_file" 2>/dev/null | head -1)
        [ -n "$_v" ] && EMERGENCY_BAKE_COMP="$_v"
        _v=$(grep -oP '^storage_target_wait_s="?\K[^"]*(?="?$)' "$cfg_file" 2>/dev/null | head -1)
        [ -n "$_v" ] && STORAGE_TARGET_WAIT_S="$_v"
        _v=$(grep -oP '^graduated_retention_days="?\K[^"]*(?="?$)' "$cfg_file" 2>/dev/null | head -1)
        [ -n "$_v" ] && GRADUATED_RETENTION_DAYS="$_v"
        _v=$(grep -oP '^event_ledger_max_events="?\K[^"]*(?="?$)' "$cfg_file" 2>/dev/null | head -1)
        [ -n "$_v" ] && EVENT_LEDGER_MAX_EVENTS="$_v"
        _v=$(grep -oP '^bake_backoff_base_seconds="?\K[^"]*(?="?$)' "$cfg_file" 2>/dev/null | head -1)
        [ -n "$_v" ] && BAKE_BACKOFF_BASE_S="$_v"
        _v=$(grep -oP '^bake_backoff_cap_seconds="?\K[^"]*(?="?$)' "$cfg_file" 2>/dev/null | head -1)
        [ -n "$_v" ] && BAKE_BACKOFF_CAP_S="$_v"
    fi

    # R-025 (#603): we hold the lock and ran no job yet, so every "running" ledger
    # entry is a leftover of the predecessor. End it now (no grace) so the Home
    # card unlocks. A history runner that outlived the predecessor is kept.
    _reap_orphan_running_jobs 0 >/dev/null
    _reap_orphan_queued_jobs 5 >/dev/null

    log_info "Supervisor starting (pid $$, version $DAEMON_VERSION)"
    lifecycle_log "info" "supervisor" "supervisor_started" "{\"pid\":$$,\"version\":\"$DAEMON_VERSION\"}" 2>/dev/null || true

    # Write initial status and work state
    local status_json
    status_json="$(_status_json idle null null 0 null)"
    _atomic_json_write "$STATUSFILE" "$status_json" || true

    local idle_json
    idle_json="$(_idle_work_json 0 null)"
    _atomic_json_write "$WORKFILE" "$idle_json" || true

    touch "$TICKFILE" 2>/dev/null || true

    # Start heartbeat in background
    _run_heartbeat &
    _HEARTBEAT_PID="$!"

    local tick_sec="$SUPERVISOR_TICK"

    # Main work loop
    while [ "$_STOPPING" -eq 0 ]; do
        _work_tick
        _person_prompt_queue_tick
        _relay_drain_tick
        _relay_peer_tick
        _relay_sweep_tick
        _relay_http_audit_tick

        # Reset the wake flag for THIS sleep window; a SIGUSR1 arriving during a
        # `sleep 1` runs the trap when that second elapses, sets _WAKE, and the
        # condition breaks — so a workspace close resumes a deferred consolidate
        # within ≤1 s instead of waiting out the full tick.
        _WAKE=0
        local slept=0
        while [ "$slept" -lt "$tick_sec" ] && [ "$_STOPPING" -eq 0 ] && [ "$_WAKE" -eq 0 ]; do
            sleep 1
            slept=$((slept + 1))
        done
    done

    # --- Shutdown sequence ---
    log_info "Supervisor stopping (pid $$)"
    lifecycle_log "info" "supervisor" "supervisor_stopping" "{\"pid\":$$}" 2>/dev/null || true

    # Stop heartbeat
    if [ -n "$_HEARTBEAT_PID" ] && _pid_alive "$_HEARTBEAT_PID" 2>/dev/null; then
        kill "$_HEARTBEAT_PID" 2>/dev/null || true
        wait "$_HEARTBEAT_PID" 2>/dev/null || true
    fi

    # Kill any running child
    if [ -n "$_CHILD_PID" ] && _pid_alive "$_CHILD_PID" 2>/dev/null; then
        log_warn "Stopping child pid $_CHILD_PID (op=$_CHILD_OP)"
        _terminate_op_tree "$_CHILD_PID" "$(_op_term_grace)"
        wait "$_CHILD_PID" 2>/dev/null || true
    fi

    local stopping_json
    stopping_json='{"state":"stopping","op":null,"op_kind":null,"entity":null,"op_started_at":null,"op_max_duration_s":null,"child_pid":null,"queue_depth":0,"last_completed_at":null,"errors":[]}'
    _atomic_json_write "$WORKFILE" "$stopping_json" || true

    local stop_status
    stop_status="$(_status_json stopping null null 0 null)"
    _atomic_json_write "$STATUSFILE" "$stop_status" || true

    lifecycle_log "info" "supervisor" "supervisor_stopped" "{\"pid\":$$}" 2>/dev/null || true

    rm -f "$PIDFILE" 2>/dev/null || true
    # $SUP_LOCK_FD (the single-instance lock) is released automatically when this
    # process exits — closing it explicitly here just makes intent clear.
    [ -n "${SUP_LOCK_FD:-}" ] && exec {SUP_LOCK_FD}>&- 2>/dev/null

    log_info "Supervisor stopped cleanly."
    exit 0
}

# ---------------------------------------------------------------------------
# stop — send TERM to running instance; wait; KILL if still alive
# ---------------------------------------------------------------------------
_do_stop() {
    local timeout_sec="${1:-10}"

    if ! _pidfile_valid 2>/dev/null; then
        log_info "No running supervisor found (pidfile absent or stale)."
        rm -f "$PIDFILE" 2>/dev/null || true
        exit 0
    fi

    local pid
    pid="$(_read_pidfile)"
    log_info "Sending TERM to supervisor pid $pid..."
    kill -TERM "$pid" 2>/dev/null || true

    local waited=0
    while [ "$waited" -lt "$timeout_sec" ]; do
        _pid_alive "$pid" || break
        sleep 1
        waited=$((waited + 1))
    done

    if _pid_alive "$pid" 2>/dev/null; then
        log_warn "Supervisor pid $pid did not exit within ${timeout_sec}s — sending KILL."
        kill -KILL "$pid" 2>/dev/null || true
        sleep 1
    fi

    rm -f "$PIDFILE" 2>/dev/null || true
    log_info "Supervisor stopped."
    exit 0
}

# ---------------------------------------------------------------------------
# status — print JSON to stdout; exit 0 if running, 1 if not
# ---------------------------------------------------------------------------
_do_status() {
    local is_running=false
    local pid="null"

    if _pidfile_valid 2>/dev/null; then
        is_running=true
        pid="$(_read_pidfile)"
    fi

    local status_content="{}"
    if [ -f "$STATUSFILE" ]; then
        status_content="$(cat "$STATUSFILE" 2>/dev/null || echo '{}')"
    fi

    local out
    out="$(printf '%s' "$status_content" | sed 's/}$//')"
    printf '%s,"is_running":%s,"pid":%s}\n' "$out" "$is_running" "$pid"

    if [ "$is_running" = "true" ]; then
        exit 0
    else
        exit 1
    fi
}

# ---------------------------------------------------------------------------
# flush — synchronously drain all dirty entities with a time budget.
#
# Usage: aicli-supervisor.sh flush --all [--timeout=N]
#
# For each dirty entity (non-empty ZRAM upper dir), enqueues a priority-0
# bake, then polls supervisor.status.json until state=idle AND queue_depth=0
# or the timeout is reached.  Writes a lifecycle log line on outcome.
# Exits 0 on clean flush, 1 on timeout.
# ---------------------------------------------------------------------------
_do_flush() {
    local timeout_sec=60
    local arg
    for arg in "$@"; do
        case "$arg" in
            --timeout=*) timeout_sec="${arg#--timeout=}" ;;
        esac
    done

    log_info "Flush requested (timeout=${timeout_sec}s)"
    lifecycle_log "info" "supervisor" "flush_start" "{\"timeout_s\":$timeout_sec}" 2>/dev/null || true

    # Enumerate dirty entities and enqueue priority-0 bakes
    local zram_base="${ZRAM_BASE:-${MOUNT_ROOT}/zram_upper}"
    local flushed_count=0

    # #372: a home is flushed from the upper its mount REALLY uses (zram or
    # disk), so a home mounted on a disk upper is not skipped as "clean".
    local _fl_id _fl_upper
    while IFS=$'\t' read -r _fl_id _fl_upper; do
        [ -n "$_fl_id" ] && [ -d "$_fl_upper" ] || continue
        [ -n "$(ls -A "$_fl_upper" 2>/dev/null)" ] || continue
        queue_enqueue 0 "home" "$_fl_id" "bake" "clean_shutdown" 2>/dev/null || true
        flushed_count=$(( flushed_count + 1 ))
        log_info "Flush: enqueued bake for home/${_fl_id} (upper $_fl_upper)"
    done < <(home_uppers_live 2>/dev/null)

    # shellcheck disable=SC2066
    for upper_root in "$zram_base/agents"; do
        [ -d "$upper_root" ] || continue
        local entity_type="agent"

        for entity_dir in "$upper_root"/*/; do
            [ -d "$entity_dir" ] || continue
            local entity_id
            entity_id=$(basename "$entity_dir")
            local upper_dir="${entity_dir}upper"
            [ -d "$upper_dir" ] || continue
            [ -n "$(ls -A "$upper_dir" 2>/dev/null)" ] || continue

            queue_enqueue 0 "$entity_type" "$entity_id" "bake" "clean_shutdown" 2>/dev/null || true
            flushed_count=$(( flushed_count + 1 ))
            log_info "Flush: enqueued bake for ${entity_type}/${entity_id}"
        done
    done

    if [ "$flushed_count" -eq 0 ]; then
        lifecycle_log "info" "supervisor" "flush_complete" "{\"result\":\"nothing_dirty\",\"timeout_s\":$timeout_sec}" 2>/dev/null || true
        log_info "Flush: no dirty entities found. Done."
        exit 0
    fi

    # Poll until idle + queue_depth=0 or timeout
    local deadline
    deadline=$(( $(date +%s) + timeout_sec ))
    local clean=0

    while [ "$(date +%s)" -lt "$deadline" ]; do
        local status_state=""
        local status_qdepth=1

        if [ -f "$STATUSFILE" ]; then
            status_state=$(grep -oP '"state"\s*:\s*"\K[^"]*' "$STATUSFILE" 2>/dev/null | head -1 || true)
            status_qdepth=$(grep -oP '"queue_depth"\s*:\s*\K[0-9]+' "$STATUSFILE" 2>/dev/null | head -1 || echo 1)
        fi

        if [ "$status_state" = "idle" ] && [ "${status_qdepth:-1}" -eq 0 ]; then
            clean=1
            break
        fi

        sleep 2
    done

    if [ "$clean" -eq 1 ]; then
        lifecycle_log "info" "supervisor" "flush_complete" "{\"result\":\"clean_shutdown_reached\",\"timeout_s\":$timeout_sec}" 2>/dev/null || true
        log_info "Flush: clean shutdown reached."
        exit 0
    else
        lifecycle_log "warn" "supervisor" "flush_complete" "{\"result\":\"shutdown_timeout_reached\",\"timeout_s\":$timeout_sec}" 2>/dev/null || true
        log_warn "Flush: timeout reached (${timeout_sec}s). Some entities may not be fully baked."
        exit 1
    fi
}

# ---------------------------------------------------------------------------
# cleanup-phantoms — one-shot prune of smoke-test entity IDs from manifest.
#
# Usage: aicli-supervisor.sh cleanup-phantoms
#
# Scans the layer manifest for entities whose ID matches the smoke-test naming
# pattern (smoke[a-z]*[0-9]* in either type or id component, e.g. home/smokeuser,
# home/smokeuser123456, agent/smokepressure52) AND whose expected_layers all
# reference a future timestamp (9999999999) or no on-disk file exists at the
# persist path. Removes those entities from the manifest and writes a lifecycle
# entry. Safe to run while the supervisor daemon is not running; uses the same
# flock path as the daemon so concurrent runs are serialised.
# ---------------------------------------------------------------------------
# _phantom_prune_dir_locked <home|agent> <id> <dir> (#692)
# Remove one smoke fixture folder while holding the per-entity mount-operation
# lock. The lock path is the one common.sh::mount_op_lock_path gives and op_mount
# holds (KEEP IN SYNC; the supervisor does not source common.sh). The lock is
# taken with flock -n in a poll loop up to AICLI_PHANTOM_LOCK_WAIT_S seconds
# (default 5): never a blocking flock. Exit codes: 0 removed, 1 not removed (a
# mount is busy), 2 the lock stayed held (a mount is in progress).
# AICLI_MOUNT_OP_LOCK_DIR is a test seam (BootIntegrityService reads it too).
_phantom_prune_dir_locked() {
    local ptype="${1:-home}" pid="${2:-}" dir="${3:-}"
    [ -n "$pid" ] && [ -n "$dir" ] || return 1
    local safe="${pid//[^a-zA-Z0-9_-]/_}"
    local lock="${AICLI_MOUNT_OP_LOCK_DIR:-/var/run}/aicli-mount-op-${ptype}-${safe}.lock"
    (
        if command -v flock >/dev/null 2>&1; then
            { exec 8>>"$lock"; } 2>/dev/null || exit 2
            deadline=$(( $(date +%s) + ${AICLI_PHANTOM_LOCK_WAIT_S:-5} ))
            until flock -n 8; do
                [ "$(date +%s)" -ge "$deadline" ] && exit 2
                sleep 0.2
            done
        fi
        # #512: a REAL umount only; a busy home stays, and so does its folder.
        if mountpoint -q "$dir/home" 2>/dev/null; then
            umount "$dir/home" 2>/dev/null || exit 1
        fi
        rm -rf "$dir" 2>/dev/null
    )
}

_do_cleanup_phantoms() {
    local mpath
    mpath="$(manifest_path 2>/dev/null || echo "${PLUGIN_BASE}/layer_manifest.json")"

    if [ ! -f "$mpath" ]; then
        log_info "cleanup-phantoms: manifest not found at $mpath — nothing to do"
        return 0
    fi

    if ! command -v php >/dev/null 2>&1; then
        log_warn "cleanup-phantoms: php not available — skipping"
        return 0
    fi

    local plugin_dir="/usr/local/emhttp/plugins/unraid-aicliagents"
    local removed
    removed=$(php -d display_errors=0 -r "
        \$_SERVER['DOCUMENT_ROOT'] = '/usr/local/emhttp';
        require_once '$plugin_dir/src/includes/AICliAgentsManager.php';
        // Smoke entity pattern: id portion matches ^smoke[a-z]*[0-9]*\$
        // Covers: smokeuser, smokeuser123456, smokequeue48, smokepressure52, etc.
        \$pattern = '/(?:^|\\/)(smoke[a-z]*[0-9]*)\$/';
        \$n = \AICliAgents\Services\LayerManifestService::removeEntitiesMatching(\$pattern);
        echo \$n;
    " 2>/dev/null || echo "error")

    if [ "$removed" = "error" ]; then
        log_error "cleanup-phantoms: PHP prune failed"
        return 1
    fi

    log_info "cleanup-phantoms: removed $removed phantom smoke-test entities from manifest"
    lifecycle_log "info" "supervisor" "cleanup_phantoms_done" "{\"removed\":${removed:-0}}" 2>/dev/null || true

    # Also remove any halt markers for smoke entities from tmpfs
    if [ -d "$HALTS_DIR" ]; then
        # #765: a marker younger than a minute may be one a running smoke check still has to read.
        find "$HALTS_DIR" -name 'smoke*' -type f -mmin +1 -delete 2>/dev/null || true
        find "$HALTS_DIR" -path '*/smoke*' -type f -mmin +1 -delete 2>/dev/null || true
    fi

    # Sweep work + zram_upper trees for smoke-namespaced entries (OP #428).
    # StorageMetricsService::getStorageStats falls back to scanning these dirs
    # for OFFLINE-card rendering, so leftover smoke fixtures appear as ghost
    # users in the Storage tab UI. Match smoke[a-z]*[0-9]+ ONLY — never touch
    # anything that could be a real user.
    local work_base="${MOUNT_ROOT}/work"
    local zram_homes="${MOUNT_ROOT}/zram_upper/homes"
    local zram_agents="${MOUNT_ROOT}/zram_upper/agents"
    local fs_pruned=0
    for base in "$work_base" "$zram_homes" "$zram_agents"; do
        [ -d "$base" ] || continue
        for entry in "$base"/smoke*; do
            [ -e "$entry" ] || continue
            local name
            name="$(basename "$entry")"
            # Strict: must match ^smoke[a-z]*[0-9]+$ (numeric tail required so
            # we never sweep a literal "smoketest" used by a real user).
            case "$name" in
                smoke*[!0-9]*[0-9]) ;;
                smoke[a-z]*[0-9]*) ;;
                *) continue ;;
            esac
            # Final guard: the name must contain a digit
            case "$name" in
                *[0-9]*) ;;
                *) continue ;;
            esac
            # Unmount if mounted, then remove. #512: a REAL umount only; a busy
            # home stays, and so does its folder (rm -rf would go into the live
            # mount). The next prune pass tries again.
            # #692: do this while holding the per-entity mount lock, the lock
            # op_mount holds. A home whose mount runs now is skipped, because
            # rm -rf would remove work/<user>/home between mkdir and mount.
            local lock_type="home" prune_rc=0
            [ "$base" = "$zram_agents" ] && lock_type="agent"
            _phantom_prune_dir_locked "$lock_type" "$name" "$entry" || prune_rc=$?
            case "$prune_rc" in
                0) fs_pruned=$((fs_pruned + 1)) ;;
                2) log_info "cleanup-phantoms: $name has a mount in progress — kept for the next pass" ;;
            esac
        done
    done
    if [ "$fs_pruned" -gt 0 ]; then
        log_info "cleanup-phantoms: pruned $fs_pruned smoke fixture dirs from work/zram trees"
        lifecycle_log "info" "supervisor" "cleanup_phantoms_fs_pruned" \
            "{\"removed\":${fs_pruned}}" 2>/dev/null || true
    fi

    log_info "cleanup-phantoms: done"
    return 0
}

# ---------------------------------------------------------------------------
# Entry point — dispatch on first argument
# ---------------------------------------------------------------------------
# Source guard: only dispatch when EXECUTED (`bash aicli-supervisor.sh <cmd>`),
# not when SOURCED. Sourcing the script (BASH_SOURCE[0] != $0) loads every
# function for unit testing WITHOUT starting the daemon. Production always
# execs it (SupervisorService.php, event/ scripts) so $0 == BASH_SOURCE[0]
# and the dispatch runs exactly as before.
if [ "${BASH_SOURCE[0]}" = "${0}" ]; then
    CMD="${1:-start}"

    case "$CMD" in
        start|"")
            _scrub_test_hook_env
            # #353: exec again without the test variables (see above).
            [ "$_SCRUBBED_TEST_HOOKS" -gt 0 ] && exec bash "$0" start
            _do_cleanup_phantoms
            _do_start
            ;;
        stop)
            _do_stop "${2:-10}"
            ;;
        flush)
            shift
            _do_flush "$@"
            ;;
        status|--status)
            _do_status
            ;;
        cleanup-phantoms)
            _do_cleanup_phantoms
            exit $?
            ;;
        *)
            log_error "Unknown command: $CMD. Use: start | stop | flush | status | cleanup-phantoms"
            exit 1
            ;;
    esac
fi
