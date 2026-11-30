#!/bin/bash
# aicli-view-init.sh: PID 1 of the private process space of a hidden view (docs/specs/HELPER_SECRET_GUARD.md, I5, issue #1130).
# aicli-guard-view.sh ends with `setpriv ... -- bash aicli-view-init.sh -- <command>` (an exec chain), so this script keeps PID 1 of
# the new PID namespace and runs with the same capability drop and no-new-privileges as the command. It needs no capability.
#
# What it does:
#   1. It closes every inherited file descriptor above 2 (#781: a descriptor that PID 1 keeps would live as long as the view).
#   2. It runs the command (`bash -c <ensure command>`) as its child.
#   3. When that child ends, it writes the exact exit code to the file given in AICLI_VIEW_RC_FIFO (a fifo that the host-side
#      start script aicli-view-start.sh reads). That releases the caller. The variable is not passed on to the child.
#   4. It stays as the reaper of the space: the tmux server starts as a daemon, so the kernel gives its processes to PID 1 as
#      orphans. Bash reaps every child that ends, also an orphan.
#   5. It exits when no live process has it as parent. The kernel then ends the space.
#
# Usage: aicli-view-init.sh -- <command...>
# Test seams (environment): AICLI_VIEW_INIT_POLL = seconds between two checks (default 1), AICLI_VIEW_INIT_PROC = the /proc folder.
set -u

# #781: no inherited descriptor above 2 stays open in PID 1 (fd 255 is the one that Bash reads this script from).
for _fd in /proc/$$/fd/*; do
    _n=${_fd##*/}
    [[ "$_n" =~ ^[0-9]+$ ]] || continue
    ((_n > 2 && _n != 255)) || continue
    eval "exec $_n>&-" 2>/dev/null
done
unset _fd _n

[[ "${1:-}" == '--' ]] && shift
if (($# == 0)); then
    printf '[aicli-view-init] failed: the command to start is missing\n' >&2
    exit 64
fi

rc_fifo=${AICLI_VIEW_RC_FIFO:-}
unset AICLI_VIEW_RC_FIFO
poll=${AICLI_VIEW_INIT_POLL:-1}
proc=${AICLI_VIEW_INIT_PROC:-/proc}

# Open read-write: this never blocks, also when the reader is not there yet.
if [[ -n "$rc_fifo" ]]; then
    exec 9<>"$rc_fifo" || { printf '[aicli-view-init] failed: cannot open the exit code channel\n' >&2; exit 70; }
fi

# Plain background job, no stdin, and not the exit code channel.
"$@" 9>&- </dev/null &
child=$!
# A stop signal goes to the child (PID 1 ignores a signal that has no handler). The variable is emptied when the child has
# ended, so a late signal never reaches a pid that was used again (and never `kill 0`, which would signal a whole group).
trap '[[ -n "$child" ]] && kill -TERM "$child" 2>/dev/null' TERM INT HUP

rc=0
while :; do
    wait "$child"
    rc=$?
    # wait also returns when a trapped signal arrives: then the child can still be alive.
    kill -0 "$child" 2>/dev/null || break
done
child=''

if [[ -n "$rc_fifo" ]]; then
    printf '%s\n' "$rc" >&9
    exec 9>&-
fi

# True when a live process has this process as its parent. The parent is read from the PPid: line of the status file, which no
# process name can fake (the first line of the stat file holds the name, and a name can hold a newline). A zombie does not count.
has_children() {
    local self=$$ f key value state ppid
    for f in "$proc"/[0-9]*/status; do
        [[ -r "$f" ]] || continue
        state=''; ppid=''
        while read -r key value; do
            case "$key" in
                State:) state=${value%% *} ;;
                PPid:) ppid=$value ;;
            esac
        done < "$f" 2>/dev/null
        [[ "$state" == Z ]] && continue
        [[ "$ppid" == "$self" ]] && return 0
    done
    return 1
}

while :; do
    has_children || exit 0
    sleep "$poll"
done
