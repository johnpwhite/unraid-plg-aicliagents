#!/bin/bash
# AICliAgents installer: pin the storage location (docs/specs/STORAGE_OUTSIDE_BOOT_CONFIG.md, #1090).
#
# The Unraid API polls every folder under /boot/config. A plugin home of about 59,000 files there kept
# `unraid-api start` from returning after a reboot, and the array start waited for it (prod01, 25 Nov 2026).
#
# This step runs on every install and boot. It writes home_storage_path and agent_storage_path into the
# config when a key is missing or blank, so the code fallbacks (which point into /boot/config, the place of
# old installs) are never used again:
#   - An install that already has data in the old places keeps them (R4, R5: never move data by itself).
#   - A new install gets <boot>/aicliagents/persistence, outside /boot/config (R1, R2). When the boot
#     disk is ZFS (an internal boot pool) homes and agents default to plain folders; on a FAT32 USB
#     flash drive they default to compressed layers (R2). A storage_backend_* key that is set is kept.
# A key that is already set is never changed.
#
# Sourced by installer/storage.sh after resolve_paths.sh (PLUGIN_BASE, CONFIG_FILE, _rp_read_cfg).
# Test seams: AICLI_BOOT_STORAGE_ROOT, AICLI_BOOT_FSTYPE.

# aicli_boot_storage_root: the bash twin of SecretPaths::bootStorageRoot().
aicli_boot_storage_root() {
    if [ -n "${AICLI_BOOT_STORAGE_ROOT:-}" ]; then
        echo "${AICLI_BOOT_STORAGE_ROOT%/}"
        return
    fi
    local base="${PLUGIN_BASE%/config/plugins/unraid-aicliagents}"
    if [ "$base" = "$PLUGIN_BASE" ]; then
        base="$(dirname "$PLUGIN_BASE")/boot"   # not the live shape (a test root): a sandbox folder
    fi
    echo "$base/aicliagents/persistence"
}

# aicli_boot_fstype: the filesystem type of the boot disk (zfs, vfat, msdos, ...).
aicli_boot_fstype() {
    if [ -n "${AICLI_BOOT_FSTYPE:-}" ]; then
        echo "$AICLI_BOOT_FSTYPE"
        return
    fi
    local base="${PLUGIN_BASE%/config/plugins/unraid-aicliagents}"
    [ -n "$base" ] || base="/boot"
    stat -f -c %T "$base" 2>/dev/null || echo unknown
}

# _aicli_dir_has_entries <dir>: true when the folder exists and holds at least one entry.
_aicli_dir_has_entries() {
    [ -d "$1" ] || return 1
    [ -n "$(ls -A "$1" 2>/dev/null | head -1)" ]
}

# _aicli_cfg_set <key> <value>: replace or add key="value" in the config file (temp file + rename).
_aicli_cfg_set() {
    local key="$1" value="$2" tmp
    mkdir -p "$(dirname "$CONFIG_FILE")" 2>/dev/null
    tmp="${CONFIG_FILE}.pin.$$"
    if [ -f "$CONFIG_FILE" ]; then
        grep -v "^${key}=" "$CONFIG_FILE" > "$tmp" 2>/dev/null
    else
        : > "$tmp"
    fi
    printf '%s="%s"\n' "$key" "$value" >> "$tmp"
    mv -f "$tmp" "$CONFIG_FILE"
}

# aicli_pin_storage_location: see the header. Prints one line for each key it writes.
aicli_pin_storage_location() {
    local home agent legacy_home legacy_agent new_root mode fstype
    home="$(_rp_read_cfg home_storage_path)"
    agent="$(_rp_read_cfg agent_storage_path)"
    [ -n "$home" ] && [ -n "$agent" ] && return 0

    legacy_home="$PLUGIN_BASE/persistence"
    # Where the code fallbacks look today for agents: the flash root holds agent_*.sqsh layers of old
    # installs; a newer one keeps them in persistence (with plain folders under passthrough/agents).
    if compgen -G "$PLUGIN_BASE/agent_*.sqsh" >/dev/null 2>&1; then
        legacy_agent="$PLUGIN_BASE"
    else
        legacy_agent="$PLUGIN_BASE/persistence"
    fi
    new_root="$(aicli_boot_storage_root)"

    if _aicli_dir_has_entries "$legacy_home" || compgen -G "$PLUGIN_BASE/agent_*.sqsh" >/dev/null 2>&1 \
        || compgen -G "$PLUGIN_BASE/home_*.sqsh" >/dev/null 2>&1; then
        # An existing install: keep its data where it is (R4, R5).
        [ -n "$home" ] || { _aicli_cfg_set home_storage_path "$legacy_home"; echo "pinned home_storage_path=$legacy_home (existing data)"; }
        [ -n "$agent" ] || { _aicli_cfg_set agent_storage_path "$legacy_agent"; echo "pinned agent_storage_path=$legacy_agent (existing data)"; }
        return 0
    fi

    # A new install: outside /boot/config (R1, R2).
    mkdir -p "$new_root" 2>/dev/null
    [ -n "$home" ] || { _aicli_cfg_set home_storage_path "$new_root"; echo "pinned home_storage_path=$new_root (new install)"; }
    [ -n "$agent" ] || { _aicli_cfg_set agent_storage_path "$new_root"; echo "pinned agent_storage_path=$new_root (new install)"; }
    fstype="$(aicli_boot_fstype)"
    if [ "$fstype" = "zfs" ]; then mode="passthrough"; else mode="layering"; fi
    if [ -z "$(_rp_read_cfg storage_backend_homes)" ] && [ -z "$(_rp_read_cfg storage_backend_mode)" ]; then
        _aicli_cfg_set storage_backend_homes "$mode"; echo "pinned storage_backend_homes=$mode (boot disk $fstype)"
    fi
    if [ -z "$(_rp_read_cfg storage_backend_agents)" ] && [ -z "$(_rp_read_cfg storage_backend_mode)" ]; then
        _aicli_cfg_set storage_backend_agents "$mode"; echo "pinned storage_backend_agents=$mode (boot disk $fstype)"
    fi
    return 0
}

# --- R7 (#1549): the rename out of /boot/config ---
# The Unraid API polls every folder under /boot/config every 5 seconds. Homes and agents in plain folders there keep it busy all
# day. When the new place is on the same file system, one rename moves everything in no time and needs no space.
# Test seams: AICLI_MOUNTINFO, AICLI_LOOP_FILES (set, also when empty), AICLI_BOOT_FSTYPE.

_aicli_dev_of() { stat -c %d "$1" 2>/dev/null; }

# _aicli_storage_in_use <dir>: true when compressed layers in the folder are open (an overlay mount or a loop device). A home or an
# agent in plain folders is a bind mount: Linux follows the folder, so it keeps working through a rename on the same file system
# (done on prod02 on 28 Dec 2026 with nine running agents). The part of the path below /boot is compared.
_aicli_storage_in_use() {
    local part="/config/plugins/unraid-aicliagents/${1##*/}" info="${AICLI_MOUNTINFO:-/proc/1/mountinfo}"
    [ -r "$info" ] || return 0
    grep -F -- " - overlay " "$info" | grep -qF "$part" && return 0
    if [ -n "${AICLI_LOOP_FILES+x}" ]; then
        grep -qF "$1/" <<<"$AICLI_LOOP_FILES" && return 0
    else
        losetup -a 2>/dev/null | grep -qF "$1/" && return 0
    fi
    return 1
}

# _aicli_supervisor_signal STOP|CONT: pause the background service, so it never sees the settings and the list of saved data disagree.
_aicli_supervisor_signal() {
    local pid pids=()
    for pid in $(pgrep -f 'supervisor/aicli-supervisor\.sh start' 2>/dev/null); do
        [ "$pid" = "$$" ] || pids+=("$pid")
    done
    [ "${#pids[@]}" -eq 0 ] || kill -"$1" "${pids[@]}" 2>/dev/null || true
}

# The Unraid API service keeps the list of all files that it checked, also after they are gone: 1 GB of memory and a full processor
# core on prod02. A restart of this one service (9 seconds) clears it. aicli_refresh_unraid_api <answer of the rename>
_aicli_unraid_api_age() { local pid; pid="$(pgrep -f 'unraid-api/dist/main' 2>/dev/null | head -1)"; [ -n "$pid" ] && ps -o etimes= -p "$pid" 2>/dev/null | tr -d ' '; }
_aicli_unraid_api_restart() { command -v unraid-api >/dev/null 2>&1 && ( setsid timeout 120 unraid-api restart >/dev/null 2>&1 < /dev/null & ); }
aicli_refresh_unraid_api() {
    local age
    case "${1:-}" in renamed\ *) ;; *) return 0 ;; esac
    age="$(_aicli_unraid_api_age)"
    # At a server start it is not there yet, or it starts just now: then it never saw the old place.
    [ "${age:-0}" -ge 120 ] 2>/dev/null || return 0
    _aicli_unraid_api_restart || true
}

# _aicli_point_storage_to <old> <new>: the settings and the layer manifest that name the old place get the new one.
_aicli_point_storage_to() {
    local old="$1" new="$2" key manifest="$PLUGIN_BASE/layer_manifest.json" tmp
    if [ -f "$manifest" ] && grep -qF "\"$old\"" "$manifest"; then
        tmp="$manifest.rename.$$"
        OLD="\"$old\"" NEW="\"$new\"" awk '{ o=ENVIRON["OLD"]; n=ENVIRON["NEW"]; s=$0; r=""; while ((i=index(s,o))>0) { r=r substr(s,1,i-1) n; s=substr(s,i+length(o)) } print r s }' "$manifest" > "$tmp" \
            && [ -s "$tmp" ] && mv -f "$tmp" "$manifest" || { rm -f "$tmp"; return 1; }
    fi
    for key in home_storage_path agent_storage_path; do
        [ "$(_rp_read_cfg "$key")" = "$old" ] || continue
        _aicli_cfg_set "$key" "$new" || return 1
        [ "$(_rp_read_cfg "$key")" = "$new" ] || return 1
    done
    return 0
}

# aicli_rename_out_of_boot_config: see above. Prints "renamed <old> to <new>", "kept <old>: <reason>", or nothing when no rename applies.
aicli_rename_out_of_boot_config() {
    local old="$PLUGIN_BASE/persistence" new parent
    [ "$(_rp_read_cfg home_storage_path)" = "$old" ] || [ "$(_rp_read_cfg agent_storage_path)" = "$old" ] || return 0
    new="$(aicli_boot_storage_root)"; parent="$(dirname "$new")"
    # The server stopped after the rename and before the settings: finish it.
    if ! _aicli_dir_has_entries "$old" && [ -d "$new/passthrough" ]; then
        _aicli_point_storage_to "$old" "$new" && echo "renamed $old to $new"
        return 0
    fi
    # Compressed layers are a few large files: they cost the Unraid API nothing.
    [ -d "$old/passthrough" ] || return 0
    case "$(aicli_boot_fstype)" in vfat|msdos|fat*|unknown) return 0 ;; esac
    if _aicli_storage_in_use "$old"; then echo "kept $old: it is in use (compressed data is open); the next server start renames it"; return 0; fi
    if _aicli_dir_has_entries "$new"; then echo "kept $old: there is other data in $new"; return 0; fi
    mkdir -p "$parent" 2>/dev/null || { echo "kept $old: $parent cannot be made"; return 0; }
    if [ "$(_aicli_dev_of "$old")" != "$(_aicli_dev_of "$parent")" ]; then echo "kept $old: $new is on another disk"; return 0; fi
    [ ! -d "$new" ] || rmdir "$new" 2>/dev/null || { echo "kept $old: $new cannot be replaced"; return 0; }
    _aicli_supervisor_signal STOP
    if ! mv -T "$old" "$new" 2>/dev/null; then _aicli_supervisor_signal CONT; echo "kept $old: the rename failed"; return 0; fi
    if ! _aicli_point_storage_to "$old" "$new"; then
        # Give everything back: the name first, because the settings still name the old place.
        mv -T "$new" "$old" 2>/dev/null
        _aicli_point_storage_to "$new" "$old" >/dev/null 2>&1
        _aicli_supervisor_signal CONT
        echo "kept $old: the settings could not be written"
        return 0
    fi
    _aicli_supervisor_signal CONT
    sync -f "$new" 2>/dev/null
    echo "renamed $old to $new"
}

# aicli_storage_rename_note: one finished entry in the Activity tray. Best effort: an install never stops for it.
aicli_storage_rename_note() {
    local inc="${EMHTTP_DEST:-/usr/local/emhttp/plugins/unraid-aicliagents}/src/includes/AICliAgentsManager.php"
    [ -f "$inc" ] && command -v php >/dev/null 2>&1 || return 0
    timeout 20 php -d display_errors=0 -r '
        require_once $argv[1];
        \AICliAgents\Services\EventActor::$override = ["type" => "system"];
        \AICliAgents\Services\ActivityService::register("storage_rename", "storage", "Your agent data is now in " . $argv[2] . ". Unraid checked every folder at the old place all day; that stops now. Nothing was copied or removed.", ["meta" => ["entity" => "storage/rename"]]);
        \AICliAgents\Services\ActivityService::finish("storage_rename");' -- "$inc" "$(aicli_boot_storage_root)" >/dev/null 2>&1 || true
}
