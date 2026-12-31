/**
 * <module_context>
 * Description: <aicli-activity-tray> — framework-free web component surfacing
 *   in-flight slow operations (install/upgrade/storage/migrate/start) from the
 *   ActivityService registry. Included by BOTH the jQuery manager page and the
 *   React terminal page (T-08/T-09/T-10 — docs/specs/ACTIVITY_TRAY.md).
 * Dependencies: none (vanilla JS; EventSource for Nchan, fetch for AJAX).
 * Constraints: collapsed pill bottom-right, raised to bottom:48px so it clears
 *   the fixed Dynamix footer/status line (OP#1381); z-index 10003 (above Unraid
 *   headers per repo standard 10002+). Consumes the `activity` channel of the
 *   page's one multiplexed stream (aicli-events.js, EVENT_STREAM_MULTIPLEX.md);
 *   falls back to its own /sub/aicli_activity only when that script is absent.
 *   Reconcile-first on load: the first `list_activities` read lands before the
 *   stream opens. One more reconcile read fires on every stream `onopen` and on
 *   every tab `visibilitychange` to visible (EVENT_FIRST_RECONCILIATION.md R6).
 *   Poll cadence: 5 s when the stream is broken, 30 s while any entry is not
 *   `done`, 60 s idle (`_needsFastPoll`, ACTIVITY_TRAY.md "Planned changes"). A
 *   pushed entry older than the last reconcile snapshot's `ts` is dropped (R5).
 * </module_context>
 */
(function () {
    'use strict';

    var AJAX = '/plugins/unraid-aicliagents/AICliAjax.php';

    // Mirrors ui-build/src/lib/activityModel.ts STEP_LABELS — keep in sync.
    var STEP_LABELS = {
        preparing: 'Preparing environment',
        mounting_agent: 'Mounting agent storage',
        mounting_home: 'Mounting home storage',
        // S-08 (STORAGE_ASYNC_JOBS.md): cold home — mount queued as a supervisor job.
        mounting_home_queued: 'Mounting home storage (queued)',
        launching_ttyd: 'Starting terminal server',
        starting_agent: 'Launching agent',
        retrying: 'Retrying…',
        // ACTIVITY_TRAY_PLAIN_NOTICES.md R8: raw step words are never shown.
        queued: 'Queued',
        running: 'Running',
        done: '',
        completed: ''
    };

    // R2: a grey line that only repeats the pill (or says the work is done) is not drawn.
    var REPEATS_PILL = { done: 1, applied: 1, sent: 1, completed: 1, dropped: 1 };

    function csrf() {
        if (window.csrf_token) return window.csrf_token;
        var el = document.querySelector('input[name="csrf_token"]');
        return el ? el.value : '';
    }

    function ajaxUrl(action, params) {
        var url = AJAX + '?action=' + encodeURIComponent(action) + '&csrf_token=' + encodeURIComponent(csrf());
        if (params) {
            Object.keys(params).forEach(function (k) {
                url += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(params[k]);
            });
        }
        return url;
    }

    // Forgejo #997: the one read this file makes is list_activities. Every other action changes
    // something, so it goes as POST: the token is in the body and in the X-CSRF-TOKEN header, not in
    // the address (docs/specs/CSRF_POST_ONLY.md).
    var READ_ACTIONS = { list_activities: 1 };
    function ajaxFetch(action, params) {
        if (READ_ACTIONS[action]) return fetch(ajaxUrl(action, params));
        var token = csrf();
        var body = new URLSearchParams();
        Object.keys(params || {}).forEach(function (k) { body.set(k, params[k]); });
        body.set('csrf_token', token);
        return fetch(AJAX + '?action=' + encodeURIComponent(action), {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-TOKEN': token },
            body: body.toString()
        });
    }

    function stepText(entry) {
        var s = String(entry.step || '').trim();
        var low = s.toLowerCase();
        return Object.prototype.hasOwnProperty.call(STEP_LABELS, low) ? STEP_LABELS[low] : s;
    }

    // The word the pill shows for an entry (same rule _row() draws).
    function pillWord(a) {
        if (a && a.meta && a.meta.healthCard === true) {
            if (a.meta.tone === 'attention') return 'Needs attention';
            if (a.meta.tone === 'suggestion') return 'Suggestion';
        }
        if (a.status === 'pending_approval') return 'needs approval';
        if (a.status === 'relay_waiting') return 'waiting';
        return (a.meta && a.meta.chip) ? a.meta.chip : String(a.status || '');
    }

    /** #1203: the action a failed row offers (meta.action), or '' when none is known. Only the clean-up exists today. */
    function failedActionOf(a) {
        var act = a && a.status === 'failed' && a.meta && typeof a.meta.action === 'string' ? a.meta.action : '';
        return act === 'remove_old_versions' ? act : '';
    }
    // R5: a FAILED row with a recovery sentence (anything but the hook word `retry`) shows it as the grey line.
    function recoveryText(a) {
        var r = a.recovery;
        return (a.status === 'failed' && typeof r === 'string' && r.trim() !== '' && r.trim().toLowerCase() !== 'retry') ? r.trim() : '';
    }

    // R2/R5/R8: the grey line of a row, or '' when nothing is drawn.
    function greyLine(a) {
        var t = recoveryText(a) || stepText(a);
        if (!t) return '';
        var n = t.toLowerCase().replace(/[.!\s]+$/, '');
        if (n === pillWord(a).toLowerCase() || n === String(a.status || '').toLowerCase() || REPEATS_PILL[n]) return '';
        return t;
    }

    // docs/specs/HUMAN_ACTOR_IDENTITY.md R6: the person who acted, for example "by root (John)". An approval
    // or a rejection names the person who clicked. An old entry has none of these fields, so it draws nothing.
    function actorLine(a) {
        function clean(v) { return typeof v === 'string' ? v.trim() : ''; }
        if (clean(a.approvedBy) !== '') return 'approved by ' + clean(a.approvedBy);
        if (clean(a.rejectedBy) !== '') return 'rejected by ' + clean(a.rejectedBy);
        if (clean(a.actor) !== '') return 'by ' + clean(a.actor);
        return '';
    }

    // R3: a finished record of a change shows its age where the pill would be.
    function isRecord(a) {
        return !!(a.meta && a.meta.kind === 'record');
    }
    // SCRIPTS_LIST_ROWS.md R2 (#1271): one status set for a script run, always an icon AND a word. Inline SVG: the tray
    // lives in a shadow root, so the page's icon font does not reach it.
    var RUN_SVG = function (path) {
        return '<svg aria-hidden="true" viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round">' + path + '</svg>';
    };
    var RUN_STATUS = {
        working: { word: 'Working', icon: RUN_SVG('<path d="M21 12a9 9 0 1 1-6.2-8.6"/>') },
        time_limit: { word: 'Time limit reached', icon: RUN_SVG('<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>') },
        done: { word: 'Done', icon: RUN_SVG('<path d="M5 12l5 5L20 7"/>') },
        blocked: { word: 'Blocked', icon: RUN_SVG('<path d="M12 3l10 18H2z"/><path d="M12 10v4"/><path d="M12 17.5v.5"/>') },
        failed: { word: 'Failed', icon: RUN_SVG('<path d="M6 6l12 12M18 6L6 18"/>') },
        timed_out: { word: 'Timed out', icon: RUN_SVG('<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>') }
    };
    function runStatusOf(key) {
        var k = Object.prototype.hasOwnProperty.call(RUN_STATUS, key) ? key : 'working';
        return { key: k, word: RUN_STATUS[k].word, icon: RUN_STATUS[k].icon };
    }

    function ageText(a, nowS) {
        var t = parseInt(a.heartbeatAt, 10) || parseInt(a.startedAt, 10) || nowS;
        var d = Math.max(0, nowS - t);
        if (d < 60) return 'just now';
        if (d < 3600) return Math.floor(d / 60) + ' min ago';
        if (d < 86400) return Math.floor(d / 3600) + ' h ago';
        return Math.floor(d / 86400) + ' d ago';
    }

    // UX_POLISH_2026_11.md R8: pure helpers of the keyboard, focus and history rules (tested in activityTrayUx.test.ts).
    /** The key that finds a control again after a redraw: the action, the row and the mode. '' for a control with no data-act. */
    function focusKeyOf(el) {
        if (!el || !el.getAttribute) return '';
        // The pill and the close button of the panel both say "toggle": the pill is told apart by its class.
        if (el.classList && el.classList.contains('pill')) return 'pill||';
        if (el.classList && el.classList.contains('panel')) return 'panel||';
        var act = el.getAttribute('data-act');
        if (!act) return '';
        return act + '|' + (el.getAttribute('data-opid') || '') + '|' + (el.getAttribute('data-mode') || '');
    }
    /** The attribute selector for a focus key, or '' for a key that does not parse. Values are escaped for a CSS string. */
    function focusSelectorOf(key) {
        if (!key) return '';
        if (key === 'pill||') return '.pill';
        if (key === 'panel||') return '.panel';
        var p = key.split('|');
        var q = function (v) { return String(v).replace(/["\\]/g, '\\$&'); };
        var sel = '[data-act="' + q(p[0]) + '"]';
        if (p[1]) sel += '[data-opid="' + q(p[1]) + '"]';
        if (p[2]) sel += '[data-mode="' + q(p[2]) + '"]';
        return sel;
    }
    var HISTORY_MAX = 20;
    /** Remember a finished row (done or failed) for this page session. The newest state of an opId replaces the older one. */
    function historyRemember(hist, a, nowS) {
        if (!a || !a.opId) return;
        if (a.status !== 'done' && a.status !== 'failed') return;
        hist[a.opId] = { opId: a.opId, label: String(a.label || a.opId), status: a.status,
            at: parseInt(a.heartbeatAt, 10) || parseInt(a.startedAt, 10) || nowS };
    }
    /** The finished rows that are no longer on the tray, newest first, at most HISTORY_MAX. */
    function historyEarlier(hist, currentIds) {
        var out = [];
        for (var k in hist) {
            if (Object.prototype.hasOwnProperty.call(hist, k) && !currentIds[k]) out.push(hist[k]);
        }
        out.sort(function (x, y) { return y.at - x.at; });
        return out.slice(0, HISTORY_MAX);
    }
    /** The sentence that the live region says when a row needs a person, or '' for a row that needs no announcement. */
    function announcementFor(a) {
        var label = String(a.label || 'An activity');
        // #1284: a secret request has its own sentence, with the workspace and the secret name.
        if (a.status === 'pending_approval' && isSecretRequest(a)) return secretAnnouncement(a);
        if (isHealthCard(a)) return pillWord(a) + ': ' + label + '.';
        if (a.status === 'failed') return 'Failed: ' + label + '.';
        if (a.status === 'pending_approval') return 'Needs approval: ' + label + '.';
        if (a.status === 'relay_waiting') return 'A message is waiting: ' + label + '.';
        return '';
    }

    // R3/R9: Cancel only where it stops a live worker. A record never has one; a row
    // whose Cancel only flips the row (meta.cancel === 'none') has none either.
    function showsCancel(a) {
        return !!ACTIVE[a.status] && !isRecord(a) && !(a.meta && a.meta.cancel === 'none');
    }

    // R6: the full sentence under a proposal's title; an older proposal has only the label.
    function statementText(a) {
        return (a.meta && typeof a.meta.statement === 'string' && a.meta.statement.trim() !== '') ? a.meta.statement : (a.label || '');
    }

    // ACTIVITY_TRAY_PLAIN_NOTICES.md "Structured approval card": an optional meta.card on a proposal. The server
    // builds it; every value is a string and goes through esc() here. Without a card the row draws the statement.
    function cardOf(a) {
        var c = a && a.meta && a.meta.card;
        if (!c || typeof c !== 'object') return null;
        var hasName = c.subject && typeof c.subject === 'object' && String(c.subject.name || '') !== '';
        var hasFacts = Array.isArray(c.facts) && c.facts.length > 0;
        return (hasName || hasFacts) ? c : null;
    }
    // AGENT_COMMAND_INJECTION.md R5: true when the card asks for the three answers (Allow once, Always allow, Block).
    function threeWay(a) {
        var c = a && a.meta && a.meta.card;
        var acts = c && Array.isArray(c.actions) ? c.actions : [];
        return acts.indexOf('once') !== -1 && acts.indexOf('always') !== -1 && acts.indexOf('block') !== -1;
    }
    function cardFactHtml(f) {
        if (!f || typeof f !== 'object' || !f.label) return '';
        var v = '';
        if (Array.isArray(f.chips)) {
            v += f.chips.map(function (c) { return '<span class="c-chip">' + esc(c) + '</span>'; }).join(' ');
        }
        if (f.badge) v += '<span class="c-badge ' + (f.tone === 'warn' ? 'warn' : 'ok') + '">' + esc(f.badge) + '</span>';
        if (f.value) v += esc(f.value);
        // Several values (for example folders) each get their own line.
        if (Array.isArray(f.lines)) {
            v += f.lines.map(function (l) { return '<div class="c-line">' + esc(l) + '</div>'; }).join('');
        }
        return '<dt>' + esc(f.label) + '</dt><dd>' + v + '</dd>';
    }
    function cardTechHtml(t) {
        if (!t || typeof t !== 'object' || !t.label) return '';
        var cls = t.mono ? ' class="mono"' : '';
        var v = '';
        if (Array.isArray(t.lines)) {
            v = '<ol class="c-chain">' + t.lines.map(function (l) { return '<li>' + esc(l) + '</li>'; }).join('') + '</ol>';
        } else {
            v = esc(t.value);
        }
        return '<dt>' + esc(t.label) + '</dt><dd' + cls + '>' + v + '</dd>';
    }
    function cardHtml(c, opId, open) {
        var h = '<div class="card" data-testid="approval-card">';
        if (c.subject && c.subject.name) {
            h += '<div class="c-name">' + esc(c.subject.name) + '</div>'
                + (c.subject.detail ? '<div class="c-path">' + esc(c.subject.detail) + '</div>' : '');
        }
        if (Array.isArray(c.facts) && c.facts.length) {
            h += '<dl class="c-facts">' + c.facts.map(cardFactHtml).join('') + '</dl>';
        }
        var quotes = Array.isArray(c.quotes) ? c.quotes.slice() : [];
        if (c.quote && typeof c.quote === 'object') quotes.unshift(c.quote);
        quotes.forEach(function (q) {
            if (!q || !q.text) return;
            h += (q.label ? '<div class="c-quote-label">' + esc(q.label) + '</div>' : '')
                + '<blockquote class="c-quote" tabindex="0">' + esc(q.text) + '</blockquote>';
        });
        if (c.effect) h += '<div class="c-effect">' + esc(c.effect) + '</div>';
        if (Array.isArray(c.technical) && c.technical.length) {
            h += '<details class="c-tech" data-card-opid="' + esc(opId) + '"' + (open ? ' open' : '') + '>'
                + '<summary>Technical details</summary><dl class="c-techlist">' + c.technical.map(cardTechHtml).join('') + '</dl></details>';
        }
        return h + '</div>';
    }

    // #1364: a health card is counted by its state word, never as "failed".
    function isHealthCard(a) { return !!(a && a.status === 'failed' && a.meta && a.meta.healthCard === true); }
    function cardCounts(all) {
        var c = { failed: 0, attention: 0, suggestion: 0 };
        all.forEach(function (a) {
            if (a.status !== 'failed') return;
            c[isHealthCard(a) ? (a.meta.tone === 'suggestion' ? 'suggestion' : 'attention') : 'failed']++;
        });
        return c;
    }
    function cardPillText(c) {
        var t = [];
        if (c.failed > 0) t.push(c.failed + ' failed');
        if (c.attention > 0) t.push(c.attention + (c.attention > 1 ? ' need' : ' needs') + ' attention');
        if (c.suggestion > 0) t.push(c.suggestion + ' suggestion' + (c.suggestion > 1 ? 's' : ''));
        return t.join(', ');
    }
    function healthActionName(action) {
        return action === 'backup_now' || action === 'open_storage' ? action : '';
    }
    function healthCardHtml(a, open) {
        var meta = a && a.meta ? a.meta : {};
        var details = Array.isArray(meta.details) ? meta.details : [];
        var h = '<div class="card health-card-body"><div class="health-text">' + esc(meta.text || '') + '</div>';
        if (details.length) {
            h += '<details class="c-tech" data-card-opid="' + esc(a.opId) + '"' + (open ? ' open' : '') + '>'
                + '<summary>Show details</summary><dl class="c-techlist">';
            details.forEach(function (item) {
                if (!item || typeof item !== 'object' || !item.label) return;
                h += '<dt>' + esc(item.label) + '</dt><dd' + (item.mono ? ' class="mono"' : '') + '>' + esc(item.value || '') + '</dd>';
            });
            h += '</dl></details>';
        }
        return h + '</div>';
    }

    // ---- #1284 secret request (docs/specs/SECRET_REQUEST.md, D1, D2, D5) -------------------------------------------------
    // The activity never holds a value. Every agent-written text (reason, steps) is inserted as text: esc() for the
    // card, and only a full https:// address becomes a link.
    var SECRET_ID_RE = /^[A-Za-z0-9_-]{1,128}$/;
    function isSecretRequest(a) { return !!(a && a.meta && a.meta.tool === 'aicli_request_secret'); }
    function secretWs(a) { var w = a && a.meta ? String(a.meta.workspaceName || '') : ''; return w !== '' ? w : 'A workspace'; }
    function secretName(a) { return a && a.meta ? String(a.meta.secretName || '') : ''; }
    function secretPurpose(a) { var p = a && a.meta ? a.meta.purpose : ''; return p === 'refresh' || p === 'remove' ? p : 'create'; }
    function secretHeadline(a) {
        var l = String(a.label || '').trim();
        if (l !== '') return l;
        var p = secretPurpose(a);
        if (p === 'refresh') return secretWs(a) + ' asks for a new value: ' + secretName(a);
        if (p === 'remove') return secretWs(a) + ' no longer needs ' + secretName(a);
        return secretWs(a) + ' asks for a secret';
    }
    function secretAnnouncement(a) {
        var p = secretPurpose(a);
        if (p === 'refresh') return secretWs(a) + ' asks for a new value: ' + secretName(a) + '.';
        if (p === 'remove') return secretWs(a) + ' no longer needs ' + secretName(a) + '.';
        return secretWs(a) + ' asks for a secret: ' + secretName(a) + '.';
    }
    /** "1 asks for a secret", "2 ask for a secret". */
    function secretPillText(n) { return n + (n > 1 ? ' ask' : ' asks') + ' for a secret'; }
    /** Plain text to safe HTML. Only a full https:// address becomes a link (new tab, noopener noreferrer). */
    function linkifyHtml(text) {
        var t = String(text == null ? '' : text);
        var out = '';
        var last = 0;
        var re = /https:\/\/[^\s<>"']+/g;
        var m;
        while ((m = re.exec(t)) !== null) {
            var url = m[0];
            var trail = '';
            var tm = /[.,;:!?)\]]+$/.exec(url);
            if (tm) { trail = tm[0]; url = url.slice(0, url.length - trail.length); }
            if (url.length <= 'https://'.length) continue;
            out += esc(t.slice(last, m.index));
            out += '<a href="' + esc(url) + '" target="_blank" rel="noopener noreferrer">' + esc(url) + '</a>' + esc(trail);
            last = m.index + m[0].length;
        }
        return out + esc(t.slice(last));
    }
    /** "14:02 AEDT": the time of day in the local time zone of this browser, with the zone name. */
    function secretTime(sec) {
        var n = parseInt(sec, 10);
        if (!n) return '';
        try {
            return new Intl.DateTimeFormat('en-AU', { hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZoneName: 'short' }).format(new Date(n * 1000));
        } catch (e) { return ''; }
    }
    function secretHowTo(a, which) {
        var h = a && a.meta && a.meta.howTo && typeof a.meta.howTo === 'object' ? a.meta.howTo : {};
        return typeof h[which] === 'string' ? h[which].trim() : '';
    }
    function secretStepsDetails(a, which, summary, open) {
        var steps = secretHowTo(a, which);
        if (steps === '') return '';
        return '<details class="c-tech c-howto" data-card-opid="' + esc(a.opId) + ':' + esc(which) + '"' + (open ? ' open' : '') + '>'
            + '<summary>' + esc(summary) + '</summary><div class="c-steps" data-testid="secret-steps">' + linkifyHtml(steps) + '</div></details>';
    }
    /** The card of a pending secret request (wireframe W1). Buttons are drawn by the row. */
    function secretCardHtml(a, cardOpen) {
        var m = a.meta || {};
        var p = secretPurpose(a);
        var h = '<div class="card" data-testid="secret-card">'
            // The row above the card has the same words as its title: say them once.
            + (secretHeadline(a) === String(a.label || '') ? '' : '<div class="c-name" data-testid="secret-headline">' + esc(secretHeadline(a)) + '</div>')
            + '<div class="c-path c-secretname" data-testid="secret-name">' + esc(secretName(a)) + '</div>';
        var chips = '';
        if (m.readOnly === true && p !== 'remove') chips += '<span class="c-chip">read-only is enough</span> ';
        if (m.replaces === true || p === 'refresh') chips += '<span class="c-chip">replaces the current value</span>';
        if (chips !== '') h += '<div class="c-chips" data-testid="secret-chips">' + chips + '</div>';
        if (m.savedValueSource === 'vault') h += '<div class="c-meta" data-testid="secret-saved-source">This uses the shared vault secret ' + esc(secretName(a)) + ', set in Settings under Agent secrets.</div>';
        else if (m.savedValueSource === 'workspace') h += '<div class="c-meta" data-testid="secret-saved-source">This uses the secret ' + esc(secretName(a)) + ' already saved for this workspace.</div>';
        var reason = String(m.reason || '').trim();
        if (reason !== '') {
            h += '<div class="c-quote-label">The agent wrote:</div><blockquote class="c-quote" tabindex="0" data-testid="secret-reason">' + esc(reason) + '</blockquote>';
        }
        var when = secretTime(m.askedAt);
        if (when !== '') h += '<div class="c-meta" data-testid="secret-asked">Asked ' + esc(when) + '</div>';
        var sum = p === 'refresh' ? 'How do I refresh this?' : (p === 'remove' ? 'How do I delete it at the provider?' : 'How do I create this?');
        h += secretStepsDetails(a, p, sum, !!(cardOpen && cardOpen[a.opId + ':' + p]));
        return h + '</div>';
    }

    // #493: ask with Unraid's own dialog (swal), never the browser's native
    // confirm, which only stays as the fallback when swal is missing. The open
    // tray sits at z-index 1000003, so a body class lifts the dialog above it
    // while it is open. The callback is a `function`: the webGUI's SweetAlert
    // reports a Cancel only to a callback whose source starts with "function(".
    var SWAL_LIFT_CLASS = 'aicli-swal-above-tray';
    function trayConfirm(opts, onYes) {
        if (typeof window.swal !== 'function') {
            if (window.confirm(opts.plain)) onYes();
            return;
        }
        if (!document.getElementById('aicli-swal-above-tray-css')) {
            var st = document.createElement('style');
            st.id = 'aicli-swal-above-tray-css';
            st.textContent = 'body.' + SWAL_LIFT_CLASS + ' .sweet-overlay { z-index: 1000010 !important; }'
                + 'body.' + SWAL_LIFT_CLASS + ' .sweet-alert { z-index: 1000011 !important; }'
                // The Unraid theme paints the text of each button orange, also on the coloured confirm button.
                + 'body.' + SWAL_LIFT_CLASS + ' .sweet-alert button.confirm { color: #fff !important; background-image: none !important; }';
            document.head.appendChild(st);
        }
        document.body.classList.add(SWAL_LIFT_CLASS);
        window.swal({
            title: opts.title,
            text: opts.html,
            html: true,
            type: 'warning',
            showCancelButton: true,
            confirmButtonText: opts.confirmText || 'OK',
            cancelButtonText: 'Cancel',
            // #b35900: white text on it is 4.8:1 (Epic #307); the theme orange is 2.5:1.
            confirmButtonColor: '#b35900',
        }, function (confirmed) {
            document.body.classList.remove(SWAL_LIFT_CLASS);
            if (confirmed) onYes();
        });
    }

    // #746: ONE confirm for "Convert to plain folders". The tray button and the banner on
    // the terminal page both call it, so the question and the action are the same.
    function convertHomeConfirm(user, onYes) {
        var cNote = 'The home stays on the boot disk and needs no more tidy-ups. '
            + 'Your current storage files are kept as a backup for 14 days, then removed; when the boot disk is short of space, that backup is kept on another disk. '
            // R14: never look hung. The Storage tab's dialog gives the size estimate.
            + 'For a large home this can take 30 minutes or more; the workspaces stay closed until it ends, and this tray shows the progress.';
        trayConfirm({
            title: 'Convert to plain folders?',
            html: '<div style="text-align:left;line-height:1.6">'
                + '<div style="margin-bottom:10px;">Every workspace of home <b>' + esc(user)
                + '</b> closes and opens again.</div><div>' + cNote + '</div></div>',
            plain: 'Convert the home of ' + user + ' to plain folders? Every workspace of this home closes and opens again.\n\n' + cNote,
            confirmText: 'Convert',
        }, onYes);
    }

    // #746: the banner on the terminal page calls this. It never reads the tray's entry, so
    // it works when the person hid that notice. With a tray on the page it uses the tray's
    // job starter (the progress then shows in the tray). Without one it calls the same
    // AJAX action itself.
    window.aicliConvertHome = function (user) {
        var u = user || 'root';
        convertHomeConfirm(u, function () {
            var tray = document.querySelector('aicli-activity-tray');
            if (tray && typeof tray._startHomeJob === 'function') {
                tray._startHomeJob('convert_storage', u, 'storage_reclaim_' + u.replace(/[^A-Za-z0-9_-]/g, '_'));
                return;
            }
            // #753: no tray on this page. Show the server's reason when it refuses, as the
            // tray row does; a silent refusal looked like a button that does nothing.
            ajaxFetch('convert_storage', { type: 'home', id: u })
                .then(function (r) {
                    return Promise.resolve().then(function () { return r.json(); }).then(
                        function (res) { return res; },
                        function () { return undefined; }
                    );
                })
                .then(function (res) {
                    if (!res || typeof res !== 'object') { bannerRefusal('Could not reach the server.'); return; }
                    if (res.status === 'error') {
                        var m = typeof res.message === 'string' ? res.message.trim() : '';
                        bannerRefusal(m || 'The server did not accept this.');
                    }
                })
                .catch(function () { bannerRefusal('Could not reach the server.'); });
        });
    };

    // #753: one plain sentence for a refusal on the banner path (there is no tray row).
    function bannerRefusal(message) {
        if (typeof window.swal === 'function') {
            window.swal({ title: 'Convert to plain folders', text: message, type: 'error' });
        } else if (typeof window.alert === 'function') {
            window.alert(message);
        }
    }

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    // #1294 (ACTIVITY_TRAY.md "Card buttons"): ONE button row for every card kind. A card shows its primary action or
    // its decision buttons first, then a visible Dismiss when the card may be dismissed, then one "⋯" menu with every
    // other action. A descriptor is {act, label, title, mod, opId, data}: `label` is trusted markup (a literal of this
    // file), `mod` is 'deliver' (the primary look), 'approve' (the affirmative decision look) or '' (plain).
    function btnHtml(d, inMenu) {
        var attrs = ' data-act="' + esc(d.act) + '"';
        var data = d.data || {};
        Object.keys(data).forEach(function (k) { attrs += ' data-' + k + '="' + esc(data[k]) + '"'; });
        if (d.opId !== undefined) attrs += ' data-opid="' + esc(d.opId) + '"';
        if (d.title) attrs += ' title="' + esc(d.title) + '"';
        var cls = inMenu ? 'mi' : 'btn' + (d.mod ? ' ' + d.mod : '');
        return '<button class="' + cls + '"' + attrs + '>' + d.label + '</button>';
    }
    // o: {primary: [descriptor], dismiss: descriptor|null, menu: [descriptor], name: card name for the menu label}
    function buttonRow(o) {
        var h = '';
        (o.primary || []).forEach(function (d) { h += btnHtml(d, false); });
        if (o.dismiss) h += btnHtml(o.dismiss, false);
        var menu = (o.menu || []).map(function (d) { return btnHtml(d, true); }).join('');
        if (menu) {
            h += '<details class="run-more"><summary aria-label="More actions for ' + esc(o.name || 'this notice') + '" title="More actions">&#8943;</summary>'
                + '<div class="run-menu" role="menu">' + menu + '</div></details>';
        }
        return h ? '<div class="btns">' + h + '</div>' : '';
    }
    // The one Dismiss button; `label` and `title` change only for a card that says "Later".
    function dismissBtn(opId, isLocal, label, title) {
        return { act: 'dismiss_activity', label: label || 'Dismiss', title: title || 'Hides this notice.', opId: opId, data: isLocal ? { local: '1' } : {} };
    }

    // #1184: the body text of a card is cut. A text of more than CLAMP_CHARS characters or CLAMP_LINES lines shows its
    // start and a "Show more" button; the button shows all of it. A list of files never goes into this text: it sits in
    // the closed "Show files" list (filesHtml).
    var CLAMP_CHARS = 240;
    var CLAMP_LINES = 3;
    function clampText(text) {
        var t = String(text == null ? '' : text);
        var lines = t.split('\n');
        if (t.length <= CLAMP_CHARS && lines.length <= CLAMP_LINES) return { short: t, cut: false };
        var s = lines.slice(0, CLAMP_LINES).join('\n');
        if (s.length > CLAMP_CHARS) {
            s = s.slice(0, CLAMP_CHARS);
            var sp = s.lastIndexOf(' ');
            if (sp > CLAMP_CHARS * 0.6) s = s.slice(0, sp);
        }
        return { short: s.replace(/\s+$/, '') + '…', cut: true };
    }
    /** One text block of a row: the class `cls`, cut with a Show more button when it is long. `key` names the block for the open state. */
    /** The chevron of a toggle: right-pointing when closed, down-pointing when open. The word beside it says the same. */
    function chevHtml(open) {
        return '<span class="chev" aria-hidden="true">' + (open ? '\u25BE' : '\u25B8') + '</span>';
    }
    function clampedHtml(cls, text, opId, key, open) {
        var c = clampText(text);
        // A short text keeps the plain markup. Only a cut text gets the button.
        if (!c.cut) return '<div class="' + cls + '">' + esc(text) + '</div>';
        var body = '<span data-testid="clamped-text">' + esc(c.cut && !open ? c.short : text) + '</span>';
        var btn = '<button class="more" data-act="toggle_text" data-opid="' + esc(opId) + '" data-key="' + esc(key) + '" aria-expanded="' + (open ? 'true' : 'false') + '">'
              + chevHtml(open) + '<span class="lbl">' + (open ? 'Show less' : 'Show more') + '</span></button>';
        return '<div class="' + cls + ' clamped">' + body + btn + '</div>';
    }
    /**
     * meta.files: [{label, count, paths[]}], grouped by agent and folder. Closed by default. The groups show
     * "Codex sessions: 14 files"; the full paths are only inside this block. Everything goes through esc().
     */
    function filesOf(a) {
        var f = a && a.meta && a.meta.files;
        if (!Array.isArray(f)) return [];
        return f.filter(function (g) { return g && typeof g.label === 'string' && g.label !== ''; });
    }
    function filesHtml(a, open) {
        var groups = filesOf(a);
        if (!groups.length) return '';
        var h = '<details class="files" data-files-opid="' + esc(a.opId) + '"' + (open ? ' open' : '') + '><summary aria-expanded="' + (open ? 'true' : 'false') + '">' + chevHtml(open) + '<span class="lbl">Show files</span></summary>';
        groups.forEach(function (g) {
            var n = parseInt(g.count, 10) || 0;
            var paths = Array.isArray(g.paths) ? g.paths : [];
            h += '<div class="f-group"><div class="f-name">' + esc(g.label) + ': ' + n + (n === 1 ? ' file' : ' files') + '</div>';
            if (paths.length) {
                h += '<ul class="f-list">' + paths.map(function (p) { return '<li>' + esc(p) + '</li>'; }).join('') + '</ul>';
                if (n > paths.length) h += '<div class="f-more">and ' + (n - paths.length) + ' more</div>';
            }
            h += '</div>';
        });
        return h + '</details>';
    }

    var TRAY_CSS = ''
        + ':host { all: initial; }'
        // #1: clear the Dynamix footer. The Unraid 7.3.1 #footer is fixed at
        // bottom:0 with a VARIABLE height (grid/flex + .5rem padding + 1rem gap;
        // taller with license/array-status content or a narrow viewport), so the
        // old hardcoded bottom:48px could not reliably clear it. The 48px here is
        // only the pre-measurement default — _positionAboveFooter() measures the
        // live #footer at runtime and sets bottom to sit just above it (both the
        // collapsed pill and the expanded panel are children of .wrap, so raising
        // .wrap clears both). z-index 10003 keeps it above Unraid headers (10002+)
        // and the footer (10000).
        // SIDEBAR_THEME_LAYOUT.md: --aicli-content-left/-right (aicli-content-box.js)
        // are the widths of Unraid's fixed side menu; 0px on the top-menu themes.
        // #328: while the panel is OPEN it must draw above the terminal page's
        // drawer and its icon strip (z-index 1000000-1000002), which crossed it
        // on a phone. Only while open: the collapsed pill stays at 10003 so it
        // never covers Unraid's own dialogs. Modal backdrops (1000004) still win.
        + '.wrap.open { z-index: 1000003; }'
        // #1451: an open window lies at the place of the note (see _yieldToWindow). The whole frame goes, not only the note: an
        // invisible frame would still take the click that is meant for the button below it.
        + '.wrap.aside { visibility: hidden; pointer-events: none; }'
        // 2026-09-26: the pill stays in its corner under the open panel (it
        // jumped to the panel's left edge, onto other controls).
        + '.wrap.open { display: flex; flex-direction: column; align-items: flex-end; }'
        + '.wrap { position: fixed; bottom: 48px; right: calc(14px + var(--aicli-content-right, 0px)); z-index: 10003;'
        + '  font-family: clear-sans, sans-serif; font-size: 12px; color: var(--text-color, #e0e0e0); }'
        // A pinned (full screen) terminal root is its own layer at 10001. While a drawer, the Notebook or the temporary terminal is open
        // inside it, the page sets this attribute and the closed pill goes under the root, so it does not lie over them.
        + ':host([data-under-root="1"]) .wrap:not(.open) { z-index: 10000; }'
        + '.pill { display: flex; align-items: center; gap: 7px; cursor: pointer; user-select: none;'
        + '  padding: 7px 14px; border-radius: 16px; border: 1px solid var(--border-color, #444);'
        + '  background: var(--title-header-background-color, #1c1b1b); color: var(--text-color, #e0e0e0);'
        + '  box-shadow: 0 4px 14px rgba(0,0,0,0.4); font-weight: 600; }'
        + '.pill .dot { width: 8px; height: 8px; border-radius: 50%; background: var(--orange, #e68a00); }'
        // 2026-09-26 (ACTIVITY_TRAY.md): the pill carries its full text and a
        // short count; a phone shows only the dot and the count (the full text
        // stays the button's accessible name and is in the open panel).
        + '.pill .short { display: none; }'
        + '.pill .dot.spin { animation: aicli-act-pulse 1.2s ease-in-out infinite; }'
        + '.pill .dot.bad { background: #d9534f; animation: none; }'
        + '.pill .dot.stall { background: #eab308; animation: none; }'
        // waiting: parked on an external condition (e.g. an installed upgrade whose
        // storage layer activates when the last old-version process exits). Calm
        // blue, no pulse — nothing is running and nothing is wrong.
        + '.pill .dot.wait { background: #5b9bd5; animation: none; }'
        + '@keyframes aicli-act-pulse { 0%,100% { opacity: 1; } 50% { opacity: 0.25; } }'
        + '.panel { width: 340px; max-height: 50vh; overflow-y: auto; margin-bottom: 8px;'
        + '  border: 1px solid var(--border-color, #444); border-radius: 8px;'
        + '  background: var(--background-color, #262626); box-shadow: 0 10px 30px rgba(0,0,0,0.5); }'
        + '.panel-head { display: flex; align-items: center; justify-content: space-between;'
        + '  padding: 8px 12px; border-bottom: 1px solid var(--border-color, #444); font-weight: 700; }'
        + '.panel-head .close { cursor: pointer; opacity: 0.6; padding: 2px 6px; }'
        + '.panel-head .close:hover { opacity: 1; }'
        + '.row { padding: 10px 12px; border-bottom: 1px solid var(--border-color, #3a3a3a); }'
        + '.row:last-child { border-bottom: none; }'
        + '.row .top { display: flex; align-items: center; justify-content: space-between; gap: 8px; }'
        + '.row.health-card .label { font-size: 13px; font-weight: 600; }'
        + '.row.health-card .health-text { font-size: 12px; line-height: 1.5; }'
        + '.row.health-card .btns { margin-top: 8px; }'
        // R1: the title wraps to two lines; the full text stays in the tooltip.
        + '.row .label { font-weight: 700; overflow: hidden; display: -webkit-box; -webkit-box-orient: vertical;'
        + '  -webkit-line-clamp: 2; line-clamp: 2; word-break: break-word; min-width: 0; flex: 1 1 auto; }'
        + '.row .status { font-size: 10px; text-transform: uppercase; letter-spacing: 0.08em;'
        + '  padding: 1px 7px; border-radius: 9px; flex-shrink: 0; }'
        // Epic #307: each status label mixes its hue with the theme text colour,
        // so it reads at WCAG AA on the light theme (plain orange on its own
        // tint was 2:1) and stays bright on a dark one.
        + '.status.running { background: rgba(230,138,0,0.18); color: color-mix(in srgb, var(--orange, #e68a00) 50%, var(--text-color, #e0e0e0)); }'
        + '.status.stalled { background: rgba(234,179,8,0.18); color: color-mix(in srgb, #eab308 45%, var(--text-color, #e0e0e0)); }'
        + '.status.waiting { background: rgba(91,155,213,0.18); color: color-mix(in srgb, #5b9bd5 50%, var(--text-color, #e0e0e0)); }'
        + '.status.failed  { background: rgba(217,83,79,0.18); color: color-mix(in srgb, #d9534f 60%, var(--text-color, #e0e0e0)); }'
        + '.status.tone-attention { background: rgba(230,138,0,0.16); color: color-mix(in srgb, #9b5a00 48%, var(--text-color, #e0e0e0)); }'
        + '.status.tone-suggestion { background: rgba(128,128,128,0.16); color: var(--text-color, #e0e0e0); }'
        + '.status.done    { background: rgba(0,128,64,0.2); color: color-mix(in srgb, #4caf50 50%, var(--text-color, #e0e0e0)); }'
        // R3: a finished record shows its age as plain small text, not a state pill.
        + '.status.age { background: transparent; text-transform: none; letter-spacing: 0; font-size: 11px; opacity: 0.7; padding: 1px 0; }'
        // The "Earlier" rows show the status and the age: the age has a fixed width on the right, so every status pill lines up in one column.
        + '.row.hist .status.age { min-width: 6.5em; text-align: right; }'
        // An approved proposal is being carried out: a calmer purple than the "needs you" pill.
        + '.status.approved { background: rgba(155,89,182,0.12); color: color-mix(in srgb, #9b59b6 70%, var(--text-color, #e0e0e0)); }'
        // pending_approval: Tier 3 (PLUGIN_MANAGEMENT_TOOLS.md "Phase 3 as built",
        // 2026-09-09) — a tool validated a destructive request and is waiting for a
        // human, not a worker. Distinct purple so it reads as "needs YOUR action",
        // not just another in-progress task.
        // Text mixed with the theme text colour like the labels above: plain
        // purple on its own tint was 3.6:1 (white) and 3.0:1 (black); the gate's
        // axe check failed on it (#540).
        + '.status.pending_approval { background: rgba(155,89,182,0.2); color: color-mix(in srgb, #9b59b6 50%, var(--text-color, #e0e0e0)); }'
        + '.pill .dot.approve { background: #9b59b6; animation: aicli-act-pulse 1.2s ease-in-out infinite; }'
        // relay_waiting (RELAY_WAITING_PILL.md, 2026-09-09): a Relay notice the
        // readiness gate held back, now visible and one click from delivered.
        // Calm teal, no pulse — nothing is broken, it just needs a human's OK.
        + '.status.relay_waiting { background: rgba(20,184,166,0.18); color: color-mix(in srgb, #14b8a6 45%, var(--text-color, #e0e0e0)); }'
        + '.pill .dot.relay { background: #14b8a6; animation: none; }'
        // Epic #307: text mixed with the theme text colour, as the other
        // status labels above (plain teal was 1.9:1 / 2.2:1 on the light theme).
        + '.btn.deliver { border-color: #14b8a6; color: color-mix(in srgb, #14b8a6 45%, var(--text-color, #e0e0e0)); font-weight: 700; }'
        // Force inject types into a pane the plugin still judges busy. It is the
        // operator overruling a safety check, so it is amber, not the calm teal of
        // the "go and look" step that precedes it.
        + '.row .step { margin-top: 4px; font-size: 11px; opacity: 0.65; word-break: break-word; }'
        // One toggle look for Show more, Show less and Show files: a chevron, a label, a pointer, the same hover as Technical details.
        + '.row .more, .row details.files summary { cursor: pointer; min-height: 32px; display: flex; align-items: center; gap: 6px; font: inherit; font-size: 11px; color: inherit; opacity: 0.85; background: none; border: 0; padding: 0; list-style: none; }'
        + '.row details.files summary::-webkit-details-marker { display: none; }'
        + '.row .more:hover, .row details.files summary:hover { opacity: 1; text-decoration: underline; }'
        + '.row .more:focus-visible, .row details.files summary:focus-visible { outline: 2px solid currentColor; outline-offset: 2px; opacity: 1; }'
        + '.row .chev { display: inline-block; width: 10px; font-size: 10px; text-align: center; }'
        + '.row details.files { margin-top: 4px; font-size: 11px; }'
        + '.row .f-group { margin-top: 4px; }'
        + '.row .f-name { font-weight: 600; }'
        + '.row .f-list { margin: 2px 0 0; padding-left: 16px; font-family: monospace; font-size: 10px; opacity: 0.8; overflow-wrap: anywhere; max-height: 160px; overflow-y: auto; }'
        + '.row .f-more { font-size: 10px; opacity: 0.7; padding-left: 16px; }'
        + '.row .err { margin-top: 4px; font-size: 11px; color: color-mix(in srgb, #d9534f 60%, var(--text-color, #e0e0e0)); word-break: break-word; }'
        + '.row .consequence { margin-top: 4px; font-size: 11px; opacity: 0.85; word-break: break-word; }'
        // Structured approval card. Colour comes from the theme text colour (opacity and grey tints), so both themes read.
        // The Mode badge carries its meaning in its word; the tint only adds to it.
        + '.card { margin-top: 6px; font-size: 12px; }'
        + '.card .c-name { font-size: 13px; font-weight: 600; word-break: break-word; }'
        + '.card .c-path { font-size: 11px; font-family: monospace; opacity: 0.75; overflow-wrap: anywhere; margin-top: 2px; }'
        + '.card .c-facts { display: grid; grid-template-columns: 72px minmax(0, 1fr); gap: 4px 8px; margin: 8px 0 0; }'
        + '.card .c-facts dt { font-size: 11px; opacity: 0.75; margin: 0; }'
        + '.card .c-facts dd { margin: 0; font-size: 12px; overflow-wrap: anywhere; }'
        + '.card .c-chip { display: inline-block; padding: 0 8px; border-radius: 9px; background: rgba(128,128,128,0.22); font-size: 11px; line-height: 18px; }'
        + '.card .c-badge { display: inline-block; padding: 0 8px; border-radius: 9px; font-size: 11px; font-weight: 600; line-height: 18px; }'
        + '.card .c-badge.ok { background: rgba(0,128,64,0.2); color: color-mix(in srgb, #4caf50 40%, var(--text-color, #e0e0e0)); }'
        + '.card .c-badge.warn { background: rgba(234,179,8,0.2); color: color-mix(in srgb, #eab308 40%, var(--text-color, #e0e0e0)); }'
        + '.card .c-quote-label { font-size: 11px; opacity: 0.75; margin-top: 8px; }'
        + '.card .c-quote { margin: 2px 0 0; padding: 4px 8px; border-left: 3px solid rgba(128,128,128,0.6); background: rgba(128,128,128,0.12);'
        + '  max-height: 6em; overflow: auto; white-space: pre-wrap; overflow-wrap: anywhere; font-size: 12px; }'
        + '.card .c-effect { margin-top: 8px; padding-top: 8px; border-top: 1px solid var(--border-color, #3a3a3a); font-size: 12px; font-weight: 400; }'
        + '.card .c-tech { margin-top: 8px; }'
        // display:flex removes the native marker, so the summary draws its own arrow; it turns when the details open.
        + '.card .c-tech summary { cursor: pointer; min-height: 32px; display: flex; align-items: center; gap: 6px; font-size: 11px; opacity: 0.85; list-style: none; }'
        + '.card .c-tech summary::-webkit-details-marker { display: none; }'
        + '.card .c-tech summary::before { content: ""; width: 0; height: 0; border-left: 5px solid currentColor; border-top: 4px solid transparent;'
        + '  border-bottom: 4px solid transparent; transition: transform 0.15s ease-out; }'
        + '.card .c-tech[open] summary::before { transform: rotate(90deg); }'
        + '.card .c-tech summary:hover { opacity: 1; text-decoration: underline; }'
        + '.card .c-line + .c-line { margin-top: 2px; }'
        // A long approval card scrolls inside the panel; its Approve and Reject stay in view at the bottom.
        + '.row.has-card .btns { position: sticky; bottom: 0; background: var(--background-color, #262626); padding: 6px 0 2px; margin-top: 4px; }'
        + '.card .c-techlist { display: grid; grid-template-columns: 72px minmax(0, 1fr); gap: 4px 8px; margin: 4px 0 0; }'
        + '.card .c-techlist dt { font-size: 11px; opacity: 0.75; margin: 0; }'
        + '.card .c-techlist dd { margin: 0; font-size: 11px; overflow-wrap: anywhere; }'
        + '.card .c-techlist dd.mono { font-family: monospace; }'
        + '.card .c-chain { margin: 0; padding-left: 16px; }'
        // #1284 secret request card: the name wraps at "_", the chips carry words, the steps are plain text with https links only.
        + '.card .c-secretname { font-size: 12px; overflow-wrap: anywhere; }'
        + '.card .c-chips { margin-top: 6px; display: flex; flex-wrap: wrap; gap: 4px; }'
        + '.card .c-meta { margin-top: 6px; font-size: 11px; opacity: 0.75; }'
        + '.card .c-steps { margin: 2px 0 0; padding: 4px 8px; border-left: 3px solid rgba(128,128,128,0.6); background: rgba(128,128,128,0.12);'
        + '  max-height: 12em; overflow: auto; white-space: pre-wrap; overflow-wrap: anywhere; font-size: 12px; }'
        + '.card .c-steps a { color: inherit; text-decoration: underline; }'
        + '.btn.danger { border-color: #d9534f; color: color-mix(in srgb, #d9534f 60%, var(--text-color, #e0e0e0)); font-weight: 700; }'
        + '@media (pointer: coarse) { .btn { min-height: 44px; } }'
        // #1271: the script run card. The status is an icon and a word; the colour only repeats it.
        + '.run-status { display: inline-flex; align-items: center; gap: 4px; flex-shrink: 0; font-size: 11px; font-weight: 600; padding: 1px 7px; border-radius: 9px; border: 1px solid currentColor; white-space: nowrap; }'
        + '.run-status.run-done { color: var(--green, #3d9970); }'
        + '.run-status.run-blocked, .run-status.run-time_limit, .run-status.run-timed_out { color: #d08a1e; }'
        + '.run-status.run-failed { color: #d9534f; }'
        + '.run-status.run-working { color: var(--text-color, #e0e0e0); opacity: 0.85; }'
        + '.run-status.run-working svg { animation: aicli-run-spin 1.2s linear infinite; }'
        + '@keyframes aicli-run-spin { to { transform: rotate(360deg); } }'
        + '@media (prefers-reduced-motion: reduce) { .run-status.run-working svg { animation: none; } }'
        + '.run-row .run-age { opacity: 0.7; }'
        + '.run-more { margin-left: auto; position: relative; }'
        + '.run-more > summary { list-style: none; cursor: pointer; min-width: 32px; min-height: 32px; display: inline-flex; align-items: center; justify-content: center; border-radius: 4px; font-size: 16px; }'
        + '.run-more > summary::-webkit-details-marker { display: none; }'
        + '.run-more > summary:hover, .run-more[open] > summary { background: rgba(255,255,255,0.08); }'
        + '.run-more > summary:focus-visible, .run-menu .mi:focus-visible { outline: 2px solid var(--orange, #e68a00); outline-offset: 1px; }'
        + '.run-menu { position: absolute; right: 0; bottom: calc(100% + 4px); z-index: 5; min-width: 230px; display: flex; flex-direction: column; padding: 4px; border-radius: 6px;'
        + '  background: var(--background-color, #262626); border: 1px solid var(--border-color, #555); box-shadow: 0 6px 20px rgba(0,0,0,0.35); }'
        + '.run-menu .mi { text-align: left; min-height: 32px; padding: 6px 10px; font-size: 12px; border: 0; border-radius: 4px; background: transparent; color: inherit; cursor: pointer; white-space: nowrap; }'
        + '.run-menu .mi:hover { background: rgba(255,255,255,0.08); }'
        + '@media (pointer: coarse) { .btn, .run-more > summary, .run-menu .mi { min-height: 44px; } .run-more > summary { min-width: 44px; } }'
        + '.btn.approve { border-color: #9b59b6; color: color-mix(in srgb, #9b59b6 50%, var(--text-color, #e0e0e0)); font-weight: 700; }'
        + '.bar { margin-top: 6px; height: 4px; border-radius: 2px; overflow: hidden;'
        + '  background: rgba(255,255,255,0.08); }'
        + '.bar > div { height: 100%; background: var(--orange, #e68a00); transition: width 0.3s ease-out; }'
        + '.bar.stalled > div { background: #eab308; }'
        // #1294: ONE button row and ONE button size for every card (ACTIVITY_TRAY.md "Card buttons"): 8 px gaps, 32 px high
        // (44 px on a touch screen and on a phone), the same text size, a visible focus ring. The look has three variants:
        // plain, .deliver (the primary action) and .approve (the affirmative decision).
        // John, 12 Dec 2026: on a desktop the buttons keep the original small rounded look (3 px x 10 px, 11 px text).
        // 24 px is the smallest target that WCAG 2.2 AA allows. A touch screen and a phone get 44 px (rules below).
        + '.btns { margin-top: 7px; display: flex; flex-wrap: wrap; align-items: center; gap: 6px; }'
        + '.btn { cursor: pointer; box-sizing: border-box; min-height: 24px; padding: 3px 10px; font-size: 11px; line-height: 1.2; border-radius: 4px; white-space: nowrap;'
        + '  border: 1px solid var(--border-color, #555); background: transparent; color: inherit; }'
        + '.btn:hover { background: rgba(255,255,255,0.06); }'
        + '.btn:focus-visible { outline: 2px solid var(--orange, #e68a00); outline-offset: 1px; }'
        + '.empty { padding: 16px 12px; text-align: center; opacity: 0.7; }'
        // R8: the earlier rows, the link to the full log, and the text for a screen reader only.
        + '.earlier-head { padding: 8px 12px 4px; font-size: 11px; font-weight: 600; opacity: 0.8; border-top: 1px solid var(--border-color, #444); }'
        + '.row.hist .label { opacity: 0.85; }'
        // #1317: the fold button. A real button, full width, a visible focus ring; 44 px high on touch and on a narrow window.
        + '.fold { padding: 6px 12px; }'
        + '.fold-btn { display: block; width: 100%; box-sizing: border-box; min-height: 32px; padding: 4px 10px; font: inherit; font-size: 12px; text-align: center; cursor: pointer;'
        + '  border: 1px solid var(--border-color, #555); border-radius: 4px; background: transparent; color: inherit; }'
        + '.fold-btn:hover { background: rgba(255,255,255,0.06); }'
        + '.fold-btn:focus-visible { outline: 2px solid var(--orange, #e68a00); outline-offset: 2px; }'
        + '@media (pointer: coarse) { .fold-btn { min-height: 44px; } }'
        + '@media (max-width: 768px) { .fold-btn { min-height: 44px; } }'
        + '.earlier-foot { padding: 6px 12px 10px; font-size: 11px; }'
        + '.earlier-foot a { color: inherit; text-decoration: underline; }'
        + '.sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }'
        // Epic #307: the pill and the panel's close control are real <button>s
        // (keyboard and screen reader reachable). The shadow root keeps the
        // Unraid theme out, so only the UA button look is reset here.
        + 'button.pill, button.close { font: inherit; margin: 0; text-align: left; }'
        + 'button.close { border: 0; background: transparent; color: inherit; font-size: 13px; line-height: 1; }'
        // Epic #307: at phone width every control is a 44 px touch target and
        // the panel never runs off the left edge of the screen.
        + '@media (max-width: 640px) {'
        // ...and never under Unraid's side menu (sidebar themes, SIDEBAR_THEME_LAYOUT.md).
        + '  .panel { width: min(340px, calc(100vw - 28px - var(--aicli-content-left, 0px) - var(--aicli-content-right, 0px))); max-height: 60vh; }'
        + '  .pill { min-height: 44px; min-width: 44px; box-sizing: border-box; justify-content: center; padding: 7px 12px; }'
        + '  .pill .full { display: none; }'
        + '  .pill .short { display: inline; font-variant-numeric: tabular-nums; }'
        + '  .panel-head { padding: 0 0 0 12px; }'
        + '  .panel-head .close { min-width: 44px; min-height: 44px; padding: 0; opacity: 0.8;'
        + '    display: inline-flex; align-items: center; justify-content: center; }'
        + '  .btn { min-height: 44px; min-width: 44px; font-size: 13px; }'
        + '  .run-more > summary { min-width: 44px; min-height: 44px; }'
        + '  .run-menu .mi { min-height: 44px; }'
        + '}';

    // ACTIVITY_TRAY.md "When a start row appears" (2026-09-11): a start row appears only if
    // nobody watched the launch, or it went wrong. The entries still EXIST for everything
    // else — the page's cold-start overlay reads its live step text from them through
    // _emit(), which stays unfiltered. An entry with no origin (an older server) counts as
    // interactive.
    var SLOW_START_S = 10;
    function startRowVisible(a, nowS) {
        if (a.status === 'failed' || a.status === 'stalled') return true;
        var m = a.meta || {};
        if (m.reattach) return false;                                   // the agent was still running: nothing started
        if ((m.origin || 'interactive') !== 'interactive') return true; // unattended: show through its DONE
        // Watched on screen: only a SLOW launch earns a row (e.g. storage mount queued).
        return a.status === 'running' && (nowS - (parseInt(a.startedAt, 10) || nowS)) >= SLOW_START_S;
    }
    // ACTIVE marks a status with a live, cancellable worker — used only for the
    // Cancel button and the progress bar in _row(). It is NOT the poll-cadence
    // rule; see _needsFastPoll below (review D6).
    var ACTIVE = { running: 1, stalled: 1 };
    // Background job active states (queued, starting, running) that can be stopped.
    var BG_JOB_ACTIVE = { queued: 1, starting: 1, running: 1 };

    // EVENT_FIRST_RECONCILIATION.md R6 ("the tray ACTIVE set is replaced by 'any
    // entry not done'") and review D6: `pending_approval`, `failed`, `waiting` and
    // `relay_waiting` must not sit on the idle cadence. A pure function so the
    // smoke test can pin its name and behaviour by source text.
    // #1141 (John, 2026-11-30): a row that waits for a person (an approval, a Relay message to deliver) is always
    // on top of the list, the newest first. The other rows keep their order (newest start first). Stable.
    function waitsForPerson(a) { return !!a && (a.status === 'pending_approval' || a.status === 'relay_waiting'); }
    function orderForTray(list) {
        var tagged = (list || []).map(function (a, i) { return { a: a, i: i, p: waitsForPerson(a) ? 0 : 1 }; });
        tagged.sort(function (x, y) {
            if (x.p !== y.p) return x.p - y.p;
            if (x.p === 0) { var d = ((y.a.startedAt || 0) - (x.a.startedAt || 0)); if (d !== 0) return d; }
            return x.i - y.i;
        });
        return tagged.map(function (t) { return t.a; });
    }

    // #1317 (review C4 rule 5): the open panel draws at most FOLD_CAP rows above the fold. The rest folds into one button
    // "Show N older items". A row that needs the person is never folded: an approval, a Relay message, a failed, stalled or
    // waiting row, and a notice. Of the other rows, the newest stay. The order of the rows does not change.
    var FOLD_CAP = 50;
    // An approval and a Relay message (waitsForPerson), a failed, stalled or waiting row, a notice, and a new Notebook note
    // that the pill counts (a done row with an Open note button).
    function neverFolded(a) {
        if (!a) return false;
        if (waitsForPerson(a) || a.status === 'failed' || a.status === 'stalled' || a.status === 'waiting') return true;
        if (a.status === 'done' && a.meta && a.meta.artefactId && a.meta.workspaceId) return true;
        return !!(a.meta && (a.meta.kind === 'notice' || a.meta.needsYou));
    }
    // `pinned` is the set of opIds that were above the fold when the panel was last drawn open. While the panel is open
    // a row that was visible stays visible (#1200: rows keep their place); only a row that is new can be folded.
    function capRows(rows, cap, pinned) {
        var list = rows || [];
        var limit = typeof cap === 'number' ? cap : FOLD_CAP;
        if (list.length <= limit) return { shown: list, folded: [] };
        var keepCount = list.filter(neverFolded).length;
        var room = Math.max(0, limit - keepCount);
        var rest = [];
        list.forEach(function (a, i) { if (!neverFolded(a)) rest.push({ a: a, i: i, t: a.heartbeatAt || a.updatedAt || a.startedAt || 0 }); });
        rest.sort(function (x, y) { return (y.t - x.t) || (x.i - y.i); });
        var keep = {};
        rest.slice(0, room).forEach(function (r) { keep[r.i] = 1; });
        var shown = [], folded = [];
        list.forEach(function (a, i) {
            // A pinned row stays above the fold, so a live update never pushes a visible row away; a new row can still join.
            if (neverFolded(a) || keep[i] || (pinned && pinned[a.opId])) shown.push(a); else folded.push(a);
        });
        return { shown: shown, folded: folded };
    }

    // #1200 (John, 2026-12-03): while the panel is open, the rows keep the order they had when it opened. `frozen` is the list of
    // opIds from the open (null at the open: sort once). A row that is still there keeps its place and shows its new content.
    // A row that arrived after the open goes to the top, in the usual order. A row that left leaves a gap that closes at once.
    function orderWhileOpen(frozen, list) {
        if (!frozen) { var first = orderForTray(list); return { rows: first, ids: first.map(function (a) { return a.opId; }) }; }
        var byId = {};
        (list || []).forEach(function (a) { byId[a.opId] = a; });
        var known = {};
        frozen.forEach(function (id) { known[id] = 1; });
        var fresh = orderForTray((list || []).filter(function (a) { return !known[a.opId]; }));
        var kept = frozen.filter(function (id) { return byId[id]; });
        var ids = fresh.map(function (a) { return a.opId; }).concat(kept);
        return { rows: ids.map(function (id) { return byId[id]; }), ids: ids };
    }

    // #1199: the Settings page opens on the Debug Console tab when its address ends in this hash.
    var DEBUG_CONSOLE_URL = '/Settings/AICliAgentsManager#aicli-tab=debug';
    var STORAGE_SETTINGS_URL = '/Settings/AICliAgentsManager#aicli-tab=storage';

    function _needsFastPoll(entries) {
        return entries.some(function (a) { return a.status !== 'done'; });
    }

    // 2026-09-26 (ACTIVITY_TRAY.md "The pill never covers a control"): the short
    // pill text on a phone — the number of entries that are not done (or of all
    // entries, while the panel is open over done ones only).
    function _pillShortText(counts, total) {
        var n = 0;
        Object.keys(counts).forEach(function (k) { n += counts[k] || 0; });
        return String(n > 0 ? n : total);
    }

    // 2026-09-26: the pill's distance from the bottom of the window. `base` is
    // the footer clearance; `pill` is {left, right, height} of the pill; `rects`
    // are the boxes ({left, right, top, bottom}) of the controls it must not
    // cover (elements marked data-aicli-tray-avoid, e.g. the phone key row).
    // Each control in the pill's column that the pill (plus `gap`) would touch
    // lifts the pill to `gap` above that control's top; repeat until nothing
    // is touched, so stacked controls (key row, then the Latest pill) all stay
    // clear. Never lifts the pill above the top of the window.
    function _clearAvoid(base, pill, rects, vh, gap) {
        var bottom = base;
        var max = Math.max(base, vh - pill.height - gap);
        for (var pass = 0; pass < 12; pass++) {
            var moved = false;
            var pTop = vh - bottom - pill.height;
            var pBot = vh - bottom;
            for (var i = 0; i < rects.length; i++) {
                var r = rects[i];
                if (r.right <= pill.left || r.left >= pill.right) continue;   // another column
                if (r.top >= pBot + gap || r.bottom <= pTop - gap) continue;  // clear already
                var need = Math.ceil(vh - r.top + gap);
                if (need > bottom) { bottom = Math.min(need, max); moved = true; }
            }
            if (!moved || bottom >= max) break;
        }
        return bottom;
    }

    class AicliActivityTray extends HTMLElement {
        constructor() {
            super();
            this._activities = [];   // server entries
            this._local = {};        // client-only entries (e.g. auto-launch fetch .catch) keyed by opId
            // #1274: opId -> {sent, confirmedAt} for a Dismiss the person clicked. The row is hidden at
            // once and stays hidden against a list read that started before the server confirmed it.
            // A read that started after the confirmation is server truth and ends the entry.
            this._dismissing = {};
            this._pollSeq = 0;       // #1274: each list read gets a number; an older reply never overwrites a newer one
            this._pollApplied = 0;
            // relay_waiting (RELAY_WAITING_PILL.md): opId -> count at the moment the
            // operator clicked Dismiss. NEVER discards the underlying message — the
            // durable queue is untouched — this only suppresses the pill until a new
            // arrival pushes the count past what was dismissed (spec Edge Cases).
            this._relayDismissed = {};
            // relay_waiting, "look then force" (RELAY_WAITING_PILL.md R2): opId ->
            // true once the operator has been taken to that workspace. Only then
            // does the pill offer Force inject, so nobody types into a pane they
            // have not looked at. Deliberately in-memory: a reload drops the arming
            // and the operator is asked to look again.
            this._relayArmed = {};
            // opId -> what the server said about the last forced injection, shown
            // in the row. The tray used to throw this reply away, so a refused
            // delivery looked exactly like a successful one.
            this._relayNote = {};
            // opId -> true while the person has opened the Technical details of that card, so a redraw keeps it open.
            this._cardOpen = {};
            // #1184: the open "Show files" lists and the opened (not cut) texts, so a redraw keeps them.
            this._filesOpen = {};
            this._textOpen = {};
            // UX_POLISH_2026_11.md R8: finished rows of this page session, and the rows already announced to a screen reader.
            this._hist = {};
            this._announced = {};
            // opId -> {count, at} of the newest relay message the tray has seen for that
            // row. A message that is newer than this resets the arming and the note, so
            // Force inject is never offered for a message the person has not looked at.
            this._relaySeen = {};
            this._connected = false;
            this._offActivity = null;
            this._open = false;
            this._orderIds = null;   // #1200: opIds in the order of the open panel
            this._es = null;
            this._esBroken = false;
            this._pollTimer = null;
            // Last reconcile snapshot time (server epoch ms). Starts at 0 so the
            // very first message, before any snapshot has landed, is never
            // dropped by the ts guard in _subscribe()'s onmessage (R5).
            this._snapshotTs = 0;
            this._onLocal = this._onLocal.bind(this);
            this._onVisibility = this._onVisibility.bind(this);
            this._onReconcile = this._onReconcile.bind(this);
            this._onEventStatus = this._onEventStatus.bind(this);
            this._onKey = this._onKey.bind(this);
            this.attachShadow({ mode: 'open' });
        }

        connectedCallback() {
            var self = this;
            this._connected = true;
            // A tray that is removed and attached again starts from an empty shadow
            // root, so it never holds two styles or two panels.
            while (this.shadowRoot.firstChild) this.shadowRoot.removeChild(this.shadowRoot.firstChild);
            var style = document.createElement('style');
            style.textContent = TRAY_CSS;
            this.shadowRoot.appendChild(style);
            this._root = document.createElement('div');
            this._root.className = 'wrap';
            this.shadowRoot.appendChild(this._root);
            // R8: one live region that stays in the page across redraws, so a screen reader hears each new sentence.
            this._live = document.createElement('div');
            this._live.className = 'sr-only';
            this._live.setAttribute('role', 'status');
            this._live.setAttribute('aria-live', 'polite');
            this._live.setAttribute('aria-atomic', 'true');
            this.shadowRoot.appendChild(this._live);
            document.addEventListener('keydown', this._onKey, true);

            window.addEventListener('aicli-activity-local', this._onLocal);
            this._positionAboveFooter();
            this._onResize = this._positionAboveFooter.bind(this);
            window.addEventListener('resize', this._onResize);
            // 2026-09-26: a control the pill must avoid appeared or went away
            // (ui-build/src/lib/trayAvoid.ts), or the page scrolled under it.
            window.addEventListener('aicli-tray-layout', this._onResize);
            window.addEventListener('scroll', this._onResize, { passive: true });
            this._watchWindows(); // #1451
            // R6: one reconcile read on every return to the foreground. Bound in
            // the constructor and removed in disconnectedCallback, so a tray that
            // is removed and reattached never double-registers.
            document.addEventListener('visibilitychange', this._onVisibility);
            // Reconcile-first on load (R6, "reconcile-first on load: poll, apply
            // the snapshot, then open the stream"): the stream opens only after
            // the initial list_activities read has landed (success or failure),
            // so _snapshotTs already holds a real value before the first message
            // can arrive.
            this._poll(function () { if (self._connected) self._subscribe(); });
            this._schedulePoll();
            this._render();
        }

        disconnectedCallback() {
            // After this point no timer, poll reply or pushed entry may draw or re-arm anything.
            this._connected = false;
            window.removeEventListener('aicli-activity-local', this._onLocal);
            window.removeEventListener('aicli-reconcile', this._onReconcile);
            window.removeEventListener('aicli-event-status', this._onEventStatus);
            if (this._offActivity) { try { this._offActivity(); } catch (e) { /* noop */ } this._offActivity = null; }
            if (this._onResize) {
                window.removeEventListener('resize', this._onResize);
                window.removeEventListener('aicli-tray-layout', this._onResize);
                window.removeEventListener('scroll', this._onResize);
            }
            if (this._windowWatch) { this._windowWatch.disconnect(); this._windowWatch = null; }
            if (this._windowTimer) { clearTimeout(this._windowTimer); this._windowTimer = null; }
            document.removeEventListener('visibilitychange', this._onVisibility);
            document.removeEventListener('keydown', this._onKey, true);
            if (this._es) { try { this._es.close(); } catch (e) { /* noop */ } this._es = null; }
            if (this._pollTimer) { clearTimeout(this._pollTimer); this._pollTimer = null; }
            if (this._ageTimer) { clearTimeout(this._ageTimer); this._ageTimer = null; }
            if (this._gotoTimers) {
                for (var k in this._gotoTimers) { clearTimeout(this._gotoTimers[k]); }
                this._gotoTimers = {};
            }
        }

        /** R8: Escape closes the open panel when the focus is inside the tray, and gives the focus back to the pill. */
        _onKey(e) {
            if (!this._open || !e || e.key !== 'Escape') return;
            var path = (typeof e.composedPath === 'function') ? e.composedPath() : [];
            if (path.indexOf(this) < 0) return;
            e.stopPropagation();
            e.preventDefault();
            this._open = false;
            this._render();
            var pill = this.shadowRoot && this.shadowRoot.querySelector('.pill');
            if (pill && typeof pill.focus === 'function') pill.focus();
        }

        // D4 (EVENT_ARCHITECTURE_REVIEW.md): one reconcile read on every (re)connect of the
        // page's stream. Named methods, so disconnectedCallback can remove them.
        _onReconcile() {
            if (this._connected) this._poll();
        }

        _onEventStatus(e) {
            var status = e && e.detail && e.detail.status;
            // Broken or absent stream -> the fallback poll tightens to 5 s.
            this._esBroken = (status === 'broken' || status === 'unsupported');
        }

        // R6: a tab that comes back to the foreground gets one immediate
        // reconcile read, so a phone suspended for minutes is not left showing
        // a stale tray until the next scheduled poll.
        _onVisibility() {
            if (document.visibilityState === 'visible') this._poll();
        }

        // #1: the Unraid 7.3.1 #footer is position:fixed at bottom:0 with a
        // variable height, so measure it live and sit just above it. Falls back
        // to a small clearance when the footer is relative (mobile), hidden, or
        // absent. Cheap (one getBoundingClientRect); called on mount, resize, and
        // each render so a late-appearing footer is still cleared.
        _positionAboveFooter() {
            if (!this._root) return;
            var bottom = 14;
            try {
                var f = document.getElementById('footer');
                if (f) {
                    var cs = window.getComputedStyle(f);
                    if (cs && cs.position === 'fixed' && cs.display !== 'none' && cs.visibility !== 'hidden') {
                        var r = f.getBoundingClientRect();
                        var over = Math.max(0, window.innerHeight - r.top); // footer height above the viewport bottom
                        if (over > 0) bottom = Math.ceil(over) + 12;
                    }
                }
            } catch (e) { /* keep the default clearance */ }
            // 2026-09-26: never cover a control near the bottom of the page (the
            // terminal's phone key row, its Latest pill, the one-shot hint).
            try {
                var pillEl = this._root.querySelector('.pill');
                var avoid = document.querySelectorAll('[data-aicli-tray-avoid]');
                if (pillEl && avoid.length) {
                    var pr = pillEl.getBoundingClientRect();
                    var rects = [];
                    for (var i = 0; i < avoid.length; i++) {
                        var ar = avoid[i].getBoundingClientRect();
                        if (ar.width <= 0 || ar.height <= 0) continue;
                        if (ar.bottom <= 0 || ar.top >= window.innerHeight) continue;
                        var acs = window.getComputedStyle(avoid[i]);
                        if (acs.visibility === 'hidden' || acs.display === 'none') continue;
                        rects.push({ left: ar.left, right: ar.right, top: ar.top, bottom: ar.bottom });
                    }
                    if (pr.width > 0 && rects.length) {
                        bottom = _clearAvoid(bottom, { left: pr.left, right: pr.right, height: pr.height }, rects, window.innerHeight, 8);
                    }
                }
            } catch (e) { /* keep the footer clearance */ }
            this._root.style.bottom = bottom + 'px';
            this._yieldToWindow();
        }

        // #1451: the note is a small helper, never a part of an open window. Its z-index is below every window, but a window
        // inside the workspace root in full screen, or inside the chat page, lies in a lower layer than the note. So the note
        // steps aside while an open window (aria-modal) lies at its place. The open panel stays: the person asked for it.
        _yieldToWindow() {
            if (!this._root) return;
            var aside = false;
            try {
                var pillEl = this._open ? null : this._root.querySelector('.pill');
                if (pillEl) {
                    var p = pillEl.getBoundingClientRect();
                    var open = document.querySelectorAll('[aria-modal="true"]');
                    for (var i = 0; i < open.length && !aside; i++) {
                        var r = open[i].getBoundingClientRect();
                        if (r.width <= 0 || r.height <= 0) continue;
                        if (r.right <= p.left || r.left >= p.right || r.bottom <= p.top || r.top >= p.bottom) continue;
                        var cs = window.getComputedStyle(open[i]);
                        if (cs.display === 'none' || cs.visibility === 'hidden') continue;
                        aside = true;
                    }
                }
            } catch (e) { aside = false; }
            this._root.classList.toggle('aside', aside);
        }

        // Look again when the page changes (a window opens, closes or shows by a class or a style): at most once in 120 ms.
        _watchWindows() {
            var self = this;
            if (typeof MutationObserver === 'undefined' || !document.body) return;
            this._windowWatch = new MutationObserver(function () {
                if (self._windowTimer) return;
                self._windowTimer = setTimeout(function () { self._windowTimer = null; self._yieldToWindow(); }, 120);
            });
            this._windowWatch.observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['class', 'style', 'hidden', 'aria-modal'] });
        }

        // ---- data flow ------------------------------------------------------

        _subscribe() {
            var self = this;
            // R5 (EVENT_FIRST_RECONCILIATION.md): one rule for a pushed entry,
            // whichever connection carried it.
            var apply = function (data) {
                self._esBroken = false;
                if (!data || !data.opId) return;
                // Drop a message older than the last reconcile snapshot. A
                // payload with no `ts` (an older server) is applied, for one
                // release, per EVENT_PUBLISH_OBSERVABILITY.md.
                if (typeof data.ts === 'number' && data.ts < self._snapshotTs) return;
                self._merge(data);
            };
            // EVENT_STREAM_MULTIPLEX.md R2/R3: the page's ONE multiplexed stream
            // (aicli-events.js) carries `activity`. The tray opens no connection
            // of its own when that script is on the page.
            if (window.aicliEvents && typeof window.aicliEvents.on === 'function') {
                this._esBroken = (window.aicliEvents.status === 'broken' || window.aicliEvents.status === 'unsupported');
                if (this._offActivity) { try { this._offActivity(); } catch (e) { /* noop */ } }
                this._offActivity = window.aicliEvents.on('activity', function (evt) { if (self._connected) apply(evt.data); });
                // D4 (EVENT_ARCHITECTURE_REVIEW.md): one reconcile read on every
                // (re)connect closes the gap the Nchan buffer cannot replay.
                window.addEventListener('aicli-reconcile', this._onReconcile);
                window.addEventListener('aicli-event-status', this._onEventStatus);
                return;
            }
            // Fallback: a page shell without aicli-events.js (an older page
            // generation served with this newer tray).
            if (typeof EventSource === 'undefined') { this._esBroken = true; return; }
            try {
                this._es = new EventSource('/sub/aicli_activity');
                this._es.onopen = function () {
                    self._esBroken = false;
                    self._poll();
                };
                this._es.onmessage = function (msg) {
                    var data;
                    try { data = JSON.parse(msg.data); } catch (e) { return; }
                    apply(data);
                };
                this._es.onerror = function () {
                    // EventSource auto-reconnects; flag so the fallback poll tightens to 5 s.
                    self._esBroken = true;
                };
            } catch (e) {
                this._esBroken = true;
            }
        }

        // A held Relay message is the unit the person looked at before Force inject. When a
        // newer message arrives for the same row (a bigger count, or a later arrival time),
        // the "I have looked" arming and the "Injected" note belong to the old message and go.
        _relayTrack(a) {
            var at = '';
            if (a.meta && Array.isArray(a.meta.senders)) {
                a.meta.senders.forEach(function (s) { var x = String((s && s.at) || ''); if (x > at) at = x; });
            }
            var sig = { count: parseInt(a.count, 10) || 0, at: at };
            var prev = this._relaySeen[a.opId];
            if (prev && (sig.count > prev.count || sig.at > prev.at)) {
                delete this._relayArmed[a.opId];
                delete this._relayNote[a.opId];
            }
            this._relaySeen[a.opId] = sig;
        }

        _relayForget(opId) {
            delete this._relayArmed[opId];
            delete this._relayNote[opId];
            delete this._relaySeen[opId];
        }

        _merge(entry) {
            if (entry.dismissed) {
                this._activities = this._activities.filter(function (a) { return a.opId !== entry.opId; });
                this._relayForget(entry.opId);
            } else {
                if (entry.status === 'relay_waiting') this._relayTrack(entry);
                var found = false;
                this._activities = this._activities.map(function (a) {
                    if (a.opId === entry.opId) { found = true; return entry; }
                    return a;
                });
                if (!found) this._activities.push(entry);
                delete this._local[entry.opId]; // server truth supersedes a local placeholder
            }
            this._emit();
            this._render();
        }

        /**
         * @param {Function} [onDone] Called once the read settles, success or
         *   failure, so a caller (connectedCallback's reconcile-first load, and
         *   _subscribe's onopen) can sequence work after a real attempt.
         */
        _poll(onDone) {
            var self = this;
            // A tray that is not in the page asks the server for nothing.
            if (!this._connected) return;
            var seq = ++this._pollSeq;
            var startedAt = Date.now();
            fetch(ajaxUrl('list_activities'))
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (!self._connected) return;
                    // #1274: a reply to an older read that lands after a newer one is out of date.
                    if (seq < self._pollApplied) return;
                    if (data && data.status === 'ok' && Array.isArray(data.activities)) {
                        self._pollApplied = seq;
                        // #1274: a read that started after the server confirmed a Dismiss is the truth for
                        // that row, so the client-side hiding ends. An older read keeps the row hidden.
                        Object.keys(self._dismissing).forEach(function (k) {
                            var d = self._dismissing[k];
                            if ((d.confirmedAt && startedAt >= d.confirmedAt) || Date.now() - d.sent > 120000) delete self._dismissing[k];
                        });
                        // R4/R5: the read's own `ts` (server epoch ms) becomes the new
                        // reconcile snapshot time; a payload with no `ts` (an older
                        // server) falls back to now.
                        self._snapshotTs = (typeof data.ts === 'number') ? data.ts : Date.now();
                        self._onlyNeedsMe = data.onlyNeedsMe === true;   // #1566: no list of earlier items
                        self._activities = data.activities;
                        // Drop local placeholders the server now knows about.
                        data.activities.forEach(function (a) { delete self._local[a.opId]; });
                        // A relay row that is gone from the read has drained: forget it.
                        // One that is still there may hold a newer message.
                        var live = {};
                        data.activities.forEach(function (a) {
                            if (a.status === 'relay_waiting') { live[a.opId] = 1; self._relayTrack(a); }
                        });
                        Object.keys(self._relaySeen).forEach(function (k) { if (!live[k]) self._relayForget(k); });
                        self._emit();
                        self._render();
                    }
                })
                .catch(function () { /* server unreachable — keep last state */ })
                .then(function () { if (onDone) onDone(); });
        }

        _schedulePoll() {
            var self = this;
            // 5 s when the Nchan stream is broken (fallback), 30 s while any entry
            // is not `done` (drives the server-side watchdog evaluation and covers
            // review D6: a stale failed/pending_approval/waiting/relay_waiting
            // entry can no longer hide out on the idle cadence), 60 s idle.
            var interval = this._esBroken ? 5000 : (_needsFastPoll(this._all()) ? 30000 : 60000);
            this._pollTimer = setTimeout(function () {
                if (!self._connected) return;
                self._poll();
                self._schedulePoll();
            }, interval);
        }

        _onLocal(e) {
            var entry = e && e.detail;
            if (!entry || !entry.opId) return;
            this._local[entry.opId] = entry;
            this._emit();
            this._render();
        }

        _all() {
            var ids = {};
            this._activities.forEach(function (a) { ids[a.opId] = 1; });
            var locals = Object.keys(this._local).filter(function (k) { return !ids[k]; }, this);
            var self = this;
            return this._activities.concat(locals.map(function (k) { return self._local[k]; }))
                // #1274. A held Relay message row keeps its own rule (_relayDismissed): a new message shows it again.
                .filter(function (a) { return !self._dismissing[a.opId] || a.status === 'relay_waiting'; });
        }

        /** Re-broadcast merged state for page-level consumers (React cold-start overlay, T-09). */
        _emit() {
            try {
                window.dispatchEvent(new CustomEvent('aicli-activity-change', { detail: { activities: this._all() } }));
            } catch (e) { /* noop */ }
        }

        // ---- actions ---------------------------------------------------------

        _action(action, opId, isLocal, mode) {
            var self = this;
            if (isLocal && (action === 'dismiss_activity')) {
                delete this._local[opId];
                this._emit();
                this._render();
                return;
            }
            // A reply that is not OK must show in the row. The person pressed a button
            // (often Approve on a destructive change) and has to know what happened.
            var isSendNow = action === 'send_relay_now';
            var isDeliver = action === 'deliver_relay_waiting' || isSendNow;
            var isDismiss = action === 'dismiss_activity';
            if (isDismiss) {
                // #1274: hide the row at the click. It comes back only if the server refuses.
                this._dismissing[opId] = { sent: Date.now(), confirmedAt: 0 };
                this._emit();
                this._render();
            }
            var showFailure = function (res, unreadable) {
                if (isDismiss) { delete self._dismissing[opId]; self._emit(); }
                if (unreadable) {
                    self._relayNote[opId] = isDeliver
                        ? (isSendNow ? 'Could not reach the server. Nothing was sent.' : 'Could not reach the server — nothing was injected.')
                        : 'Could not reach the server.';
                } else {
                    var m = (res && typeof res.message === 'string') ? res.message.trim() : '';
                    self._relayNote[opId] = m || (isDeliver ? 'Nothing was injected.' : 'The server did not accept this.');
                }
                self._render();
                self._poll();
            };
            // AGENT_COMMAND_INJECTION.md: a command request answers once, always or block. The server checks the mode.
            var query = { opId: opId };
            if (mode) query.mode = mode;
            ajaxFetch(action, query)
                .then(function (r) {
                    // A login page or a proxy error page is not JSON: treat it as no answer.
                    return Promise.resolve().then(function () { return r.json(); }).then(
                        function (res) { return { res: res }; },
                        function () { return { res: undefined }; }
                    );
                })
                .then(function (box) {
                    var res = box.res;
                    var readable = !!res && typeof res === 'object';
                    if (!readable) { showFailure(null, true); return; }
                    if (res.status === 'error') { showFailure(res, false); return; }
                    // A forced injection is the one action whose ANSWER matters to
                    // the operator: the queue may have drained itself, or the pane
                    // may hold no live agent at all. Show what happened in the row
                    // instead of leaving an unchanged pill to be read as failure.
                    if (isDeliver) {
                        self._relayNote[opId] = res.delivered
                            ? (isSendNow ? 'Sent.' : 'Injected into the session.')
                            : (res.message || (isSendNow ? 'Nothing was sent.' : 'Nothing was injected.'));
                    } else {
                        delete self._relayNote[opId];
                        window.dispatchEvent(new Event('aicli-background-jobs-refresh'));
                    }
                    if (isDismiss && self._dismissing[opId]) self._dismissing[opId].confirmedAt = Date.now();
                    // Draw the new note (or the cleared one) now. The list read below
                    // draws again when it lands, but it may be slow or may fail.
                    self._render();
                    self._poll();
                })
                .catch(function () {
                    showFailure(null, true);
                });
        }

        /** Stop a background job by its job id and keep failures on its Activity row. */
        _stopBackgroundJob(jobId, opId, button) {
            var self = this;
            if (!jobId) {
                this._relayNote[opId] = 'The job id is missing. The job was left running.';
                this._render();
                return;
            }
            if (button) { button.disabled = true; button.textContent = 'Stopping…'; }
            ajaxFetch('background_jobs_stop', { jobId: jobId })
                .then(function (r) {
                    return Promise.resolve().then(function () { return r.json(); }).then(
                        function (res) { return { res: res }; },
                        function () { return { res: undefined }; }
                    );
                })
                .then(function (box) {
                    var res = box.res;
                    if (!res || typeof res !== 'object') {
                        self._relayNote[opId] = 'Could not reach the server. The job was left running.';
                    } else if (res.status === 'error') {
                        var message = typeof res.message === 'string' ? res.message.trim() : '';
                        self._relayNote[opId] = message || 'The server did not stop this job.';
                    } else {
                        delete self._relayNote[opId];
                    }
                    self._render();
                    self._poll();
                })
                .catch(function () {
                    self._relayNote[opId] = 'Could not reach the server. The job was left running.';
                    self._render();
                    self._poll();
                });
        }

        /**
         * Start a home job (convert_storage or consolidate_storage) from a tray button.
         * #656: a refusal (status error) or an unreadable reply is shown in the row, and the
         * next poll draws the button enabled again. Before, the reply was dropped.
         */
        _startHomeJob(action, user, opId, params) {
            var self = this;
            var fail = function (message) {
                self._relayNote[opId] = message;
                self._render();
                self._poll();
            };
            ajaxFetch(action, params || { type: 'home', id: user })
                .then(function (r) {
                    return Promise.resolve().then(function () { return r.json(); }).then(
                        function (res) { return { res: res }; },
                        function () { return { res: undefined }; }
                    );
                })
                .then(function (box) {
                    var res = box.res;
                    if (!res || typeof res !== 'object') { fail('Could not reach the server.'); return; }
                    if (res.status === 'error') {
                        var m = typeof res.message === 'string' ? res.message.trim() : '';
                        fail(m || 'The server did not accept this.');
                        return;
                    }
                    delete self._relayNote[opId];
                    self._poll();
                })
                .catch(function () { fail('Could not reach the server.'); });
        }

        /**
         * Take the operator to one workspace. The tray is mounted on the
         * AICliAgents tab AND on Settings, so this either drives the React app on
         * this page through its own hash route, or navigates to that tab carrying
         * the same hash. `#aicliagents-root` exists only on the tab itself, which
         * is what tells the two pages apart.
         */
        _gotoWorkspace(sessionId, noteId) {
            // Returns '' when the route was started, or a short sentence the row
            // shows when it cannot be (#431: a silent no-op looked like a broken
            // button). Same id shape as ui-build/src/lib/workspaceRoute.ts.
            if (!sessionId || !/^[A-Za-z0-9_-]{1,128}$/.test(sessionId)) {
                return 'This notice does not name a workspace, so nothing was opened.';
            }
            var hash = '#aicli-workspace=' + encodeURIComponent(sessionId) + (noteId && /^[A-Za-z0-9_-]{1,128}$/.test(noteId) ? '&note=' + encodeURIComponent(noteId) : '');
            if (document.getElementById('aicliagents-root')) {
                // Same page: assigning an unchanged hash fires no hashchange, so
                // clear it first — the operator may be returning to the same
                // workspace a second time.
                if (window.location.hash === hash) {
                    window.history.replaceState(null, '', window.location.pathname + window.location.search);
                }
                window.location.hash = hash;
                return '';
            }
            window.location.href = '/AICliAgents' + hash;
            return '';
        }

        /**
         * #982 slice 5: open the move dialog of one workspace. Same seam as _gotoWorkspace: on the terminal page it sets the hash
         * `#aicli-move=<workspaceId>&target=<peerId>`; on any other page it goes to the terminal page with that hash.
         * Returns '' when started, or a short sentence for the row.
         */
        _gotoMoveDialog(sessionId, targetId) {
            if (!sessionId || !/^[A-Za-z0-9_-]{1,128}$/.test(sessionId)) return 'This notice does not name a workspace, so nothing was opened.';
            var hash = '#aicli-move=' + encodeURIComponent(sessionId) + (targetId && /^[A-Za-z0-9_-]{1,128}$/.test(targetId) ? '&target=' + encodeURIComponent(targetId) : '');
            if (document.getElementById('aicliagents-root')) {
                if (window.location.hash === hash) window.history.replaceState(null, '', window.location.pathname + window.location.search);
                window.location.hash = hash;
                return '';
            }
            window.location.href = '/AICliAgents' + hash;
            return '';
        }

        /**
         * #1374: open the log of one background job. Same seam as _gotoMoveDialog: on the terminal page it sets the hash
         * `#aicli-job-log=<jobId>`; on any other page it goes to the terminal page with that hash.
         * Returns '' when started, or a short sentence for the row.
         */
        _gotoJobLog(jobId) {
            if (!SECRET_ID_RE.test(jobId || '')) return 'This notice does not name a job, so nothing was opened.';
            var hash = '#aicli-job-log=' + encodeURIComponent(jobId);
            if (document.getElementById('aicliagents-root')) {
                if (window.location.hash === hash) window.history.replaceState(null, '', window.location.pathname + window.location.search);
                window.location.hash = hash;
                return '';
            }
            window.location.href = '/AICliAgents' + hash;
            return '';
        }

        /**
         * #1284: open the secret dialog of one request. Same seam as _gotoMoveDialog: on the terminal page it sets the hash
         * `#aicli-secret=<requestId>`; on any other page it goes to the terminal page with that hash. The hash holds the request id only.
         * Returns '' when started, or a short sentence for the row.
         */
        _gotoSecretDialog(requestId) {
            if (!requestId || !SECRET_ID_RE.test(requestId)) return 'This request has no id, so nothing was opened.';
            var hash = '#aicli-secret=' + encodeURIComponent(requestId);
            if (document.getElementById('aicliagents-root')) {
                if (window.location.hash === hash) window.history.replaceState(null, '', window.location.pathname + window.location.search);
                window.location.hash = hash;
                return '';
            }
            window.location.href = '/AICliAgents' + hash;
            return '';
        }

        /** #1284: decline, keep or remove. The value is never part of these calls. A refusal shows in the row. */
        _secretCall(action, opId, requestId, button) {
            var self = this;
            if (!requestId || !SECRET_ID_RE.test(requestId)) {
                this._relayNote[opId] = 'This request has no id, so nothing was sent.';
                this._render();
                return;
            }
            if (button) button.disabled = true;
            ajaxFetch(action, { request_id: requestId })
                .then(function (r) {
                    return Promise.resolve().then(function () { return r.json(); }).then(
                        function (res) { return { res: res }; },
                        function () { return { res: undefined }; }
                    );
                })
                .then(function (box) {
                    var res = box.res;
                    if (!res || typeof res !== 'object') {
                        self._relayNote[opId] = 'The server did not answer. Nothing changed. Try again.';
                    } else if (res.status === 'error') {
                        var m = typeof res.message === 'string' ? res.message.trim() : '';
                        self._relayNote[opId] = m || 'The server did not accept this. Nothing changed.';
                    } else {
                        delete self._relayNote[opId];
                    }
                    self._render();
                    self._poll();
                })
                .catch(function () {
                    self._relayNote[opId] = 'The server did not answer. Nothing changed. Try again.';
                    self._render();
                });
        }

        /** #1284 D1.1 to D1.5: the card of a pending secret request, with its own buttons. Never Approve or Reject. */
        _secretRow(a) {
            var m = a.meta || {};
            var p = secretPurpose(a);
            var reqId = String(m.requestId || '');
            var name = secretName(a);
            var ws = secretWs(a);
            var rq = ' data-opid="' + esc(a.opId) + '" data-request="' + esc(reqId) + '"';
            var btns = '';
            if (p === 'remove') {
                btns += '<button class="btn danger" data-act="secret_remove"' + rq + ' data-secret="' + esc(name) + '" data-ws="' + esc(ws) + '"'
                    + ' title="Asks you to confirm. Nothing is deleted until you do.">Remove&hellip;</button>';
                btns += '<button class="btn" data-act="secret_keep"' + rq + ' title="Keeps the secret. The request closes.">Keep it</button>';
            } else {
                btns += '<button class="btn approve" data-act="secret_fill"' + rq + ' title="Opens the dialog where you enter the value. Nothing is saved until you press Save there.">Fill in&hellip;</button>';
                if (m.savedValueSource === 'vault' || m.savedValueSource === 'workspace') {
                    btns += '<button class="btn" data-act="secret_use_saved"' + rq + ' title="Lets this workspace use the saved value.">Let it use the saved value</button>';
                }
                btns += '<button class="btn" data-act="secret_decline"' + rq + ' title="Tells the agent that you decline. The agent can ask again.">Decline</button>';
            }
            if (!this._cardOpen) this._cardOpen = {};
            return '<div class="row has-card" data-testid="secret-row">'
                + '<div class="top"><span class="label" title="' + esc(secretHeadline(a)) + '">' + esc(secretHeadline(a)) + '</span>'
                + '<span class="status pending_approval">needs you</span></div>'
                + secretCardHtml(a, this._cardOpen)
                + (this._relayNote[a.opId] ? '<div class="consequence" role="alert">' + esc(this._relayNote[a.opId]) + '</div>' : '')
                + '<div class="btns">' + btns + '</div>'
                + '</div>';
        }

        /** The single-note page of a note in the Global Notebook (#915), or '' for a bad id. Same shape as noteTabUrl() in the app. */
        _globalNoteUrl(noteId) {
            if (!noteId || !/^[A-Za-z0-9_-]{1,128}$/.test(noteId)) return '';
            return '/AICliNote?ws=global&note=' + encodeURIComponent(noteId);
        }

        /**
         * After a same-page "Go to": the terminal page removes the hash as soon as
         * it reads it. A hash still there after a short wait means nothing read it
         * (an old page, or the app is not running). Returns true when it is stuck.
         */
        _gotoStuck(sessionId) {
            return !!document.getElementById('aicliagents-root')
                && window.location.hash === '#aicli-workspace=' + encodeURIComponent(sessionId);
        }

        // ---- rendering -------------------------------------------------------

        _render() {
            var self = this;
            // A tray that is not in the page draws nothing and arms no timer.
            if (!this._connected || !this._root) return;
            if (this._ageTimer) { clearTimeout(this._ageTimer); this._ageTimer = null; }
            // relay_waiting entries a Dismiss click suppressed are filtered out
            // here — NOT deleted anywhere — so a new arrival (count grows past
            // what was dismissed) makes the pill reappear on its own (spec Edge
            // Cases: "Dismiss ... never discards the message").
            var nowS = Math.floor(Date.now() / 1000);
            var all = this._all().filter(function (a) {
                if (a.type === 'start' && !startRowVisible(a, nowS)) return false;
                if (self._opened && self._opened[a.opId]) return false;
                if (a.status !== 'relay_waiting') return true;
                var dismissedAt = self._relayDismissed[a.opId];
                return dismissedAt === undefined || (a.count || 0) > dismissedAt;
            });
            var running = all.filter(function (a) { return a.status === 'running'; }).length;
            var stalled = all.filter(function (a) { return a.status === 'stalled'; }).length;
            var cards = cardCounts(all);
            var failed = cards.failed;
            var health = cards.attention + cards.suggestion;
            var waiting = all.filter(function (a) { return a.status === 'waiting'; }).length;
            // #1284: a secret request is counted on its own, so the pill can lead with it.
            var secretAsks = all.filter(function (a) { return a.status === 'pending_approval' && isSecretRequest(a); }).length;
            var pending = all.filter(function (a) { return a.status === 'pending_approval'; }).length - secretAsks;
            var relayWaiting = all.filter(function (a) { return a.status === 'relay_waiting'; }).length;
            // NOTEBOOK_REFRESH_REQUEST.md R6: a note an agent just made or changed is news the person
            // wants to see, so it is the one `done` entry that may show the pill (it has an Open note button).
            var notes = all.filter(function (a) { return a.status === 'done' && a.meta && a.meta.artefactId && a.meta.workspaceId; }).length;

            // R8: finished rows are kept for this page session, and new rows that need a person are announced once.
            var currentIds = {};
            all.forEach(function (a) {
                currentIds[a.opId] = 1;
                historyRemember(self._hist, a, nowS);
                var said = announcementFor(a);
                var akey = a.opId + ':' + a.status;
                if (said && !self._announced[akey]) {
                    self._announced[akey] = 1;
                    if (self._live) {
                        var failedNotice = a.status === 'failed' && !isHealthCard(a);
                        self._live.setAttribute('role', failedNotice ? 'alert' : 'status');
                        self._live.setAttribute('aria-live', failedNotice ? 'assertive' : 'polite');
                        self._live.textContent = said;
                    }
                }
            });
            var earlier = this._onlyNeedsMe ? [] : historyEarlier(this._hist, currentIds);
            var needsPerson = running + stalled + failed + health + waiting + pending + secretAsks + relayWaiting + notes;

            // Invisible when idle: transient `done` entries (every successful
            // session start produces one for up to 60 s) must not summon the pill.
            // With finished rows in the history, a quiet "Activity" pill stays so the person can look back.
            if (!this._open) { this._orderIds = null; this._shownIds = null; this._olderOpen = false; }   // #1200 and #1317: the next open sorts and folds again (also when the tray draws nothing)
            var quiet = all.length === 0 || (!this._open && needsPerson === 0);
            if (quiet && earlier.length === 0) {
                this._root.innerHTML = '';
                return;
            }

            var pillText = running > 0 ? running + ' task' + (running > 1 ? 's' : '') + ' running' : '';
            if (stalled > 0) pillText += (pillText ? ', ' : '') + stalled + ' stalled';
            if (failed + health > 0) pillText += (pillText ? ', ' : '') + cardPillText(cards);
            if (waiting > 0) pillText += (pillText ? ', ' : '') + waiting + ' waiting';
            if (relayWaiting > 0) pillText += (pillText ? ', ' : '') + relayWaiting + ' message' + (relayWaiting > 1 ? 's' : '') + ' waiting';
            if (notes > 0) pillText += (pillText ? ', ' : '') + notes + ' Notebook update' + (notes > 1 ? 's' : '');
            // pending_approval leads the pill text (before "failed") when present:
            // a proposal sitting unread is the one state that needs a human to act,
            // not just notice.
            if (pending > 0) pillText = pending + ' need' + (pending > 1 ? '' : 's') + ' approval' + (pillText ? ', ' + pillText : '');
            // #1284: a secret request leads the pill text, before approvals and failures.
            if (secretAsks > 0) pillText = secretPillText(secretAsks) + (pillText ? ', ' + pillText : '');
            var dotClass = (pending > 0 || secretAsks > 0) ? 'dot approve'
                : (failed > 0 ? 'dot bad'
                : (stalled > 0 || cards.attention > 0 ? 'dot stall'
                : (running > 0 ? 'dot spin'
                : (relayWaiting > 0 ? 'dot relay' : 'dot wait'))));

            var html = '';
            if (this._open) {
                html += '<div class="panel" role="region" aria-label="Activity" tabindex="-1"><div class="panel-head"><span>Activity</span>'
                    + '<button type="button" class="close" data-act="toggle" title="Collapse (Escape)" aria-label="Collapse activity">&#x2715;</button></div>';
                if (all.length === 0) {
                    html += '<div class="empty">No activity now</div>';
                } else {
                    var ordered = orderWhileOpen(this._orderIds, all);
                    this._orderIds = ordered.ids;
                    // #1317: draw the newest rows; fold the older ones into one button. The count is worked out on each draw.
                    var capped = capRows(ordered.rows, FOLD_CAP, this._shownIds);
                    // The rows above the fold stay above it until the panel closes.
                    if (capped.folded.length === 0) { this._shownIds = null; this._olderOpen = false; }   // no fold: nothing to keep in place
                    else {
                        if (!this._shownIds) this._shownIds = {};
                        capped.shown.forEach(function (a) { self._shownIds[a.opId] = 1; });
                    }
                    html += capped.shown.map(this._row, this).join('');
                    if (capped.folded.length > 0) {
                        var olderOpen = !!this._olderOpen;
                        var olderN = capped.folded.length;
                        html += '<div class="fold"><button type="button" class="fold-btn" data-act="toggle_older" aria-expanded="' + (olderOpen ? 'true' : 'false') + '"'
                            + (olderOpen ? ' aria-controls="aicli-older-items"' : '') + '>'
                            + (olderOpen ? 'Hide older items' : 'Show ' + olderN + ' older item' + (olderN > 1 ? 's' : '')) + '</button></div>';
                        if (olderOpen) html += '<div id="aicli-older-items" class="older-items">' + capped.folded.map(this._row, this).join('') + '</div>';
                    }
                }
                // R8: the rows that finished in this page session and left the tray.
                if (earlier.length > 0) {
                    html += '<div class="earlier-head">Earlier in this page session</div>'
                        + earlier.map(function (h) {
                            return '<div class="row hist" data-testid="tray-earlier-row"><div class="top"><span class="label" title="' + esc(h.label) + '">' + esc(h.label) + '</span>'
                                + '<span class="status ' + esc(h.status) + '">' + esc(h.status) + '</span>'
                                + '<span class="status age">' + esc(ageText({ heartbeatAt: h.at }, nowS)) + '</span></div></div>';
                        }).join('')
                        + '<div class="earlier-foot"><a href="/Settings/AICliAgentsManager" target="_blank" rel="noopener">Open the full log</a></div>';
                }
                html += '</div>';
            }
            var fullText = quiet ? 'Activity' : (pillText || all.length + ' item' + (all.length > 1 ? 's' : ''));
            var shortText = _pillShortText({ running: running, stalled: stalled, failed: failed + health, waiting: waiting + notes, pending: pending + secretAsks, relay: relayWaiting }, all.length);
            html += '<button type="button" class="pill" data-act="toggle" aria-expanded="' + (this._open ? 'true' : 'false') + '"'
                + ' aria-label="' + (quiet ? 'Activity' : 'Activity: ' + esc(fullText)) + '" title="' + esc(fullText) + '">'
                + '<span class="' + dotClass + '" aria-hidden="true"></span>'
                + '<span class="full">' + esc(fullText) + '</span>'
                + '<span class="short" aria-hidden="true">' + esc(shortText) + '</span></button>';

            this._root.classList.toggle('open', !!this._open);
            // R8: a redraw replaces the buttons, so the focus is found again by action, row and mode.
            var focusKey = '';
            try { focusKey = focusKeyOf(this.shadowRoot.activeElement); } catch (e) { focusKey = ''; }
            this._root.innerHTML = html;
            if (focusKey) {
                // A missing action has no safe replacement. Do not move focus to a new notice.
                var back = this._root.querySelector(focusSelectorOf(focusKey));
                if (!back && focusKey !== 'pill||') back = this._root.querySelector('.panel');
                if (back && typeof back.focus === 'function') back.focus({ preventScroll: true });
            }
            // R3: the age of a finished record ("just now", "4 min ago") is worked out on each
            // draw, so an open panel redraws every 30 s while it shows one.
            if (this._open && all.some(function (a) { return isRecord(a) && a.status === 'done'; })) {
                this._ageTimer = setTimeout(function () { self._render(); }, 30000);
            }
            this._positionAboveFooter();   // re-measure: footer height varies by viewport/version

            // Keep an opened Technical details open across the redraws of the poll.
            this._root.querySelectorAll('details[data-card-opid]').forEach(function (d) {
                d.addEventListener('toggle', function () {
                    var id = d.getAttribute('data-card-opid');
                    if (d.open) self._cardOpen[id] = true; else delete self._cardOpen[id];
                });
            });

            this._root.querySelectorAll('details[data-files-opid]').forEach(function (d) {
                d.addEventListener('toggle', function () {
                    var id = d.getAttribute('data-files-opid');
                    if (d.open) self._filesOpen[id] = true; else delete self._filesOpen[id];
                    // The chevron and aria-expanded follow the state at once, with no redraw.
                    var sm = d.querySelector('summary');
                    if (sm) {
                        sm.setAttribute('aria-expanded', d.open ? 'true' : 'false');
                        var ch = sm.querySelector('.chev');
                        if (ch) ch.textContent = d.open ? '\u25BE' : '\u25B8';
                    }
                });
            });

            this._root.querySelectorAll('[data-act]').forEach(function (el) {
                el.addEventListener('click', function (ev) {
                    ev.stopPropagation();
                    var act = el.getAttribute('data-act');
                    var opId = el.getAttribute('data-opid') || '';
                    var isLocal = el.getAttribute('data-local') === '1';
                    if (act === 'toggle') { self._open = !self._open; self._render(); return; }
                    // #1317: open or close the fold of older rows. The button keeps focus (the focus key finds it again).
                    if (act === 'toggle_older') { self._olderOpen = !self._olderOpen; self._render(); return; }
                    // #1184: Show more / Show less of a cut text.
                    if (act === 'toggle_text') {
                        var tk = opId + '|' + (el.getAttribute('data-key') || '');
                        if (self._textOpen[tk]) delete self._textOpen[tk]; else self._textOpen[tk] = true;
                        self._render();
                        return;
                    }
                    // #1199: the Debug Console opens in a new tab, so the open Activity list stays.
                    if (act === 'open_debug_console') { window.open(DEBUG_CONSOLE_URL, '_blank', 'noopener'); return; }
                    if (act === 'open_storage') { window.open(STORAGE_SETTINGS_URL, '_blank', 'noopener'); return; }
                    if (act === 'backup_now') {
                        var healthUser = el.getAttribute('data-user') || '';
                        if (!/^[A-Za-z0-9._-]+$/.test(healthUser) || healthUser === '.' || healthUser === '..') {
                            self._relayNote[opId] = 'The home name is not valid. Nothing was started.';
                            self._render();
                            return;
                        }
                        el.disabled = true;
                        el.textContent = 'Starting…';
                        self._startHomeJob('backup_home', healthUser, opId, { user: healthUser });
                        return;
                    }
                    if (act === 'boot_fill_archive' || act === 'boot_fill_move') {
                        var fillKind = act === 'boot_fill_archive' ? 'archive' : 'move';
                        if (window.aicliBootSpace && typeof window.aicliBootSpace.openFromActivity === 'function') {
                            window.aicliBootSpace.openFromActivity(fillKind);
                        } else {
                            window.location.href = '/Settings/AICliAgentsManager?boot_fill_action=' + fillKind + '#boot-space';
                        }
                        return;
                    }
                    // RELAY_WAITING_PILL.md "Planned changes (2026-09-11)": Dismiss is
                    // now server-wide, through the SAME dismiss_activity action every
                    // other row uses — the server records the dismissal beside the
                    // queue file and publishes {opId,dismissed:true}, which _merge()
                    // removes the row on for every device. Hide it optimistically here
                    // too, so this device does not wait on the round trip; the durable
                    // Relay queue (and the message inside it) is never touched either
                    // way — a new arrival re-raises the pill on every device.
                    if (act === 'dismiss_relay_waiting') {
                        self._relayDismissed[opId] = parseInt(el.getAttribute('data-count'), 10) || 0;
                        self._render();
                        self._action('dismiss_activity', opId, false);
                        return;
                    }
                    // "Look, then force": the first click never touches the pane. It
                    // takes the operator to the workspace the message is waiting for,
                    // and only then does the button become Force inject.
                    // NOTEBOOK_REFRESH_REQUEST.md R6: a Notebook change line leads to the note.
                    if (act === 'open_global_note') {
                        var gUrl = self._globalNoteUrl(el.getAttribute('data-note') || '');
                        if (!gUrl) { self._relayNote[opId] = 'This notice does not name a note, so nothing was opened.'; self._render(); return; }
                        window.open(gUrl, '_blank', 'noopener');
                        (self._opened = self._opened || {})[opId] = true;
                        self._render();
                        self._action('dismiss_activity', opId, isLocal);
                        return;
                    }
                    if (act === 'goto_note') {
                        var nWs = el.getAttribute('data-session') || '';
                        var nId = el.getAttribute('data-note') || '';
                        var nWhy = self._gotoWorkspace(nWs, nId);
                        if (nWhy) { self._relayNote[opId] = nWhy; self._render(); return; }
                        // The note is on its way to the screen: this line has done its job.
                        // Dismiss it like the Dismiss button does (a second click on a line that
                        // is still there looked like a dead button).
                        (self._opened = self._opened || {})[opId] = true;
                        self._render();
                        self._action('dismiss_activity', opId, isLocal);
                        return;
                    }
                    // #1271: closing a run, or closing every later run of a script, asks first and says what it changes.
                    if ((act === 'run_close_workspace' || act === 'run_always_close' || act === 'run_close_time_limit') && !el.hasAttribute('data-confirmed')) {
                        var rName = el.getAttribute('data-name') || 'this run';
                        var always = act === 'run_always_close';
                        trayConfirm({
                            title: always ? 'Always close runs of ' + rName + '?' : 'Close ' + rName + '?',
                            html: '<div style="text-align:left;line-height:1.6">' + (always
                                ? 'This closes the workspace of this run now. Later runs of <b>' + esc(rName) + '</b> close by themselves after they report. Their reports stay in the Notebook. You can change this in Settings, Script runs.'
                                : 'This closes the workspace of the run. Its report stays in the Notebook.') + '</div>',
                            plain: always
                                ? 'Close this run now, and close later runs of ' + rName + ' after they report? You can change this in Settings, Script runs.'
                                : 'Close ' + rName + '? Its report stays in the Notebook.',
                            confirmText: always ? 'Always close' : 'Close',
                        }, function () { self._action(act, opId, isLocal, ''); });
                        return;
                    }
                    if (act === 'remove_waiting_task') {
                        self._action(act, opId, isLocal, el.getAttribute('data-task') || '');
                        return;
                    }
                    if (act === 'restart_for_waiting_tasks') {
                        var openNames = el.getAttribute('data-name') || 'the workspaces';
                        trayConfirm({
                            title: 'Restart these workspaces now?',
                            html: '<div style="text-align:left;line-height:1.6">This closes <b>' + esc(openNames) + '</b>, does the waiting tasks (five minutes at most) and opens the workspaces again with the same conversation. An agent that works is stopped and told to continue.</div>',
                            plain: 'Close ' + openNames + ', do the waiting tasks, and open the workspaces again?',
                            confirmText: 'Restart now',
                        }, function () { self._action(act, opId, isLocal, ''); });
                        return;
                    }
                    if (act === 'goto_run_workspace') {
                        var runWs = el.getAttribute('data-session') || '';
                        var runWhy = self._gotoWorkspace(runWs);
                        if (runWhy) { self._relayNote[opId] = runWhy; self._render(); return; }
                        (self._opened = self._opened || {})[opId] = true;
                        self._render();
                        return;
                    }
                    if (act === 'goto_relay_workspace') {
                        var sid = el.getAttribute('data-session') || '';
                        var why = self._gotoWorkspace(sid);
                        if (why) {
                            // Not armed: the operator has not been taken anywhere.
                            self._relayNote[opId] = why;
                            self._render();
                            return;
                        }
                        self._relayArmed[opId] = true;
                        delete self._relayNote[opId];
                        self._render();
                        // The 1.5 s check belongs to this tray: disconnectedCallback clears it, so it can
                        // never fire after the tray (or the page) is gone.
                        self._gotoTimers = self._gotoTimers || {};
                        if (self._gotoTimers[opId]) clearTimeout(self._gotoTimers[opId]);
                        self._gotoTimers[opId] = setTimeout(function () {
                            delete self._gotoTimers[opId];
                            if (self._gotoStuck(sid)) {
                                self._relayNote[opId] = 'The workspace did not open. Reload the page and try again.';
                                self._render();
                            }
                        }, 1500);
                        return;
                    }
                    // #1374: the log of a job that did not finish well. The card stays: a person reads the log and comes back.
                    if (act === 'open_job_log') {
                        var logWhy = self._gotoJobLog(el.getAttribute('data-jobid') || '');
                        if (logWhy) { self._relayNote[opId] = logWhy; self._render(); }
                        return;
                    }
                    // #1284: "Fill in…" opens the shared dialog on the terminal page. The request stays open until it is answered.
                    if (act === 'secret_fill') {
                        var sfWhy = self._gotoSecretDialog(el.getAttribute('data-request') || '');
                        if (sfWhy) { self._relayNote[opId] = sfWhy; self._render(); }
                        return;
                    }
                    if (act === 'secret_use_saved') {
                        self._secretCall('secret_request_use_saved', opId, el.getAttribute('data-request') || '', el);
                        return;
                    }
                    if (act === 'secret_decline' || act === 'secret_keep') {
                        self._secretCall(act === 'secret_decline' ? 'secret_request_decline' : 'secret_request_keep', opId, el.getAttribute('data-request') || '', el);
                        return;
                    }
                    // #1284 D1.5: removing a secret asks first. The text says it cannot be undone.
                    if (act === 'secret_remove') {
                        var srName = el.getAttribute('data-secret') || 'this secret';
                        var srWs = el.getAttribute('data-ws') || 'this workspace';
                        var srReq = el.getAttribute('data-request') || '';
                        var srText = 'The plugin deletes the value from ' + srWs + '. You cannot undo this. The token still works at the provider until you delete it there.';
                        trayConfirm({
                            title: 'Remove ' + srName + '?',
                            html: '<div style="text-align:left;line-height:1.6">The plugin deletes the value from <b>' + esc(srWs) + '</b>. You cannot undo this. The token still works at the provider until you delete it there.</div>',
                            plain: srText,
                            confirmText: 'Remove secret',
                        }, function () { self._secretCall('secret_request_remove', opId, srReq, el); });
                        return;
                    }
                    // #982 slice 5: open the move dialog (hash route), then record the item as seen. The approval runs no move.
                    if (act === 'open_move_dialog') {
                        var mvWs = el.getAttribute('data-session') || '', mvTarget = el.getAttribute('data-target') || '';
                        var mvWhy = self._gotoMoveDialog(mvWs, mvTarget);
                        if (mvWhy) { self._relayNote[opId] = mvWhy; self._render(); return; }
                        self._action('approve_activity', opId, isLocal, '');
                        return;
                    }
                    // STORAGE_RECLAIM_NOTICE.md: one click closes every open workspace of the
                    // home, tidies the storage and starts them again (the Storage tab's own
                    // consolidate flow). Confirm first: it closes sessions.
                    if (act === 'clean_agent_tmp') {
                        var tmpNote = 'This removes the temporary files of closed Claude Code sessions that did not change for 24 hours. Files of open workspaces stay.';
                        trayConfirm({
                            title: 'Clean up temporary files?', html: '<div style="text-align:left;line-height:1.6">' + tmpNote + '</div>',
                            plain: 'Clean up temporary files?\n\n' + tmpNote, confirmText: 'Clean up',
                        }, function () { el.disabled = true; el.textContent = 'Starting…'; self._startHomeJob('clean_agent_tmp', '', opId, {}); });
                        return;
                    }
                    if (act === 'consolidate_home') {
                        var user = el.getAttribute('data-user') || 'root';
                        var n = parseInt(el.getAttribute('data-count'), 10) || 0;
                        var what = n === 1 ? 'the open workspace' : 'all ' + (n || '') + ' open workspaces';
                        var them = n === 1 ? 'it' : 'them';
                        var note = 'Each agent is closed gracefully and its conversation is saved, so it can carry on.';
                        trayConfirm({
                            title: 'Close and tidy up?',
                            html: '<div style="text-align:left;line-height:1.6">'
                                + '<div style="margin-bottom:10px;">Closes ' + esc(what) + ', tidies up the storage of home <b>' + esc(user)
                                + '</b>, then starts ' + them + ' again.</div><div>' + note + '</div></div>',
                            plain: 'Close ' + what + ', tidy up the storage, then start ' + them + ' again?\n\n' + note,
                            confirmText: 'Close and tidy up',
                        }, function () {
                            el.disabled = true;
                            el.textContent = 'Starting…';
                            self._startHomeJob('consolidate_storage', user, opId);
                        });
                        return;
                    }
                    // #496 (CONVERT_LAYERED_TO_PLAIN_FOLDERS.md R9): a layered home on a disk
                    // that is not a USB stick is offered the conversion, not a merge.
                    if (act === 'convert_home') {
                        var cUser = el.getAttribute('data-user') || 'root';
                        convertHomeConfirm(cUser, function () {
                            el.disabled = true;
                            el.textContent = 'Starting…';
                            self._startHomeJob('convert_storage', cUser, opId);
                        });
                        return;
                    }
                    // #1203: a failed upgrade that the boot disk space check refused offers the clean-up. A person
                    // clicks it; it queues the same job as Storage, Boot disk space, Remove old versions.
                    if (act === 'remove_old_versions') {
                        var rAgent = el.getAttribute('data-agent') || 'all';
                        el.disabled = true;
                        el.textContent = 'Starting…';
                        self._startHomeJob('remove_old_versions', '', opId, { agent: rAgent });
                        return;
                    }
                    if (act === 'stop_background_job') {
                        var jobId = el.getAttribute('data-jobid') || '';
                        self._stopBackgroundJob(jobId, opId, el);
                        return;
                    }
                    self._action(act, opId, isLocal, el.getAttribute('data-mode') || '');
                });
            });
        }

        // SCRIPTS_LIST_ROWS.md R4-R8 (#1271): the one card of a script run. The run name, the status (icon AND word), one
        // plain line and ONE button; a decision card (time limit) has its two decision buttons instead. The rest is in "⋯".
        _runRow(a) {
            var m = a.meta || {};
            var isLocal = !!this._local[a.opId] && this._activities.every(function (sa) { return sa.opId !== a.opId; });
            var st = runStatusOf(m.runStatus);
            var name = m.runName || a.label || 'Script run';
            var line = m.runLine || a.step || '';
            var wsId = String(m.workspaceId || '');
            var wsOk = !!m.runWorkspaceExists && /^[A-Za-z0-9_-]{1,128}$/.test(wsId);
            var timeLimit = m.runAction === 'time_limit' && m.runStatus === 'time_limit' && wsOk;
            var noteId = String(m.artefactId || '');
            var hasNote = /^[A-Za-z0-9_-]{1,128}$/.test(noteId) && (m.noteNotebook === 'global' || wsOk);
            var noteBtn = function (mod) {
                var d = { act: m.noteNotebook === 'global' ? 'open_global_note' : 'goto_note', label: 'Open report', title: 'Opens the report of this run in the Notebook.', mod: mod, opId: a.opId, data: { note: noteId } };
                if (m.noteNotebook !== 'global') d.data = { session: wsId, note: noteId };
                return d;
            };
            var openWs = function (mod, title) {
                return { act: 'goto_run_workspace', label: 'Open workspace', title: title, mod: mod, opId: a.opId, data: { session: wsId } };
            };
            var primary = [];
            var more = [];
            if (timeLimit) {
                var words = m.runExtendWords ? String(m.runExtendWords) : 'one more period';
                primary.push({ act: 'run_extend_time_limit', label: 'Give more time', title: 'Gives the run ' + words + ' more.', mod: 'approve', opId: a.opId });
                primary.push({ act: 'run_close_time_limit', label: 'Close', title: 'Closes the workspace of this run.', opId: a.opId, data: { name: name } });
                more.push(openWs('', 'Opens the workspace of this run. Its details are there.'));
            } else if (wsOk) {
                primary.push(openWs('deliver', 'Opens the workspace of this run. Its details are there.'));
            } else if (hasNote) {
                primary.push(noteBtn('deliver'));
            }
            if (hasNote && (wsOk || timeLimit)) more.push(noteBtn(''));
            if (wsOk && !timeLimit && m.runAction === 'done') {
                more.push({ act: 'run_close_workspace', label: 'Close the run', title: 'Closes the workspace of this run.', opId: a.opId, data: { name: name } });
                more.push({ act: 'run_always_close', label: 'Always close runs of this script&hellip;', title: 'Closes this workspace, and closes later runs of this script after they report. It asks first.', opId: a.opId, data: { name: m.scriptLabel || 'this script' } });
            }
            var btns = buttonRow({ primary: primary, dismiss: ACTIVE[a.status] ? null : dismissBtn(a.opId, isLocal), menu: more, name: name });
            var tOpen = !!(this._textOpen && this._textOpen[a.opId + '|step']);
            return '<div class="row run-row" data-testid="run-card" data-run-status="' + esc(st.key) + '">'
                + '<div class="top"><span class="label" title="' + esc(name) + '">' + esc(name) + '</span>'
                + '<span class="run-status run-' + esc(st.key) + '" data-testid="run-status">' + st.icon + '<span>' + esc(st.word) + '</span></span></div>'
                + (line ? clampedHtml('step', line, a.opId, 'step', tOpen) : '')
                + '<div class="step run-age">' + esc(ageText(a, Math.floor(Date.now() / 1000))) + '</div>'
                + (this._relayNote[a.opId] ? '<div class="consequence">' + esc(this._relayNote[a.opId]) + '</div>' : '')
                + btns
                + '</div>';
        }

        _healthRow(a) {
            var meta = a.meta || {};
            var tone = meta.tone === 'suggestion' ? 'suggestion' : 'attention';
            var action = healthActionName(meta.action);
            var primary = [];
            var D = function (act, label, title, data) {
                return { act: act, label: label, title: title, mod: 'deliver', opId: a.opId, data: data || {} };
            };
            if (action === 'backup_now') {
                primary.push(D('backup_now', 'Back up now', 'Starts a backup of this home.', { user: String(meta.user || '') }));
            } else if (action === 'open_storage') {
                primary.push(D('open_storage', 'Open storage settings', 'Opens the Storage tab in a new tab.'));
            }
            if (!this._cardOpen) this._cardOpen = {};
            var btns = buttonRow({ primary: primary, dismiss: dismissBtn(a.opId, false), menu: [], name: a.label || a.opId });
            return '<div class="row has-card health-card" data-testid="health-card">'
                + '<div class="top"><span class="label" title="' + esc(a.label) + '">' + esc(a.label || a.opId) + '</span>'
                + '<span class="status tone-' + tone + '">' + esc(pillWord(a)) + '</span></div>'
                + healthCardHtml(a, !!this._cardOpen[a.opId])
                + (this._relayNote[a.opId] ? '<div class="consequence" role="alert">' + esc(this._relayNote[a.opId]) + '</div>' : '')
                + btns
                + '</div>';
        }

        _row(a) {
            if (a.meta && a.meta.healthCard === true) return this._healthRow(a);
            // #1284: a secret request has its own card and buttons.
            if (a.status === 'pending_approval' && isSecretRequest(a)) return this._secretRow(a);
            // #1271: a script run has its own card (one name, one status, one button); a pending approval keeps its card.
            if (a.meta && a.meta.tool === 'aicli_run' && a.meta.runStatus && a.status !== 'pending_approval') return this._runRow(a);
            var isLocal = !!this._local[a.opId] && this._activities.every(function (sa) { return sa.opId !== a.opId; });
            var active = !!ACTIVE[a.status];
            // Tier 3 (PLUGIN_MANAGEMENT_TOOLS.md "Phase 3 as built", 2026-09-09): a
            // pending item gets Approve/Reject instead of the generic Cancel/Dismiss
            // — ActivityService refuses cancel()/dismiss() on this status precisely so
            // a human cannot bypass this explicit, recorded choice.
            var pending = a.status === 'pending_approval';
            // RELAY_WAITING_PILL.md (2026-09-09): a Relay notice the readiness gate
            // held back. Two clicks, never one: the first opens the workspace so the
            // operator can SEE the pane, the second forces the notice into it through
            // the EXISTING drain for that session. Dismiss is local-only (see
            // _render()'s filter) — it never discards the message.
            var relayWaiting = a.status === 'relay_waiting';
            // An approved proposal is being carried out. The row has no Dismiss and no
            // Cancel until it ends: a Dismiss now would drop the outcome of the action.
            var approved = a.status === 'approved';
            var bootFillEntry = !!(a.meta && (a.meta.bootFillRate || a.meta.bootFillActions));
            // #1294: every kind of card fills the same three slots of buttonRow(): primary (the main action or the decision
            // buttons), dismiss (a visible Dismiss when the card may go) and menu (every other action).
            var primary = [];
            var menu = [];
            var dismiss = null;
            var D = function (act, label, title, mod, data) { return { act: act, label: label, title: title, mod: mod, opId: a.opId, data: data }; };
            if (bootFillEntry) {
                // Two answers to one question: both stay visible, like the buttons of a decision card.
                primary.push(D('boot_fill_archive', 'Archive&hellip;', 'Opens the Archive dialog. Nothing moves until you confirm there.', 'deliver'));
                primary.push(D('boot_fill_move', 'Move old sessions&hellip;', 'Opens the Move old sessions dialog. Nothing moves until you confirm there.', ''));
            }
            if (pending && threeWay(a)) {
                // AGENT_COMMAND_INJECTION.md R5: a command request has three answers. Block is a reject with mode=block.
                primary.push(D('approve_activity', 'Allow once', 'Types the line now. Nothing is saved.', 'approve', { mode: 'once' }));
                primary.push(D('approve_activity', 'Always allow', 'Types the line now. From now on this command, with any words after it, is typed without asking again for these two workspaces. You can remove the rule in the workspace menu.', 'approve', { mode: 'always' }));
                primary.push(D('reject_activity', 'Block', 'Types nothing.', '', { mode: 'block' }));
            } else if (pending && a.meta && a.meta.tool === 'aicli_propose_workspace_move' && a.meta.params) {
                // WORKSPACE_MOVE_BETWEEN_SERVERS.md (#982) slice 5: an agent only proposed. The button opens the move dialog with
                // the workspace and the server filled in. It starts no move: the Move button inside the dialog does.
                primary.push(D('open_move_dialog', 'Open the move dialog', 'Opens the move dialog. Nothing moves until you press Move there.', 'approve',
                    { session: a.meta.params.workspaceId || '', target: a.meta.params.targetBox || '' }));
                primary.push(D('reject_activity', 'Reject', 'Says no. Nothing is changed.', ''));
            } else if (pending) {
                primary.push(D('approve_activity', 'Approve', 'Carries out the change that this card describes.', 'approve'));
                primary.push(D('reject_activity', 'Reject', 'Says no. Nothing is changed.', ''));
            }
            if (relayWaiting) {
                var session = (a.meta && a.meta.sessionId) || '';
                var ws = a.workspace || (a.meta && a.meta.workspace) || '';
                if (a.action === 'send_now' && a.reasonCode !== 'own-notice-unsent' && a.reasonCode !== 'own-notice-stuck') {
                    // WEB_CHAT_SEND_WHILE_WORKING.md R13: the message waits only because the agent works and you chose to wait. One tap sends it.
                    // The server decides this (the entry says action: send_now) and checks again at the tap. Open workspace stays in the menu.
                    primary.push(D('send_relay_now', 'Send now', 'Sends the message to the agent now, while it works. The agent reads it at its next step. A question or a menu on the screen stops it.', 'deliver'));
                    menu.push(D('goto_relay_workspace', 'Open workspace', 'Opens ' + (ws ? 'the workspace "' + ws + '"' : 'this workspace') + ' so you can see what the agent is doing. Nothing is sent.', '', { session: session }));
                } else if (this._relayArmed[a.opId] && (a.reasonCode === 'own-notice-unsent' || a.reasonCode === 'own-notice-stuck')) {
                    // #320: the notice is already typed in the agent's input box. The
                    // server presses Enter only for this case, so say exactly that.
                    primary.push(D('deliver_relay_waiting', 'Press Enter', 'The notice is already typed in the agent\'s input box. This presses Enter only. Nothing is typed again.', 'deliver'));
                } else if (this._relayArmed[a.opId]) {
                    primary.push(D('deliver_relay_waiting', 'Force inject', 'Types the message into the agent now and presses Enter, without waiting for the plugin to judge the screen idle.'
                        + ' Use this when you can see the agent is idle but the plugin cannot tell — an agent that changed its interface can hold a message for ever.'
                        + ' Anything half-typed in that box goes with it.', 'deliver'));
                } else {
                    // One label for every button that opens a workspace. The name of the workspace is in the card text and the tooltip.
                    primary.push(D('goto_relay_workspace', 'Open workspace', 'Opens ' + (ws ? 'the workspace "' + ws + '"' : 'this workspace') + ' so you can see what the agent is doing. Nothing is sent yet.', 'deliver', { session: session }));
                }
                dismiss = D('dismiss_relay_waiting', 'Dismiss', 'Hides this until a new message arrives. Nothing is discarded — it stays in the inbox.', '', { count: a.count });
            }
            // STORAGE_RECLAIM_NOTICE.md: the storage tidy-up that waits on open workspaces.
            // "ask" phase: one button does the whole job; "Later" hides it for this wait.
            // "tidying" phase: state only, no buttons.
            var convertAsk = a.status === 'waiting' && a.meta && a.meta.action === 'convert_home';
            var reclaimAsk = (a.status === 'waiting' && a.meta && a.meta.action === 'consolidate_home') || convertAsk;
            var reclaimTidy = a.status === 'waiting' && a.meta && a.meta.phase === 'tidying';
            if (convertAsk) {
                // #496: the home can become plain folders, so the one button converts it.
                primary.push(D('convert_home', 'Convert to plain folders', 'Closes every workspace of this home, changes the home to plain folders, then opens them again. It needs no more tidy-ups.', 'deliver', { user: a.meta.user || 'root' }));
                dismiss = D('dismiss_activity', 'Later', 'Hides this notice. You can convert the home later on the Storage tab.', '');
            } else if (reclaimAsk) {
                primary.push(D('consolidate_home', 'Close all and tidy up', 'Closes every open workspace, tidies the storage, then starts them again. Conversations are saved first.', 'deliver',
                    { user: a.meta.user || 'root', count: a.meta.count || 0 }));
                dismiss = D('dismiss_activity', 'Later', 'Hides this notice. The banner on the terminal page stays until the tidy-up is done.', '');
            }
            // AGENT_TEMP_FOLDER.md R17 (#1585): the memory disk is nearly full.
            var ramDiskAsk = a.status === 'waiting' && a.meta && a.meta.action === 'clean_agent_tmp';
            if (ramDiskAsk) {
                primary.push(D('clean_agent_tmp', 'Clean up', 'Removes the temporary files of closed Claude Code sessions. Files of open workspaces stay.', 'deliver'));
                dismiss = D('dismiss_activity', 'Later', 'Hides this for 6 hours. It comes back earlier when the memory disk fills more.', '');
            }
            // Open note: the workspace that owns the note, and the note id, are in the entry meta.
            var noteWs = a.meta && a.meta.workspaceId, noteId = a.meta && a.meta.artefactId;
            var runWs = a.meta && a.meta.workspaceId;
            var runAction = a.meta && a.meta.tool === 'aicli_run' && a.meta.runWorkspaceExists && a.meta.runAction;
            if (!active && !pending && runAction && runWs && /^[A-Za-z0-9_-]{1,128}$/.test(runWs)) {
                var runOpen = D('goto_run_workspace', 'Open workspace', 'Opens the workspace of this script run.', 'deliver', { session: runWs });
                if (runAction === 'time_limit') {
                    // A decision card: its two decisions are the visible buttons; Open workspace moves into the menu.
                    primary.push(D('run_extend_time_limit', 'Give more time', 'Gives this run one more period equal to its original time limit.', 'approve'));
                    primary.push(D('run_close_time_limit', 'Close', 'Closes the workspace of this script run.', ''));
                    runOpen.mod = '';
                    menu.push(runOpen);
                } else {
                    primary.push(runOpen);
                    if (runAction === 'done') {
                        menu.push(D('run_close_workspace', 'Close the run', 'Closes the workspace of this script run.', ''));
                        menu.push(D('run_always_close', 'Always close runs of this script&hellip;', 'Closes this workspace, and closes later runs of this script after they report.', ''));
                    }
                }
            }
            // #915: a note in the Global Notebook (the card of a script run) opens on its own page. It needs no
            // workspace, so it opens when the workspace of the run is gone.
            if (!active && !pending && noteId && a.meta && a.meta.noteNotebook === 'global' && /^[A-Za-z0-9_-]{1,128}$/.test(noteId)) {
                primary.push(D('open_global_note', 'Open note', 'Opens this note from the Global Notebook in a new tab.', 'deliver', { note: noteId }));
            } else if (!active && !pending && noteWs && noteId && /^[A-Za-z0-9_-]{1,128}$/.test(noteWs) && /^[A-Za-z0-9_-]{1,128}$/.test(noteId)) {
                primary.push(D('goto_note', 'Open note', 'Opens this workspace and shows the note in its Notebook.', 'deliver', { session: noteWs, note: noteId }));
            }
            if (!bootFillEntry) {
                var isBgJob = !!(a.meta && a.meta.tool === 'background_job');
                var bgActive = isBgJob && !!(a.meta && BG_JOB_ACTIVE[String(a.step || a.status || '').toLowerCase()]);
                if (isBgJob && bgActive) {
                    // Background job active state: show Stop instead of Cancel.
                    primary.push(D('stop_background_job', 'Stop', 'Stops this background job.', '', { jobid: String(a.meta && a.meta.jobId || '') }));
                } else if (isBgJob && a.status === 'failed' && SECRET_ID_RE.test(String(a.meta.jobId || ''))) {
                    primary.push(D('open_job_log', 'Open log', 'Shows the saved output of this job.', 'deliver', { jobid: String(a.meta.jobId) }));
                } else if (showsCancel(a)) {
                    primary.push(D('cancel_activity', 'Cancel', 'Stops this task.', ''));
                }
            }
            if (!bootFillEntry && !pending && !approved && !relayWaiting && !reclaimAsk && !reclaimTidy && !ramDiskAsk && (!active || a.status === 'stalled')) {
                dismiss = dismissBtn(a.opId, isLocal);
            }
            // #1203: the person-only clean-up that a boot disk space refusal offers.
            if (a.status === 'failed' && failedActionOf(a) === 'remove_old_versions' && !isLocal) {
                // The space is short on the whole boot disk, so every agent is cleaned.
                primary.push(D('remove_old_versions', 'Remove old versions', 'Removes the old versions of agents that no open workspace uses. Versions in use stay.', 'deliver', { agent: 'all' }));
            }
            // #1199: a card that points to the Debug Console (server flag meta.debugConsole) opens it in a new tab. It is the
            // one button of a card that has no other action; beside another action it moves into the menu.
            if (a.status === 'failed' && a.meta && a.meta.debugConsole === true) {
                var dbg = D('open_debug_console', 'Open Debug Console', 'Opens the Debug Console in a new tab.', 'deliver');
                if (primary.length) { dbg.mod = ''; menu.push(dbg); } else primary.push(dbg);
            }
            // Recovery hook — currently `retry` (auto-launch re-run, T-10).
            if (a.status === 'failed' && a.recovery === 'retry' && !isLocal) {
                primary.push(D('retry_auto_launch', 'Retry', 'Runs the failed start again.', 'deliver'));
            }
            // WORK_WHEN_STOPPED.md Q10 (#1600): the tasks that wait until an agent has stopped. Each can be removed; the workspaces can restart now.
            var waitTasks = a.status === 'waiting' && a.meta && Array.isArray(a.meta.waitingTasks) ? a.meta.waitingTasks : [];
            if (waitTasks.length && a.meta.waitingFor === 'agent' && a.meta.waitingNames) {
                primary.push(D('restart_for_waiting_tasks', 'Restart now&hellip;', 'Closes these workspaces, does the tasks and opens them again. Asks first.', 'deliver', { name: String(a.meta.waitingNames) }));
            }
            waitTasks.forEach(function (t) {
                if (!t || !/^w[a-f0-9]{12}$/.test(String(t.id))) return;
                var title = String(t.title || 'this task');
                (waitTasks.length === 1 ? primary : menu).push(D('remove_waiting_task', waitTasks.length === 1 ? 'Remove' : 'Remove: ' + esc(title), 'Takes this task off the list. Nothing is changed.', '', { task: String(t.id), name: title }));
            });
            var btns = buttonRow({ primary: primary, dismiss: dismiss, menu: menu, name: a.label || a.opId });
            var pct = Math.max(0, Math.min(100, parseInt(a.progress, 10) || 0));
            // R3: a finished record shows its age where the pill would be.
            var record = isRecord(a) && a.status === 'done';
            var pillHtml = record
                ? '<span class="status age">' + esc(ageText(a, Math.floor(Date.now() / 1000))) + '</span>'
                : '<span class="status ' + esc(a.status) + '">' + esc(pillWord(a)) + '</span>';
            var grey = pending ? '' : greyLine(a);
            var card = pending ? cardOf(a) : null;
            if (!this._cardOpen) this._cardOpen = {};
            if (!this._textOpen) this._textOpen = {};
            if (!this._filesOpen) this._filesOpen = {};
            var self2 = this;
            var tOpen = function (k) { return !!self2._textOpen[a.opId + '|' + k]; };
            // The pending item's full plain-language consequence (R6: meta.statement when the
            // title is a short question, else the label itself — an older proposal) is shown in
            // full below the title, never just in the hover tooltip, since a human must read
            // this before clicking Approve.
            return '<div class="row' + (card ? ' has-card' : '') + '">'
                + '<div class="top"><span class="label" title="' + esc(a.label) + '">' + esc(a.label || a.opId) + '</span>'
                + pillHtml + '</div>'
                + (card ? cardHtml(card, a.opId, !!this._cardOpen[a.opId]) : '')
                + (pending && !card && statementText(a) ? '<div class="consequence">' + esc(statementText(a)) + '</div>' : '')
                // The grey step line carries "from <sender> · held because <reason>" (R2); no separate reason line.
                // What the last Force inject actually did — see _action().
                + (this._relayNote[a.opId] ? '<div class="consequence">' + esc(this._relayNote[a.opId]) + '</div>' : '')
                + (grey ? (a.status === 'relay_waiting' ? '<div class="step">' + esc(grey) + '</div>' : clampedHtml('step', grey, a.opId, 'step', tOpen('step'))) : '')
                + (actorLine(a) ? '<div class="step" data-testid="activity-actor">' + esc(actorLine(a)) + '</div>' : '')
                + (a.error && a.status === 'failed' ? clampedHtml('err', a.error, a.opId, 'error', tOpen('error')) : '')
                + (pending ? '' : filesHtml(a, !!this._filesOpen[a.opId]))
                // #1284 D1.5: a removed secret keeps the steps to delete the token at the provider, one tap away.
                + (isSecretRequest(a) && a.status === 'done' && a.meta && a.meta.secretState === 'removed'
                    ? '<div class="card">' + secretStepsDetails(a, 'remove', 'How do I delete it at the provider?', !!this._cardOpen[a.opId + ':remove']) + '</div>' : '')
                + (active ? '<div class="bar' + (a.status === 'stalled' ? ' stalled' : '') + '"><div style="width:' + pct + '%"></div></div>' : '')
                + btns
                + '</div>';
        }
    }

    // Pure layout helpers, read by ui-build/src/__tests__/activityTrayLayout.test.ts.
    AicliActivityTray.layout = { clearAvoid: _clearAvoid, pillShortText: _pillShortText };
    // Pure row rules (ACTIVITY_TRAY_PLAIN_NOTICES.md), read by ui-build/src/__tests__/activityTrayRows.test.ts.
    AicliActivityTray.rules = {
        clampText: clampText, filesOf: filesOf, stepText: stepText, failedActionOf: failedActionOf, pillWord: pillWord, greyLine: greyLine, actorLine: actorLine, ageText: ageText,
        isRecord: isRecord, showsCancel: showsCancel, statementText: statementText, cardOf: cardOf, threeWay: threeWay,
        healthActionName: healthActionName, cardCounts: cardCounts, cardPillText: cardPillText,
        focusKeyOf: focusKeyOf, focusSelectorOf: focusSelectorOf, historyRemember: historyRemember, historyEarlier: historyEarlier, announcementFor: announcementFor,
        linkifyHtml: linkifyHtml, secretPillText: secretPillText, secretHeadline: secretHeadline,
        waitsForPerson: waitsForPerson, orderForTray: orderForTray, orderWhileOpen: orderWhileOpen,
        capRows: capRows, FOLD_CAP: FOLD_CAP
    };

    if (!customElements.get('aicli-activity-tray')) {
        customElements.define('aicli-activity-tray', AicliActivityTray);
    }

    // Self-mount: pages only need the <script> include.
    function mount() {
        if (!document.querySelector('aicli-activity-tray')) {
            document.body.appendChild(document.createElement('aicli-activity-tray'));
        }
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', mount);
    } else {
        mount();
    }
})();
