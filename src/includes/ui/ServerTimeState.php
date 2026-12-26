<?php
/**
 * <module_context>
 * Description: Gives each page the zone of the setting "Time zone for agents" (window.aicli_timezone), and gives the plain scripts of the
 *   Settings page aicliServerTime(): a time in that zone, with the time of the device behind it when the two differ.
 *   The React code has the same rule in ui-build/src/lib/serverTime.ts. Spec docs/specs/AGENT_TIMEZONE.md, "Times on the page" (#1510).
 * Dependencies: TimezoneService.
 * Constraints: Atomic UI fragment (< 50 lines). No jQuery.
 * </module_context>
 */
?>
<script>
window.aicli_timezone = <?= json_encode(\AICliAgents\Services\TimezoneService::effective(), JSON_HEX_TAG | JSON_HEX_AMP) ?>;
window.aicliServerTime = function (value, options) {
    var d = value instanceof Date ? value : new Date(value);
    if (!isFinite(d.getTime())) return '';
    var o = {}, k, src = options || { dateStyle: 'medium', timeStyle: 'short' };
    for (k in src) o[k] = src[k];
    var device = d.toLocaleString([], o);
    var wall = { year: 'numeric', month: 'numeric', day: 'numeric', hour: 'numeric', minute: 'numeric' };
    var here = d.toLocaleString('en-AU', wall), there, server, zone = '';
    try {
        wall.timeZone = o.timeZone = window.aicli_timezone;
        there = d.toLocaleString('en-AU', wall);
        server = d.toLocaleString([], o);
        zone = (/[A-Z]{2,5}$/.exec(d.toLocaleString('en-AU', { timeZone: window.aicli_timezone, timeZoneName: 'short' })) || [''])[0];
    } catch (e) { return device; }
    if (here === there || !(o.timeStyle || o.hour)) return server;
    var sameDay = here.split(',')[0] === there.split(',')[0];
    return server + (zone ? ' ' + zone : '') + ' (' + d.toLocaleString([], sameDay
        ? { hour: '2-digit', minute: '2-digit' } : { weekday: 'short', hour: '2-digit', minute: '2-digit' }) + ' your time)';
};
</script>
