<?php
/**
 * <module_context>
 * Description: The help text of the Settings card "Notices and Activity tray" (docs/specs/NOTICE_TRAY_SETTINGS.md,
 *   issue #1311). One entry for the (i) button that ManagerNoticesCard.php prints. The value is the HTML of the help panel.
 * Dependencies: none. Read by aicli_help_panel() in ../SettingsCard.php (it loads every file in help/).
 * Constraints: Plain words (ASD-STE100). A sentence has at most 25 words. Keep one entry for each help id used in
 *   ManagerNoticesCard.php, and no other entry.
 * </module_context>
 */
return [
    'card-notices' => <<<'HTML'
<p>Choose which items reach you, and where. An Unraid notification is a pop-up and a bell entry on every Unraid page. The Activity tray is the list of lines on the plugin pages.</p>
<p>The card has three parts. The first sets when to send an Unraid notification. The second limits the approval requests that an agent can leave open. The third sets which lines the Activity tray shows.</p>
<p>Only what needs me is the default for the tray. You see approvals, secret requests, urgent warnings and your own tasks until they end well. Each kind of line below can be an exception.</p>
<p>Approvals and urgent warnings always show in the tray. A line that you hide is still recorded in the event list. Only you change these settings, here.</p>
HTML,
];
