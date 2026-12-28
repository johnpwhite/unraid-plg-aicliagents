<?php
/**
 * <module_context>
 *     <name>ManagerNoticesCard</name>
 *     <description>The Settings card "Notices and Activity tray" (docs/specs/NOTICE_TRAY_SETTINGS.md, issue #1311). Three parts:
 *     when to send an Unraid notification, approval requests from agents, and what the Activity tray shows.</description>
 *     <dependencies>$config and $autoSave from ManagerConfigTab.php; aicli_card_open(); the notice and approval keys of ConfigService; the
 *     tray keys of TrayVisibility::GROUPS.</dependencies>
 *     <constraints>Plain English. No setting key, id or path on screen. Each control has a visible label and its help text below it. Every
 *     control keeps its name and auto-saves like the other cards. Only a person reaches this card: no agent tool can change these keys.</constraints>
 * </module_context>
 */
$ntEsc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$ntPushWords = ['urgent_and_needs_me' => 'Urgent and items that need me', 'urgent_only' => 'Urgent only', 'everything' => 'Everything', 'none' => 'None'];
$ntLevel = \AICliAgents\Services\NoticeRouter::cleanLevel($config['notice_push_level'] ?? 'urgent_and_needs_me');
$ntOnly = \AICliAgents\Services\TrayVisibility::onlyNeedsMe($config);
$ntHidden = 0;
$ntExtra = 0;
foreach (\AICliAgents\Services\TrayVisibility::GROUPS as $ntGroup => $ntDef) {
    $ntMode = \AICliAgents\Services\TrayVisibility::serverMode($ntGroup, $config, true);
    if (in_array($ntMode, ['hide', 'none'], true)) $ntHidden++;
    elseif ($ntMode !== 'auto') $ntExtra++;
}
$stNotices = 'Unraid notifications: ' . $ntPushWords[$ntLevel] . ' · ' . ($ntOnly ? ('the tray shows only what needs you' . ($ntExtra === 0 ? '' : ' and ' . $ntExtra . ($ntExtra === 1 ? ' more kind of item' : ' more kinds of items'))) : ($ntHidden === 0 ? 'the tray hides nothing' : ('the tray hides ' . $ntHidden . ($ntHidden === 1 ? ' kind of item' : ' kinds of items'))));

/** One row of a select: label, the key, the options (value => words), the help text. */
$ntSelectRow = static function (string $label, string $key, array $options, string $current, string $help) use ($ntEsc, $autoSave): string {
    $id = 'aicli-notices-' . str_replace('_', '-', $key);
    $html = '<dt><label for="' . $id . '">' . $ntEsc($label) . '</label></dt><dd>'
        . '<select name="' . $key . '" id="' . $id . '" data-testid="notices-' . str_replace('_', '-', $key) . '" aria-describedby="' . $id . '-hint" style="width: 100%;" ' . $autoSave . '>';
    foreach ($options as $value => $words) {
        $html .= mk_option($current, (string)$value, _($words));
    }
    return $html . '</select><p class="aicli-hint" id="' . $id . '-hint" data-testid="notices-hint-' . str_replace('_', '-', $key) . '">' . $ntEsc($help) . '</p></dd>';
};
/** One row of a whole number: label, the key, the range, the words after the box, the help text. */
$ntNumberRow = static function (string $label, string $key, int $min, int $max, string $default, string $unit, string $help) use ($ntEsc, $autoSave, $config): string {
    $id = 'aicli-notices-' . str_replace('_', '-', $key);
    return '<dt><label for="' . $id . '">' . $ntEsc($label) . '</label></dt><dd>'
        . '<div class="input-row"><input type="number" name="' . $key . '" id="' . $id . '" data-testid="notices-' . str_replace('_', '-', $key) . '" aria-describedby="' . $id . '-hint"'
        . ' value="' . $ntEsc((string)($config[$key] ?? $default)) . '" min="' . $min . '" max="' . $max . '" step="1" style="width: 90px !important; flex-shrink: 0;" ' . $autoSave . '>'
        . '<span style="font-size:11px; opacity:0.85; margin-left: 8px;">' . $ntEsc($unit) . '</span></div>'
        . '<p class="aicli-hint" id="' . $id . '-hint" data-testid="notices-hint-' . str_replace('_', '-', $key) . '">' . $ntEsc($help) . '</p></dd>';
};

$ntShow = ['auto' => 'As chosen above', 'show' => 'Show', 'problems' => 'Only problems', 'hide' => 'Hide'];
$ntTrayRows = [
    ['The Activity tray shows', 'tray_scope', ['needs_me' => 'Only what needs me', 'all' => 'All activity'],
        'Only what needs me shows approvals, secret requests, urgent warnings and the tasks that you start in the page, until they end well. An item leaves by itself, and there is no list of earlier items. Everything else goes to the event list only. All activity shows every line, as in earlier versions. Each line below can be an exception.'],
    ['Changes made by agents', 'tray_agent_changes', ['auto' => 'As chosen above', 'show' => 'Show', 'settings' => 'Only settings and protections', 'hide' => 'Hide'],
        'A line each time an agent changes something through the plugin tools. The full list is always in the record of agent actions. What an agent does to a workspace that is not its own helper has its own choice below.'],
    ['Agent actions on other workspaces', 'tray_agent_cross_workspace', ['auto' => 'As chosen above', 'show' => 'Show', 'follow' => 'Same as Changes made by agents'],
        'An agent typed into or stopped a workspace that is not its own helper. These stay in the event history in every case. Show always draws the line, even when Changes made by agents hides it.'],
    ['Notebook updates by agents', 'tray_notebook_updates', ['auto' => 'As chosen above', 'follow' => 'Follow the Notebook setting', 'all' => 'All changes', 'needs_you' => 'Only items that need me', 'none' => 'None'],
        'A line with an Open note button when an agent creates or changes a note. Only items that need me shows questions and requests addressed to you. Follow the Notebook setting uses the choice in the Notebook card.'],
    ['Background jobs', 'tray_background_jobs', $ntShow,
        'One line for each background job. Only problems shows a job that failed, timed out or was interrupted.'],
    ['Continues and wake-ups', 'tray_continues', $ntShow,
        'A line when the plugin types Continue into a workspace. Only problems shows a missed or dropped wake-up and a workspace that stopped again.'],
    ['Usage-limit holds', 'tray_quota_holds', $ntShow,
        'A line when messages wait because an agent reached its usage limit, and when they are delivered or dropped.'],
    ['Relay messages waiting', 'tray_relay_waiting', ['auto' => 'As chosen above', 'show' => 'Show', 'hide' => 'Hide'],
        'A line when a Relay message waits for a busy workspace. Hide keeps the message in the queue. It is delivered as before. A message that waits behind an open menu, and a Continue that you must send with Enter, always show.'],
    ['Helper workspaces', 'tray_helpers', $ntShow,
        'A line when a sub-agent is closed or passes its time limit.'],
    ['Routine protection records', 'tray_guard_routine', ['auto' => 'As chosen above', 'show' => 'Show', 'daily' => 'Daily summary', 'hide' => 'Hide'],
        'A line when a protection did its job. Daily summary shows one line a day with the count.'],
    ['Workspace starts', 'tray_starts', ['auto' => 'As chosen above', 'slow' => 'Slow or unattended starts', 'failures' => 'Only failures'],
        'A line while a workspace starts slowly or by itself.'],
    ['Storage and maintenance', 'tray_maintenance', ['auto' => 'As chosen above', 'show' => 'Show', 'problems' => 'Only problems'],
        'Jobs you start always show. Only problems hides automatic maintenance that went well.'],
    ['Phone and linked boxes', 'tray_remote', $ntShow,
        'A line for each command from the ChatGPT phone app and each change of a linked box.'],
];
?>
            <?php /* NOTICE_TRAY_SETTINGS.md (#1311): the card "Notices and Activity tray". Between General and Background jobs. */ ?>
            <?=aicli_card_open('notices', 'fa-bell', 'Notices and Activity tray', $stNotices, 'card-notices', '')?>
                    <h4 class="aicli-notices-head" data-testid="notices-head-push">When to send an Unraid notification</h4>
                    <p class="aicli-notices-intro">Choose which items also appear as an Unraid pop-up and bell entry.</p>
                    <dl>
                        <?=$ntSelectRow('Unraid notifications from this plugin', 'notice_push_level', $ntPushWords, $ntLevel,
                            'An Unraid notification shows a pop-up and a bell entry on every Unraid page, and can go out by e-mail. Urgent means: data can be lost, a protection stopped, or work cannot go on. Items that need me adds approvals and failed script runs. Everything else is in the Activity tray on the plugin pages. Unraid\'s own Notifications settings still decide e-mail and phone delivery.')?>
                        <?=$ntSelectRow('Push when something waits for my approval', 'notice_push_approvals', ['1' => 'On', '0' => 'Off'], (string)($config['notice_push_approvals'] ?? '1') === '0' ? '0' : '1',
                            'Send an Unraid notification when an agent or a script waits for your Approve or Reject. The item is always in the Activity tray.')?>
                    </dl>

                    <h4 class="aicli-notices-head" data-testid="notices-head-approvals">Approval requests from agents</h4>
                    <p class="aicli-notices-intro">Limit how many requests an agent can leave open for you.</p>
                    <dl>
                        <?=$ntNumberRow('Most open requests per workspace', 'approval_max_open_per_workspace', 0, 50, '5', 'requests · 0 = no limit',
                            'The most approval requests that one workspace may leave waiting for you. The next request is refused and the agent is told why. 0 means no limit. One workspace can have its own number (workspace menu, Agent rights and limits).')?>
                        <?=$ntNumberRow('Days before an unanswered request expires', 'approval_expiry_days', 0, 365, '7', 'days · 0 = never',
                            'A request that nobody answers for this many days ends as Expired, and nothing is done. 0 means it never expires. One workspace can have its own number (workspace menu, Agent rights and limits).')?>
                    </dl>

                    <h4 class="aicli-notices-head" data-testid="notices-head-opencode2">OpenCode 2 notices</h4>
                    <p class="aicli-notices-intro">Get a notice when an OpenCode 2 model does not answer, or when a scheduled job keeps failing.</p>
                    <dl>
                        <?=$ntNumberRow('Warn when a model gives no answer', 'oc2_model_wait_minutes', 0, 240, '5', 'minutes · 0 = off',
                            'Show a notice when an OpenCode 2 model has given no answer for this many minutes. The notice goes away when the model answers or the step ends. 0 turns it off. One workspace can have its own number (workspace menu, Agent rights and limits).')?>
                        <?=$ntNumberRow('Notice after this many failed scheduled runs', 'oc2_failed_runs_notice', 0, 20, '3', 'runs · 0 = off',
                            'Show one notice when a scheduled OpenCode 2 job has failed this many runs in a row. The notice goes away when a run works, or when you pause or remove the job. 0 turns it off.')?>
                    </dl>

                    <h4 class="aicli-notices-head" data-testid="notices-head-tray">What the Activity tray shows</h4>
                    <p class="aicli-notices-intro">Choose which lines the tray draws, knowing that approvals and urgent warnings always show.</p>
                    <dl>
                        <?php foreach ($ntTrayRows as [$ntLabel, $ntKey, $ntOptions, $ntHelp]) {
                            $ntDefault = \AICliAgents\Services\TrayVisibility::defaultFor($ntKey);
                            $ntCurrent = \AICliAgents\Services\TrayVisibility::cleanValue($ntKey, $config[$ntKey] ?? $ntDefault);
                            echo $ntSelectRow($ntLabel, $ntKey, $ntOptions, $ntCurrent, $ntHelp);
                        } ?>
                    </dl>
            <?=aicli_card_close()?>
