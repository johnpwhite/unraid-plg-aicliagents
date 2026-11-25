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
