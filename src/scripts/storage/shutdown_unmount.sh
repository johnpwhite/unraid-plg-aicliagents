#!/bin/bash
source "$(dirname "${BASH_SOURCE[0]}")/resolve_paths.sh" || { echo 'resolve_paths.sh missing' >&2; exit 1; }
# shutdown_unmount.sh — the squashfs loop-mount teardown that frees /mnt/cache
# at shutdown, factored out so the shutdown handler can GUARANTEE it runs within
# a reserved slice of the budget (GH #10 / Forgejo #228).
#
# The full stop (stop-plugin.sh) runs under one budget. A shutdown that has to
# bake many dirty home layers can consume that budget before it reaches its own
# unmount step, leaving squashfs loop mounts holding /mnt/cache open and forcing
# an unclean shutdown — the original GitHub #10 report. The shutdown handler now
# caps the main stop and calls this function under a reserved timeout afterwards,
# so the loop teardown is never starved.
#
# Idempotent and scoped to our own paths: an already-unmounted mount and an
# already-detached loop are both no-ops, so running it after stop-plugin.sh's own
# Step 8 (which does the same thing) is harmless. Mirrors stop-plugin.sh 8c/8d.

# Free the individual squashfs loop mounts and detach the loop devices backing our
# .sqsh files. $1 is the mount base (the plugin's own <state root>/mnt). The stop hook
# passes it explicitly; without $1 the function uses ${MOUNT_ROOT}/mnt.
#
# GitHub #44: the stop hook ran this in a `bash -c` child that did not get MOUNT_ROOT
# (it was not exported), so the base became "/mnt" and the loop unmounted every
# mount under /mnt (user shares, pools, disks), lazily when busy. The base must now
# be "<absolute state folder>/mnt": an empty MOUNT_ROOT, "/mnt" itself, a relative
# path or any path that does not end in "/mnt" unmounts nothing (the loop-device
# detach below still runs).
_reserve_unmount_squashfs_loops() {
    local base="${1:-}"
    if [ -z "$base" ] && [ -n "${MOUNT_ROOT:-}" ]; then base="${MOUNT_ROOT}/mnt"; fi
    while [[ "$base" == */ ]]; do base="${base%/}"; done
    case "$base" in
        /mnt) base="" ;;
        /?*/mnt) ;;
        *) base="" ;;
    esac
    if [ -n "$base" ] && [ -d "$base" ]; then
        local mnt
        for mnt in "$base"/*; do
            mountpoint -q "$mnt" 2>/dev/null || continue
            # #512: a real umount first. The lazy detach is the last resort here
            # only, because Unraid must still unmount the pool at shutdown.
            umount "$mnt" 2>/dev/null || { sleep "${AICLI_UMOUNT_RETRY_S:-1}"; umount "$mnt" 2>/dev/null; } \
                || umount -l "$mnt" 2>/dev/null
        done
    fi
    local loop
    for loop in $(losetup -a 2>/dev/null | grep 'unraid-aicliagents' | cut -d: -f1); do
        losetup -d "$loop" 2>/dev/null
    done
}
