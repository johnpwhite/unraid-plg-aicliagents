/*
 * UX_SAFETY_AND_RECOVERY.md R5 (#1004): the Protections card of the Settings page.
 *
 * A change that makes a protection weaker for the whole server asks first. A change that makes it stricter saves at
 * once. A select of the card names its weaker value in data-aicli-weaker ("0" for the share guard and its eight
 * protections, "1" for "Let agents manage the plugin"). The select then saves through autoSaveConfig() like every other
 * setting. This file also keeps the one-line status of the card (and its warning) in step with the selects.
 */
(function () {
    'use strict';

    var CARD = 'protections';
    var PROTECTION_NAMES = ['guard_shell', 'guard_hooks', 'guard_view_helpers', 'guard_view_ssh', 'guard_view_docker', 'guard_view_caps', 'guard_view_pidns', 'guard_view_parent_checkout'];
    var SECRET_PROTECTION_NAMES = ['secret_mcp_only', 'secret_snapshot_redaction', 'secret_live_sweep', 'guard_hide_credentials_helpers', 'guard_helper_secrets', 'hub_secret_launcher'];

    /** The value that the select had when the page loaded, or after the last accepted change. */
    function previousValue(el) {
        var kept = el.getAttribute('data-aicli-prev');
        if (kept !== null) return kept;
        var initial = el.value;
        if (el.options) {
            for (var i = 0; i < el.options.length; i++) {
                if (el.options[i].defaultSelected) { initial = el.options[i].value; break; }
            }
        }
        el.setAttribute('data-aicli-prev', initial);
        return initial;
    }

    /** True when the new value is the weaker one and the value before was not. */
    function needsQuestion(el, newValue) {
        var weaker = el.getAttribute('data-aicli-weaker');
        // A select can name several weaker values, split by commas (the days to keep sent files: "30,90,365").
        return weaker !== null && weaker.split(',').indexOf(String(newValue)) !== -1 && previousValue(el) !== String(newValue);
    }

    /** The words of the question for one select. */
    function question(el) {
        var label = el.getAttribute('data-aicli-protection') || 'this protection';
        var title = el.getAttribute('data-aicli-confirm-title') || ('Turn off "' + label + '" for every workspace?');
        var text = el.getAttribute('data-aicli-confirm-text')
            || 'Workspaces that use the server default lose this protection at their next start.';
        var button = el.getAttribute('data-aicli-confirm-button') || 'Turn off';
        // {label} stands for the words of the chosen option, for example "30 days".
        var chosen = (el.options && el.selectedIndex >= 0 && el.options[el.selectedIndex]) ? String(el.options[el.selectedIndex].text) : String(el.value);
        title = title.split('{label}').join(chosen);
        button = button.split('{label}').join(chosen);
        return { title: title, text: text, button: button };
    }

    function selectValue(form, name, fallback) {
        var el = form ? form.querySelector('[name="' + name + '"]') : null;
        return el ? String(el.value) : fallback;
    }

    /** The status line of the card. The server builds the same text in ManagerConfigTab.php. */
    function statusText(form) {
        var guardOn = selectValue(form, 'shfs_guard', '1') === '1';
        var on = 0;
        PROTECTION_NAMES.forEach(function (n) { if (guardOn && selectValue(form, n, '1') === '1') on++; });
        var admin = selectValue(form, 'admin_tools_enabled', '0') === '1' ? 'On' : 'Off';
        var secretOn = 0;
        SECRET_PROTECTION_NAMES.forEach(function (n) { if (selectValue(form, n, '1') === '1') secretOn++; });
        return 'Share guard: ' + (guardOn ? 'On' : 'Off') + ' · ' + on + ' of ' + PROTECTION_NAMES.length
            + ' share protections on · Secret guard: ' + secretOn + ' of ' + SECRET_PROTECTION_NAMES.length
            + ' protections on · Agents may manage the plugin: ' + admin;
    }

    function refreshStatus(form) {
        var cards = window.aicliCards;
        if (!cards || !form) return;
        if (cards.setStatus) cards.setStatus(CARD, statusText(form));
        var secretOff = SECRET_PROTECTION_NAMES.some(function (n) { return selectValue(form, n, '1') !== '1'; });
        if (cards.setWarning) cards.setWarning(CARD, selectValue(form, 'shfs_guard', '1') !== '1' || secretOff, 'Some protections are off');
    }

    function accept(el) {
        el.setAttribute('data-aicli-prev', String(el.value));
        refreshStatus(el.form || document.getElementById('aicli-settings-form'));
        if (typeof window.autoSaveConfig === 'function') window.autoSaveConfig();
    }

    /** onchange of a select of the card. */
    function changed(el) {
        var newValue = String(el.value);
        if (!needsQuestion(el, newValue)) { accept(el); return; }
        var prev = previousValue(el);
        var q = question(el);
        var cancel = function () { el.value = prev; };
        if (typeof window.swal === 'function') {
            window.swal({
                title: q.title, text: q.text, type: 'warning',
                showCancelButton: true, confirmButtonText: q.button, cancelButtonText: 'Cancel', closeOnConfirm: true
            }, function (confirmed) { if (confirmed) accept(el); else cancel(); });
            return;
        }
        if (window.confirm(q.title + '\n\n' + q.text)) accept(el); else cancel();
    }

    window.aicliProtectionChanged = changed;
    window.aicliProtections = { needsQuestion: needsQuestion, question: question, statusText: statusText, changed: changed };
}());
