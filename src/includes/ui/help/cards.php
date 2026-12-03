<?php
/**
 * <module_context>
 * Description: The help texts of the cards. One entry for each card (i) button that
 *   aicli_card_open() prints (key "card-<id>"), and one entry for each Advanced (i) button that
 *   aicli_adv_open() prints (key "adv-<id>"). The value is the HTML of the help panel.
 * Dependencies: none. Read by aicli_help_panel() in ../SettingsCard.php and by tests.
 * Constraints: Phase 3 and Phase 5 of docs/specs/SETTINGS_PAGE_FIRST_CLASS_REDESIGN.md. Plain
 *   words (ASD-STE100): short sentences, the same word for the same thing. The card intros that
 *   stood in the card body before Phase 3 (Agent voice, Auto-continue patterns, SSH keys,
 *   Terminal input safety rules) live here now. Keep one entry for each card help id and each
 *   Advanced help id used in ManagerConfigTab.php, and no other entry.
 * </module_context>
 */
return [
    'card-general' => <<<'HTML'
<p>Choose where the plugin shows and which user your agents run as, so it fits your server. These settings apply to the whole plugin. They decide if the tab shows in Unraid's top menu, which user the terminal runs as, and where a new workspace starts.</p>
HTML,
    'card-background-jobs' => <<<'HTML'
<p>Let an agent keep a command running after it returns an answer, and tell it when the command ends. A helper can request an approved CI check. These settings set server-wide limits and notices. Use the workspace menu to review or stop a job.</p>
HTML,
    'card-protections' => <<<'HTML'
<p>Keep your server safe from agents that read or change too much. Every protection of the plugin is in this card.</p>
<p>The share guard stops commands that can freeze the server. The hidden view, the ssh key rule, the Docker check and the admin powers limit what a workspace sees and does. A change that makes a protection weaker asks you first.</p>
<p>The last row asks before Close stops an agent that is working. Only you change these settings, here.</p>
HTML,
    'adv-general' => <<<'HTML'
<p>Inside: the log detail and the version checks. The last rows are your name in the records and the name of this browser.</p>
HTML,
    'card-storage' => <<<'HTML'
<p>Keep your agents' settings, logins and history safe, and keep the boot disk free. You choose how homes and agents are stored, and where. A home is the folder where an agent keeps its settings and history.</p>
HTML,
    'adv-storage' => <<<'HTML'
<p>Inside: how often unsaved home changes are saved, where they are kept, when layers merge, and the work folders. It also holds the caches, the temporary files and the path that a workspace runs on. Most people never change these.</p>
HTML,
    'card-terminal' => <<<'HTML'
<p>Make the terminal easy to read, and keep typing fast when the server is busy. These settings decide how the terminal looks and if typing stays fast.</p>
HTML,
    'card-continue' => <<<'HTML'
<p>Let an agent carry on by itself after a restart or a temporary error, so you do not have to type "continue". An agent can stop on a restart or on a temporary model error. These settings decide when the plugin types "continue" for you.</p>
HTML,
    'adv-continue' => <<<'HTML'
<p>Inside: your own auto-continue patterns and the built-in ones, and the Terminal input safety rules.</p>
<p>Auto-continue patterns are the screen messages that mean "the agent stopped on a temporary error and may continue". Add your own when an agent stops on a message the plugin does not know. Each change saves at once.</p>
<p>Terminal input safety rules: before the plugin types into an agent, it reads the bottom of the screen. A block rule stops the typing when the screen shows a question, a menu or a pager. An idle rule says what the empty prompt of an agent looks like. Rules are regular expressions (text patterns), written as <code>/body/flags</code>. A rule that does not compile is ignored and the built-in rule stays.</p>
HTML,
    'card-relay-notices' => <<<'HTML'
<p>Help an agent notice a message that waits for it. In Act if it fits mode, a direct message from a colleague workspace is a request. The agent reads it, checks it against its work and rules, then acts when it fits. Information only keeps direct messages as information. A workspace can choose its own mode in the workspace menu, Rights and protections, Share protections. These settings also control the notice text and when the plugin sends it again.</p>
HTML,
    'adv-relay-notices' => <<<'HTML'
<p>Inside: the switch that keeps a screen sample each time the plugin delivers a message. The samples help to improve the Terminal input safety rules.</p>
HTML,
    'card-voice' => <<<'HTML'
<p>Hear your agent when it needs you, so you can look away from the screen. An agent can speak to get your attention. By default it uses your browser's voice. Set up a voice server for a natural voice.</p>
HTML,
    'adv-voice' => <<<'HTML'
<p>Inside: how many voice mail messages are kept for each workspace, and for how many days.</p>
HTML,
    'card-dictation' => <<<'HTML'
<p>Speak to an agent instead of typing. You can dictate into a workspace from the microphone icon in the terminal drawer. Leave the server fields empty to use the speech recognition of your browser. Nothing then leaves your device.</p>
HTML,
    'card-notebook' => <<<'HTML'
<p>See the pages an agent writes for you, and answer it, in a drawer beside the terminal. The Notebook is the drawer where an agent puts pages for you. These settings decide when it opens and what an agent may tell you.</p>
HTML,
    'adv-notebook' => <<<'HTML'
<p>Inside: the folder name, the rule for production keys, the spoken notice, the quiet hours and the agent journal.</p>
HTML,
    'card-subagents' => <<<'HTML'
<p>Let an agent hand one task to another agent in its own workspace, so work runs in parallel while you stay in control. A sub-agent workspace is a workspace that an agent starts for one task. Each start shows in the Activity tray and names the agent that asked. The limits keep too many sub-agents from running at once. Everything is off by default.</p>
HTML,
    'card-move' => <<<'HTML'
<p>Let a person move a workspace, its sub-agents and its project folder to another Unraid server that runs this plugin. One switch turns the feature on or off for this server. A linked box also needs your permission, set for each box under Agent Relay, Linked boxes. Logins of the agents never move.</p>
HTML,
    'card-ssh' => <<<'HTML'
<p>Open an agent's terminal straight from your own computer with ssh, with no browser. Add your public key, then run <code>ssh &lt;user&gt; aicli-agent-&lt;name&gt;</code>. The key can run only that command.</p>
HTML,
    'card-codex-remote' => <<<'HTML'
<p>Let the ChatGPT app on your iPhone direct Codex on this server. Each phone gets its own key, and you can remove one phone without the others. A phone key can run only the Codex commands that the app needs. It cannot open a shell.</p>
HTML,
    'card-relay-feature' => <<<'HTML'
<p>Let workspaces talk to each other through the Agent Relay. One switch turns it on or off for the whole server. The notice style, the tools and the linked boxes have their own settings.</p>
HTML,
    'card-confighub' => <<<'HTML'
<p>Keep your own servers, instructions, skills and commands the same in every agent, from one place. One switch turns the Config Hub on or off.</p>
HTML,
    'card-workspace-tools' => <<<'HTML'
<p>Get the helper tools of a workspace: the file editor, upload, favourites, and export and import. Each one has a switch and is on by default.</p>
HTML,
    'card-backups' => <<<'HTML'
<p>Keep your homes safe with the home backup, and keep the boot disk tidy with the clean-up. Each one has a switch and is on by default. Turning one off keeps what you saved.</p>
HTML,
    'card-checks' => <<<'HTML'
<p>Get the health checks, the agent version checks and the welcome guide. Each one has a switch and is on by default.</p>
HTML,
];
