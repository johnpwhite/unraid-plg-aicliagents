/**
 * <module_context>
 * Description: The "Search settings" field of the Configuration tab (UX_POLISH_2026_11.md finding 13).
 *   It filters the setting rows of every card as the person types. A row matches when every word that was typed
 *   is part of its label or its help text. A card with no matching row is hidden. A card or an Advanced part that
 *   holds a match is opened for the time of the search, and closed again when the field is cleared.
 * Dependencies: none (vanilla JS). The markup is in src/includes/ui/ManagerConfigTab.php (the field
 *   #aicli-settings-search and the line #aicli-settings-search-count) and the rows are <dt>/<dd> pairs in
 *   .aicli-card (src/includes/ui/SettingsCard.php).
 * Constraints: no server call. It changes no setting and saves nothing.
 * </module_context>
 */
(function () {
    'use strict';

    var HIDE = 'aicli-search-hide';

    /** True when every word of the query is part of the text. Case does not matter. An empty query matches. */
    function matches(text, query) {
        var words = String(query || '').toLowerCase().split(/\s+/).filter(Boolean);
        if (words.length === 0) return true;
        var hay = String(text || '').toLowerCase();
        for (var i = 0; i < words.length; i++) { if (hay.indexOf(words[i]) < 0) return false; }
        return true;
    }

    /** The rows of a card: each <dt> with the <dd> elements that follow it up to the next <dt>. */
    function rowsOf(card) {
        var rows = [];
        var dts = card.querySelectorAll('dl > dt');
        for (var i = 0; i < dts.length; i++) {
            var dt = dts[i];
            var parts = [dt];
            var text = dt.textContent || '';
            var n = dt.nextElementSibling;
            while (n && n.tagName !== 'DT') {
                parts.push(n);
                text += ' ' + (n.textContent || '');
                n = n.nextElementSibling;
            }
            // The label of a control that has no visible text (a select, an input) is in its aria-label.
            for (var j = 0; j < parts.length; j++) {
                var el = parts[j].querySelectorAll ? parts[j].querySelectorAll('[aria-label]') : [];
                for (var k = 0; k < el.length; k++) text += ' ' + el[k].getAttribute('aria-label');
            }
            rows.push({ parts: parts, text: text });
        }
        return rows;
    }

    function setHidden(el, hide) {
        if (hide) el.classList.add(HIDE); else el.classList.remove(HIDE);
    }

    var opened = { cards: [], details: [] };

    function openForSearch(card, rowEl) {
        var det = rowEl.closest ? rowEl.closest('details') : null;
        if (det && !det.open) { det.open = true; opened.details.push(det); }
        var toggle = card.querySelector('[data-aicli-card-toggle]');
        if (toggle && toggle.getAttribute('aria-expanded') === 'false') {
            toggle.click();
            opened.cards.push(toggle);
        }
    }

    function restoreOpened() {
        opened.details.forEach(function (d) { d.open = false; });
        opened.cards.forEach(function (t) { if (t.getAttribute('aria-expanded') === 'true') t.click(); });
        opened = { cards: [], details: [] };
    }

    /**
     * Apply a query to a root element. Returns the number of matching rows (every row when the query is empty).
     * An empty query shows everything again and closes what the search opened.
     */
    function apply(root, query) {
        var cards = root.querySelectorAll('.aicli-card');
        var q = String(query || '').trim();
        var total = 0;
        if (q === '') {
            for (var a = 0; a < cards.length; a++) {
                setHidden(cards[a], false);
                var rs = rowsOf(cards[a]);
                for (var b = 0; b < rs.length; b++) {
                    for (var c = 0; c < rs[b].parts.length; c++) setHidden(rs[b].parts[c], false);
                    total++;
                }
            }
            restoreOpened();
            return total;
        }
        for (var i = 0; i < cards.length; i++) {
            var card = cards[i];
            var titleEl = card.querySelector('.aicli-card-title');
            var titleHit = !!titleEl && matches(titleEl.textContent, q);
            var rows = rowsOf(card);
            var any = false;
            for (var r = 0; r < rows.length; r++) {
                var hit = matches(rows[r].text, q) || titleHit;
                for (var p = 0; p < rows[r].parts.length; p++) setHidden(rows[r].parts[p], !hit);
                if (hit) { any = true; total++; if (!titleHit) openForSearch(card, rows[r].parts[0]); }
            }
            // A card with no rows of its own (a custom card) stays only when its title matches.
            var show = rows.length === 0 ? titleHit : (any || titleHit);
            setHidden(card, !show);
            if (titleHit && rows.length > 0) {
                var toggle = card.querySelector('[data-aicli-card-toggle]');
                if (toggle && toggle.getAttribute('aria-expanded') === 'false') { toggle.click(); opened.cards.push(toggle); }
            }
        }
        return total;
    }

    function init() {
        var input = document.getElementById('aicli-settings-search');
        var root = document.getElementById('tab-config');
        if (!input || !root) return;
        var count = document.getElementById('aicli-settings-search-count');
        function run() {
            var n = apply(root, input.value);
            if (!count) return;
            if (input.value.trim() === '') count.textContent = '';
            else count.textContent = n === 0 ? 'No setting matches.' : (n + (n === 1 ? ' setting matches.' : ' settings match.'));
        }
        input.addEventListener('input', run);
        input.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && input.value !== '') { e.preventDefault(); input.value = ''; run(); }
        });
    }

    window.aicliSettingsSearch = { matches: matches, rowsOf: rowsOf, apply: apply, init: init };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
