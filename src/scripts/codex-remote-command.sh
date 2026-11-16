#!/bin/bash
# AICliAgents Codex Remote forced command (docs/specs/CODEX_REMOTE_APP.md, #974) - chmod 0755.
#
# Installed as command="..." (with restrict) in authorized_keys for a ChatGPT Remote device key (CodexRemoteService).
# sshd puts the text that the phone sent in SSH_ORIGINAL_COMMAND. That text is UNTRUSTED. This script never runs it,
# never evals it, never passes it to a shell and never prints it. It gives the text to codex-remote-ctl.php, which
# compares it character for character with the captured allowlist and prints ONE verdict word. This script then runs
# a FIXED action for that word. Any other word, an empty word or an error means: refuse.

export PATH=/usr/local/bin:/usr/bin:/bin
umask 077

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
CTL="$HERE/codex-remote-ctl.php"
PROXY_MARKER='__CODEX_REMOTE_PROXY_STDOUT_MARKER_27847FD1-EC29-493A-9C5D-E006E2835AE2__'

refuse() {
    echo "codex-remote: this command is not allowed." >&2
    exit 126
}

verdict="$(php -d display_errors=0 "$CTL" classify 2>/dev/null)" || verdict=refused

# The fixed environment of the app-server and the proxy comes from the plugin, never from the client.
load_env() {
    CR_HOME=""; CR_CODEX_HOME=""; CR_BIN=""; CR_CONTROL=""
    local k v
    while IFS='=' read -r k v; do
        case "$k" in
            HOME) CR_HOME="$v" ;;
            CODEX_HOME) CR_CODEX_HOME="$v" ;;
            BIN) CR_BIN="$v" ;;
            CONTROL) CR_CONTROL="$v" ;;
        esac
    done < <(php -d display_errors=0 "$CTL" env 2>/dev/null)
    [ -n "$CR_HOME" ] && [ -n "$CR_CODEX_HOME" ] && [ -n "$CR_BIN" ] && [ -n "$CR_CONTROL" ]
}

run_codex() {
    exec env -i HOME="$CR_HOME" CODEX_HOME="$CR_CODEX_HOME" PATH=/usr/local/emhttp/plugins/unraid-aicliagents/bin:/usr/local/bin:/usr/bin:/bin LANG=en_US.utf8 "$CR_BIN" "$@"
}

case "$verdict" in
    posix_probe)
        printf '\n__CODEX_REMOTE_POSIX_SHELL_READY__\nLinux\n'
        exit 0
        ;;
    version_probe)
        load_env || refuse
        printf 'Linux\n'
        run_codex --version
        ;;
    server_check)
        php -d display_errors=0 "$CTL" ensure || exit 1
        exit 0
        ;;
    proxy)
        load_env || refuse
        php -d display_errors=0 "$CTL" ensure || exit 1
        printf '%s\n' "$PROXY_MARKER"
        # Record this process (it becomes the proxy through exec) so the stop routine can end it: pid and start time.
        if [ -d "$CR_CONTROL" ] && read -r -a _stat < <(sed 's/^.*) //' "/proc/$$/stat" 2>/dev/null) && [ -n "${_stat[19]:-}" ]; then
            printf '%s %s\n' "$$" "${_stat[19]}" > "$CR_CONTROL/proxy-$$.pid" 2>/dev/null || true
        fi
        run_codex app-server proxy
        ;;
    *)
        refuse
        ;;
esac
