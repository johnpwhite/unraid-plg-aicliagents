#!/bin/bash
# resolve_paths.sh — Canonical storage path resolver for all AICliAgents shell scripts.
#
# Usage:
#   source /usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/storage/resolve_paths.sh
#
# After sourcing, the following functions are available. Each echoes the resolved value.
# All functions tolerate a missing config file (return safe defaults).
#
# Functions:
#   agent_persist_path          — echo path
#   home_persist_path <user>    — echo path
#   manifest_path               — echo path
#   lifecycle_log_path          — echo path
#   home_mount <user>           — echo path
#   agent_base                  — echo path (root dir holding every agent's mount)
#   agent_mount <agent_id>      — echo path (STABLE — a symlink once versioned)
#   agent_mount_real <agent_id> — echo path (the REAL, symlink-resolved target)
#   agent_versions_dir <agent_id>          — echo path
#   agent_versioned_mount <agent_id> <gen> — echo path
#   agent_generation_entity_key <agent_id> <gen>   — echo the upper/work entity key
#   agent_generation_state_dir <agent_id>          — echo path
#   agent_generation_state_file <agent_id> <gen>   — echo path
#   agent_generation_state_set <agent_id> <gen> <key> <value>
#   agent_generation_state_get <agent_id> <gen> <key>  — echo value
#   agent_generation_state_clear <agent_id> <gen>
#   agent_live_generation <agent_id>               — echo the activated generation id
#   agent_mounted_generations <agent_id>           — echo bound generation ids, newest first
#   agent_generation_count <agent_id>              — echo how many are bound
#   agent_staging_mount <agent_id>                 — echo path (install-time mount)
#   agent_staging_entity_key <agent_id>            — echo the staging upper/work key
#   zram_upper <type> <id>      — echo path
#   zram_work  <type> <id>      — echo path
#   home_live_upper <user>      — echo the upper the home mount REALLY uses (#372)
#   home_uppers_live            — echo "<user>\t<upper>" per home to save (#372)
#   home_uppers_shutdown_order  — the same list, zram uppers first (#372)
#
# Lifecycle log writer (pure-bash, same format as PHP LifecycleLogService):
#   lifecycle_log <level> <component> <event> [json_payload]

# ---- Constants ---------------------------------------------------------------

AICLI_FLASH_ROOT="${AICLI_FLASH_ROOT:-/boot/config/plugins/unraid-aicliagents}"
AICLI_STATE_ROOT="${AICLI_STATE_ROOT:-/tmp/unraid-aicliagents}"
while [[ "$AICLI_FLASH_ROOT" == */ ]]; do AICLI_FLASH_ROOT="${AICLI_FLASH_ROOT%/}"; done
while [[ "$AICLI_STATE_ROOT" == */ ]]; do AICLI_STATE_ROOT="${AICLI_STATE_ROOT%/}"; done
export AICLI_FLASH_ROOT AICLI_STATE_ROOT

PLUGIN_BASE="$AICLI_FLASH_ROOT"
MOUNT_ROOT="$AICLI_STATE_ROOT"
ZRAM_BASE="$MOUNT_ROOT/zram_upper"
CONFIG_FILE="$PLUGIN_BASE/unraid-aicliagents.cfg"
# AICLI_EMHTTP_AGENTS is a TEST-ONLY override (mirrors the AICLI_MANIFEST_PATH /
# AICLI_LIFECYCLE_LOG / AICLI_PROC_MOUNTS precedent elsewhere in this file and
# common.sh) so the Phase 2 symlink-activation functions below can be unit
# tested against a throwaway tmpdir instead of the real, root-owned emhttp
# path. Unset in production -> the literal below, unchanged from Phase 1.
EMHTTP_AGENTS="${AICLI_EMHTTP_AGENTS:-/usr/local/emhttp/plugins/unraid-aicliagents/agents}"

# #914: a "removed" note per entity. A save or mount that STARTED before the entity was
# removed must not bring it back (mkdir of the plain folder, cache folders, a layer
# file, a manifest entry). One that starts AFTER the removal is a deliberate new one and
# works as always: the check compares the start time of the caller with the time of the
# note, so a new home (no note) and a home re-made on purpose are never refused.
# These three functions live here (not in common.sh) because the supervisor sources
# only this file.
entity_removed_note_path() {
    local _type="${1:-home}" _id="${2:-}"
    echo "${MOUNT_ROOT}/removed/${_type}_${_id//[^a-zA-Z0-9_-]/_}"
}

# entity_removed_mark <type> <id> — record "removed now" (nanoseconds). Notes older
# than a day are dropped on the way.
entity_removed_mark() {
    local f; f="$(entity_removed_note_path "${1:-home}" "${2:-}")"
    mkdir -p "${f%/*}" 2>/dev/null || return 0
    find "${f%/*}" -type f -mmin +1440 -delete 2>/dev/null || true
    date +%s%N > "$f" 2>/dev/null || true
    return 0
}

# entity_removed_since <type> <id> <start_ns> — true when the entity was removed at
# or after <start_ns>, that is, while the caller's work was already running.
entity_removed_since() {
    local f at; f="$(entity_removed_note_path "${1:-home}" "${2:-}")"
    [ -r "$f" ] || return 1
    at="$(cat "$f" 2>/dev/null)"
    case "$at" in ''|*[!0-9]*) return 1 ;; esac
    case "${3:-}" in ''|*[!0-9]*) return 1 ;; esac
    [ "$at" -ge "$3" ]
}

# ---- Internal helpers -------------------------------------------------------

# _rp_read_cfg <key>
# Reads a single key from the INI-style cfg file using grep.
# Echoes the value (without quotes) or empty string if absent/unreadable.
_rp_read_cfg() {
    local key="$1"
    if [ ! -f "$CONFIG_FILE" ]; then
        echo ""
        return
    fi
    # Pattern: key="value" or key=value — strip surrounding quotes
    grep -oP "^${key}=\"?\K[^\"]*(?=\"?$)" "$CONFIG_FILE" 2>/dev/null | head -1
}

# _rp_normalize <path>
# Strips trailing slash, collapses double slashes.
_rp_normalize() {
    local p="$1"
    # Collapse double+ slashes (preserve leading /)
    p=$(echo "$p" | sed 's|/\{2,\}|/|g')
    # Strip trailing slash (but don't strip root /)
    p="${p%/}"
    echo "$p"
}

# _rp_normalize_user <user>
# Coerces numeric uid 0 to 'root'.
_rp_normalize_user() {
    local u="$1"
    if [ "$u" = "0" ]; then
        echo "root"
    else
        echo "$u"
    fi
}

# ---- Path functions ----------------------------------------------------------

agent_persist_path() {
    local p
    p=$(_rp_read_cfg "agent_storage_path")
    if [ -z "$p" ]; then
        p="$PLUGIN_BASE"
    fi
    _rp_normalize "$p"
}

# home_persist_path <user>
home_persist_path() {
    local user
    user=$(_rp_normalize_user "${1:-root}")

    local p
    p=$(_rp_read_cfg "home_storage_path")
    if [ -z "$p" ]; then
        p=$(_rp_read_cfg "agent_storage_path")
    fi
    if [ -z "$p" ]; then
        p="$PLUGIN_BASE/persistence"
    fi
    _rp_normalize "$p"
}

# ---- Array stop guard (issue #761, GitHub #10) ------------------------------
# The shell twin of StorageMountService::isArrayStopping(). event/stopping
# writes the flag before it closes anything. event/stopping_array and
# event/disks_mounted remove it. var.ini covers a stop that the hook has not
# seen yet. AICLI_ARRAY_STOPPING_FLAG and AICLI_VAR_INI are test seams.

# aicli_array_stopping: true from event/stopping until event/stopping_array,
# which runs after every disk and pool is unmounted.
aicli_array_stopping() {
    [ -f "${AICLI_ARRAY_STOPPING_FLAG:-$MOUNT_ROOT/.array_stopping}" ] && return 0
    grep -q '^fsState="Stopping"' "${AICLI_VAR_INI:-/var/local/emhttp/var.ini}" 2>/dev/null
}

# aicli_system_shutting_down: true from event/stopping on a reboot or power-off
# until the power goes (the flag is on tmpfs). #853: with storage on flash the
# array-stop guard below does not apply, so an open page started the supervisor
# again during the shutdown. AICLI_SYSTEM_SHUTDOWN_FLAG is a test seam.
aicli_system_shutting_down() {
    [ -f "${AICLI_SYSTEM_SHUTDOWN_FLAG:-$MOUNT_ROOT/.system_shutdown}" ]
}

# aicli_blocked_by_array_stop <path>: true when <path> is on the array or a
# pool and the array is stopping. Then nothing may mount from it, and nothing
# may start a process that holds it. Storage on flash or RAM is never blocked.
# AICLI_CLASSIFY_PATH_SCRIPT is a test seam.
aicli_blocked_by_array_stop() {
    local p="${1:-}" cls
    [ -n "$p" ] || return 1
    aicli_array_stopping || return 1
    cls="$(bash "${AICLI_CLASSIFY_PATH_SCRIPT:-$(dirname "${BASH_SOURCE[0]}")/classify-path.sh}" "$p" 2>/dev/null)"
    case "$cls" in
        array|pool:*) return 0 ;;
    esac
    return 1
}

# aicli_persist_path_mounted <path>: true when the file system that holds <path>
# is mounted and durable. GitHub #36: at boot the plg starts the supervisor
# before the array and pools are up, so a persist path on a pool does not exist
# yet. findmnt gives no answer for a missing path, so walk up to the nearest
# folder that exists: a missing pool lands on /mnt (rootfs, RAM on Unraid) or
# a tmpfs, which means "not mounted yet"; a missing persist folder on a pool
# that IS mounted lands on the pool and still counts as mounted, so a real loss
# is still seen. The fstype list follows BootIntegrityService::durableFstypeOk()
# and common.sh _durable_fstype_ok, plus rootfs. Only a path under /mnt (the
# array, a pool, an unassigned disk) is judged: a RAM persist path (/tmp, class
# "ram") or the flash (/boot) is always there, so it is never "waiting for a
# mount". AICLI_PERSIST_MOUNT_ROOT (test seam) replaces /mnt. A relative path, or
# a system without findmnt, is not judged (true),
# so callers behave as before.
aicli_persist_path_mounted() {
    local p="${1:-}" fst
    case "$p" in
        "${AICLI_PERSIST_MOUNT_ROOT:-/mnt}"/*) ;;
        *) return 0 ;;
    esac
    command -v findmnt >/dev/null 2>&1 || return 0
    while [ ! -e "$p" ] && [ "$p" != "/" ]; do
        p="$(dirname "$p")"
    done
    fst="$(findmnt --noheadings --output FSTYPE --target "$p" 2>/dev/null)"
    case "$fst" in
        ''|rootfs|tmpfs|ramfs|devtmpfs|overlay|zram|squashfs) return 1 ;;
    esac
    return 0
}

manifest_path() {
    # #1254: AICLI_MANIFEST_PATH redirects the manifest off USB flash for the L3.5
    # suite (test-only hook; unset in production -> the flash path).
    echo "${AICLI_MANIFEST_PATH:-$PLUGIN_BASE/layer_manifest.json}"
}

lifecycle_log_path() {
    # #1009: the lifecycle log is in the flash data folder (a hidden view can append there). An install that is not moved
    # yet still has it at the old path; the next host-side move renames it (SecretPaths::migrateFlashData).
    if [ -n "${AICLI_LIFECYCLE_LOG:-}" ]; then echo "$AICLI_LIFECYCLE_LOG"; return; fi
    if [ -e "$PLUGIN_BASE/lifecycle.log" ] && [ ! -e "$PLUGIN_BASE/data/lifecycle.log" ]; then
        echo "$PLUGIN_BASE/lifecycle.log"
    else
        mkdir -p "$PLUGIN_BASE/data" 2>/dev/null || true
        echo "$PLUGIN_BASE/data/lifecycle.log"
    fi
}

# home_mount <user>
home_mount() {
    local user
    user=$(_rp_normalize_user "${1:-root}")
    _rp_normalize "$MOUNT_ROOT/work/$user/home"
}

# agent_base
# SIDE_BY_SIDE_AGENT_INSTALLS.md Phase 1 (2026-09-09): the shell twin of PHP's
# AgentRegistry::agentBase() — the root directory holding every agent's own
# overlay-mounted directory, for callers that need to glob/iterate ALL agents
# rather than resolve one (agent_mount below is for that case).
agent_base() {
    _rp_normalize "$EMHTTP_AGENTS"
}

# agent_mount <agent_id>
# The STABLE name every ordinary caller should keep using — unchanged by
# SIDE_BY_SIDE_AGENT_INSTALLS.md Phase 2 (2026-09-09). Once an agent has been
# migrated to the versioned layout this is a symlink into
# agent_versions_dir/<generation>; file I/O through it (open/read/exec/npm
# require, etc.) is transparent either way. Callers that need the REAL,
# symlink-resolved location — because they are about to match a literal path
# against /proc/mounts, which records the kernel's real mount target and never
# the symlink name — must use agent_mount_real instead.
agent_mount() {
    local id="${1:-}"
    _rp_normalize "$EMHTTP_AGENTS/$id"
}

# agent_mount_real <agent_id>
# Phase 2: the REAL directory agent_mount's stable name currently resolves to.
# `readlink -f` follows the symlink (once migrated) all the way down; a
# not-yet-migrated legacy real directory, or an agent that was never installed,
# resolves to itself (readlink -f on a plain dir/absent path returns it
# unchanged when it exists, or fails — in which case we fall back to the
# stable path verbatim, exactly Phase 1's behaviour). This is the one function
# every /proc/mounts-literal-match call site (the busy-arbiter, lowerdir
# readers) must use instead of agent_mount, mirroring
# AgentRegistry::agentLiveMountTarget() on the PHP side.
agent_mount_real() {
    local id="${1:-}" stable resolved
    stable="$(agent_mount "$id")"
    resolved="$(readlink -f "$stable" 2>/dev/null)"
    if [ -n "$resolved" ]; then
        printf '%s\n' "$resolved"
    else
        printf '%s\n' "$stable"
    fi
}

# agent_versions_dir <agent_id>
# Phase 2: the directory holding every installed generation of one agent's
# overlay mountpoint — agents/.versions/<id>/. Mirrors the plugin's own
# .generations/<id> (generation.sh), one level deeper because this root also
# holds the OTHER agents' version directories side by side (agentBase() is
# shared across every agent id, .generations/<id> is already per-agent).
agent_versions_dir() {
    local id="${1:-}"
    _rp_normalize "$EMHTTP_AGENTS/.versions/$id"
}

# agent_versioned_mount <agent_id> <generation_id>
# Phase 2: the REAL, version-qualified overlay mountpoint for one generation of
# one agent — agents/.versions/<id>/<gen>. This is what op_mount actually binds
# the overlay to once the agent has at least one baked layer to derive <gen>
# from; agent_mount's stable name is then symlinked to it via
# agent_activate_stable_symlink below.
agent_versioned_mount() {
    local id="${1:-}" gen="${2:-}"
    _rp_normalize "$(agent_versions_dir "$id")/$gen"
}

# agent_activate_stable_symlink <agent_id> <generation_id> <versioned_mount>
# Phase 2: atomically point the stable agent_mount name at the freshly-bound
# versioned mount, mirroring aicli_activate_generation's `mv -Tf` swap
# (src/scripts/installer/generation.sh) — stage the new symlink under a
# temp name, then rename it over the stable name in one syscall so there is
# never a window where the stable name is missing or half-written. Must be
# called ONLY after the overlay at <versioned_mount> is confirmed mounted —
# op_mount's caller is responsible for that ordering (see its own comment):
# flipping this before the mount succeeds would let a new session resolve a
# name with nothing behind it yet.
#
# Handles the one-time migration case (the stable name is still a REAL
# directory — either a genuinely legacy pre-Phase-2 install, or this agent's
# very first versioned activation, where op_mount's step 2 `mkdir -p` created
# it empty): op_mount's busy-arbiter has, by the time this runs, already torn
# down whatever overlay used to be bound there (deferred instead of calling
# this at all if that teardown was not safe), so the directory is empty and
# safe to remove before the symlink takes its name — exactly the legacy-adopt
# step aicli_activate_generation performs for the plugin's own src/ directory.
#
# Also clears away any EMPTY leftover generation directory under this agent's
# agent_versions_dir. Since Phase 3 (2026-09-15) a sibling directory is NOT
# automatically stale — it may be a generation an older session is still
# running from — so the two guards below carry real weight rather than being
# belt-and-braces: a directory with an overlay bound to it is skipped outright,
# and `rmdir` (never `rm -rf`) means a directory with anything in it is refused
# rather than destroyed. Deciding which BOUND generations may be released is
# not this function's job; that is aicli_gc_agent_generations' reference-counted
# sweep (src/scripts/installer/generation.sh), which op_mount calls immediately
# after a successful activation.
agent_activate_stable_symlink() {
    local id="${1:-}" gen="${2:-}" versioned_mount="${3:-}"
    [ -n "$id" ] && [ -n "$gen" ] && [ -n "$versioned_mount" ] || return 1
    local stable rel_target link_tmp versions_dir gen_dir
    stable="$(agent_mount "$id")"
    rel_target=".versions/$id/$gen"

    if [ -e "$stable" ] && [ ! -L "$stable" ]; then
        # `rmdir` only — never `rm -rf`. By construction this should always be
        # an empty, just-unmounted overlay mountpoint (or one op_mount's own
        # step 2 `mkdir -p` created empty for a first-ever activation); if it
        # is somehow non-empty, that is unexpected and the safe failure mode
        # is to refuse the activation, not silently destroy whatever is really
        # in there. op_mount's caller already treats a failed activation as
        # non-fatal (the overlay stays correctly mounted, just not yet
        # reachable via the stable name) and retries on the next mount cycle.
        rmdir "$stable" 2>/dev/null || return 1
    fi

    link_tmp="${stable}.next.$$"
    rm -f "$link_tmp" 2>/dev/null
    ln -s "$rel_target" "$link_tmp" || return 1
    if ! mv -Tf "$link_tmp" "$stable"; then
        rm -f "$link_tmp"
        return 1
    fi

    versions_dir="$(agent_versions_dir "$id")"
    if [ -d "$versions_dir" ]; then
        for gen_dir in "$versions_dir"/*/; do
            [ -d "$gen_dir" ] || continue
            gen_dir="${gen_dir%/}"
            [ "$gen_dir" = "$versioned_mount" ] && continue
            mountpoint -q "$gen_dir" 2>/dev/null && continue
            rmdir "$gen_dir" 2>/dev/null || true
        done
    fi
    return 0
}

# ---- Phase 3: side-by-side generations ---------------------------------------
# docs/specs/SIDE_BY_SIDE_AGENT_INSTALLS.md Phase 3 (2026-09-15). Phase 2 gave
# one agent a version-qualified mountpoint behind a stable symlink but kept a
# SINGLE writable upper per agent, so only one generation could ever be live.
# These helpers add the per-generation writable layer and the small state record
# that makes two live generations of one agent safe.
#
# The entity key trick: _entity_paths (common.sh) already derives upper/work
# from an entity id. A generation-scoped upper is therefore just that same
# derivation keyed by "<id>@<gen>" instead of "<id>" — no second, parallel path
# grammar to keep in sync, and zram mode gets versioned uppers for free.

# agent_generation_entity_key <agent_id> <generation_id>
# The entity id _entity_paths should key this generation's upper/work on.
agent_generation_entity_key() {
    local id="${1:-}" gen="${2:-}"
    if [ -z "$gen" ]; then
        printf '%s\n' "$id"
    else
        printf '%s@%s\n' "$id" "$gen"
    fi
}

# agent_generation_state_dir <agent_id>
# Holds one small key=value record per generation. It CANNOT live inside the
# generation directory itself — that directory is the overlay mountpoint, so
# anything written there before the mount is shadowed by it, and anything
# written after lands in the generation's own upper. A sibling dot-directory
# under agent_versions_dir is outside every mountpoint and survives both.
agent_generation_state_dir() {
    local id="${1:-}"
    _rp_normalize "$(agent_versions_dir "$id")/.state"
}

# agent_generation_state_file <agent_id> <generation_id>
agent_generation_state_file() {
    local id="${1:-}" gen="${2:-}"
    _rp_normalize "$(agent_generation_state_dir "$id")/$gen.env"
}

# agent_generation_state_set <agent_id> <generation_id> <key> <value>
# Upserts one key. Atomic temp+rename so a concurrent reader never sees a
# half-written record (the same discipline agent_activate_stable_symlink uses
# for the symlink itself). Keys are [a-z_]; a value may not contain a newline.
agent_generation_state_set() {
    local id="${1:-}" gen="${2:-}" key="${3:-}" val="${4:-}" f tmp
    [ -n "$id" ] && [ -n "$gen" ] && [ -n "$key" ] || return 1
    case "$key" in *[!a-z_]*) return 1 ;; esac
    case "$val" in *$'\n'*) return 1 ;; esac
    f="$(agent_generation_state_file "$id" "$gen")"
    mkdir -p "$(dirname "$f")" 2>/dev/null || return 1
    tmp="$f.tmp.$$"
    { [ -f "$f" ] && grep -v "^${key}=" "$f" 2>/dev/null; printf '%s=%s\n' "$key" "$val"; } > "$tmp" || { rm -f "$tmp"; return 1; }
    mv -f "$tmp" "$f" || { rm -f "$tmp"; return 1; }
    return 0
}

# agent_generation_state_get <agent_id> <generation_id> <key>
# Echoes the value, or nothing when the record or key is absent.
agent_generation_state_get() {
    local id="${1:-}" gen="${2:-}" key="${3:-}" f
    [ -n "$id" ] && [ -n "$gen" ] && [ -n "$key" ] || return 1
    f="$(agent_generation_state_file "$id" "$gen")"
    [ -f "$f" ] || return 1
    sed -n "s/^${key}=//p" "$f" 2>/dev/null | tail -1
}

# agent_generation_state_clear <agent_id> <generation_id>
agent_generation_state_clear() {
    local id="${1:-}" gen="${2:-}"
    [ -n "$id" ] && [ -n "$gen" ] || return 1
    rm -f "$(agent_generation_state_file "$id" "$gen")" 2>/dev/null
    return 0
}

# agent_live_generation <agent_id>
# The generation id the stable agent_mount symlink currently points at, or
# nothing when the agent is not on the versioned layout yet. Reads the link
# text rather than the resolved path so it works even if the target is
# missing (a half-failed activation) — the caller wants to know what was
# ACTIVATED, not what happens to exist.
agent_live_generation() {
    local id="${1:-}" stable target
    stable="$(agent_mount "$id")"
    [ -L "$stable" ] || return 1
    target="$(readlink "$stable" 2>/dev/null)" || return 1
    case "$target" in
        ".versions/$id/"*) printf '%s\n' "${target#.versions/$id/}" ;;
        *) return 1 ;;
    esac
}

# agent_mounted_generations <agent_id>
# Every generation id of this agent with a live overlay bound to it, newest
# first by directory mtime. A directory with no overlay bound is NOT listed —
# it is an empty leftover, not a generation anything can be running from.
agent_mounted_generations() {
    local id="${1:-}" versions_dir gen_dir
    versions_dir="$(agent_versions_dir "$id")"
    [ -d "$versions_dir" ] || return 0
    for gen_dir in $(ls -1dt "$versions_dir"/*/ 2>/dev/null); do
        gen_dir="${gen_dir%/}"
        case "$(basename -- "$gen_dir")" in .*) continue ;; esac
        mountpoint -q "$gen_dir" 2>/dev/null || continue
        basename -- "$gen_dir"
    done
}

# agent_generation_count <agent_id> — how many generations are bound right now.
agent_generation_count() {
    agent_mounted_generations "${1:-}" | grep -c . || true
}

# agent_generation_bound_upper <agent_id> <generation_id> [option]
# The writable layer the kernel is ACTUALLY using for this generation, read out
# of /proc/mounts rather than derived. `option` selects which overlay option to
# read — "upperdir" (default) or "workdir"; both must come from the same place,
# because the two are not derivable from one another in every upper mode (a zram
# upper is <base>/<id>/upper and <base>/<id>/work, a disk upper is _upper/<id>
# and _work/<id> — no single string substitution covers both).
#
# Needed for generations bound by the Phase 2 code, which wrote no state record
# because there was only one writable layer per agent. Deriving their layer would
# guess wrong: they use the id-keyed path, not the versioned one. Reading the
# mount table is the only answer that cannot be wrong, and it is what lets a
# superseded generation's layer be reclaimed instead of stranded on flash.
agent_generation_bound_upper() {
    local id="${1:-}" gen="${2:-}" opt="${3:-upperdir}" target line
    [ -n "$id" ] && [ -n "$gen" ] || return 1
    target="$(agent_versioned_mount "$id" "$gen")"
    while IFS= read -r line; do
        case "$line" in
            "overlay $target overlay "*)
                # Take FIELD 4 (the option list) before splitting on commas. A
                # /proc/mounts line ends with two more space-separated fields,
                # so splitting the whole line would return "<path> 0 0" whenever
                # the option asked for happens to be the last one — which it is
                # for workdir on a mount without redirect_dir. Caught by the
                # test, not by reading the kernel's output for one example mount.
                # A path with a space is octal-escaped by the kernel and is not a
                # shape this plugin creates.
                printf '%s\n' "$line" | awk '{print $4}' | tr ',' '\n' | sed -n "s/^${opt}=//p" | head -1
                return 0
                ;;
        esac
    done < "${AICLI_PROC_MOUNTS:-/proc/mounts}"
    return 1
}

# agent_generation_upper_is_shared <agent_id> <generation_id> <upper_path>
# True when a generation OTHER than <generation_id> records the same writable
# layer. The reaper asks this before removing a layer that is not version-keyed:
# the one thing it must never do is delete a layer another generation is still
# mounted on.
agent_generation_upper_is_shared() {
    local id="${1:-}" gen="${2:-}" upper="${3:-}" f other
    [ -n "$id" ] && [ -n "$upper" ] || return 1
    for f in "$(agent_generation_state_dir "$id")"/*.env; do
        [ -f "$f" ] || continue
        other="$(basename -- "$f" .env)"
        [ "$other" = "$gen" ] && continue
        [ "$(agent_generation_state_get "$id" "$other" upper 2>/dev/null || true)" = "$upper" ] && return 0
    done
    return 1
}

# agent_upper_is_stale <upper_dir> <layer_file>   (#859)
# True when the writable layer holds at least one regular file and NO file is
# newer than the layer. Work that is not baked yet is always newer than the
# newest baked layer, so such a layer holds only files of an older install that a
# bake already passed. It must never sit above that layer: it hides the layer.
# PURE: it reads modification times and changes nothing.
agent_upper_is_stale() {
    local upper="${1:-}" layer="${2:-}"
    [ -d "$upper" ] && [ -n "$layer" ] && [ -e "$layer" ] || return 1
    [ -n "$(find "$upper" -type f -print -quit 2>/dev/null)" ] || return 1
    [ -z "$(find "$upper" -type f -newer "$layer" -print -quit 2>/dev/null)" ]
}

# agent_quarantine_stale_upper <upper_dir> <work_dir>   (#859)
# Rename a stale writable layer (and its work dir) to "<name>.stale-<UTC time>"
# beside it. No overlay mounts that name, and nothing is deleted: the files stay
# on flash until the person removes them (an agent uninstall removes them too).
# Prints the new upper path. Returns 1 when the rename fails.
agent_quarantine_stale_upper() {
    local upper="${1:-}" work="${2:-}" stamp dest
    [ -d "$upper" ] || return 1
    stamp="$(date -u +%Y%m%dT%H%M%SZ)"
    dest="${upper%/}.stale-$stamp"
    [ ! -e "$dest" ] || dest="$dest-$$"
    mv -T "$upper" "$dest" 2>/dev/null || return 1
    if [ -n "$work" ] && [ -d "$work" ]; then
        mv -T "$work" "${work%/}.stale-$stamp" 2>/dev/null || true
    fi
    printf '%s\n' "$dest"
}

# agent_staging_mount <agent_id>
# SIDE_BY_SIDE_AGENT_INSTALLS.md Phase 3 (2026-09-15): where a NEW version of an
# agent is installed, while the version in service keeps running untouched.
#
# The install cannot write into the live generation's layer. Today `npm install`
# runs straight against the merged view of the live mount, so the new version is
# in the running sessions' own writable layer before the mount swap is even
# considered — which is why an upgrade had to close every session first. Giving
# the install a mount of its own, over the SAME read-only lower stack but with a
# fresh writable layer of its own, is what makes "install now, switch when you
# reload" true rather than nearly true.
#
# It sits under the agents root (a dot-directory, so it can never be mistaken
# for an agent id) rather than in /tmp: it is the same filesystem shape the
# final mount has, and an npm tree that resolves through the same number of
# directory levels is one fewer difference between staging and serving.
agent_staging_mount() {
    local id="${1:-}"
    _rp_normalize "$EMHTTP_AGENTS/.staging/$id"
}

# agent_staging_entity_key <agent_id>
# The entity key the staging writable layer is derived from. Deliberately shares
# the "<id>@<suffix>" grammar of a generation key so a stray staging layer is
# recognisable next to the real ones — but "@staging" can never collide with a
# real generation id, which always ends in a 16-hex content digest.
agent_staging_entity_key() {
    printf '%s@staging\n' "${1:-}"
}

# aicli_notify_importance <severity> -> normal | warning | alert (#1319)
# Unraid's notify script accepts only these three for -i. Any other word finds no
# setting there, so the notice goes to the archive only (no pop-up, bell or e-mail).
# One rule for every script. The PHP twin is NotifyImportance::map().
aicli_notify_importance() {
    case "${1:-}" in
        alert|critical|error|fatal|urgent) echo alert ;;
        warning|warn)                      echo warning ;;
        *)                                 echo normal ;;
    esac
}

# aicli_notify_bin -> the notify program. AICLI_NOTIFY_BIN replaces it in tests.
aicli_notify_bin() {
    echo "${AICLI_NOTIFY_BIN:-/usr/local/emhttp/plugins/dynamix/scripts/notify}"
}

# aicli_notify_send <severity> <subject> <description> [link]
# Send one Unraid notice: event AICliAgents, subject -s, text in -d (a non-empty
# description; -m would show "No description"), importance mapped. Best effort.
aicli_notify_send() {
    local sev subj desc link bin
    sev="$(aicli_notify_importance "${1:-}")"; subj="${2:-AICliAgents}"
    desc="${3:-}"; link="${4:-}"; bin="$(aicli_notify_bin)"
    [ -n "$desc" ] || desc="$subj"
    [ -x "$bin" ] || return 0
    if [ -n "$link" ]; then
        "$bin" -e "AICliAgents" -s "$subj" -d "$desc" -i "$sev" -l "$link" 2>/dev/null || true
    else
        "$bin" -e "AICliAgents" -s "$subj" -d "$desc" -i "$sev" 2>/dev/null || true
    fi
    return 0
}

# ---- #1310: the notice router (bash twin of PHP NoticeRouter) ------------------
# docs/specs/NOTICE_ROUTING.md. Every script notice goes through aicli_notice_send. It decides the
# push to Unraid from the server setting notice_push_level, and it writes a sticky Activity tray
# notice. aicli_notify_send above is called only from here. Keep the table in step with
# NoticeRouter::CATALOG (a guard test compares them).
_RP_SCRIPTS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." 2>/dev/null && pwd)"

# aicli_notice_class <key> <severity> -> urgent | routine (the run and approval keys are PHP only)
# An unknown key is urgent when its severity maps to alert, so a new caller never hides an urgent notice.
aicli_notice_class() {
    case "${1:-}" in
        consolidation_disabled|storage_path_drift|missing_layer|layer_corruption|bake_no_space) echo urgent ;;
        storage_target_timeout|storage_pressure_critical|boot_disk_critical|layer_damaged_at_mount|fat32_refused) echo urgent ;;
        op_timeout|agent_update_not_activated|convert_done|convert_failed|consolidate_incomplete) echo routine ;;
        storage_pressure_high|maintenance_waiting|boot_disk_warning) echo routine ;;
        boot_tidy_started|boot_tidy_postponed|boot_tidy_finished) echo routine ;;
        *)
            if [ "$(aicli_notify_importance "${2:-}")" = "alert" ]; then echo urgent; else echo routine; fi ;;
    esac
}

# aicli_notice_own_row <key> -> 0 when the caller already writes its own tray row for this notice
aicli_notice_own_row() {
    case "${1:-}" in
        bake_no_space|boot_disk_critical|maintenance_waiting|boot_disk_warning) return 0 ;;
        *) return 1 ;;
    esac
}

# aicli_notice_level -> urgent_and_needs_me | urgent_only | everything | none (a bad value reads as the default)
aicli_notice_level() {
    local v; v="$(_rp_read_cfg notice_push_level 2>/dev/null)"
    case "$v" in
        urgent_and_needs_me|urgent_only|everything|none) echo "$v" ;;
        *) echo urgent_and_needs_me ;;
    esac
}

# aicli_notice_should_push <class> <level> <approvals 0|1> -> 0 when the notice goes to Unraid
aicli_notice_should_push() {
    local class="${1:-routine}" level="${2:-urgent_and_needs_me}" approvals="${3:-1}"
    case "$level" in
        none)         return 1 ;;
        urgent_only)  [ "$class" = "urgent" ] ;;
        everything)   [ "$class" != "approval" ] || [ "$approvals" != "0" ] ;;
        *)            [ "$class" = "urgent" ] || [ "$class" = "needs_me" ] || { [ "$class" = "approval" ] && [ "$approvals" != "0" ]; } ;;
    esac
}

# The overrides of the php program, of the tray script and of the synchronous tray write count only in test mode
# (AICLI_NOTICE_TEST_MODE=1), like the fixed program path of the PHP router. Else the fixed paths are used.
aicli_notice_php_bin() {
    if [ "${AICLI_NOTICE_TEST_MODE:-}" = "1" ] && [ -n "${AICLI_PHP_BIN:-}" ]; then echo "$AICLI_PHP_BIN"; else echo php; fi
}
aicli_notice_tray_script() {
    if [ "${AICLI_NOTICE_TEST_MODE:-}" = "1" ] && [ -n "${AICLI_NOTICE_TRAY_SCRIPT:-}" ]; then
        echo "$AICLI_NOTICE_TRAY_SCRIPT"
    else
        echo "${_RP_SCRIPTS_DIR}/notice-tray.php"
    fi
}

# aicli_notice_tray <key> <severity> <subject> <description> [identity]
# The sticky Activity tray notice, written by a PHP child (notice-tray.php) that runs DETACHED in the background with
# a 5 second limit, so it can never stall the supervisor loop. The identity (the rate key) makes the row stable.
# Best effort. Skipped when AICLI_NOTICE_TRAY=0, in a test run (AICLI_JOBS_DIR set), without php, or without the file.
aicli_notice_tray() {
    [ "${AICLI_NOTICE_TRAY:-1}" != "0" ] || return 0
    [ -z "${AICLI_JOBS_DIR:-}" ] || return 0
    local php script
    php="$(aicli_notice_php_bin)"; script="$(aicli_notice_tray_script)"
    command -v "$php" >/dev/null 2>&1 || return 0
    [ -f "$script" ] || return 0
    if [ "${AICLI_NOTICE_TEST_MODE:-}" = "1" ] && [ "${AICLI_NOTICE_TRAY_SYNC:-}" = "1" ]; then
        timeout 5 "$php" -d display_errors=0 "$script" "$1" "$2" "$3" "$4" "${5:-}" >/dev/null 2>&1 || true
        return 0
    fi
    (
        if [ -n "${SUP_LOCK_FD:-}" ]; then
            exec {SUP_LOCK_FD}>&-
        fi
        timeout 5 "$php" -d display_errors=0 "$script" "$1" "$2" "$3" "$4" "${5:-}" >/dev/null 2>&1
    ) >/dev/null 2>&1 &
    disown 2>/dev/null || true
    return 0
}

# aicli_entity_label <entity> — a plain name for a notice text (#1315).
# home/root -> "the home of root"; agent/claude-code -> "the agent claude-code". Other values stay as they are.
aicli_entity_label() {
    local e="${1:-}"
    case "$e" in
        '')       printf '%s\n' "a home or agent" ;;
        home/*)   printf 'the home of %s\n' "${e#home/}" ;;
        agent/*)  printf 'the agent %s\n' "${e#agent/}" ;;
        *)        printf '%s\n' "$e" ;;
    esac
}

# aicli_entity_label_cap <entity> — the same name with a capital first letter, for the start of a sentence (#1315).
aicli_entity_label_cap() {
    local l first rest
    l="$(aicli_entity_label "${1:-}")"
    first="${l:0:1}"; rest="${l:1}"
    printf '%s%s\n' "$(printf '%s' "$first" | tr '[:lower:]' '[:upper:]')" "$rest"
}

# aicli_minutes_text <seconds> — "less than a minute", "1 minute", "5 minutes" (#1315).
aicli_minutes_text() {
    local s="${1:-0}" m
    case "$s" in ''|*[!0-9]*) s=0 ;; esac
    m=$(( s / 60 ))
    if [ "$m" -lt 1 ]; then printf 'less than a minute\n'
    elif [ "$m" -eq 1 ]; then printf '1 minute\n'
    else printf '%s minutes\n' "$m"; fi
}

# aicli_notice_send <key> <severity> <subject> <description> [link] [identity]
# Decide, push (if the level says so) and write the tray notice (unless the caller has its own row). Best effort.
aicli_notice_send() {
    local key="${1:-}" sev="${2:-normal}" subj="${3:-AICliAgents}" desc="${4:-}" link="${5:-}" identity="${6:-}"
    local class level approvals
    [ -n "$desc" ] || desc="$subj"
    class="$(aicli_notice_class "$key" "$sev")"
    level="$(aicli_notice_level)"
    approvals="$(_rp_read_cfg notice_push_approvals 2>/dev/null)"
    [ "$approvals" = "0" ] || approvals=1
    if aicli_notice_should_push "$class" "$level" "$approvals"; then
        aicli_notify_send "$sev" "$subj" "$desc" "$link"
    fi
    if ! aicli_notice_own_row "$key"; then
        aicli_notice_tray "$key" "$sev" "$subj" "$desc" "$identity"
    fi
    return 0
}

# zram_upper <type> <id>
# type: home or agent
zram_upper() {
    local type="${1:-}"
    local id="${2:-}"
    _rp_normalize "$ZRAM_BASE/${type}s/$id/upper"
}

# zram_work <type> <id>
zram_work() {
    local type="${1:-}"
    local id="${2:-}"
    _rp_normalize "$ZRAM_BASE/${type}s/$id/work"
}

# ---- #372: the upper a home REALLY uses --------------------------------------
# docs/specs/HOME_STORAGE_LIFECYCLE.md "2026-09-30 — the live mount wins".
# The supervisor and the shutdown bake do not source common.sh, so they read the
# mount table here. A mounted home's upper is the overlay's own upperdir, in
# whatever mode it was mounted (zram or disk); the policy mode applies only to a
# new mount. AICLI_PROC_MOUNTS stubs the table for unit tests.

# _rp_overlay_upper_at <mnt> -> the upperdir of the overlay mounted at exactly
# <mnt> (the last row wins). Returns 1 when none is mounted there.
_rp_overlay_upper_at() {
    local mnt="${1:-}"
    [ -n "$mnt" ] || return 1
    awk -v m="$mnt" '
        $2==m && $3=="overlay" {
            v = ""; n = split($4, a, ",")
            for (i = 1; i <= n; i++) if (index(a[i], "upperdir=") == 1) v = substr(a[i], 10)
            last = v; found = 1
        }
        END { if (found && last != "") { print last; exit 0 } exit 1 }' "${AICLI_PROC_MOUNTS:-/proc/mounts}" 2>/dev/null
}

# home_live_upper <user> -> the upper of the mounted home overlay; when the home
# is not mounted, the zram upper (the only upper that exists without a mount and
# is lost at a reboot).
home_live_upper() {
    local up
    up="$(_rp_overlay_upper_at "$(home_mount "${1:-root}")")" && [ -n "$up" ] && { printf '%s\n' "$up"; return 0; }
    zram_upper home "$(_rp_normalize_user "${1:-root}")"
}

# home_uppers_live -> one line "<user><TAB><upper>" for each home that has an
# upper to save: every home overlay mounted at $MOUNT_ROOT/work/<user>/home
# (its live upper, zram or disk), then every zram home upper whose home is not
# mounted. Never lists one home twice.
home_uppers_live() {
    local seen=" " user up d
    while IFS=$'\t' read -r user up; do
        [ -n "$user" ] && [ -n "$up" ] || continue
        case "$seen" in *" $user "*) continue ;; esac
        seen="$seen$user "
        printf '%s\t%s\n' "$user" "$up"
    done < <(awk -v r="$MOUNT_ROOT/work/" '
        $3=="overlay" && index($2, r) == 1 {
            rest = substr($2, length(r) + 1)
            if (rest !~ /^[^\/]+\/home$/) next
            u = rest; sub(/\/home$/, "", u)
            v = ""; n = split($4, a, ",")
            for (i = 1; i <= n; i++) if (index(a[i], "upperdir=") == 1) v = substr(a[i], 10)
            if (v != "") up[u] = v
        }
        END { for (u in up) printf "%s\t%s\n", u, up[u] }' "${AICLI_PROC_MOUNTS:-/proc/mounts}" 2>/dev/null | sort)
    for d in "$ZRAM_BASE/homes"/*/upper; do
        [ -d "$d" ] || continue
        user="${d%/upper}"; user="${user##*/}"
        case "$seen" in *" $user "*) continue ;; esac
        seen="$seen$user "
        printf '%s\t%s\n' "$user" "$d"
    done
}

# home_uppers_shutdown_order -> home_uppers_live, the uppers in RAM (zram) first:
# they are lost at power-off, so they get the shutdown time budget first. A disk
# upper survives the power-off, and the next mount adopts it, but it is baked too.
home_uppers_shutdown_order() {
    local all
    all="$(home_uppers_live)"
    [ -n "$all" ] || return 0
    printf '%s\n' "$all" | awk -F'\t' -v z="$ZRAM_BASE/" 'NF>=2 && index($2, z) == 1'
    printf '%s\n' "$all" | awk -F'\t' -v z="$ZRAM_BASE/" 'NF>=2 && index($2, z) != 1'
}

# ---- Lifecycle log writer ---------------------------------------------------

# lifecycle_log <level> <component> <event> [json_payload]
#
# Appends one structured line to the lifecycle log on flash.
# Line format: <iso8601_ts> | <level> | <component> | <event> | <json_payload>
#
# Uses `flock` for concurrent-write safety. Rotates if file exceeds 1 MB.
# No external dependencies beyond bash + coreutils (stat, mv, date).
#
# Rotation: current → .1, .1 → .2, .2 → .3, .3 dropped. Keeps 3 generations.

_LIFECYCLE_LOG_MAX_BYTES=1048576   # 1 MB
_LIFECYCLE_LOG_GENERATIONS=3

lifecycle_log() {
    local level="${1:-info}"
    local component="${2:-shell}"
    local event="${3:-}"
    # "${4:-{}}" is NOT a default of {}: bash ends the expansion at the first
    # "}", so every given payload got a stray "}" (HOME_BACKUP.md 2026-09-29).
    local payload_json="${4-}"
    [ -n "$payload_json" ] || payload_json='{}'

    local log_file
    log_file=$(lifecycle_log_path)
    local log_dir
    log_dir=$(dirname "$log_file")

    # #1009: the flash data folder is writable by a helper. Never append or rotate through a link that it planted there:
    # the folder, the log or one of its rotation names being a link refuses the write.
    case "$log_file" in
        "$PLUGIN_BASE"/data/*)
            if [ -L "$PLUGIN_BASE/data" ] || [ -L "$log_file" ] || [ -L "${log_file}.1" ] || [ -L "${log_file}.2" ] || [ -L "${log_file}.3" ]; then
                return 1
            fi
            ;;
    esac

    # Ensure directory exists
    [ -d "$log_dir" ] || mkdir -p "$log_dir" 2>/dev/null || return 1

    # Auto-rotate before writing
    _lifecycle_rotate_if_needed "$log_file"

    # R-06 (#1370): merge the inherited trace id into the payload as an additive
    # "_trace" key (mirrors PHP LifecycleLogService). Only when the payload is a
    # JSON object AND doesn't already carry one; the id shape is validated at
    # every producer ([a-z0-9]{4,16}), and a malformed env value is dropped here
    # too so it can never corrupt the JSON.
    if [ -n "${AICLI_TRACE_ID:-}" ]; then
        case "$AICLI_TRACE_ID" in
            *[!a-z0-9]*) : ;;  # malformed — skip
            *)
                if [ "${#AICLI_TRACE_ID}" -ge 4 ] && [ "${#AICLI_TRACE_ID}" -le 16 ]; then
                    case "$payload_json" in
                        *'"_trace"'*) : ;;  # already present
                        "{}") payload_json="{\"_trace\":\"$AICLI_TRACE_ID\"}" ;;
                        \{*)  payload_json="{\"_trace\":\"$AICLI_TRACE_ID\",${payload_json#\{}" ;;
                    esac
                fi
                ;;
        esac
    fi

    # Build the log line
    local ts
    ts=$(date -u '+%Y-%m-%dT%H:%M:%SZ' 2>/dev/null || echo '1970-01-01T00:00:00Z')
    local line
    line="${ts} | ${level} | ${component} | ${event} | ${payload_json}"

    # Append with exclusive lock (fd 9)
    # The lock file is on /var/run (tmpfs), not on /boot (flash).
    local lock_file="/var/run/aicli-lifecycle-log.lock"
    (
        flock -x 9 2>/dev/null
        printf '%s\n' "$line" >> "$log_file"
    ) 9>>"$lock_file" 2>/dev/null

    return 0
}

# _lifecycle_rotate_if_needed <log_file>
_lifecycle_rotate_if_needed() {
    local log_file="$1"

    [ -f "$log_file" ] || return 0

    local size
    size=$(stat -c '%s' "$log_file" 2>/dev/null || echo 0)
    [ "$size" -ge "$_LIFECYCLE_LOG_MAX_BYTES" ] || return 0

    # Shift: drop .3, rename .2→.3, .1→.2, current→.1
    local gen
    for gen in $( seq $_LIFECYCLE_LOG_GENERATIONS -1 1 ); do
        local src="${log_file}.${gen}"
        local dst="${log_file}.$((gen + 1))"
        if [ -f "$src" ]; then
            if [ "$gen" -eq "$_LIFECYCLE_LOG_GENERATIONS" ]; then
                rm -f "$src" 2>/dev/null
            else
                mv -f "$src" "$dst" 2>/dev/null
            fi
        fi
    done

    mv -f "$log_file" "${log_file}.1" 2>/dev/null
}
