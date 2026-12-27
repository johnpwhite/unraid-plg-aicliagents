#!/bin/bash
source "$(dirname "${BASH_SOURCE[0]}")/../storage/resolve_paths.sh" || { echo 'resolve_paths.sh missing' >&2; exit 1; }
# pool-space.sh — warn early when the file system that holds the persistence
# folder (the boot disk) fills up (Forgejo #393, #1050,
# docs/specs/HARD_STOP_RESILIENCE.md R9).
#
# Sourced by aicli-supervisor.sh. The supervisor calls _pool_space_tick on
# every tick. The function acts only every 300 seconds:
#   - At or above the configured early limit (default 80) and below the warn limit: it
#     keeps one Activity tray entry (pool_space_<mount>, status waiting) and the
#     card shows a warning. It sends NO push notice (#755).
#   - At or above the configured warn limit (default 85): the same tray entry, and ONE
#     push notice per 6 hours that names the free space and the biggest users.
#     A rise from 80 to 86 gives one notice, not two.
#   - Below three points under the early limit (default 77): it finishes the tray entry.
#   - Between the clear limit and the early limit: it changes nothing (hysteresis).
# The default levels match BootSpaceService. A PHP test pins the defaults.
#   - A fast fill keeps one `boot_fill_rate` entry until the drive stays above
#     twice the configured time limit for one hour.
# Every step is best effort. The function always returns 0.
#
# Test overrides (environment): AICLI_POOL_PERSIST_PATH, AICLI_POOL_STATE_DIR,
# AICLI_POOL_NOW (epoch seconds), AICLI_POOL_DF_CMD (replaces df),
# AICLI_POOL_EARLY_PCT, AICLI_POOL_WARN_PCT, AICLI_POOL_CRITICAL_PCT,
# AICLI_POOL_CLEAR_PCT, AICLI_POOL_WARN_HOURS, AICLI_POOL_BOOT_TIME,
# AICLI_POOL_INTERVAL, AICLI_BOOT_SPACE_FILE.

_POOL_SPACE_LAST=0   # epoch of the last check in this process

# _pool_space_php <open|refresh|close> <op> <label> — make or finish the tray
# entry. Best effort. Skipped in a sandboxed test run (AICLI_JOBS_DIR set),
# without php, or without the manager include. A test replaces this function.
_pool_space_php() {
    [ -z "${AICLI_JOBS_DIR:-}" ] || return 0
    local afford="${4:-0}"
    local inc="${AICLI_MANAGER_PHP:-/usr/local/emhttp/plugins/unraid-aicliagents/src/includes/AICliAgentsManager.php}"
    [ -f "$inc" ] || return 0
    command -v php >/dev/null 2>&1 || return 0
    (
        # Do not pass the supervisor lock to the php child.
        if [ -n "${SUP_LOCK_FD:-}" ]; then
            exec {SUP_LOCK_FD}>&-
        fi
        timeout 20 php -d display_errors=0 -r '
            require_once $argv[1];
            \AICliAgents\Services\EventActor::$override = ["type" => "system"];
            $op = $argv[3];
            if ($argv[2] === "close") {
                \AICliAgents\Services\ActivityService::finish($op);
            } else {
                $meta = ["entity" => "pool/" . $op];
                if ($argv[5] === "1") $meta["bootFillActions"] = true;
                if ($op === "boot_fill_rate") $meta["bootFillRate"] = true;
                \AICliAgents\Services\ActivityService::register($op, "storage", $argv[4],
                    ["meta" => $meta]);
                \AICliAgents\Services\ActivityService::wait($op, $op === "boot_fill_rate"
                    ? "Monitoring the boot drive fill rate" : "Waiting for free space");
                if ($argv[2] === "open" && $op === "boot_fill_rate") {
                    try {
                        \AICliAgents\Services\VoiceService::speak(
                            "The boot drive is filling fast. Open Storage to choose Archive or Move old sessions.",
                            ["workspaceId" => "", "agentId" => "", "name" => "Storage Supervisor"]);
                    } catch (\Throwable $e) { /* Best effort. */ }
                }
            }' -- "$inc" "$1" "$2" "${3:-}" "$afford" >/dev/null 2>&1
    ) || true
}

# _pool_space_dir_mb <path>... — on-disk size in MB of all given existing
# paths together ("" when none exists or du fails).
_pool_space_dir_mb() {
    local out
    [ "$#" -gt 0 ] || return 0
    out="$(timeout 60 du -smc -- "$@" 2>/dev/null | tail -n 1 | awk '{print $1}')"
    case "$out" in ''|*[!0-9]*) return 0 ;; esac
    printf '%s\n' "$out"
}

# _pool_space_cached_old_mb <persist dir> — MB of old agent versions from the last
# measurement of the Boot disk space card (BOOT_DISK_SPACE.md R1), when that file is
# fresh (under one hour old). Empty when the file is missing, old or damaged. The
# check reads the file with grep and sed, so it needs no jq and no php.
_pool_space_cached_old_mb() {
    local f="${AICLI_BOOT_SPACE_FILE:-${MOUNT_ROOT}/.boot_space.json}" now at b
    [ -f "$f" ] || return 0
    now="${AICLI_POOL_NOW:-$(date +%s)}"
    at="$(grep -o '"measured_at":[0-9]*' "$f" 2>/dev/null | head -n 1 | sed 's/[^0-9]//g')"
    case "$at" in ''|*[!0-9]*) return 0 ;; esac
    [ $(( now - at )) -lt 3600 ] || return 0
    b="$(grep -o '"key":"agents:old"[^}]*' "$f" 2>/dev/null | head -n 1 | grep -o '"bytes":[0-9]*' | head -n 1 | sed 's/[^0-9]//g')"
    case "$b" in ''|*[!0-9]*) return 0 ;; esac
    printf '%s\n' $(( b / 1048576 ))
}

# Keep one day of free-space samples. A reboot starts a new history, and a
# clock that moves backwards cannot make a sample from the future look current.
_pool_space_sample() {
    local state="$1" now="$2" free_bytes="$3" boot tmp sorted
    local file="$state/boot-fill-samples"
    boot="${AICLI_POOL_BOOT_TIME:-}"
    if [[ ! "$boot" =~ ^[0-9]+$ ]]; then
        boot="$(awk '$1 == "btime" { print $2; exit }' /proc/stat 2>/dev/null)"
    fi
    if [[ ! "$boot" =~ ^[0-9]+$ ]]; then boot="$now"; fi
    tmp="$file.tmp.$$"
    : > "$tmp" 2>/dev/null || return 0
    if [ -f "$file" ]; then
        awk -v boot="$boot" -v now="$now" -v oldest="$((now - 86400))" \
            '$1 ~ /^[0-9]+$/ && $2 ~ /^[0-9]+$/ && $1 >= boot && $1 >= oldest && $1 <= now { print $1, $2 }' \
            "$file" >> "$tmp" 2>/dev/null || true
    fi
    printf '%s %s\n' "$now" "$free_bytes" >> "$tmp" 2>/dev/null || true
    sorted="$file.sorted.$$"
    sort -n -k1,1 "$tmp" 2>/dev/null | awk '!seen[$1]++' | tail -n 288 > "$sorted" 2>/dev/null || true
    if [ -s "$sorted" ]; then mv -f "$sorted" "$file" 2>/dev/null || true; else rm -f "$sorted"; fi
    rm -f "$tmp" 2>/dev/null || true
}

# Print rate1_MB_per_hour rate6_MB_per_hour hours_until_full. A negative rate
# means free space grew. A rate is zero until its full time window is available.
_pool_space_fill_stats() {
    local file="$1" now="$2"
    awk -v now="$now" '
        $1 ~ /^[0-9]+$/ && $2 ~ /^[0-9]+$/ && $1 <= now { t[++n]=$1; f[n]=$2 }
        END {
            if (n < 2) { print "0 0 0"; exit }
            last=n
            for (i=1; i<n; i++) { if (t[i] <= now-3600) one=i }
            for (i=1; i<n; i++) { if (t[i] <= now-21600) six=i }
            r1=0; r6=0
            if (one > 0 && t[last] > t[one]) r1=(f[one]-f[last])*3600/(t[last]-t[one])/1048576
            if (six > 0 && t[last] > t[six]) r6=(f[six]-f[last])*3600/(t[last]-t[six])/1048576
            rate=(r1 > r6 ? r1 : r6)
            ttf=(rate > 0 ? f[last]/1048576/rate : 0)
            printf "%.4f %.4f %.4f\n", r1, r6, ttf
        }' "$file" 2>/dev/null
}

_pool_space_growth_text() {
    local f="${AICLI_BOOT_SPACE_FILE:-${MOUNT_ROOT}/.boot_space.json}" now="${1:-$(date +%s)}"
    [ -f "$f" ] && command -v jq >/dev/null 2>&1 || return 0
    jq -r --argjson now "$now" 'select((.measured_at // 0) >= ($now - 3600)) | (.growth // [])[:3][] | select((.bytes // 0) > 0) | "\(.label // "A folder") grew by \((((.bytes + 524288) / 1048576) | floor)) MB"' "$f" 2>/dev/null \
        | paste -sd ', ' -
}

_pool_space_fill_label() {
    local r1="$1" r6="$2" ttf="$3" growth="$4" rate hours label
    rate="$(awk -v a="$r1" -v b="$r6" 'BEGIN { if (a > b) printf "%.0f", a; else printf "%.0f", b }')"
    if awk -v a="$r1" -v b="$r6" 'BEGIN { exit !((a > 0) || (b > 0)) }'; then
        hours="$(awk -v h="$ttf" 'BEGIN { if (h < 10) printf "%.1f", h; else printf "%.0f", h }')"
        label="The boot drive is filling at ${rate} MB an hour and will be full in about ${hours} hours."
    else
        label="The boot drive is not filling at the current measured rate."
    fi
    [ -z "$growth" ] || label+=" The folders that grew most are: ${growth}."
    label+=" Open Storage, Boot disk space. Choose Archive… or Move old sessions…."
    printf '%s\n' "$label"
}

# _pool_space_scan <persist dir> — measure the biggest users. It sets two variables:
#   _POOL_USERS  one line, largest first, like "the plain-folder homes 4200 MB, the home layers 900 MB"
#   _POOL_TOP    the kind of the biggest user: layers | plainhome | oldagents | agents | "" (unknown)
# It reports homes in plain folders and agents in plain folders as two lines (#531).
# When the card's last measurement is fresh, the agents split into current and old versions.
_pool_space_scan() {
    local p="$1" mb lines="" f old plain_ag=0 layer_ag=0 sum_ag cur
    local -a files
    _POOL_USERS=""; _POOL_TOP=""
    if [ -d "$p/_upper" ]; then
        mb="$(_pool_space_dir_mb "$p/_upper")"
        [ -z "$mb" ] || lines+="$mb|the writable layer|layers"$'\n'
    fi
    files=(); for f in "$p"/home_*.sqsh; do [ -e "$f" ] && files+=("$f"); done
    if [ "${#files[@]}" -gt 0 ]; then
        mb="$(_pool_space_dir_mb "${files[@]}")"
        [ -z "$mb" ] || lines+="$mb|the home layers|layers"$'\n'
    fi
    if [ -d "$p/passthrough/homes" ]; then
        mb="$(_pool_space_dir_mb "$p/passthrough/homes")"
        [ -z "$mb" ] || lines+="$mb|the homes in plain folders|plainhome"$'\n'
    fi
    if [ -d "$p/passthrough/agents" ]; then
        mb="$(_pool_space_dir_mb "$p/passthrough/agents")"
        case "$mb" in ''|*[!0-9]*) : ;; *) plain_ag="$mb" ;; esac
    fi
    files=(); for f in "$p"/agent_*.sqsh; do [ -e "$f" ] && files+=("$f"); done
    if [ "${#files[@]}" -gt 0 ]; then
        mb="$(_pool_space_dir_mb "${files[@]}")"
        case "$mb" in ''|*[!0-9]*) : ;; *) layer_ag="$mb" ;; esac
    fi
    sum_ag=$(( plain_ag + layer_ag ))
    old="$(_pool_space_cached_old_mb "$p")"
    if [ -n "$old" ] && [ "$old" -gt 0 ] && [ "$old" -le "$sum_ag" ]; then
        cur=$(( sum_ag - old ))
        [ "$cur" -le 0 ] || lines+="$cur|the current agent versions|agents"$'\n'
        lines+="$old|the old agent versions|oldagents"$'\n'
    else
        [ "$plain_ag" -le 0 ] || lines+="$plain_ag|the agents in plain folders|agents"$'\n'
        [ "$layer_ag" -le 0 ] || lines+="$layer_ag|the agent layers|agents"$'\n'
    fi
    [ -n "$lines" ] || return 0
    lines="$(printf '%s' "$lines" | sort -t'|' -k1,1nr)"
    _POOL_TOP="$(printf '%s\n' "$lines" | head -n 1 | awk -F'|' '{print $3}')"
    _POOL_USERS="$(printf '%s\n' "$lines" | awk -F'|' 'NF==3 { printf "%s%s %s MB", (n++ ? ", " : ""), $2, $1 } END { print "" }')"
}

# _pool_space_users <persist dir> — print the biggest users (see _pool_space_scan).
_pool_space_users() {
    _pool_space_scan "$1"
    printf '%s\n' "$_POOL_USERS"
}

# _pool_space_advice <kind> — the sentence that fits the biggest user, then the pointer to
# the card. The kind comes from _POOL_TOP. Every warning ends with the pointer (#531).
_pool_space_advice() {
    local a
    case "${1:-}" in
        layers)    a="Close all and tidy up merges the layers and frees space." ;;
        plainhome) a="Conversation history and caches use most of it. Move old sessions or clear caches." ;;
        oldagents) a="Remove old agent versions frees space." ;;
        agents)    a="The agents use most of it. Remove old agent versions to free space." ;;
        *)         a="" ;;
    esac
    [ -z "$a" ] || a+=" "
    printf '%sOpen Storage, Boot disk space.' "$a"
}

_pool_space_tick() {
    local persist="${AICLI_POOL_PERSIST_PATH:-}"
    if [ -z "$persist" ]; then
        if declare -f home_persist_path >/dev/null 2>&1; then
            persist="$(home_persist_path 2>/dev/null)"
        fi
        [ -n "$persist" ] || persist="${PLUGIN_BASE}/persistence"
    fi
    local state="${AICLI_POOL_STATE_DIR:-${MOUNT_ROOT}}"
    local interval="${AICLI_POOL_INTERVAL:-300}"
    local early="${AICLI_POOL_EARLY_PCT:-}" warn="${AICLI_POOL_WARN_PCT:-}" critical="${AICLI_POOL_CRITICAL_PCT:-}"
    local clear="${AICLI_POOL_CLEAR_PCT:-}" fill_warn_hours="${AICLI_POOL_WARN_HOURS:-}"
    local now line size used avail mount pct free_mb free_bytes safe op marker last_pct users msg label d advice band_now band_was
    local sample_file stats rate1 rate6 ttf growth fill_marker opened close_since fast above fill_label severity
    now="${AICLI_POOL_NOW:-$(date +%s)}"
    case "$interval" in ''|*[!0-9]*) interval=300 ;; esac
    [ -n "$early" ] || early="$(_rp_read_cfg boot_space_early_pct 2>/dev/null)"
    [ -n "$warn" ] || warn="$(_rp_read_cfg boot_space_warn_pct 2>/dev/null)"
    [ -n "$critical" ] || critical="$(_rp_read_cfg boot_space_critical_pct 2>/dev/null)"
    [ -n "$fill_warn_hours" ] || fill_warn_hours="$(_rp_read_cfg boot_fill_warn_hours 2>/dev/null)"
    case "$early" in ''|*[!0-9]*) early=80 ;; esac
    case "$warn" in ''|*[!0-9]*) warn=85 ;; esac
    case "$critical" in ''|*[!0-9]*) critical=95 ;; esac
    case "$fill_warn_hours" in ''|*[!0-9]*) fill_warn_hours=12 ;; esac
    case "$clear" in ''|*[!0-9]*) clear=$((early - 3)) ;; esac
    [ "$early" -ge 50 ] && [ "$early" -le 95 ] || early=80
    [ "$warn" -ge 55 ] && [ "$warn" -le 97 ] || warn=85
    [ "$critical" -ge 60 ] && [ "$critical" -le 99 ] || critical=95
    [ "$fill_warn_hours" -le 72 ] || fill_warn_hours=12
    # The warn limit is never below the early limit.
    [ "$warn" -ge "$early" ] || warn="$early"
    [ "$critical" -ge "$warn" ] || critical="$warn"
    [ "$clear" -lt "$early" ] || clear=$((early - 3))
    [ $(( now - _POOL_SPACE_LAST )) -ge "$interval" ] || return 0
    _POOL_SPACE_LAST="$now"

    mkdir -p "$state" 2>/dev/null || return 0
    # df -P -m: Filesystem 1M-blocks Used Available Capacity Mounted-on
    if [ -n "${AICLI_POOL_DF_CMD:-}" ]; then
        line="$($AICLI_POOL_DF_CMD "$persist" 2>/dev/null | awk 'NR==2')" || return 0
    else
        line="$(df -P -m "$persist" 2>/dev/null | awk 'NR==2')" || return 0
    fi
    [ -n "$line" ] || return 0
    read -r _ size used avail _ mount <<< "$line"
    case "$size" in ''|*[!0-9]*) return 0 ;; esac
    case "$used" in ''|*[!0-9]*) return 0 ;; esac
    case "$avail" in ''|*[!0-9]*) return 0 ;; esac
    [ "$size" -gt 0 ] || return 0
    free_mb="$avail"
    free_bytes=$(( avail * 1048576 ))
    pct=$(( (used * 100 + size / 2) / size ))
    [ -n "$mount" ] || mount="boot"
    safe="${mount//[^a-zA-Z0-9_-]/_}"
    op="pool_space_${safe}"
    marker="$state/.${op}.tray"

    if [ "$pct" -ge "$early" ]; then
        # #1545: decide first what must be written, and measure only then. The size of the homes in plain folders is a count of
        # every file (37 s on a home with a long history), and the queue of save jobs waits for this tick.
        # Push notice: only from the warn limit, once per 6 hours. Our own stamp makes this
        # testable; the supervisor rate key is a second guard. The early band gives no notice,
        # so a rise through both limits is announced once.
        local push_due=0 tray_do=""
        if [ "$pct" -ge "$warn" ]; then
            d="$state/.${op}.notified"
            last_pct=0; [ -f "$d" ] && read -r last_pct < "$d" 2>/dev/null
            case "$last_pct" in ''|*[!0-9]*) last_pct=0 ;; esac
            if [ $(( now - last_pct )) -ge 21600 ]; then
                push_due=1
                echo "$now" > "$d" 2>/dev/null || true
            fi
        fi
        # Tray entry: made once, text refreshed when the percent moves 2+ points or the band changes.
        last_pct=""; [ -f "$marker" ] && read -r last_pct < "$marker" 2>/dev/null
        case "$last_pct" in
            ''|*[!0-9]*) tray_do="open" ;;
            *)
                d=$(( pct - last_pct )); [ "$d" -ge 0 ] || d=$(( -d ))
                # A band change (early to warn or back) refreshes the text even for one point.
                band_now=0; [ "$pct" -lt "$warn" ] || band_now=1
                band_was=0; [ "$last_pct" -lt "$warn" ] || band_was=1
                if [ "$d" -ge 2 ] || [ "$band_now" != "$band_was" ]; then tray_do="refresh"; fi ;;
        esac
        if [ "$push_due" = 1 ] || [ -n "$tray_do" ]; then
            _pool_space_scan "$persist"
            users="$_POOL_USERS"
            advice="$(_pool_space_advice "$_POOL_TOP")"
        fi
        if [ "$push_due" = 1 ] && declare -f _supervisor_notify >/dev/null 2>&1; then
            msg="The boot disk is ${pct}% full and only ${free_mb} MB is free."
            [ -z "$users" ] || msg+=" The biggest users are: ${users}."
            msg+=" ${advice}"
            severity="warning"; notice_key="boot_disk_warning"
            if [ "$pct" -ge "$critical" ]; then severity="critical"; notice_key="boot_disk_critical"; fi
            _supervisor_notify "$severity" "AICliAgents: the boot disk is ${pct}% full" "$msg" "$op" 21600 "/AICliAgentsManager#boot-space" "$notice_key" || true
        fi
        if [ -n "$tray_do" ]; then
            label="The boot disk is ${pct}% full (${free_mb} MB free)."
            [ -z "$users" ] || label+=" Biggest users: ${users}."
            label+=" ${advice}"
            echo "$pct" > "$marker" 2>/dev/null || true
            _pool_space_php "$tray_do" "$op" "$label" "$([ "$pct" -ge "$warn" ] && echo 1 || echo 0)" || true
        fi
    elif [ "$pct" -lt "$clear" ]; then
        if [ -f "$marker" ]; then
            rm -f "$marker" 2>/dev/null || true
            rm -f "$state/.${op}.notified" 2>/dev/null || true
            _pool_space_php close "$op" "" || true
        fi
    fi

    # Keep a bounded history and raise a separate entry only when the rates
    # meet the two-window rule, or the one-hour rate is exceptionally high.
    sample_file="$state/boot-fill-samples"
    _pool_space_sample "$state" "$now" "$free_bytes"
    stats="$(_pool_space_fill_stats "$sample_file" "$now")"
    read -r rate1 rate6 ttf <<< "$stats"
    rate1="${rate1:-0}"; rate6="${rate6:-0}"; ttf="${ttf:-0}"
    growth="$(_pool_space_growth_text "$now")"
    fill_marker="$state/.boot_fill_rate.tray"
    fast=0
    if [ "$fill_warn_hours" -gt 0 ]; then
        fast="$(awk -v r1="$rate1" -v r6="$rate6" -v ttf="$ttf" -v free="$free_bytes" -v limit="$fill_warn_hours" 'BEGIN {
            t1=(r1 > 0 ? free/1048576/r1 : 0); t6=(r6 > 0 ? free/1048576/r6 : 0)
            if ((r1 > 0 && r6 > 0 && t1 < limit && t6 < limit) || (r1 > 0 && t1 < limit/4)) print 1; else print 0
        }')"
    fi
    fill_label="$(_pool_space_fill_label "$rate1" "$rate6" "$ttf" "$growth")"
    if [ -f "$fill_marker" ]; then
        opened=0; close_since=0; read -r opened close_since < "$fill_marker" 2>/dev/null || true
        case "$opened" in ''|*[!0-9]*) opened="$now" ;; esac
        case "$close_since" in ''|*[!0-9]*) close_since=0 ;; esac
        above="$(awk -v r1="$rate1" -v r6="$rate6" -v ttf="$ttf" -v limit="$fill_warn_hours" 'BEGIN {
            if (limit <= 0) print 1;
            else if (r1 <= 0 && r6 <= 0) print 1;
            else if (ttf > 2*limit) print 1;
            else print 0
        }')"
        if [ "$fill_warn_hours" -eq 0 ]; then
            rm -f "$fill_marker" 2>/dev/null || true
            _pool_space_php close boot_fill_rate "" || true
        elif [ "$above" = 1 ]; then
            if [ "$close_since" -eq 0 ]; then
                close_since="$now"
                printf '%s %s\n' "$opened" "$close_since" > "$fill_marker" 2>/dev/null || true
                _pool_space_php refresh boot_fill_rate "$fill_label" 1 || true
            elif [ $((now - close_since)) -ge 3600 ]; then
                rm -f "$fill_marker" 2>/dev/null || true
                _pool_space_php close boot_fill_rate "" || true
            else
                _pool_space_php refresh boot_fill_rate "$fill_label" 1 || true
            fi
        else
            if [ "$close_since" -ne 0 ]; then
                close_since=0
                printf '%s 0\n' "$opened" > "$fill_marker" 2>/dev/null || true
            fi
            _pool_space_php refresh boot_fill_rate "$fill_label" 1 || true
        fi
    elif [ "$fast" = 1 ]; then
        printf '%s 0\n' "$now" > "$fill_marker" 2>/dev/null || true
        _pool_space_php open boot_fill_rate "$fill_label" 1 || true
    fi
    return 0
}
