#!/bin/bash
# aicli-view-start.sh: the host-side start of a hidden view with its own process space (docs/specs/HELPER_SECRET_GUARD.md, I5,
# issue #1130). It runs on the host, as the command that the ensure step waits for.
#
# Why it exists: `unshare --fork` keeps its parent process alive until PID 1 of the new space ends, and PID 1 (the init script)
# must stay as the reaper. So the ensure step cannot wait for `unshare`. This script starts `unshare` in the background, waits for
# the exit code that the init script writes to a fifo, and exits with that exact code.
#
# The background process runs in its OWN session (setsid), so this script can stop all of it as one group. It is stopped when:
#   - nothing is reported for --deadline seconds: exit 124 (the code of `timeout`, which TerminalService::isEnsureTimeout reads);
#   - this script gets TERM, INT or HUP (the ensure timeout): exit 124.
# On the normal path the process is left running: it is the view, and it lives until its last process ends.
#
# Other failure paths, none of them hangs: if the background process ends with a nonzero status before it reports (the guard script
# exits 70, `unshare` fails), this script returns that status. A zero status with no complete result returns 71 so the caller can
# check whether the tmux session is live. A malformed non-empty code returns 70.
#
# #781: every file descriptor above 2 is closed first, so neither this script nor the view (which outlives it) holds a
# descriptor of the caller. The fifo is in a fresh root-only folder (mode 700) and is removed on every exit.
#
# Usage: aicli-view-start.sh [--deadline=<seconds>] [--tmp-base=<folder>] [--exit-file=<file>] -- <unshare command...>
# The init script finds the fifo in AICLI_VIEW_RC_FIFO (set here for the started command only). #1202: with --exit-file the init
# script finds that path in AICLI_VIEW_EXIT_FILE and writes one line with the reason for its exit there (the host reads it and
# logs it). The file must be in a folder that the view binds read-write.
set -u

for _fd in /proc/$$/fd/*; do
    _n=${_fd##*/}
    [[ "$_n" =~ ^[0-9]+$ ]] || continue
    ((_n > 2 && _n != 255)) || continue
    eval "exec $_n>&-" 2>/dev/null
done
unset _fd _n

deadline=50
exit_file=''
tmp_base=${TMPDIR:-/dev/shm}
while (($#)); do
    case "$1" in
        --deadline=*) deadline=${1#--deadline=} ;;
        --tmp-base=*) tmp_base=${1#--tmp-base=} ;;
        --exit-file=*) exit_file=${1#--exit-file=} ;;
        --) shift; break ;;
        *) printf '[aicli-view-start] failed: invalid option: %s\n' "$1" >&2; exit 64 ;;
    esac
    shift
done
[[ "$deadline" =~ ^[0-9]+$ ]] && ((deadline >= 1)) || { printf '[aicli-view-start] failed: the deadline is not a number of seconds\n' >&2; exit 64; }
(($# > 0)) || { printf '[aicli-view-start] failed: the command to start is missing\n' >&2; exit 64; }

umask 077
dir=$(mktemp -d "$tmp_base/aicli-viewrc.XXXXXX") || { printf '[aicli-view-start] failed: cannot make the exit code folder\n' >&2; exit 70; }
chmod 0700 "$dir"
pid=''
cleanup() { exec 3>&-; rm -rf --one-file-system -- "$dir" 2>/dev/null || true; }
trap cleanup EXIT
# Stop the whole group of the background process (it is its own session leader, so its group id is its pid).
stop_child() {
    [[ -n "$pid" ]] || return 0
    kill -KILL -- "-$pid" 2>/dev/null || kill -KILL "$pid" 2>/dev/null || true
}
trap 'stop_child; printf "[aicli-view-start] failed: stopped before the view reported (signal)\n" >&2; exit 124' TERM INT HUP
fifo="$dir/rc"
mkfifo -m 0600 "$fifo" || { printf '[aicli-view-start] failed: cannot make the exit code channel\n' >&2; exit 70; }
# Read-write: the open never blocks, and the read never sees end of file while this script holds it.
exec 3<>"$fifo"

if command -v setsid >/dev/null 2>&1; then
    AICLI_VIEW_RC_FIFO="$fifo" AICLI_VIEW_EXIT_FILE="$exit_file" setsid "$@" 3>&- </dev/null &
else
    AICLI_VIEW_RC_FIFO="$fifo" AICLI_VIEW_EXIT_FILE="$exit_file" "$@" 3>&- </dev/null &
fi
pid=$!

rc=''
partial=''
got_line=0
elapsed=0
process_ended=0
waited=0
child_status=0
while ((elapsed < deadline)); do
    chunk=''
    if read -r -t 1 -u 3 chunk; then
        rc="${partial}${chunk}"
        got_line=1
        break
    fi
    # Bash can return the bytes it read when its timeout expires. Keep them;
    # the next read may return only the newline that completes the code.
    partial="${partial}${chunk}"
    if ! kill -0 "$pid" 2>/dev/null; then
        process_ended=1
        if ((waited == 0)); then
            wait "$pid" 2>/dev/null
            child_status=$?
            waited=1
        fi
        if ((child_status != 0)); then
            printf '[aicli-view-start] failed: the view process ended (exit %s) before it reported an exit code\n' "$child_status" >&2
            exit "$child_status"
        fi
    fi
    elapsed=$((elapsed + 1))
done

if ((got_line == 0)); then
    if ((process_ended == 1)) || ! kill -0 "$pid" 2>/dev/null; then
        if ((waited == 0)); then wait "$pid" 2>/dev/null || true; fi
        printf '[aicli-view-start] no complete exit code arrived within %s seconds; the caller must check for a live session\n' "$deadline" >&2
        exit 71
    fi
    stop_child
    printf '[aicli-view-start] failed: no exit code after %s seconds; the view process was stopped\n' "$deadline" >&2
    exit 124
fi

if [[ -z "$rc" ]]; then
    printf '[aicli-view-start] no complete exit code arrived; the caller must check for a live session\n' >&2
    exit 71
fi
[[ "$rc" =~ ^[0-9]{1,3}$ ]] && ((rc <= 255)) || { printf '[aicli-view-start] failed: the exit code is not valid: %s\n' "$rc" >&2; exit 70; }
exit "$rc"
