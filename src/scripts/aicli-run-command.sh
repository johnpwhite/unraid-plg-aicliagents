#!/bin/bash
# Close root-owned control descriptors before the restricted command starts.
set -euo pipefail
# CI test switch: a non-root process honours it; root honours it only with the CI marker file (a root-owned regular file that production never has).
if [[ "${AICLI_TEST_TMP:-}" == 1 ]] && ((EUID == 0)) && ! [[ -f /run/aicli-ci-test-marker && ! -L /run/aicli-ci-test-marker && -O /run/aicli-ci-test-marker ]]; then
    unset AICLI_TEST_TMP
    printf "%s\n" "aicli-run-command: the test switch is ignored for root without the CI marker" >&2
fi
run_uid=${1:-}
run_gid=${2:-}
shift 2 || true
[[ "$run_uid" =~ ^[0-9]+$ && "$run_uid" -ge 1000 && "$run_gid" == 100 ]] || exit 64
[[ "${1:-}" == -- ]] || exit 64
shift
exec >/dev/null 2>&1
for entry in /proc/$$/fd/*; do
    fd=${entry##*/}
    [[ "$fd" =~ ^[0-9]+$ ]] || continue
    ((fd > 2)) || continue
    eval "exec ${fd}>&-"
done
(($# > 0)) || exit 64
if [[ "${AICLI_TEST_TMP:-0}" == 1 ]]; then exec "$@"; fi

# This persistent namespace maps only its root identity to the run user's host
# UID and GID. Do not accept a mapping for host root: its capabilities would
# then bypass DAC checks on host-root-owned files.
uid_map=$(</proc/self/uid_map)
gid_map=$(</proc/self/gid_map)
[[ "$uid_map" =~ ^[[:space:]]*0[[:space:]]+"$run_uid"[[:space:]]+1[[:space:]]*$ ]] || exit 70
[[ "$gid_map" =~ ^[[:space:]]*0[[:space:]]+"$run_gid"[[:space:]]+1[[:space:]]*$ ]] || exit 70

# Create the one child user namespace as the mapped run user. It consumes the
# per-user slot left by max_user_namespaces=1 in the parent view. The agent
# cannot raise that parent limit or return to the parent user namespace.
# The bounding set is dropped INSIDE the child namespace (#1041). A process whose
# bounding set is empty gets no capabilities in a user namespace that it creates,
# so it cannot write that namespace's UID map (Linux 6.12: "write failed
# /proc/self/uid_map: Operation not permitted"). --keep-caps keeps the
# capabilities of the new namespace across the next exec; that setpriv then
# drops the bounding, inheritable and ambient sets, so the command starts with
# every capability set empty. The outer setpriv clears the groups and sets
# no-new-privileges before the namespace exists. unshare runs without --fork: it
# enters the new namespace itself, so no process with capabilities in the view
# waits beside the command.
#
# /proc (#1042): the view makes /proc read-only (the run user owns the view's
# namespaces, so a writable /proc would let it change their settings). unshare
# writes the child's UID and GID maps through /proc/self, so /proc is writable
# for that one step only: a root helper waits until the child has its maps,
# makes /proc read-only again and tells the child. The child checks the mount
# table itself and starts the command only when /proc is read-only.
proc_opts='hidepid=2,nosuid,nodev,noexec'
mount -o "remount,rw,$proc_opts" -- /proc || exit 70
hs_dir=$(mktemp -d /tmp/.aicli-launch.XXXXXX) || exit 70
mkfifo -m 0600 "$hs_dir/mapped" "$hs_dir/ro" || exit 70
# Read-write opens never block, and the open descriptors keep the pipes after the folder is gone.
exec {mapped_fd}<>"$hs_dir/mapped" {ro_fd}<>"$hs_dir/ro"
rm -rf --one-file-system -- "$hs_dir"
(
    # Make /proc read-only again also when the child never reports (it then does not start the command).
    read -r -t 30 _ <&"$mapped_fd" || true
    if mount -o "remount,ro,$proc_opts" -- /proc; then printf 'ro\n' >&"$ro_fd"; else printf 'failed\n' >&"$ro_fd"; fi
) &
exec /usr/bin/setpriv --clear-groups --no-new-privs -- \
    /usr/bin/unshare --user --map-user="$run_uid" --map-group="$run_gid" --keep-caps \
    /usr/bin/setpriv --bounding-set=-all --inh-caps=-all --ambient-caps=-all -- \
        /bin/bash -c '
set -euo pipefail
mapped_fd=$1 ro_fd=$2
shift 2
printf "mapped\n" >&"$mapped_fd"
answer=""
read -r -t 30 answer <&"$ro_fd" || exit 70
eval "exec ${mapped_fd}>&- ${ro_fd}<&-"
[[ "$answer" == ro ]] || exit 70
# The topmost /proc mount in this mount space must be read-only (field 6: the mount options; the last field: the
# superblock options).
awk '"'"'$5 == "/proc" { o = $6 "," $NF } END { exit !(o ~ /(^|,)ro(,|$)/) }'"'"' /proc/self/mountinfo || exit 70
if /usr/bin/unshare --user --fork /bin/true >/dev/null 2>&1; then exit 70; fi
# The bounding, inheritable and ambient sets are empty here, and the mapped run
# user has no effective or permitted capabilities. Keep no-new-privs on command.
exec /usr/bin/setpriv --no-new-privs -- "$@"
' aicli-run-command-inside "$mapped_fd" "$ro_fd" "$@"
