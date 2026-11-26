#!/bin/bash
# legacy-secret-service-cleanup.sh — remove the old Secret Service (issue #960).
#
# Older versions ran a private D-Bus session bus and our own keyring daemon for each
# run user. The plugin no longer ships them. This script stops a still-running old
# bus or daemon and removes the old runtime folder. Antigravity CLI keeps its
# sign-in in its own file now.
#
# Safe to run again and again. It ends only a process whose command line is the old
# daemon or the old private bus. It never removes the keyring file in a home
# (<home>/.local/share/aicli-keyring): that file belongs to the person.
# Test seam: AICLI_SECRET_SERVICE_DIR (runtime folder).
_SS_RESOLVER="$(dirname "${BASH_SOURCE[0]}")/../storage/resolve_paths.sh"
[ -f "$_SS_RESOLVER" ] || _SS_RESOLVER="${EMHTTP_DEST:-/usr/local/emhttp/plugins/unraid-aicliagents}/src/scripts/storage/resolve_paths.sh"
source "$_SS_RESOLVER" 2>/dev/null || true

aicli_legacy_secret_service_cleanup() {
    [ -n "${AICLI_SECRET_SERVICE_DIR:-${MOUNT_ROOT:-}}" ] || return 0
    local dir="${AICLI_SECRET_SERVICE_DIR:-${MOUNT_ROOT}/secret-service}"
    local proc=/proc self=$$ d pid cmd n alive
    # The runtime folder of the old feature is the only folder this removes.
    case "$dir" in
        */secret-service) ;;
        *) return 0 ;;
    esac
    # Scan the process list. Do not use pkill -f: it also matches this script.
    local pids=()
    for d in "$proc"/[0-9]*; do
        pid="${d##*/}"
        [ "$pid" = "$self" ] && continue
        cmd="$(tr '\0' ' ' < "$d/cmdline" 2>/dev/null)" || continue
        case "$cmd" in
            */secret-service/secret-service-daemon*) pids+=("$pid") ;;
            *dbus-daemon*--session*"$dir"/*) pids+=("$pid") ;;
            *dbus-daemon*--session*unraid-aicliagents/secret-service/*) pids+=("$pid") ;;
        esac
    done
    if [ "${#pids[@]}" -gt 0 ]; then
        kill -TERM "${pids[@]}" 2>/dev/null || true
        for n in 1 2 3 4 5 6; do
            alive=0
            for pid in "${pids[@]}"; do [ -d "$proc/$pid" ] && alive=1; done
            [ "$alive" = 0 ] && break
            sleep 0.5
        done
        kill -KILL "${pids[@]}" 2>/dev/null || true
    fi
    # Remove the old runtime files (sockets, pid files, logs).
    [ -d "$dir" ] && rm -rf "$dir" 2>/dev/null
    return 0
}

# Run when called as a script. A script that sources this file calls the function itself.
if [ "${BASH_SOURCE[0]}" = "$0" ]; then
    aicli_legacy_secret_service_cleanup
fi
