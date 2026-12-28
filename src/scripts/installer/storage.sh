#!/bin/bash
_INSTALLER_RESOLVER="$(dirname "${BASH_SOURCE[0]}")/../storage/resolve_paths.sh"
[ -f "$_INSTALLER_RESOLVER" ] || _INSTALLER_RESOLVER="${EMHTTP_DEST:-/usr/local/emhttp/plugins/unraid-aicliagents}/src/scripts/storage/resolve_paths.sh"
source "$_INSTALLER_RESOLVER" || { echo 'resolve_paths.sh missing' >&2; exit 1; }
# AICliAgents Installer: Storage Initialization (SquashFS + ZRAM Edition)

AGENT_BASE="/usr/local/emhttp/plugins/unraid-aicliagents/agents"
CONFIG_FILE="${PLUGIN_BASE}/unraid-aicliagents.cfg"

# --- 1. Directory Scaffolding ---
log_step "Preparing SquashFS storage layer..."
mkdir -p "$AGENT_BASE"
# #1090 (docs/specs/STORAGE_OUTSIDE_BOOT_CONFIG.md): write the storage paths into the config. An install
# with data keeps its folders; a new install stores outside /boot/config. No folder is made in persistence.
_INSTALLER_LOCATION="$(dirname "${BASH_SOURCE[0]}")/storage_location.sh"
[ -f "$_INSTALLER_LOCATION" ] || _INSTALLER_LOCATION="${EMHTTP_DEST:-/usr/local/emhttp/plugins/unraid-aicliagents}/src/scripts/installer/storage_location.sh"
if [ -f "$_INSTALLER_LOCATION" ] && source "$_INSTALLER_LOCATION"; then
    while IFS= read -r _pin_line; do
        [ -n "$_pin_line" ] && log_status "    > Storage location: $_pin_line"
    done < <(aicli_pin_storage_location)
    # R7 (#1549): data in plain folders leaves /boot/config with one rename. Open workspaces keep working.
    _rename_line="$(aicli_rename_out_of_boot_config)"
    if [ -n "$_rename_line" ]; then
        log_status "    > Storage location: $_rename_line"
        # The Storage tab and the health check show why the data stayed; a rename gets one entry in the Activity tray.
        mkdir -p "$MOUNT_ROOT" 2>/dev/null
        printf '%s\n' "$_rename_line" > "$MOUNT_ROOT/storage-rename.txt" 2>/dev/null || true
        case "$_rename_line" in renamed\ *) aicli_storage_rename_note; aicli_refresh_unraid_api "$_rename_line" ;; esac
    fi
else
    log_status "    [!] storage_location.sh missing; storage paths not pinned"
fi
mkdir -p "${MOUNT_ROOT}/mnt"
mkdir -p "${MOUNT_ROOT}/work"

# --- 2. ZRAM Preparation ---
# We don't mount everything here, just ensure the module can be loaded.
if ! lsmod | grep -q zram; then
    log_status "    > Loading ZRAM module..."
    modprobe zram num_devices=1 >/dev/null 2>&1 || log_status "    [!] ZRAM module load failed (might be built-in)"
fi

log_ok "Storage scaffolding ready. Migration will proceed in the background."
