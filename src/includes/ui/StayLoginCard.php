<?php
/**
 * <module_context>
 * Description: The rows "Stay logged in", "Stay logged in on this device" and "Devices that stay logged in" of the card General
 *   (docs/specs/STAY_LOGGED_IN.md, #1506). The server gives the state (action stay_login_state); this script only shows it.
 * Dependencies: $config, $autoSave, aicliAjax (CommonLogging), aicliServerTime (ServerTimeState), sweet-alert.
 * Constraints: A text of the server goes into the page as text, never as HTML.
 * </module_context>
 */
$stayDays = (string)($config['stay_login_days'] ?? '7');
?>
<style>
    .stay-login-note { font-size: 12px; opacity: 0.8; margin-top: 4px; }
    .stay-login-note:empty { display: none; }
    .stay-login-error { font-size: 12px; margin-top: 4px; color: var(--aicli-danger-text, #b91c1c); }
    .stay-login-error:empty { display: none; }
    .stay-login-switch { display: flex; align-items: center; gap: 8px; }
    .stay-login-device { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 12px; padding: 8px 0; border-bottom: 1px solid var(--border-color, rgba(128,128,128,0.3)); }
    .stay-login-device > div { flex: 1 1 220px; min-width: 0; overflow-wrap: anywhere; }
    @media (pointer: coarse) { .stay-login-switch, .stay-login-device button, #stay-login-end-all { min-height: 44px; } #stay-login-this-device { min-width: 22px; min-height: 22px; } }
</style>
<dt>Stay logged in <?=aicli_help_btn('stay-login', 'Stay logged in')?></dt>
<dd>
    <select name="stay_login_days" id="stay-login-days" aria-label="Stay logged in" data-testid="stay-login-days" style="width: 100%;" <?=$autoSave?>>
        <?=mk_option($stayDays, '0', _('Off'))?>
        <?=mk_option($stayDays, '1', _('1 day'))?>
        <?=mk_option($stayDays, '7', _('7 days (default)'))?>
        <?=mk_option($stayDays, '30', _('30 days'))?>
    </select>
    <div class="stay-login-note">A shorter time also counts for the devices below. Off logs them out now.</div>
    <?=aicli_help_panel('stay-login')?>
</dd>

<dt>Stay logged in on this device <?=aicli_help_btn('stay-login-device', 'Stay logged in on this device')?></dt>
<dd>
    <label class="stay-login-switch">
        <input type="checkbox" id="stay-login-this-device" data-testid="stay-login-this-device" disabled>
        <span>Stay logged in on this device</span>
    </label>
    <div class="stay-login-note" id="stay-login-until" data-testid="stay-login-until" role="status"></div>
    <div class="stay-login-error" id="stay-login-error" data-testid="stay-login-error" role="alert"></div>
    <?=aicli_help_panel('stay-login-device')?>
</dd>

<dt>Devices that stay logged in</dt>
<dd>
    <div id="stay-login-devices" data-testid="stay-login-devices"></div>
    <div class="stay-login-note" id="stay-login-empty" data-testid="stay-login-empty">No device stays logged in.</div>
    <button type="button" class="aicli-btn-slim" id="stay-login-end-all" data-testid="stay-login-end-all" style="margin-top: 8px;" hidden>Log out all other devices</button>
</dd>
<script>
(function () {
    'use strict';
    var KEY = 'aicli_stay_login';
    var el = function (id) { return document.getElementById(id); };
    var sw = el('stay-login-this-device');

    function storageWorks() {
        try { localStorage.setItem(KEY + '_t', '1'); localStorage.removeItem(KEY + '_t'); return true; } catch (e) { return false; }
    }
    function remember(on) {
        try { if (on) localStorage.setItem(KEY, '1'); else localStorage.removeItem(KEY); } catch (e) { /* storageWorks() told the person */ }
    }
    function time(seconds) { return window.aicliServerTime(Number(seconds) * 1000); }
    function fail(reply, what) {
        el('stay-login-error').textContent = (reply && reply.message) || (what + ' The server did not answer. Try again.');
    }

    function deviceRow(device) {
        var row = document.createElement('div');
        row.className = 'stay-login-device';
        row.setAttribute('data-testid', 'stay-login-device');
        var text = document.createElement('div');
        var name = document.createElement('strong');
        name.textContent = device.kind || 'Unknown device';
        text.appendChild(name);
        if (device.current) text.appendChild(document.createTextNode(' (this device)'));
        var when = document.createElement('div');
        when.className = 'stay-login-note';
        when.textContent = 'Since ' + time(device.since) + '. Until ' + time(device.until) + '.';
        text.appendChild(when);
        row.appendChild(text);
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'aicli-btn-slim';
        button.textContent = 'Log out';
        button.setAttribute('aria-label', 'Log out ' + (device.kind || 'unknown device') + (device.current ? ' (this device)' : ''));
        button.addEventListener('click', function () { askEnd(device); });
        row.appendChild(button);
        return row;
    }

    function show(state) {
        var here = state.thisDevice || {};
        var devices = state.devices || [];
        var usable = state.supported !== false && Number(state.days) !== 0;
        el('stay-login-error').textContent = '';
        sw.checked = !!here.on;
        sw.disabled = !usable;
        el('stay-login-until').textContent = !usable ? (state.reason || 'Stay logged in is Off for this server.')
            : !storageWorks() ? 'This browser does not keep the setting. You turn it on again after each login.'
                : here.on ? 'You stay logged in on this device until ' + time(here.until) + '.' : '';
        el('stay-login-devices').replaceChildren.apply(el('stay-login-devices'), devices.map(deviceRow));
        el('stay-login-empty').hidden = devices.length > 0;
        el('stay-login-end-all').hidden = !devices.some(function (d) { return !d.current; });
    }

    function send(action, fields, what, done) {
        aicliAjax(action, fields).done(function (reply) {
            if (!reply || reply.status !== 'ok') { load(function () { fail(reply, what); }); return; }
            if (done) done();
            if (reply.thisDevice) show(reply); else load();
        }).fail(function () { load(function () { fail(null, what); }); });
    }
    function load(after) {
        aicliAjax('stay_login_state', {}).done(function (reply) {
            if (reply && reply.status === 'ok') show(reply); else fail(reply, 'The devices could not be loaded.');
            if (after) after();
        }).fail(function () { fail(null, 'The devices could not be loaded.'); });
    }

    function ask(title, text, yes) {
        window.swal({ title: title, text: text, type: 'warning', showCancelButton: true, confirmButtonText: 'Log out', cancelButtonText: 'Cancel' }, function (ok) { if (ok) yes(); });
    }
    function askEnd(device) {
        var name = device.kind || 'this unknown device';
        ask('Log out ' + (device.current ? 'this device' : name) + '?',
            device.current ? 'You must log in to Unraid again on this device.' : 'Unraid asks for the password on that device at its next request.',
            function () { send('stay_login_end', { device: device.id }, 'The device was not logged out.', function () { if (device.current) remember(false); }); });
    }

    sw.addEventListener('change', function () {
        var on = sw.checked;
        sw.disabled = true;
        send(on ? 'stay_login_on' : 'stay_login_off', {}, 'The setting did not change.', function () { remember(on); });
    });
    el('stay-login-end-all').addEventListener('click', function () {
        ask('Log out all other devices?', 'Each other device in the list asks for the password at its next request. This device stays logged in.',
            function () { send('stay_login_end', { device: 'all' }, 'The devices were not logged out.'); });
    });
    // The server time is saved by the page itself. The list follows a moment later.
    el('stay-login-days').addEventListener('change', function () { setTimeout(load, 1500); });
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { load(); }); else setTimeout(load, 0);
})();
</script>
