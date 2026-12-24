<?php
/**
 * <module_context>
 * Description: Main entry point and initialization for AICliAgents Manager UI.
 * Dependencies: ManagerGlobalState, ManagerLogScripts, ManagerStorageScripts, ManagerStoreScripts.
 * Constraints: Atomic UI fragment (< 100 lines).
 * </module_context>
 */
?>
<script>
// Show-value eye button for every masked input (docs/specs/MASKED_VALUE_SHOW_ICON.md).
// One helper for all Manager tabs. Put data-aicli-eye on a password input, or call
// aicliMaskEye(input) for an input that the page builds later.
// The button only changes the input type. It makes no server call and saves nothing.
// A value that is only stored on the server shows as dots, and no existing read path
// returns it, so the button stays hidden until the person types a value.
(function () {
    var MASK = '••••••••';
    var NS = 'http://www.w3.org/2000/svg';
    // Same two icons as the Notebook connection card (lucide Eye and EyeOff).
    var PATHS = {
        show: ['M2.062 12.348a1 1 0 0 1 0-.696 10.75 10.75 0 0 1 19.876 0 1 1 0 0 1 0 .696 10.75 10.75 0 0 1-19.876 0'],
        hide: ['M10.733 5.076a10.744 10.744 0 0 1 11.205 6.575 1 1 0 0 1 0 .696 10.747 10.747 0 0 1-1.444 2.49',
               'M14.084 14.158a3 3 0 0 1-4.242-4.242',
               'M17.479 17.499a10.75 10.75 0 0 1-15.417-5.151 1 1 0 0 1 0-.696 10.75 10.75 0 0 1 4.446-5.143',
               'm2 2 20 20']
    };
    function icon(kind) {
        var svg = document.createElementNS(NS, 'svg');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('width', '16'); svg.setAttribute('height', '16');
        svg.setAttribute('fill', 'none'); svg.setAttribute('stroke', 'currentColor');
        svg.setAttribute('stroke-width', '1.75'); svg.setAttribute('stroke-linecap', 'round');
        svg.setAttribute('stroke-linejoin', 'round'); svg.setAttribute('aria-hidden', 'true');
        PATHS[kind].forEach(function (d) {
            var p = document.createElementNS(NS, 'path');
            p.setAttribute('d', d);
            svg.appendChild(p);
        });
        if (kind === 'show') {
            var c = document.createElementNS(NS, 'circle');
            c.setAttribute('cx', '12'); c.setAttribute('cy', '12'); c.setAttribute('r', '3');
            svg.appendChild(c);
        }
        return svg;
    }
    window.aicliMaskEye = function (input) {
        if (!input || !input.parentNode || input.dataset.aicliEyeReady === '1') return;
        input.dataset.aicliEyeReady = '1';
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'aicli-eye-btn';
        btn.hidden = true;
        var shown = false;
        function paint() {
            var label = shown ? 'Hide value' : 'Show value';
            btn.setAttribute('aria-label', label);
            btn.title = label;
            btn.setAttribute('aria-pressed', shown ? 'true' : 'false');
            while (btn.firstChild) btn.removeChild(btn.firstChild);
            btn.appendChild(icon(shown ? 'hide' : 'show'));
            input.type = shown ? 'text' : 'password';
        }
        // Show the button only when the field holds a value the person typed.
        function sync() {
            var v = input.value;
            var typed = v !== '' && v !== MASK;
            if (!typed && shown) { shown = false; paint(); }
            btn.hidden = !typed;
        }
        btn.addEventListener('click', function () {
            shown = !shown;
            paint();
            input.focus();
        });
        input.addEventListener('input', sync);
        input.addEventListener('change', sync);
        input.addEventListener('focus', sync);
        // A script can set the value with no event; look again when the pointer or focus enters the row.
        input.parentNode.addEventListener('pointerover', sync);
        input.parentNode.addEventListener('focusin', sync);
        input.parentNode.insertBefore(btn, input.nextSibling);
        paint();
        sync();
    };
    function initAll() {
        document.querySelectorAll('input[data-aicli-eye]').forEach(window.aicliMaskEye);
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initAll);
    else initAll();
})();

function switchMainTab(tab, el) {
    localStorage.setItem('aicli_manager_tab', tab);
    $('.aicli-tab-btn').removeClass('active');
    $(el).addClass('active');
    $('.aicli-tab-content').removeClass('active');
    $('#tab-' + tab).addClass('active');
    
    // Auto-scroll log if switching to debug tab
    if (tab === 'debug') {
        const lb = $('#log-content');
        if (lb.length && lb[0].scrollHeight) {
            lb.scrollTop(lb[0].scrollHeight);
        }
    }
}

// D-403: No-op safety net. The addEventListener/jQuery.on interceptors in ManagerGlobalState
// permanently block beforeunload registration, so this is only needed for legacy call sites.
function clearChanged() {}
window.clearChanged = clearChanged;

// D-403: Safe page reload that won't trigger the unsaved changes dialog.
function safeReload() {
    clearChanged();
    location.replace(location.href);
}

function resetStatsTimer() {
    if (statsTimer) clearInterval(statsTimer);
    statsTimer = setInterval(refreshStats, statsInterval);
}

// D-405: Auto-save with debounce — called by onchange on all non-secret, non-path inputs
var _autoSaveTimer = null;
// The control that the person changed last. The "Saved" tick appears next to it after the save.
document.addEventListener('change', function (e) { window.__aicliLastChanged = e.target; }, true);
function autoSaveConfig() {
    clearTimeout(_autoSaveTimer);
    _autoSaveTimer = setTimeout(function() {
        saveAICliAgentsManager(document.getElementById('aicli-settings-form'), true);
    }, 400);
}

// BOOT_DISK_SPACE.md #1050: keep the three limits in order before a save.
function aicliBootSpaceLevelsChanged(el) {
    var names = ['boot_space_early_pct', 'boot_space_warn_pct', 'boot_space_critical_pct'];
    var fields = names.map(function (name) { return document.querySelector('[name="' + name + '"]'); });
    var values = fields.map(function (field) { return field ? Number(field.value) : NaN; });
    var valid = values.every(function (value) { return Number.isInteger(value); })
        && values[0] >= 50 && values[0] <= 95
        && values[1] >= 55 && values[1] <= 97
        && values[2] >= 60 && values[2] <= 99
        && values[0] < values[1] && values[1] < values[2];
    if (!valid) {
        if (el && el.dataset && el.dataset.lastValid !== undefined) el.value = el.dataset.lastValid;
        if (typeof window.swal === 'function') swal('Check the boot disk limits', 'Use whole percentages from 50 to 95, 55 to 97, and 60 to 99. The early warning must be below the notice, and the notice must be below the critical notice.', 'warning');
        return false;
    }
    fields.forEach(function (field, index) { field.dataset.lastValid = String(values[index]); });
    autoSaveConfig();
    return true;
}

// The fields of the settings form that a save sends. The three storage drop-downs are left out (#790): their value
// is a pending choice until the person presses Apply, and a plain save must not carry it.
function aicliFormFields(form) {
    return $(form).serializeArray().filter(function (f) {
        return f.name !== 'storage_backend_homes' && f.name !== 'storage_backend_agents' && f.name !== 'storage_upper_mode';
    });
}

// STORAGE_OUTSIDE_BOOT_CONFIG.md R4 (#1090): the Move button of the /boot/config notice. It sets the storage path
// of each kind that is under /boot/config to the boot-disk folder outside it, then runs the normal path move
// (preflight, the confirm dialog with the file list, then execute_migrate). Nothing moves before the person confirms.
function aicliMoveOutOfBootConfig(opts) {
    var form = document.getElementById('aicli-settings-form');
    if (!form || !opts || !opts.target) return;
    if (opts.home) $(form).find('[name="home_storage_path"]').val(opts.target);
    if (opts.agent) $(form).find('[name="agent_storage_path"]').val(opts.target);
    saveAICliAgentsManager(form);
}

function saveAICliAgentsManager(form, silent = false) {
    clearChanged();
    // D-405: Check if storage paths changed — if so, run preflight migration instead of normal save
    var newAgentPath = $(form).find('[name="agent_storage_path"]').val() || '';
    var newHomePath = $(form).find('[name="home_storage_path"]').val() || '';
    var curAgentPath = '<?= addslashes(\AICliAgents\Services\StoragePathResolver::agentPersistPathFromConfig($config)) ?>';
    var curHomePath = '<?= addslashes(\AICliAgents\Services\StoragePathResolver::homePersistPathFromConfig($config)) ?>';
    // #790: the three storage drop-downs (Home storage, Agent storage, Where unsaved changes are kept) never start
    // a move here and are never sent by a save. A change waits for the Apply button (aicliApplyStorage), so every
    // other setting keeps saving at once while a storage change is pending.

    if ((newAgentPath && newAgentPath !== curAgentPath) || (newHomePath && newHomePath !== curHomePath)) {
        // Storage path changed — preflight (fast, no consolidation)
        if (window._aicliPathBusy) return;
        window._aicliPathBusy = true;
        var restorePaths = function () {
            window._aicliPathBusy = false;
            $(form).find('[name="agent_storage_path"]').val(curAgentPath);
            $(form).find('[name="home_storage_path"]').val(curHomePath);
        };
        $.getJSON('/plugins/unraid-aicliagents/AICliAjax.php?action=preflight_migrate&agent_storage_path=' + encodeURIComponent(newAgentPath) + '&home_storage_path=' + encodeURIComponent(newHomePath) + '&csrf_token=' + csrf, function(pf) {
            if (pf.status !== 'ok') { restorePaths(); swal("Error", pf.message || "Preflight failed", "error"); return; }
            // Bug #297: escapeHtml (ManagerStorageScripts.php, loaded earlier on
            // this page) — the message below is rendered as HTML so the /mnt/user
            // advice box can use <code>/<div> markup, so every path/name value
            // must be escaped before it goes in.
            var esc = window.escapeHtml || function (s) { return String(s == null ? '' : s); };
            var fileList = '';
            $.each(pf.files, function(i, f) { fileList += esc(f.name) + ' (' + f.size_mb + ' MB)<br>'; });
            var msg = '';
            if (pf.agent_changed) msg += 'Agents: <code>' + esc(pf.old_agent_path) + '</code> → <code>' + esc(pf.new_agent_path) + '</code><br>';
            if (pf.home_changed) msg += 'Homes: <code>' + esc(pf.old_home_path) + '</code> → <code>' + esc(pf.new_home_path) + '</code><br>';
            msg += '<br>Files will be persisted and consolidated before moving.<br>';
            msg += pf.files.length + ' items (' + pf.total_mb + ' MB total):<br>' + fileList;

            // Bug #297: plain-English advice when either target still resolves
            // onto /mnt/user (Unraid's shared-folder layer, "shfs") — a resolved
            // single-pool/exclusive-share target carries no via_user_share
            // warning (preflightMigrate only reports it for a target that
            // genuinely stays on FUSE), so this never shows for those.
            var wHome = (pf.warnings && pf.warnings.home) || [];
            var wAgent = (pf.warnings && pf.warnings.agent) || [];
            if (wHome.indexOf('via_user_share') !== -1 || wAgent.indexOf('via_user_share') !== -1) {
                msg += '<div style="margin-top:10px; padding:8px 10px; border-radius:4px; background:rgba(234,179,8,0.12); border:1px solid rgba(234,179,8,0.4); text-align:left; font-size:12px;">'
                    + '<i class="fa fa-info-circle"></i> This move keeps data on <code>/mnt/user</code>, Unraid\'s shared-folder layer ("shfs"). '
                    + 'Heavy save or merge activity through shfs can slow down or freeze the whole server. '
                    + 'A pool path (<code>/mnt/cache/…</code>), an Unassigned Device path (<code>/mnt/disks/…</code>), or a single-disk path '
                    + '(<code>/mnt/diskN/…</code>) avoids this. <code>/mnt/user</code> is fine to use when none of those is available.'
                    + '</div>';
            }

            // #1213: the move closes every open workspace. Say so, name them, and say that they open again, also when the move fails.
            var openWs = pf.open_workspaces || [];
            if (openWs.length > 0) {
                var wsNames = $.map(openWs, function(w) { return '<b>' + esc(w.name) + '</b>'; }).join(', ');
                msg += '<div data-testid="move-open-workspaces" style="margin-top:10px; padding:8px 10px; border-radius:4px; background:rgba(239,68,68,0.12); border:1px solid rgba(239,68,68,0.45); text-align:left; font-size:12px;">'
                    + '<i class="fa fa-exclamation-triangle"></i> <b>' + openWs.length + (openWs.length === 1 ? ' open workspace' : ' open workspaces') + ' will be closed</b> while the data moves: ' + wsNames + '. '
                    + 'Each conversation is saved first. The workspaces open again when the move ends, and also when the move fails. '
                    + 'The move runs in the background: you can leave this page, and the Activity tray shows the progress.'
                    + '</div>';
            }

            aicliGuardedSwal({ title: "Migrate Storage?", text: msg, html: true, type: "warning", showCancelButton: true, confirmButtonText: (openWs.length > 0 ? "Close workspaces and move" : "Yes, Migrate"), cancelButtonText: "Cancel", closeOnConfirm: false, showLoaderOnConfirm: true }, restorePaths, function() {
                // DO NOT save config here — execute_migrate saves it AFTER copying files.
                // Saving first would update paths before migration, causing persist/consolidate
                // to target the empty new path instead of the old path with actual data.

                // Show migration overlay. Progress updates arrive on the one
                // page-lifetime `aicli_migrate_progress` subscriber that
                // NchanSubscribers.php already opened on page load — it
                // targets this overlay whenever it is present (D9: this used
                // to open its own second subscription on a second channel).
                showMigrateOverlay();

                // Execute migration (pass both old and new paths — execute_migrate saves config AFTER copying)
                aicliAjax('execute_migrate', { agent_storage_path: newAgentPath, home_storage_path: newHomePath, old_agent_path: curAgentPath, old_home_path: curHomePath }, function(r) {
                    if (r.status === 'queued') {
                        // F18 (#652): the copy runs in a supervisor job and goes on when this page closes.
                        // Save the settings of the form EXCEPT the two paths (the job saves those after the copy).
                        var rest = aicliFormFields(form).filter(function (f) { return f.name !== 'agent_storage_path' && f.name !== 'home_storage_path'; });
                        aicliAjaxPost('save', $.param(rest));
                        hideMigrateOverlay();
                        // #1316: no modal. The page reloads and the next page shows the server's message; the tray shows the move.
                        aicliSaidThenReload(r.message || "The storage move started. The files are copied in the background. Its progress shows in the Activity tray.", 400, safeReload);
                        return;
                    }
                    if (r.status === 'ok') {
                        // Now save all non-path form settings (migration already saved the paths)
                        var params = $.param(aicliFormFields(form));
                        aicliAjaxPost('save', params);
                        hideMigrateOverlay();
                        swal({ title: "Migration Complete", text: r.message || "Storage moved successfully.", type: "success", confirmButtonText: "OK" }, function() { safeReload(); });
                    } else {
                        hideMigrateOverlay();
                        swal("Migration Failed", r.message || "Check debug.log", "error");
                    }
                }).fail(function() {
                    hideMigrateOverlay();
                    swal("Migration Failed", "Server communication error", "error");
                });
            });
        });
        return;
    }

    // Normal save (no path changes)
    let params = $.param(aicliFormFields(form));
    // Bug #1054 follow-up: capture user-switch intent BEFORE the POST so we can
    // force a full reload after a successful save. Args panels, workspaces, and
    // other per-user UI state are PHP-pre-rendered from the user-home that was
    // active at the previous page load -- without a reload they keep showing
    // stale data from the old user (e.g. CLI args panel empty after switching
    // back to root, even though root's args file is on disk).
    var originalUser = ($('#aicli-original-user').val() || 'root');
    var newUser = ($(form).find('[name="user"]').val() || 'root');
    var userChanged = (originalUser !== newUser);
    aicliAjaxPost('save', params, function(r) {
        // AGENT_TEMP_FOLDER.md R2: the server refused one setting (for example a folder under /mnt/user, or the boot disk on a
        // USB stick). The rest was saved. Show the reason, then reload the form so it shows the stored value.
        if (r && r.status === 'error' && r.message) {
            swal({ title: "Not saved", text: r.message + (r.notes && r.notes.length ? "\n\n" + r.notes.join("\n") : ""), type: "error" }, function() { safeReload(); });
            return;
        }
        // Extra allowed folders: the save worked. Some lines were not added ("was not added"), or a folder was added with a warning
        // ("was added"). Say it for each line, then reload the form.
        if (r && r.status === 'ok' && r.notes && r.notes.length) {
            var onlyAdded = r.notes.every(function(n) { return n.indexOf(' was not added') === -1; });
            swal({ title: onlyAdded ? "Folders added with a warning" : "Some folders were not added", text: r.notes.join("\n"), type: "warning" }, function() { safeReload(); });
            return;
        }
        if (userChanged) {
            // Always reload on a Terminal User switch -- silent or not. The new
            // user's workspaces.json + args files live in a different home
            // overlay, so the only way to surface them is a full page render.
            safeReload();
        } else if (!silent) {
            safeReload();
        } else if (window.aicliCards && typeof window.aicliCards.saved === 'function') {
            // SETTINGS_PAGE_FIRST_CLASS_REDESIGN.md "Save model": a routine save shows a "Saved" tick next to
            // the control for two seconds, updates the status of its card, and says "Saved" in the live
            // region. No pop-up. A dialog stays for an error (above) and for a change that needs a confirm.
            window.aicliCards.saved(window.__aicliLastChanged || null, form);
        }
    });
}

// Epic #307: the card uses min() widths so it never passes the screen edge on a
// phone; on a desktop the 400-600 px card is unchanged.
// A setting change that needs a confirm dialog. Any way of closing the dialog other than
// "confirm" calls restore(): Cancel, Escape, and a click on the backdrop (which sweetalert
// reports with no callback). The watcher starts only once the dialog has been SEEN open,
// so the wait before it appears can never count as a dismissal (#457).
function aicliGuardedSwal(opts, restore, onConfirm) {
    var settled = false, seen = false;
    var watch = setInterval(function () {
        if (settled) { clearInterval(watch); return; }
        if ($('.sweet-alert.visible').length) { seen = true; return; }
        if (seen) { settled = true; clearInterval(watch); restore(); }
    }, 250);
    opts.allowOutsideClick = false;
    opts.allowEscapeKey = true;
    swal(opts, function (ok) {
        settled = true; clearInterval(watch);
        if (!ok) { restore(); return; }
        onConfirm();
    });
}

function aicliChangeUpperMode(target, previous, form) {
    var esc = window.escapeHtml || function (s) { return String(s == null ? '' : s); };
    // One check at a time: a second click of Apply while the first dialog is open must not
    // open a second dialog over it (the first one would then count as dismissed).
    if (window._aicliUpperBusy) return;
    window._aicliUpperBusy = true;
    aicliSyncStorageControls();
    // #790: Cancel, Escape and a failed check keep the pending choice. The drop-down stays on the
    // new value with its warning, and the Apply button stays lit, so the person can apply or change back.
    var restore = function () { window._aicliUpperBusy = false; aicliSyncStorageControls(); };
    $.getJSON('/plugins/unraid-aicliagents/AICliAjax.php?action=preflight_upper_mode&mode=' + encodeURIComponent(target) + '&csrf_token=' + csrf, function(pf) {
        // #880: a job that already runs is not an error dialog: the reason shows under the drop-down.
        if (pf.status !== 'ok' && pf.reason) { restore(); aicliJobNotice('upper', pf.message || 'Another storage job is running.'); return; }
        if (pf.status !== 'ok') { restore(); swal("Cannot change the writable layer", pf.message || "Check failed", "error"); return; }
        var rows = '';
        $.each(pf.homes || [], function(i, h) {
            rows += '<div style="padding:2px 0;"><b>' + esc(h.id) + '</b>: ' +
                (h.mounted ? 'now on ' + (h.live === 'zram' ? 'RAM' : 'disk') : 'not mounted') + ', ' +
                (h.needs_move ? ('will move (' + esc(h.mb) + ' MB)') : 'stays where it is') + '</div>';
        });
        var html = '<div style="text-align:left; line-height:1.5;">' + esc(pf.message || '') +
            (pf.moves > 0 ? '<div style="margin-top:10px; padding:8px 10px; border-radius:4px; background:rgba(234,179,8,0.12); border:1px solid rgba(234,179,8,0.4); font-size:12px;">' +
                '<i class="fa fa-exclamation-triangle"></i> <b>Your open workspaces will be closed</b> while the data moves. This can take several minutes for a large home. ' +
                'The move runs in the background: you can leave this page, and the Activity tray shows the progress.</div>' : '') +
            (rows ? '<div style="max-height:160px; overflow:auto; margin-top:10px; font-size:13px;" data-testid="upper-mode-homes">' + rows + '</div>' : '') + '</div>';
        aicliGuardedSwal({ title: "Move the writable layer to " + (target === 'zram' ? 'RAM' : 'disk') + "?", text: html, html: true, type: "warning",
               showCancelButton: true, confirmButtonText: pf.moves > 0 ? "Close workspaces and move" : "Save setting", cancelButtonText: "Cancel", closeOnConfirm: false }, restore, function() {
            swal.close();
            // #880: no whole-screen block. The request answers at once; the move runs in the background and the card shows its progress.
            aicliAjax('execute_upper_mode', { mode: target }, function(r) {
                window._aicliUpperBusy = false;
                if (r.status === 'accepted') {
                    window._aicliUpperStartedHere = true;
                    sessionStorage.removeItem('aicli_upper_move_dismissed');
                    renderUpperMoveStatus({ status: 'queued', target: target, message: r.message || 'The move is starting.' });
                    updateUpperMoveStatus();
                } else if (r.status === 'saved' || r.status === 'ok') {
                    window._aicliCurrentUpper = target;
                    window._aicliKindNotice.upper = r.message || 'Saved.';
                    aicliSyncStorageControls();
                } else if (r.reason) {
                    aicliJobNotice('upper', r.message || 'Another storage job is running.');
                } else {
                    aicliSyncStorageControls();
                    swal("Not moved", r.message || "Check debug.log", "error");
                }
            }).fail(function() {
                window._aicliUpperBusy = false;
                aicliSyncStorageControls();
                window._aicliKindNotice.upper = 'The server did not answer. Reload the page to see where the data is before you try again.';
                aicliSyncStorageControls();
            });
        });
    }).fail(function() { restore(); swal("Error", "Could not check the change. Try again.", "error"); });
}

// ---- Home storage, Agent storage and the writable layer: a change waits for Apply (#790) ----
// docs/specs/GLOBAL_STORAGE_BACKEND_MIGRATION.md "Pending change and Apply (#790)" and "Apply flow rules (#880)".
// Each of the three drop-downs shows the CURRENT state. A change away from it is only a pending choice:
// the drop-down turns the warning colour and the Apply button under it lights up with the spark border.
// Only Apply starts the move (aicliChangeStorageKind or aicliChangeUpperMode, with their check and confirm
// dialogs). A change back to the current state clears the warning. Nothing is kept across a page load.
// #880: a save-only Apply (the setting differs, every item is already on the target) only saves the setting:
// no dialog, no job, no lock. Storage work runs in the background, and only the kind that changes is locked.
var AICLI_MIXED = '__mixed';
var AICLI_STORAGE_CONTROLS = ['homes', 'agents', 'upper'];
// The saved value of each kind. The page value is the start; a finished migration moves it.
window._aicliCurrentStorage = window._aicliCurrentStorage || {
    homes: '<?= addslashes($config['storage_backend_homes'] ?? 'layering') ?>',
    agents: '<?= addslashes($config['storage_backend_agents'] ?? 'layering') ?>'
};
window._aicliCurrentUpper = window._aicliCurrentUpper || '<?= addslashes($config['storage_upper_mode'] ?? 'zram') ?>';
// The REAL state of each kind (from get_storage_kind_state), once it has been read.
window._aicliKindReal = window._aicliKindReal || {};
// #880: one lock and one busy flag for each control. A job of one kind never locks the other kind.
window._aicliStorageLocked = { homes: false, agents: false, upper: false }; // true while a job of that control runs: its select and Apply button are off
window._aicliEngineBusy = { homes: false, agents: false };                   // an Apply of that kind is being checked or sent
window._aicliKindNoticeJob = {};                                             // which notices came from a running job: they go when the job ends
window._aicliKindNotice = window._aicliKindNotice || {};                    // a plain sentence under a drop-down (a refusal or "Saved")
window._aicliKindOrphans = [];                                               // stored homes of users that do not exist
function aicliCurrentStorageMode(kind) { return window._aicliCurrentStorage[kind] || 'layering'; }
function aicliStorageSelects() { return $('select[name="storage_backend_homes"], select[name="storage_backend_agents"]'); }
function aicliKindSelect(kind) { return $('select[name="storage_backend_' + kind + '"]'); }
function aicliStorageSelect(ctl) { return ctl === 'upper' ? $('select[name="storage_upper_mode"]') : aicliKindSelect(ctl); }
function aicliKindWord(kind) { return kind === 'agents' ? 'agent storage' : 'home storage'; }
function aicliKindModeLabel(mode) { return mode === 'passthrough' ? 'Plain folders' : 'Compressed layers'; }
function aicliUpperWord(mode) { return mode === 'zram' ? 'RAM' : 'disk'; }
function aicliIsLocked(ctl) { return !!(window._aicliStorageLocked && window._aicliStorageLocked[ctl]); }
function aicliKindBusy(kind) { return !!(window._aicliEngineBusy && window._aicliEngineBusy[kind]); }
function aicliSetKindBusy(kind, on) { window._aicliEngineBusy[kind] = !!on; }
// The reasons the server gives for "another job runs" or "an earlier change waits for Continue or Put back".
// They show under the drop-down, as a sentence: never as an error dialog, never as a lock on the other kind.
// A refusal because a job runs shows under the drop-down and goes when the job ends (#880 review).
function aicliJobNotice(ctl, message) {
    window._aicliKindNotice[ctl] = message;
    window._aicliKindNoticeJob[ctl] = true;
    aicliSyncStorageControls();
}
function aicliClearJobNotices() {
    if (aicliIsLocked('homes') || aicliIsLocked('agents') || aicliIsLocked('upper') || window._aicliJobWaiting) return;
    Object.keys(window._aicliKindNoticeJob).forEach(function (ctl) { delete window._aicliKindNotice[ctl]; });
    window._aicliKindNoticeJob = {};
    aicliSyncStorageControls();
}
// #953: the server refuses an engine change when the Boot disk space report is old, partial or for other paths.
function aicliIsBootReportReason(r) { return !!(r && (r.reason === 'boot_report_stale' || r.reason === 'boot_report_paths')); }

// #953: measure the boot disk ONCE with the shared helper of the Boot disk space card, then call again(). No loop:
// the caller allows one retry only. done(false) means the helper is missing or the measure failed.
function aicliMeasureBootThen(again, failed) {
    var bs = window.aicliBootSpace;
    if (!bs || typeof bs.measureNow !== 'function') { failed(); return; }
    swal({ title: "Measuring the boot disk first...", text: "This takes a short time. The storage change continues by itself.", type: "info", showConfirmButton: false });
    bs.measureNow(function (answer) { if (answer) again(); else failed(); });
}

function aicliIsJobReason(r) { return !!(r && (r.reason === 'storage_job_active' || r.reason === 'storage_change_interrupted' || r.reason === 'storage_migration' || r.reason === 'storage_items_differ')); }

// The value the drop-down shows when nothing is pending: the real state, not only the saved setting.
// A kind with some items in each form shows the read-only "Mixed" entry.
function aicliStorageBaseline(ctl) {
    if (ctl === 'upper') return window._aicliCurrentUpper;
    var s = window._aicliKindReal[ctl];
    if (s && s.state === 'mixed') return AICLI_MIXED;
    if (s && s.state === 'plain') return 'passthrough';
    if (s && s.state === 'layers') return 'layering';
    return aicliCurrentStorageMode(ctl);
}
// The choice that waits for Apply, or '' when the drop-down shows the current state.
// A uniform real state that differs from the SAVED setting is also pending (#790): the drop-down shows the real state,
// and Apply only saves the setting, so new homes and agents follow it. It clears only when saved and real agree.
function aicliSaveOnly(ctl) {
    if (ctl === 'upper') return false;
    var s = window._aicliKindReal[ctl];
    if (!s || (s.state !== 'plain' && s.state !== 'layers')) return false;
    return aicliStorageBaseline(ctl) !== aicliCurrentStorageMode(ctl);
}
function aicliPendingTarget(ctl) {
    var sel = aicliStorageSelect(ctl);
    if (!sel.length) return '';
    var v = String(sel.val() || '');
    if (!v || v === AICLI_MIXED) return '';
    if (v !== aicliStorageBaseline(ctl)) return v;
    return aicliSaveOnly(ctl) ? v : '';
}
// How many items of a kind are not on the target form yet. 0 when the real state is not known or there are no items.
function aicliItemsToConvert(ctl, target) {
    var s = window._aicliKindReal[ctl];
    if (!s || s.state === 'none') return 0;
    return Math.max(0, Number(s.total || 0) - Number(target === 'passthrough' ? s.plain : s.layers));
}
// The label of an Apply button, for example "Apply: convert 1 home to compressed layers".
function aicliApplyLabel(ctl, target) {
    if (ctl === 'upper') return 'Apply: move the writable layer to ' + aicliUpperWord(target);
    var word = ctl === 'agents' ? 'agent' : 'home';
    if (target === aicliStorageBaseline(ctl) && aicliSaveOnly(ctl)) return 'Apply: make new ' + word + 's ' + aicliKindModeLabel(target).toLowerCase() + ' too';
    var n = aicliItemsToConvert(ctl, target);
    var mode = aicliKindModeLabel(target).toLowerCase();
    if (n > 0) return 'Apply: convert ' + n + ' ' + word + (n === 1 ? '' : 's') + ' to ' + mode;
    return 'Apply: change ' + word + ' storage to ' + mode;
}
// The sentence under the drop-down. It sits in a polite live region, so a screen reader says it.
function aicliPendingNote(ctl, target, base) {
    if (!target) {
        if (base === AICLI_MIXED) return 'Some ' + (ctl === 'agents' ? 'agents' : 'homes') + ' are plain folders and some use compressed layers. Choose one, then press Apply to convert the rest.';
        return '';
    }
    if (ctl === 'upper') return 'Not applied yet. Unsaved changes will be kept in ' + aicliUpperWord(target) + ' after you press Apply.';
    if (target === base && aicliSaveOnly(ctl)) return 'Not applied yet. All ' + (ctl === 'agents' ? 'agents' : 'homes') + ' are ' + aicliKindModeLabel(target) + ', but the setting is ' + aicliKindModeLabel(aicliCurrentStorageMode(ctl)) + ', so new ' + (ctl === 'agents' ? 'agents' : 'homes') + ' are not. Press Apply to save the setting. Nothing is converted.';
    var n = aicliItemsToConvert(ctl, target);
    var what = n > 0 ? n + ' ' + (ctl === 'agents' ? 'agent' : 'home') + (n === 1 ? '' : 's') : (ctl === 'agents' ? 'Agent' : 'Home') + ' storage';
    return 'Not applied yet. ' + what + (n > 0 ? ' will be converted to ' : ' will change to ') + aicliKindModeLabel(target) + ' when you press Apply.';
}

// Draw the three controls from the current state and the pending choice. Call it after any change of either.
function aicliSyncStorageControls() {
    AICLI_STORAGE_CONTROLS.forEach(function (ctl) {
        var sel = aicliStorageSelect(ctl);
        if (!sel.length) return;
        var base = aicliStorageBaseline(ctl);
        var prev = sel.attr('data-aicli-base');
        var wasPending = prev !== undefined && String(sel.val() || '') !== prev;
        var mixedOpt = sel.find('option[data-aicli-mixed]');
        if (base === AICLI_MIXED) {
            var st = window._aicliKindReal[ctl] || {};
            if (!mixedOpt.length) mixedOpt = $('<option data-aicli-mixed="1">').val(AICLI_MIXED).prependTo(sel);
            mixedOpt.text('Mixed: ' + Number(st.plain || 0) + ' plain, ' + Number(st.layers || 0) + ' compressed');
        } else if (mixedOpt.length) {
            mixedOpt.remove();
            mixedOpt = $();
        }
        if (!wasPending) sel.val(base);
        sel.attr('data-aicli-base', base);
        // The card status line (settings-cards.js) names the CURRENT state, never a pending choice.
        if (ctl !== 'upper') sel.attr('data-aicli-status-text', base === AICLI_MIXED ? 'Mixed' : aicliKindModeLabel(base));
        var target = aicliPendingTarget(ctl);
        // The Mixed entry cannot be chosen again once the person has left it.
        mixedOpt.prop('disabled', String(sel.val()) !== AICLI_MIXED);
        sel.toggleClass('aicli-pending', !!target).toggleClass('aicli-mixed', !target && String(sel.val()) === AICLI_MIXED);
        // #880: only the control whose job runs is locked. The other kind stays usable.
        var locked = aicliIsLocked(ctl);
        sel.prop('disabled', locked);
        var busy = ctl === 'upper' ? !!window._aicliUpperBusy : aicliKindBusy(ctl);
        var btn = $('#aicli-apply-' + ctl);
        btn.prop('hidden', !target).toggleClass('aicli-spark', !!target).prop('disabled', locked || busy);
        if (target) btn.text(aicliApplyLabel(ctl, target));
        // A plain sentence from the server (a refusal, or "Saved") wins over the pending note until the person changes the drop-down.
        $('#aicli-kind-state-' + ctl).text(window._aicliKindNotice[ctl] || aicliPendingNote(ctl, target, base));
    });
}
function aicliStorageChanged(ctl) {
    if (ctl) { delete window._aicliKindNotice[ctl]; delete window._aicliKindNoticeJob[ctl]; }
    aicliSyncStorageControls();
}
// The Apply button: start the move for the pending choice, through the check and confirm dialogs of the move.
// A save-only choice (every item is on the target, only the setting differs) saves the setting at once: no dialog, no job.
function aicliApplyStorage(ctl) {
    var target = aicliPendingTarget(ctl);
    if (!target) { aicliSyncStorageControls(); return; }
    delete window._aicliKindNotice[ctl];
    var form = document.getElementById('aicli-settings-form');
    if (ctl === 'upper') aicliChangeUpperMode(target, window._aicliCurrentUpper, form);
    else if (target === aicliStorageBaseline(ctl) && aicliSaveOnly(ctl)) aicliSaveStorageSetting(ctl, target);
    else aicliChangeStorageKind(ctl, target, aicliCurrentStorageMode(ctl), form);
}
// Lock the controls of the kinds in `kinds` (a list of "homes" and "agents") and unlock the other kind.
// The writable layer ("upper") has its own lock (aicliSetUpperLocked).
function aicliSetKindLocks(kinds) {
    ['homes', 'agents'].forEach(function (k) { window._aicliStorageLocked[k] = kinds.indexOf(k) !== -1; });
    aicliSyncStorageControls();
}
function aicliSetUpperLocked(on) {
    window._aicliStorageLocked.upper = !!on;
    aicliSyncStorageControls();
}
function aicliInitStorageControls() {
    AICLI_STORAGE_CONTROLS.forEach(function (ctl) {
        var sel = aicliStorageSelect(ctl);
        if (!sel.length || sel.attr('data-aicli-base') !== undefined) return;
        // The page shows the saved value. A browser that restores form values after a reload must not bring back
        // an old pending choice (#790): the option the server marked as selected is the start.
        var shown = sel.find('option[selected]').val();
        if (shown !== undefined) sel.val(shown);
        sel.attr('data-aicli-base', String(sel.val() || ''));
    });
    // Coming back through the back button (a page kept in memory) also shows the current state, not a pending choice.
    window.addEventListener('pageshow', function (e) {
        if (!e.persisted) return;
        AICLI_STORAGE_CONTROLS.forEach(function (ctl) { aicliStorageSelect(ctl).val(aicliStorageBaseline(ctl)); });
        aicliSyncStorageControls();
    });
    // A browser without registered custom properties cannot animate the spark: the ring stays still.
    if (!(window.CSS && typeof CSS.registerProperty === 'function')) document.documentElement.setAttribute('data-aicli-spark', 'static');
}

// The REAL state of each kind, from the storage status and not from the saved value, so a home that was converted
// by hand shows at once as "Mixed: ...". The state is the drop-down's current value.
function aicliRenderKindState(r) {
    // Phase 5: "Save unsaved home changes every" (and Save now) has no use when every home is a plain folder.
    if (r && r.homes) {
        var allPlain = r.homes.state === 'plain';
        $('#aicli-bake-hide').remove(); // the render-time guess from the saved kind gives way to the real state
        $('[data-aicli-hide-plain-homes]').each(function () { this.hidden = allPlain; });
    }
    ['homes', 'agents'].forEach(function (kind) {
        if (!r || !r[kind]) return;
        window._aicliKindReal[kind] = r[kind];
        // The server's saved value is the truth for "saved" (another tab may have changed it).
        if (r[kind].saved === 'layering' || r[kind].saved === 'passthrough') window._aicliCurrentStorage[kind] = r[kind].saved;
    });
    window._aicliKindOrphans = (r && Array.isArray(r.orphans)) ? r.orphans : [];
    aicliRenderOrphans();
    aicliSyncStorageControls();
}
// #880: stored homes of users that do not exist are not items. One plain line says so; nothing converts them.
function aicliRenderOrphans() {
    var box = $('#aicli-kind-orphans-homes');
    if (!box.length) return;
    var ids = (window._aicliKindOrphans || []).map(function (o) { return String(o.id); });
    if (!ids.length) { box.prop('hidden', true).text(''); return; }
    box.text(ids.length === 1
        ? 'One stored home has no matching user on this server (' + ids[0] + '). The card does not count it and Apply does not convert it.'
        : ids.length + ' stored homes have no matching user on this server (' + ids.join(', ') + '). The card does not count them and Apply does not convert them.');
    box.prop('hidden', false);
}
function aicliLoadKindState() {
    if (!$('#aicli-kind-state-homes').length) return;
    $.getJSON('/plugins/unraid-aicliagents/AICliAjax.php?action=get_storage_kind_state&csrf_token=' + encodeURIComponent(csrf))
        .done(aicliRenderKindState);
}

// #880: save only the setting of one kind. Every item is on the target already, so nothing converts: no job,
// no lock, no dialog about converting or closing workspaces. The server answers "saved" or gives a reason.
function aicliSaveStorageSetting(kind, mode) {
    if (aicliKindBusy(kind)) return;
    aicliSetKindBusy(kind, true);
    aicliSyncStorageControls();
    var word = kind === 'agents' ? 'agent' : 'home';
    aicliAjax('execute_storage_backend', { mode: mode, kind: kind, ack_wear: 0, save_only: 1 }, function(r) {
        aicliSetKindBusy(kind, false);
        if (r.status === 'saved') {
            window._aicliCurrentStorage[kind] = mode;
            delete window._aicliKindReal[kind]; // the saved value is the state until the real state is read again
            window._aicliKindNotice[kind] = 'Saved. New ' + word + 's will use ' + aicliKindModeLabel(mode).toLowerCase() + '.';
            aicliSyncStorageControls();
            aicliLoadKindState();
        } else {
            window._aicliKindNotice[kind] = r.message || 'The setting could not be saved. Try again.';
            aicliSyncStorageControls();
        }
    }).fail(function() {
        aicliSetKindBusy(kind, false);
        window._aicliKindNotice[kind] = 'The server did not answer. Reload the page and check the setting.';
        aicliSyncStorageControls();
    });
}

// Convert one kind (homes or agents) to newMode. Only the Apply button calls it. The kind may be mixed: then only
// the items that are not on newMode yet convert.
function aicliChangeStorageKind(kind, newMode, curMode, form, retried) {
    if (aicliKindBusy(kind)) return;
    aicliSetKindBusy(kind, true);
    aicliSyncStorageControls();
    // Cancel, Escape and a failed check keep the pending choice (warning and spark stay); the person can apply or change back.
    var restoreEngine = function () { aicliSetKindBusy(kind, false); aicliSyncStorageControls(); };
    var word = aicliKindWord(kind);
    var q = '&mode=' + encodeURIComponent(newMode) + '&kind=' + encodeURIComponent(kind);
    $.getJSON('/plugins/unraid-aicliagents/AICliAjax.php?action=preflight_storage_backend' + q + '&csrf_token=' + csrf, function(pf) {
        // #880: "another job runs" is a sentence under the drop-down, not an error dialog.
        if (pf.status !== 'ok' && aicliIsJobReason(pf)) { restoreEngine(); aicliJobNotice(kind, pf.message); return; }
        if (pf.status !== 'ok' && aicliIsBootReportReason(pf) && !retried) {
            // #953: measure once, then send the same request once more. A second refusal shows the server message.
            aicliMeasureBootThen(function () { restoreEngine(); aicliChangeStorageKind(kind, newMode, curMode, form, true); },
                function () { restoreEngine(); swal("Error", pf.message || "Storage check failed", "error"); });
            return;
        }
        if (pf.status !== 'ok') { restoreEngine(); swal("Error", pf.message || "Storage check failed", "error"); return; }
        var msg = pf.message || ('This will convert ' + word + ' to ' + aicliKindModeLabel(newMode).toLowerCase() + '.');
        aicliGuardedSwal({ title: "Change " + word + "?", text: msg, type: "warning", showCancelButton: true, confirmButtonText: kind === 'agents' ? "Convert agents" : "Convert homes", cancelButtonText: "Cancel", closeOnConfirm: false, showLoaderOnConfirm: true }, restoreEngine, function() {
            sessionStorage.removeItem('aicli_backend_migration_dismissed');
            renderBackendMigrationStatus({ status: 'queued', kind: kind, target: newMode, message: 'Starting the migration…' });
            var sendExecute = function (executeRetried) { aicliAjax('execute_storage_backend', { mode: newMode, kind: kind, ack_wear: 1 }, function(r) {
                if (aicliIsBootReportReason(r) && !executeRetried) {
                    // #953: the report went old while the dialog was open. Measure once and send once more.
                    aicliMeasureBootThen(function () { renderBackendMigrationStatus({ status: 'queued', kind: kind, target: newMode, message: 'Starting the migration…' }); sendExecute(true); },
                        function () { restoreEngine(); renderBackendMigrationStatus({ status: 'error', kind: kind, from: curMode, target: newMode, message: r.message || 'Storage migration failed.' }); swal("Migration Failed", r.message || "Check debug.log", "error"); });
                    return;
                }
                if (r.status === 'accepted') {
                    window._aicliBackendMigrationStartedHere = true;
                    // The record on the server now holds the lock of this kind; the page reads it from there.
                    aicliSetKindBusy(kind, false);
                    if (typeof swal.close === 'function') swal.close();
                    updateBackendMigrationStatus();
                } else if (r.status === 'saved') {
                    // Every item was on the new kind already: only the setting changed.
                    window._aicliCurrentStorage[kind] = newMode;
                    delete window._aicliKindReal[kind]; // the saved value is the state until the real state is read again
                    aicliSetKindBusy(kind, false);
                    renderBackendMigrationStatus({ status: 'idle' });
                    if (typeof swal.close === 'function') swal.close();
                    aicliLoadKindState();
                } else if (aicliIsJobReason(r)) {
                    // Another job runs, or an earlier change waits: say so under the drop-down. The real record stays on screen.
                    restoreEngine();
                    if (typeof swal.close === 'function') swal.close();
                    if (r.reason === 'storage_items_differ') { window._aicliKindNotice[kind] = r.message; aicliSyncStorageControls(); } else aicliJobNotice(kind, r.message);
                    updateBackendMigrationStatus();
                } else {
                    restoreEngine();
                    renderBackendMigrationStatus({ status: 'error', kind: kind, from: curMode, target: newMode, message: r.message || 'Storage migration failed.' });
                    swal("Migration Failed", r.message || "Check debug.log", "error");
                }
            }).fail(function() {
                // A response can be lost after the detached worker starts.
                // Close the prompt and use the saved state as the source of truth.
                window._aicliBackendMigrationStartedHere = true;
                aicliSetKindBusy(kind, false);
                if (typeof swal.close === 'function') swal.close();
                updateBackendMigrationStatus();
            }); };
            sendExecute(false);
        });
    }).fail(function() { restoreEngine(); swal("Error", "Could not check the change. Try again.", "error"); });
}

function showMigrateOverlay() {
    $('#aicli-migrate-overlay').remove();
    $('body').append(
        '<div id="aicli-migrate-overlay" style="position:fixed; inset:0; z-index:3000000; background:rgba(0,0,0,0.7); backdrop-filter:blur(6px); display:flex; align-items:center; justify-content:center;">' +
            '<div style="background:var(--background-color, #fff); border:1px solid var(--border-color, #ccc); border-radius:8px; padding:30px min(40px, 5vw); min-width:min(400px, calc(100vw - 32px)); max-width:min(600px, calc(100vw - 32px)); box-sizing:border-box; overflow-wrap:anywhere; text-align:center; box-shadow:0 20px 60px rgba(0,0,0,0.3);">' +
                '<i class="fa fa-truck fa-2x" style="color:var(--orange, #ff8c00); margin-bottom:16px;"></i>' +
                '<h3 id="migrate-step" style="margin:0 0 12px 0;">Preparing migration...</h3>' +
                '<div style="width:100%; height:8px; background:var(--mild-background-color, #eee); border-radius:4px; overflow:hidden; margin-bottom:10px;">' +
                    '<div id="migrate-bar" style="height:100%; width:0%; background:var(--orange, #ff8c00); transition:width 0.3s;"></div>' +
                '</div>' +
                '<div id="migrate-file" style="font-family:monospace; font-size:11px; opacity:0.6; min-height:16px;"></div>' +
            '</div>' +
        '</div>'
    );
}

function updateMigrateOverlay(step, progress, file) {
    $('#migrate-step').text(step || 'Working...');
    $('#migrate-bar').css('width', (progress || 0) + '%');
    if (file) $('#migrate-file').text(file);
}

function hideMigrateOverlay() {
    $('#aicli-migrate-overlay').fadeOut(200, function() { $(this).remove(); });
}

function renderBackendMigrationStatus(s) {
    var box = $('#aicli-backend-migration-status');
    if (!box.length) return;
    if (!s || !s.status || s.status === 'idle') {
        box.prop('hidden', true).empty();
        // #880: no job on the server, so no kind stays locked.
        aicliSetKindLocks([]);
        window._aicliJobWaiting = false;
        aicliClearJobNotices();
        return;
    }
    var dismissedStartedAt = Number(sessionStorage.getItem('aicli_backend_migration_dismissed') || 0);
    var statusStartedAt = Number(s.started_at || 0);
    var interrupted = s.status === 'interrupted';
    // An interrupted record WITH changed items waits for Continue or Put back and keeps the kind locked.
    // One with NO changed items did not start and changed nothing (the server clears it): it is a finished record with Dismiss.
    // The server marks a record "recoverable" when items changed, an item may be half converted, or workspaces were closed.
    var hasChanged = s.recoverable === true || (Array.isArray(s.migrated) && s.migrated.length > 0);
    var waiting = interrupted && hasChanged;
    var running = s.status === 'running' || s.status === 'queued' || waiting;
    // Say which kind converts: homes, agents, or (an older request) both.
    var kindWord = s.kind === 'homes' ? 'Home storage' : (s.kind === 'agents' ? 'Agent storage' : 'Storage');
    var kindNames = s.kind === 'homes' ? ['homes'] : (s.kind === 'agents' ? ['agents'] : ['homes', 'agents']);
    // Only the kind of this record is locked (#880). The record decides, also when the person has dismissed the box.
    aicliSetKindLocks(running ? kindNames : []);
    window._aicliJobWaiting = running;
    if (!running) aicliClearJobNotices();
    if (dismissedStartedAt > 0 && statusStartedAt > 0 && statusStartedAt <= dismissedStartedAt && !running) {
        box.prop('hidden', true).empty();
        return;
    }
    if (dismissedStartedAt > 0 && statusStartedAt > dismissedStartedAt) sessionStorage.removeItem('aicli_backend_migration_dismissed');
    box.prop('hidden', false).empty();
    if (waiting) kindNames.forEach(function (k) { aicliSetKindBusy(k, false); }); // the job is not in flight: nothing is being sent
    var title = s.status === 'queued' ? kindWord + ' migration starting'
        : (s.phase === 'rolling_back' ? 'Restoring ' + kindWord.toLowerCase() + ' after a conversion problem'
        : (waiting ? kindWord + ' migration stopped' : (running ? kindWord + ' migration in progress'
        : (interrupted ? kindWord + ' change did not start'
        : (s.status === 'complete' ? kindWord + ' migration complete' : kindWord + ' migration needs attention')))));
    var target = s.target === 'passthrough' ? 'Plain folders' : (s.target === 'layering' ? 'Compressed layers' : '');
    $('<strong>').text(title).appendTo(box);
    $('<div>').text((target ? 'Target: ' + target + '. ' : '') + (s.message || '')).appendTo(box);
    if (running && Number(s.total) > 0) {
        var current = s.current ? 'Current item: ' + s.current + '. ' : '';
        $('<div>').text(current + Number(s.completed || 0) + ' of ' + Number(s.total) + ' complete.').appendTo(box);
        $('<progress>').attr({ max: Number(s.total), value: Number(s.completed || 0), 'aria-label': 'Storage migration progress' }).css({ width: '100%', marginTop: '6px' }).appendTo(box);
    } else if (running) {
        $('<div>').text(s.message || 'Workspaces cannot open until the migration finishes.').appendTo(box);
    }
    if (waiting) {
        $('<button type="button">').text('Continue').css({ marginTop: '6px', marginRight: '6px' }).on('click', function() { aicliRecoverBackendMigration('continue'); }).appendTo(box);
        $('<button type="button">').text('Put back').css({ marginTop: '6px' }).on('click', function() { aicliRecoverBackendMigration('rollback'); }).appendTo(box);
    }
    if (!running) {
        // Set the select(s) of the migrated kind from a finished record ONCE per record, not on
        // every poll: a later poll must not move a select back while the person picks a new
        // value and its confirmation is open.
        // A person who already picked another value keeps the choice, also before the
        // first reply arrives (the 400 ms save delay, the check, the open warning): the
        // record then moves only the baseline that Cancel restores (#702).
        var recordKey = String(s.started_at || '') + ':' + String(s.status || '');
        var choosing = false;
        kindNames.forEach(function (k) {
            if (aicliKindBusy(k)) choosing = true;
            if (aicliPendingTarget(k)) choosing = true; // a pending choice (#790) is never moved by a status record
        });
        var firstSeen = !choosing && window._aicliBackendStatusApplied !== recordKey;
        if (!choosing) window._aicliBackendStatusApplied = recordKey;
        kindNames.forEach(function (k) {
            if (firstSeen && s.status === 'complete' && target) aicliKindSelect(k).val(s.target);
            // #899: drop the old reading of the real state only once for each record, not on every status check.
            if (s.status === 'complete' && s.target) { window._aicliCurrentStorage[k] = s.target; if (firstSeen) delete window._aicliKindReal[k]; }
            if ((s.status === 'error' || interrupted) && s.from) { window._aicliCurrentStorage[k] = s.from; if (firstSeen) delete window._aicliKindReal[k]; }
            if (firstSeen && (s.status === 'error' || interrupted) && s.from) aicliKindSelect(k).val(s.from);
            if (firstSeen && (s.status === 'error' || interrupted || s.status === 'complete')) aicliSetKindBusy(k, false);
        });
        aicliSyncStorageControls();
        // Read the real state once for each finished record, also when a pending choice kept the drop-down from moving.
        if (s.status !== 'queued' && (firstSeen || window._aicliBackendStateLoaded !== recordKey)) { window._aicliBackendStateLoaded = recordKey; aicliLoadKindState(); }
        if (s.status === 'complete' && window._aicliBackendMigrationStartedHere) {
            window._aicliBackendMigrationStartedHere = false;
            setTimeout(safeReload, 800);
        }
        $('<button type="button">').text('Dismiss').css({ marginTop: '6px' }).on('click', function() {
            sessionStorage.setItem('aicli_backend_migration_dismissed', String(Number(s.started_at || Date.now())));
            box.prop('hidden', true).empty();
        }).appendTo(box);
    }
}

function aicliRecoverBackendMigration(operation) {
    aicliAjax('storage_backend_migration_recovery', { operation: operation }, function(r) {
        if (r && r.status === 'cleared') {
            // Nothing was changed, so nothing is put back and no workspace closes (#880).
            updateBackendMigrationStatus();
            aicliLoadKindState();
            return;
        }
        if (!r || r.status !== 'accepted') {
            if (typeof window.swal === 'function') window.swal('Storage recovery did not start', (r && r.message) || 'Try again after you check the storage status.', 'error');
            return;
        }
        sessionStorage.removeItem('aicli_backend_migration_dismissed');
        renderBackendMigrationStatus({ status: 'queued', message: r.message || 'Storage recovery is starting.' });
        updateBackendMigrationStatus();
        if (window.aicliBootSpace && typeof window.aicliBootSpace.refresh === 'function') window.aicliBootSpace.refresh();
    });
}
window.aicliRecoverBackendMigration = aicliRecoverBackendMigration;

function updateBackendMigrationStatus() {
    if (!$('#aicli-backend-migration-status').length) return;
    $.getJSON('/plugins/unraid-aicliagents/AICliAjax.php?action=storage_backend_migration_status&csrf_token=' + encodeURIComponent(csrf))
        .done(renderBackendMigrationStatus);
}

// #880: the move of the writable layer is a background job. This box shows its progress under the drop-down; only the
// writable-layer control is locked while it runs. A finished or failed move shows its result with Dismiss.
function renderUpperMoveStatus(s) {
    var box = $('#aicli-upper-move-status');
    if (!box.length) return;
    if (!s || !s.status || s.status === 'idle') {
        box.prop('hidden', true).empty();
        aicliSetUpperLocked(false);
        aicliClearJobNotices();
        return;
    }
    var running = s.status === 'queued' || s.status === 'running';
    aicliSetUpperLocked(running);
    if (!running) aicliClearJobNotices();
    var dismissed = Number(sessionStorage.getItem('aicli_upper_move_dismissed') || 0);
    var startedAt = Number(s.started_at || 0);
    if (!running && dismissed > 0 && startedAt > 0 && startedAt <= dismissed) { box.prop('hidden', true).empty(); return; }
    var where = s.target === 'disk' ? 'disk' : 'RAM';
    box.prop('hidden', false).empty();
    $('<strong>').text(running ? 'Moving the writable layer to ' + where
        : (s.status === 'complete' ? 'The writable layer moved to ' + where : 'The writable layer did not move')).appendTo(box);
    $('<div>').text(s.message || '').appendTo(box);
    if (running && Number(s.total) > 0) {
        $('<div>').text((s.current ? 'Current home: ' + s.current + '. ' : '') + Number(s.completed || 0) + ' of ' + Number(s.total) + ' complete.').appendTo(box);
        $('<progress>').attr({ max: Number(s.total), value: Number(s.completed || 0), 'aria-label': 'Writable layer move progress' }).css({ width: '100%', marginTop: '6px' }).appendTo(box);
    }
    if (!running) {
        if (s.status === 'complete' && s.target) window._aicliCurrentUpper = s.target;
        // A failed move leaves the setting on the earlier placement: that is the real setting, also after a reload.
        if (s.status === 'error' && (s.previous === 'zram' || s.previous === 'disk')) window._aicliCurrentUpper = s.previous;
        // The server puts the old setting back when a home did not move: the drop-down shows the setting again.
        var recordKey = String(s.started_at || '') + ':' + String(s.status || '');
        if (window._aicliUpperStatusApplied !== recordKey && !aicliPendingTarget('upper')) {
            window._aicliUpperStatusApplied = recordKey;
            aicliStorageSelect('upper').val(window._aicliCurrentUpper);
        }
        aicliSyncStorageControls();
        $('<button type="button">').text('Dismiss').css({ marginTop: '6px' }).on('click', function() {
            sessionStorage.setItem('aicli_upper_move_dismissed', String(Number(s.started_at || Date.now())));
            box.prop('hidden', true).empty();
        }).appendTo(box);
    }
}

function updateUpperMoveStatus() {
    if (!$('#aicli-upper-move-status').length) return;
    $.getJSON('/plugins/unraid-aicliagents/AICliAjax.php?action=upper_mode_status&csrf_token=' + encodeURIComponent(csrf))
        .done(renderUpperMoveStatus);
}

// The shared folder browser. HOME_BACKUP.md "2026-09-24 follow-up": it has a
// "New folder" action for every caller; a caller opts out with
// openPathPicker(id, { allowCreate: false }). The folder is made on the server
// (picker_create_folder: one name, inside the browser's roots, never through a
// /mnt/user FUSE share) and the browser then opens it.
function aicliPickerFolderNameError(name, allowHidden) {
    if (!name) return 'Type a name for the new folder.';
    if (name.length > 64) return 'Use a name of 64 characters or fewer.';
    if (name === '.' || name === '..' || name.indexOf('/') !== -1 || name.indexOf('\\') !== -1) return 'Type one folder name, not a path.';
    if (name.charAt(0) === '.' && !allowHidden) return 'A name that starts with a dot makes a hidden folder. Use another name.';
    if (!/^[A-Za-z0-9 ._+@,()-]+$/.test(name)) return 'Use only letters, digits, spaces and . _ - + @ , ( ) in the name.';
    if (/^[- ]/.test(name)) return 'The name cannot start with a dash or a space.';
    if (/[. ]$/.test(name)) return 'The name cannot end with a dot or a space.';
    return '';
}

// Escape inside the folder browser: close the New folder row first, then the
// browser. Returns 'form', 'picker' or '' (nothing was open). The Backup
// dialog's own key handler calls this so one Escape closes one layer.
function aicliPathPickerEscape() {
    var picker = document.getElementById('aicli-path-picker-backdrop');
    if (!picker) return '';
    var row = document.getElementById('pp-new-row');
    if (row && !row.hidden) {
        row.hidden = true;
        $('#pp-new-error').removeAttr('role').text('');
        $('#pp-new-folder').trigger('focus');
        return 'form';
    }
    $(picker).remove();
    return 'picker';
}

function openPathPicker(id, opts) {
    opts = opts || {};
    const allowCreate = opts.allowCreate !== false;
    const allowHidden = !!opts.allowHidden;
    const input = $('#' + id);
    let startPath = input.val() || '/mnt';
    if (startPath.length > 1 && startPath.endsWith('/')) startPath = startPath.slice(0, -1);

    // Remove any existing picker
    $('#aicli-path-picker-backdrop').remove();

    let selectedPath = null;
    let currentDir = startPath;
    let lastClick = { time: 0, path: '' };
    // Only the newest listing may change the picker. A slow earlier reply
    // (the folder the picker opened on) otherwise arrived after the folder
    // the user typed and moved Select back to it (HOME_BACKUP.md, 2026-09-24).
    let browseSeq = 0;

    function browse(path) {
        const seq = ++browseSeq;
        currentDir = path;
        $('#pp-current-path').val(path);
        $('#pp-dir-list').html('<div style="padding:20px; text-align:center; opacity:0.5;"><i class="fa fa-spinner fa-spin"></i></div>');
        $.getJSON('/plugins/unraid-aicliagents/AICliAjax.php?action=list_dir&path=' + encodeURIComponent(path) + '&csrf_token=' + csrf, function(data) {
            if (seq !== browseSeq) return;
            if (data.status !== 'ok') {
                // Path unreadable or missing — walk up to the nearest readable ancestor
                // so the overlay still opens when the saved setting points at a deleted dir.
                const parent = path.replace(/\/+[^\/]+\/*$/, '') || '/';
                if (parent === path) {
                    $('#pp-dir-list').html('<div style="padding:30px; text-align:center; opacity:0.5;"><i class="fa fa-exclamation-triangle" style="font-size:24px; display:block; margin-bottom:8px;"></i>Cannot read directory</div>');
                    return;
                }
                browse(parent);
                return;
            }
            currentDir = data.path;
            $('#pp-current-path').val(data.path);
            let html = '';
            $.each(data.items || [], function(i, item) {
                const icon = item.name === '..' ? 'fa-level-up' : 'fa-folder';
                const iconColor = item.name === '..' ? 'inherit' : 'var(--orange, #e68a00)';
                // "Up one level" and a folder that only leads to allowed ones open on one click or tap.
                const openOnly = item.name === '..' || item.selectable === false;
                const nameAttr = $('<div>').text(item.name).html().replace(/"/g, '&quot;');
                html += '<div class="pp-dir-item" data-path="' + $('<div>').text(item.path).html() + '"' + (openOnly ? ' data-open-only="1"' : '') + '>' +
                    '<i class="fa ' + icon + '" style="color:' + iconColor + '; opacity:0.7;"></i>' +
                    '<span>' + $('<div>').text(item.name).html() + '</span>' +
                    (item.name === '..' ? '' : '<button type="button" class="pp-dir-open" title="Open" aria-label="Open ' + nameAttr + '"><i class="fa fa-angle-right"></i></button>') +
                    '</div>';
            });
            if (!html) html = '<div style="padding:30px; text-align:center; opacity:0.4;"><i class="fa fa-folder-open-o" style="font-size:24px; display:block; margin-bottom:8px;"></i>Empty directory</div>';
            $('#pp-dir-list').html(html);
            selectedPath = null;
            $('.pp-dir-item').removeClass('selected');

            // Bind click handlers
            // The row arrow opens the folder with one click or tap (a double tap is unreliable on touch screens).
            $('.pp-dir-open').on('click', function(e) {
                e.stopPropagation();
                browse($(this).closest('.pp-dir-item').data('path'));
                lastClick = { time: 0, path: '' };
            });
            $('.pp-dir-item').on('click', function() {
                const itemPath = $(this).data('path');
                const now = Date.now();
                if ($(this).data('open-only') || (lastClick.path === itemPath && (now - lastClick.time) < 350)) {
                    // Double click, "Up one level" or a folder that only leads to allowed ones: drill in
                    browse(itemPath);
                    lastClick = { time: 0, path: '' };
                } else {
                    // Single click: select
                    lastClick = { time: now, path: itemPath };
                    selectedPath = itemPath;
                    $('.pp-dir-item').removeClass('selected');
                    $(this).addClass('selected');
                }
            });
        }).fail(function() { browse('/'); });
    }

    const newFolderHtml = allowCreate
        ? '<div id="pp-new-row" class="pp-new-row" hidden>' +
              '<div class="pp-new-fields">' +
                  '<input type="text" id="pp-new-name" class="pp-new-name" maxlength="64" autocomplete="off" spellcheck="false" aria-label="New folder name" aria-describedby="pp-new-error" placeholder="New folder name">' +
                  '<button type="button" class="pp-btn-confirm pp-new-create" id="pp-new-create">Create</button>' +
                  '<button type="button" class="pp-btn-cancel pp-new-cancel" id="pp-new-cancel">Cancel</button>' +
              '</div>' +
              '<div id="pp-new-error" class="pp-new-error"></div>' +
          '</div>'
        : '';

    // Build modal HTML
    const modal = $('<div id="aicli-path-picker-backdrop" class="pp-backdrop">' +
        '<div class="pp-modal" role="dialog" aria-modal="true" aria-labelledby="pp-title">' +
            '<div class="pp-header"><span class="pp-title" id="pp-title"><i class="fa fa-folder-open" style="color:var(--orange, #e68a00);" aria-hidden="true"></i> Select Directory</span></div>' +
            '<div class="pp-body">' +
                '<div class="pp-path-bar"><i class="fa fa-hdd-o"></i>' +
                    '<input type="text" id="pp-current-path" aria-label="Folder path" value="' + $('<div>').text(startPath).html() + '" style="flex:1; background:transparent; border:none; color:inherit; font:inherit; font-family:monospace; font-size:12px; padding:2px 4px; outline:none; min-width:0;" spellcheck="false">' +
                '</div>' +
                newFolderHtml +
                '<div id="pp-dir-list" class="pp-dir-list" tabindex="0" aria-label="Folders"></div>' +
            '</div>' +
            '<div class="pp-footer">' +
                (allowCreate ? '<button type="button" class="pp-btn-cancel pp-new-folder" id="pp-new-folder" aria-controls="pp-new-row" aria-expanded="false"><i class="fa fa-plus" aria-hidden="true"></i> New folder</button>' : '') +
                '<button type="button" class="pp-btn-cancel" id="pp-cancel">Cancel</button>' +
                '<button type="button" class="pp-btn-confirm" id="pp-confirm"><i class="fa fa-check"></i> Select</button>' +
            '</div>' +
        '</div>' +
    '</div>');

    $('body').append(modal);

    // Path input: navigate on Enter or paste
    $('#pp-current-path').on('keydown', function(e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            var typed = $(this).val().trim();
            if (typed) browse(typed);
        }
    }).on('paste', function() {
        var el = this;
        setTimeout(function() {
            var pasted = $(el).val().trim();
            if (pasted) browse(pasted);
        }, 50);
    });

    // New folder: an inline name field, checked here and again on the server.
    function newFolderError(msg) {
        var box = $('#pp-new-error');
        if (msg) box.attr('role', 'alert').text(msg); else box.removeAttr('role').text('');
        $('#pp-new-name').attr('aria-invalid', msg ? 'true' : 'false');
    }
    function closeNewFolder() {
        $('#pp-new-row').prop('hidden', true);
        $('#pp-new-folder').attr('aria-expanded', 'false');
        newFolderError('');
    }
    function createFolder() {
        var name = String($('#pp-new-name').val() || '').trim();
        var err = aicliPickerFolderNameError(name, allowHidden);
        if (err) { newFolderError(err); $('#pp-new-name').trigger('focus'); return; }
        var parent = currentDir;
        var btn = $('#pp-new-create').prop('disabled', true);
        newFolderError('');
        aicliAjax('picker_create_folder', { parent: parent, name: name, allow_hidden: allowHidden ? 1 : 0 }, function(r) {
            btn.prop('disabled', false);
            if (!r || r.status !== 'ok' || !r.path) {
                newFolderError((r && r.message) || 'The folder could not be made.');
                $('#pp-new-name').trigger('focus');
                return;
            }
            closeNewFolder();
            $('#pp-new-name').val('');
            browse(r.path); // open the new folder
            $('#pp-confirm').trigger('focus');
        }).fail(function() {
            btn.prop('disabled', false);
            newFolderError('The server did not answer. The folder was not made.');
        });
    }
    $('#pp-new-folder').on('click', function() {
        var row = $('#pp-new-row');
        if (!row.prop('hidden')) { closeNewFolder(); $(this).trigger('focus'); return; }
        row.prop('hidden', false);
        $(this).attr('aria-expanded', 'true');
        newFolderError('');
        $('#pp-new-name').val('').trigger('focus');
    });
    $('#pp-new-create').on('click', createFolder);
    $('#pp-new-cancel').on('click', function() { closeNewFolder(); $('#pp-new-folder').trigger('focus'); });
    $('#pp-new-name').on('keydown', function(e) {
        if (e.key === 'Enter') { e.preventDefault(); createFolder(); }
    }).on('input', function() { newFolderError(''); });

    // Escape: the New folder row first, then the browser. (A dialog under the
    // browser, such as the home Backup dialog, routes its Escape here too.)
    $('#aicli-path-picker-backdrop').on('keydown', function(e) {
        if (e.key !== 'Escape') return;
        e.preventDefault();
        e.stopPropagation();
        aicliPathPickerEscape();
    });

    $('#pp-cancel').on('click', function() { $('#aicli-path-picker-backdrop').remove(); });
    $('#aicli-path-picker-backdrop').on('click', function(e) { if (e.target === this) $(this).remove(); });
    $('#pp-confirm').on('click', function() {
        const chosen = selectedPath || currentDir;
        input.val(chosen);
        $('#aicli-path-picker-backdrop').remove();
        // Trigger save — for storage path fields this invokes the migration preflight
        var inputId = input.attr('id') || input.attr('name') || '';
        if (inputId === 'home_storage_path' || inputId === 'agent_storage_path') {
            saveAICliAgentsManager(document.getElementById('aicli-settings-form'), false);
        } else {
            input.trigger('change');
        }
    });

    browse(startPath);
}

// #1199: the Activity tray opens this page with #aicli-tab=debug to show the Debug Console. A name that is not a tab gives ''.
function aicliTabFromHash(hash) {
    var m = /^#aicli-tab=(config|store|storage|hub|relay|debug)$/.exec(String(hash || ''));
    return m ? m[1] : '';
}

$(function() {
    const lastTab = aicliTabFromHash(window.location.hash) || localStorage.getItem('aicli_manager_tab');
    if (lastTab && ['config', 'store', 'storage', 'hub', 'relay', 'debug'].includes(lastTab)) {
        const btn = $(`.aicli-tab-btn[onclick*="'${lastTab}'"]`);
        if (btn.length) switchMainTab(lastTab, btn[0]);
    }
    const logBox = $('#log-content');
    if (logBox.length) {
        logBox.on('mouseenter', function() { pauseAutoscroll(true); }).on('mouseleave', function() { pauseAutoscroll(false); });
        logBox[0].addEventListener('wheel', function(e) { e.stopPropagation(); }, { passive: false });
    }
    refreshLog();
    refreshLogContexts(); // R-07 (#1370): seed the Debug Console context filter dropdown
    refreshStats();
    resetStatsTimer();
    aicliInitStorageControls();
    updateBackendMigrationStatus();
    updateUpperMoveStatus();
    aicliLoadKindState();
    setInterval(function() {
        if (document.visibilityState === 'visible') { updateBackendMigrationStatus(); updateUpperMoveStatus(); }
    }, 2500);
    // EVENT_FIRST_RECONCILIATION.md fact table: the debug log tail has no push
    // behind it (low value to push) — poll only while the tab is actually
    // visible AND the Debug Console tab is the one showing, never into a
    // hidden/background tab.
    setInterval(function() {
        if (document.visibilityState === 'visible' && $('#tab-debug').hasClass('active')) refreshLog();
    }, 5000);
});

// Shared keyboard handling for the Home backup, Automatic continue and Script runs dialogs.
window.aicliDialogTrapKeys = function (dialog, onClose) {
    dialog.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            if (typeof window.aicliPathPickerEscape === 'function' && window.aicliPathPickerEscape()) return;
            var help = dialog.querySelector('.aicli-help-panel:not([hidden])');
            if (help) {
                var button = dialog.querySelector('[aria-controls="' + help.id + '"]');
                if (button) button.click(); else help.hidden = true;
                return;
            }
            onClose();
            return;
        }
        if (event.key !== 'Tab') return;
        var focusable = Array.prototype.filter.call(dialog.querySelectorAll('button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])'), function (item) {
            return !item.disabled && item.offsetParent !== null;
        });
        if (!focusable.length) return;
        var first = focusable[0];
        var last = focusable[focusable.length - 1];
        var title = dialog.querySelector('[tabindex="-1"]');
        if (event.shiftKey && (document.activeElement === first || document.activeElement === title)) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    });
};
</script>
