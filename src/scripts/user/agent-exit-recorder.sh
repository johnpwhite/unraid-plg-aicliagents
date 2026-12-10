#!/bin/bash
# Dynamically sourced by generated session wrappers after every child exit.
# Keeping this outside the generated snapshot lets a hot-swapped plugin improve
# crash diagnostics for already-running workspaces without restarting agents.
aicli_dynamic_record_agent_exit() {
    local _attempt="$1" _rc="$2" _started="$3" _ended _termination="exit"
    _ended=$(date +%s)
    last_launch_duration=$((_ended - _started))
    last_launch_rc="$_rc"
    if [ "$_rc" -ge 129 ] && [ "$_rc" -le 192 ]; then
        local _signal=$((_rc - 128)) _signal_name
        _signal_name=$(kill -l "$_signal" 2>/dev/null || printf 'UNKNOWN')
        _termination="signal ${_signal} (${_signal_name})"
    fi
    # #1191: a failed exit is a WARN, so the default log level (errors and warnings) keeps it.
    local _level_name="INFO" _level_val=2
    if [ "$_rc" -ne 0 ]; then _level_name="WARN"; _level_val=1; fi
    log_aicli "$_level_name" "$_level_val" "Agent process ended: attempt=$_attempt rc=$_rc termination=$_termination duration=${last_launch_duration}s"
    perf_log run.exit "rc=$_rc"
    if [ "$_rc" -ne 0 ]; then _aicli_capture_crash "$_attempt" "$_rc"; fi
    # WORKSPACE_LIFECYCLE_EVENTS.md: tell every open tab the agent process
    # inside this session just ended. The run script exports $BRIDGE_SCRIPT and $ID (#583).
    # The fallbacks use $PLUGIN_SRC and $AICLI_SESSION_ID, which it always exports,
    # so an older run script of a running workspace still works.
    # Best-effort: a missing bridge (e.g. mid-uninstall) must never break the
    # relaunch loop this function runs inside.
    local BRIDGE_SCRIPT="${BRIDGE_SCRIPT:-${PLUGIN_SRC:-}/scripts/log-bridge.php}" ID="${ID:-${AICLI_SESSION_ID:-}}"
    if [ -n "${BRIDGE_SCRIPT:-}" ] && [ -n "${ID:-}" ] && [ -f "$BRIDGE_SCRIPT" ]; then
        # #1191: the event and the exit record carry how long the agent ran and how it ended.
        php "$BRIDGE_SCRIPT" workspace_exited "$ID" "$_rc" "$last_launch_duration" "$_termination" 2>/dev/null || true
        # HARD_STOP_RESILIENCE.md R4: separate call, so the exit event line above is unchanged.
        # A failed start counts: under 3 s, or non-zero before 60 s (the PHP side decides and
        # alerts for Relay actors only). Three failed exits in a row are a launcher give-up.
        if [ "${last_launch_duration:-999}" -lt 3 ] || { [ "$_rc" -ne 0 ] && [ "${last_launch_duration:-999}" -lt 60 ]; }; then
            php "$BRIDGE_SCRIPT" actor_exit_immediate "$ID" "$_rc" "$last_launch_duration" 2>/dev/null || true
        fi
    fi
}
