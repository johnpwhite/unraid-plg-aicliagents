<?php
/**
 * <module_context>
 * Description: On every page of the plugin. After a login on a device that has "Stay logged in on this device" on, it asks the server
 *   one time for a new end date (docs/specs/STAY_LOGGED_IN.md, #1506).
 * Dependencies: none.
 * Constraints: Plain JavaScript, no jQuery. It shows nothing and never tries again.
 * </module_context>
 */
?>
<script>
(function () {
    'use strict';
    var KEY = 'aicli_stay_login', RULE = 'aicli_stay_login_rule', URL_ = '/plugins/unraid-aicliagents/AICliAjax.php';
    try { if (localStorage.getItem(KEY) !== '1') return; } catch (e) { return; }
    function start() {
        var token = window.csrf_token || (typeof csrf_token !== 'undefined' ? csrf_token : '');
        fetch(URL_ + '?action=stay_login_state&csrf_token=' + encodeURIComponent(token), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (state) {
                if (!state || state.status !== 'ok') return;
                if (Number(state.days) === 0) { localStorage.removeItem(KEY); return; }
                if (state.supported === false || !state.thisDevice) return;
                // A device that had the switch on before the cookie rule changed asks one time for the new cookie. The end stays the same.
                if (state.thisDevice.on && localStorage.getItem(RULE) === 'lax') return;
                return fetch(URL_, {
                    method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-TOKEN': token },
                    body: new URLSearchParams({ action: 'stay_login_on', renew: '1', csrf_token: token })
                }).then(function (r) { return r.json(); }).then(function (reply) { if (reply && reply.status === 'ok') localStorage.setItem(RULE, 'lax'); });
            })
            .catch(function () { /* the next page load tries again */ });
    }
    // The token of the page is set by a later script, so wait for the page.
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
</script>
