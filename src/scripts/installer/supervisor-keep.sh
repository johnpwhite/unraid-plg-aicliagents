#!/bin/bash
# supervisor-keep.sh - #1470: may the installer keep the supervisor that runs now?
#
# Why. The last block of the plugin installer used to stop every supervisor and start a new
# one. The supervisor that the installer itself had started a second earlier was stopped too.
# The new start then waited 10 s for the single-instance lock and gave up (24 Dec 2026).
# The installer now keeps a supervisor that is healthy and runs the code of THIS install.
#
# Usage: supervisor-keep.sh check
#   exit 0 = keep it. The pidfile names a live process. Its command line holds the supervisor
#            script path. Its heartbeat file is fresh. The script file that the process reads
#            (its open file 255) is the real file of the installed generation, and not a
#            deleted or older one.
#   exit 1 = do not keep it (stop it and start a new one, as before). Any doubt gives 1.
# Test seams (environment): AICLI_SUP_PIDFILE, AICLI_SUP_TICKFILE, AICLI_SUP_SCRIPT,
# AICLI_SUP_TICK_BUDGET_S (default 30 s, the same budget as SupervisorService::ensureHealthy).

aicli_supervisor_keepable() {
    local pidfile="${AICLI_SUP_PIDFILE:-/var/run/aicli-supervisor.pid}"
    local tickfile="${AICLI_SUP_TICKFILE:-/var/run/aicli-supervisor.tick}"
    local script="${AICLI_SUP_SCRIPT:-/usr/local/emhttp/plugins/unraid-aicliagents/src/scripts/supervisor/aicli-supervisor.sh}"
    local budget="${AICLI_SUP_TICK_BUDGET_S:-30}"
    local pid cmd real running mtime now age

    case "$budget" in ''|*[!0-9]*) budget=30 ;; esac
    [ -f "$pidfile" ] || return 1
    pid="$(tr -d '[:space:]' < "$pidfile" 2>/dev/null)"
    case "$pid" in ''|*[!0-9]*) return 1 ;; esac
    [ "$pid" -gt 1 ] || return 1
    kill -0 "$pid" 2>/dev/null || return 1

    # The process must be the supervisor daemon (path-anchored, with the "start" argument).
    cmd="$(tr '\0' ' ' < "/proc/$pid/cmdline" 2>/dev/null)"
    case "$cmd" in *"$script start"*) ;; *) return 1 ;; esac

    # The heartbeat must be fresh.
    [ -f "$tickfile" ] || return 1
    mtime="$(stat -c %Y "$tickfile" 2>/dev/null)" || return 1
    now="$(date +%s)"
    age=$((now - mtime))
    [ "$age" -le "$budget" ] || return 1

    # The code must be the installed code. A generation is a folder; the plugin path is a link to
    # the active one. The running bash holds its script open as file 255, and that link names the
    # real file. A replaced or removed script ends in " (deleted)". Any other folder is old code.
    real="$(readlink -f "$script" 2>/dev/null)"
    [ -n "$real" ] && [ -f "$real" ] || return 1
    running="$(readlink "/proc/$pid/fd/255" 2>/dev/null)"
    [ -n "$running" ] || return 1
    [ "$running" = "$real" ] || return 1
    return 0
}

# Sourcing this file (tests) loads the function and stops here.
if [ "${BASH_SOURCE[0]}" != "$0" ]; then
    return 0
fi

case "${1:-}" in
    check) aicli_supervisor_keepable; exit $? ;;
    *) echo "usage: supervisor-keep.sh check" >&2; exit 2 ;;
esac
