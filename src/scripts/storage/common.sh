#!/bin/bash
source "$(dirname "${BASH_SOURCE[0]}")/resolve_paths.sh" || { echo 'resolve_paths.sh missing' >&2; exit 1; }
# AICliAgents: Shared Storage Functions
# Sourced by all storage scripts for consistent validation and logging.

PLUGIN_BIN="/usr/local/emhttp/plugins/unraid-aicliagents/bin"
ZRAM_BASE="${MOUNT_ROOT}/zram_upper"
DEBUG_LOG="${AICLI_DEBUG_LOG:-${MOUNT_ROOT}/debug.log}"

# #1322: detect_backend.sh provides the GENUINE device test (entity_upper_mode /
# backend_for) that _entity_paths uses for the zram-vs-disk upper-mode. It is a
# self-contained, dependency-free pure-function lib — source it here (guarded) so it
# is available everywhere common.sh is, not only where storagectl sources it.
if ! declare -f entity_upper_mode >/dev/null 2>&1; then
    _cmn_storage_dir="$(cd "$(dirname "${BASH_SOURCE[0]:-$0}")" 2>/dev/null && pwd)"
    if [ -f "$_cmn_storage_dir/detect_backend.sh" ]; then
        # shellcheck source=detect_backend.sh
        source "$_cmn_storage_dir/detect_backend.sh" 2>/dev/null || true
    fi
    unset _cmn_storage_dir
fi

# BOOT_DISK_SPACE.md R5: cache folders of a plain-folder home (RAM or pool).
if ! declare -f home_cache_apply >/dev/null 2>&1; then
    _cmn_hc_dir="$(cd "$(dirname "${BASH_SOURCE[0]:-$0}")" 2>/dev/null && pwd)"
    # shellcheck source=home_cache.sh
    [ -f "$_cmn_hc_dir/home_cache.sh" ] && source "$_cmn_hc_dir/home_cache.sh" 2>/dev/null
    unset _cmn_hc_dir
fi

# Ensure debug log directory exists
mkdir -p "$(dirname "$DEBUG_LOG")"

export PATH="$PLUGIN_BIN:$PATH"

get_ts() { date '+%Y-%m-%d %H:%M:%S'; }

# ---------------------------------------------------------------------------
# R-06 (#1370) trace correlation.
# _trace_tag -> "[t:<id>] " when AICLI_TRACE_ID is inherited (exported by the
# PHP exec sites / the supervisor's op dispatch), '' otherwise. Storage scripts
# splice it into their log prefixes so a debug.log grep on [t:<id>] joins the
# shell lines to the originating AJAX request.
# ---------------------------------------------------------------------------
_trace_tag() { printf '%s' "${AICLI_TRACE_ID:+[t:$AICLI_TRACE_ID] }"; }

# cmn_log <LEVL> <CTX> <message...> — THE central debug-log writer for storage
# scripts: "[ts] [LEVL] [CTX] [t:<id>] message". New code should use this (or a
# per-script wrapper that includes $(_trace_tag)) instead of hand-rolled echoes.
cmn_log() {
    local _cl_level="${1:-INFO}" _cl_ctx="${2:-storage}"
    shift 2 2>/dev/null || true
    echo "[$(get_ts)] [$_cl_level] [$_cl_ctx] $(_trace_tag)$*" >> "$DEBUG_LOG"
}

# guard_path: Validate a path before destructive operations.
# Usage: guard_path "/some/path" "description"
# Returns 1 if the path is unsafe (empty, root, or outside allowed prefixes).
guard_path() {
    local path="$1"
    local label="${2:-path}"

    # Reject empty paths
    if [ -z "$path" ]; then
        echo "[$(get_ts)] [ERR!] [guard_path] $label is empty" >> "$DEBUG_LOG"
        return 1
    fi

    # Reject root or near-root paths
    if [ "$path" = "/" ] || [ "$path" = "/tmp" ] || [ "$path" = "/mnt" ] || [ "$path" = "/usr" ]; then
        echo "[$(get_ts)] [ERR!] [guard_path] $label is a system root: $path" >> "$DEBUG_LOG"
        return 1
    fi

    # Allowlist of plugin-internal prefixes (work / cache / config / staging dirs).
    # These are hardcoded because they must always be writable and the user can't
    # relocate them.
    local allowed=0
    case "$path" in
        "${MOUNT_ROOT}/zram_upper"|"${MOUNT_ROOT}/zram_upper/"*) allowed=1 ;;
        "${MOUNT_ROOT}"|"${MOUNT_ROOT}/"*) allowed=1 ;;
        /usr/local/emhttp/plugins/unraid-aicliagents|/usr/local/emhttp/plugins/unraid-aicliagents/*) allowed=1 ;;
        "${PLUGIN_BASE}"|"${PLUGIN_BASE}/"*) allowed=1 ;;
    esac

    # GitHub #47: a new install keeps its storage in <boot>/aicliagents/persistence, outside /boot/config
    # (STORAGE_OUTSIDE_BOOT_CONFIG.md, #1090). The same formula as aicli_boot_storage_root in
    # installer/storage_location.sh and SecretPaths::bootStorageRoot(); AICLI_BOOT_STORAGE_ROOT is the test seam.
    if [ "$allowed" -ne 1 ]; then
        local boot_root
        if [ -n "${AICLI_BOOT_STORAGE_ROOT:-}" ]; then
            boot_root="${AICLI_BOOT_STORAGE_ROOT%/}"
        else
            boot_root="${PLUGIN_BASE%/config/plugins/unraid-aicliagents}"
            if [ "$boot_root" = "$PLUGIN_BASE" ]; then boot_root="$(dirname "$PLUGIN_BASE")/boot"; fi
            boot_root="$boot_root/aicliagents/persistence"
        fi
        case "$path" in
            "$boot_root"|"$boot_root/"*) allowed=1 ;;
        esac
    fi

    # User-configurable persistence paths under /mnt/. Allow any pool except the
    # mounts that aren't valid persistence roots. Rejecting only the explicit
    # system mounts means Unraid user-pools (e.g. /mnt/cache, /mnt/cache_nvme,
    # /mnt/scratch_old, /mnt/zfs_pool, custom names from disks.ini) all work.
    # S-02 (#1352): /mnt/disks and /mnt/addons are real Unassigned Devices mount
    # roots (NOT tmpfs — the old comment was wrong); /mnt/addons is the UD-blessed
    # path for plugin-owned devices. A sub-directory UNDER a mounted UD device is a
    # valid persist target; the device mount point itself (/mnt/disks/<label>) and
    # the bare roots are not — only a sub-path is useful, and requiring one avoids
    # accepting the mount-point parents as target roots. /mnt/remotes (network
    # shares) and /mnt/rootshare (Unraid root export) stay denied for persistence.
    if [ "$allowed" -ne 1 ]; then
        case "$path" in
            /mnt/disks/*/*)                 allowed=1 ;;  # UD block device sub-dir: /mnt/disks/<label>/<sub>
            /mnt/addons/*/*)                allowed=1 ;;  # UD blessed plugin-owned device sub-dir
            /mnt/disks|/mnt/disks/*)        : ;;  # bare UD root or device mount point — not a persist root
            /mnt/addons|/mnt/addons/*)      : ;;  # bare UD root or device mount point — not a persist root
            /mnt/remotes|/mnt/remotes/*)    : ;;  # network shares (CIFS/NFS) — refused for persistence
            /mnt/rootshare|/mnt/rootshare/*) : ;; # Unraid root export — not a user data path
            /mnt/*/*)                       allowed=1 ;;  # any pool: /mnt/<name>/<sub>
            /mnt/disk[0-9]*)                allowed=1 ;;  # array disks: /mnt/disk1, /mnt/disk2, ...
            /mnt/*)                         allowed=1 ;;  # GitHub #15: bare pool root, e.g. /mnt/storage —
                                                           # StorageTargetService offers this shape at picker
                                                           # rank 2. Every deny arm above (disks/addons/remotes/
                                                           # rootshare, bare or with a sub-path) already matched
                                                           # and returned before reaching this catch-all, so it
                                                           # only ever accepts a genuine custom pool name.
        esac
    fi

    if [ "$allowed" -ne 1 ]; then
        echo "[$(get_ts)] [ERR!] [guard_path] $label outside allowed prefixes: $path" >> "$DEBUG_LOG"
        return 1
    fi

    return 0
}

# _durable_fstype_ok <fstype> -> 0 if the fstype is a DURABLE backing store (survives
# reboot), 1 if VOLATILE (RAM/overlay). An unknown fstype errs DURABLE (return 0) so a
# new/exotic REAL disk is never wrongly refused. Pure (no findmnt) → unit-testable.
# #1317: zfs is durable (Unraid ZFS-backed /boot + ZFS pools) — it was falling through
# to the "unknown fstype -> treating as durable" warn arm.
_durable_fstype_ok() {
    case "${1:-}" in
        ext4|xfs|btrfs|zfs|vfat|exfat|f2fs|ntfs|fuseblk) return 0 ;;
        tmpfs|ramfs|devtmpfs|overlay|zram|squashfs)      return 1 ;;
        *)                                               return 0 ;;
    esac
}

# _assert_persist_durable: Validate that a persistence path is on a durable filesystem.
# Uses findmnt to resolve the actual fstype — immune to tmpfs bind-mounts that look like
# valid paths. Spec #341.
# Usage: _assert_persist_durable "/some/persist/path"
# Returns 1 (and logs) if non-durable or findmnt fails; caller must exit on failure.
_assert_persist_durable() {
    local path="$1"
    if ! command -v findmnt >/dev/null 2>&1; then
        echo "[$(get_ts)] [ERR!] [_assert_persist_durable] findmnt not found — cannot validate fstype for: $path" >> "$DEBUG_LOG"
        return 1
    fi
    local fstype
    fstype=$(findmnt --noheadings --output FSTYPE --target "$path" 2>/dev/null) || {
        echo "[$(get_ts)] [ERR!] [_assert_persist_durable] findmnt failed or path not mounted: $path" >> "$DEBUG_LOG"
        return 1
    }
    if _durable_fstype_ok "$fstype"; then
        # Keep the observability warn for genuinely-UNKNOWN fstypes (known durable ones
        # incl. zfs are silent now).
        case "$fstype" in
            ext4|xfs|btrfs|zfs|vfat|exfat|f2fs|ntfs|fuseblk) ;;
            *) echo "[$(get_ts)] [WARN] [_assert_persist_durable] unknown fstype '$fstype' for '$path' — treating as durable" >> "$DEBUG_LOG" ;;
        esac
        return 0
    fi
    echo "[$(get_ts)] [ERR!] [_assert_persist_durable] path '$path' is on $fstype (non-durable) — refused" >> "$DEBUG_LOG"
    return 1
}

# ---------------------------------------------------------------------------
# S-09 (#1352): FAT32 per-file size-cap preflight. FAT32 (vfat) caps a single
# file at 4,294,967,295 bytes — a bake/consolidate whose output squashfs would
# exceed it fails mid-mksquashfs with a confusing write error. Check BEFORE the
# bake: the cap is derived from the persist path's REAL fstype via findmnt —
# never from a path prefix.
FAT32_MAX_FILE_BYTES=4294967295

# _fat32_cap_check <persist> <src_dir> -> 0 ok / 1 over-cap (only ever 1 when the
# persist fstype is vfat AND the projected size is within 5% of the cap; the
# squashfs output compresses, so a du within 5% of the raw cap is a hard danger
# signal, not a borderline case). Sets _FAT32_PROJECTED_BYTES for the caller's
# diagnostics. AICLI_ITEST_PERSIST_FSTYPE forces the fstype (test hook, mirrors
# the AICLI_PROC_MOUNTS precedent) so the guard is unit-testable without vfat.
_fat32_cap_check() {
    local persist="${1:-}" src="${2:-}" fst proj cap
    _FAT32_PROJECTED_BYTES=0
    fst="${AICLI_ITEST_PERSIST_FSTYPE:-$(findmnt --noheadings --output FSTYPE --target "$persist" 2>/dev/null || echo '')}"
    [ "$fst" = "vfat" ] || return 0
    [ -d "$src" ] || return 0
    proj=$(du -sb "$src" 2>/dev/null | awk '{print $1}')
    case "$proj" in ''|*[!0-9]*) proj=0 ;; esac
    _FAT32_PROJECTED_BYTES="$proj"
    cap=$(( FAT32_MAX_FILE_BYTES * 95 / 100 ))   # refuse within 5% of the cap
    [ "$proj" -lt "$cap" ]
}

# _fat32_cap_refuse <type> <id> <component> — the shared exit-4 refusal tail for
# the FAT32 cap preflight: defer-reason marker (fat32_size_cap), lifecycle event,
# dynamix notification. Caller exits 4 (precondition failed) afterwards.
_fat32_cap_refuse() {
    local _type="${1:-}" _id="${2:-}" _component="${3:-storage}"
    write_defer_reason "$_type" "$_id" "fat32_size_cap"
    lifecycle_log "error" "$_component" "fat32_size_cap" \
        "{\"type\":\"$_type\",\"id\":\"$_id\",\"projected_bytes\":${_FAT32_PROJECTED_BYTES:-0},\"cap_bytes\":$FAT32_MAX_FILE_BYTES}" 2>/dev/null || true
    # #1320: the supervisor retries a refused save often, so send the notice at most once
    # per 6 hours per home. Same stamp pattern as the supervisor (_supervisor_notify).
    local _dir="${AICLI_NOTIFIED_DIR:-${MOUNT_ROOT}/supervisor/.notified}"
    local _key="${_dir}/fat32_cap_${_type}_${_id//\//_}" _now _last=0
    _now=$(date +%s)
    [ -f "$_key" ] && read -r _last < "$_key" 2>/dev/null
    case "$_last" in ''|*[!0-9]*) _last=0 ;; esac
    if [ $(( _now - _last )) -lt 21600 ]; then
        return 0
    fi
    mkdir -p "$_dir" 2>/dev/null || true
    echo "$_now" > "$_key" 2>/dev/null || true
    # #1310: the router decides the push and writes the tray notice. #1319: -e names the plugin; -d holds the text.
    aicli_notice_send fat32_refused warning "AICliAgents: your home is too big to save here" \
        "The home \"${_id}\" has a file that would pass the 4 GB file limit of the boot disk (FAT32). Your changes were not saved. Move this home to a disk pool in the Storage tab, or make the large file smaller. This notice comes at most once every 6 hours." \
        "/AICliAgentsManager" "fat32_cap_${_type}_${_id}"
    return 0
}

# check_disk_space: Ensure sufficient space before writing.
# Usage: check_disk_space "/target/path" <required_mb>
# Returns 1 if insufficient space.
check_disk_space() {
    local target_path="$1"
    local required_mb="${2:-100}"

    # Get available space in MB on the filesystem containing target_path
    local avail_mb
    avail_mb=$(df -Pm "$(dirname "$target_path")" 2>/dev/null | awk 'NR==2 {print $4}')

    if [ -z "$avail_mb" ]; then
        echo "[$(get_ts)] [WARN] [check_disk_space] Cannot determine free space for $target_path" >> "$DEBUG_LOG"
        return 0
    fi

    if [ "$avail_mb" -lt "$required_mb" ]; then
        echo "[$(get_ts)] [ERR!] [check_disk_space] Only ${avail_mb}MB free on $(dirname "$target_path"), need ${required_mb}MB" >> "$DEBUG_LOG"
        return 1
    fi

    return 0
}

# ---------------------------------------------------------------------------
# Layer identity & ordering (WP: D01/D02/D03 fix — monotonic per-entity seq).
#
# Canonical layer name (current writer):
#   ${type}_${id}_${kind}_${seq10}_${dt}.sqsh
#     kind  = delta | consolidated
#     seq10 = 10-digit zero-padded per-entity monotonic counter (PRIMARY identity
#             + sort key) — immune to wall-clock collisions / NTP step-back.
#     dt    = YYYYMMDDTHHMMSSZ (kept human-readable; secondary sort tiebreak).
#
# Legacy names (still valid lowers; never produced by the current writer) carry
# NO seq and are treated as seq 0 so they always sort BELOW any seq>=1 layer:
#   ${type}_${id}_delta_${dt}.sqsh          (ISO, pre-seq)
#   ${type}_${id}_consolidated_${dt}.sqsh   (ISO, pre-seq)
#   ${type}_${id}_delta_${epoch}.sqsh       (legacy epoch)
#   ${type}_${id}_v${epoch}_vol1.sqsh       (legacy consolidated)
#
# These helpers are the SINGLE SOURCE of layer discovery/ordering — mount_stack.sh,
# storagectl.sh and atomic_write_layer.sh all call them so naming + sort never diverge.

# _layer_parse_seq <name-or-path> -> integer seq (legacy / unparseable = 0).
_layer_parse_seq() {
    local bn seq
    bn="$(basename -- "$1" .sqsh)"
    # Only the new format carries a 10-digit seq between kind and dt.
    seq="$(printf '%s' "$bn" | sed -n -E 's/.*_(delta|consolidated)_([0-9]{10})_[0-9]{8}T[0-9]{6}Z$/\2/p')"
    # 10#-prefix forces base-10 (avoid octal on leading zeros); guard empty -> 0.
    printf '%d' "$((10#${seq:-0}))"
}

# _layer_sort_key <name-or-path> -> "<seq10> <ts>" — newest-first via `LC_ALL=C sort -r`.
# seq dominates, ts (dt/epoch) breaks ties; both fixed-shape so a byte-order reverse
# sort yields seq-desc then dt-desc.
_layer_sort_key() {
    local bn seq ts
    bn="$(basename -- "$1" .sqsh)"
    seq="$(printf '%s' "$bn" | sed -n -E 's/.*_(delta|consolidated)_([0-9]{10})_[0-9]{8}T[0-9]{6}Z$/\2/p')"
    if [ -n "$seq" ]; then
        ts="$(printf '%s' "$bn" | sed -n -E 's/.*_(delta|consolidated)_[0-9]{10}_([0-9]{8}T[0-9]{6}Z)$/\2/p')"
    else
        seq="0000000000"
        ts="$(printf '%s' "$bn" | sed -n -E 's/.*_(delta|consolidated)_([0-9]{8}T[0-9]{6}Z)$/\2/p')"
        [ -z "$ts" ] && ts="$(printf '%s' "$bn" | sed -n -E 's/.*_delta_([0-9]{10,})$/\1/p')"
        [ -z "$ts" ] && ts="$(printf '%s' "$bn" | sed -n -E 's/.*_v([0-9]{10,})_vol1$/\1/p')"
        [ -z "$ts" ] && ts="00000000T000000Z"
    fi
    printf '%s %s' "$seq" "$ts"
}

# _layer_next_seq <persist> <type> <id> -> next per-entity seq (max existing + 1).
# Fresh OR all-legacy (seq 0) entity -> 1, so the first new-format layer sorts above
# any pre-seq layers. Callers hold the per-entity bake lock, so this scan is race-free.
_layer_next_seq() {
    local persist="$1" type="$2" id="$3" max=0 f s
    shopt -s nullglob
    for f in "$persist"/"${type}_${id}_"*.sqsh; do
        [ -e "$f" ] || continue
        layer_name_is_of "$type" "$id" "$f" || continue   # R-002: not bob_smith's layer
        s="$(_layer_parse_seq "$f")"
        [ "$s" -gt "$max" ] && max="$s"
    done
    shopt -u nullglob
    printf '%d' "$((max + 1))"
}

# _prepare_busy_snapshot_roll <type> <id> <marker>
#
# Mark the start of a busy bake while holding the same short mount-operation
# lock used by op_mount.  The sentinel distinguishes "this is the first busy
# snapshot" from "op_mount cleared the marker while the bake was running".
_prepare_busy_snapshot_roll() {
    local type="${1:-}" id="${2:-}" marker="${3:-}" lock_fd
    [ "$type" = "home" ] && [ -n "$id" ] && [ -n "$marker" ] || return 1
    [ "$(basename -- "$marker")" = ".bake_busy_snapshot_${type}_${id//[^a-zA-Z0-9_-]/_}" ] || return 1

    { exec {lock_fd}>"$(mount_op_lock_path "$type" "$id")"; } 2>/dev/null || return 1
    if ! flock -w 30 "$lock_fd"; then
        exec {lock_fd}>&-
        return 1
    fi
    if [ ! -e "$marker" ]; then
        printf '%s' '__none__' > "$marker" || {
            flock -u "$lock_fd"
            exec {lock_fd}>&-
            return 1
        }
    fi
    flock -u "$lock_fd"
    exec {lock_fd}>&-
}

# _replace_busy_snapshot <type> <id> <persist> <marker> <current>
#
# A busy home cannot reclaim its upper directory, so each bake is a complete
# snapshot of the same upper plus newer writes. The previous busy snapshot was
# deliberately never mounted as a lower and is therefore fully superseded by
# the current one. Replace its manifest reference first, then remove the file.
# A crash between those operations leaves harmless untracked debris that the
# reconciler can recover; it never leaves a manifest reference to a missing file.
# Reading/updating the marker and removing the superseded snapshot all happen
# under the mount-operation lock. If op_mount cleared the marker first, return 2
# and retain both snapshots: the prior layer may now be mounted and immutable.
_replace_busy_snapshot() {
    local type="${1:-}" id="${2:-}" persist="${3:-}" marker="${4:-}" current="${5:-}"
    local previous lock_fd
    [ "$type" = "home" ] || return 1
    [ -n "$id" ] && [ -n "$persist" ] && [ -n "$marker" ] || return 1
    [ "$(basename -- "$marker")" = ".bake_busy_snapshot_${type}_${id//[^a-zA-Z0-9_-]/_}" ] || return 1
    [ "$(basename -- "$current")" = "$current" ] || return 1
    case "$current" in  "home_${id}_delta_"*.sqsh) : ;; *) return 1 ;; esac
    [ -f "$persist/$current" ] || return 1

    { exec {lock_fd}>"$(mount_op_lock_path "$type" "$id")"; } 2>/dev/null || return 1
    if ! flock -w 30 "$lock_fd"; then
        exec {lock_fd}>&-
        return 1
    fi
    if [ ! -f "$marker" ]; then
        flock -u "$lock_fd"
        exec {lock_fd}>&-
        return 2
    fi
    previous="$(cat "$marker" 2>/dev/null || true)"
    if [ "$previous" = '__none__' ]; then
        printf '%s' "$current" > "$marker" || {
            flock -u "$lock_fd"
            exec {lock_fd}>&-
            return 1
        }
        _REPLACED_BUSY_SNAPSHOT=""
        flock -u "$lock_fd"
        exec {lock_fd}>&-
        return 0
    fi
    [ "$previous" != "$current" ] || {
        flock -u "$lock_fd"
        exec {lock_fd}>&-
        return 1
    }
    [ "$(basename -- "$previous")" = "$previous" ] || {
        flock -u "$lock_fd"
        exec {lock_fd}>&-
        return 1
    }
    case "$previous" in
        "home_${id}_delta_"*.sqsh) : ;;
        *)
            flock -u "$lock_fd"
            exec {lock_fd}>&-
            return 1
            ;;
    esac
    [ -f "$persist/$previous" ] || {
        flock -u "$lock_fd"
        exec {lock_fd}>&-
        return 1
    }
    manifest_remove_layer "$type" "$id" "$previous" || {
        flock -u "$lock_fd"
        exec {lock_fd}>&-
        return 1
    }
    rm -f -- "$persist/$previous" || {
        flock -u "$lock_fd"
        exec {lock_fd}>&-
        return 1
    }
    printf '%s' "$current" > "$marker" || {
        flock -u "$lock_fd"
        exec {lock_fd}>&-
        return 1
    }
    _REPLACED_BUSY_SNAPSHOT="$previous"
    flock -u "$lock_fd"
    exec {lock_fd}>&-
    return 0
}

# _layer_discover_sorted <persist> <type> <id> -> newest-first FULL PATHS, one/line.
# Single source of discovery ordering (seq desc, then dt desc). A tab separates the
# sort key from the path so `cut -f2-` recovers the path verbatim (paths have no tabs).
_layer_discover_sorted() {
    local persist="$1" type="$2" id="$3" f
    shopt -s nullglob
    for f in "$persist"/"${type}_${id}_"*.sqsh; do
        [ -e "$f" ] || continue
        layer_name_is_of "$type" "$id" "$f" || continue   # R-002: not bob_smith's layer
        printf '%s\t%s\n' "$(_layer_sort_key "$f")" "$f"
    done | LC_ALL=C sort -r | cut -f2-
    shopt -u nullglob
}

# _layer_stack_cut <type> — filter newest-first layer paths (stdin) down to the
# layers ONE mount stacks. #338 (docs/specs/SIDE_BY_SIDE_AGENT_INSTALLS.md
# "2026-09-26 — #338 agent layer retention"): an agent `_consolidated_` layer
# (a "base") holds the complete agent tree, so an agent stack ends at the newest
# base — a layer below it is not part of the view and the retention sweep may
# delete it. Homes keep the old rule (every layer). No base → every layer.
# The PHP mirror is LayerManifestService::agentStack(); keep the two in step.
_layer_stack_cut() {
    local type="${1:-}" f
    while IFS= read -r f; do
        [ -n "$f" ] || continue
        printf '%s\n' "$f"
        if [ "$type" = "agent" ]; then
            case "$(basename -- "$f")" in *_consolidated_*) return 0 ;; esac
        fi
    done
    return 0
}

# _layer_largest_bytes <file>... -> the size in bytes of the largest file (0 when none).
# #338: an agent layer that replaced the package is about one package, so the
# largest layer of an agent's stack estimates the size of its next base.
_layer_largest_bytes() {
    local f b max=0
    for f in "$@"; do
        [ -f "$f" ] || continue
        b="$(stat -c '%s' "$f" 2>/dev/null || echo 0)"
        case "$b" in ''|*[!0-9]*) b=0 ;; esac
        if [ "$b" -gt "$max" ]; then max="$b"; fi
    done
    printf '%d\n' "$max"
}

# _dir_bytes <dir> -> apparent size in bytes of everything under <dir> (0 when it
# cannot be read). R-021 (#599): the worst-case estimate of a layer that packs it.
_dir_bytes() {
    local b
    b="$(du -sb "${1:-}" 2>/dev/null | awk 'NR==1 {print $1}')"
    case "$b" in ''|*[!0-9]*) b=0 ;; esac
    printf '%d\n' "$b"
}

# _layer_total_bytes <file>... -> summed size in bytes of the layer files.
_layer_total_bytes() {
    local f b sum=0
    for f in "$@"; do
        [ -f "$f" ] || continue
        b="$(stat -c '%s' "$f" 2>/dev/null || echo 0)"
        case "$b" in ''|*[!0-9]*) b=0 ;; esac
        sum=$(( sum + b ))
    done
    printf '%d\n' "$sum"
}

# _boot_write_limit_pct -> the boot disk write limit in percent (#1203). The person sets it on the Settings
# page (cfg key boot_write_limit_pct, 80 to 99, server default 95). AICLI_BOOT_WRITE_LIMIT_PCT (1 to 100;
# 100 turns the rule off) is a test and emergency hook and wins. A missing or bad cfg value gives 95.
# Self-contained cfg read: common.sh may be sourced without resolve_paths.sh.
_boot_write_limit_pct() {
    local raw="" cfg="${PLUGIN_BASE:-}/unraid-aicliagents.cfg"
    if [ -n "${AICLI_BOOT_WRITE_LIMIT_PCT:-}" ]; then
        raw="$AICLI_BOOT_WRITE_LIMIT_PCT"
        case "$raw" in ''|*[!0-9]*) raw=95 ;; esac
        [ "$raw" -ge 1 ] || raw=95
        printf '%d\n' "$raw"; return 0
    fi
    [ -f "$cfg" ] && raw="$(grep -oP '^boot_write_limit_pct="?\K[0-9]+' "$cfg" 2>/dev/null | head -1)"
    case "$raw" in ''|*[!0-9]*) raw=95 ;; esac
    if [ "$raw" -lt 80 ] || [ "$raw" -gt 99 ]; then raw=95; fi
    printf '%d\n' "$raw"
}

# _boot_level_need_mb <path> <estimate_bytes> — #724 (R8): the free space in MB that a large write of
# about <estimate_bytes> (+10 %) needs so that the boot disk stays at or below the boot disk write limit
# (_boot_write_limit_pct, default 95; the PHP twin is BootSpaceService::writeGuard).
# free >= estimate + (100 - limit) % of the disk size. Prints 0 when <path> is not on the boot disk (the
# file system of AICLI_BOOT_PATH, default /boot), when the size is unknown, or when the limit is 100 or more.
# A small config write never calls this.
_boot_level_need_mb() {
    local path="${1:-}" est="${2:-0}" limit bootp="${AICLI_BOOT_PATH:-/boot}" d1 d2 size_mb
    case "$est" in ''|*[!0-9]*) est=0 ;; esac
    limit="$(_boot_write_limit_pct)"
    if [ "$limit" -ge 100 ] || [ -z "$path" ]; then printf '0\n'; return 0; fi
    d1="$(stat -c %d "$path" 2>/dev/null)"; d2="$(stat -c %d "$bootp" 2>/dev/null)"
    if [ -z "$d1" ] || [ "$d1" != "$d2" ]; then printf '0\n'; return 0; fi
    size_mb="$(df -Pm "$path" 2>/dev/null | awk 'NR==2 {print $2}')"
    case "$size_mb" in ''|*[!0-9]*) printf '0\n'; return 0 ;; esac
    printf '%d\n' $(( (est + est / 10 + 1048575) / 1048576 + size_mb * (100 - limit) / 100 ))
}

# _layer_fits_space <persist> <estimate_bytes> [save]
# (the optional third argument "save" skips the boot disk write limit rule, see below)
# #338 (2026-09-26, .4 reached 100 % /boot): true when the persist target has
# room for a new layer of about <estimate_bytes> (+10 %) plus a margin
# (AICLI_LAYER_SPACE_MARGIN_MB, default 64). A bake or pack must not START when
# its result cannot fit: a write that fills the flash fails half way and can
# take the settings files with it. Sets _FIT_NEED_MB and _FIT_FREE_MB for the
# caller's log line. Free space that cannot be read does not block (the same
# rule as check_disk_space).
_layer_fits_space() {
    local persist="${1:-}" est="${2:-0}" margin="${AICLI_LAYER_SPACE_MARGIN_MB:-64}" free level_need
    case "$est" in ''|*[!0-9]*) est=0 ;; esac
    case "$margin" in ''|*[!0-9]*) margin=64 ;; esac
    _FIT_NEED_MB=$(( (est + est / 10 + 1048575) / 1048576 + margin ))
    # #724 (R8): on the boot disk the write must also keep the use at or below the write limit. The figure is the
    # free space that this needs, so the callers' "needs about N MB, M MB free" text stays true.
    # John, 2026-10-24: "never hold back saves". The third argument "save" (a home bake, a home or agent
    # merge) skips the level rule: such a write keeps the old rule only (defer when the disk is really full).
    level_need=0
    [ "${3:-}" = "save" ] || level_need="$(_boot_level_need_mb "$persist" "$est")"
    case "$level_need" in ''|*[!0-9]*) level_need=0 ;; esac
    # #1203: the callers read _FIT_LEVEL_MB to learn whether the boot disk write limit set the figure.
    _FIT_LEVEL_MB=0
    [ "$level_need" -gt "$_FIT_NEED_MB" ] && { _FIT_LEVEL_MB="$level_need"; _FIT_NEED_MB="$level_need"; }
    free="$(df -Pm "$persist" 2>/dev/null | awk 'NR==2 {print $4}')"
    _FIT_FREE_MB="${free:-unknown}"
    case "$free" in ''|*[!0-9]*) return 0 ;; esac
    [ "$free" -ge "$_FIT_NEED_MB" ]
}

# write_no_space_note <type> <id> <need_mb> <free_mb> — F14 (#599): the figures
# of a save that was refused for lack of space. The supervisor reads this file
# when it tells the person (Unraid notice and Activity tray entry; #388). Best
# effort: a failed write only loses the figures.
write_no_space_note() {
    local type="${1:-}" id="${2:-}" need="${3:-0}" free="${4:-unknown}" dir
    dir="${AICLI_NO_SPACE_NOTE_DIR:-${MOUNT_ROOT}}"
    printf '%s %s\n' "$need" "$free" \
        > "$dir/.bake_no_space_${type}_${id//[^a-zA-Z0-9_-]/_}" 2>/dev/null || true
}

# _layer_uncompressed_bytes <layer> -> the summed size of the regular files in a
# layer, from `unsquashfs -lls`. Prints 0 when it cannot be listed (no tool, a
# damaged file, the 60 s limit).
_layer_uncompressed_bytes() {
    local layer="${1:-}" n
    [ -f "$layer" ] && command -v unsquashfs >/dev/null 2>&1 || { printf '0\n'; return 0; }
    n="$(timeout 60 unsquashfs -lls "$layer" 2>/dev/null | awk '$1 ~ /^-/ {s += $3} END {printf "%d", s}')"
    case "$n" in ''|*[!0-9]*) n=0 ;; esac
    printf '%s\n' "$n"
}

# _layer_realistic_estimate <persist> <type> <id> <raw_bytes> -> the size a new
# layer of <raw_bytes> of data will have, in bytes. F14 (#599): the first check of
# a bake uses the worst case (no compression), which refuses a save the disk
# could take while the data sits in RAM. The better figure is the compression
# ratio of the entity's NEWEST layer (file size / the size of its files). With no
# layer, or one that cannot be read, the worst case stays: it prints <raw_bytes>.
# Home data compresses to 5 % at best in this estimate (a floor, never zero).
_layer_realistic_estimate() {
    local persist="${1:-}" type="${2:-}" id="${3:-}" raw="${4:-0}" newest csize usize pct
    case "$raw" in ''|*[!0-9]*) raw=0 ;; esac
    newest="$(_layer_stack_sorted "$persist" "$type" "$id" 2>/dev/null | head -1)"
    [ -n "$newest" ] && [ -f "$newest" ] || { printf '%s\n' "$raw"; return 0; }
    csize="$(stat -c '%s' "$newest" 2>/dev/null || echo 0)"
    usize="$(_layer_uncompressed_bytes "$newest")"
    case "$csize" in ''|*[!0-9]*) csize=0 ;; esac
    if [ "$csize" -le 0 ] || [ "$usize" -le 0 ]; then printf '%s\n' "$raw"; return 0; fi
    pct=$(( csize * 100 / usize ))
    [ "$pct" -ge 5 ] || pct=5
    [ "$pct" -le 100 ] || pct=100
    printf '%s\n' "$(( raw / 100 * pct + (raw % 100) * pct / 100 ))"
}

# _layer_stack_sorted <persist> <type> <id> -> newest-first FULL PATHS of the
# layers a mount of this entity stacks (_layer_discover_sorted, then
# _layer_stack_cut). op_mount and op_stage use this; code that must see every
# layer FILE on disk (reconcile, wipe, graduate) keeps _layer_discover_sorted.
_layer_stack_sorted() {
    _layer_discover_sorted "$1" "$2" "$3" | _layer_stack_cut "$2"
}

# ---------------------------------------------------------------------------
# Phase 5: homes-only consolidate policy constants + the effective-MAX helper.
#
# Consolidation is the most expensive + most data-loss-prone storage op, so for
# HOMES it should fire only when absolutely necessary: when the layer stack nears
# the overlay ceiling, or persist is under space pressure, or the user triggers it
# manually. The verdict is computed in storagectl `status` (so it's deterministically
# integration-testable); these constants + helper are the single source of its bounds.
#
# Constants are MEASURED, not guessed (probe on .4, 2026-05-30 — see
# docs/specs/PHASE5_STORAGECTL_DISPATCHER.md "The MAX setting"): up to 45 prod-shaped
# layers mounted with no kernel ceiling and ~2 ms (flat) overlay assembly; the
# `lowerdir=` option string grows ~83 B/layer (3382 B at k=40, under one 4096-B page).
DEFAULT_MAX_LAYERS=30          # home layer ceiling default; consolidate triggers at -2 (28)
CONSOLIDATE_FLOOR=4            # clamp floor (keeps max-2 >= 2)
CONSOLIDATE_HARD_CEILING=40    # clamp ceiling (option string ~3382 B, conservatively < 1 page)
# SCRATCH_MARGIN — bytes of headroom the space-pressure rule requires beyond the
# summed layer sizes (consolidated tempfile + verify scratch + fragmentation). 200 MB.
SCRATCH_MARGIN=$((200 * 1024 * 1024))

# _consolidate_max_layers -> effective home overlay layer ceiling.
# Precedence: AICLI_CONSOLIDATE_MAX_LAYERS env (test / emergency override, mirrors
# the AICLI_ITEST_GUARD test-hook precedent) > cfg key consolidate_max_layers >
# DEFAULT_MAX_LAYERS. Always clamped to [CONSOLIDATE_FLOOR, CONSOLIDATE_HARD_CEILING].
# Self-contained cfg read (common.sh may be sourced WITHOUT resolve_paths.sh, so it
# does not rely on _rp_read_cfg).
_consolidate_max_layers() {
    local raw="" cfg="${PLUGIN_BASE}/unraid-aicliagents.cfg"
    if [ -n "${AICLI_CONSOLIDATE_MAX_LAYERS:-}" ]; then
        raw="$AICLI_CONSOLIDATE_MAX_LAYERS"
    elif [ -f "$cfg" ]; then
        raw="$(grep -oP '^consolidate_max_layers="?\K[0-9]+' "$cfg" 2>/dev/null | head -1)"
    fi
    # Non-numeric / empty -> default.
    case "$raw" in
        ''|*[!0-9]*) raw="$DEFAULT_MAX_LAYERS" ;;
    esac
    # Clamp to the measured bounds.
    [ "$raw" -lt "$CONSOLIDATE_FLOOR" ] && raw="$CONSOLIDATE_FLOOR"
    [ "$raw" -gt "$CONSOLIDATE_HARD_CEILING" ] && raw="$CONSOLIDATE_HARD_CEILING"
    printf '%d' "$raw"
}

# _entity_paths <type> <id> <persist> [generation] — single source of the upper/work derivation +
# mount-point template shared by the trio (now storage_ops.sh) and storagectl. Sets
# globals: UPPER_DIR, WORK_DIR, MNT_POINT, ENTITY_UPPER_MODE.
# #1322: the zram-vs-disk upper-mode is now the GENUINE device test
# (entity_upper_mode -> backend_for: removable/USB → zram off Flash; durable → disk),
# replacing the old vfat-fstype proxy (a vfat-formatted SSD is not a wear-limited
# stick). Falls back to the legacy fstype proxy only if detect_backend is somehow
# unavailable. PURE path computation — no dir creation, no zram init (callers do those
# side-effects). Must keep bake/consolidate writing from the same upper a mount reads.
_entity_paths() {
    local _ep_type="$1" _ep_id="$2" _ep_persist="$3" _ep_gen="${4:-}" _ep_mode _ep_key
    # SIDE_BY_SIDE_AGENT_INSTALLS.md Phase 3 (2026-09-15): an optional 4th arg
    # keys the writable layer on ONE generation of the agent instead of on the
    # agent as a whole, so two versions can be live at once without sharing an
    # upper (two live overlays over one upper is the copy-up poison WP #1309
    # already paid for). It is deliberately expressed as a different ENTITY KEY
    # rather than a second path grammar: everything below is untouched, zram
    # mode gets versioned uppers for free, and there is no second derivation to
    # keep in sync. MNT_POINT is NOT version-qualified here — op_mount owns that
    # (it is the only caller that knows whether the mount has been arbitrated).
    _ep_key="$_ep_id"
    if [ "$_ep_type" = "agent" ] && [ -n "$_ep_gen" ]; then
        if declare -f agent_generation_entity_key >/dev/null 2>&1; then
            _ep_key="$(agent_generation_entity_key "$_ep_id" "$_ep_gen")"
        else
            _ep_key="$_ep_id@$_ep_gen"
        fi
    fi
    if declare -f entity_upper_mode >/dev/null 2>&1; then
        _ep_mode="$(entity_upper_mode "$_ep_persist" "$_ep_type")"
    else
        local _ep_fst; _ep_fst=$(findmnt --noheadings --output FSTYPE --target "$_ep_persist" 2>/dev/null || echo '')
        { [ "$_ep_fst" = "vfat" ] || [ -z "$_ep_fst" ]; } && _ep_mode="zram" || _ep_mode="disk"
    fi
    [ "$_ep_mode" = "zram" ] || _ep_mode="disk"
    ENTITY_UPPER_MODE="$_ep_mode"
    UPPER_DIR="$(_entity_upper_for_mode "$_ep_type" "$_ep_key" "$_ep_persist" "$_ep_mode" upper)"
    WORK_DIR="$(_entity_upper_for_mode "$_ep_type" "$_ep_key" "$_ep_persist" "$_ep_mode" work)"
    # #372: the mode the POLICY gives. _entity_paths_live can replace
    # ENTITY_UPPER_MODE with the mode of the live mount; this one stays.
    ENTITY_POLICY_UPPER_MODE="$_ep_mode"
    if [ "$_ep_type" = "home" ]; then
        MNT_POINT="${MOUNT_ROOT}/work/$_ep_id/home"
    elif declare -f agent_mount >/dev/null 2>&1; then
        # SIDE_BY_SIDE_AGENT_INSTALLS.md Phase 1 (2026-09-09): route through
        # resolve_paths.sh's agent_mount() when it's been sourced — same
        # optional-dependency shape as the entity_upper_mode check above,
        # since this file (common.sh) may be sourced WITHOUT resolve_paths.sh.
        MNT_POINT="$(agent_mount "$_ep_id")"
    else
        MNT_POINT="/usr/local/emhttp/plugins/unraid-aicliagents/agents/$_ep_id"
    fi
}

# _entity_paths_live <type> <id> <persist> — _entity_paths, resolved to the
# generation that is ACTUALLY LIVE right now.
#
# SIDE_BY_SIDE_AGENT_INSTALLS.md Phase 3 (2026-09-15). Every caller that reads or
# writes an agent's writable layer for the version currently in service — the
# bake, the consolidate, storagectl's reporting — must use this rather than
# _entity_paths, because once an agent is on the versioned layout its upper is no
# longer at the id-keyed path. Baking the id-keyed path on a Phase 3 agent would
# silently bake an empty directory and report success: the exact "did nothing and
# said it worked" failure this codebase has paid for most often.
#
# Falls back to _entity_paths' own answer whenever the agent is not on the
# versioned layout, has no recorded generation, or resolve_paths.sh was not
# sourced — so home mounts and pre-Phase-3 agents are byte-identical to before.
# Additionally sets ENTITY_GENERATION (empty when not applicable) so a caller can
# tell whether the layer it just operated on belongs to a specific generation.
#
# #372 (HOME_STORAGE_LIFECYCLE.md "2026-09-30 — the live mount wins"): the upper
# mode that the policy gives is correct only for a NEW mount. When the entity is
# mounted, the kernel's own upperdir/workdir (from the mount table) is the
# answer, whatever the policy says now. When it is not mounted and the policy
# upper is empty but the upper of the other mode holds data, that upper is the
# answer (the next mount adopts it). ENTITY_UPPER_SOURCE tells which rule
# decided: policy | live | orphan. A versioned agent generation keeps its
# recorded layer (that record is already the live truth).
_entity_paths_live() {
    local _epl_type="$1" _epl_id="$2" _epl_persist="$3" _epl_gen _epl_up _epl_wk
    _entity_paths "$_epl_type" "$_epl_id" "$_epl_persist"
    ENTITY_GENERATION=""
    ENTITY_UPPER_SOURCE="policy"
    if [ "$_epl_type" != "agent" ]; then
        _entity_apply_live_upper "$_epl_type" "$_epl_id" "$_epl_persist"
        return 0
    fi
    declare -f agent_live_generation >/dev/null 2>&1 || { _entity_apply_live_upper "$_epl_type" "$_epl_id" "$_epl_persist"; return 0; }
    _epl_gen="$(agent_live_generation "$_epl_id" 2>/dev/null || true)"
    [ -n "$_epl_gen" ] || { _entity_apply_live_upper "$_epl_type" "$_epl_id" "$_epl_persist"; return 0; }
    _epl_up="$(agent_generation_state_get "$_epl_id" "$_epl_gen" upper 2>/dev/null || true)"
    _epl_wk="$(agent_generation_state_get "$_epl_id" "$_epl_gen" work 2>/dev/null || true)"
    if [ -n "$_epl_up" ] && [ -n "$_epl_wk" ]; then
        UPPER_DIR="$_epl_up"
        WORK_DIR="$_epl_wk"
    fi
    ENTITY_GENERATION="$_epl_gen"
}

# ---- #372: the live mount wins ---------------------------------------------
# docs/specs/HOME_STORAGE_LIFECYCLE.md "2026-09-30 — the live mount wins".
# The policy (storage_backend_homes / storage_backend_agents, then the device test) says where the upper
# of a NEW mount goes. It can change while an entity is mounted (a settings
# change, the 2026-09-22 policy rule, an upgrade from 2026.09.15.08). Before
# #372 every bake, the shutdown bake and the supervisor calculated the mode
# again and read the upper of the NEW mode — an empty directory — so the bake
# logged bash_bake_skipped_empty and saved nothing, and a remount hid the real
# upper. These helpers read the truth from the mount table instead.

# _entity_upper_for_mode <type> <key> <persist> <zram|disk> <upper|work>
# The path of the upper (or work) directory for one mode. Pure.
_entity_upper_for_mode() {
    local type="${1:-}" key="${2:-}" persist="${3:-}" mode="${4:-disk}" which="${5:-upper}"
    if [ "$mode" = "zram" ]; then
        printf '%s\n' "$ZRAM_BASE/${type}s/$key/$which"
    elif [ "$which" = "work" ]; then
        printf '%s\n' "$persist/_work/${type}s/$key"
    else
        printf '%s\n' "$persist/_upper/${type}s/$key"
    fi
}

# _upper_mode_of <upper_path> -> zram | disk. An upper under ZRAM_BASE is in RAM.
_upper_mode_of() {
    case "${1:-}" in
        "$ZRAM_BASE"/*) printf 'zram' ;;
        *) printf 'disk' ;;
    esac
}

# _overlay_opt_at <mnt> <option> -> the value of <option> (upperdir, workdir)
# of the overlay mounted at exactly <mnt>, from the mount table. The LAST row
# wins (the top mount of a stack). Returns 1 when no overlay is mounted there.
# Reads _proc_mounts_path, so a unit test can stub the table.
_overlay_opt_at() {
    local mnt="${1:-}" opt="${2:-}"
    [ -n "$mnt" ] && [ -n "$opt" ] || return 1
    awk -v m="$mnt" -v o="$opt=" '
        $2==m && $3=="overlay" {
            v = ""; n = split($4, a, ",")
            for (i = 1; i <= n; i++) if (index(a[i], o) == 1) v = substr(a[i], length(o) + 1)
            last = v; found = 1
        }
        END { if (found && last != "") { print last; exit 0 } exit 1 }' "$(_proc_mounts_path)" 2>/dev/null
}

# _entity_live_upper <mnt> — sets LIVE_UPPER_DIR / LIVE_WORK_DIR from the
# overlay mounted at <mnt>. Returns 1 (and clears both) when none is mounted.
_entity_live_upper() {
    LIVE_UPPER_DIR=""; LIVE_WORK_DIR=""
    LIVE_UPPER_DIR="$(_overlay_opt_at "${1:-}" upperdir)" || { LIVE_UPPER_DIR=""; return 1; }
    [ -n "$LIVE_UPPER_DIR" ] || return 1
    LIVE_WORK_DIR="$(_overlay_opt_at "${1:-}" workdir 2>/dev/null || true)"
    return 0
}

# _upper_holds_data <dir> — true (0) when <dir> holds any entry that is not a
# directory: a file, a symlink, or a whiteout (a character device that records
# a deletion). Directories alone hold no data a remount could hide that a
# skeleton copy (op_mount) cannot keep. A missing directory holds nothing.
_upper_holds_data() {
    [ -n "${1:-}" ] && [ -d "$1" ] || return 1
    [ -n "$(find "$1" -mindepth 1 ! -type d -print -quit 2>/dev/null)" ]
}

# _other_upper_mode <zram|disk> -> the other mode.
_other_upper_mode() { if [ "${1:-}" = "zram" ]; then printf 'disk'; else printf 'zram'; fi; }

# _entity_apply_live_upper <type> <id> <persist> — called after _entity_paths.
# 1. Mounted: UPPER_DIR/WORK_DIR/ENTITY_UPPER_MODE become the live mount's own
#    (ENTITY_UPPER_SOURCE=live).
# 2. Not mounted (homes only): the policy upper holds no data and the upper of
#    the other mode holds data -> that upper (ENTITY_UPPER_SOURCE=orphan).
# 3. Otherwise the policy paths stay (ENTITY_UPPER_SOURCE=policy).
_entity_apply_live_upper() {
    local type="${1:-}" id="${2:-}" persist="${3:-}" mnt other_mode other_up other_wk
    ENTITY_UPPER_SOURCE="policy"
    mnt="$MNT_POINT"
    if [ "$type" = "agent" ] && declare -f agent_mount_real >/dev/null 2>&1; then
        mnt="$(agent_mount_real "$id" 2>/dev/null || printf '%s' "$MNT_POINT")"
    fi
    if _entity_live_upper "$mnt"; then
        UPPER_DIR="$LIVE_UPPER_DIR"
        [ -n "$LIVE_WORK_DIR" ] && WORK_DIR="$LIVE_WORK_DIR"
        ENTITY_UPPER_MODE="$(_upper_mode_of "$UPPER_DIR")"
        ENTITY_UPPER_SOURCE="live"
        return 0
    fi
    [ "$type" = "home" ] || return 0
    other_mode="$(_other_upper_mode "$ENTITY_UPPER_MODE")"
    other_up="$(_entity_upper_for_mode "$type" "$id" "$persist" "$other_mode" upper)"
    other_wk="$(_entity_upper_for_mode "$type" "$id" "$persist" "$other_mode" work)"
    if ! _upper_holds_data "$UPPER_DIR" && _upper_holds_data "$other_up"; then
        UPPER_DIR="$other_up"
        WORK_DIR="$other_wk"
        ENTITY_UPPER_MODE="$other_mode"
        ENTITY_UPPER_SOURCE="orphan"
    fi
    return 0
}

# _home_upper_decide <mounted:0|1> <live_upper> <policy_upper> <other_upper>
# The pure op_mount decision for a HOME's writable layer (#372). Prints one of:
#   policy     bind the policy upper (the normal case)
#   keep_live  mounted on another upper that holds data (or the policy upper
#              holds data too): keep the live upper — never hide it
#   switch     mounted on another upper that holds no data, and the policy
#              upper holds none: the remount can move to the policy upper
#              (op_mount copies the directory skeleton first)
#   adopt      not mounted, the policy upper holds no data, the upper of the
#              other mode holds data: bind that upper
#   conflict   not mounted, BOTH uppers hold data: refuse the mount
#   policy_hidden_other  mounted on the policy upper while the upper of the
#              other mode holds data (an earlier remount hid it): bind as
#              policy, and op_mount logs an error so a person can recover it
_home_upper_decide() {
    local mounted="${1:-0}" live="${2:-}" pol="${3:-}" other="${4:-}"
    if [ "$mounted" = "1" ] && [ -n "$live" ]; then
        if [ "$live" = "$pol" ]; then
            # Already on the policy upper. If the other upper holds data, an
            # earlier remount hid it: say so (op_mount logs an error).
            if _upper_holds_data "$other"; then printf 'policy_hidden_other'; else printf 'policy'; fi
            return 0
        fi
        if _upper_holds_data "$live" || _upper_holds_data "$pol"; then
            printf 'keep_live'
        else
            printf 'switch'
        fi
        return 0
    fi
    if _upper_holds_data "$other"; then
        if _upper_holds_data "$pol"; then printf 'conflict'; else printf 'adopt'; fi
        return 0
    fi
    printf 'policy'
}

# _copy_dir_skeleton <from> <to> — copy a tree that holds only directories
# (checked by the caller with _upper_holds_data) with its modes, owners, times
# and extended attributes, so the view does not lose an empty directory or
# change a directory's permissions when the upper moves. Returns non-zero on
# any failure (the caller then keeps the old upper).
_copy_dir_skeleton() {
    local from="${1:-}" to="${2:-}"
    [ -d "$from" ] || return 0
    mkdir -p "$to" || return 1
    _upper_holds_data "$from" && return 1
    cp -a "$from/." "$to/" 2>/dev/null
}

# _renew_empty_agent_layer <upper> <work> — give an agent overlay fresh, empty
# writable-layer folders when its upper holds nothing (#878, GH #9).
#
# The kernel warns "upperdir/workdir is in-use as upperdir/workdir of another
# mount" when it finds its in-use mark on the INODE of the upper or work folder.
# On prod02 the mark outlived the previous overlay of an agent layer that had
# been mounted for a long time (the boot mount, or a mount that served a
# session): no mount table, no /proc link and no mount namespace showed a second
# overlay, yet the next bind on the same folders warned on every remount. Only
# agents whose generation did not change warned; an agent with a fresh
# generation has a fresh upper and never did. The mark sits on the inode, so a
# bind on a NEW empty folder at the same path cannot meet it. An upper with no
# entry has nothing to lose, and the work folder is scratch space that the
# kernel formats at each mount, so renewing both is safe. Call it only when the
# mount table shows no overlay on these folders (_upper_still_bound is false).
#
# Order matters for a crash: the new folders are made first, they are swapped in
# by rename, and the old ones are removed last. Any failure leaves the old
# folders in place and returns non-zero; the caller then binds on them as before.
# Returns 0 when both were renewed, 1 when nothing changed (the upper holds an
# entry, a folder is a link or a mount point, or a step failed).
_renew_empty_agent_layer() {
    local upper="${1:-}" work="${2:-}" tag new_up new_wk old_up old_wk
    [ -n "$upper" ] && [ -n "$work" ] || return 1
    [ -d "$upper" ] && [ -d "$work" ] || return 1
    if [ -L "$upper" ] || [ -L "$work" ]; then return 1; fi
    if mountpoint -q "$upper" 2>/dev/null || mountpoint -q "$work" 2>/dev/null; then return 1; fi
    # Anything inside the upper (a file, a folder, a whiteout) is data: keep it.
    [ -z "$(find "$upper" -mindepth 1 -print -quit 2>/dev/null)" ] || return 1
    tag="renew.$$.${RANDOM:-0}"
    new_up="${upper}.${tag}"; new_wk="${work}.${tag}"
    old_up="${upper}.old.${tag}"; old_wk="${work}.old.${tag}"
    mkdir "$new_up" 2>/dev/null || return 1
    if ! mkdir "$new_wk" 2>/dev/null; then rmdir "$new_up" 2>/dev/null; return 1; fi
    # Same mode, owner, times and attributes as the folders they replace.
    if ! { cp -a "$upper/." "$new_up/" 2>/dev/null && cp -a "$work/." "$new_wk/" 2>/dev/null; }; then
        rmdir "$new_up" "$new_wk" 2>/dev/null
        return 1
    fi
    # The work folder content is kernel scratch space: the new one starts empty.
    find "$new_wk" -mindepth 1 -delete 2>/dev/null || true
    if ! mv -T "$upper" "$old_up" 2>/dev/null; then rmdir "$new_up" "$new_wk" 2>/dev/null; return 1; fi
    if ! mv -T "$new_up" "$upper" 2>/dev/null; then
        mv -T "$old_up" "$upper" 2>/dev/null
        rmdir "$new_up" "$new_wk" 2>/dev/null
        return 1
    fi
    if ! mv -T "$work" "$old_wk" 2>/dev/null; then
        # Put the old upper back so the pair stays as it was.
        mv -T "$upper" "$new_up" 2>/dev/null && mv -T "$old_up" "$upper" 2>/dev/null
        rmdir "$new_up" "$new_wk" 2>/dev/null
        return 1
    fi
    if ! mv -T "$new_wk" "$work" 2>/dev/null; then
        mv -T "$old_wk" "$work" 2>/dev/null
        mv -T "$upper" "$new_up" 2>/dev/null && mv -T "$old_up" "$upper" 2>/dev/null
        rmdir "$new_up" "$new_wk" 2>/dev/null
        return 1
    fi
    rmdir "$old_up" 2>/dev/null || true
    rm -rf -- "$old_wk" 2>/dev/null || true
    return 0
}

# home_mount_in_use <mount_point>
# True (0) if a LIVE INTERACTIVE agent/terminal session is using this home mount
# — i.e. one a umount/remount would disrupt with ENOENT. Used to gate the
# post-bake reclaim (refresh + ZRAM cleanup) so it never remounts under a live
# session, only when the home is genuinely idle.
#
# WHY NOT a bare `HOME=<mount>` environ scan (the obvious approach, and what an
# earlier cut of this did): the plugin's OWN permanent daemons run with
# HOME=<mount> for the plugin's whole lifetime — the per-user session
# `dbus-daemon --session` and the `secret-service-daemon` (its keyring store
# lives under <mount>/.local/share). A HOME= scan matches those, so the home
# would read "busy" FOREVER and reclaim would never run (zram never reclaimed).
# Orphaned detached `tmux` from an unreaped close has the same effect. Neither is
# an interactive session a user is connected to.
#
# WHY ttyd: every interactive workspace/terminal session is fronted by a live
# `ttyd` whose child env (on its argv: `... env AICLI_HOME=<mount> ... aicli-shell.sh`)
# carries AICLI_HOME=<mount>. ttyd presence = a user is actually connected and the
# agent may touch HOME at any moment (e.g. claude's mkdir ~/.claude/session-env/
# <uuid>) — exactly the op that ENOENTs in the unmounted window. When all such
# sessions close, no ttyd carries this mount, so reclaim proceeds (daemons persist
# but only touch HOME rarely; that residual matches pre-fix behaviour).
#
# fuser -sm is kept as a fast path for any process holding a real open fd / cwd /
# exe on the fs (covers agent overlays and any directly-held handle).
#
# Best-effort: runs as root. Transient PIDs vanishing mid-scan are ignored.
# Classify a mount holder. Args: <pid> [cmdline_override].
# LEGACY (#960: no new daemon starts; this covers one left by an older version). Returns 0 if the process is the plugin's OWN secret-service-daemon or its
# session dbus-daemon (whose only hold is upper-dir files that survive a
# lower-only consolidation remount). Returns 1 otherwise. The cmdline override
# (NUL- or space-separated) lets unit tests drive it without real PIDs.
_holder_is_infra_daemon() {
    local _pid="$1" _cmd="${2:-}"
    if [ -z "$_cmd" ] && [ -n "$_pid" ]; then
        _cmd="$(tr '\0' ' ' < "/proc/$_pid/cmdline" 2>/dev/null)"
    else
        _cmd="$(printf '%s' "$_cmd" | tr '\0' ' ')"
    fi
    case "$_cmd" in
        */secret-service/secret-service-daemon*|*/src/secret-service/secret-service-daemon*) return 0 ;;
        *dbus-daemon*--session*unraid-aicliagents/secret-service/*) return 0 ;;
        *) return 1 ;;
    esac
}

home_mount_in_use() {
    local mnt="$1"
    [ -n "$mnt" ] || return 1
    # Live interactive session: a ttyd whose argv carries AICLI_HOME=<mount>.
    # This is the authoritative "busy" signal and is never filtered.
    local _pid
    for _pid in $(pgrep -x ttyd 2>/dev/null); do
        if tr '\0' '\n' < "/proc/$_pid/cmdline" 2>/dev/null | grep -qxF "AICLI_HOME=$mnt"; then
            return 0
        fi
    done
    # GitHub #15: an unmounted home path is not a mountpoint, so `fuser -m`
    # walks up to the filesystem that CONTAINS it (often the rootfs) and
    # reports every process on that whole filesystem as a "holder" — a mass
    # false positive. The ttyd scan above is already the authoritative live-
    # session signal and ran regardless of mount state; only run fuser when
    # an overlay is actually mounted at $mnt.
    _overlay_present_at "$mnt" || return 1
    # Open fd / cwd / exe / mmap holders, EXCLUDING the plugin's own infra
    # daemons (keyring.json lives in the upper dir; a lower-only consolidation
    # remount keeps their fds valid). If a non-infra holder remains -> busy.
    # fuser unavailable or error -> treat as busy (fail safe); rc 1 (no holders) -> proceed to not-busy.
    command -v fuser >/dev/null 2>&1 || return 0
    local _fuser_pids _fuser_rc
    _fuser_pids="$(fuser -m "$mnt" 2>/dev/null)"; _fuser_rc=$?
    # rc 0 = holders exist; rc 1 = none; anything else = error -> fail safe (busy)
    if [ "$_fuser_rc" -ne 0 ] && [ "$_fuser_rc" -ne 1 ]; then return 0; fi
    local _holders
    _holders="$(printf '%s' "$_fuser_pids" | tr -s ' \t' '\n' | grep -E '^[0-9]+$' || true)"
    for _pid in $_holders; do
        _holder_is_infra_daemon "$_pid" || return 0
    done
    return 1
}

# WP #1309 / ADR 0001: the busy-arbiter for the overlay-remount chokepoint.
#
# _proc_mounts_path -> the /proc/mounts source. Overridable via AICLI_PROC_MOUNTS
# (a TEST hook ONLY — mirrors the AICLI_ITEST_GUARD / AICLI_CONSOLIDATE_MAX_LAYERS
# precedent) so the arbiter below is unit-testable without a real kernel mount.
_proc_mounts_path() { printf '%s' "${AICLI_PROC_MOUNTS:-/proc/mounts}"; }

# _overlay_present_at <mnt> -> 0 (true) IFF /proc/mounts shows an overlay mounted
# at exactly <mnt>. Mirrors PHP isHomeMountHealthy's "^overlay <mnt> overlay" probe.
_overlay_present_at() {
    local mnt="${1:-}"
    [ -n "$mnt" ] || return 1
    awk -v m="$mnt" '$2==m && $3=="overlay"{f=1} END{exit f?0:1}' "$(_proc_mounts_path)" 2>/dev/null
}

# _upper_still_bound <upper> <work> -> 0 (true) IFF the mount table still lists an
# overlay whose upperdir or workdir is <upper> or <work>. Forgejo #303 (spec
# docs/specs/OP_MOUNT_BUSY_REMOUNT_SAFETY.md, 2026-09-23): op_mount runs this
# after the busy-arbiter and before it binds. A second overlay on the same
# writable layer is the copy-up-poison shape (WP #1309), so op_mount refuses the
# bind instead of doing it. Reads _proc_mounts_path, so the unit test can stub it.
# Paths with spaces are not supported (the plugin never uses them).
_upper_still_bound() {
    local upper="${1:-}" work="${2:-}"
    [ -n "$upper" ] || return 1
    awk -v u="upperdir=$upper" -v w="workdir=${work:-/nonexistent-workdir}" '
        $3=="overlay" {
            n = split($4, opt, ",")
            for (i = 1; i <= n; i++) if (opt[i] == u || opt[i] == w) { f = 1 }
        }
        END { exit f ? 0 : 1 }' "$(_proc_mounts_path)" 2>/dev/null
}

# _mount_teardown_arbiter <mnt> — THE single busy-arbiter for the overlay
# (re)mount chokepoint (WP #1309; spec docs/specs/OP_MOUNT_BUSY_REMOUNT_SAFETY.md).
# Safely release an existing mount before a fresh overlay bind on the SAME
# upper/work, and NEVER do `umount -l` followed by an immediate rebind — that is
# the copy-up-poison path (a lazy umount only detaches from the namespace and
# defers releasing upper/work, so a fresh overlay double-binds the same upper →
# kernel "undefined behaviour", new-file create returns ENOENT).
#
# Uses ONLY `mountpoint`, a single SYNCHRONOUS `umount`, and a /proc/mounts
# overlay probe, so it is fully PATH-stubbable for unit tests. Return codes map
# straight onto storagectl's exit contract:
#   0  released, or never mounted              -> caller binds a fresh overlay
#   2  busy (umount refused) + live overlay    -> caller DEFERS (exit 2); the
#      upper holds all the data, only the lower refresh waits for the next idle
#   1  busy + NOT a healthy overlay (phantom)  -> caller errors (exit 1)
_mount_teardown_arbiter() {
    local mnt="${1:-}"
    [ -n "$mnt" ] || return 0
    mountpoint -q "$mnt" 2>/dev/null || return 0     # not mounted -> safe to bind fresh
    if umount "$mnt" 2>/dev/null; then               # REAL (non-lazy) umount ONLY
        # GH #9 (root cause found 2026-09-17): a REAL umount releases the
        # kernel's "in use as upperdir/workdir" mark on UPPER_DIR/WORK_DIR
        # synchronously — verified on this kernel with immediate remounts on
        # tmpfs and ZFS (0 warnings in 16 tries). The warning the plugin kept
        # logging came from a lazily detached overlay-on-overlay (the consolidate
        # merge mount) keeping the PREVIOUS home overlay's superblock alive via
        # its private lower clone, not from any teardown latency, so there is
        # nothing to wait for here. See _umount_real_or_detach_logged below.
        return 0                                      # released -> safe to bind fresh
    fi
    # umount refused: the mount is BUSY. NEVER lazy-umount-then-rebind.
    if _overlay_present_at "$mnt"; then
        return 2                                      # keep the live overlay; defer the refresh
    fi
    # #737: a plain-folder bind whose source folder was deleted (the storage engine
    # change archived it while a session held it, then the archive was removed). It
    # has no upper or work directory, so a lazy detach cannot poison a copy-up; the
    # running sessions keep the files they opened. Without this, no new session of
    # that agent could start until every old one closed.
    if _bind_source_deleted_at "$mnt" && umount -l "$mnt" 2>/dev/null; then
        return 0                                      # detached -> safe to bind fresh
    fi
    return 1                                          # busy + phantom -> unsafe to remount
}

# Test seam for the mount table with each mount's root (field 4), as
# _proc_mounts_path is for /proc/mounts.
_proc_mountinfo_path() { printf '%s' "${AICLI_PROC_MOUNTINFO:-/proc/self/mountinfo}"; }

# _bind_source_deleted_at <mnt> -> 0 (true) IFF the mount at exactly <mnt> is not an
# overlay and its root (the folder it binds) has been deleted: the kernel then
# shows the root with "//deleted" at its end.
_bind_source_deleted_at() {
    local mnt="${1:-}"
    [ -n "$mnt" ] || return 1
    awk -v m="$mnt" '
        $5 == m {
            fs = ""
            for (i = 7; i <= NF; i++) if ($i == "-") { fs = $(i + 1); break }
            if (fs != "overlay" && $4 ~ /\/\/deleted$/) f = 1
        }
        END { exit f ? 0 : 1 }' "$(_proc_mountinfo_path)" 2>/dev/null
}

# WP #1263 (#7): canonical per-entity overlay-mount-op lock path.
#
# Every overlay (re)mount of an entity routes through op_mount — the launch path
# (StorageMountService::ensureHomeMounted -> storagectl mount -> op_mount), the
# post-bake reclaim refresh (op_bake -> op_mount), and the post-consolidate
# remount (op_consolidate -> op_mount) all call it. Taking this flock INSIDE
# op_mount therefore serialises a launch's stack assembly against a concurrent
# reclaim/consolidate remount, closing the residual race that the
# home_mount_in_use defer leaves open: a launch begins before its ttyd exists, so
# the home momentarily reads "idle" and a supervisor reclaim could umount/remount
# the overlay out from under the assembling launch.
#
# It is a SEPARATE lock from the per-entity bake lock
# (/var/run/aicli-bake-<type>-<id>.lock): the bake lock guards the whole
# squashfs write, which is safe during a live session and must NOT block a launch
# for minutes — only the brief remount needs mutual exclusion. It is also
# separate from PHP's home_mount lock (which serialises PHP-vs-PHP launches);
# making op_mount block on THAT file would deadlock (PHP holds it across the
# op_mount exec). Sanitisation matches storage_ops.sh _LOCK_ID ([^a-zA-Z0-9_-] -> _).
mount_op_lock_path() {
    local _type="${1:-home}" _id="${2:-}"
    local _safe="${_id//[^a-zA-Z0-9_-]/_}"
    echo "/var/run/aicli-mount-op-${_type}-${_safe}.lock"
}

# WP #1278 (#3): consolidate lowerdir-completeness guard helpers.
#
# op_consolidate bakes the consolidated layer from the MERGED overlay view, then
# DELETES the old delta layers. If the overlay it reads is "short" — fewer
# lowerdirs mounted than there are .sqsh layers on disk — the consolidated layer
# omits the missing layers' data and the delete destroys those deltas
# permanently (the May-29 Tower vector: the consolidated was missing the user's
# conversations). WP #1246 added a pre-consolidate mount refresh; this pair is
# the assertion backstop so a still-short mount aborts BEFORE any delete.

# _count_lowerdirs_in_opts <overlay-options-string> -> number of lowerdir entries
# (0 if there is no lowerdir token). The options string is field 4 of a
# /proc/mounts overlay line: lowerdir is a colon-joined path list, comma-
# separated from upperdir/workdir. Our loop-mount lower paths never contain a
# comma, so [^,] safely delimits the lowerdir value. ERE only — no PCRE.
_count_lowerdirs_in_opts() {
    local opts="${1:-}" lower
    lower=$(printf '%s' "$opts" | sed -n -E 's/.*lowerdir=([^,]*).*/\1/p')
    [ -n "$lower" ] || { printf '0'; return 0; }
    printf '%s' "$lower" | awk -F: '{print NF}'
}

# _overlay_lowerdir_string <mnt_point> -> the options field of the overlay
# mounted at <mnt_point> ('' if none). Reads /proc/mounts directly: findmnt can
# truncate very long option strings, and /proc/mounts is always present on the
# live box. The LAST matching overlay line wins (the most recent mount), so a
# refresh's new mount is the one measured.
_overlay_lowerdir_string() {
    local mnt="${1:-}"
    [ -n "$mnt" ] || return 0
    awk -v m="$mnt" '$2==m && $3=="overlay"{o=$4} END{if(o!="")print o}' /proc/mounts 2>/dev/null
}

# _mounted_lower_count <mnt_point> -> number of lowerdirs in the live overlay at
# <mnt_point> (0 if not an overlay mount). Convenience composition of the two
# helpers above for callers that just want the count.
_mounted_lower_count() {
    _count_lowerdirs_in_opts "$(_overlay_lowerdir_string "${1:-}")"
}

# WP #922: Flash-backed failure-snapshot helpers.
#
# When a storage script (consolidate_layers.sh, commit_stack.sh, …) exits
# non-zero, capture the last 50 lines of DEBUG_LOG to a Flash-backed file so
# the cause survives /tmp rotation. Also drop a short stderr-tail snippet the
# supervisor can splice into its lifecycle event for at-a-glance diagnosis
# without opening the per-failure file.
#
# Flash wear footprint: ~5 KB per failure, capped at 50 files. Trivial.
# #1254: AICLI_FAILURES_DIR redirects failure snapshots off USB flash for the L3.5
# suite (test-only; unset in production -> the flash path).
FAILURE_DIR="${AICLI_FAILURES_DIR:-${PLUGIN_BASE}/failures}"

# snapshot_failure <type> <id> <exit_code> <source>
# Best-effort — never fails, always returns 0.
snapshot_failure() {
    local f_type="${1:-unknown}"
    local f_id="${2:-unknown}"
    local f_exit="${3:-1}"
    local f_source="${4:-storage_script}"
    local ts
    ts=$(date -u '+%Y%m%dT%H%M%SZ' 2>/dev/null || date '+%Y%m%dT%H%M%S')

    mkdir -p "$FAILURE_DIR" 2>/dev/null || return 0

    local safe_type safe_id
    safe_type=$(printf '%s' "$f_type" | tr -c 'A-Za-z0-9_.-' '_')
    safe_id=$(printf '%s' "$f_id"   | tr -c 'A-Za-z0-9_.-' '_')

    local out="$FAILURE_DIR/${f_source}_${safe_type}_${safe_id}_${ts}.log"
    {
        echo "# AICliAgents failure snapshot"
        echo "# source: $f_source"
        echo "# entity: $f_type/$f_id"
        echo "# exit_code: $f_exit"
        echo "# captured_at: $(date -u '+%Y-%m-%dT%H:%M:%SZ' 2>/dev/null || date)"
        echo "# debug.log tail (last 50 lines):"
        echo "# ----"
        [ -f "$DEBUG_LOG" ] && tail -n 50 "$DEBUG_LOG" 2>/dev/null
    } > "$out" 2>/dev/null || true

    # stderr_tail for the supervisor's lifecycle event — per-entity so
    # concurrent failures don't collide.
    local tail_path="${MOUNT_ROOT}/.stderr_tail_${safe_type}_${safe_id}.txt"
    [ -f "$DEBUG_LOG" ] && tail -n 10 "$DEBUG_LOG" 2>/dev/null > "$tail_path" 2>/dev/null || true

    # Rotate the failures dir — keep the 50 most-recent snapshots; older ones
    # are unlinked. Flash-cheap, avoids unbounded growth.
    ls -1t "$FAILURE_DIR" 2>/dev/null | tail -n +51 | while read -r oldfile; do
        [ -n "$oldfile" ] && rm -f "$FAILURE_DIR/$oldfile" 2>/dev/null || true
    done

    return 0
}

# install_failure_trap <type> <id> <source>
# Registers an EXIT trap that calls snapshot_failure on non-zero exit, except
# for exit code 2 (which means "deferred — busy", not a failure). Call near
# the top of any storage script that wants the snapshot behaviour.
install_failure_trap() {
    local t_type="${1:-unknown}"
    local t_id="${2:-unknown}"
    local t_source="${3:-storage_script}"
    # 2026-09-30 (#374): the exit hooks run first, on EVERY exit (0, 1, 2, a
    # set -e stop, a signal that the op turns into an exit). They remove the
    # op's scratch folders (aicli_on_exit). The exit code does not change.
    # shellcheck disable=SC2064 — intentional eager expansion of $t_* here.
    trap "ec=\$?; aicli_run_exit_hooks; if [ \$ec -ne 0 ] && [ \$ec -ne 2 ]; then snapshot_failure '$t_type' '$t_id' \$ec '$t_source'; fi" EXIT
}

# ---- 2026-09-30 (#374): exit hooks + the SQLite stage folder ----------------
# docs/specs/HOME_STORAGE_LIFECYCLE.md "2026-09-30 — the SQLite stage folder".
# On .4 every scheduled bake of the root home copied 29 SQLite databases (up to
# 2.5 GB) into ${MOUNT_ROOT}/.sqlite_stage_home_root_<pid>, then
# stopped with exit 2 and left the copy behind. /tmp is the RAM root file
# system: it filled to 100 % and every agent on the box failed. Now:
#   1. the stage folder is on the file system of the writable layer (the
#      persist device for a disk upper, the zram device for a zram upper),
#      never on the RAM root file system by default;
#   2. the op removes it on every exit (aicli_on_exit + install_failure_trap);
#   3. each bake first removes stage folders whose owner process has ended;
#   4. the op stages nothing when the file system has no room for the copies.

# aicli_on_exit <function> — run <function> when this (sub)shell exits, through
# install_failure_trap's EXIT handler. A function name only, no arguments.
: "${AICLI_EXIT_HOOKS:=}"
aicli_on_exit() {
    case " $AICLI_EXIT_HOOKS " in *" ${1:-} "*) return 0 ;; esac
    AICLI_EXIT_HOOKS="${AICLI_EXIT_HOOKS:+$AICLI_EXIT_HOOKS }${1:-}"
}

# aicli_run_exit_hooks — run every registered hook once. Never fails.
aicli_run_exit_hooks() {
    local _h _hooks="${AICLI_EXIT_HOOKS:-}"
    AICLI_EXIT_HOOKS=""
    for _h in $_hooks; do
        declare -F "$_h" >/dev/null 2>&1 || continue
        "$_h" 2>/dev/null || true
    done
    return 0
}

# The folder of the stage folders that old versions made (the RAM root file
# system). A bake still sweeps it, so an upgrade removes their leftovers.
AICLI_SQLITE_STAGE_LEGACY_ROOT="${MOUNT_ROOT}"

# sqlite_stage_root <upper_dir> — the folder that holds the SQLite stage folder
# of a bake of <upper_dir>: the parent folder of the writable layer, so the
# copies use the same file system as the layer (disk upper -> the persist
# device, zram upper -> the zram device). AICLI_SQLITE_STAGE_ROOT overrides it
# (tests, or a person who wants a pool folder).
sqlite_stage_root() {
    if [ -n "${AICLI_SQLITE_STAGE_ROOT:-}" ]; then
        printf '%s\n' "${AICLI_SQLITE_STAGE_ROOT%/}"
        return 0
    fi
    local up="${1%/}"
    [ -n "$up" ] || return 1
    printf '%s\n' "$(dirname "$up")"
}

# sqlite_stage_path <root> <tag> <type> <id> <pid> — the stage folder name.
# The owner pid is the LAST "_" field: sqlite_stage_sweep_orphans reads it.
sqlite_stage_path() {
    local root="${1%/}" tag="${2:-}" type="${3:-}" id="${4:-}" pid="${5:-}"
    printf '%s/.sqlite_stage_%s%s_%s_%s\n' "$root" "${tag:+${tag}_}" "$type" "${id//[^a-zA-Z0-9_-]/_}" "$pid"
}

# _stage_owner_alive <pid> — true when a process with this pid exists. /proc, not
# kill -0: kill -0 fails for a live process of another user.
_stage_owner_alive() {
    case "${1:-}" in ''|*[!0-9]*) return 1 ;; esac
    [ -d "/proc/$1" ]
}

# sqlite_stage_sweep_orphans <root>... — remove every .sqlite_stage_* folder in
# each <root> whose owner process (the pid after the last "_") has ended.
# Prints each removed path. A folder of a live process stays.
sqlite_stage_sweep_orphans() {
    local root d name pid
    for root in "$@"; do
        [ -n "$root" ] && [ -d "$root" ] || continue
        for d in "$root"/.sqlite_stage_*; do
            [ -d "$d" ] || continue
            name="${d##*/}"
            pid="${name##*_}"
            case "$pid" in ''|*[!0-9]*) continue ;; esac
            [ "$pid" = "${BASHPID:-$$}" ] && continue
            _stage_owner_alive "$pid" && continue
            rm -rf -- "$d" 2>/dev/null || true
            [ -e "$d" ] || printf '%s\n' "$d"
        done
    done
    return 0
}

# bake_merge_sweep_orphans <upper_dir> — remove the hardlink merge folders
# (<upper>.bake_merge_<pid>, bake_via_hardlink_merge) of ended processes. A
# killed bake leaves one behind; its SQLite copies are full size. Prints each
# removed path.
bake_merge_sweep_orphans() {
    local up="${1%/}" d pid
    [ -n "$up" ] || return 0
    for d in "$up".bake_merge_*; do
        [ -d "$d" ] || continue
        pid="${d##*.bake_merge_}"
        case "$pid" in ''|*[!0-9]*) continue ;; esac
        [ "$pid" = "$$" ] && continue
        _stage_owner_alive "$pid" && continue
        rm -rf -- "$d" 2>/dev/null || true
        [ -e "$d" ] || printf '%s\n' "$d"
    done
    return 0
}

# _path_on_ram_rootfs <path> — true when <path> is on the RAM root file system
# (the "/" mount with fstype rootfs, tmpfs or ramfs). The zram device mounted
# at ZRAM_BASE is a separate file system and does not count.
_path_on_ram_rootfs() {
    local tgt fst
    tgt="$(findmnt -no TARGET -T "${1:-/}" 2>/dev/null | head -1)"
    fst="$(findmnt -no FSTYPE -T "${1:-/}" 2>/dev/null | head -1)"
    [ "$tgt" = "/" ] || return 1
    case "$fst" in rootfs|tmpfs|ramfs) return 0 ;; esac
    return 1
}

# sqlite_stage_fits <root> <db paths...> — true when the file system of <root>
# has room for a copy of each database (the .db plus its -wal, which the
# backup folds in), plus AICLI_SQLITE_STAGE_MARGIN_MB (default 32; the new layer has its own
# space check with its own margin, so this only keeps a small reserve and a
# small persist device still saves a small database). On the RAM
# root file system it also keeps AICLI_SQLITE_STAGE_RAM_RESERVE_MB (default
# 2048) free, so a stage can never fill it. Sets STAGE_NEED_MB, STAGE_FREE_MB,
# STAGE_DB_MB and STAGE_ON_RAM. Free space that cannot be read does not block
# (the same rule as check_disk_space and _layer_fits_space).
sqlite_stage_fits() {
    local root="${1:-}"; shift || true
    local margin="${AICLI_SQLITE_STAGE_MARGIN_MB:-32}" reserve=0
    local bytes=0 b f free
    case "$margin" in ''|*[!0-9]*) margin=32 ;; esac
    for f in "$@"; do
        [ -f "$f" ] || continue
        b="$(stat -c '%s' "$f" 2>/dev/null || echo 0)"
        case "$b" in ''|*[!0-9]*) b=0 ;; esac
        bytes=$((bytes + b))
        if [ -f "$f-wal" ]; then
            b="$(stat -c '%s' "$f-wal" 2>/dev/null || echo 0)"
            case "$b" in ''|*[!0-9]*) b=0 ;; esac
            bytes=$((bytes + b))
        fi
    done
    STAGE_ON_RAM=0
    if _path_on_ram_rootfs "$root"; then
        STAGE_ON_RAM=1
        reserve="${AICLI_SQLITE_STAGE_RAM_RESERVE_MB:-2048}"
        case "$reserve" in ''|*[!0-9]*) reserve=2048 ;; esac
    fi
    STAGE_DB_MB=$(( (bytes + 1048575) / 1048576 ))
    STAGE_NEED_MB=$(( STAGE_DB_MB + margin + reserve ))
    free="$(df -Pm "$root" 2>/dev/null | awk 'NR==2 {print $4}')"
    STAGE_FREE_MB="${free:-unknown}"
    case "$free" in ''|*[!0-9]*) return 0 ;; esac
    [ "$free" -ge "$STAGE_NEED_MB" ]
}

# consolidate_stage_fallback_root — the folder (on a pool/array disk) a
# consolidate may stage its SQLite copies in when the default stage folder has no
# room (docs/specs/CONSOLIDATE_STAGE_FALLBACK_LOCATION.md). Precedence:
# AICLI_CONSOLIDATE_STAGE_PATH env (tests) > cfg key consolidate_stage_path.
# Prints nothing when unset. Self-contained cfg read (common.sh may be sourced
# without resolve_paths.sh).
consolidate_stage_fallback_root() {
    local raw="" cfg="${PLUGIN_BASE}/unraid-aicliagents.cfg"
    # The env override is a test seam. SET but EMPTY means "no fallback at all",
    # so a test on a box whose cfg names a folder can still prove the no-fallback
    # path; UNSET means read the cfg (production).
    if [ -n "${AICLI_CONSOLIDATE_STAGE_PATH+x}" ]; then
        raw="$AICLI_CONSOLIDATE_STAGE_PATH"
    elif [ -f "$cfg" ]; then
        raw="$(grep -oP '^consolidate_stage_path="?\K[^"]+' "$cfg" 2>/dev/null | head -1)"
    fi
    case "$raw" in /*) printf '%s\n' "${raw%/}" ;; esac
    return 0
}

# sqlite_stage_fallback_ok <dir> — 0 only for a usable DISK folder: never the RAM
# root file system (a RAM stage filled /tmp on 2026-09-30, #374), never the flash
# (/boot is the device that has no room), creatable (0700) and writable.
sqlite_stage_fallback_ok() {
    local dir="${1%/}"
    [ -n "$dir" ] || return 1
    case "$dir" in /boot|/boot/*) return 1 ;; esac
    mkdir -p "$dir" 2>/dev/null || return 1
    chmod 700 "$dir" 2>/dev/null || true
    [ -d "$dir" ] && [ -w "$dir" ] || return 1
    _path_on_ram_rootfs "$dir" && return 1
    return 0
}

# sqlite_stage_choose_root <db paths...> — consolidate only. Sets the global
# _SQLITE_STAGE_ROOT (already holding the default root) to the first root with
# room: the default, else the configured fallback. Returns 1 when none fits; the
# STAGE_* figures are then the DEFAULT's (the message and the notification show
# what the default needs). STAGE_FALLBACK_USED=1 when the fallback was chosen.
sqlite_stage_choose_root() {
    local default_root="${_SQLITE_STAGE_ROOT:-}" fb
    STAGE_FALLBACK_USED=0
    sqlite_stage_fits "$default_root" "$@" && return 0
    fb="$(consolidate_stage_fallback_root)"
    if [ -n "$fb" ] && [ "$fb" != "$default_root" ] && sqlite_stage_fallback_ok "$fb"; then
        if sqlite_stage_fits "$fb" "$@"; then
            _SQLITE_STAGE_ROOT="$fb"
            STAGE_FALLBACK_USED=1
            return 0
        fi
    fi
    sqlite_stage_fits "$default_root" "$@" || true
    return 1
}

# ----------------------------------------------------------------------------
# Work folder for storage jobs (docs/specs/CONVERT_LAYERED_TO_PLAIN_FOLDERS.md,
# #496 R6). A conversion that has no room on the boot disk copies the home to a
# folder on another disk first. The folder is never /boot, never RAM, never /tmp.
# Order: the setting consolidate_stage_path > Docker appdata > VM domains > a
# protected pool (most free first) > any other disk (most free first).
# Test seams: AICLI_DOCKER_CFG, AICLI_DOMAIN_CFG, AICLI_SHARES_CFG_DIR,
# AICLI_MNT_ROOT (the /mnt folder), AICLI_WORK_POOL_FACTS ("<path> <protected 0|1>
# <free bytes>" per line, replaces the pool scan), AICLI_WORK_FREE_BYTES_FN,
# AICLI_WORK_ALLOW_TMP=1 (unit tests: their temp folders are under /tmp).
# ----------------------------------------------------------------------------

# _cfg_value <file> <KEY> — the value of KEY="..." in an Unraid cfg file.
_cfg_value() {
    [ -f "${1:-}" ] || return 0
    grep -oP "^${2}=\"?\K[^\"]*" "$1" 2>/dev/null | head -1
}

# _share_real_dir <path> — map a user-share path (/mnt/user/<share>/...) to the
# pool that holds the share, so a job never writes through the shfs layer. A
# path that is not on /mnt/user is printed unchanged. Prints nothing when the
# share has no pool (array only): writing there would wake the array disks.
_share_real_dir() {
    local p="${1%/}" mnt="${AICLI_MNT_ROOT:-/mnt}" share rest pool cfgdir
    case "$p" in
        "$mnt"/user/*|"$mnt"/user0/*) ;;
        *) printf '%s\n' "$p"; return 0 ;;
    esac
    rest="${p#"$mnt"/user/}"; rest="${rest#"$mnt"/user0/}"
    share="${rest%%/*}"
    [ "$rest" = "$share" ] && rest="" || rest="/${rest#*/}"
    cfgdir="${AICLI_SHARES_CFG_DIR:-/boot/config/shares}"
    pool="$(_cfg_value "$cfgdir/$share.cfg" shareCachePool)"
    [ -n "$pool" ] || return 0
    printf '%s/%s/%s%s\n' "$mnt" "$pool" "$share" "$rest"
}

# _work_free_bytes <dir> — free bytes on the file system of <dir> (or its
# nearest existing parent).
_work_free_bytes() {
    if [ -n "${AICLI_WORK_FREE_BYTES_FN:-}" ]; then "$AICLI_WORK_FREE_BYTES_FN" "$1"; return; fi
    local d="$1"
    while [ -n "$d" ] && [ ! -d "$d" ]; do d="$(dirname "$d")"; done
    df -P -B1 "${d:-/}" 2>/dev/null | awk 'NR==2 {print $4}'
}

# _work_pool_facts — "<mount> <protected 0|1> <free bytes>" for each pool or
# disk under /mnt that can hold a work folder (not user shares, not /boot).
# protected = a ZFS pool with a mirror/raidz vdev, or btrfs data in raid1/10/1c3.
_work_pool_facts() {
    if [ -n "${AICLI_WORK_POOL_FACTS+x}" ]; then printf '%s\n' "$AICLI_WORK_POOL_FACTS"; return 0; fi
    local mnt="${AICLI_MNT_ROOT:-/mnt}" tgt fst src prot free
    while read -r tgt fst src; do
        case "$tgt" in
            "$mnt"/user|"$mnt"/user0|"$mnt"/disks/*|"$mnt"/remotes/*|"$mnt"/addons/*|"$mnt"/rootshare*) continue ;;
            "$mnt"/*/*) continue ;;
            "$mnt"/*) ;;
            *) continue ;;
        esac
        prot=0
        case "$fst" in
            zfs)
                zpool status "${src%%/*}" 2>/dev/null | grep -qE '^\s+(mirror|raidz[0-9]*|draid)' && prot=1 ;;
            btrfs)
                btrfs filesystem df "$tgt" 2>/dev/null | grep -qiE '^Data, (RAID1|RAID10|RAID1C3|RAID1C4)' && prot=1 ;;
            xfs|ext4) ;;
            *) continue ;;
        esac
        free="$(_work_free_bytes "$tgt")"
        printf '%s %s %s\n' "$tgt" "$prot" "${free:-0}"
    done < <(findmnt -rn -o TARGET,FSTYPE,SOURCE 2>/dev/null)
}

# work_folder_candidates — print candidate work folders in R6 order, one a line.
work_folder_candidates() {
    local c dock dom
    c="$(consolidate_stage_fallback_root)"
    [ -n "$c" ] && printf '%s\n' "$c"
    dock="$(_cfg_value "${AICLI_DOCKER_CFG:-/boot/config/docker.cfg}" DOCKER_APP_CONFIG_PATH)"
    [ -n "$dock" ] && c="$(_share_real_dir "$dock")" && [ -n "$c" ] && printf '%s/aicliagents/work\n' "${c%/}"
    dom="$(_cfg_value "${AICLI_DOMAIN_CFG:-/boot/config/domain.cfg}" DOMAINDIR)"
    [ -n "$dom" ] && c="$(_share_real_dir "$dom")" && [ -n "$c" ] && printf '%s/aicliagents/work\n' "${c%/}"
    _work_pool_facts | awk 'NF==3 && $2==1' | sort -k3,3nr | awk '{print $1"/aicliagents/work"}'
    _work_pool_facts | awk 'NF==3 && $2!=1' | sort -k3,3nr | awk '{print $1"/aicliagents/work"}'
}

# work_folder_choose <need_bytes> [exclude_fs_of_path] — print the first
# candidate that is usable (sqlite_stage_fallback_ok: not /boot, not RAM,
# creatable, writable), has <need_bytes> free, and is not on the same file
# system as [exclude_fs_of_path] (the boot disk the job wants to free). Return
# 1 with nothing printed when none qualifies (for example while the array is
# stopped and no pool is mounted).
work_folder_choose() {
    local need="${1:-0}" excl="${2:-}" c free excl_dev="" dev
    case "$need" in ''|*[!0-9]*) need=0 ;; esac
    [ -n "$excl" ] && excl_dev="$(stat -c %d "$excl" 2>/dev/null)"
    while IFS= read -r c; do
        [ -n "$c" ] || continue
        [ "${AICLI_WORK_ALLOW_TMP:-0}" = "1" ] || case "$c" in /tmp|/tmp/*) continue ;; esac
        sqlite_stage_fallback_ok "$c" || continue
        if [ -n "$excl_dev" ]; then
            dev="$(stat -c %d "$c" 2>/dev/null)"
            [ "$dev" = "$excl_dev" ] && continue
        fi
        free="$(_work_free_bytes "$c")"
        case "$free" in ''|*[!0-9]*) continue ;; esac
        [ "$free" -ge "$need" ] || continue
        printf '%s\n' "${c%/}"
        return 0
    done < <(work_folder_candidates | awk '!seen[$0]++')
    return 1
}

# ----------------------------------------------------------------------------
# Convert a layered home to plain folders (#496,
# docs/specs/CONVERT_LAYERED_TO_PLAIN_FOLDERS.md). Pure-ish helpers op_graduate
# uses; each works on plain folders so the unit tests drive them without root.
# ----------------------------------------------------------------------------

# Regenerable caches a conversion does not copy (the same set a home merge
# prunes, storage_ops.sh op_consolidate). The folders stay, their content does not.
# BOOT_DISK_SPACE.md R5: the ONE list of cache folders of a home, relative to the
# home, one per line. The cache redirect of a plain home (home_cache_*) and this
# exclude list both read it. The layered merge prune (_bake_prune_patterns) is a
# separate list with the same intent; a test compares the two.
# NOT here: .claude/plugins (installed plugins) and .gemini/tmp (chat logs).
home_cache_dirs() {
    printf '%s\n' .npm .cache .bun/install/cache .claude/cache .claude/shell-snapshots .claude/telemetry tmp
}

CONVERT_CACHE_EXCLUDES="$(home_cache_dirs | sed 's#^#/#; s#$#/*#' | tr '\n' ' ')"
CONVERT_CACHE_EXCLUDES="${CONVERT_CACHE_EXCLUDES% }"

# _rsync_pat_escape <rel> — escape rsync wildcard characters in a literal path.
_rsync_pat_escape() {
    printf '%s' "$1" | sed 's/[][*?\\]/\\&/g'
}

# convert_write_excludes <file> <root> <db-paths...> — write the rsync exclude
# file of a conversion: the regenerable caches, and each SQLite database with
# its -wal/-shm/-journal (the databases are copied with the Online Backup API
# instead). Paths are anchored at <root>.
convert_write_excludes() {
    local out="$1" root="${2%/}"; shift 2
    local p db rel
    : > "$out" || return 1
    # An agent tree holds no cache to drop (BOOT_DISK_SPACE.md R3): its
    # conversion sets CONVERT_NO_CACHE_EXCLUDES=1 and copies every file.
    if [ "${CONVERT_NO_CACHE_EXCLUDES:-0}" != "1" ]; then
        for p in $CONVERT_CACHE_EXCLUDES; do printf '%s\n' "$p" >> "$out"; done
    fi
    for db in "$@"; do
        [ -n "$db" ] || continue
        rel="${db#"$root"/}"
        [ "$rel" != "$db" ] || continue
        rel="/$(_rsync_pat_escape "$rel")"
        printf '%s\n%s\n%s\n%s\n' "$rel" "$rel-wal" "$rel-shm" "$rel-journal" >> "$out"
    done
}

# convert_copy_tree <src> <dst> [exclude_file] [progress_file] — copy a home tree
# with owner, mode, hard links and xattrs (no ACLs: /boot on an internal-boot
# pool is mounted noacl, as op_graduate already assumes). --delete makes a retry
# converge. R14: with [progress_file], rsync writes its overall progress there
# (--info=progress2 over a file list built up front, so the percentage is of
# the whole copy); the tray reads it (SupervisorService::graduateCopyProgress).
convert_copy_tree() {
    local src="${1%/}" dst="${2%/}" ex="${3:-}" prog="${4:-}"
    local -a args=(-aHX --delete)
    mkdir -p "$dst" || return 1
    [ -n "$ex" ] && args+=(--exclude-from="$ex")
    local rc=0
    if [ -n "$prog" ]; then
        args+=(--info=progress2 --no-inc-recursive)
        rsync "${args[@]}" "$src/" "$dst/" > "$prog" || rc=$?
    else
        rsync "${args[@]}" "$src/" "$dst/" || rc=$?
    fi
    # R-095: rsync exit 24 means "some source files vanished before they were
    # copied". The source is a live view (a mounted home, the person may be
    # writing), so a file that is gone is not a failed copy. The verify step
    # that follows compares the trees; every other non-zero code is a failure.
    if [ "$rc" -eq 24 ]; then
        echo "convert_copy_tree: some source files vanished during the copy (rsync 24); treated as done" >&2
        rc=0
    fi
    return "$rc"
}

# convert_verify_tree <src> <dst> [exclude_file] [samples] — 0 when <dst> holds
# the same tree as <src>: an rsync dry run lists no file to send or delete
# (directory time stamps are ignored), and [samples] (default 20) files read
# back with the same sha256. Prints the first difference on failure.
convert_verify_tree() {
    local src="${1%/}" dst="${2%/}" ex="${3:-}" samples="${4:-20}" diff f rel a b
    local -a args=(-aHXn --delete --itemize-changes)
    [ -n "$ex" ] && args+=(--exclude-from="$ex")
    diff="$(rsync "${args[@]}" "$src/" "$dst/" 2>&1 | grep -v '^\.d' | grep -v '^$' | head -3)"
    if [ -n "$diff" ]; then
        printf 'tree differs: %s\n' "$(printf '%s' "$diff" | tr '\n' ' ')"
        return 1
    fi
    while IFS= read -r f; do
        [ -n "$f" ] || continue
        rel="${f#"$dst"/}"
        # A database is an Online Backup copy, not the same bytes as its source:
        # convert_verify_dbs checks those.
        head -c 16 "$f" 2>/dev/null | grep -qa "SQLite format 3" && continue
        a="$(sha256sum "$src/$rel" 2>/dev/null | awk '{print $1}')"
        b="$(sha256sum "$f" 2>/dev/null | awk '{print $1}')"
        if [ -z "$a" ] || [ "$a" != "$b" ]; then
            printf 'sha256 differs: %s\n' "$rel"
            return 1
        fi
    done < <(find "$dst" -type f -size -64M 2>/dev/null | shuf -n "$samples" 2>/dev/null)
    return 0
}

# convert_sync_until_clean <src> <dst> [exclude_file] [passes] — verify <dst>
# against <src>; while files differ, copy the changes again and verify again,
# up to [passes] (default 5). 0 when clean; 1 with the last difference printed.
# The plugin's own services write into a home with every workspace closed (the
# Relay's peer status and nonces, the hub state, resume records: prod02,
# 2026-10-14, #496 run 3), so one copy and one verify is not enough. Each pass
# copies only what changed, so it takes seconds. Progress goes to stderr.
convert_sync_until_clean() {
    local src="$1" dst="$2" ex="${3:-}" passes="${4:-5}" i why
    case "$passes" in ''|*[!0-9]*) passes=5 ;; esac
    for ((i = 1; i <= passes; i++)); do
        if why="$(convert_verify_tree "$src" "$dst" "$ex" 5)"; then
            return 0
        fi
        echo "[convert] pass $i: changed during the copy ($why) — copying the changes again" >&2
        convert_copy_tree "$src" "$dst" "$ex" >/dev/null 2>&1 || true
    done
    why="$(convert_verify_tree "$src" "$dst" "$ex" 5)" && return 0
    printf '%s\n' "$why"
    return 1
}

# convert_verify_dbs <root> <dst> <db-paths...> — 0 when each database under
# <root> has a copy at the same relative path in <dst> with a SQLite header.
convert_verify_dbs() {
    local root="${1%/}" dst="${2%/}" db rel; shift 2
    for db in "$@"; do
        [ -n "$db" ] || continue
        rel="${db#"$root"/}"
        if ! head -c 16 "$dst/$rel" 2>/dev/null | grep -qa "SQLite format 3"; then
            printf 'database copy missing: %s\n' "$rel"
            return 1
        fi
    done
    return 0
}

# convert_plan_mode <persist_free> <src_bytes> [margin] — print "direct" when
# the persist disk holds a full copy beside the layers, else "staged".
convert_plan_mode() {
    local free="${1:-0}" src="${2:-0}" margin="${3:-536870912}"
    case "$free$src$margin" in *[!0-9]*) printf 'staged'; return 0 ;; esac
    if [ "$free" -ge $((src + margin)) ]; then printf 'direct'; else printf 'staged'; fi
}

# convert_fits_after_free <persist_free> <layers_bytes> <upper_bytes> <copy_bytes> [margin]
# R7: 0 when the plain copy fits on the persist disk once the old layers (and a
# writable layer on the same disk) have moved off it.
convert_fits_after_free() {
    local free="${1:-0}" layers="${2:-0}" upper="${3:-0}" copy="${4:-0}" margin="${5:-536870912}"
    case "$free$layers$upper$copy$margin" in *[!0-9]*) return 1 ;; esac
    [ $((free + layers + upper)) -ge $((copy + margin)) ]
}

# convert_copy_size_on <dir> <target_dir> — the bytes a copy of <dir> will take
# on the file system of <target_dir>. When both are ZFS with compression on, the
# allocated size of <dir> is a fair estimate (same lz4 family); otherwise the
# apparent size (no compression assumed).
convert_copy_size_on() {
    local d="$1" tgt="$2" f1 f2 c1 c2
    f1="$(findmnt -no FSTYPE -T "$d" 2>/dev/null | head -1)"
    f2="$(findmnt -no FSTYPE -T "$tgt" 2>/dev/null | head -1)"
    if [ "$f1" = "zfs" ] && [ "$f2" = "zfs" ]; then
        c1="$(zfs get -H -o value compression "$(findmnt -no SOURCE -T "$d" | head -1)" 2>/dev/null)"
        c2="$(zfs get -H -o value compression "$(findmnt -no SOURCE -T "$tgt" | head -1)" 2>/dev/null)"
        if [ -n "$c1" ] && [ "$c1" != "off" ] && [ -n "$c2" ] && [ "$c2" != "off" ]; then
            du -sB1 "$d" 2>/dev/null | awk '{print $1}'
            return 0
        fi
    fi
    du -sb "$d" 2>/dev/null | awk '{print $1}'
}

# layer_loops_of <file...> — print each loop device that still reads one of the
# files. AICLI_LOSETUP replaces losetup in tests.
layer_loops_of() {
    local f
    for f in "$@"; do
        [ -n "$f" ] || continue
        "${AICLI_LOSETUP:-losetup}" -j "$f" 2>/dev/null | cut -d: -f1
    done | awk 'NF && !seen[$0]++'
}

# _loop_holders <loopdev> — "pid(comm)" of up to 3 processes whose mount table
# still has <loopdev> mounted (another mount namespace: an SSH session, a
# container). For the log only.
_loop_holders() {
    local dev="$1" f pid out=""
    # AICLI_PROC_MOUNTINFO is the same single-file fixture used by the mount
    # table tests. In this mode, report whether the fixture holds the loop; it
    # has no real PID or command name to report.
    if [ -n "${AICLI_PROC_MOUNTINFO:-}" ]; then
        if grep -Fq " $dev " "$AICLI_PROC_MOUNTINFO" 2>/dev/null; then
            printf 'fixture'
        fi
        return 0
    fi
    for f in /proc/[0-9]*/mountinfo; do
        grep -q " $dev " "$f" 2>/dev/null || continue
        pid="${f#/proc/}"; pid="${pid%/mountinfo}"
        out="$out $pid($(cat "/proc/$pid/comm" 2>/dev/null))"
        [ "$(printf '%s' "$out" | wc -w)" -ge 3 ] && break
    done
    printf '%s' "${out# }"
}

# release_layer_loops <file...> — #504: detach every loop device that still reads
# one of the layer files, then wait up to AICLI_LOOP_RELEASE_WAIT_S (default 10)
# seconds for the kernel to let go. An unmount does not always free the loop:
# when the mount is also in another mount namespace, the loop stays attached,
# and a layer file moved to another disk then keeps its space on this disk
# until a reboot (prod02, 2026-10-14, #496 run 4). 0 when no loop is left;
# 1 with "loopdev [holders]" lines printed for the loops that stay.
release_layer_loops() {
    local wait_s="${AICLI_LOOP_RELEASE_WAIT_S:-10}" dev left i
    case "$wait_s" in ''|*[!0-9]*) wait_s=10 ;; esac
    for dev in $(layer_loops_of "$@"); do
        "${AICLI_LOSETUP:-losetup}" -d "$dev" 2>/dev/null || true
    done
    for ((i = 0; ; i++)); do
        left="$(layer_loops_of "$@")"
        [ -z "$left" ] && return 0
        [ "$i" -ge "$wait_s" ] && break
        sleep 1
    done
    for dev in $left; do
        printf '%s %s\n' "$dev" "$(_loop_holders "$dev")"
    done
    return 1
}

# convert_lock_path <type> <id> — the file a running conversion holds (its pid).
convert_lock_path() { printf '%s/.converting_%s_%s' "${AICLI_CONVERT_LOCK_DIR:-${MOUNT_ROOT}}" "$1" "$2"; }

# convert_lock_begin <path> — write this process id and remove it on every exit.
convert_lock_begin() {
    local path="${1:-}"
    printf '%s\n' "${BASHPID:-$$}" > "$path" 2>/dev/null || true
    AICLI_CONVERT_LOCK_PATH="$path"
    AICLI_CONVERT_LOCK_OWNER="${BASHPID:-$$}"
    aicli_on_exit convert_lock_cleanup
}

# Remove only this process's lock; an exit hook must not remove a newer owner.
convert_lock_cleanup() {
    local path="${AICLI_CONVERT_LOCK_PATH:-}" owner="${AICLI_CONVERT_LOCK_OWNER:-}"
    [ -n "$path" ] && [ -n "$owner" ] || return 0
    [ "$(cat "$path" 2>/dev/null)" = "$owner" ] || return 0
    rm -f -- "$path" 2>/dev/null || true
}

# convert_mount_blocked <persist> <type> <id> — #505: 0 (and a reason) when a
# conversion owns this home, so no mount may build its old layered view: a
# conversion process is alive, or a conversion intent is still open (recovery
# finishes or rolls it back first). A lock of a dead process does not block.
convert_mount_blocked() {
    local persist="$1" type="$2" id="$3" lk pid
    lk="$(convert_lock_path "$type" "${id//[^a-zA-Z0-9_-]/_}")"
    if [ -f "$lk" ]; then
        pid="$(head -c 16 "$lk" 2>/dev/null | tr -cd '0-9')"
        if [ -n "$pid" ] && kill -0 "$pid" 2>/dev/null; then
            printf 'conversion running (pid %s)' "$pid"
            return 0
        fi
    fi
    case "$(read_intent "$persist" "$type" "$id")" in
        *'"op":"graduate"'*'"mode":"'*) printf 'conversion intent open'; return 0 ;;
    esac
    return 1
}

# _convert_same_fs <a> <b> — 0 when both paths are on one file system.
_convert_same_fs() { [ "$(stat -c %d "$1" 2>/dev/null)" = "$(stat -c %d "$2" 2>/dev/null)" ]; }

# convert_rollback_fits <persist> <retire> <pt_dir> [margin] — #505: 0 when the
# persist disk can take the retired layers and writable layer back, counting the
# space the partial plain folder frees. Apparent sizes: the layers do not
# compress, so this errs on the safe side for the writable layer only.
convert_rollback_fits() {
    local persist="$1" retire="$2" pt="$3" margin="${4:-67108864}" need free gain
    # Same file system (direct mode): the move back is a rename and needs no room.
    _convert_same_fs "$retire" "$persist" && return 0
    need="$(du -sb "$retire" 2>/dev/null | awk '{print $1}')"; need="${need:-0}"
    free="$(_work_free_bytes "$persist")"; free="${free:-0}"
    gain=0
    [ -d "$pt" ] && gain="$(du -sB1 "$pt" 2>/dev/null | awk '{print $1}')"
    case "$need$free${gain:-0}$margin" in *[!0-9]*) return 1 ;; esac
    [ $((free + ${gain:-0})) -ge $((need + margin)) ]
}

# convert_rollback <persist> <pt_dir> <retire> <upper> — #505 (R5): put the
# retired layers and the writable layer back and drop the partial plain folder.
#   0 = done (the caller clears the intent);
#   3 = not enough room: NOTHING was moved, everything stays in <retire>;
#   1 = a move failed part way: what moved stays moved, the caller keeps the
#       intent, and the next try moves the rest (each step can run again).
convert_rollback() {
    local persist="${1%/}" pt="$2" retire="$3" upper="$4" f rc=0
    # R-001 (#579): a writable layer on another file system (RAM) was set aside
    # as <upper>.convert-keep. It is the only copy of the unsaved work, so it goes
    # back FIRST, before anything can stop the rollback (a rename: no room needed).
    if [ -n "$upper" ] && [ -d "$upper.convert-keep" ]; then
        rm -rf "$upper" 2>/dev/null || true
        mv -f "$upper.convert-keep" "$upper" || return 1
    fi
    # Nothing moved yet: only the partial plain folder goes.
    [ -d "$retire" ] || { rm -rf "$pt" 2>/dev/null || true; return 0; }
    if ! convert_rollback_fits "$persist" "$retire" "$pt"; then
        return 3
    fi
    rm -rf "$pt" 2>/dev/null || true
    for f in "$retire"/*.sqsh; do
        [ -f "$f" ] || continue
        mv -f "$f" "$persist/" || { rc=1; break; }
    done
    if [ "$rc" -eq 0 ] && [ -n "$upper" ] && [ -d "$retire/upper" ]; then
        # A failed cross-disk move leaves a part copy at <upper>: remove it
        # first, so a retry never moves the folder INTO it.
        rm -rf "$upper" 2>/dev/null || true
        mv -f "$retire/upper" "$upper" || rc=1
    fi
    [ "$rc" -eq 0 ] && rmdir "$retire" 2>/dev/null
    return "$rc"
}

# convert_cleanup_failed_copy <copy> <staging_marker> — remove an uncommitted
# plain copy after a hard conversion failure. Keep the marker while the copy is
# still present so the Boot disk space card can offer it for removal.
convert_cleanup_failed_copy() {
    local copy="${1:-}" marker="${2:-}"
    [ -n "$copy" ] && [ -n "$marker" ] && [ "$copy" != "/" ] || return 1
    if [ -e "$copy" ] || [ -L "$copy" ]; then
        rm -rf -- "$copy" 2>/dev/null || true
    fi
    if [ -e "$copy" ] || [ -L "$copy" ]; then
        return 1
    fi
    rm -f -- "$marker" 2>/dev/null || true
    return 0
}

# convert_discard_partial_copy <persist> <type> <id> <lock_id> <default_pt> — #882:
# remove the half-made plain copy that a stopped layers-to-plain job left, and
# keep the layers. It acts only on a staging marker (the job wrote it BEFORE the
# copy and removes it only after the switch). The caller has checked that no
# intent exists and that the layers are still in place. The marker names the copy:
#   line 1 is an absolute path (a home or legacy agent copy), or empty (the copy is
#   <default_pt>), or a version name (a side-by-side
#   agent: the version folder and its stable link go).
# 0 = the copy is gone (or there was none); 1 = it could not be removed or the
# marker names a path that is not a copy of this item (nothing is removed then).
convert_discard_partial_copy() {
    local persist="${1%/}" type="$2" id="$3" lock_id="$4" default_pt="$5"
    local marker="$persist/.graduate_staging_${type}_${lock_id}" copy="" gen="" first
    [ -f "$marker" ] || return 0
    first="$(sed -n 1p "$marker" 2>/dev/null)"
    case "$first" in
        /*) copy="$first" ;;
        '') copy="$default_pt" ;;
        *)
            gen="$(printf '%s' "$first" | tr -cd 'a-zA-Z0-9_-')"
            [ -n "$gen" ] && copy="$persist/passthrough/agents/.versions/$id/$gen"
            ;;
    esac
    [ -n "$copy" ] || return 1
    case "$copy" in *..*) return 1 ;; esac
    case "$copy" in
        "$persist"/passthrough/*|*"/${type}_${lock_id}") : ;;
        *) return 1 ;;
    esac
    if [ -n "$gen" ]; then
        # The stable link (made just before the intent) and the version folder go together.
        agent_convert_unlink_layout "$persist" "$id" "$gen"
    fi
    convert_cleanup_failed_copy "$copy" "$marker"
}

# convert_acquire_graduate_bake_lock <type> <lock_id> <force_direct> — keep a
# normal graduate non-blocking, but let a global migration wait briefly for a
# supervisor pass that already owns the entity lock.
convert_acquire_graduate_bake_lock() {
    local type="${1:-}" lock_id="${2:-}" force_direct="${3:-0}"
    local lock_dir="${AICLI_BAKE_LOCK_DIR:-/var/run}"
    local wait_s="${AICLI_GRADUATE_BAKE_LOCK_WAIT_S:-30}"
    [ -n "$type" ] && [ -n "$lock_id" ] || return 1
    mkdir -p "$lock_dir" 2>/dev/null || return 1
    exec 9>"$lock_dir/aicli-bake-${type}-${lock_id}.lock" || return 1
    if [ "$force_direct" = "1" ]; then
        case "$wait_s" in ''|*[!0-9]*) wait_s=30 ;; esac
        if [ "${#wait_s}" -gt 3 ]; then
            wait_s=120
        else
            wait_s=$((10#$wait_s))
            [ "$wait_s" -le 120 ] || wait_s=120
        fi
        flock -w "$wait_s" 9
    else
        flock -n 9
    fi
}

# convert_rsync_plain_tree <src> <dst> <marker> <force_direct> — copy an agent
# tree for the legacy/global graduate path. A hard rsync failure in a global
# migration removes the partial target but keeps its marker if removal fails.
convert_rsync_plain_tree() {
    local src="${1%/}" dst="${2%/}" marker="${3:-}" force_direct="${4:-0}"
    if ! "${AICLI_RSYNC:-rsync}" -aHX --delete "$src/" "$dst/"; then
        if [ "$force_direct" = "1" ]; then
            convert_cleanup_failed_copy "$dst" "$marker" || true
        fi
        return 1
    fi
    return 0
}

# ----------------------------------------------------------------------------
# BOOT_DISK_SPACE.md R3: convert ONE layered agent to plain folders in the
# versioned layout the new plain installs use:
#   <persist>/passthrough/agents/.versions/<id>/<gen>   the plain version folder
#   <persist>/passthrough/agents/<id>  ->  .versions/<id>/<gen>   the stable link
# These helpers work on plain folders only (no mounts), so the unit tests drive
# them in a temp persist folder. op_graduate uses them for an agent.
# ----------------------------------------------------------------------------

# convert_fs_ratio <path> -> the compression ratio of the file system that holds
# <path>, times 100, as a whole number (181 = 1.81x). ZFS gives its compressratio;
# every other file system, or any doubt, gives 100 (no compression). Never below 100.
convert_fs_ratio() {
    local src fst r
    fst="$(findmnt -no FSTYPE -T "$1" 2>/dev/null | head -1)"
    if [ "$fst" = "zfs" ] && command -v zfs >/dev/null 2>&1; then
        src="$(findmnt -no SOURCE -T "$1" 2>/dev/null | head -1)"
        r="$(zfs get -H -p -o value compressratio "$src" 2>/dev/null | tr -d 'x')"
        case "$r" in
            [0-9]*.[0-9]*|[0-9]*) awk -v r="$r" 'BEGIN { v = int(r * 100 + 0.5); if (v < 100) v = 100; print v }'; return 0 ;;
        esac
    fi
    printf '100'
}

# agent_convert_gen_name -> a new version folder name, "direct-<UTC time>-<pid>"
# (the name the plain installs give a version; the clean-up reads its time stamp).
agent_convert_gen_name() {
    printf 'direct-%s-%s' "$(date -u +%Y%m%dT%H%M%SZ)" "$$"
}

# pt_dir_first_entry <dir> — #577. 0 (and prints the first name) when the plain
# folder <dir> holds anything that is not plugin-owned housekeeping; 1 when it is
# absent, empty, or holds only that housekeeping. Housekeeping is the folder
# ".aicli" that holds nothing except zero-byte files named ".*_done" (the plugin
# writes such a marker through the home mount, for example
# ".autolaunch_agent_migration_done"). Any other entry, and any marker that is
# not zero bytes, counts as the person's data.
pt_dir_first_entry() {
    local dir="${1%/}" e name inner
    [ -d "$dir" ] || return 1
    # R-095: a find that FAILS (unreadable folder, I/O error) is not an empty
    # folder. Treat a folder that cannot be listed as occupied: the caller then
    # refuses the conversion instead of copying over data it could not see.
    if ! find "$dir" -mindepth 1 -maxdepth 1 -print -quit >/dev/null 2>&1; then
        printf '%s' "(cannot list the folder)"; return 0
    fi
    while IFS= read -r -d '' e; do
        name="${e##*/}"
        if [ "$name" = ".aicli" ] && [ -d "$e" ] && [ ! -L "$e" ]; then
            # Anything below .aicli that is not a direct zero-byte marker is data.
            if ! inner="$(find "$e" -mindepth 2 -print -quit 2>/dev/null)"; then
                printf '%s' ".aicli (cannot list the folder)"; return 0
            fi
            if [ -z "$inner" ]; then
                if ! inner="$(find "$e" -mindepth 1 -maxdepth 1 ! \( -type f -size 0 -name '.*_done' \) -print -quit 2>/dev/null)"; then
                    printf '%s' ".aicli (cannot list the folder)"; return 0
                fi
            fi
            [ -n "$inner" ] || continue
            printf '%s' "${inner#"$dir"/}"; return 0
        fi
        printf '%s' "$name"; return 0
    done < <(find "$dir" -mindepth 1 -maxdepth 1 -print0 2>/dev/null | sort -z)
    return 1
}

# graduate_legacy_target_preflight <plain_dir> <staging_marker> <intent_file>
# Return 1 and print the first entry when an unstaged target already has data.
# Check before bake/consolidate so a refusal cannot mutate the existing layers.
graduate_legacy_target_preflight() {
    local target="${1:-}" staging="${2:-}" intent="${3:-}" first
    if [ -f "$staging" ] || [ -f "$intent" ]; then return 0; fi
    if first="$(pt_dir_first_entry "$target")"; then
        printf '%s\n' "$first"
        return 1
    fi
    return 0
}

# write_graduate_refusal <type> <id> <why> [path] [first] — #577. Records WHY a
# graduate was refused, next to the defer-reason marker, so the Activity tray can
# say it in plain words. Three lines: the reason code, the folder, the first entry.
write_graduate_refusal() {
    local type="${1:-}" id="${2:-}" why="${3:-}" path="${4:-}" first="${5:-}"
    [ -n "$type" ] && [ -n "$id" ] || return 0
    local safe="${id//[^a-zA-Z0-9_-]/_}"
    printf '%s\n%s\n%s\n' "$why" "$path" "$first" \
        > "${MOUNT_ROOT}/.graduate_refusal_${type}_${safe}" 2>/dev/null || true
}

# Clear and read only the reason markers written by one backend-migration call.
backend_migration_clear_reasons() {
    local type="${1:-}" id="${2:-}" root="${3:-${MOUNT_ROOT}}"
    local safe="${id//[^a-zA-Z0-9_-]/_}"
    [ -n "$type" ] && [ -n "$id" ] || return 0
    rm -f "$root/.convert_reason_${type}_${safe}" \
        "$root/.graduate_refusal_${type}_${safe}" \
        "$root/.bake_defer_reason_${type}_${safe}" 2>/dev/null || true
}

# Return the plain reason from the latest backend migration, for any exit code.
backend_migration_failure_reason() {
    local type="${1:-}" id="${2:-}" root="${3:-${MOUNT_ROOT}}" exit="${4:-0}"
    local safe convert refusal defer
    safe="${id//[^a-zA-Z0-9_-]/_}"
    convert="$root/.convert_reason_${type}_${safe}"
    refusal="$root/.graduate_refusal_${type}_${safe}"
    defer="$root/.bake_defer_reason_${type}_${safe}"
    local why path first
    if [ -s "$convert" ]; then
        head -c 1024 "$convert" 2>/dev/null | tr '\r\n' ' ' | tr -d '\000-\010\013\014\016-\037\177' | sed 's/[[:space:]]*$//'
    elif [ -s "$refusal" ]; then
        why="$(sed -n '1p' "$refusal" 2>/dev/null)"
        path="$(sed -n '2p' "$refusal" 2>/dev/null)"
        first="$(sed -n '3p' "$refusal" 2>/dev/null)"
        printf '%s%s%s' "$why" "${path:+ at $path}" "${first:+ (first item: $first)}" | head -c 1024
    elif [ -s "$defer" ]; then
        head -c 1024 "$defer" 2>/dev/null | tr '\r\n' ' ' | tr -d '\000-\010\013\014\016-\037\177' | sed 's/[[:space:]]*$//'
    else
        case "$exit" in
            0) ;;
            2) printf '%s' 'backend_migration_deferred' ;;
            3) printf '%s' 'guard_reject' ;;
            4) printf '%s' 'precondition_failed' ;;
            64) printf '%s' 'usage_error' ;;
            *) printf '%s' 'backend_migration_failed' ;;
        esac
    fi
}

# agent_convert_layout_paths <persist> <id> — sets AGC_STABLE (the stable link)
# and AGC_VERSIONS (the folder that holds every plain version of the agent).
agent_convert_layout_paths() {
    AGC_STABLE="${1%/}/passthrough/agents/$2"
    AGC_VERSIONS="${1%/}/passthrough/agents/.versions/$2"
}

# agent_convert_occupied <persist> <id> — 0 (and a reason) when the agent already
# has plain-folder content that a conversion must not overwrite: a stable link or
# folder with files in it, or any version folder. A conversion that left its own
# staging marker is not "occupied": the caller checks the marker first.
agent_convert_occupied() {
    agent_convert_layout_paths "$1" "$2"
    if [ -L "$AGC_STABLE" ]; then printf 'a stable link exists'; return 0; fi
    if [ -d "$AGC_STABLE" ] && [ -n "$(find "$AGC_STABLE" -mindepth 1 -print -quit 2>/dev/null)" ]; then
        printf 'the plain folder has files'; return 0
    fi
    if [ -d "$AGC_VERSIONS" ] && [ -n "$(find "$AGC_VERSIONS" -mindepth 1 -maxdepth 1 -print -quit 2>/dev/null)" ]; then
        printf 'a plain version folder exists'; return 0
    fi
    return 1
}

# agent_convert_link_layout <persist> <id> <gen> — point the stable name at the
# version folder <gen> (it must exist). An empty folder at the stable name is
# replaced; a folder with files is refused (rc 1). The link is switched with one
# atomic rename.
agent_convert_link_layout() {
    local persist="$1" id="$2" gen="$3" tmp
    agent_convert_layout_paths "$persist" "$id"
    [ -d "$AGC_VERSIONS/$gen" ] || return 1
    mkdir -p "$(dirname "$AGC_STABLE")" || return 1
    if [ -d "$AGC_STABLE" ] && [ ! -L "$AGC_STABLE" ]; then
        rmdir "$AGC_STABLE" 2>/dev/null || return 1
    fi
    tmp="${AGC_STABLE}.next.$$"
    rm -f "$tmp" 2>/dev/null || true
    ln -s ".versions/$id/$gen" "$tmp" || return 1
    mv -Tf "$tmp" "$AGC_STABLE" || { rm -f "$tmp"; return 1; }
}

# agent_convert_unlink_layout <persist> <id> <gen> — undo agent_convert_link_layout
# and drop the version folder <gen> (rollback). Only a link that names <gen> is
# removed; anything else stays.
agent_convert_unlink_layout() {
    local persist="$1" id="$2" gen="$3"
    agent_convert_layout_paths "$persist" "$id"
    if [ -L "$AGC_STABLE" ] && [ "$(readlink "$AGC_STABLE" 2>/dev/null)" = ".versions/$id/$gen" ]; then
        rm -f "$AGC_STABLE"
    fi
    case "$gen" in ''|.*|*/*) return 0 ;; esac
    rm -rf "${AGC_VERSIONS:?}/${gen:?}" 2>/dev/null || true
    rmdir "$AGC_VERSIONS" 2>/dev/null || true
    return 0
}

# ----------------------------------------------------------------------------
# WP #935: SQLite live-backup helpers + selective UPPER cleanup.
# See docs/specs/CONSOLIDATE_LIVE_BACKUP.md for the design.
# ----------------------------------------------------------------------------

# detect_sqlite_dbs <root>
# Echoes one absolute path per line for every SQLite-format-3 file found under
# $root. M1 fix (v2026.05.18.08): magic-byte sniffs EVERY regular file rather
# than only those matching *.db/*.sqlite/*.sqlite3 — third-party agents may use
# non-standard extensions (.db3, .s3db, no extension). The sniff cost is one
# 16-byte read per file; UPPER is typically <100K files on tmpfs, so well under
# a second. We still skip files >2GB (SQLite header is always within the first
# 16 bytes and large non-DB files like archives would be wasteful to sniff).
# WAL/SHM siblings (*.db-wal, *.db-shm) intentionally NOT included — they have
# their own magic bytes ("ZP" for WAL, internal for SHM). The pseudo-file merge writes the
# -wal/-shm exclusions from each
# parent .db automatically.
detect_sqlite_dbs() {
    local root="$1"
    [ -d "$root" ] || return 0
    # R-024 (#602): always return 0. find exits 1 when a file vanishes during
    # the walk (an agent removes a temp file in a live upper). With pipefail that
    # status ended the whole bake under set -e, with the marker already touched
    # and no message. The databases found before the file vanished are listed;
    # a file that is gone has nothing left to bake.
    find "$root" -type f -size -2147483648c 2>/dev/null \
        | while IFS= read -r f; do
            if head -c 16 "$f" 2>/dev/null | grep -q "SQLite format 3"; then
                printf '%s\n' "$f"
            fi
        done || true
    return 0
}

# sqlite_db_needs_stage <root> <db> — 0 when the bake must stage a consistent
# copy of <db>, 1 when the file in the writable layer is already consistent.
# #388 (2026-10-02): staging every database copied up to 2.5 GB and failed
# the save on a full disk. A database needs a copy only when:
#   - a process holds it open (it may be in the middle of a write), or
#   - its -wal or -journal file has content (the merge tree drops those names,
#     so committed pages in them would be lost), or
#   - fuser is missing (the open check cannot be made: stage to be safe).
# AICLI_SQLITE_READ_ROOT (the mounted view) is checked too: the agents open
# their files through the view.
sqlite_db_needs_stage() {
    local root="${1%/}" db="$2" rel view s
    for s in "$db-wal" "$db-journal"; do
        [ -f "$s" ] && [ -s "$s" ] && return 0
    done
    command -v fuser >/dev/null 2>&1 || return 0
    fuser -s "$db" 2>/dev/null && return 0
    rel="${db#$root/}"
    view="${AICLI_SQLITE_READ_ROOT:-}"
    if [ -n "$view" ] && [ "$rel" != "$db" ] && [ -f "${view%/}/$rel" ]; then
        fuser -s "${view%/}/$rel" 2>/dev/null && return 0
    fi
    return 1
}

# sqlite_dbs_needing_stage <root> <db-paths...> — print, one per line, the
# databases that need a staged copy (see sqlite_db_needs_stage). The caller
# counts, space-checks and stages ONLY these. The rest stay as the hardlinks
# in the merge tree.
sqlite_dbs_needing_stage() {
    local root="$1"; shift
    local db
    for db in "$@"; do
        [ -f "$db" ] || continue
        sqlite_db_needs_stage "$root" "$db" && printf '%s\n' "$db"
    done
    return 0
}

# sqlite_backup_all <root> <staging> <db-paths...>
# For each db path, runs `sqlite3 X ".backup STAGING/relative/X"`. Online Backup
# API works on a live DB without preventing concurrent writers. Returns:
#   0 — all DBs backed up successfully
#   2 — at least one backup failed (locked / disk full / timeout); caller should defer
#
# #374 (2026-09-30): WHICH name sqlite3 opens (_sqlite_backup_source):
#   - AICLI_SQLITE_READ_ROOT set (the caller's mounted view of the same upper)
#     and the file is there: the view path. The agents open their databases
#     through the view, so the backup takes the same locks and sees the same
#     -wal/-shm. op_bake sets it for a mounted home.
#   - otherwise, when a sidecar (-wal/-shm/-journal) beside the file in the
#     upper is an overlay WHITEOUT (a character device 0,0: the sidecar was
#     deleted in the view) and no real -wal with data is there: an immutable
#     read (file:<path>?immutable=1). sqlite3 opens no sidecar and writes
#     nothing. Before #374 sqlite3 opened the upper path, met the whiteout and
#     failed with "unable to open database file" on EVERY try: on .4 three
#     Codex databases in the root home made every save of that home fail.
#   - otherwise the path as given.
# On a failure it sets SQLITE_BACKUP_FAILED_DB and SQLITE_BACKUP_ERROR (the
# sqlite3 message), so the caller can log which database failed and why.
sqlite_backup_all() {
    local root="$1"; shift
    local staging="$1"; shift
    SQLITE_BACKUP_FAILED_DB=""; SQLITE_BACKUP_ERROR=""
    if ! command -v sqlite3 >/dev/null 2>&1; then
        echo "[sqlite_backup_all] WARN: sqlite3 not on PATH; cannot back up SQLite DBs" >&2
        SQLITE_BACKUP_ERROR="sqlite3 not on PATH"
        return 2
    fi
    mkdir -p "$staging" 2>/dev/null || return 1
    local db rel dest src err
    for db in "$@"; do
        [ -f "$db" ] || continue
        rel="${db#$root/}"
        dest="$staging/$rel"
        # #374: a folder that cannot be made is a hard error (return 1). As a
        # bare command it stopped the caller under set -e with no cleanup.
        mkdir -p "$(dirname "$dest")" 2>/dev/null || return 1
        src="$(_sqlite_backup_source "$root" "$db")"
        # 30 s timeout — if a writer holds an exclusive lock that long, defer.
        # Forgejo #306: each dot-command is its OWN argument. sqlite3 3.53
        # (Unraid 7.3.2) reads one argument as ONE command, so ".timeout N"
        # plus a newline plus ".backup" ran only .timeout and exited 0 with
        # no backup written.
        rm -f "$dest" 2>/dev/null
        if ! err="$(timeout 30 sqlite3 "$src" ".timeout 30000" ".backup '$dest'" 2>&1 >/dev/null)"; then
            SQLITE_BACKUP_FAILED_DB="$rel"
            SQLITE_BACKUP_ERROR="$(printf '%s' "${err:-timeout or no message}" | tr '\n"\\' '   ' | head -c 200)"
            echo "[sqlite_backup_all] backup failed: $db (locked / disk full / timeout): $SQLITE_BACKUP_ERROR" >&2
            return 2
        fi
        # Exit 0 is not proof. Check that the backup file is there and holds
        # a database header; defer otherwise, never bake without it.
        if [ ! -s "$dest" ] || ! head -c 16 "$dest" 2>/dev/null | grep -qa "SQLite format 3"; then
            SQLITE_BACKUP_FAILED_DB="$rel"; SQLITE_BACKUP_ERROR="backup not written"
            echo "[sqlite_backup_all] backup not written: $db -> $dest" >&2
            return 2
        fi
    done
    return 0
}

# _sqlite_sidecar_whiteout <db> — true when a -wal, -shm or -journal beside
# <db> is a character device (an overlay whiteout in an upper directory).
_sqlite_sidecar_whiteout() {
    local s
    for s in "$1-wal" "$1-shm" "$1-journal"; do
        [ -c "$s" ] && return 0
    done
    return 1
}

# _sqlite_backup_source <root> <db> — the name sqlite3 opens (see above).
_sqlite_backup_source() {
    local root="${1%/}" db="$2" rel view p
    rel="${db#$root/}"
    view="${AICLI_SQLITE_READ_ROOT:-}"
    if [ -n "$view" ] && [ "$rel" != "$db" ] && [ -f "${view%/}/$rel" ]; then
        printf '%s\n' "${view%/}/$rel"
        return 0
    fi
    # A real -wal with data holds committed pages: an immutable read would
    # miss them. Then open the path as given (a failure defers the bake).
    if _sqlite_sidecar_whiteout "$db" && ! { [ -f "$db-wal" ] && [ -s "$db-wal" ]; }; then
        p="${db//%/%25}"; p="${p//\?/%3f}"; p="${p//#/%23}"
        printf 'file:%s?immutable=1\n' "$p"
        return 0
    fi
    printf '%s\n' "$db"
}

# selective_upper_cleanup <upper_dir> <marker_file> [confirmed_manifest]
# Wipes files in upper_dir that satisfy ALL of:
#   (a) mtime not newer than the marker (no writes during bake), AND
#   (b) no process holds an open write fd to the file, AND
#   (c) WP #1277 — if a confirmed_manifest is supplied, the file is PROVEN to be
#       in the just-baked layer (its absolute path appears in the manifest).
# Prints a JSON status line to stdout for the caller to inline into a
# lifecycle event. Best-effort — never fails the caller.
#
# WP #1277 (bake-confirmed reclaim — THE generic data-loss fix): the optional
# third argument is a file listing the absolute upper paths the bake actually
# captured (atomic_write_layer emits the baked file list during its verify RO-
# mount; op_bake maps those relative paths onto UPPER_DIR and passes the result
# here). When supplied, the wipe set is intersected with it, so a CLOSED file
# (no open write fd, mtime ≤ marker) that the bake FAILED to capture — stale
# lowerdir, a busy-cooldown-skipped bake, or a silent capture failure — is never
# reclaimed. It lingers harmlessly in zram until a later bake captures it. This
# protects every agent's durable store generically, without depending on the
# per-agent chat-store allowlist below (which stays as belt-and-braces). When
# the argument is omitted (legacy callers / agent bakes that don't thread it),
# behaviour is unchanged: wipe set = candidates − excludes.
selective_upper_cleanup() {
    local upper="$1"
    local marker="$2"
    local confirmed="${3:-}"
    if [ ! -d "$upper" ] || [ ! -f "$marker" ]; then
        echo '{"wiped_bytes":0,"wiped_count":0,"residual_bytes":0,"residual_files":0}'
        return 0
    fi

    local tmpdir
    tmpdir=$(mktemp -d 2>/dev/null) || tmpdir="/tmp/.suc-$$"
    mkdir -p "$tmpdir" 2>/dev/null

    # (a) Candidate set: files older-or-equal mtime to marker.
    find "$upper" -type f ! -newer "$marker" 2>/dev/null | sort -u > "$tmpdir/candidates"

    # (b1) SQLite-aware exclusion (C1 fix, v2026.05.18.08): SQLite WAL-mode
    # readers hold the .db open as O_RDONLY + mmap. Our /proc/*/fdinfo flags
    # check only catches write-mode fds, so a read-only mmap'd .db with old
    # mtime would otherwise be admitted to the wipe set. If sqlite_backup_all
    # deferred this cycle OR the append failed silently, the bake doesn't
    # contain the .db — wiping it would be permanent loss. Add every
    # detected SQLite .db (plus its -wal and -shm siblings) to excludes
    # unconditionally. This is defence in depth: the canonical preservation
    # path is the three-pass bake (detect → backup → append), but if anything
    # in that chain breaks, this stops the wipe.
    : > "$tmpdir/excludes"
    local _sqlite_db
    while IFS= read -r _sqlite_db; do
        [ -n "$_sqlite_db" ] || continue
        printf '%s\n' "$_sqlite_db" >> "$tmpdir/excludes"
        printf '%s\n' "${_sqlite_db}-wal" >> "$tmpdir/excludes"
        printf '%s\n' "${_sqlite_db}-shm" >> "$tmpdir/excludes"
        printf '%s\n' "${_sqlite_db}-journal" >> "$tmpdir/excludes"
    done < <(detect_sqlite_dbs "$upper" 2>/dev/null)

    # (b1.6) Chat/session-store defence-in-depth (DATA-LOSS guard).
    # Agent conversation history (Claude .jsonl transcripts, Antigravity .pb
    # conversations + index, gemini chat logs, factory/codex/pi sessions, kilo/
    # opencode prompt history) is durable USER state — the same class as SQLite
    # above and the .gemini/tmp chats WP #931 carved out of the prune. Once an
    # agent closes the file it has no open write fd, and with mtime <= marker it
    # would otherwise be admitted to the wipe set. If the just-run bake/consolidate
    # failed to durably capture it first (stale lowerdir, or a busy-cooldown
    # skipped/deferred bake), reclaiming it is PERMANENT loss — the bug that
    # destroyed a user's Claude + Antigravity conversations across an upgrade.
    # Protect these paths unconditionally; a never-reclaimed conversation merely
    # lingers in zram until a later bake captures it (KB-sized; negligible).
    # NOTE: when adding a new agent, add its conversation/session store here.
    # #565: with a confirmed bake manifest, a chat file that is in the manifest
    # is PROVEN captured (its mtime is not newer than the marker, so it did not
    # change during the bake, and the bake wrote it into the new layer). It no
    # longer needs the RAM copy, and keeping it blocks a move of the writable
    # layer to disk for ever. A chat file that is NOT in the manifest, or that
    # is newer than the marker, stays protected here AND by the intersection (c).
    # Without a manifest (legacy callers) every chat file stays protected.
    find "$upper" -type f \( \
        -path '*/.claude/projects/*' -o \
        -path '*/.claude/sessions/*' -o \
        -path '*/.claude/history.jsonl' -o \
        -path '*/.gemini/antigravity-cli/conversations/*' -o \
        -path '*/.gemini/antigravity-cli/cache/last_conversations.json' -o \
        -path '*/.gemini/tmp/*/chats/*' -o \
        -path '*/.gemini/projects.json' -o \
        -path '*/.gemini/config/projects/*' -o \
        -path '*/.factory/sessions/*' -o \
        -path '*/.codex/sessions/*' -o \
        -path '*/.pi/agent/sessions/*' -o \
        -path '*/.local/state/*/prompt-history.jsonl' \
        \) 2>/dev/null | sort -u > "$tmpdir/chat"
    if [ -n "$confirmed" ] && [ -s "$confirmed" ]; then
        sort -u "$confirmed" > "$tmpdir/chat.confirmed" 2>/dev/null || : > "$tmpdir/chat.confirmed"
        comm -23 "$tmpdir/chat" "$tmpdir/chat.confirmed" >> "$tmpdir/excludes"
    else
        cat "$tmpdir/chat" >> "$tmpdir/excludes"
    fi

    # (b2) Open-fd exclusion: files with an open write fd anywhere in /proc.
    # Walk /proc/*/fd, resolve each symlink, check fdinfo flags for write access.
    # flags is an octal string ending in 1 (O_WRONLY) or 2 (O_RDWR) means write.
    local fd_dir fd target pid_fdinfo flags last_char
    for fd_dir in /proc/[0-9]*/fd; do
        [ -d "$fd_dir" ] || continue
        for fd in "$fd_dir"/*; do
            [ -L "$fd" ] || continue
            target=$(readlink "$fd" 2>/dev/null) || continue
            case "$target" in
                "$upper"/*) ;;
                *) continue ;;
            esac
            pid_fdinfo="${fd_dir%/fd}/fdinfo/$(basename "$fd")"
            [ -f "$pid_fdinfo" ] || continue
            flags=$(awk '/^flags:/ {print $2}' "$pid_fdinfo" 2>/dev/null)
            # Octal flag's last digit: 0=O_RDONLY, 1=O_WRONLY, 2=O_RDWR, 3=O_RDWR|O_NONBLOCK, etc.
            last_char="${flags: -1}"
            case "$last_char" in
                1|2|3) printf '%s\n' "$target" >> "$tmpdir/excludes" ;;
            esac
        done
    done 2>/dev/null
    sort -u "$tmpdir/excludes" -o "$tmpdir/excludes" 2>/dev/null

    # Wipe set = candidates - excludes
    comm -23 "$tmpdir/candidates" "$tmpdir/excludes" > "$tmpdir/wipe" 2>/dev/null

    # (c) WP #1277 bake-confirmed intersection. When the caller supplies the
    # confirmed-baked manifest, restrict the wipe set to files PROVEN present in
    # the just-written layer: wipe = (candidates − excludes) ∩ confirmed. Both
    # inputs must be sorted for comm; `wipe` already is (comm -23 preserves order
    # over sorted candidates), so we only sort the manifest. An EMPTY manifest
    # (a bake that captured zero files) authorises NO wipe — absence of proof is
    # not proof of capture.
    if [ -n "$confirmed" ]; then
        sort -u "$confirmed" > "$tmpdir/confirmed.sorted" 2>/dev/null || : > "$tmpdir/confirmed.sorted"
        comm -12 "$tmpdir/wipe" "$tmpdir/confirmed.sorted" > "$tmpdir/wipe.confirmed" 2>/dev/null
        mv -f "$tmpdir/wipe.confirmed" "$tmpdir/wipe" 2>/dev/null
    fi

    local wiped_bytes=0 wiped_count=0 bytes
    while IFS= read -r f; do
        [ -n "$f" ] && [ -f "$f" ] || continue
        bytes=$(stat -c '%s' "$f" 2>/dev/null || echo 0)
        if rm -f "$f" 2>/dev/null; then
            wiped_bytes=$((wiped_bytes + bytes))
            wiped_count=$((wiped_count + 1))
        fi
    done < "$tmpdir/wipe"

    # Strip opaque xattr from newly-empty directories rather than deleting them.
    # Deleting an empty directory from the upper (even with -mindepth 1) causes
    # subsequent overlayfs copy-up from the squashfs lower to fail with ENOENT —
    # the same ENOENT seen in WP #1224 when $upper itself was deleted, now one
    # level down. By stripping trusted.overlay.opaque the directory becomes a
    # transparent scaffold: lower-layer content stays visible through it, and
    # new writes land directly in the upper without needing copy-up.
    find "$upper" -mindepth 1 -type d -empty 2>/dev/null | while IFS= read -r _d; do
        setfattr -x trusted.overlay.opaque "$_d" 2>/dev/null || true
        setfattr -x trusted.overlay.redirect "$_d" 2>/dev/null || true
    done

    local residual_bytes residual_files
    residual_bytes=$(du -sb "$upper" 2>/dev/null | awk '{print $1}')
    residual_bytes="${residual_bytes:-0}"
    residual_files=$(find "$upper" -type f 2>/dev/null | wc -l | tr -d ' ')
    residual_files="${residual_files:-0}"

    rm -rf "$tmpdir" 2>/dev/null

    printf '{"wiped_bytes":%d,"wiped_count":%d,"residual_bytes":%s,"residual_files":%s}\n' \
        "$wiped_bytes" "$wiped_count" "$residual_bytes" "$residual_files"
    return 0
}

# _pseudofile_merge_args <base_args> <exclude_file> <pseudo_file>
# #491: mksquashfs reads every word after "-e" as a path to exclude. A home
# consolidate puts "-e .<name>_<N>" (orphan folders) at the end of the args, so
# a trailing "-ef X -pf Y" became four exclude names: mksquashfs exited 0 and
# packed the LIVE databases instead of their backups. Put -ef/-pf BEFORE a
# trailing "-e ..." list (the rule _batch_mksquashfs_args uses for -processors).
_pseudofile_merge_args() {
    local base="${1:-}" ef="${2:-}" pf="${3:-}" head
    case " $base " in
        *" -e "*)
            head="${base%% -e *}"
            printf '%s -ef %s -pf %s%s' "$head" "$ef" "$pf" "${base#"$head"}"
            ;;
        *) printf '%s -ef %s -pf %s' "$base" "$ef" "$pf" ;;
    esac
}

# _secret_guard_json <ok|skipped|files> <json> — read one result of secret-guard.php.
# It uses PHP, not jq: the plugin does not assume jq exists (the secret guard needs
# PHP anyway). Before this, a host or container without jq failed every home save
# while the secret guard was on (#1017).
#   ok      → 0 when .ok is true
#   skipped → 0 when .skipped is true
#   files   → 0 when .ok is true and .files is a list of strings; prints one per line
_secret_guard_json() {
    command php -r '
$j = json_decode((string)$argv[2], true);
if (!is_array($j)) exit(1);
if ($argv[1] === "ok") exit(($j["ok"] ?? null) === true ? 0 : 1);
if ($argv[1] === "skipped") exit(($j["skipped"] ?? null) === true ? 0 : 1);
if ($argv[1] !== "files") exit(2);
if (($j["ok"] ?? null) !== true || !is_array($j["files"] ?? null)) exit(1);
$out = "";
foreach ($j["files"] as $f) {
    if (!is_string($f) || strpbrk($f, "\r\n") !== false) exit(1);
    $out .= $f . "\n";
}
echo $out;
exit(0);' -- "$1" "$2"
}

# bake_via_pseudofile_merge <type> <id> <persist_path> <lower_dir> <sqlite_stage> <kind> <db-paths...>
#
# Bakes a SquashFS layer from <lower_dir>, replacing each detected SQLite DB
# with its consistent Online Backup snapshot from <sqlite_stage>. Stdout is the
# final basename on success; stderr carries progress and diagnostics.
#
# WP #236/#1078: mksquashfs pseudo-files provide the backup at the canonical
# path while an exclude file removes the live DB and its WAL/SHM/journal
# siblings from the source scan. This is deliberately a NO-MOUNT merge. The
# previous overlay-merge helper mounted a second overlay with the live home as
# its lowerdir; a lazy detach could keep that home overlay's superblock pinned
# and poison a later remount (GH #9). `atomic_write_layer` still performs the
# single atomic write and read-only verification.
bake_via_pseudofile_merge() {
    local type="${1:-}"; shift
    local id="${1:-}"; shift
    local persist_path="${1:-}"; shift
    local lower_dir="${1:-}"; shift
    local sqlite_stage="${1:-}"; shift
    local kind="${1:-delta}"; shift

    if [ -z "$type" ] || [ -z "$id" ] || [ -z "$persist_path" ] || [ -z "$lower_dir" ] || [ -z "$sqlite_stage" ]; then
        echo "[bake_via_pseudofile_merge] ERROR: missing required arguments" >&2
        return 1
    fi
    if [ ! -d "$lower_dir" ] || [ ! -d "$sqlite_stage" ]; then
        echo "[bake_via_pseudofile_merge] ERROR: lower_dir or sqlite_stage missing" >&2
        return 1
    fi
    if [ "$type" = "home" ] && [ "${AICLI_SECRET_GUARD_SNAPSHOT:-0}" = "1" ]; then
        export AICLI_SECRET_GUARD_STARTED_AT="${AICLI_SECRET_GUARD_STARTED_AT:-$(date +%s)}"
    fi

    # These files are consumed by mksquashfs through -ef/-pf. Keep them beside
    # neither the live source nor the persistent layer directory, and remove
    # them on every exit path. The pseudo-file parser accepts quoted names, so
    # paths containing spaces remain lossless; exclude-file entries are one
    # complete path per line and likewise preserve spaces.
    local merge_root="${MOUNT_ROOT}/.bake_pseudofile_${type}_${id}_$$"
    local exclude_file="$merge_root/excludes"
    local pseudo_file="$merge_root/pseudo"
    rm -rf "$merge_root" 2>/dev/null
    mkdir -p "$merge_root" 2>/dev/null || {
        echo "[bake_via_pseudofile_merge] ERROR: cannot create merge metadata under $merge_root" >&2
        return 1
    }
    : > "$exclude_file"
    : > "$pseudo_file"

    # Quote a pseudo-file field for mksquashfs without allowing a path to
    # terminate the quoted field. Newlines are not valid in these internal
    # paths; reject them rather than generating an ambiguous definition.
    _pseudo_quote() {
        case "$1" in
            *$'\n'*|*$'\r'*) return 1 ;;
        esac
        printf '"%s"' "$(printf '%s' "$1" | sed 's/[\\\"]/[\\&]/g')"
    }

    local db rel staged mode uid gid quoted_rel quoted_stage
    for db in "$@"; do
        [ -n "$db" ] || continue
        case "$db" in
            "$lower_dir"/*) ;;
            *)
                echo "[bake_via_pseudofile_merge] ERROR: database path is outside lower_dir: $db" >&2
                rm -rf "$merge_root" 2>/dev/null
                return 1
                ;;
        esac
        rel="${db#$lower_dir/}"
        case "$rel" in
            ''|/*|.|..|../*|*/../*|*/..)
                echo "[bake_via_pseudofile_merge] ERROR: unsafe database relative path: $rel" >&2
                rm -rf "$merge_root" 2>/dev/null
                return 1
                ;;
        esac
        staged="$sqlite_stage/$rel"
        if [ ! -f "$staged" ]; then
            # A missing backup is not a safe reason to bake the live DB. Fail
            # closed so the caller preserves the current layers and retries.
            echo "[bake_via_pseudofile_merge] ERROR: SQLite backup missing: $staged" >&2
            rm -rf "$merge_root" 2>/dev/null
            return 1
        fi
        if [ "$type" = "home" ] && [ "${AICLI_SECRET_GUARD_SNAPSHOT:-0}" = "1" ]; then
            local sqlite_guard_json
            if ! sqlite_guard_json=$(php "${AICLI_SECRET_GUARD_CLI:-${_SO_DIR:-}/secret-guard.php}" scrub-sqlite "$staged" "$id" "$rel" 2>/dev/null) \
                || ! _secret_guard_json ok "$sqlite_guard_json"; then
                echo "[bake_via_pseudofile_merge] ERROR: secret guard could not redact a staged SQLite database" >&2
                rm -rf "$merge_root" 2>/dev/null
                return 1
            fi
            if _secret_guard_json skipped "$sqlite_guard_json"; then
                echo "[bake_via_pseudofile_merge] ERROR: secret guard did not check the detached SQLite copy" >&2
                rm -rf "$merge_root" 2>/dev/null
                return 1
            fi
        fi
        read -r mode uid gid < <(stat -c '%a %u %g' "$staged" 2>/dev/null) || {
            echo "[bake_via_pseudofile_merge] ERROR: cannot stat SQLite backup: $staged" >&2
            rm -rf "$merge_root" 2>/dev/null
            return 1
        }
        _pseudo_quote "$rel" >/dev/null || {
            echo "[bake_via_pseudofile_merge] ERROR: SQLite path contains a newline: $db" >&2
            rm -rf "$merge_root" 2>/dev/null
            return 1
        }
        quoted_rel="$(_pseudo_quote "$rel")"
        quoted_stage="$(_pseudo_quote "$staged")"
        printf '%s\n' "$rel" "${rel}-wal" "${rel}-shm" "${rel}-journal" >> "$exclude_file"
        printf '%s f %s %s %s cat %s\n' "$quoted_rel" "$mode" "$uid" "$gid" "$quoted_stage" >> "$pseudo_file"
    done

    if [ "$type" = "home" ] && [ "${AICLI_SECRET_GUARD_SNAPSHOT:-0}" = "1" ]; then
        local redacted_stage="$merge_root/redacted" redacted_json redacted_files redacted_rel redacted_file original mode uid gid quoted_rel quoted_stage
        mkdir -p "$redacted_stage" || { rm -rf "$merge_root" 2>/dev/null; return 1; }
        if ! redacted_json=$(php "${AICLI_SECRET_GUARD_CLI:-${_SO_DIR:-}/secret-guard.php}" stage-text "$lower_dir" "$redacted_stage" "$id" 2>/dev/null); then
            echo "[bake_via_pseudofile_merge] ERROR: secret guard could not stage redacted files" >&2
            rm -rf "$merge_root" 2>/dev/null
            return 1
        fi
        if ! redacted_files=$(_secret_guard_json files "$redacted_json"); then
            echo "[bake_via_pseudofile_merge] ERROR: secret guard returned an invalid text staging result" >&2
            rm -rf "$merge_root" 2>/dev/null
            return 1
        fi
        while IFS= read -r redacted_rel; do
            [ -n "$redacted_rel" ] || continue
            case "$redacted_rel" in /*|../*|*/../*|*/..|*$'\n'*|*$'\r'*)
                echo "[bake_via_pseudofile_merge] ERROR: secret guard returned an unsafe path" >&2
                rm -rf "$merge_root" 2>/dev/null
                return 1
                ;;
            esac
            redacted_file="$redacted_stage/$redacted_rel"
            original="$lower_dir/$redacted_rel"
            [ -f "$redacted_file" ] && [ -f "$original" ] || { rm -rf "$merge_root" 2>/dev/null; return 1; }
            read -r mode uid gid < <(stat -c '%a %u %g' "$original" 2>/dev/null) || { rm -rf "$merge_root" 2>/dev/null; return 1; }
            _pseudo_quote "$redacted_rel" >/dev/null || { rm -rf "$merge_root" 2>/dev/null; return 1; }
            quoted_rel="$(_pseudo_quote "$redacted_rel")"
            quoted_stage="$(_pseudo_quote "$redacted_file")"
            printf '%s\n' "$redacted_rel" >> "$exclude_file"
            printf '%s f %s %s %s cat %s\n' "$quoted_rel" "$mode" "$uid" "$gid" "$quoted_stage" >> "$pseudo_file"
        done <<< "$redacted_files"
    fi

    local base_args="${MKSQUASHFS_ARGS:-${_AWL_DEFAULT_ARGS:--comp xz -Xbcj x86 -Xdict-size 100% -b 1M -no-exports -noappend}}"
    local final_args
    final_args="$(_pseudofile_merge_args "$base_args" "$exclude_file" "$pseudo_file")"
    local result=""
    if ! result=$(MKSQUASHFS_ARGS="$final_args" atomic_write_layer "$type" "$id" "$persist_path" "$lower_dir" "$kind"); then
        rm -rf "$merge_root" 2>/dev/null
        echo "[bake_via_pseudofile_merge] ERROR: atomic_write_layer failed" >&2
        return 1
    fi

    if [ "$type" = "home" ] && [ "${AICLI_SECRET_GUARD_SNAPSHOT:-0}" = "1" ]; then
        php "${AICLI_SECRET_GUARD_CLI:-${_SO_DIR:-}/secret-guard.php}" save-complete "$id" >/dev/null 2>&1 || true
    fi

    rm -rf "$merge_root" 2>/dev/null
    printf '%s\n' "$result"
    return 0
}

# _umount_real_or_detach_logged <mnt> <what> [tries]
#
# GH #9 root cause (2026-09-17): a lazily detached mount that something still
# holds keeps its superblock alive out of sight. Two consequences the plugin
# actually suffered:
#   * X was previously an overlay whose lowerdir was a LIVE overlay; that
#     consolidate merge was removed by Forgejo #236 because its private lower
#     clone could keep the home superblock alive after a lazy detach.
#   * X is a squashfs loop mount (atomic_write_layer's verify scratch) — the
#     loop stays attached to the layer file for as long as the holder lives, even
#     after a consolidate deletes the file (loop2/loop8 pinned for days).
# #512 (2026-10-14): this helper no longer lazy-detaches at all. It is now
# umount_or_keep: a busy mount stays mounted and is queued for the idle sweep.
# Returns 0 when released, 2 when the mount is still busy (kept).
_umount_real_or_detach_logged() {
    umount_or_keep "$@" && return 0
    return 2
}

# --- #512: no lazy unmount on a layer, an overlay or a scratch mount ---------
#
# A lazy unmount (`umount -l`) returns success while the kernel still holds the
# mount. Its loop device keeps the backing .sqsh open, so a deleted layer keeps
# its space until a reboot; on a small USB flash a consolidate could fill the
# stick and break Unraid's own config writes. The rules:
#   * a real umount only, retried briefly; a busy mount STAYS mounted, visible,
#     and goes on the pending list so the idle sweep releases it later;
#   * a layer file is deleted only when no loop device still reads it; else it
#     is renamed to .pending-delete.<name> (no layer glob matches that) and the
#     idle sweep, or the next boot, deletes it.

# pending_release_list — the RAM list of mounts and files the sweep finishes.
# One line per item: "<mount or ->\t<file or ->". AICLI_PENDING_RELEASE_LIST
# overrides the path in tests.
pending_release_list() { printf '%s' "${AICLI_PENDING_RELEASE_LIST:-${MOUNT_ROOT}/.pending_release}"; }

# _pending_release_add <mnt|-> <file|-> — queue one item, once.
_pending_release_add() {
    local list line; list="$(pending_release_list)"
    line="$(printf '%s\t%s' "${1:--}" "${2:--}")"
    mkdir -p "$(dirname "$list")" 2>/dev/null || true
    # A mount queued alone ("<mnt>\t-") is merged into its file's entry.
    if [ "${1:--}" != "-" ] && [ "${2:--}" != "-" ] && [ -f "$list" ]; then
        awk -F'\t' -v m="$1" '!($1 == m && $2 == "-")' "$list" > "$list.n" 2>/dev/null && mv -f "$list.n" "$list"
    fi
    grep -qxF "$line" "$list" 2>/dev/null || printf '%s\n' "$line" >> "$list"
}

# _pending_release_sweepable <mnt> — 0 for a mount the idle sweep may unmount:
# a layer loop mount, a verify scratch or a conversion scratch. Never an overlay.
_pending_release_sweepable() {
    case "${1:-}" in
        "${AICLI_LAYER_MNT_BASE:-${MOUNT_ROOT}/mnt}"/*) return 0 ;;
        "${AICLI_AWL_SCRATCH_BASE:-${MOUNT_ROOT}/scratch}"/*) return 0 ;;
        "${MOUNT_ROOT}/.graduate_src_"*) return 0 ;;
    esac
    return 1
}

# umount_or_keep <mnt> <what> [tries] — a REAL umount, tried <tries> times
# (default 5, AICLI_UMOUNT_RETRY_S between tries, default 1). Never lazy.
# 0 when the mount is gone (or was never mounted). 1 when it is still busy: the
# mount stays, the holders go to the log, and the mount is queued for the sweep.
umount_or_keep() {
    local mnt="${1:-}" what="${2:-mount}" tries="${3:-5}" i holders _hc_id=""
    [ -n "$mnt" ] || return 0
    mountpoint -q "$mnt" 2>/dev/null || return 0
    case "$tries" in ''|*[!0-9]*|0) tries=1 ;; esac
    # BOOT_DISK_SPACE.md R5: the cache binds of a plain home sit inside the home
    # mount. They go first, or the home unmount fails as busy.
    if declare -f home_cache_id_of_mount >/dev/null 2>&1 && _hc_id="$(home_cache_id_of_mount "$mnt")"; then
        if ! home_cache_release_binds "$_hc_id" "$mnt"; then
            echo "[umount] cache binds of the home at $mnt are busy; the home stays mounted" >&2
            home_cache_reapply "$_hc_id" 2>/dev/null || true
            return 1
        fi
    else
        _hc_id=""
    fi
    for ((i = 1; i <= tries; i++)); do
        if umount "$mnt" 2>/dev/null; then
            [ -z "$_hc_id" ] || home_cache_release_ram "$_hc_id" 2>/dev/null || true
            return 0
        fi
        [ "$i" -lt "$tries" ] && sleep "${AICLI_UMOUNT_RETRY_S:-1}"
    done
    mountpoint -q "$mnt" 2>/dev/null || { [ -z "$_hc_id" ] || home_cache_release_ram "$_hc_id" 2>/dev/null || true; return 0; }
    [ -z "$_hc_id" ] || home_cache_reapply "$_hc_id" 2>/dev/null || true
    holders=""
    if command -v fuser >/dev/null 2>&1; then
        holders="$(fuser -vm "$mnt" 2>&1 | tr '\n' ' ' | tr -s ' ' | sed 's/["\\]/ /g' | cut -c1-600)"
    fi
    echo "[umount] $what at $mnt is busy after $tries tries; kept mounted for the idle sweep (#512). holders: ${holders:-unknown}" >&2
    lifecycle_log "warn" "storage" "umount_busy_kept" \
        "{\"what\":\"$what\",\"mnt\":\"$mnt\",\"tries\":$tries,\"holders\":\"${holders:-unknown}\"}" 2>/dev/null || true
    # Only a layer loop mount or a scratch mount goes on the sweep list. A home
    # or agent overlay is the caller's to retry (it defers): the sweep must
    # never unmount a home the plugin expects to stay mounted.
    if _pending_release_sweepable "$mnt"; then
        _pending_release_add "$mnt" "-"
    fi
    return 1
}

# layer_retire_file <sqsh> [mnt] — remove a layer file that no manifest names any
# more. Unmount its loop mount first (real only), detach its loops, and delete
# the file only when no loop still reads it. 0 when the file is gone. 1 when a
# loop still holds it: the file becomes <dir>/.pending-delete.<name> (same disk,
# so the rename costs no space) and goes on the pending list.
layer_retire_file() {
    local f="${1:-}" mnt="${2:-}" dir base parked
    [ -n "$f" ] || return 0
    [ -e "$f" ] || { [ -n "$mnt" ] && rmdir "$mnt" 2>/dev/null; return 0; }
    if [ -n "$mnt" ] && ! umount_or_keep "$mnt" "old layer" 3; then
        :   # still mounted: its loop stays; park the file below
    else
        release_layer_loops "$f" >/dev/null 2>&1 || true
    fi
    if [ -z "$(layer_loops_of "$f")" ]; then
        rm -f "$f"
        [ -n "$mnt" ] && rmdir "$mnt" 2>/dev/null
        return 0
    fi
    dir="$(dirname "$f")"; base="$(basename "$f")"
    parked="$dir/.pending-delete.$base"
    mv -f "$f" "$parked" 2>/dev/null || parked="$f"
    _pending_release_add "${mnt:--}" "$parked"
    lifecycle_log "warn" "storage" "layer_delete_pending" \
        "{\"file\":\"$parked\",\"mnt\":\"${mnt:--}\",\"loops\":\"$(layer_loops_of "$parked" | tr '\n' ' ')\"}" 2>/dev/null || true
    return 1
}

# pending_release_sweep [dir...] — finish what umount_or_keep and
# layer_retire_file left: one real umount try for each kept mount, then delete
# each parked file no loop reads any more. Each <dir> is also searched for
# .pending-delete.* files (after a reboot the RAM list is gone). Prints how many
# items are still pending; returns 0 when none are.
pending_release_sweep() {
    local list mnt f left=0 d keep
    list="$(pending_release_list)"
    keep="$(mktemp "${list}.XXXXXX" 2>/dev/null)" || return 1
    if [ -f "$list" ]; then
        while IFS=$'\t' read -r mnt f; do
            [ -n "$mnt$f" ] || continue
            if [ "$mnt" != "-" ] && mountpoint -q "$mnt" 2>/dev/null; then
                if ! umount "$mnt" 2>/dev/null; then
                    printf '%s\t%s\n' "$mnt" "$f" >> "$keep"; left=$((left + 1)); continue
                fi
            fi
            [ "$mnt" != "-" ] && case "$mnt" in "${MOUNT_ROOT}/"*) rmdir "$mnt" 2>/dev/null ;; esac
            if [ "$f" != "-" ] && [ -e "$f" ]; then
                release_layer_loops "$f" >/dev/null 2>&1 || true
                if [ -n "$(layer_loops_of "$f")" ]; then
                    printf '%s\t%s\n' "-" "$f" >> "$keep"; left=$((left + 1)); continue
                fi
                rm -f "$f"
                lifecycle_log "info" "storage" "layer_delete_finished" "{\"file\":\"$f\"}" 2>/dev/null || true
            fi
        done < "$list"
    fi
    for d in "$@"; do
        [ -d "$d" ] || continue
        for f in "$d"/.pending-delete.*; do
            [ -e "$f" ] || continue
            grep -qF $'\t'"$f" "$keep" 2>/dev/null && continue
            if [ -n "$(layer_loops_of "$f")" ]; then
                printf '%s\t%s\n' "-" "$f" >> "$keep"; left=$((left + 1)); continue
            fi
            rm -f "$f"
            lifecycle_log "info" "storage" "layer_delete_finished" "{\"file\":\"$f\"}" 2>/dev/null || true
        done
    done
    if [ -s "$keep" ]; then mv -f "$keep" "$list"; else rm -f "$keep" "$list"; fi
    printf '%s\n' "$left"
    [ "$left" -eq 0 ]
}

# bake_via_hardlink_merge <type> <id> <persist_path> <lower_dir> <sqlite_stage> <kind> <db-paths...>
#
# Same job and contract as bake_via_pseudofile_merge above (bakes a SquashFS
# layer from lower_dir + the SQLite backups in sqlite_stage, WAL/SHM/journal
# sidecars excluded) — but for a lower_dir that is ITSELF, right now, the live
# upperdir of another mount. That is exactly op_bake's case: lower_dir is
# $UPPER_DIR, and the home overlay stays mounted with apps writing to it
# throughout the whole bake (op_consolidate's case is different — its
# lower_dir is $MNT_POINT, the mounted MERGED view spanning several lower
# layers, so it uses bake_via_pseudofile_merge without mounting over that view.
#
# GitHub #9: mounting a SECOND overlay using $UPPER_DIR as ITS OWN lowerdir is
# exactly the kernel-flagged "lowerdir is in-use as upperdir/workdir of another
# mount" hazard. This helper avoids that mount entirely for op_bake as well.
#
# No mount at all is used here — the whole point of the merge is just "the
# live tree, but with SQLite DBs swapped for their known-consistent backup",
# which is a plain filesystem operation: `cp -al` hardlinks the whole tree
# (merge_out is a SIBLING of lower_dir — guaranteed the same filesystem, so
# this can never fail cross-device — same inode, essentially free for every
# file that is not being swapped), each detected SQLite DB is then replaced
# with an INDEPENDENT copy of its backup (never the live hardlink, which
# would share the live file's data and defeat the whole point), and the
# WAL/SHM/journal sidecars are deleted outright — SQLite reconstructs them
# from the .db on next open, the same end state the old exclude-from-
# mksquashfs args produced.
bake_via_hardlink_merge() {
    local type="${1:-}"; shift
    local id="${1:-}"; shift
    local persist_path="${1:-}"; shift
    local lower_dir="${1:-}"; shift
    local sqlite_stage="${1:-}"; shift
    local kind="${1:-delta}"; shift
    # remaining positional args are the detected SQLite DB paths (absolute, under $lower_dir)

    if [ -z "$type" ] || [ -z "$id" ] || [ -z "$persist_path" ] || [ -z "$lower_dir" ] || [ -z "$sqlite_stage" ]; then
        echo "[bake_via_hardlink_merge] ERROR: missing required arguments" >&2
        return 1
    fi
    if [ ! -d "$lower_dir" ] || [ ! -d "$sqlite_stage" ]; then
        echo "[bake_via_hardlink_merge] ERROR: lower_dir or sqlite_stage missing" >&2
        return 1
    fi

    local merge_out="${lower_dir%/}.bake_merge_$$"
    rm -rf "$merge_out" 2>/dev/null
    if ! cp -al "$lower_dir" "$merge_out" 2>/dev/null; then
        echo "[bake_via_hardlink_merge] ERROR: hardlink snapshot of $lower_dir failed" >&2
        rm -rf "$merge_out" 2>/dev/null
        return 1
    fi

    local _db _rel _dest
    for _db in "$@"; do
        _rel="${_db#$lower_dir/}"
        # Forgejo #306: a missing backup must fail the bake. Skipping it baked
        # the LIVE database file (and its WAL) as a possibly torn copy.
        if [ ! -f "$sqlite_stage/$_rel" ]; then
            echo "[bake_via_hardlink_merge] ERROR: SQLite backup missing: $sqlite_stage/$_rel" >&2
            rm -rf "$merge_out" 2>/dev/null
            return 1
        fi
        _dest="$merge_out/$_rel"
        rm -f "$_dest"
        mkdir -p "$(dirname "$_dest")" 2>/dev/null
        # #374: the stage folder is now on the file system of the upper, so a
        # hard link puts the backup in the merge tree with no second copy (the
        # peak space is one copy of each database, not two). A stage folder
        # on another file system falls back to a copy.
        if ! ln -f "$sqlite_stage/$_rel" "$_dest" 2>/dev/null \
           && ! cp -f "$sqlite_stage/$_rel" "$_dest" 2>/dev/null; then
            echo "[bake_via_hardlink_merge] ERROR: could not stage SQLite backup for $_rel" >&2
            rm -rf "$merge_out" 2>/dev/null
            return 1
        fi
        rm -f "$_dest-wal" "$_dest-shm" "$_dest-journal"
    done

    if [ "$type" = "home" ] && [ "${AICLI_SECRET_GUARD_SNAPSHOT:-0}" = "1" ]; then
        if ! php "${AICLI_SECRET_GUARD_CLI:-${_SO_DIR:-}/secret-guard.php}" scrub-snapshot "$merge_out" "$id" >/dev/null 2>&1; then
            echo "[bake_via_hardlink_merge] ERROR: secret guard refused the home snapshot" >&2
            rm -rf "$merge_out" 2>/dev/null
            return 1
        fi
    fi

    local base_args="${MKSQUASHFS_ARGS:-${_AWL_DEFAULT_ARGS:--comp xz -Xbcj x86 -Xdict-size 100% -b 1M -no-exports -noappend}}"
    local result=""
    if ! result=$(MKSQUASHFS_ARGS="$base_args" atomic_write_layer "$type" "$id" "$persist_path" "$merge_out" "$kind"); then
        rm -rf "$merge_out" 2>/dev/null
        echo "[bake_via_hardlink_merge] ERROR: atomic_write_layer failed" >&2
        return 1
    fi

    if [ "$type" = "home" ] && [ "${AICLI_SECRET_GUARD_SNAPSHOT:-0}" = "1" ]; then
        php "${AICLI_SECRET_GUARD_CLI:-${_SO_DIR:-}/secret-guard.php}" save-complete "$id" >/dev/null 2>&1 || true
    fi

    rm -rf "$merge_out" 2>/dev/null
    printf '%s\n' "$result"
    return 0
}

# Canonical defer-reason vocabulary — the SINGLE source (ADR 0001 finding #5).
# Previously the strings were split across common.sh (write), storagectl.sh
# (read into JSON .defer_reason) and TaskService.php (user-facing message) with
# no shared definition. write_defer_reason validates against this set; storagectl
# surfaces the raw string; PHP TaskService maps it to a message. KEEP IN SYNC.
#   mount_busy                      — a live session / open fd holds the mount (mount, bake, consolidate)
#   busy_cooldown                   — home busy + within the per-session bake cooldown (op_bake)
#   sqlite_backup_deferred          — a SQLite .backup was locked / timed out (bake, consolidate)
#   consolidate_lowerdir_incomplete — live overlay short vs on-disk layers (op_consolidate, WP #1278)
#   bake_lock_held                  — consolidate found the per-entity bake lock held (bake wins);
#                                     a bake that waited its limit for a NON-bake holder (#357, NOT saved)
#   storage_move_active             — an exclusive home path move owns the path; mounts retry when it clears
#   bake_landed_during_consolidate  — a delta baked during the unlocked mksquashfs window
#   target_not_mounted              — persist path's backing mount absent (UD device may mount late) (op_mount, S-02 #1352)
#   array_stopping                  — the array is stopping and the persist path is on it (op_mount and storagectl mount, issue #761)
#   fat32_size_cap                  — projected layer would exceed the FAT32 4 GiB per-file cap (bake/consolidate exit 4, S-09 #1352)
#   upper_not_empty                 — graduate found unflushed files in the upper after the flush+consolidate (op_graduate exit 2, S-10 #1354)
#   graduate_precondition           — graduate precondition failed (exit 4 — wrong device/engine/backend, no layers, or pt dir occupied) (op_graduate, S-10 #1354)
AICLI_DEFER_REASONS="mount_busy busy_cooldown sqlite_backup_deferred consolidate_lowerdir_incomplete bake_lock_held bake_landed_during_consolidate target_not_mounted fat32_size_cap upper_not_empty graduate_precondition no_space boot_disk_too_small space_estimate_unavailable array_stopping storage_move_active"

# 2026-09-29 (#357): a bake's exit 2 does NOT always mean "saved". mount_busy
# (the refresh after the layer was written) and busy_cooldown (saved within
# the cooldown) keep the "saved, RAM release waits" meaning. These reasons mean
# that NO new layer was written: the changes are only in the writable layer.
# A caller that must know the data is on durable storage (Persist, a backup,
# an install, a release) treats a bake exit 2 with one of these reasons as NOT
# saved. KEEP IN SYNC with FileStorage::NOT_SAVED_DEFER_REASONS (PHP).
# #374 (2026-09-30): no_space as an exit 2 = the file system of the SQLite
# stage folder had no room for the database copies, so nothing was staged and
# no layer was written.
AICLI_NOT_SAVED_DEFER_REASONS="bake_lock_held sqlite_backup_deferred no_space"

# bake_result_saved <exit> <defer_reason> — 0 when a bake result means the
# changes are on durable storage (exit 0, or exit 2 with a "saved" reason).
bake_result_saved() {
    local ex="${1:-1}" reason="${2:-}"
    [ "$ex" = "0" ] && return 0
    [ "$ex" = "2" ] || return 1
    case " $AICLI_NOT_SAVED_DEFER_REASONS " in
        *" $reason "*) return 1 ;;
    esac
    return 0
}

# ---------------------------------------------------------------------------
# S-03 (#1352): defer-marker TTL. A defer-reason marker is a point-in-time
# diagnostic, not durable state — a marker older than the TTL is STALE (its op
# either retried since or was abandoned) and must be silently ignored by readers
# (storagectl _read_defer_reason, PHP FileStorage::peekDeferReason) and reaped by
# the supervisor's reconcile tick. Precedence mirrors _consolidate_max_layers:
# AICLI_DEFER_MARKER_TTL_H env (test hook) > cfg key defer_marker_ttl_h > 24.
_defer_marker_ttl_h() {
    local raw="" cfg="${PLUGIN_BASE}/unraid-aicliagents.cfg"
    if [ -n "${AICLI_DEFER_MARKER_TTL_H:-}" ]; then
        raw="$AICLI_DEFER_MARKER_TTL_H"
    elif [ -f "$cfg" ]; then
        raw="$(grep -oP '^defer_marker_ttl_h="?\K[0-9]+' "$cfg" 2>/dev/null | head -1)"
    fi
    case "$raw" in
        ''|*[!0-9]*) raw=24 ;;
    esac
    [ "$raw" -lt 1 ] && raw=1
    printf '%d' "$raw"
}

# _defer_marker_fresh <marker_path> -> 0 (true) IFF the marker exists and its
# mtime is within the TTL. Readers treat a non-fresh marker as absent.
# (BSD-stat fallback only so the L2 unit also runs on a dev Mac; prod is GNU.)
_defer_marker_fresh() {
    local marker="${1:-}" mtime now ttl_s
    [ -n "$marker" ] && [ -f "$marker" ] || return 1
    mtime=$(stat -c '%Y' "$marker" 2>/dev/null || stat -f '%m' "$marker" 2>/dev/null) || return 1
    case "$mtime" in ''|*[!0-9]*) return 1 ;; esac
    now=$(date +%s)
    ttl_s=$(( $(_defer_marker_ttl_h) * 3600 ))
    [ $(( now - mtime )) -lt "$ttl_s" ]
}

# ---------------------------------------------------------------------------
# Write-ahead intent log (Epic #1310 #1320). A destructive storage op writes a
# fsync'd intent marker on the persist path BEFORE it starts (recording its plan:
# what it keeps, what it deletes) and clears it on success. A marker that SURVIVES
# means the op was interrupted; its recorded plan lets recovery distinguish an
# INTENTIONAL prune (a layer the op was replacing — safe) from a REAL loss (a
# layer that vanished with no intent — halt). This makes crash recovery
# unambiguous; the boot-integrity heuristics (#1314/#1319) remain the backstop.
_intent_path() { printf '%s/.aicli-intent-%s-%s.json' "${1%/}" "$2" "$3"; }   # persist type id

# write_intent <persist> <type> <id> <json> — atomic + fsync'd (tmp → sync → rename).
#   Returns 1 (and installs NO intent file) when the plan could not be written in
#   full: R-020 (#598). A short file from a full disk used to be renamed into
#   place and the function returned 0, so the op deleted layers with no valid
#   plan. Every caller must stop before its destructive step on a non-zero return.
write_intent() {
    local p; p="$(_intent_path "$1" "$2" "$3")"
    if printf '%s' "$4" > "$p.tmp" 2>/dev/null \
       && { sync "$p.tmp" 2>/dev/null || true; } \
       && [ "$(cat "$p.tmp" 2>/dev/null)" = "$4" ] \
       && mv -f "$p.tmp" "$p" 2>/dev/null; then
        return 0
    fi
    rm -f "$p.tmp" 2>/dev/null
    return 1
}
read_intent()  { cat "$(_intent_path "$1" "$2" "$3")" 2>/dev/null || true; }   # persist type id
clear_intent() { rm -f  "$(_intent_path "$1" "$2" "$3")" 2>/dev/null || true; }   # persist type id

# _intent_delete_segment <intent_json> -> echoes ONLY the contents of the intent's
# "delete":[ ... ] array (between the brackets), or empty if there is no delete
# array. F1 (WP#1325): membership tests MUST run against this segment, never the
# whole JSON — the kept consolidated layer's basename appears in the "keep" field
# quoted identically to the delete entries, so a whole-JSON substring match would
# mask the loss of the keep layer itself as an "intentional prune". Pure parameter
# expansion (no jq); layer basenames never contain '[' or ']'.
_intent_delete_segment() {
    case "$1" in
        *'"delete":['*) : ;;       # has a delete array
        *) return 0 ;;             # no delete plan -> empty (nothing intentional)
    esac
    local _seg="${1#*\"delete\":[}"   # drop everything up to & including "delete":[
    printf '%s' "${_seg%%]*}"          # keep up to the first closing ]
}

# intent_layer_is_intentional_prune <intent_json> <layer_basename> -> 0 (true) if
# the intent records this layer in its DELETE plan (its quoted basename appears in
# the "delete" array), i.e. its absence is an intentional prune, not data loss.
# Anchored to the delete segment so the "keep" layer can never be masked (F1).
intent_layer_is_intentional_prune() {
    case "$(_intent_delete_segment "$1")" in *"\"$2\""*) return 0 ;; *) return 1 ;; esac
}

# ---------------------------------------------------------------------------
# GitHub #16: an overlay upperdir must never be wiped in place while it is
# (or is about to become) a live mount's upperdir — mutating the underlying
# directory of a mounted overlay is undefined kernel behaviour (see also the
# removed overlay-on-live SQLite merge, Forgejo #236) and in practice strands
# files. These two pure helpers implement the safe alternative: rename the
# directory aside to a throwaway sibling (same filesystem, atomic, no data
# copy) and recreate a fresh empty one at the canonical path BEFORE a caller
# remounts using that path, so the mount's upper was never the directory
# about to be reclaimed. No mount/overlay knowledge here — root-free,
# testable with plain directories.

# swap_dir_for_reclaim <dir> — rename <dir> aside, recreate <dir> empty.
# Prints the stale (renamed-aside) path on stdout and returns 0 on success.
# Returns 1 (nothing printed) if <dir> doesn't exist or the rename fails, in
# which case the caller must proceed without swapping (existing upper unchanged).
swap_dir_for_reclaim() {
    local dir="${1%/}" stale
    [ -d "$dir" ] || return 1
    stale="$dir.stale-$$"
    mv -T "$dir" "$stale" 2>/dev/null || return 1
    mkdir -p "$dir"
    printf '%s\n' "$stale"
}

# restore_swapped_dir <dir> <stale> — undo swap_dir_for_reclaim: used when the
# caller's own follow-up action (e.g. a remount) did NOT end up using the
# fresh <dir>, so the real data must return to the canonical path instead of
# being stranded under the throwaway name. A no-op if <stale> is empty (the
# swap never happened). Best-effort: logs nothing itself, callers report.
restore_swapped_dir() {
    local dir="${1%/}" stale="$2"
    [ -n "$stale" ] || return 0
    rmdir "$dir" 2>/dev/null || rm -rf "$dir" 2>/dev/null
    mv -T "$stale" "$dir" 2>/dev/null
}

# ---------------------------------------------------------------------------
# docs/specs/CONSOLIDATE_PARTIAL_UPPER_RECLAIM.md (Forgejo #442)
#
# A consolidate that saw ANY write to the writable upper while it baked used to
# keep the WHOLE upper ("Preserving upper to avoid data loss"). One small file,
# such as the plugin's own Relay peer status, pinned gigabytes, and the next
# bake re-packed the entire upper as a delta. These helpers keep only what the
# new base layer cannot have: the entries that changed or appeared after the
# consolidate marker. Everything older is in the base and is reclaimed.
# ---------------------------------------------------------------------------

# _upper_rel_is_sqlite_transient <rel> <abs> — 0 for the consolidator's own
# reconstructable SQLite side-writes: a detected DB's -shm, or its ZERO-byte
# -wal. The op sets SQLITE_TRANSIENT_SHM_RELS / SQLITE_EMPTY_WAL_RELS (one
# relative path per line); unset lists mean nothing is transient.
_upper_rel_is_sqlite_transient() {
    local rel="${1:-}" abs="${2:-}" line
    [ -n "$rel" ] || return 1
    while IFS= read -r line; do
        [ -n "$line" ] && [ "$line" = "$rel" ] && return 0
    done <<< "${SQLITE_TRANSIENT_SHM_RELS:-}"
    if [ ! -s "$abs" ]; then
        while IFS= read -r line; do
            [ -n "$line" ] && [ "$line" = "$rel" ] && return 0
        done <<< "${SQLITE_EMPTY_WAL_RELS:-}"
    fi
    return 1
}

# _upper_changed_entries <old_upper> <marker> — prints, one per line, the
# upper-relative paths (files, symlinks, whiteout devices, fifos, sockets AND
# directories) whose mtime is newer than <marker>, minus the SQLite transient
# side-writes above. A changed SQLite database, -wal, -shm or -journal brings
# its WHOLE family: the base layer holds the staged copy of the database as it
# was at the marker, and a database is only consistent together with its
# sidecars. Sorted, unique.
_upper_changed_entries() {
    local old="${1%/}" marker="${2:-}" p rel base sib tmp
    [ -d "$old" ] && [ -f "$marker" ] || return 1
    tmp="$(mktemp 2>/dev/null)" || return 1
    while IFS= read -r -d '' p; do
        rel="${p#"$old"/}"
        [ -n "$rel" ] && [ "$rel" != "$p" ] || continue
        if [ -f "$p" ] && _upper_rel_is_sqlite_transient "$rel" "$p"; then continue; fi
        printf '%s\n' "$rel"
        base="$rel"
        case "$rel" in
            *-wal) base="${rel%-wal}" ;;
            *-shm) base="${rel%-shm}" ;;
            *-journal) base="${rel%-journal}" ;;
        esac
        if [ "$base" != "$rel" ] || { [ -f "$p" ] && head -c 16 "$p" 2>/dev/null | grep -qa "SQLite format 3"; }; then
            for sib in "$base" "$base-wal" "$base-shm" "$base-journal"; do
                [ -e "$old/$sib" ] && printf '%s\n' "$sib"
            done
        fi
    done < <(find "$old" -mindepth 1 -newer "$marker" -print0 2>/dev/null) > "$tmp"
    sort -u "$tmp"
    rm -f "$tmp"
}

# upper_first_changed_entry <old_upper> <marker> — prints ONE upper-relative path
# that changed after <marker> and that the new base cannot hold, or nothing.
# R-018 (#596): this gate used `find -type f`, so a session that only made a
# symlink, an empty folder or a deletion (a whiteout device) left the gate empty
# and the whole old upper was thrown away. Every kind counts, except a folder
# that still holds entries: its own mtime moves when a child is added or when
# SQLite makes or removes a -shm file beside a database, and its children are
# listed on their own. An empty folder made after the marker is a real change.
upper_first_changed_entry() {
    local old="${1%/}" marker="${2:-}" rel
    [ -d "$old" ] && [ -f "$marker" ] || return 0
    while IFS= read -r rel; do
        [ -n "$rel" ] || continue
        if [ -d "$old/$rel" ] && [ ! -L "$old/$rel" ] && [ -n "$(ls -A "$old/$rel" 2>/dev/null)" ]; then
            continue
        fi
        printf '%s' "$old/$rel"
        return 0
    done < <(_upper_changed_entries "$old" "$marker")
    return 0
}

# upper_keep_changed_entries <old_upper> <fresh_upper> <marker>
#
# Copies the changed entries of <old_upper> (see _upper_changed_entries) into
# the fresh, EMPTY, not-yet-mounted <fresh_upper>, with their ancestor
# directories (mode and owner kept, so a user's home stays the user's).
# Overlay bookkeeping xattrs (trusted.overlay.*: opaque, redirect, origin) are
# NOT copied: the new base already holds every directory's content as of the
# marker, and an opaque mark copied onto a plain parent would hide it. Whiteout
# devices (a deletion after the marker) ARE copied, so a delete stays deleted.
#
# Sets KEEP_COUNT / KEEP_BYTES (regular files kept), RECLAIM_COUNT /
# RECLAIM_BYTES (regular files of <old_upper> NOT kept, i.e. now served by the
# base) and KEEP_EXAMPLE (one kept path, for the log).
# Returns 0 on success; 1 on bad input; 3 when the copy failed (the caller
# must then undo the swap and keep the whole old upper — never lose data).
upper_keep_changed_entries() {
    local old="${1%/}" fresh="${2%/}" marker="${3:-}"
    KEEP_COUNT=0; KEEP_BYTES=0; RECLAIM_COUNT=0; RECLAIM_BYTES=0; KEEP_EXAMPLE=""
    [ -d "$old" ] && [ -d "$fresh" ] && [ -f "$marker" ] || return 1
    local tmp list rel anc b total_count=0 total_bytes=0
    tmp="$(mktemp -d 2>/dev/null)" || return 1
    list="$tmp/keep"
    _upper_changed_entries "$old" "$marker" > "$tmp/changed" || { rm -rf "$tmp"; return 1; }
    # Ancestors first, so tar recreates each directory with its own mode/owner.
    while IFS= read -r rel; do
        [ -n "$rel" ] || continue
        anc="$rel"
        while [ "${anc%/*}" != "$anc" ]; do
            anc="${anc%/*}"
            printf '%s\n' "$anc"
        done
        printf '%s\n' "$rel"
    done < "$tmp/changed" | sort -u > "$list"
    # Totals of the old upper (regular files only — what a bake can hold).
    while IFS= read -r b; do
        case "$b" in ''|*[!0-9]*) continue ;; esac
        total_count=$((total_count + 1)); total_bytes=$((total_bytes + b))
    done < <(find "$old" -type f -printf '%s\n' 2>/dev/null)
    if [ -s "$list" ]; then
        if ! tar -C "$old" -c --no-recursion --xattrs --xattrs-exclude='trusted.overlay.*' \
                 --null -T <(tr '\n' '\0' < "$list") 2>"$tmp/tar.err" \
           | tar -C "$fresh" -x --xattrs --xattrs-exclude='trusted.overlay.*' 2>>"$tmp/tar.err"; then
            rm -rf "$tmp"
            return 3
        fi
        # Every listed entry must exist in the fresh upper, or the swap is unsafe.
        while IFS= read -r rel; do
            [ -n "$rel" ] || continue
            [ -e "$fresh/$rel" ] || [ -L "$fresh/$rel" ] || { rm -rf "$tmp"; return 3; }
            if [ -f "$old/$rel" ] && [ ! -L "$old/$rel" ]; then
                b="$(stat -c '%s' "$old/$rel" 2>/dev/null || echo 0)"
                case "$b" in ''|*[!0-9]*) b=0 ;; esac
                KEEP_COUNT=$((KEEP_COUNT + 1)); KEEP_BYTES=$((KEEP_BYTES + b))
                [ -n "$KEEP_EXAMPLE" ] || KEEP_EXAMPLE="$rel"
            fi
        done < "$tmp/changed"
    fi
    RECLAIM_COUNT=$((total_count - KEEP_COUNT)); [ "$RECLAIM_COUNT" -ge 0 ] || RECLAIM_COUNT=0
    RECLAIM_BYTES=$((total_bytes - KEEP_BYTES)); [ "$RECLAIM_BYTES" -ge 0 ] || RECLAIM_BYTES=0
    rm -rf "$tmp"
    return 0
}

# _busy_bake_pointless_on_disk <upper_mode> <bake_reason> — 0 when an
# AUTOMATIC bake of a BUSY home would only copy a writable layer that already
# lives on durable disk into a layer nobody can mount yet (Forgejo #445).
# While a session holds the home, the post-bake reclaim defers, so the upper
# is not emptied; a disk upper is already durable across a reboot (op_mount
# keeps or adopts an upper that holds data); the rolling busy snapshot was
# built for a RAM (zram) upper. The layer written in that case costs flash
# space and wear and gains nothing. A person's Persist, a backup, an install
# or a shutdown (no reason, or any other reason) is never skipped.
_busy_bake_pointless_on_disk() {
    local mode="${1:-}" reason="${2:-}"
    [ "$mode" = "disk" ] || return 1
    case "$reason" in
        schedule|scheduled|dirty_pressure_soft|dirty_pressure_hard|dirty_pressure_critical|space_pressure) return 0 ;;
    esac
    return 1
}

# Test-only DETERMINISTIC SIGKILL hook (Epic #1310 Follow-on 4 L3.5). A no-op in
# production — fires only when AICLI_ITEST_SIGKILL_WINDOW matches <window>, which
# ONLY the integration harness's it_sigkill_mid_op sets. When it fires it signals
# the harness (touch the sentinel) that the op has REACHED this exact window, then
# sleeps so the harness can process-group-kill it deterministically — proving crash
# recovery at each window without racing a fast op. Guarded so it can never sleep on
# a real box (env unset → instant return 0).
_itest_sigkill_window() {
    [ -n "${AICLI_ITEST_SIGKILL_WINDOW:-}" ] || return 0
    [ "${AICLI_ITEST_SIGKILL_WINDOW}" = "${1:-}" ] || return 0
    [ -n "${AICLI_ITEST_SIGKILL_SENTINEL:-}" ] && : > "$AICLI_ITEST_SIGKILL_SENTINEL" 2>/dev/null || true
    sleep "${AICLI_ITEST_SIGKILL_SLEEP:-30}"
}

# write_defer_reason <type> <id> <reason>
# Writes a single-line reason marker for callers (StorageMountService / TaskService)
# to disambiguate the legitimate exit-2 paths. Best-effort — failure to write does
# not abort the bake. Path: ${MOUNT_ROOT}/.bake_defer_reason_${type}_${id}
# PHP side is responsible for unlink-after-read so stale reasons don't bleed across runs.
# Validates <reason> against AICLI_DEFER_REASONS — an unlisted reason still writes
# (non-breaking) but emits a stderr warning so a new caller can't silently invent a
# reason PHP won't recognise.
write_defer_reason() {
    local type="${1:-}"
    local id="${2:-}"
    local reason="${3:-unknown}"
    [ -n "$type" ] && [ -n "$id" ] || return 0
    case " $AICLI_DEFER_REASONS " in
        *" $reason "*) : ;;
        *) echo "[write_defer_reason] WARN: unlisted defer reason '$reason' (not in AICLI_DEFER_REASONS — add it + a TaskService.php message)" >&2 ;;
    esac
    local sanitised_id="${id//[^a-zA-Z0-9_-]/_}"
    local marker="${MOUNT_ROOT}/.bake_defer_reason_${type}_${sanitised_id}"
    # Truncate to a single short line; reason should be a stable identifier.
    printf '%s\n' "$reason" > "$marker" 2>/dev/null || true
}

# _op_defer <type> <id> <component> <event> <reason> [payload_json]   (#1312)
# THE shared guarded-mutation DEFER tail, run by EVERY exit-2 defer site in op_bake
# AND op_consolidate (the two critical mutation hot paths): emit the op's "deferred"
# lifecycle event, write the defer-reason marker, then `exit 2` — the code the
# supervisor reads as "deferred, retry when idle" (NOT a failure, so the failure
# counter is untouched). The mutation CORES legitimately differ (a delta write vs a
# mksquashfs merge) and stay separate; this centralises only the part that MUST stay
# identical — the defer CONTRACT: the reason marker is always written BEFORE the exit,
# and the exit code is always 2 (never 1), so the two paths can never drift apart.
# Callers keep their op-specific side-effects (busy-cooldown stamp, update_task_status,
# a human log line) inline around the call. Omitting [payload_json] emits a default
# {type,id,reason} object; [level] defaults to "info". Ends in `exit 2`, so the
# subshell/op terminates here.
_op_defer() {
    local _type="$1" _id="$2" _component="$3" _event="$4" _reason="$5" _payload="${6:-}" _level="${7:-info}"
    [ -n "$_payload" ] || _payload="{\"type\":\"$_type\",\"id\":\"$_id\",\"reason\":\"$_reason\"}"
    lifecycle_log "$_level" "$_component" "$_event" "$_payload" 2>/dev/null || true
    write_defer_reason "$_type" "$_id" "$_reason"
    exit 2
}

# ===========================================================================
# Batch-bake CPU / IO deprioritization (BATCH_BAKE_DEPRIORITIZE.md)
# ---------------------------------------------------------------------------
# The squashfs bake (mksquashfs -comp xz) is the heaviest CPU burst the plugin
# emits, plus a sync/sha256/mv I/O spike. On a hybrid CPU (e.g. 12700K) with a
# VM pinned to the P-cores it starves the guest. These helpers make the bake a
# well-behaved background job: nice 19, ionice idle, pinned to efficiency cores
# when the CPU is hybrid (else a thread cap that leaves host headroom), and a
# capped mksquashfs -processors. Everything is derived from sysfs at runtime and
# cached per boot — NOTHING about core counts/IDs is hardcoded.
#
# Env overrides (all default to auto):
#   AICLI_BATCH_NICE        nice level            (default 19)
#   AICLI_BATCH_IONICE      ionice class spec     (default c3 -> -c3 idle)
#   AICLI_BATCH_CPUS        explicit taskset list (non-empty -> pin there;
#                                                  "" set -> no pin; overrides detect)
#   AICLI_BATCH_PROCESSORS  explicit mksquashfs -processors count
#   AICLI_BATCH_DISABLE=1   emit nothing / inject nothing (byte-for-byte legacy)
#   AICLI_BATCH_PROFILE     "interactive" for a bake a person waits for (#825):
#                           all threads but one, nice 10, ionice best-effort 7
# ===========================================================================

_BATCH_CACHE_DIR="${MOUNT_ROOT}/cache"
_BATCH_CACHE_FILE="${_BATCH_CACHE_DIR}/batch_cpus.cache"

# _batch_online_cpus <sysfs_root> — print online cpu ids (one per line).
# Honors cpu/online range list when present; falls back to every cpuN dir.
_batch_online_cpus() {
    local root="$1" line id a b
    if [ -r "$root/online" ]; then
        IFS=',' read -ra _ranges < <(cat "$root/online" 2>/dev/null)
        for line in "${_ranges[@]}"; do
            if [[ "$line" == *-* ]]; then
                a="${line%%-*}"; b="${line##*-}"
                for ((id=a; id<=b; id++)); do printf '%s\n' "$id"; done
            elif [ -n "$line" ]; then
                printf '%s\n' "$line"
            fi
        done
        return 0
    fi
    for d in "$root"/cpu[0-9]*; do
        [ -d "$d" ] || continue
        id="${d##*/cpu}"
        [[ "$id" =~ ^[0-9]+$ ]] || continue
        # If an online flag exists and says 0, skip; cpu0 usually has no flag.
        if [ -r "$d/online" ] && [ "$(cat "$d/online" 2>/dev/null)" = "0" ]; then
            continue
        fi
        printf '%s\n' "$id"
    done | sort -n
}

# _batch_compact_ranges — read ids (one per line, sorted) from stdin, print a
# compact "a-b c" range string (for the log line / taskset).
_batch_compact_ranges() {
    local out="" start="" prev="" n
    while read -r n; do
        [ -n "$n" ] || continue
        if [ -z "$start" ]; then start="$n"; prev="$n"; continue; fi
        if [ "$n" -eq $((prev + 1)) ]; then prev="$n"; continue; fi
        if [ "$start" -eq "$prev" ]; then out+="${out:+ }$start"; else out+="${out:+ }$start-$prev"; fi
        start="$n"; prev="$n"
    done
    if [ -n "$start" ]; then
        if [ "$start" -eq "$prev" ]; then out+="${out:+ }$start"; else out+="${out:+ }$start-$prev"; fi
    fi
    printf '%s' "$out"
}

# _batch_detect_cpus [sysfs_root]
# Classify ONLINE cpus and print the efficiency-core id list (compact ranges,
# e.g. "16-19"), or empty if the machine is homogeneous. Result cached per boot.
# Layered detection, first decisive signal wins:
#   (a) cpu/types/ dir  — *atom* = efficiency, *core* = performance (read cpulist)
#   (b) cpuN/cpu_capacity — >=2 distinct values -> lowest = efficiency (big.LITTLE)
#   (c) SMT siblings + max freq — efficiency = cpus that are BOTH non-SMT
#       (1 thread sibling) AND in the lower freq tier, ONLY if >=2 distinct classes.
_batch_detect_cpus() {
    local root="${1:-/sys/devices/system/cpu}"
    local use_cache=0
    [ "$root" = "/sys/devices/system/cpu" ] && use_cache=1

    if [ "$use_cache" -eq 1 ] && [ -r "$_BATCH_CACHE_FILE" ]; then
        cat "$_BATCH_CACHE_FILE"
        return 0
    fi

    local result
    result="$(_batch_detect_cpus_impl "$root")"

    if [ "$use_cache" -eq 1 ]; then
        mkdir -p "$_BATCH_CACHE_DIR" 2>/dev/null || true
        printf '%s' "$result" > "$_BATCH_CACHE_FILE" 2>/dev/null || true
    fi
    printf '%s' "$result"
}

# _batch_detect_cpus_impl <sysfs_root> — uncached pure classifier (testable).
_batch_detect_cpus_impl() {
    local root="$1"
    local -a online=()
    local _o
    while IFS= read -r _o; do [ -n "$_o" ] && online+=("$_o"); done < <(_batch_online_cpus "$root")
    [ "${#online[@]}" -ge 1 ] || { printf ''; return 0; }

    # ----- (a) cpu/types/ : Intel hybrid exposes atom/core type dirs ----------
    if [ -d "$root/types" ]; then
        local td eff="" perf="" name
        for td in "$root"/types/*/; do
            [ -d "$td" ] || continue
            name="$(basename "$td")"
            if [[ "$name" == *atom* ]] && [ -r "$td/cpulist" ]; then
                eff="$(cat "$td/cpulist" 2>/dev/null)"
            elif [[ "$name" == *core* ]] && [ -r "$td/cpulist" ]; then
                perf="$(cat "$td/cpulist" 2>/dev/null)"
            fi
        done
        if [ -n "$eff" ] && [ -n "$perf" ]; then
            # Normalize the kernel cpulist (already compact) to our sorted form.
            _batch_expand_cpulist "$eff" | sort -n | _batch_compact_ranges
            return 0
        fi
    fi

    # ----- (b) cpu_capacity : >=2 distinct values -> lowest is efficiency ------
    local have_cap=1 cpu cap
    local -A cap_of=()
    local -A caps_seen=()
    for cpu in "${online[@]}"; do
        if [ -r "$root/cpu$cpu/cpu_capacity" ]; then
            cap="$(cat "$root/cpu$cpu/cpu_capacity" 2>/dev/null)"
            [ -n "$cap" ] || { have_cap=0; break; }
            cap_of[$cpu]="$cap"; caps_seen[$cap]=1
        else
            have_cap=0; break
        fi
    done
    if [ "$have_cap" -eq 1 ] && [ "${#caps_seen[@]}" -ge 2 ]; then
        local mincap=""
        for cap in "${!caps_seen[@]}"; do
            if [ -z "$mincap" ] || [ "$cap" -lt "$mincap" ]; then mincap="$cap"; fi
        done
        for cpu in "${online[@]}"; do
            [ "${cap_of[$cpu]}" = "$mincap" ] && printf '%s\n' "$cpu"
        done | sort -n | _batch_compact_ranges
        return 0
    fi

    # ----- (c) SMT siblings + max freq ---------------------------------------
    # For each online cpu: sibling count (thread_siblings_list) and max freq.
    local sib freq nsib
    local -A nsib_of=() freq_of=()
    local -A freq_seen=()
    for cpu in "${online[@]}"; do
        nsib=1
        if [ -r "$root/cpu$cpu/topology/thread_siblings_list" ]; then
            sib="$(cat "$root/cpu$cpu/topology/thread_siblings_list" 2>/dev/null)"
            nsib="$(_batch_expand_cpulist "$sib" | grep -c .)"
            [ "$nsib" -ge 1 ] || nsib=1
        fi
        freq=0
        if [ -r "$root/cpu$cpu/cpufreq/cpuinfo_max_freq" ]; then
            freq="$(cat "$root/cpu$cpu/cpufreq/cpuinfo_max_freq" 2>/dev/null)"
        elif [ -r "$root/cpu$cpu/cpufreq/scaling_max_freq" ]; then
            freq="$(cat "$root/cpu$cpu/cpufreq/scaling_max_freq" 2>/dev/null)"
        fi
        [ -n "$freq" ] || freq=0
        nsib_of[$cpu]="$nsib"; freq_of[$cpu]="$freq"; freq_seen[$freq]=1
    done

    # A lower freq tier exists only if >=2 distinct freq values.
    local maxfreq=""
    for freq in "${!freq_seen[@]}"; do
        if [ -z "$maxfreq" ] || [ "$freq" -gt "$maxfreq" ]; then maxfreq="$freq"; fi
    done

    # efficiency candidate = non-SMT (nsib==1) AND below the top freq tier.
    local -a eff_cpus=()
    for cpu in "${online[@]}"; do
        if [ "${nsib_of[$cpu]}" -eq 1 ] && [ "${freq_of[$cpu]}" -lt "$maxfreq" ]; then
            eff_cpus+=("$cpu")
        fi
    done

    # Heterogeneity guard: only call it hybrid if we found a genuine second class
    # (at least one efficiency cpu AND at least one non-efficiency cpu).
    if [ "${#eff_cpus[@]}" -ge 1 ] && [ "${#eff_cpus[@]}" -lt "${#online[@]}" ]; then
        printf '%s\n' "${eff_cpus[@]}" | sort -n | _batch_compact_ranges
        return 0
    fi

    printf ''
}

# _batch_expand_cpulist <list> — expand a kernel cpulist ("0-3,5 16-19") to one
# id per line (unsorted; caller sorts).
_batch_expand_cpulist() {
    local list="$1" part a b id
    IFS=',' read -ra _parts <<< "${list// /,}"
    for part in "${_parts[@]}"; do
        part="${part// /}"
        [ -n "$part" ] || continue
        if [[ "$part" == *-* ]]; then
            a="${part%%-*}"; b="${part##*-}"
            for ((id=a; id<=b; id++)); do printf '%s\n' "$id"; done
        else
            printf '%s\n' "$part"
        fi
    done
}

# _batch_processors_for_threads <T> — PURE thread-count formula (homogeneous path).
# processors = clamp(floor(T*0.25),1,8) then min(that, max(1,T-2)).
# Examples: T=4->1, T=8->2, T=20->5, T=64->8.
_batch_processors_for_threads() {
    local t="${1:-1}" p
    [ "$t" -ge 1 ] 2>/dev/null || t=1
    p=$(( t / 4 ))                       # floor(T*0.25)
    [ "$p" -lt 1 ] && p=1
    [ "$p" -gt 8 ] && p=8
    local headroom=$(( t - 2 ))
    [ "$headroom" -lt 1 ] && headroom=1
    [ "$p" -gt "$headroom" ] && p="$headroom"
    printf '%s' "$p"
}

# _batch_count_list <compact-range-string> — count ids in "16-19 22" form.
_batch_count_list() {
    _batch_expand_cpulist "${1//,/ }" | grep -c .
}

# _batch_plan — resolve the bake plan into globals (called by _batch_prefix /
# _batch_mksquashfs_args). Sets:
#   _BATCH_CPUS       taskset cpu list (compact) or "" for no pin
#   _BATCH_PROCESSORS mksquashfs -processors count
#   _BATCH_PIN        "yes"|"no"
#   _BATCH_ECORES     compact ecore list or "none" (for logging)
#   _BATCH_T          online thread count (for logging in homogeneous case)
_batch_plan() {
    local nproc_count ecores
    _BATCH_PIN="no"; _BATCH_CPUS=""; _BATCH_ECORES="none"; _BATCH_T=""

    # Online thread count (sysfs-derived; nproc as a fallback).
    nproc_count="$(_batch_online_cpus /sys/devices/system/cpu | grep -c .)"
    [ "$nproc_count" -ge 1 ] 2>/dev/null || nproc_count="$(command -v nproc >/dev/null 2>&1 && nproc || echo 1)"
    [ "$nproc_count" -ge 1 ] 2>/dev/null || nproc_count=1
    _BATCH_T="$nproc_count"

    # Explicit CPU override: non-empty -> pin there; empty-but-set -> no pin.
    if [ "${AICLI_BATCH_CPUS+set}" = "set" ]; then
        if [ -n "$AICLI_BATCH_CPUS" ]; then
            if [[ "$AICLI_BATCH_CPUS" =~ ^[0-9]+([,-][0-9]+)*$ ]]; then
                _BATCH_CPUS="$AICLI_BATCH_CPUS"; _BATCH_PIN="yes"; _BATCH_ECORES="$AICLI_BATCH_CPUS"
                ecores=""   # suppress auto-detect when explicitly overridden
            else
                cmn_log WARN batch-plan "AICLI_BATCH_CPUS='$AICLI_BATCH_CPUS' is not a valid cpu-list — ignored"
                ecores="$(_batch_detect_cpus)"
                if [ -n "$ecores" ]; then
                    _BATCH_CPUS="$ecores"; _BATCH_PIN="yes"; _BATCH_ECORES="$ecores"
                fi
            fi
        else
            ecores=""   # empty-but-set -> no pin, suppress auto-detect
        fi
    else
        ecores="$(_batch_detect_cpus)"
        if [ -n "$ecores" ]; then
            _BATCH_CPUS="$ecores"; _BATCH_PIN="yes"; _BATCH_ECORES="$ecores"
        fi
    fi

    # Processors.
    if [ -n "${AICLI_BATCH_PROCESSORS:-}" ]; then
        _BATCH_PROCESSORS="$AICLI_BATCH_PROCESSORS"
    elif [ "$_BATCH_PIN" = "yes" ]; then
        local ne; ne="$(_batch_count_list "$_BATCH_CPUS")"
        [ "$ne" -ge 1 ] 2>/dev/null || ne=1
        [ "$ne" -gt 8 ] && ne=8
        _BATCH_PROCESSORS="$ne"
    elif [ "${AICLI_BATCH_PROFILE:-}" = "interactive" ]; then
        _BATCH_PROCESSORS="$(_batch_processors_interactive "$nproc_count")"
    else
        _BATCH_PROCESSORS="$(_batch_processors_for_threads "$nproc_count")"
    fi
}

# _batch_processors_interactive <T> — #825: a bake that a person waits for (an
# agent install) uses every thread but one, capped at 8. The background formula
# gave 1 of 4 threads on prod01, and the Codex upgrade took about 25 minutes.
# Examples: T=1->1, T=4->3, T=8->7, T=20->8.
_batch_processors_interactive() {
    local t="${1:-1}" p
    [ "$t" -ge 1 ] 2>/dev/null || t=1
    p=$(( t - 1 ))
    [ "$p" -lt 1 ] && p=1
    [ "$p" -gt 8 ] && p=8
    printf '%s' "$p"
}

# _batch_prefix — print the available subset of
#   nice -n <N> ionice -c <class> [taskset -c <cpus>]
# Each tool guarded by `command -v` (missing -> omitted, never a failure).
# Emits nothing when AICLI_BATCH_DISABLE=1.
# AICLI_BATCH_PROFILE=interactive (#825) changes the defaults to nice 10 and
# ionice best-effort 7: the bake still yields to normal work, but a busy host
# no longer starves it. Explicit AICLI_BATCH_NICE / AICLI_BATCH_IONICE win.
_batch_prefix() {
    [ "${AICLI_BATCH_DISABLE:-0}" = "1" ] && { printf ''; return 0; }
    _batch_plan
    local def_nice=19 def_ionice=c3
    if [ "${AICLI_BATCH_PROFILE:-}" = "interactive" ]; then
        # "nice -n" ADDS to the caller's level. The install worker lowers itself to
        # 19 (#150, InstallerService::lowerInstallPriority), so "-n 10" stayed 19
        # (seen on prod02). Interactive means the level 10 itself: step from the
        # caller's level to 10. Only root may step up (a negative step).
        local cur; cur="$(nice 2>/dev/null)"
        [[ "$cur" =~ ^-?[0-9]+$ ]] || cur=0
        def_nice=$(( 10 - cur ))
        if [ "$def_nice" -lt 0 ] && [ "${EUID:-$(id -u 2>/dev/null)}" != "0" ]; then def_nice=0; fi
        def_ionice=c2n7
    fi
    local nice_lvl="${AICLI_BATCH_NICE:-$def_nice}"
    local ionice_spec="${AICLI_BATCH_IONICE:-$def_ionice}"
    local out=""

    if command -v nice >/dev/null 2>&1; then
        out+="nice -n ${nice_lvl} "
    fi
    if command -v ionice >/dev/null 2>&1; then
        # ionice_spec "c3" -> "-c3"; "c2n7" -> "-c2 -n7" support via simple parse.
        local iflags=""
        case "$ionice_spec" in
            c*n*) iflags="-c ${ionice_spec#c}"; iflags="${iflags/n/ -n }" ;;
            c*)   iflags="-c ${ionice_spec#c}" ;;
            *)    iflags="$ionice_spec" ;;
        esac
        out+="ionice ${iflags} "
    fi
    if [ "$_BATCH_PIN" = "yes" ] && [ -n "$_BATCH_CPUS" ] && command -v taskset >/dev/null 2>&1; then
        out+="taskset -c ${_BATCH_CPUS// /,} "
    fi
    # Trim trailing space.
    printf '%s' "${out% }"
}

# _batch_mksquashfs_args <existing_args> — echo existing args, appending
# "-processors <N>" ONLY if not already present and not disabled.
_batch_mksquashfs_args() {
    local existing="${1:-}"
    if [ "${AICLI_BATCH_DISABLE:-0}" = "1" ]; then printf '%s' "$existing"; return 0; fi
    case " $existing " in
        *" -processors "*) printf '%s' "$existing"; return 0 ;;
    esac
    _batch_plan
    # mksquashfs reads every word after "-e" as a path to exclude. Put
    # -processors BEFORE a trailing "-e ..." list, or it becomes two excludes.
    case " $existing " in
        *" -e "*)
            local head="${existing%% -e *}"
            printf '%s -processors %s%s' "$head" "$_BATCH_PROCESSORS" "${existing#"$head"}"
            ;;
        *) printf '%s' "${existing}${existing:+ }-processors ${_BATCH_PROCESSORS}" ;;
    esac
}

# _batch_log_line — one-shot human log describing the resolved plan (stderr).
_batch_log_line() {
    [ "${AICLI_BATCH_DISABLE:-0}" = "1" ] && return 0
    _batch_plan
    local nice_lvl="${AICLI_BATCH_NICE:-19}" ionice_spec="${AICLI_BATCH_IONICE:-c3}"
    if [ "$_BATCH_PIN" = "yes" ]; then
        printf '[batch] ecores=%s pin=yes processors=%s nice=%s ionice=%s\n' \
            "$_BATCH_ECORES" "$_BATCH_PROCESSORS" "$nice_lvl" "$ionice_spec" >&2
    else
        printf '[batch] ecores=none pin=no processors=%s (T=%s) nice=%s ionice=%s\n' \
            "$_BATCH_PROCESSORS" "$_BATCH_T" "$nice_lvl" "$ionice_spec" >&2
    fi
}
