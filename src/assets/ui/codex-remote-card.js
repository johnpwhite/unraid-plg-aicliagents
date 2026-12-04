/*
 * docs/specs/CHATGPT_REMOTE_CARD_REDESIGN.md (#1212): the body of the ChatGPT Remote card on the Configuration tab.
 *
 * One save model: every control saves when it changes (a select on change, a number on blur or Enter), one field at a
 * time, through codex_remote_set_defaults, codex_remote_set_device, codex_remote_set_device_limits,
 * codex_remote_set_workspace, codex_remote_set_workspace_share, codex_remote_set_workspace_upgrade and
 * codex_remote_set_workspace_upgrade_block. A "Saved" mark shows for 2 seconds; an error shows under the field.
 * The stored values stay in bytes and seconds; the page shows MiB, seconds and minutes (units).
 * A weaker choice (Block extra SSH channels Off, Restrict keys to an address Off) asks first, like the Protections card.
 * Only a person changes these settings: the server refuses an agent (CodexRemoteService::refuseAgent).
 * Every value that this file writes into the page goes through textContent or a value, never innerHTML.
 */
(function () {
    'use strict';

    var root = document.getElementById('aicli-cr-body');
    if (!root) return;

    // ---- units (R7) -------------------------------------------------------------------------------------------------

    var MIB = 1048576;
    var KINDS = {
        mib: { factor: MIB, unit: 'MiB', zero: 'No limit', max: 67108864, step: '0.25' },
        sec: { factor: 1, unit: 's', zero: 'No timeout', max: 3600, step: '1' },
        block: { factor: 60, unit: 'min', zero: 'No block', max: 3600, step: '0.25' },
        count: { factor: 1, unit: '', zero: null, max: 0, step: '1' }
    };

    /** The number that the page shows for a stored value. */
    function toUnit(kind, stored) {
        return Math.round((Number(stored) / KINDS[kind].factor) * 100) / 100;
    }

    /** The stored value for typed text, or null when the text is not a number in range. opt = {min, max} for kind "count". */
    function fromUnit(kind, text, opt) {
        var k = KINDS[kind];
        var t = String(text == null ? '' : text).trim();
        if (!/^\d+(\.\d{1,2})?$/.test(t)) return null;
        var raw = parseFloat(t) * k.factor;
        var stored = Math.round(raw);
        if (Math.abs(stored - raw) > 1e-6) return null;
        var min = opt && opt.min != null ? opt.min : 0;
        var max = opt && opt.max != null ? opt.max : k.max;
        return stored >= min && stored <= max ? stored : null;
    }

    /** A stored value in words: "16 MiB", "No limit", "30 s", "5 min". */
    function describe(kind, stored) {
        var k = KINDS[kind];
        var n = Number(stored);
        if (n === 0 && k.zero) return k.zero;
        if (kind === 'mib') return toUnit(kind, n) + ' MiB';
        if (kind === 'sec') return n + ' s';
        if (kind === 'block') return n < 60 || n % 60 !== 0 ? (n < 60 ? n + ' s' : toUnit(kind, n) + ' min') : (n / 60) + ' min';
        return String(n);
    }

    // ---- small helpers ----------------------------------------------------------------------------------------------

    function $(id) { return document.getElementById(id); }
    function el(tag, cls, text) {
        var e = document.createElement(tag);
        if (cls) e.className = cls;
        if (text != null) e.textContent = text;
        return e;
    }
    function clear(n) { while (n.firstChild) n.removeChild(n.firstChild); }
    function option(sel, value, text) { var o = document.createElement('option'); o.value = value; o.textContent = text; sel.appendChild(o); return o; }
    function onOff(v) { return v ? 'On' : 'Off'; }

    function crAjax(action, body) {
        var postBody = Object.assign({}, body || {}, { csrf_token: (window.csrf_token || '') });
        return fetch('/plugins/unraid-aicliagents/AICliAjax.php?action=' + encodeURIComponent(action), {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-TOKEN': (window.csrf_token || '') },
            body: new URLSearchParams(postBody).toString()
        }).then(function (r) { return r.json(); });
    }

    function fail(message) {
        if (typeof window.swal === 'function') window.swal('Error', message, 'error');
    }

    /** The (i) button; the same markup as aicli_help_btn() in SettingsCard.php. The panel is in the page (ManagerConfigTab.php). */
    function helpBtn(id, label) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'aicli-help-btn';
        b.setAttribute('data-aicli-help', id);
        b.setAttribute('data-testid', 'help-btn-' + id);
        b.setAttribute('aria-label', 'About ' + label);
        b.setAttribute('aria-expanded', 'false');
        b.setAttribute('aria-controls', 'aicli-help-' + id);
        b.innerHTML = '<i class="fa fa-info-circle" aria-hidden="true"></i>';
        return b;
    }

    var live = el('div', 'aicli-sr-only');
    live.setAttribute('role', 'status');
    live.setAttribute('data-cr-live', '1');
    live.setAttribute('aria-live', 'polite');

    /** "Saved" beside the field for 2 seconds, and the same words for a screen reader. */
    function showSaved(anchor, label) {
        live.textContent = 'Saved: ' + label;
        if (!anchor) return;
        var old = anchor.querySelector('[data-cr-saved]');
        if (old) old.remove();
        var m = el('span', 'cr-saved', 'Saved');
        m.setAttribute('data-cr-saved', '1');
        anchor.appendChild(m);
        setTimeout(function () { m.remove(); }, 2000);
    }
    function setError(id, text) {
        var e = document.querySelector('[data-cr-error-for="' + id + '"]');
        if (!e) return;
        e.textContent = text || '';
        e.hidden = !text;
    }

    /** A weaker choice asks first. onNo puts the old value back. */
    function confirmWeaker(title, text, button, onYes, onNo) {
        if (typeof window.swal === 'function') {
            window.swal({ title: title, text: text, type: 'warning', showCancelButton: true, confirmButtonText: button, cancelButtonText: 'Cancel', closeOnConfirm: true },
                function (ok) { if (ok) onYes(); else onNo(); });
            return;
        }
        if (typeof window.confirm === 'function' && window.confirm(title + '\n\n' + text)) onYes(); else onNo();
    }

    // ---- the last status, and the saves -----------------------------------------------------------------------------

    var last = null;

    function saveDefaults(fields, anchor, label) {
        return crAjax('codex_remote_set_defaults', fields).then(function (r) {
            if (r.status !== 'ok') { fail(r.message || 'Could not save.'); return window.aicliLoadCodexRemote(); }
            showSaved(anchor, label);
            return window.aicliLoadCodexRemote();
        }).catch(function () { fail('Network error. The setting was not saved.'); });
    }

    /** A labelled field of the server defaults: label above, control, hint, error. */
    function field(id, labelText, helpId, control, hintText) {
        var wrap = el('div', 'cr-field');
        var head = el('div', 'cr-label');
        var lab = el('label', '', labelText);
        lab.setAttribute('for', id);
        head.appendChild(lab);
        if (helpId) head.appendChild(helpBtn(helpId, labelText));
        wrap.appendChild(head);
        var row = el('div', 'cr-control');
        row.appendChild(control);
        wrap.appendChild(row);
        var hint = el('div', 'cr-hint', hintText || '');
        hint.setAttribute('data-cr-hint-for', id);
        wrap.appendChild(hint);
        var err = el('div', 'cr-error');
        err.setAttribute('data-cr-error-for', id);
        err.setAttribute('role', 'alert');
        err.hidden = true;
        wrap.appendChild(err);
        // The help panel of a field sits under the field (the panel is in the page flow, under its row).
        var panel = helpId ? document.getElementById('aicli-help-' + helpId) : null;
        if (panel) wrap.appendChild(panel);
        wrap._row = row;
        wrap._hint = hint;
        return wrap;
    }

    var refs = {};

    function selectField(def) {
        var s = document.createElement('select');
        s.id = def.id;
        s.setAttribute('aria-label', def.label);
        s.setAttribute('data-testid', def.testid);
        def.options.forEach(function (o) { option(s, o[0], o[1]); });
        var f = field(def.id, def.label, def.help, s, def.hint);
        s.addEventListener('change', function () {
            var prev = s.getAttribute('data-prev');
            var v = s.value;
            var send = function () {
                s.setAttribute('data-prev', v);
                if (def.onChange) { def.onChange(v, f, s); return; }
                var body = {}; body[def.key] = v;
                saveDefaults(body, f._row, def.label);
            };
            if (def.weaker !== undefined && v === def.weaker && prev !== v) {
                confirmWeaker(def.confirmTitle, def.confirmText, 'Turn off', send, function () { s.value = prev; });
                return;
            }
            send();
        });
        refs[def.id] = { select: s, field: f };
        return f;
    }

    /** A number field with its unit, a "No limit" tick where the setting has one, the default and a Use default link. */
    function numberField(def) {
        var k = KINDS[def.kind];
        var box = el('div', 'cr-numrow');
        var input = document.createElement('input');
        input.type = 'number';
        input.id = def.id;
        input.min = def.kind === 'count' ? String(def.min) : '0';
        input.step = k.step;
        input.setAttribute('aria-label', def.label + (k.unit ? ' in ' + k.unit : ''));
        box.appendChild(input);
        if (k.unit) box.appendChild(el('span', 'cr-unit', k.unit));
        var none = null;
        if (k.zero) {
            var nl = el('label', 'cr-none');
            none = document.createElement('input');
            none.type = 'checkbox';
            none.id = def.id + '-none';
            none.setAttribute('aria-label', k.zero + ': ' + def.label);
            nl.appendChild(none);
            nl.appendChild(document.createTextNode(' ' + k.zero));
            box.appendChild(nl);
        }
        var f = field(def.id, def.label, def.help, box, '');
        var useDefault = el('button', 'cr-use-default', 'Use default');
        useDefault.type = 'button';
        useDefault.hidden = true;
        f._row.appendChild(useDefault);

        var committed = null;
        function opt() { return def.kind === 'count' ? { min: def.min, max: def.max } : null; }
        function commit() {
            if (input.disabled) return;
            var stored = fromUnit(def.kind, input.value, opt());
            if (stored === null || (def.kind !== 'count' && stored === 0)) {
                if (stored === 0 && k.zero) { /* 0 is typed No limit: saved as 0 below */ }
                else {
                    setError(def.id, def.kind === 'count'
                        ? 'Enter a whole number from ' + def.min + ' to ' + def.max + '.'
                        : 'Enter a number from ' + (def.kind === 'mib' ? '0.25' : '1') + ' to ' + toUnit(def.kind, k.max) + ' ' + k.unit + ', or tick ' + k.zero + '.');
                    return;
                }
            }
            if (String(stored) === String(committed)) { setError(def.id, ''); return; }
            setError(def.id, '');
            committed = stored;
            var body = {}; body[def.key] = String(stored);
            saveDefaults(body, f._row, def.label);
        }
        input.addEventListener('blur', commit);
        input.addEventListener('change', commit);
        input.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); commit(); } });
        if (none) {
            none.addEventListener('change', function () {
                input.disabled = none.checked;
                var body = {};
                if (none.checked) { body[def.key] = '0'; committed = 0; saveDefaults(body, f._row, def.label); return; }
                // Unticked: the field takes the factory value, which is saved at once.
                input.value = String(toUnit(def.kind, def.factory));
                committed = def.factory;
                body[def.key] = String(def.factory);
                saveDefaults(body, f._row, def.label);
            });
        }
        useDefault.addEventListener('click', function () {
            var body = {}; body[def.key] = String(def.factory);
            committed = def.factory;
            saveDefaults(body, f._row, def.label);
        });
        refs[def.id] = { input: input, none: none, field: f, def: def, useDefault: useDefault, setCommitted: function (v) { committed = v; } };
        return f;
    }

    function applyNumber(id, stored) {
        var r = refs[id];
        var def = r.def;
        var isNone = KINDS[def.kind].zero && Number(stored) === 0;
        if (document.activeElement !== r.input) r.input.value = isNone ? '' : String(toUnit(def.kind, stored));
        r.input.disabled = !!isNone;
        if (r.none) r.none.checked = !!isNone;
        r.setCommitted(Number(stored));
        var dflt = def.kind === 'block' ? 'Default ' + describe('block', def.factory) + ' (' + def.factory + ' s)' : 'Default ' + describe(def.kind, def.factory);
        r.field._hint.textContent = def.hint + ' ' + dflt + '.';
        r.useDefault.hidden = Number(stored) === def.factory;
    }

    // ---- structure --------------------------------------------------------------------------------------------------

    function section(title, helpId) {
        var s = el('section', 'cr-sec');
        var h = el('h4', 'cr-sec-title', title);
        if (helpId) h.appendChild(helpBtn(helpId, title));
        s.appendChild(h);
        return s;
    }
    function group(title) {
        var g = el('div', 'cr-group');
        g.appendChild(el('h5', 'cr-group-title', title));
        return g;
    }

    function build() {
        clear(root);
        root.classList.add('cr-body');
        root.appendChild(live);
        var revoked = el('div', 'cr-revoked'); revoked.id = 'aicli-cr-revoked'; root.appendChild(revoked);

        // Devices
        var devSec = section('Devices', 'codex-remote-add-device');
        var add = el('div', 'cr-add');
        var labelInput = document.createElement('input');
        labelInput.type = 'text'; labelInput.id = 'aicli-cr-label'; labelInput.placeholder = 'Device name (for example My phone)';
        labelInput.setAttribute('aria-label', 'Device name for the phone');
        labelInput.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); window.aicliCrAddDevice(); } });
        var addBtn = el('button', 'aicli-btn-slim');
        addBtn.type = 'button'; addBtn.setAttribute('data-testid', 'codex-remote-add');
        addBtn.innerHTML = '<i class="fa fa-plus" aria-hidden="true"></i> Add device';
        addBtn.addEventListener('click', function () { window.aicliCrAddDevice(); });
        var nameHead = el('div', 'cr-label');
        var nameLab = el('label', '', 'Device name for the phone'); nameLab.setAttribute('for', 'aicli-cr-label');
        nameHead.appendChild(nameLab); nameHead.appendChild(helpBtn('codex-remote-label', 'Device name for the phone'));
        var nameWrap = el('div', 'cr-field cr-field-grow'); nameWrap.appendChild(nameHead); nameWrap.appendChild(labelInput);
        add.appendChild(nameWrap); add.appendChild(addBtn);
        devSec.appendChild(add);
        var devices = el('div', 'cr-devices'); devices.id = 'aicli-cr-devices'; devSec.appendChild(devices);
        root.appendChild(devSec);

        // Server defaults
        var defSec = section('Server defaults');
        defSec.appendChild(el('p', 'cr-lead', 'A device or a workspace that has no choice of its own uses these. Each change saves when you make it.'));
        var groups = el('div', 'cr-groups');

        var gShare = group('Sharing');
        gShare.appendChild(selectField({ id: 'aicli-cr-show', testid: 'codex-remote-show-default', key: 'show', label: 'Show Codex workspaces in ChatGPT Remote', help: 'codex-remote-show',
            hint: 'Used when a workspace has no choice of its own.', options: [['1', 'On'], ['0', 'Off']] }));
        gShare.appendChild(selectField({ id: 'aicli-cr-conversations', testid: 'codex-remote-conversations', key: 'conversations', label: 'Conversations shown in ChatGPT Remote', help: 'codex-remote-conversations',
            hint: 'Which workspaces the phone lists.', options: [['running', 'Running workspaces only'], ['shown', 'Workspaces set to Show']] }));
        gShare.appendChild(selectField({ id: 'aicli-cr-share', testid: 'codex-remote-share-default', key: 'share', label: 'Share Codex workspaces with ChatGPT Remote', help: 'codex-remote-share',
            hint: 'Lets the phone use the live Codex session of a workspace.', options: [['1', 'On'], ['0', 'Off']] }));
        groups.appendChild(gShare);

        var gSec = group('Security');
        gSec.appendChild(selectField({ id: 'aicli-cr-restrict', testid: 'codex-remote-restrict-default', key: 'restrict', label: 'Block extra SSH channels for Remote keys', help: 'codex-remote-restrict',
            hint: 'No terminal, agent, X11 or port forwarding for a Remote key.', options: [['1', 'On (recommended)'], ['0', 'Off']], weaker: '0',
            confirmTitle: 'Turn off "Block extra SSH channels" for every device?',
            confirmText: 'Devices that use the server default can then open a terminal, an agent channel, X11 and port forwarding with their key.' }));
        gSec.appendChild(selectField({ id: 'aicli-cr-ippin', testid: 'codex-remote-ippin-default', key: 'ip_pin', label: 'Restrict Remote keys to an address', help: 'codex-remote-ippin',
            hint: 'A key then works only from the address or range below.', options: [['0', 'Off (default)'], ['1', 'On']], weaker: '0',
            confirmTitle: 'Turn off "Restrict Remote keys to an address" for every device?',
            confirmText: 'Devices that use the server default can then connect from any address.',
            onChange: function (v, f, s) {
                var addr = $('aicli-cr-ipaddr');
                refs['aicli-cr-ipaddr'].field.hidden = v !== '1';
                if (v === '1') {
                    // On is saved only with an address (R5).
                    var text = addr.value.trim();
                    if (text === '' || !/^[0-9A-Fa-f:.\/, ]+$/.test(text)) {
                        setError('aicli-cr-ippin', 'Enter an address or range first, for example 192.168.1.0/24. The restriction is saved with an address.');
                        return;
                    }
                    setError('aicli-cr-ippin', '');
                    saveDefaults({ ip_pin: '1', ip_addr: text }, f._row, 'Restrict Remote keys to an address');
                    return;
                }
                setError('aicli-cr-ippin', '');
                saveDefaults({ ip_pin: '0' }, f._row, 'Restrict Remote keys to an address');
            } }));
        var addrInput = document.createElement('input');
        addrInput.type = 'text'; addrInput.id = 'aicli-cr-ipaddr'; addrInput.placeholder = 'Address or range, for example 192.168.1.0/24';
        addrInput.setAttribute('aria-label', 'Address list for Remote keys');
        var addrField = field('aicli-cr-ipaddr', 'Address list for Remote keys', 'codex-remote-ipaddr', addrInput, 'An IP address or a range. Separate more than one with a comma.');
        addrField.hidden = true;
        addrInput.addEventListener('change', function () {
            var text = addrInput.value.trim();
            if (!/^[0-9A-Fa-f:.\/, ]+$/.test(text)) { setError('aicli-cr-ipaddr', 'Enter an IP address or a range like 192.168.1.0/24.'); return; }
            setError('aicli-cr-ipaddr', '');
            var body = { ip_addr: text };
            if ($('aicli-cr-ippin').value === '1' && !(last && last.defaults.ip_pin)) body.ip_pin = '1';
            saveDefaults(body, addrField._row, 'Address list for Remote keys');
        });
        refs['aicli-cr-ipaddr'] = { input: addrInput, field: addrField };
        gSec.appendChild(addrField);
        groups.appendChild(gSec);

        var gLim = group('Limits');
        [['aicli-cr-max-message', 'max_message_bytes', 'mib', 'Maximum Remote message size', 'codex-remote-message-size', 16777216, 'The biggest single message from a phone.'],
            ['aicli-cr-max-buffer', 'max_buffer_bytes', 'mib', 'Maximum Remote output buffer', 'codex-remote-buffer-size', 33554432, 'Output held for a slow phone.'],
            ['aicli-cr-max-connections', 'max_connections', 'count', 'Maximum concurrent ChatGPT Remote connections', 'codex-remote-max-connections', 16, 'All phones together.', 1, 64],
            ['aicli-cr-max-connections-device', 'max_connections_per_device', 'count', 'Maximum concurrent connections for one device', 'codex-remote-max-connections-device', 4, 'One phone. A device can have its own limit.', 1, 16],
            ['aicli-cr-stalled-timeout', 'stalled_timeout', 'sec', 'Remote stalled-client timeout', 'codex-remote-stalled-timeout', 30, 'How long a silent phone is kept.'],
            ['aicli-cr-setup-timeout', 'setup_timeout', 'sec', 'Remote connection setup timeout', 'codex-remote-setup-timeout', 10, 'How long a new connection may take to start.']
        ].forEach(function (d) {
            gLim.appendChild(numberField({ id: d[0], key: d[1], kind: d[2], label: d[3], help: d[4], factory: d[5], hint: d[6], min: d[7], max: d[8] }));
        });
        groups.appendChild(gLim);

        var gUp = group('Upgrade');
        gUp.appendChild(selectField({ id: 'aicli-cr-upgrade-stop', testid: 'codex-remote-upgrade-stop-default', key: 'upgrade_stop', label: 'Upgrade stops Codex workspace servers', help: 'codex-remote-upgrade-stop',
            hint: 'Whether a plugin update stops a workspace server whose terminal still runs.', options: [['0', 'Off: only when Codex changes'], ['1', 'On: at every update']] }));
        gUp.appendChild(numberField({ id: 'aicli-cr-upgrade-block', key: 'upgrade_block_seconds', kind: 'block', label: 'Block new Codex server starts after an upgrade', help: 'codex-remote-upgrade-block',
            factory: 300, hint: 'How long new server starts wait after an update. A workspace can have its own time.' }));
        groups.appendChild(gUp);
        defSec.appendChild(groups);
        root.appendChild(defSec);

        // Workspaces
        var wsSec = section('Codex workspaces', 'codex-remote-workspace-show');
        var ws = el('div', 'cr-workspaces'); ws.id = 'aicli-cr-workspaces'; wsSec.appendChild(ws);
        root.appendChild(wsSec);
    }

    // ---- status notes and the three-way selects --------------------------------------------------------------------

    function threeWay(current, defaultValueText, label, onChange, extraAttr) {
        var s = document.createElement('select');
        s.setAttribute('aria-label', label);
        option(s, 'default', 'Server default (' + defaultValueText + ')');
        option(s, 'on', 'On'); option(s, 'off', 'Off');
        s.value = current || 'default';
        if (extraAttr) Object.keys(extraAttr).forEach(function (k) { s.setAttribute(k, extraAttr[k]); });
        s.setAttribute('data-prev', s.value);
        s.addEventListener('change', function () { onChange(s.value, s); });
        return s;
    }

    function labelled(text, control, helpId) {
        var w = el('div', 'cr-cell');
        var head = el('div', 'cr-label');
        head.appendChild(el('span', '', text));
        if (helpId) head.appendChild(helpBtn(helpId, text));
        w.appendChild(head);
        var row = el('div', 'cr-control');
        row.appendChild(control);
        w.appendChild(row);
        w._row = row;
        return w;
    }

    function note(text, warn) {
        var n = el('div', 'cr-note' + (warn ? ' cr-note-warn' : ''));
        n.setAttribute('data-cr-ws-note', '1');
        var i = document.createElement('i');
        i.className = 'fa ' + (warn ? 'fa-exclamation-triangle' : 'fa-info-circle');
        i.setAttribute('aria-hidden', 'true');
        n.appendChild(i);
        n.appendChild(document.createTextNode(' ' + text));
        return n;
    }

    // ---- devices ----------------------------------------------------------------------------------------------------

    function limitRow(d, spec, defaults) {
        var key = spec.key, kind = spec.kind;
        var raw = String((d.limit_overrides || {})[key] == null ? 'default' : d.limit_overrides[key]);
        var sel = document.createElement('select');
        sel.setAttribute('aria-label', spec.label + ' of ' + d.label);
        sel.setAttribute('data-cr-device-limit', key);
        option(sel, 'default', 'Server default (' + describe(kind, defaults[spec.defaultKey]) + ')');
        if (KINDS[kind].zero) option(sel, 'none', KINDS[kind].zero);
        option(sel, 'custom', 'Custom');
        sel.value = raw === 'default' || (raw === 'none' && KINDS[kind].zero) ? raw : 'custom';
        var input = document.createElement('input');
        input.type = 'number'; input.step = KINDS[kind].step; input.min = kind === 'count' ? '1' : '0';
        input.setAttribute('data-cr-device-limit-value', key);
        input.setAttribute('aria-label', spec.label + ' of ' + d.label + ' in ' + (KINDS[kind].unit || 'connections'));
        input.value = sel.value === 'custom' && /^\d+$/.test(raw) ? String(toUnit(kind, raw)) : '';
        input.disabled = sel.value !== 'custom';
        input.hidden = sel.value !== 'custom';
        var unit = el('span', 'cr-unit', KINDS[kind].unit);
        unit.hidden = sel.value !== 'custom';
        var cell = labelled(spec.label, el('span', 'cr-pair'));
        var pair = cell._row.firstChild;
        pair.appendChild(sel); pair.appendChild(input); if (KINDS[kind].unit) pair.appendChild(unit);
        function send(value) {
            var body = { fingerprint: d.fingerprint }; body[key] = value;
            crAjax('codex_remote_set_device_limits', body).then(function (r) {
                if (r.status !== 'ok') { fail(r.message || 'Could not save the device limit.'); return window.aicliLoadCodexRemote(); }
                showSaved(cell._row, spec.label);
                return window.aicliLoadCodexRemote();
            }).catch(function () { fail('Network error. The limit was not saved.'); });
        }
        sel.addEventListener('change', function () {
            input.disabled = sel.value !== 'custom';
            input.hidden = sel.value !== 'custom';
            unit.hidden = sel.value !== 'custom';
            if (sel.value === 'custom') { input.focus(); return; }
            send(sel.value);
        });
        function commit() {
            if (sel.value !== 'custom') return;
            var stored = fromUnit(kind, input.value, kind === 'count' ? { min: 1, max: 16 } : null);
            if (stored === null || stored === 0) { fail('Enter a number in range for ' + spec.label + '.'); return; }
            send(String(stored));
        }
        input.addEventListener('change', commit);
        input.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); commit(); } });
        return cell;
    }

    var DEVICE_LIMITS = [
        { key: 'message_bytes', kind: 'mib', label: 'Maximum message size', defaultKey: 'max_message_bytes' },
        { key: 'buffer_bytes', kind: 'mib', label: 'Maximum output buffer', defaultKey: 'max_buffer_bytes' },
        { key: 'stalled_timeout', kind: 'sec', label: 'Stalled phone timeout', defaultKey: 'stalled_timeout' },
        { key: 'setup_timeout', kind: 'sec', label: 'Connection setup timeout', defaultKey: 'setup_timeout' },
        { key: 'connections', kind: 'count', label: 'Connections at one time', defaultKey: 'max_connections_per_device' }
    ];

    function renderDevices(data) {
        var list = $('aicli-cr-devices'); clear(list);
        if (!data.devices || !data.devices.length) { list.appendChild(el('p', 'cr-empty', 'No device keys. Add a device to get a key for the ChatGPT app.')); return; }
        data.devices.forEach(function (d) {
            var row = el('div', 'cr-device');
            var head = el('div', 'cr-device-head');
            var name = el('div', 'cr-device-name');
            name.appendChild(el('div', 'cr-device-label', d.label));
            name.appendChild(el('div', 'cr-device-fp', d.fingerprint));
            head.appendChild(name);
            var rm = el('button', 'aicli-btn-slim'); rm.type = 'button'; rm.title = 'Remove device';
            rm.setAttribute('aria-label', 'Remove device ' + d.label);
            rm.innerHTML = '<i class="fa fa-trash-o" aria-hidden="true"></i> Remove';
            rm.addEventListener('click', function () { removeDevice(d); });
            head.appendChild(rm);
            row.appendChild(head);
            if (d.state !== 'ok') row.appendChild(note(d.state === 'missing' ? 'The key line is not installed.' : 'The key line has lost its restrictions. The plugin removes it at the next check.', true));
            var fields = el('div', 'cr-device-fields');
            var defaults = data.defaults;
            var restrictSel, fromSel, addr;
            function saveDevice(restrictMode, fromMode, addrText, anchor) {
                crAjax('codex_remote_set_device', { fingerprint: d.fingerprint, restrict_mode: restrictMode, from_mode: fromMode, from_addr: addrText }).then(function (r) {
                    if (r.status !== 'ok') fail(r.message || 'Could not save.'); else showSaved(anchor, d.label);
                    return window.aicliLoadCodexRemote();
                }).catch(function () { fail('Network error. The choice was not saved.'); });
            }
            function weakerAsk(sel, title, text, go) {
                var prev = sel.getAttribute('data-prev');
                if (sel.value === 'off' && prev !== 'off') {
                    confirmWeaker(title, text, 'Turn off', function () { sel.setAttribute('data-prev', 'off'); go(); }, function () { sel.value = prev; });
                    return;
                }
                sel.setAttribute('data-prev', sel.value);
                go();
            }
            restrictSel = threeWay(d.restrict_mode, onOff(defaults.restrict), 'Extra SSH channels blocked for ' + d.label, function () {
                weakerAsk(restrictSel, 'Allow extra SSH channels for "' + d.label + '"?', 'This device can then open a terminal, an agent channel, X11 and port forwarding with its key.',
                    function () { saveDevice(restrictSel.value, fromSel.value, addr.value, restrictCell._row); });
            }, { 'data-cr-device-field': 'restrict' });
            var restrictCell = labelled('Extra SSH channels blocked', restrictSel, 'codex-remote-device-restrict');
            fromSel = threeWay(d.from_mode, onOff(defaults.ip_pin), 'Address restriction for ' + d.label, function () {
                weakerAsk(fromSel, 'Remove the address restriction for "' + d.label + '"?', 'This device can then connect from any address.',
                    function () { saveDevice(restrictSel.value, fromSel.value, addr.value, fromCell._row); });
            }, { 'data-cr-device-field': 'from' });
            addr = document.createElement('input');
            addr.type = 'text'; addr.value = d.from_addr || ''; addr.placeholder = 'Address or range';
            addr.setAttribute('aria-label', 'Address or range for ' + d.label);
            addr.addEventListener('change', function () { saveDevice(restrictSel.value, fromSel.value, addr.value, fromCell._row); });
            var fromCell = labelled('Address restriction', el('span', 'cr-pair'), 'codex-remote-device-address');
            fromCell._row.firstChild.appendChild(fromSel); fromCell._row.firstChild.appendChild(addr);
            fields.appendChild(restrictCell); fields.appendChild(fromCell);
            DEVICE_LIMITS.forEach(function (spec) { fields.appendChild(limitRow(d, spec, defaults)); });
            row.appendChild(fields);
            list.appendChild(row);
        });
    }

    function removeDevice(d) {
        if (typeof window.swal !== 'function') return;
        window.swal({ title: 'Remove device?', text: 'The phone "' + d.label + '" can no longer connect.', type: 'warning', showCancelButton: true, confirmButtonText: 'Remove' }, function (ok) {
            if (!ok) return;
            crAjax('codex_remote_remove_device', { fingerprint: d.fingerprint }).then(function (r) {
                if (r.status !== 'ok') fail(r.message || 'Could not remove.');
                window.aicliLoadCodexRemote();
            });
        });
    }

    function renderRevoked(data) {
        var box = $('aicli-cr-revoked'); clear(box);
        if (!data.revoked || !data.revoked.length) return;
        var warn = el('div', 'cr-revoked-box');
        warn.appendChild(el('strong', '', 'Key removed: options were lost. '));
        warn.appendChild(el('span', '', 'The plugin removed these keys because their restrictions were gone. Add the device again.'));
        data.revoked.forEach(function (k) { warn.appendChild(el('div', 'cr-mono', k.label + ' ' + k.fingerprint + ' (' + k.time + ')')); });
        var ok = el('button', 'aicli-btn-slim', 'Dismiss'); ok.type = 'button';
        ok.addEventListener('click', function () { crAjax('codex_remote_dismiss_revoked', {}).then(window.aicliLoadCodexRemote); });
        warn.appendChild(ok); box.appendChild(warn);
    }

    // ---- workspaces -------------------------------------------------------------------------------------------------

    function wsSave(action, w, value, anchor, label) {
        crAjax(action, { workspace: w.id, value: value }).then(function (r) {
            if (r.status !== 'ok') fail(r.message || 'Could not save.'); else showSaved(anchor, label + ' of ' + w.name);
            return window.aicliLoadCodexRemote();
        }).catch(function () { fail('Network error. The choice was not saved.'); });
    }

    function renderWorkspaces(data) {
        var box = $('aicli-cr-workspaces'); clear(box);
        var defaults = data.defaults;
        // #1088: the phone still connects, but it shows no conversations until a workspace qualifies.
        if (data.enabled && data.eligible_workspace === false) {
            var none = el('div', 'cr-warn-box', 'No Codex workspace matches the conversation setting. The ChatGPT app connects, but it shows no conversations. Start a Codex workspace with sharing on, or change "Conversations shown in ChatGPT Remote".');
            none.setAttribute('data-testid', 'codex-remote-no-eligible');
            box.appendChild(none);
        }
        if (!data.workspaces || !data.workspaces.length) { box.appendChild(el('p', 'cr-empty', 'No Codex workspaces.')); return; }
        var head = el('div', 'cr-ws-head');
        // The (i) of the Show and Upgrade block columns sits in the column header, so the selects of a row line up.
        [['Workspace', null], ['Show in ChatGPT', 'codex-remote-workspace-show'], ['Share live session', null], ['Upgrade stops server', null], ['Upgrade block', 'codex-remote-upgrade-block']].forEach(function (t) {
            var cell = el('div', 'cr-ws-head-cell', t[0]);
            if (t[1]) cell.appendChild(helpBtn(t[1], t[0]));
            head.appendChild(cell);
        });
        box.appendChild(head);
        data.workspaces.forEach(function (w) {
            var row = el('div', 'cr-ws');
            row.appendChild(el('div', 'cr-ws-name', w.name + (w.visible ? '' : ' (hidden)')));
            var showCell = labelled('Show in ChatGPT Remote', threeWay(w.override, onOff(defaults.show), 'Show ' + w.name + ' in ChatGPT Remote', function (v) {
                wsSave('codex_remote_set_workspace', w, v, showCell._row, 'Show');
            }, { 'data-cr-ws-field': 'show' }), 'codex-remote-workspace-show');
            var shareCell = labelled('Share live Codex session', threeWay(w.share_override || 'default', onOff(defaults.share), 'Share the live session of ' + w.name, function (v) {
                wsSave('codex_remote_set_workspace_share', w, v, shareCell._row, 'Share');
            }, { 'data-cr-ws-field': 'share' }));
            var upCell = labelled('Upgrade stops Codex workspace server', threeWay(w.upgrade_stop_override || 'default', onOff(defaults.upgrade_stop), 'Upgrade stops the server of ' + w.name, function (v) {
                wsSave('codex_remote_set_workspace_upgrade', w, v, upCell._row, 'Upgrade stop');
            }, { 'data-cr-ws-field': 'upgrade' }));

            var ov = String(w.upgrade_block_override == null ? 'default' : w.upgrade_block_override);
            var bsel = document.createElement('select');
            bsel.setAttribute('aria-label', 'Upgrade block of ' + w.name);
            bsel.setAttribute('data-cr-ws-field', 'block');
            option(bsel, 'default', 'Server default (' + describe('block', defaults.upgrade_block_seconds) + ')');
            option(bsel, 'none', 'No block'); option(bsel, 'custom', 'Custom');
            bsel.value = ov === 'default' ? 'default' : (ov === '0' ? 'none' : 'custom');
            var bin = document.createElement('input');
            bin.type = 'number'; bin.step = '0.25'; bin.min = '0.25';
            bin.setAttribute('data-cr-ws-block-value', '1');
            bin.setAttribute('aria-label', 'Upgrade block of ' + w.name + ' in minutes');
            bin.value = bsel.value === 'custom' ? String(toUnit('block', ov)) : '';
            bin.disabled = bsel.value !== 'custom';
            bin.hidden = bsel.value !== 'custom';
            var blockCell = labelled('Block new server starts after an upgrade', el('span', 'cr-pair'), 'codex-remote-upgrade-block');
            var pair = blockCell._row.firstChild;
            var binUnit = el('span', 'cr-unit', 'min');
            binUnit.hidden = bsel.value !== 'custom';
            pair.appendChild(bsel); pair.appendChild(bin); pair.appendChild(binUnit);
            bsel.addEventListener('change', function () {
                bin.disabled = bsel.value !== 'custom';
                bin.hidden = bsel.value !== 'custom';
                binUnit.hidden = bsel.value !== 'custom';
                if (bsel.value === 'custom') { bin.focus(); return; }
                wsSave('codex_remote_set_workspace_upgrade_block', w, bsel.value === 'none' ? '0' : 'default', blockCell._row, 'Upgrade block');
            });
            var commitBlock = function () {
                if (bsel.value !== 'custom') return;
                var stored = fromUnit('block', bin.value);
                if (stored === null || stored === 0) { fail('Enter minutes from 0.25 to 60, or choose No block.'); return; }
                wsSave('codex_remote_set_workspace_upgrade_block', w, String(stored), blockCell._row, 'Upgrade block');
            };
            bin.addEventListener('change', commitBlock);
            bin.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); commitBlock(); } });

            row.appendChild(showCell); row.appendChild(shareCell); row.appendChild(upCell); row.appendChild(blockCell);
            box.appendChild(row);
            var n = null;
            if (w.share_protected) n = note('Not shared: file or credential protection is on for this workspace.', true);
            else if (w.workspace_running && w.share_unavailable) n = note('Live sharing is unavailable; the terminal uses local Codex.', true);
            else if (w.workspace_running && w.share_phone_disconnected) n = note('Phone not connected; restart this workspace to share.', true);
            else if (w.workspace_running && w.share_needs_restart) n = note(w.share_enabled ? 'Sharing needs a restart.' : 'Phone access is off. Restart to use local Codex.', true);
            else if (w.share_server_running && !w.share_enabled) n = note('Phone access is off; the terminal can finish its current work.', false);
            if (n) box.appendChild(n);
        });
        if (window.aicliHelp && window.aicliHelp.attach) window.aicliHelp.attach(box);
    }

    // ---- load -------------------------------------------------------------------------------------------------------

    window.aicliLoadCodexRemote = function () {
        return crAjax('codex_remote_status', {}).then(function (data) {
            if (data.status !== 'ok') return;
            last = data;
            var sw = $('aicli-cr-enabled');
            if (sw) sw.value = data.enabled ? '1' : '0';
            // Off hides every device key control (#1010).
            $('aicli-cr-body').hidden = !data.enabled;
            if (window.aicliCards) window.aicliCards.setStatus('codex-remote', data.enabled ? ((data.devices || []).length + ' device' + ((data.devices || []).length === 1 ? '' : 's')) : 'Off');
            if (!data.enabled) return;
            var d = data.defaults;
            function setSel(id, v) { var s = refs[id].select; s.value = v; s.setAttribute('data-prev', v); }
            setSel('aicli-cr-show', d.show ? '1' : '0');
            setSel('aicli-cr-conversations', d.conversations || 'running');
            setSel('aicli-cr-share', d.share ? '1' : '0');
            setSel('aicli-cr-restrict', d.restrict ? '1' : '0');
            setSel('aicli-cr-ippin', d.ip_pin ? '1' : '0');
            if (document.activeElement !== refs['aicli-cr-ipaddr'].input) refs['aicli-cr-ipaddr'].input.value = d.ip_addr || '';
            refs['aicli-cr-ipaddr'].field.hidden = !d.ip_pin && refs['aicli-cr-ippin'].select.value !== '1';
            setSel('aicli-cr-upgrade-stop', d.upgrade_stop ? '1' : '0');
            applyNumber('aicli-cr-max-message', d.max_message_bytes);
            applyNumber('aicli-cr-max-buffer', d.max_buffer_bytes);
            applyNumber('aicli-cr-max-connections', d.max_connections);
            applyNumber('aicli-cr-max-connections-device', d.max_connections_per_device);
            applyNumber('aicli-cr-stalled-timeout', d.stalled_timeout);
            applyNumber('aicli-cr-setup-timeout', d.setup_timeout);
            applyNumber('aicli-cr-upgrade-block', d.upgrade_block_seconds);
            renderRevoked(data); renderDevices(data); renderWorkspaces(data);
        }).catch(function () {});
    };

    window.aicliCrAddDevice = function () {
        var label = (($('aicli-cr-label') || {}).value || '').trim() || 'My phone';
        crAjax('codex_remote_add_device', { label: label }).then(function (r) {
            if (r.status !== 'ok') { fail(r.message || 'Could not add the device.'); return; }
            $('aicli-cr-label').value = '';
            showKeyOnce(r.private_key || '', r.label || label);
            r.private_key = null;
            window.aicliLoadCodexRemote();
        }).catch(function () { fail('Network error. The device was not added.'); });
    };

    // The key is in this dialog only. Closing it drops the text. The server cannot show it again.
    function showKeyOnce(pem, label) {
        var back = el('div', 'cr-key-back');
        var box = el('div', 'cr-key-box');
        box.appendChild(el('h3', '', 'Private key for "' + label + '"'));
        box.appendChild(el('p', '', 'Copy this key now. The plugin shows it once and keeps no copy. In ChatGPT mobile app (tested on iPhone; Android not tested yet), add this host, choose Private key and paste the key.'));
        var ta = el('textarea', 'cr-key-text'); ta.readOnly = true; ta.value = pem; ta.setAttribute('data-testid', 'codex-remote-private-key');
        box.appendChild(ta);
        var copy = el('button', 'aicli-btn-slim', 'Copy private key'); copy.type = 'button';
        copy.addEventListener('click', function () { ta.select(); try { navigator.clipboard.writeText(ta.value); } catch (e) { document.execCommand('copy'); } });
        var close = el('button', 'aicli-btn-slim', 'Close'); close.type = 'button';
        close.addEventListener('click', function () { ta.value = ''; pem = ''; back.remove(); });
        box.appendChild(copy); box.appendChild(close); back.appendChild(box); document.body.appendChild(back);
    }

    var sw = $('aicli-cr-enabled');
    if (sw) {
        sw.addEventListener('change', function () {
            crAjax('codex_remote_set_defaults', { enabled: sw.value === '1' ? '1' : '0' }).then(function (r) {
                if (r.status !== 'ok') fail(r.message || 'Could not save.');
                window.aicliLoadCodexRemote();
            });
        });
    }

    build();
    window.aicliCodexRemoteCard = { units: { toUnit: toUnit, fromUnit: fromUnit, describe: describe }, ready: Promise.resolve() };
    window.aicliLoadCodexRemote();
})();
