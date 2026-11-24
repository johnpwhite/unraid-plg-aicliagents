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

refuse() {
    echo "codex-remote: this command is not allowed." >&2
    exit 126
}

# Line 1: the verdict word. Line 2 (proxy only, #974): the marker the app expects back, built by the classifier from
# a checked UUID. It is checked again here and printed as data only.
verdict=refused; proxy_marker=""
{ IFS= read -r verdict; IFS= read -r proxy_marker; } < <(php -d display_errors=0 "$CTL" classify 2>/dev/null) || true
[ -n "$verdict" ] || verdict=refused

# The fixed environment of the app-server and the proxy comes from the plugin, never from the client.
load_env() {
    CR_HOME=""; CR_CODEX_HOME=""; CR_BIN=""; CR_CONTROL=""; CR_PHONES=""
    local k v
    while IFS='=' read -r k v; do
        case "$k" in
            HOME) CR_HOME="$v" ;;
            CODEX_HOME) CR_CODEX_HOME="$v" ;;
            BIN) CR_BIN="$v" ;;
            CONTROL) CR_CONTROL="$v" ;;
            PHONES) CR_PHONES="$v" ;;
        esac
    done < <(php -d display_errors=0 "$CTL" env 2>/dev/null)
    [ -n "$CR_HOME" ] && [ -n "$CR_CODEX_HOME" ] && [ -n "$CR_BIN" ] && [ -n "$CR_CONTROL" ] && [ -n "$CR_PHONES" ]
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
        [[ "$proxy_marker" =~ ^__CODEX_REMOTE_PROXY_STDOUT_MARKER_([0-9A-F]{8}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{12})__$ ]] || refuse
        proxy_uuid="${BASH_REMATCH[1]}"
        [ "$#" -eq 2 ] && [ "$1" = "--device" ] || refuse
        device_fingerprint="$2"
        [[ "$device_fingerprint" =~ ^SHA256:[A-Za-z0-9+/]{43}$ ]] || refuse
        proxy_socket="$(php -d display_errors=0 "$CTL" register "$proxy_uuid" "$device_fingerprint" 2>/dev/null)" || refuse
        [[ "$proxy_socket" = "$CR_PHONES"/phone-*.sock && -S "$proxy_socket" ]] || refuse
        # The app prints its marker with no newline (printf %s), and reads it back the same way.
        printf '%s' "$proxy_marker"
        # Record this process (it becomes the proxy through exec) so the stop routine can end it: pid and start time.
        if [ -d "$CR_CONTROL" ] && read -r -a _stat < <(sed 's/^.*) //' "/proc/$$/stat" 2>/dev/null) && [ -n "${_stat[19]:-}" ]; then
            printf '%s %s\n' "$$" "${_stat[19]}" > "$CR_CONTROL/proxy-$$.pid" 2>/dev/null || true
        fi
        run_codex app-server proxy --sock "$proxy_socket"
        ;;
    *)
        refuse
        ;;
esac
