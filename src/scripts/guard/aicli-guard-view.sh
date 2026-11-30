#!/bin/bash
# aicli-guard-view.sh: the hidden view of a helper workspace (docs/specs/SHFS_RECURSIVE_READ_GUARD.md, layer 1, issue #972).
# It runs as root INSIDE a new private mount space (the caller uses `unshare --mount=<file>`), then starts the command.
#
# Steps:
#   1. Every mount becomes rprivate: a later host mount does not appear here.
#   2. Each path to bind back (--bind=<ro|rw>|<source>|<target>) is staged first: the source is bound to a staging folder.
#      The source is a pool folder for a pool-only share, else the share path itself.
#   3. An empty tmpfs (mode 755) covers each guarded root (--cover=<root>). A root that is not a folder is skipped.
#   4. The folder chain of each target is made in the tmpfs and the staged path is moved onto it. A "ro" bind is remounted
#      read-only. Each tmpfs is then remounted read-only.
#   5. Each --hide=<folder> gets an empty read-only tmpfs (ssh keys). Each --mask=<path> gets an empty read-only view;
#      directories use an empty tmpfs and files use an empty file from a tmpfs.
#   6. Check with findmnt: each cover and mask is read-only, and each bound target has the type of its source.
#      A failed check stops the start (the command never runs; exit 70, the reason on stderr).
#   7. The capabilities of --drop-caps leave the bounding set and no-new-privileges is set (setpriv), then the command runs.
#      Without that, root in the view could umount the cover or enter the host with nsenter or /proc/1/root.
#      #998: the caller also drops raw disk reads, device nodes, reboot, the clock, the network set-up and file
#      capabilities, and binds the system folders (/boot, /etc/cron.d, /var/spool/cron, /usr/local/emhttp) read-only onto
#      themselves (a bind outside the covered roots), with the plugin's flash folder back read-write and its boot-time files
#      read-only. A deeper bind is mounted later, so the order of the --bind options is the mount order.
#
# What this view does NOT stop (docs/specs/SHFS_RECURSIVE_READ_GUARD.md, "What each layer can and cannot stop"): the
# process is still root. It guards against mistakes and honest agents. The restricted run (a non-root user) is the one
# real boundary.
#
# Process space (HELPER_SECRET_GUARD.md I5, #1130): with --init=<script> this script is PID 1 of a new PID namespace (the host
# started it with `unshare --mount=<file> --pid=<file> --fork --mount-proc=/proc`, through aicli-view-start.sh). Step 8 then
# ends with `exec` of setpriv (the capability drop) and then of the init script, which keeps PID 1 with the same drop, runs the command as its child, reports the exit
# code to the caller and stays as the reaper of the space. The process is then blind to every process outside its view.
# The host translates the pids that tmux reports with ProcessManager::localPidForPane.
#
# Usage: aicli-guard-view.sh [--cover=<root>]... [--bind=<ro|rw>|<source>|<target>]... [--hide=<folder>]... [--mask=<path>]... [--mask-soft=<path>]...
#        [--setpriv=<path> --drop-caps=<-cap,-cap,...>] [--stage-base=<folder>] [--allow-no-cover] [--init=<script>] -- <command...>
set -euo pipefail
umask 022

covers=()
binds=()
hides=()
masks=()
soft_masks=()
setpriv_bin=''
drop_caps=''
stage_base='/dev/shm'
mask_stage=''
allow_no_cover=0
init_script=''

cleanup_mask_stage() {
    if [[ -n "$mask_stage" ]]; then rm -rf --one-file-system -- "$mask_stage" 2>/dev/null || true; fi
}
trap cleanup_mask_stage EXIT

log() { printf '[aicli-guard-view] %s\n' "$*" >&2; }
fail() { log "failed: $*"; exit 70; }
safe_path() { [[ "$1" == /* && "$1" != *'/../'* && "$1" != */.. && "$1" != *'//'* && "$1" != '/' && ! "$1" =~ [[:cntrl:]] && "$1" != *'|'* ]]; }

while (($#)); do
    case "$1" in
        --cover=*) covers+=("${1#--cover=}") ;;
        --bind=*) binds+=("${1#--bind=}") ;;
        --hide=*) hides+=("${1#--hide=}") ;;
        --mask=*) masks+=("${1#--mask=}"); soft_masks+=(0) ;;
        --mask-soft=*) masks+=("${1#--mask-soft=}"); soft_masks+=(1) ;;
        --setpriv=*) setpriv_bin=${1#--setpriv=} ;;
        --drop-caps=*) drop_caps=${1#--drop-caps=} ;;
        --stage-base=*) stage_base=${1#--stage-base=} ;;
        --allow-no-cover) allow_no_cover=1 ;;
        --init=*) init_script=${1#--init=} ;;
        --) shift; break ;;
        *) printf '[aicli-guard-view] invalid option: %s\n' "$1" >&2; exit 64 ;;
    esac
    shift
done
(($# > 0)) || fail 'the command to start is missing'
if [[ -n "$init_script" ]]; then safe_path "$init_script" || fail "the init script is not a safe path: $init_script"; fi
for c in "${covers[@]}"; do safe_path "$c" || fail "a root to cover is not a safe path: $c"; done
for h in "${hides[@]}"; do safe_path "$h" || fail "a folder to hide is not a safe path: $h"; done
for m in "${masks[@]}"; do safe_path "$m" || fail "a credential path to mask is not a safe path: $m"; done
# --allow-no-cover: the share view is off, so the binds are only system folders and secret copies. Each target must exist (checked below).
if ((${#covers[@]} == 0)) && ((${#binds[@]} > 0)) && ((allow_no_cover == 0)); then fail 'no guarded root to cover'; fi

modes=(); sources=(); targets=(); types=()
for entry in "${binds[@]}"; do
    mode=${entry%%|*}; rest=${entry#*|}
    src=${rest%%|*}; dst=${rest#*|}
    [[ "$mode" == ro || "$mode" == rw ]] || fail "a bind has no valid mode: $entry"
    safe_path "$src" || fail "a bind source is not a safe path: $src"
    safe_path "$dst" || fail "a bind target is not a safe path: $dst"
    modes+=("$mode"); sources+=("$src"); targets+=("$dst")
done
for h in "${hides[@]}"; do safe_path "$h" || fail "a folder to hide is not a safe path: $h"; done

mount --make-rprivate / || fail 'could not make the mount tree private'

# The type of the mount that holds a path: the TOP one. Mounts can be stacked on one point (Unraid mounts /usr twice:
# squashfs, then an overlay on top; findmnt --target lists both, bottom first). The bind takes the top mount, so the
# final check compares with the last line (#998: with the first line, a read-only bind of /usr/local/emhttp failed the start).
source_type() { local out; out=$(timeout 10 findmnt -n -r -o FSTYPE --target "$1" 2>/dev/null) || true; printf '%s\n' "${out##*$'\n'}"; }

# ---- 2. Stage the sources before the roots are covered ----
stage=''
if ((${#sources[@]} > 0)); then
    stage=$(mktemp -d "$stage_base/aicli-gview.XXXXXX") || fail 'could not make the staging folder'
    chmod 0700 "$stage"
    for i in "${!sources[@]}"; do
        src=${sources[$i]}
        # A network path may be dead: the check is bounded.
        timeout 10 stat -- "$src" >/dev/null 2>&1 || fail "a path to bind does not exist or does not answer: $src"
        types[$i]=$(source_type "$src")
        [[ -n "${types[$i]}" ]] || fail "the file system type of a path to bind is unknown: $src"
        if [[ -d "$src" ]]; then mkdir "$stage/$i"; else : > "$stage/$i"; fi
        mount --rbind "$src" "$stage/$i" || fail "could not keep a path to bind: $src"
    done
fi

# ---- 3. Cover each guarded root with an empty tmpfs ----
covered=()
for c in "${covers[@]}"; do
    [[ -d "$c" ]] || continue
    mount -t tmpfs -o mode=0755,size=4m,nosuid,nodev tmpfs "$c" || fail "could not cover the guarded root: $c"
    covered+=("$c")
done
if ((${#covers[@]} > 0)) && ((${#covered[@]} == 0)); then fail 'no guarded root exists to cover'; fi

# ---- 4. Rebuild the folder chains and move the staged paths back ----
for i in "${!sources[@]}"; do
    dst=${targets[$i]}
    inside=0
    for c in "${covered[@]}"; do [[ "$dst" == "$c"/* ]] && inside=1; done
    if ((inside)); then
        # Under a covered root: a parent that an earlier bind brought already holds the target; else make the chain in the tmpfs.
        if [[ ! -e "$dst" ]]; then
            mkdir -p -- "$(dirname -- "$dst")" || fail "could not make the folder chain of: $dst"
            if [[ -d "$stage/$i" ]]; then mkdir -- "$dst" || fail "could not make the target: $dst"; else : > "$dst" || fail "could not make the target file: $dst"; fi
        fi
    else
        [[ -e "$dst" ]] || fail "a bind target outside the covered roots is missing: $dst"
    fi
    mount --move "$stage/$i" "$dst" || fail "could not bind back: $dst"
    if [[ "${modes[$i]}" == ro ]]; then
        mount -o remount,bind,ro -- "$dst" || fail "could not make a bound path read-only: $dst"
    fi
done
if [[ -n "$stage" ]]; then rm -rf --one-file-system -- "$stage" 2>/dev/null || true; fi
for c in "${covered[@]}"; do
    mount -o remount,bind,ro -- "$c" || fail "could not make the cover read-only: $c"
done

# ---- 5. Hide the ssh keys ----
hidden=()
for h in "${hides[@]}"; do
    [[ -d "$h" ]] || continue
    mount -t tmpfs -o ro,mode=0700,size=64k,nosuid,nodev,noexec tmpfs "$h" || fail "could not hide: $h"
    hidden+=("$h")
done

# ---- 6. Mask credential paths ----
masked=()
mask_types=()
if ((${#masks[@]} > 0)); then
    mask_stage=$(mktemp -d "$stage_base/aicli-gview-mask.XXXXXX") || fail 'could not make the credential-mask staging folder'
    chmod 0700 "$mask_stage"
    for i in "${!masks[@]}"; do
        m=${masks[$i]}
        if [[ ! -e "$m" && "${soft_masks[$i]}" == 1 && ! -L "$m" ]]; then
            # --mask-soft: a run script of another workspace can be removed between the plan and the mount. Skip it.
            continue
        fi
        if [[ ! -e "$m" ]]; then
            under_cover=0
            for c in "${covered[@]}"; do [[ "$m" == "$c"/* ]] && under_cover=1; done
            if ((under_cover)) && [[ ! -L "$m" ]]; then continue; fi
            fail "a credential path changed or disappeared before masking: $m"
        fi
        [[ ! -L "$m" ]] || fail "a credential path changed to a link before masking: $m"
        mask_type=''
        if [[ -d "$m" ]]; then
            mount -t tmpfs -o ro,mode=000,size=64k,nosuid,nodev,noexec tmpfs "$m" || fail "could not mask the credential folder: $m"
            mask_type='folder'
        elif [[ -f "$m" || -S "$m" ]]; then
            : > "$mask_stage/$i" || fail "could not make an empty credential mask for: $m"
            chmod 000 "$mask_stage/$i" || fail "could not make the credential mask unreadable: $m"
            mount --bind "$mask_stage/$i" "$m" || fail "could not mask the credential file: $m"
            mount -o remount,bind,ro -- "$m" || fail "could not make the credential mask read-only: $m"
            mask_type='file'
        else
            fail "a credential path is not a regular file, a socket or a folder: $m"
        fi
        masked+=("$m")
        mask_types+=("$mask_type")
    done
fi
if [[ -n "$mask_stage" ]]; then rm -rf --one-file-system -- "$mask_stage" 2>/dev/null || true; fi

# ---- 7. Check the result ----
# A path can hold several stacked mounts (Unraid mounts its own small tmpfs at /mnt/remotes; the cover goes on top).
# findmnt -M lists them bottom first, so the LAST line is the mount the view sees (esp-teddy report, 14 Nov 2026).
top_mount() { local out; out=$(findmnt -n -r -o "$1" -M "$2" 2>&1) || return 1; printf '%s\n' "${out##*$'\n'}"; }
for c in "${covered[@]}"; do
    line=$(top_mount FSTYPE,OPTIONS "$c") || fail "the cover is not a mount point: $c"
    ft=${line%% *}; opts=${line#* }
    [[ "$ft" == tmpfs && ",$opts," == *,ro,* ]] || fail "the cover is not a read-only tmpfs: $c ($line)"
done
for i in "${!targets[@]}"; do
    dst=${targets[$i]}
    mask_wins=0
    for m in "${masked[@]}"; do
        if [[ "$dst" == "$m" || "$dst" == "$m/"* ]]; then mask_wins=1; break; fi
    done
    # A later credential mask hides this bind target. The mask checks below verify the visible mount and its contents.
    if ((mask_wins)); then continue; fi
    line=$(top_mount FSTYPE,OPTIONS "$dst") || fail "a bound path is not a mount point: $dst"
    ft=${line%% *}; opts=${line#* }
    [[ "$ft" == "${types[$i]}" ]] || fail "a bound path has the type $ft, not the type ${types[$i]} of its source: $dst"
    if [[ "${modes[$i]}" == ro ]]; then [[ ",$opts," == *,ro,* ]] || fail "a read-only bound path is writable: $dst"; fi
done
for h in "${hidden[@]}"; do
    ft=$(top_mount FSTYPE "$h") || fail "a hidden folder is not a mount point: $h"
    [[ "$ft" == tmpfs ]] || fail "a hidden folder is not a tmpfs: $h"
done
for i in "${!masked[@]}"; do
    m=${masked[$i]}
    line=$(top_mount FSTYPE,OPTIONS "$m") || fail "a credential path is not a mount point: $m"
    ft=${line%% *}; opts=${line#* }
    [[ "$ft" == tmpfs && ",$opts," == *,ro,* ]] || fail "a credential path is not an empty read-only tmpfs view: $m ($line)"
    if [[ "${mask_types[$i]}" == folder ]]; then
        [[ -z "$(find "$m" -mindepth 1 -maxdepth 1 -print -quit 2>/dev/null)" ]] || fail "a masked credential folder is not empty: $m"
    else
        [[ -f "$m" && ! -s "$m" ]] || fail "a masked credential file is not empty: $m"
    fi
done
log "ready: covered=${#covered[@]} bound=${#targets[@]} hidden=${#hidden[@]} masked=${#masked[@]}"

# ---- 8. Drop the capabilities, set no-new-privileges, start the command ----
# With --init the init script is the program that setpriv starts, and the command is its child. So PID 1 of the new space (this
# process keeps PID 1 through both exec calls) has the same capability drop and no-new-privileges as the command (#1130).
if [[ -n "$init_script" ]]; then [[ -r "$init_script" ]] || fail 'the init script is missing'; fi
if [[ -n "$setpriv_bin" ]]; then
    [[ -x "$setpriv_bin" ]] || fail 'setpriv is missing'
    [[ -n "$drop_caps" && "$drop_caps" =~ ^(-[a-z_]+)(,-[a-z_]+)*$ ]] || fail 'the capability list is not valid'
    if [[ -n "$init_script" ]]; then exec "$setpriv_bin" --no-new-privs --bounding-set="$drop_caps" -- /bin/bash "$init_script" -- "$@"; fi
    exec "$setpriv_bin" --no-new-privs --bounding-set="$drop_caps" -- "$@"
fi
if [[ -n "$init_script" ]]; then exec /bin/bash "$init_script" -- "$@"; fi
exec "$@"
