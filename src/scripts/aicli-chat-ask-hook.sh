#!/bin/bash
# The hook that lets a person answer a question of Claude Code in the chat (docs/specs/WEB_CHAT_CLAUDE_QUESTIONS.md, #1559).
# Claude Code runs it on PermissionRequest and shows its own question in the terminal at the same time. The first answer counts.
#
# It saves the question as <id>.json, waits for <id>.answer, and prints that answer. It never decides by itself: any problem, the time
# limit, or a question that is gone ends it with no output, and then only the terminal question counts. No PHP runs while it waits.
{ [ "${AICLI_CHAT_EVENTS:-}" = 1 ] && [[ "${AICLI_SESSION_ID:-}" =~ ^[A-Za-z0-9_-]{1,64}$ ]]; } || exit 0
umask 077
. "$(dirname "${BASH_SOURCE[0]}")/storage/resolve_paths.sh" >/dev/null 2>&1
[ -n "${AICLI_STATE_ROOT:-}" ] || exit 0
root="$AICLI_STATE_ROOT/web-chat-claude-asks"
dir="$root/$AICLI_SESSION_ID"
[ ! -L "$root" ] && mkdir -p "$dir" 2>/dev/null && [ ! -L "$dir" ] || exit 0
id="$(od -An -N16 -tx1 /dev/urandom 2>/dev/null | tr -d ' \n')"
[[ "$id" =~ ^[a-f0-9]{32}$ ]] || exit 0
file="$dir/$id"
trap 'rm -f -- "$file.json" "$file.tmp" "$file.pid" "$file.answer" 2>/dev/null' EXIT
trap 'exit 0' TERM INT HUP
# At most 1 MB. A longer question is cut, so it is no valid text any more, and the chat does not show it.
timeout 5 head -c 1048576 > "$file.tmp" 2>/dev/null || exit 0
echo "$$" > "$file.pid" && mv -f -- "$file.tmp" "$file.json" 2>/dev/null || exit 0
end=$((SECONDS + ${AICLI_CHAT_ASK_SECONDS:-590}))
while [ "$SECONDS" -lt "$end" ]; do
    if [ -s "$file.answer" ] && [ ! -L "$file.answer" ]; then cat -- "$file.answer" 2>/dev/null; exit 0; fi
    # The server removes the question when the terminal answered it. A Claude Code that ended needs no answer.
    [ -e "$file.json" ] && kill -0 "$PPID" 2>/dev/null || exit 0
    sleep 0.4
done
exit 0
