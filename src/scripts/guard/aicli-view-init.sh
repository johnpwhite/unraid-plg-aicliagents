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
#   5. It exits when no live process has it as parent for N checks in a row (AICLI_VIEW_INIT_EMPTY_CHECKS, default 5; #1202). Before it
#      exits it writes one line with the reason to AICLI_VIEW_EXIT_FILE (a file the host reads and logs at WARN). The kernel then
#      ends the space.
#
# Usage: aicli-view-init.sh -- <command...>
# Test seams (environment): AICLI_VIEW_INIT_POLL = seconds between two checks (default 1), AICLI_VIEW_INIT_PROC = the /proc folder,
# AICLI_VIEW_INIT_EMPTY_CHECKS = the number of empty checks in a row before the exit (default 5).
# AICLI_VIEW_EXIT_FILE = the file for the exit line (set by aicli-view-start.sh from --exit-file; the folder of the own tmux server
# of the workspace, which the view binds read-write and the host can read). The variable is not passed on to the command.
set -u

# #781: no inherited descriptor above 2 stays open in PID 1 (fd 255 is the one that Bash reads this script from).
for _fd in /proc/$$/fd/*; do
    _n=${_fd##*/}
    [[ "$_n" =~ ^[0-9]+$ ]] || continue
    ((_n > 2 && _n != 255)) || continue
    eval "exec $_n>&-" 2>/dev/null
done
unset _fd _n

rc_fifo=${AICLI_VIEW_RC_FIFO:-}
unset AICLI_VIEW_RC_FIFO
exit_file=${AICLI_VIEW_EXIT_FILE:-}
unset AICLI_VIEW_EXIT_FILE
# One line for the host. Best effort: a file that cannot be written never changes the exit. The file sits in a folder that the view
# can write, so a helper may put a FIFO or a link there: the line is written only to a regular file that is not a link (an open of a
# FIFO would block PID 1 for ever).
note() {
    [[ -n "$exit_file" ]] || return 0
    if [[ -e "$exit_file" || -L "$exit_file" ]]; then
        [[ -f "$exit_file" && ! -L "$exit_file" ]] || return 0
    fi
    printf '%s %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ 2>/dev/null)" "$1" >> "$exit_file" 2>/dev/null || true
}

# Report one numeric result even when an early check or a signal ends this
# script. The host keeps the FIFO open while it waits for this complete line.
rc_open=0
rc_written=0
rc_writing=0
pending_signal=''
dispatch_rc_signal() {
    local signal="$pending_signal"
    pending_signal=''
    [[ -n "$signal" ]] || return 0
    note "init-exit: reason=signal_$signal empty_checks=${empty:-0} last_children=${last:-0} child_rc=${rc:-0}"
    case "$signal" in TERM) exit 143 ;; INT) exit 130 ;; HUP) exit 129 ;; esac
}
defer_rc_signal() {
    local signal="$1"
    if ((rc_writing == 1)); then
        pending_signal="$signal"
        return 0
    fi
    case "$signal" in TERM) exit 143 ;; INT) exit 130 ;; HUP) exit 129 ;; esac
}
write_rc() {
    local code="${1:-70}"
    ((rc_open == 1 && rc_written == 0)) || return 0
    [[ "$code" =~ ^[0-9]{1,3}$ ]] || code=70
    # The TERM trap can run between printf and the next shell command. Mark
    # the write in progress first so the trap cannot start a second write.
    rc_writing=1
    rc_written=1
    if printf '%s\n' "$code" >&9 2>/dev/null; then
        rc_writing=0
        dispatch_rc_signal
        return 0
    fi
    rc_written=0
    rc_writing=0
    dispatch_rc_signal
    return 1
}
on_exit() {
    local status=$?
    write_rc "$status"
}
trap on_exit EXIT
trap 'defer_rc_signal TERM' TERM
trap 'defer_rc_signal INT' INT
trap 'defer_rc_signal HUP' HUP

poll=${AICLI_VIEW_INIT_POLL:-1}
proc=${AICLI_VIEW_INIT_PROC:-/proc}

# Open read-write: this never blocks, also when the reader is not there yet.
if [[ -n "$rc_fifo" ]]; then
    exec 9<>"$rc_fifo" || { printf '[aicli-view-init] failed: cannot open the exit code channel\n' >&2; exit 70; }
    rc_open=1
fi

[[ "${1:-}" == '--' ]] && shift
if (($# == 0)); then
    printf '[aicli-view-init] failed: the command to start is missing\n' >&2
    exit 64
fi

# Plain background job, no stdin, and not the exit code channel.
"$@" 9>&- </dev/null &
child=$!
# A stop signal goes to the child (PID 1 ignores a signal that has no handler). The variable is emptied when the child has
# ended, so a late signal never reaches a pid that was used again (and never `kill 0`, which would signal a whole group).
# #1202: while the command child lives, a stop signal goes to the child (the init script then reaps and ends by its own rules). When the
# child has ended, there is nothing to forward to: the signal ends the init script, with its reason in the exit file. (It used to
# forward to an empty child and keep running, and such a process could only be stopped with SIGKILL.)
on_signal() {
    if ((rc_writing == 1)); then
        pending_signal="$1"
        return 0
    fi
    if [[ -n "${child:-}" ]]; then
        note "init-signal: a stop signal ($1) reached the init script; it was passed to the command"
        kill -TERM "$child" 2>/dev/null
        return 0
    fi
    note "init-exit: reason=signal_$1 empty_checks=${empty:-0} last_children=${last:-0} child_rc=${rc:-0}"
    exit 0
}
# Only TERM ends the init script after its command has ended. Any process of the space can send HUP or INT to PID 1, so those two are
# ignored on purpose (an explicit ignore: it holds also where this script is not PID 1).
trap 'on_signal TERM' TERM
trap '' INT HUP

rc=0
while :; do
    wait "$child"
    rc=$?
    # wait also returns when a trapped signal arrives: then the child can still be alive.
    kill -0 "$child" 2>/dev/null || break
done
child=''

if [[ -n "$rc_fifo" ]]; then
    if write_rc "$rc"; then
        exec 9>&-
        rc_open=0
    fi
fi

# Sets CHILD_N to the number of live processes that have this process as their parent. It runs in the CURRENT shell: a command
# substitution would fork a subshell, and that subshell is itself a child of this process, so the count would never be below 1 and the
# init script would never exit (#1202, review). A zombie does not count.
# The parent is read from the PPid: line of the status file, which no process name can fake (the first line of the stat file holds the
# name, and a name can hold a newline).
child_count() {
    local self=$$ f key value state ppid n=0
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
        [[ "$ppid" == "$self" ]] && n=$((n + 1))
    done
    CHILD_N=$n
}

# #1202: one empty check is not the end. A busy host can make one scan miss the tmux server, and PID 1 that exits ends the whole
# space with all its processes, with no trace. The script exits only after N empty checks in a row (default 5, about 5 seconds).
# Before it exits it writes one line with the reason to the exit file (AICLI_VIEW_EXIT_FILE; the host reads it and logs it).
empty_limit=${AICLI_VIEW_INIT_EMPTY_CHECKS:-5}
[[ "$empty_limit" =~ ^[0-9]+$ ]] && ((empty_limit >= 1)) || empty_limit=5
empty=0
last=0
while :; do
    child_count
    n=$CHILD_N
    if ((n > 0)); then
        empty=0
        last=$n
    else
        empty=$((empty + 1))
        if ((empty >= empty_limit)); then
            note "init-exit: reason=no_children empty_checks=$empty last_children=$last child_rc=$rc"
            exit 0
        fi
    fi
    sleep "$poll"
done
