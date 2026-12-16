<?php
/**
 * <module_context>
 * Description: JS for the header health status chip (R-09, Feature #1372) — polls
 *   aicliAjax('health_status') on Manager page load + every 60s (matches the server
 *   cache TTL), plus one debounced read when the page's event stream (re)connects,
 *   breaks, or carries a storage change (EVENT_STREAM_MULTIPLEX.md R6), maps overall ok|warn|fail to green/amber/red, tooltip lists non-ok
 *   checks, click opens the Debug Console tab.
 * Phase 8: the same non-ok lines also fill #aicli-health-detail in the (i) panel (help/health.php).
 * Dependencies: CommonLogging.php (aicliAjax), ManagerLayout.php (#aicli-health-chip),
 *   ManagerScripts.php (switchMainTab).
 * Constraints: Atomic UI fragment (< 80 lines). Read-only — never mutates state.
 * </module_context>
 */
?>
<script>
var AICLI_HEALTH_COLORS = { ok: '#4caf50', warn: '#ffa726', fail: '#ef5350' };

function aicliHealthChipClick() {
    var btn = document.getElementById('aicli-tab-btn-debug');
    if (btn && typeof switchMainTab === 'function') switchMainTab('debug', btn);
}

function aicliHealthApply(r) {
    var dot = document.getElementById('aicli-health-dot');
    var chip = document.getElementById('aicli-health-chip');
    var label = document.getElementById('aicli-health-label');
    if (!dot || !chip) return;
    var overall = (r && r.overall) ? r.overall : 'unknown';
    dot.style.background = AICLI_HEALTH_COLORS[overall] || '#888';
    if (label) label.textContent = 'Health: ' + overall;
    var lines = [];
    var cards = r && Array.isArray(r.cards) ? r.cards : [];
    cards.forEach(function (card) {
        if (!card || typeof card.title !== 'string' || typeof card.text !== 'string') return;
        lines.push({ title: card.title, text: card.text });
    });
    // The (i) panel and its tooltip use the same titles and text as the Activity cards.
    var detail = document.getElementById('aicli-health-detail');
    if (detail) {
        detail.textContent = '';
        if (!lines.length) {
            detail.textContent = overall === 'unknown' ? 'The health state is not known yet.' : (overall === 'ok' ? 'All checks are OK.' : 'The health report is updating.');
        } else {
            var ul = document.createElement('ul');
            lines.forEach(function (card) { var li = document.createElement('li'); li.textContent = card.title + ' — ' + card.text; ul.appendChild(li); });
            detail.appendChild(ul);
        }
    }
    chip.title = 'Plugin health: ' + overall
        + (lines.length ? '\n' + lines.map(function (card) { return card.title + ' — ' + card.text; }).join('\n') : '\nAll checks OK')
        + '\nClick to open the Debug Console.';
}

function aicliHealthRefresh() {
    aicliAjax('health_status', {}, aicliHealthApply);
}

$(function () {
    aicliHealthRefresh();
    // The 60s read is the reconcile (it matches the server cache TTL).
    setInterval(aicliHealthRefresh, 60000);
    // EVENT_STREAM_MULTIPLEX.md R6: the chip also consumes the page's one stream.
    // A (re)connect, a broken stream, or a storage change are the moments health
    // most likely moved — one debounced, cached read; never a forced re-check.
    var healthHintTimer = null;
    function aicliHealthHint() {
        if (healthHintTimer) clearTimeout(healthHintTimer);
        healthHintTimer = setTimeout(aicliHealthRefresh, 5000);
    }
    window.addEventListener('aicli-reconcile', aicliHealthHint);
    window.addEventListener('aicli-event-status', aicliHealthHint);
    window.addEventListener('aicli-event', function (e) {
        if (e && e.detail && e.detail.channel === 'storage_status') aicliHealthHint();
    });
});
</script>
