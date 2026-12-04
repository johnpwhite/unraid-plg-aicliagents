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
# Other failure paths, none of them hangs: if the background process ends before it reports (the guard script exits 70,
# `unshare` fails, the init script dies), this script exits with that code (70 when it is 0) and a reason on stderr.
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
elapsed=0
while :; do
    if read -r -t 1 -u 3 rc; then break; fi
    rc=''
    if ! kill -0 "$pid" 2>/dev/null; then
        # The process ended. A code that was written just before is still in the fifo.
        if read -r -t 1 -u 3 rc; then break; fi
        rc=''
        wait "$pid" 2>/dev/null
        st=$?
        ((st == 0)) && st=70
        printf '[aicli-view-start] failed: the view process ended (exit %s) before it reported an exit code\n' "$st" >&2
        exit "$st"
    fi
    elapsed=$((elapsed + 1))
    if ((elapsed >= deadline)); then
        stop_child
        printf '[aicli-view-start] failed: no exit code after %s seconds; the view process was stopped\n' "$deadline" >&2
        exit 124
    fi
done

[[ "$rc" =~ ^[0-9]{1,3}$ ]] && ((rc <= 255)) || { printf '[aicli-view-start] failed: the exit code is not valid: %s\n' "$rc" >&2; exit 70; }
exit "$rc"
