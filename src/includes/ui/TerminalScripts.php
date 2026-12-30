<?php
/**
 * <module_context>
 * Description: Core JavaScript logic for AICliAgents Terminal (resizing, logging, workspaces).
 * Dependencies: jQuery, TerminalGlobalState, TerminalUploadScripts.
 * Constraints: Atomic UI fragment (small; resizing + logging only).
 * </module_context>
 */
?>
<script>
(function() {
    // This script owns the terminal root's height (touch lock, keyboard pin).
    // TerminalGlobalState's older sizeRoot() stands down when it sees this.
    window.aicliRootSizeOwner = 'TerminalScripts';
    window.aicli_log_to_server = function(message, level = 2) {
        // Unraid's web server checks csrf_token in the POST BODY; a token in
        // the URL alone is rejected with no error, and the line is lost
        // (2026-09-23: every touch/keyboard diagnostic from a phone was lost).
        fetch('/plugins/unraid-aicliagents/AICliAjax.php?action=log', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-TOKEN': window.csrf_token || '' },
            body: new URLSearchParams({ message: message, level: level, csrf_token: window.csrf_token || '' })
        }).catch(function() { /* diagnostics only */ });
    };

    function suppressScroll() {
        const targets = 'html, body, #displaybox, #sb-body, #sb-container, #main-content, .main-section';
        // overscroll-behavior: the page itself must never pull to refresh
        // or rubber-band around the terminal (#263).
        $(targets).css({ 'overflow': 'hidden', 'overflow-y': 'hidden', 'overscroll-behavior': 'none', 'scrollbar-gutter': 'none', 'width': '100%', 'max-width': '100%', 'margin': '0', 'padding': '0' });
        document.documentElement.style.setProperty('overflow', 'hidden', 'important');
        document.body.style.setProperty('overflow', 'hidden', 'important');
    }

    // iOS moves the page up to show a field above the keyboard, and leaves it there when the keyboard closes (#1518). The page is
    // locked, so a person cannot pull it back, and the Unraid menu stays out of view. The page behind therefore goes back to the top.
    // iOS can move it a moment later, so there is a second look. While the keyboard is open the page stays where iOS put it.
    function pageToTop() {
        if (keyboardOpen) return;
        if (window.scrollY) window.scrollTo(0, 0);
        if (document.body.scrollTop) document.body.scrollTop = 0;
    }
    function pageToTopTwice() {
        pageToTop();
        setTimeout(pageToTop, 350);
    }

    let resizeTimer;
    let rootSized = false;
    let measuredWidth = 0;
    let lockedHeight = 0;
    let keyboardOpen = false;
    // Full screen (docs/specs/WEB_CHAT_CALM_LAYOUT.md) is the second reason to pin the root.
    // The pin ends when both reasons (keyboard, fullscreen) are off.
    let fullScreenOn = false;
    let fullGeometry = '';
    // A keyboard covers far more than the browser toolbar ever moves.
    const KEYBOARD_MIN_PX = 150;
    const touchViewport = ('ontouchstart' in window) || ((navigator.maxTouchPoints || 0) > 0);

    // iOS Chrome/WebKit emits resize events while its address bar is being
    // pulled down or hidden. Recomputing the host height for those transient
    // visual changes makes the terminal chase the footer and resize under a
    // two-finger page gesture. On touch devices the first settled layout is
    // therefore the terminal's fixed page size; a changed width or an explicit
    // orientation change is a real layout change and may remeasure it.
    function resizeRoot(force) {
        if (rootSized && touchViewport && !force && Math.abs(window.innerWidth - measuredWidth) <= 2) return;
        if (resizeTimer) cancelAnimationFrame(resizeTimer);
        resizeTimer = requestAnimationFrame(function() {
            const el = document.getElementById('aicliagents-root');
            if (!el) return;
            // Measure from the root's normal place, not from a keyboard pin.
            // In full screen the pin comes back at once (below): only a keyboard-only pin counts as a change here.
            const wasPinned = !!savedInline && !fullScreenOn;
            if (savedInline) unpin(el);
            pageToTop();
            const available = window.innerHeight - el.getBoundingClientRect().top - 24;
            const height = Math.max(400, Math.floor(available));
            // Tell the page only about a real change (#736): a resize event that changes
            // nothing must not send another one, or two listeners answer each other at
            // every frame.
            const changed = !rootSized || wasPinned || height !== lockedHeight || window.innerWidth !== measuredWidth;
            lockedHeight = height;
            keyboardOpen = false;
            // #1587: the root is out of its pin now. With the keyboard still open, the next look must pin it again, also at the same size.
            pinnedGeometry = '';
            endGuess(null);
            el.style.height = lockedHeight + 'px';
            rootSized = true;
            measuredWidth = window.innerWidth;
            suppressScroll();
            // The measure unpinned the root. Full screen pins it again; one resize goes out for a real change only (#736).
            let fullChanged = false;
            if (fullScreenOn) fullChanged = applyFullPin(el);
            if (changed || fullChanged) notifyResize();
        });
    }

    // True while notifyResize() sends its own resize event (#736).
    let notifying = false;
    function notifyResize() {
        notifying = true;
        try { window.dispatchEvent(new Event('resize')); } finally { notifying = false; }
        document.querySelectorAll('iframe').forEach(function(f) { try { f.contentWindow.dispatchEvent(new Event('resize')); } catch(e) {} });
    }

    // Phone keyboard (#263, redesign 2026-09-23): iOS keeps innerHeight when
    // the on-screen keyboard opens and shrinks only the visual viewport, so
    // the prompt and the touch key row end up under the keyboard. While the
    // keyboard is up, pin the terminal root to the visual viewport (fixed,
    // top = visualViewport.offsetTop, height = visualViewport.height): the
    // terminal then fills exactly the area above the keyboard, and the
    // Unraid header is covered. When the keyboard closes, the root returns
    // to its normal place and locked height. Toolbar movement changes the
    // visual viewport by far less than KEYBOARD_MIN_PX and is still ignored.
    // (First version, which only shrank the root in place, left the prompt
    // under the keyboard on a real iPhone.)
    // Every pinned property is set with !important: TerminalStyles.php gives
    // #aicliagents-root `position: relative !important` and a 400 px
    // min-height, which beat plain inline styles (the pin silently never
    // applied on a real iPhone, 2026-09-23).
    const PINNED_PROPS = ['position', 'top', 'left', 'right', 'width', 'height', 'min-height', 'z-index', 'margin', 'background', 'box-shadow'];
    let savedInline = null;
    // #1589: enough lines for a person who turns the phone some times while testing.
    let kbLogCount = 0;
    function logKeyboard(what, vv, el) {
        if (kbLogCount >= 60 || typeof window.aicli_log_to_server !== 'function') return;
        kbLogCount += 1;
        const r = el.getBoundingClientRect();
        window.aicli_log_to_server('[touch keyboard] ' + what + ' inner=' + window.innerHeight + ' vv=' + Math.round(vv.height) + ' base=' + Math.round(vvBaseline)
            + ' vvTop=' + Math.round(vv.offsetTop) + ' scrollY=' + Math.round(window.scrollY) + ' rootTop=' + Math.round(r.top)
            + ' rootH=' + Math.round(r.height), 2);
    }
    // The mark and the room for Unraid's side menu go together (#1475): when the mark changes, aicli-content-box.js measures again at once.
    // The keyboard pin alone never sets the mark, so it keeps the room for the menu.
    function markFullScreen(el, on) {
        const was = el.getAttribute('data-aicli-fullscreen') === '1';
        if (on) el.setAttribute('data-aicli-fullscreen', '1'); else el.removeAttribute('data-aicli-fullscreen');
        if (was !== on && window.aicliContentBox && typeof window.aicliContentBox.measure === 'function') window.aicliContentBox.measure();
    }
    // #1587: started from the Home Screen, the page fills the whole screen of an iPhone. The round corners and the bar at the bottom then
    // cover the last line. The root ends a little higher, and its shadow fills the strip below. With the keyboard open there is no strip.
    function bottomSpace() {
        if (keyboardOpen || guess || !touchViewport || window.navigator.standalone !== true) return 0;
        const s = window.screen || {};
        const long = Math.max(s.width || 0, s.height || 0), short = Math.min(s.width || 0, s.height || 0);
        // A phone with a Home button has a shorter screen and no bar. A tablet has more room and flat corners.
        if (!short || short >= 600 || long / short < 1.9) return 0;
        const choice = String((window.AICLI_FEATURES || {}).phone_bottom_space || 'standard');
        if (choice === 'none') return 0;
        const turned = window.innerWidth > short + 2;
        return choice === 'small' ? (turned ? 10 : 16) : (turned ? 21 : 34);
    }
    // The strip has the colour of what stands above it: the keys of a dark terminal, or the message box of a light chat (#1587).
    function stripColor(el) {
        let at = null;
        try { at = document.elementFromPoint(Math.round(window.innerWidth / 2), Math.round(el.getBoundingClientRect().bottom) - 2); } catch (e) { at = null; }
        for (; at && el.contains(at); at = at.parentElement) {
            if (at.tagName === 'IFRAME') break;
            const color = window.getComputedStyle(at).backgroundColor;
            if (color && color !== 'transparent' && !/^rgba\(.*,\s*0(\.\d+)?\)$/.test(color)) return color;
        }
        return at && at.tagName === 'IFRAME' ? '#000' : 'var(--background-color, #000)';
    }
    // The person changes between the terminal and the chat: the strip follows.
    function refreshStrip(el) {
        if (!fullScreenOn || !savedInline) return;
        const space = bottomSpace();
        const want = space ? '0 ' + space + 'px 0 0 ' + stripColor(el) : 'none';
        if (want !== lastStrip) { lastStrip = want; el.style.setProperty('box-shadow', want, 'important'); }
    }
    let lastStrip = '';
    function pinToVisualViewport(el, vv) {
        if (!savedInline) {
            savedInline = {};
            PINNED_PROPS.forEach(function(p) {
                savedInline[p] = [el.style.getPropertyValue(p), el.style.getPropertyPriority(p)];
            });
        }
        el.style.setProperty('position', 'fixed', 'important');
        el.style.setProperty('top', Math.round(vv.offsetTop) + 'px', 'important');
        // SIDEBAR_THEME_LAYOUT.md: stay right of Unraid's fixed side menu
        // (0px on the top-menu themes).
        // Full screen covers the side menu too: left and right are 0.
        el.style.setProperty('left', fullScreenOn ? '0px' : 'var(--aicli-content-left, 0px)', 'important');
        el.style.setProperty('right', fullScreenOn ? '0px' : 'var(--aicli-content-right, 0px)', 'important');
        el.style.setProperty('width', 'auto', 'important');
        const space = fullScreenOn ? bottomSpace() : 0;
        lastStrip = '';
        el.style.setProperty('height', Math.round(vv.height - space) + 'px', 'important');
        el.style.setProperty('box-shadow', space ? '0 ' + space + 'px 0 0 ' + stripColor(el) : 'none', 'important');
        el.style.setProperty('min-height', '0', 'important');
        el.style.setProperty('z-index', '10001', 'important');
        el.style.setProperty('margin', '0', 'important');
        el.style.setProperty('background', fullScreenOn ? 'var(--background-color, #000)' : '#000', 'important');
        // TerminalStyles.php takes the frame (padding, round corners, shadow) away while this mark is set.
        markFullScreen(el, fullScreenOn);
        syncTrayLayer();
    }
    // The full screen pin follows the visible screen (the window when there is no visual viewport).
    // It returns true when the size changed since the last call: the caller sends one resize and no more (#736).
    function applyFullPin(el) {
        const vv = window.visualViewport || { offsetTop: 0, height: window.innerHeight };
        const geometry = Math.round(vv.offsetTop) + ':' + Math.round(vv.height) + ':' + Math.round(window.innerWidth);
        pinToVisualViewport(el, vv);
        const changed = geometry !== fullGeometry;
        fullGeometry = geometry;
        return changed;
    }
    function unpin(el) {
        if (!savedInline) return;
        PINNED_PROPS.forEach(function(p) {
            el.style.removeProperty(p);
            if (savedInline[p][0]) el.style.setProperty(p, savedInline[p][0], savedInline[p][1]);
        });
        savedInline = null;
        el.style.height = lockedHeight + 'px';
        markFullScreen(el, false);
        syncTrayLayer();
    }
    // The pinned root is its own stacking layer (z-index 10001), so the closed Activity pill (10003) lies over a drawer, the Notebook
    // or the temporary terminal inside it. While one of them is open in a pinned root, the pill goes under the root (the tray reads
    // the attribute). An open pill (the panel) keeps its own higher layer.
    let trayTimer = 0;
    function syncTrayLayer() {
        if (trayTimer) return;
        trayTimer = setTimeout(function() {
            trayTimer = 0;
            const el = document.getElementById('aicliagents-root');
            const tray = document.querySelector('aicli-activity-tray');
            if (!el || !tray) return;
            const under = !!savedInline && !!el.querySelector('[data-drawer="true"][data-open="1"], [data-testid="notebook-drawer"][data-open="1"], [data-testid="terminal-overlay"]');
            if (under) tray.setAttribute('data-under-root', '1'); else tray.removeAttribute('data-under-root');
        }, 0);
    }
    function watchOverlays() {
        const el = document.getElementById('aicliagents-root');
        if (!el || typeof MutationObserver === 'undefined') return;
        new MutationObserver(syncTrayLayer).observe(el, { subtree: true, childList: true, attributes: true, attributeFilter: ['data-open'] });
    }
    // The browser toolbar moves: the pin follows at once, and one resize goes out after the change has stopped (#736).
    let fullResizeTimer = 0;
    function followFullPin(el, vv) {
        const geometry = Math.round(vv.offsetTop) + ':' + Math.round(vv.height) + ':' + Math.round(window.innerWidth);
        if (geometry === fullGeometry) return;
        guess = 0;
        fullGeometry = geometry;
        pinToVisualViewport(el, vv);
        if (fullResizeTimer) clearTimeout(fullResizeTimer);
        fullResizeTimer = setTimeout(function() { fullResizeTimer = 0; if (fullScreenOn) notifyResize(); }, 150);
    }
    // Keyboard detection compares the visual viewport with the TALLEST visual
    // viewport seen at this width, not with innerHeight: Chrome on iOS can
    // shrink innerHeight together with the visual viewport when the keyboard
    // opens, and then an innerHeight comparison never sees a keyboard (a real
    // iPhone, 2026-09-23). The baseline resets when the width changes.
    let vvBaseline = 0;
    let vvBaselineWidth = 0;
    let vvBaselineSeen = false;
    let pinnedGeometry = '';
    // #1587: the phone was turned while it shows the keyboard. Then the first height at the new width is already the small one, and it must
    // not become the measure for "no keyboard". A height far under the screen, with a field in use, means that the keyboard is open.
    function baselineAfterTurn(vv) {
        const s = window.screen || {};
        const long = Math.max(s.width || 0, s.height || 0), short = Math.min(s.width || 0, s.height || 0);
        const tall = vv.width > short + 2 ? short : long;
        const seen = Math.max(vv.height, keyboardOpen ? 0 : window.innerHeight);
        return tall > 0 && vv.height < tall * 0.72 && fieldInUse() ? tall : seen;
    }
    function fieldInUse() {
        const a = document.activeElement;
        return !!a && (a.tagName === 'IFRAME' ? frameFieldInUse(a) !== false : isTextField(a));
    }
    // The terminal is a page inside the page. true/false: its field has the focus or not. null: the frame cannot be read.
    function frameFieldInUse(frame) {
        try { return isTextField(frame.contentDocument.activeElement); } catch (e) { return null; }
    }
    function terminalFieldInUse() {
        const a = document.activeElement;
        return !!a && a.tagName === 'IFRAME' && frameFieldInUse(a) === true;
    }
    function isTextField(a) {
        return !!a && (a.tagName === 'TEXTAREA' || a.isContentEditable === true
            || (a.tagName === 'INPUT' && !/^(button|checkbox|radio|range|submit|reset|file|color|image|hidden)$/i.test(a.type || 'text')));
    }
    // #1589: a page from the Home Screen of an iPhone gets wrong sizes for the keyboard once the phone was turned (its own log, 31 Dec 2026):
    //  - only the small bar with the check mark is reported (68 points), and not the keys;
    //  - only the keys are reported, and not the bar;
    //  - nothing is reported.
    // The field in use is then behind the keyboard. The page knows how high a keyboard is in this direction, so it uses that size when a
    // field has the focus and the browser reports less for longer than a moment. For "nothing is reported" there must be a tap that put the
    // cursor in a field, and the phone was turned before. The room goes away when the field loses the focus, when the browser reports a
    // new size, or when a finger touches the place where the keyboard should be.
    const FOCUS_LOOK_MS = 700;
    const BAR_MIN_PX = 36;
    const SIZES_KEY = 'aicli_keyboard_sizes';
    let keyboardSizes = {};
    try { keyboardSizes = JSON.parse(localStorage.getItem(SIZES_KEY) || '{}') || {}; } catch (e) { keyboardSizes = {}; }
    let turned = false;
    let guess = 0;
    let guessByReport = false;
    let noKeyboard = false;
    let focusTimer = 0;
    let stableGeometry = '';
    let stableTicks = 0;
    function remember(key, value) {
        if (keyboardSizes[key] === value) return;
        keyboardSizes[key] = value;
        try { localStorage.setItem(SIZES_KEY, JSON.stringify(keyboardSizes)); } catch (e) { /* the next look learns it again */ }
    }
    function onIphoneApp() {
        const s = window.screen || {};
        const short = Math.min(s.width || 0, s.height || 0);
        return window.navigator.standalone === true && short > 0 && short < 600 && /iPhone/.test(navigator.userAgent || '');
    }
    // The height with no keyboard in this direction. Straight after a turn the browser can report a smaller one, so the largest is kept.
    function fullHeight(vv) {
        const kept = onIphoneApp() ? Number(keyboardSizes['full:' + Math.round(vv.width)]) || 0 : 0;
        return kept ? Math.max(kept, window.innerHeight, vv.height) : Math.max(vvBaseline, window.innerHeight, vv.height);
    }
    // The message box of the chat gets a line with suggestions above the keys. The terminal does not.
    function sizeKey(vv) { return (terminalFieldInUse() ? 'terminal:' : 'field:') + Math.round(vv.width); }
    function usualSize(vv) {
        const s = window.screen;
        const long = Math.max(s.width, s.height), short = Math.min(s.width, s.height);
        const terminal = terminalFieldInUse();
        return Math.round(vv.width > short + 2 ? short * (terminal ? 0.565 : 0.63) : long * (terminal ? 0.406 : 0.435));
    }
    function keyboardSize(vv) {
        if (!onIphoneApp()) return 0;
        return Number(keyboardSizes[sizeKey(vv)]) || usualSize(vv);
    }
    // The wrong reports are 68 points too small. Between two correct sizes there are at most about 30 points (the line with suggestions).
    const TOO_SMALL_PX = 50;
    function learnKeyboardSize(vv) {
        if (!onIphoneApp()) return;
        const size = Math.round(fullHeight(vv) - vv.height), usual = usualSize(vv);
        if (size >= usual - TOO_SMALL_PX && size <= usual * 1.15) remember(sizeKey(vv), size);
    }
    function endGuess(el) {
        if (!guess) return;
        guess = 0;
        if (!el) return;
        if (keyboardOpen) { pinToVisualViewport(el, window.visualViewport); }
        else if (fullScreenOn) { fullGeometry = ''; applyFullPin(el); }
        else { unpin(el); pageToTopTwice(); }
        notifyResize();
    }
    function makeRoom(why, vv, el, byReport) {
        const size = keyboardSize(vv);
        const height = fullHeight(vv) - size;
        logKeyboard(why + ' turned=' + (turned ? 1 : 0) + ' size=' + size + ' full=' + Math.round(fullHeight(vv)), vv, el);
        if (!size || height < 120) return;
        guess = size;
        guessByReport = byReport;
        pinToVisualViewport(el, { offsetTop: vv.offsetTop, height: height });
        notifyResize();
    }
    function lookSoon(stillInUse) {
        if (focusTimer) clearTimeout(focusTimer);
        focusTimer = setTimeout(function() {
            focusTimer = 0;
            const vv = window.visualViewport;
            const el = document.getElementById('aicliagents-root');
            if (!vv || !el || !turned || keyboardOpen || guess || !stillInUse(el)) return;
            makeRoom('focus without keyboard', vv, el, false);
        }, FOCUS_LOOK_MS);
    }
    function onFocusIn(e) {
        const field = e.target;
        if (!isTextField(field)) { watchFrames(); return; }
        lookSoon(function(el) { return el.contains(field) && document.activeElement === field; });
    }
    function onFocusOut() {
        if (!guess) return;
        setTimeout(function() { if (guess && !isTextField(document.activeElement) && !terminalFieldInUse()) endGuess(document.getElementById('aicliagents-root')); }, 100);
    }
    // A tap in the terminal sends no focus event to this page. A scroll is not a tap: it opens no keyboard.
    const watchedFrames = typeof WeakSet === 'undefined' ? null : new WeakSet();
    function watchFrames() {
        if (!watchedFrames) return;
        document.querySelectorAll('#aicliagents-root iframe').forEach(function(frame) {
            let doc = null;
            try { doc = frame.contentDocument; } catch (e) { doc = null; }
            if (!doc || watchedFrames.has(doc)) return;
            watchedFrames.add(doc);
            let from = null;
            const quiet = { passive: true, capture: true };
            doc.addEventListener('touchstart', function(e) {
                const one = e.touches && e.touches.length === 1 ? e.touches[0] : null;
                from = one ? { x: one.clientX, y: one.clientY } : null;
            }, quiet);
            doc.addEventListener('touchmove', function(e) {
                const one = e.touches && e.touches[0];
                if (from && one && Math.abs(one.clientX - from.x) + Math.abs(one.clientY - from.y) > 10) from = null;
            }, quiet);
            doc.addEventListener('touchend', function() { if (from) lookSoon(terminalFieldInUse); from = null; }, quiet);
            doc.addEventListener('focusout', onFocusOut);
        });
    }
    // A real keyboard takes every touch on its place. A touch that the page gets there means: there is no keyboard.
    function onTouchStart(e) {
        const el = document.getElementById('aicliagents-root');
        const touch = e.touches && e.touches[0];
        if (!guess || !el || !touch || touch.clientY <= el.getBoundingClientRect().bottom + 4) return;
        noKeyboard = true;
        turned = false;
        endGuess(el);
    }
    // A few times a second (see below): what stands still long enough to be true.
    function onTick() {
        onVisualViewportResize();
        const vv = window.visualViewport;
        const el = document.getElementById('aicliagents-root');
        if (!vv || !el || !rootSized || vv.height < 60) return;
        watchFrames();
        refreshStrip(el);
        const geometry = Math.round(vv.width) + ':' + Math.round(vv.height) + ':' + window.innerHeight;
        stableTicks = geometry === stableGeometry ? stableTicks + 1 : 0;
        stableGeometry = geometry;
        const inUse = fieldInUse();
        if (!inUse) noKeyboard = false;
        const reported = fullHeight(vv) - vv.height;
        if (guess) {
            if (!inUse || (guessByReport && reported < BAR_MIN_PX)) endGuess(el);
            return;
        }
        if (stableTicks < 2 || !onIphoneApp() || (vv.scale && Math.abs(vv.scale - 1) > 0.01)) return;
        if (!inUse) { if (!keyboardOpen) remember('full:' + Math.round(vv.width), Math.round(vv.height)); return; }
        learnKeyboardSize(vv);
        if (!noKeyboard && reported >= BAR_MIN_PX && reported < keyboardSize(vv) - TOO_SMALL_PX) makeRoom('size too small', vv, el, true);
    }
    function onVisualViewportResize() {
        const vv = window.visualViewport;
        // For a moment, for example when another app comes to the front, the height is 0. That is no size.
        if (!vv || !touchViewport || !rootSized || vv.height < 60) return;
        const el = document.getElementById('aicliagents-root');
        if (!el) return;
        if (Math.abs(vv.width - vvBaselineWidth) > 2) {
            vvBaselineWidth = vv.width;
            vvBaseline = baselineAfterTurn(vv);
            if (vvBaselineSeen) turned = true;
            vvBaselineSeen = true;
            logKeyboard('baseline', vv, el);
        }
        if (!keyboardOpen) vvBaseline = Math.max(vvBaseline, vv.height);
        if (vvBaseline - vv.height >= KEYBOARD_MIN_PX) {
            const wasOpen = keyboardOpen;
            keyboardOpen = true;
            const geometry = Math.round(vv.offsetTop) + ':' + Math.round(vv.height);
            if (geometry === pinnedGeometry) return;
            // The browser reports a new size: no guess any more.
            guess = 0;
            pinnedGeometry = geometry;
            pinToVisualViewport(el, vv);
            fullGeometry = '';
            if (!wasOpen) logKeyboard('open', vv, el);
            notifyResize();
        } else if (keyboardOpen) {
            pinnedGeometry = '';
            keyboardOpen = false;
            // Full screen keeps the pin: only the keyboard reason ends here.
            if (fullScreenOn) { applyFullPin(el); } else { unpin(el); }
            pageToTopTwice();
            logKeyboard('closed', vv, el);
            notifyResize();
        } else if (fullScreenOn) {
            // The browser toolbar moved: follow the visible screen. A pinch zoom changes the visual viewport too, and is not a new page size.
            if (vv.scale && Math.abs(vv.scale - 1) > 0.01) return;
            followFullPin(el, vv);
        }
    }

    // window.aicliFullScreen: the page asks here, and the React hook listens to the event.
    // The state is kept before the root exists; the first measure then pins it.
    function setFullScreen(on) {
        on = !!on;
        if (on === fullScreenOn) return;
        fullScreenOn = on;
        // The page behind must not scroll in full screen: set the lock again here, in case the page changed it.
        suppressScroll();
        const el = document.getElementById('aicliagents-root');
        if (el && rootSized) {
            if (on) {
                applyFullPin(el);
            } else {
                fullGeometry = '';
                if (keyboardOpen && window.visualViewport) { pinToVisualViewport(el, window.visualViewport); }
                else { unpin(el); pageToTopTwice(); }
            }
            notifyResize();
        }
        window.dispatchEvent(new CustomEvent('aicli-fullscreen-change', { detail: { on: fullScreenOn } }));
    }
    window.aicliFullScreen = {
        isOn: function() { return fullScreenOn; },
        set: setFullScreen
    };

    function onWindowResize() {
        // Our own notifyResize() event is not a new page size. Answering it sized the
        // root again and sent another event, at every frame (#736, "Page Unresponsive").
        if (notifying) return;
        // Desktop browsers should continue to follow ordinary window resizing.
        // On touch browsers only a width change is meaningful here; height-only
        // changes are browser-toolbar/keyboard movement, not a new page size.
        if (!touchViewport || !rootSized || Math.abs(window.innerWidth - measuredWidth) > 2) resizeRoot(false);
    }

    function onOrientationChange() {
        // orientationchange can arrive just before innerWidth/innerHeight settle.
        resizeRoot(true);
        setTimeout(function() { resizeRoot(true); }, 50);
    }

    $(function() {
        resizeRoot();
        watchOverlays();
        window.addEventListener('resize', onWindowResize);
        window.addEventListener('orientationchange', onOrientationChange);
        if (touchViewport) {
            document.addEventListener('focusin', onFocusIn);
            document.addEventListener('focusout', onFocusOut);
            document.addEventListener('touchstart', onTouchStart, { passive: true, capture: true });
        }
        if (window.visualViewport) {
            window.visualViewport.addEventListener('resize', onVisualViewportResize);
            // iOS moves the visual viewport (offsetTop) as well as resizing it.
            window.visualViewport.addEventListener('scroll', onVisualViewportResize);
            // Do not depend on the browser sending these events while focus
            // is inside the terminal iframe: also check a few times a second
            // on touch devices. The check is cheap and changes nothing when
            // the geometry is the same.
            if (touchViewport) setInterval(onTick, 300);
        }
        // A reload can put the old position of the page back after the first measure (#1518).
        [100, 500, 2000].forEach(function(ms) { setTimeout(function() { pageToTop(); resizeRoot(); }, ms); });
        suppressScroll();
    });
})();
</script>
