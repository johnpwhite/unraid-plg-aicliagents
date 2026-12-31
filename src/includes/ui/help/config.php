<?php
/**
 * <module_context>
 * Description: The help texts of the Configuration tab. One entry for each (i) button.
 *   The key is the help id. The value is the HTML of the help panel.
 * Dependencies: none. Read by aicli_help_panel() in ../SettingsCard.php and by tests.
 * Constraints: Phase 2 of docs/specs/SETTINGS_PAGE_FIRST_CLASS_REDESIGN.md, table "Plain-language
 *   rewrite table". Plain words (ASD-STE100): short sentences, the same word for the same thing.
 *   The long form of each text is the entry in notebook/notes/ug-settings-reference.md.
 *   Keep one entry for each aicli_help_btn() id in ManagerConfigTab.php, and no other entry.
 * </module_context>
 */
return [
    'enable-tab' => <<<'HTML'
<p>Shows or hides the tab in Unraid's top menu. The plugin keeps running when the tab is hidden.</p>
HTML,
    'storage-backend-homes' => <<<'HTML'
<p>Compressed layers save space on a small boot disk and protect a USB stick from wear. Plain folders need no saves or tidy-ups. The line shows the real state now. Changing this converts the data. You are asked first.</p>
HTML,
    'storage-backend-agents' => <<<'HTML'
<p>Compressed layers save space on a small boot disk and protect a USB stick from wear. Plain folders need no saves or tidy-ups. The line shows the real state now. Changing this converts the data. You are asked first.</p>
HTML,
    'storage-upper-mode' => <<<'HTML'
<p>Changes to a home wait in memory or on disk until the next save. Memory is fast and causes no disk wear, but a crash loses the unsaved changes. Disk keeps them through a crash or a power cut. Changing this closes open workspaces, saves the changes, and reopens the home. You are asked first.</p>
HTML,
    'keep-previous-version' => <<<'HTML'
<p>After an upgrade, the plugin keeps the last version so you can go back. Turn this off to keep only the version in use and free space on the boot disk.</p>
HTML,
    'log-level' => <<<'HTML'
<p>How much the plugin writes to its log on the Debug Console. "Errors only" is the quietest. "Debug" helps when you report a problem and writes the most.</p>
HTML,
    'syslog-keep-location' => <<<'HTML'
<p>Unraid keeps its system log in RAM, so a reboot or a hard stop loses it. The plugin can keep a copy of the last 2 MB, so you can find the cause of a lost session later. Automatic: Unraid may already keep the log. It does when it has a syslog server, sends the log to another server, or mirrors it to the boot disk. Then the plugin keeps no copy. If Unraid does not, the copy goes to the boot disk. On the boot disk: always a copy in /boot/logs. In a folder on a pool: a copy in the folder below. No copy: nothing is written. A copy on a USB boot disk wears it a little each time.</p>
<p>The line under the choice says what Automatic does now. An agent may move the copy away from the boot disk or make it less often. Only a person can move it back to the boot disk.</p>
HTML,
    'syslog-keep-path' => <<<'HTML'
<p>The folder for the copy when you choose "In a folder on a pool", for example /mnt/cache/system/aicli-logs. Create the folder first. A share (/mnt/user), an array disk, and an unassigned or remote disk are refused. While the pool is not mounted, the plugin keeps no copy and writes nothing to RAM.</p>
HTML,
    'syslog-keep-interval' => <<<'HTML'
<p>The time between two copies, from 60 to 86400 seconds. The plugin copies only when the system log has changed. A longer time means fewer writes. The default is 300.</p>
HTML,
    'bake-schedule' => <<<'HTML'
<p>A home in compressed layers collects changes in memory. This is how often the plugin saves them to disk. "Save now" saves at once. This is not a backup: the backup is on the Storage tab, on the home card.</p>
HTML,
    'workspace-cwd' => <<<'HTML'
<p>A share under /mnt/user can be slow for an agent that reads and writes many files. With "Automatic", a new session runs on the pool's own path when Unraid says the share is on one pool only. The workspace still shows its /mnt/user name. A running session never moves.</p>
HTML,
    'version-check-schedule' => <<<'HTML'
<p>How often the plugin looks online for new versions of the installed agents. "Never" turns the check off. "Check for updates" on the Agent Store still works.</p>
HTML,
    'version-check-months' => <<<'HTML'
<p>How long the plugin keeps old results of the version check. Older results are removed.</p>
HTML,
    'theme' => <<<'HTML'
<p>The colours of the terminal windows. Dark is the default.</p>
HTML,
    'font-size' => <<<'HTML'
<p>The size of the text in the terminal windows, in pixels. 12 to 16 is usual.</p>
HTML,
    'auto-continue-restart' => <<<'HTML'
<p>When the plugin restarts a workspace (after a server restart, an agent upgrade or a reload), the agent is told to continue its work. A plain page reload does not do this. On by default.</p>
HTML,
    'transient-error-continue' => <<<'HTML'
<p>When the AI service answers with a temporary error (for example "overloaded") and the agent stops, the plugin types "Continue" for you. "Verified agents" are the agents the plugin has tested: OpenCode, Kilo Code, Claude Code, Codex CLI, Gemini CLI and Qwen Code. To stop one planned continue, cancel the clock tag on the workspace.</p>
HTML,
    'transient-error-wait' => <<<'HTML'
<p>The minutes to wait before the first, second and third continue for the same error, for example 1,5,15. After the last one, the Activity tray says the workspace needs you.</p>
HTML,
    'terminal-user' => <<<'HTML'
<p>The Unraid user account that agents run as. Each user has its own home, files and settings. Changing it reloads the page.</p>
HTML,
    'root-path' => <<<'HTML'
<p>The folder a new terminal or file browser opens in.</p>
HTML,
    'extra-allowed-paths' => <<<'HTML'
<p>Folders outside /mnt, /home and /root that workspaces and the folder picker may also use. Type one full path on each line. Everything below a listed folder is allowed. A folder that does not exist is ignored. The plugin refuses the root folder (/) and /tmp itself. It also refuses the whole of /proc, /sys, /dev, /run, /etc, /bin, /sbin, /lib, /lib64, /usr, /var and /boot. Two folders are the exception: you may add /boot/config and /usr/local/emhttp/plugins, and the folders below them. These folders hold the settings of Unraid and of other plugins, so the page shows a warning when you add one. An agent that works there can change those settings. You cannot add the plugin's own folders to the list. An agent in a folder above them, such as /boot/config, can still read the settings and secrets of this plugin. The plugin also refuses any folder that holds one of the other refused folders, and a link that leads to one of them. After you save, the page names each line that was not added and says why. Only a person can change this list, here. An agent cannot. Sub-agents still cannot use the boot disk, and "New folder" in the picker still works only under /mnt, /home and /root. Each change shows in the Activity tray.</p>
HTML,
    'agent-timezone' => <<<'HTML'
<p>The time zone that every agent and every command of an agent uses. The pages of the plugin show their times in it too. If your device is in another time zone, your own time stands behind it. The plugin sets the TZ variable for each agent when it starts. The default follows the time zone of Unraid, so a later change in Unraid applies at the next start of an agent. Choose a zone name to use another zone for all agents. A running agent keeps its zone until it restarts. If you set a TZ variable in the environment variables of an agent or of a workspace, that value wins.</p>
HTML,
    'stay-login' => <<<'HTML'
<p>A device on which you turn this on stays logged in to Unraid for this time. A person who holds your unlocked device can open Unraid with full rights during this time.</p>
HTML,
    'stay-login-device' => <<<'HTML'
<p>This counts only for the browser that you use now. The time starts when you turn it on, and again at each login. Using the page does not make it longer. Log out in Unraid ends it at once. A restart of the server ends it too. While it is on, a link in another app or on another site can open an Unraid page without asking for the password. A form or a hidden request of another site still gets nothing.</p>
HTML,
    'upload-max' => <<<'HTML'
<p>The largest file you can drop or paste into a workspace. 0 means no limit.</p>
HTML,
    'home-storage-path' => <<<'HTML'
<p>The disk or pool that holds the homes of every user. "Change…" moves them. You are asked first, and the move runs in the background.</p>
HTML,
    'agent-storage-path' => <<<'HTML'
<p>The disk or pool that holds the installed agents. "Change…" moves them. You are asked first.</p>
HTML,
    'consolidate-max-layers' => <<<'HTML'
<p>Each save of a home adds one layer. Many layers make the first open slower. When a home reaches this number, the plugin merges them into one layer. Default 30. Merging starts at 28, or sooner when the disk is nearly full.</p>
HTML,
    'consolidate-stage-path' => <<<'HTML'
<p>A storage job (a merge, a conversion, a move) needs a place for temporary copies when the boot disk is full. Leave this empty and the plugin picks a folder on a pool. It never uses memory or the boot disk.</p>
HTML,
    'home-cache-location' => <<<'HTML'
<p>Tools such as npm and pip keep downloaded files in caches. In a plain-folder home, the caches live in memory or on a pool, never on the boot disk. A cache is only a copy. A tool downloads it again when it is gone.</p>
HTML,
    'home-cache-path' => <<<'HTML'
<p>Used when the caches are on a pool. Give a folder on a pool, not under /mnt/user. Each home gets its own folder inside it. For example: /mnt/cache/aicli-caches.</p>
HTML,
    'home-cache-ram-mb' => <<<'HTML'
<p>The most memory the caches of one home may use. A tool gets a "no space" error when it is full, until you clear the caches on the Storage tab. The new size applies the next time the home starts.</p>
HTML,
    'history-move-path' => <<<'HTML'
<p>"Move old sessions" on the Storage tab moves old agent conversations here to free the boot disk. A moved conversation cannot be resumed, and is not reachable while the array is stopped. Leave this empty until you move sessions. For example: /mnt/cache/aicli-history.</p>
HTML,
    'boot-fill-warn-hours' => <<<'HTML'
<p>The Activity tray warns when measured free space is likely to run out within this many hours. The plugin needs samples across both one hour and six hours. 0 turns this warning off. The default is 12 hours.</p>
HTML,
    'boot-space-early-pct' => <<<'HTML'
<p>The Storage card and Activity tray show an early warning when the boot disk reaches this percent full. The warning clears three points below this value. The default is 80. Keep this value below the notice and critical values.</p>
HTML,
    'boot-space-warn-pct' => <<<'HTML'
<p>The plugin sends an Unraid notice when the boot disk reaches this percent full. It sends no more than one notice in six hours. The default is 85. Keep this value above the early warning and below the critical value.</p>
HTML,
    'boot-space-critical-pct' => <<<'HTML'
<p>The Unraid notice uses critical severity when the boot disk reaches this percent full. The default is 95. Keep this value above the other two levels.</p>
HTML,
    'boot-write-limit-pct' => <<<'HTML'
<p>The plugin does not start a large write to the boot disk, such as an agent upgrade, that would fill the disk past this percent. The default is 95. Above 95 % leaves very little room; a later save can fill the disk. A higher value leaves less free space for Unraid itself. A lower value refuses upgrades earlier. When an upgrade is refused, the Activity tray says how much space it needs and how much is free, and offers Remove old versions. Only a person can raise this value. This limit is for the whole boot disk, so no workspace or agent has its own value.</p>
HTML,
    'responsive-priority' => <<<'HTML'
<p>Gives the Unraid web page and the terminals a higher priority than the plugin's own background work. Docker containers, virtual machines and the array are not changed. Off puts everything back.</p>
HTML,
    'opencode2-tabs' => <<<'HTML'
<p>OpenCode 2 can show each conversation in a tab. With Off, a workspace shows one conversation, and a restart or Continue goes on in that same conversation. With On, OpenCode 2 opens its saved tabs again at each start. The change applies the next time an OpenCode 2 workspace starts. A workspace can choose its own value in its menu, Agent rights and limits.</p>
HTML,
    'agent-tmp-location' => <<<'HTML'
<p>Where an agent keeps its temporary files, for example a downloaded repository. Memory is the default and is fast, but many temporary files use the server's memory and can make typing slow. A new session uses the new place. A running session keeps the old one.</p>
HTML,
    'agent-tmp-path' => <<<'HTML'
<p>Used when the temporary files are on a pool. Give a folder on a pool, not under /mnt/user. Each user gets its own folder inside it. For example: /mnt/cache/agent-tmp.</p>
HTML,
    'agent-tmp-warn-mb' => <<<'HTML'
<p>When the temporary files in memory pass this size, the Storage tab shows a warning and a button that removes the files of closed sessions. Default 1024 MB.</p>
HTML,
    'ram-disk-warn-pct' => <<<'HTML'
<p>Unraid keeps its system files in memory. When this memory disk is full, the whole server can stop working. At this level the Activity tray shows how full it is and names the largest temporary folder. Use 50 to 98 percent, or 0 for no warning. Default 85.</p>
HTML,
    'ram-disk-tell-agent' => <<<'HTML'
<p>The workspace whose temporary files fill the memory disk gets a message that asks it to move or remove them. The plugin removes nothing itself. On by default.</p>
HTML,
    'device-label' => <<<'HTML'
<p>Names this browser in the Activity tray, so you can see which device did what. The name stays in this browser. For example: phone or laptop.</p>
HTML,
    'relay-gate-sampling' => <<<'HTML'
<p>When you deliver a waiting Relay message by hand, the plugin keeps a copy of the agent's screen, with secrets removed, on this server. It helps the plugin learn when an agent is ready. Nothing leaves the server. Off by default.</p>
HTML,
    'relay-notice-style' => <<<'HTML'
<p>The Relay (the plugin's mailbox between agents) types a short line into an agent so it reads its inbox. A shorter line costs fewer tokens. An agent without the Relay skill always gets the full text. "Custom" lets you write the line. It must contain <code>{what}</code> and <code>{command}</code>. Use "Show example" under the list to see the line.</p>
HTML,
    'relay-dm-mode' => <<<'HTML'
<p><b>Act if it fits</b> makes a direct message from a colleague workspace a request. The agent reads it, checks it against its current work and rules, and acts when it fits. It must refuse a request to weaken protections, reveal or move secrets, or change another workspace's environment. <b>Information only</b> keeps direct messages as information. A workspace can choose its own mode in the workspace menu, Rights and protections, Share protections. The custom notice text applies only to Act if it fits. Write it as one printable line of up to 300 characters. Include <code>{what}</code> and <code>{command}</code>, and end with at least 8 plain characters after the last placeholder.</p>
HTML,
    'terminal-notice-line' => <<<'HTML'
<p>Off is the default. On shows a short line over the top of the terminal for a few seconds. It names a new Relay message, wake-up or job notice, for example "2 messages from media-library". It covers the first line of the terminal while it shows.</p>
<p>Off hides only this line. The agent still gets the message, and the chat still shows its small grey line.</p>
<p>You can set a choice for one workspace: open its menu, then Rights and protections, then Agent rights and limits.</p>
HTML,
    'relay-send-mode' => <<<'HTML'
<p>Send at once is the default. The short notice about a Relay message goes to the agent at once, also while it works. The agent reads it at its next step. The setting Relay messages in the terminal says if the text of the message goes with it.</p>
<p>Wait until the agent is ready keeps the notice until the agent ends its turn. In the Activity tray the waiting row then has the button Send now.</p>
<p>A notice always waits while the agent asks a question or shows a menu, at a usage limit, and when the conversation changed. Only Claude Code, Codex and OpenCode 2 take a notice while they work. You can set a choice for one workspace in Rights and protections. An agent can choose Wait, but only you can choose Send at once.</p>
HTML,
    'relay-message-text' => <<<'HTML'
<p>The text of the message is the default. The agent reads a Relay message at once in its terminal, with the name of the sender and the rules about the content. This saves one step, and so time and tokens, for each message.</p>
<p>Only a notice tells the agent that a message waits. The agent then reads the text in its inbox. Choose this when an agent must not get the words of other agents as input. An agent can take terminal text for your own words.</p>
<p>The text comes only from workspaces of this server and of your linked servers. A message of a phone app, more than five waiting messages, and very long ones give only a notice. Each message stays in the inbox and in the log. You can set a choice for one workspace in Rights and protections.</p>
HTML,
    'relay-notify-all' => <<<'HTML'
<p>Every main workspace may send one is the default. An agent can then tell all running workspaces something at once, for example that a server restarts. The notice also reaches your linked servers. The notice names its sender, is for information only, and asks for no answer.</p>
<p>A workspace can send one such notice in 10 minutes. Sub-agents do not get it, and by default they cannot send it. You can change this for one workspace in Rights and protections: On also lets a sub-agent send, Off stops one workspace. Only you can change this setting.</p>
<p>Off: an agent can still send a direct message to each workspace.</p>
HTML,
    'relay-notice-resend' => <<<'HTML'
<p>After one notice, the plugin waits for the agent to read its inbox. If it has not read it after this time, the plugin types the notice again.</p>
HTML,
    'voice-toggle' => <<<'HTML'
<p>Turns speech on or off for every open tab on every device. To mute one workspace, use its "…" menu in the terminal drawer.</p>
HTML,
    'tts-url' => <<<'HTML'
<p>Leave empty to use the browser's own voice. Or give the address of a text-to-speech server that speaks the OpenAI API, such as Kokoro.</p>
HTML,
    'tts-voice' => <<<'HTML'
<p>Which of the server's voices to use. When the server lists its voices, pick one here, or pick "Other…" to type a name. Not used with the browser's voice.</p>
HTML,
    'tts-speed' => <<<'HTML'
<p>How fast the server speaks. Not used with the browser's voice.</p>
HTML,
    'tts-key' => <<<'HTML'
<p>Only needed when the server asks for one. The stored key is never shown.</p>
HTML,
    'voicemail-intro' => <<<'HTML'
<p>Every spoken message is also kept as voice mail, so you can play one you missed from the terminal drawer. The oldest heard messages are removed first.</p>
HTML,
    'voicemail-max-per-workspace' => <<<'HTML'
<p>1 to 500. When a workspace has more, the oldest messages you have heard are removed first.</p>
HTML,
    'voicemail-max-age-days' => <<<'HTML'
<p>1 to 90. Older messages are removed, heard or not.</p>
HTML,
    'stt-url' => <<<'HTML'
<p>Leave empty to use the browser's own speech recognition. Or give the address of a server that speaks the OpenAI transcription API, such as Speaches.</p>
HTML,
    'stt-stream-url' => <<<'HTML'
<p>A live server types your words while you speak and corrects them. Give a ws:// or wss:// address. An HTTPS page needs wss://. When it cannot be reached, dictation uses the server above, or the browser.</p>
HTML,
    'stt-model' => <<<'HTML'
<p>The speech model the server uses. Not used with the browser. For example: whisper-1.</p>
HTML,
    'stt-language' => <<<'HTML'
<p>The language you speak. Leave it empty and the browser or the server detects it. For example: en.</p>
HTML,
    'stt-key' => <<<'HTML'
<p>Only needed when the server asks for one. The stored key is never shown.</p>
HTML,
    'admin-tools' => <<<'HTML'
<p>Gives agents tools to read the plugin's state and make routine changes. Reads change nothing. Changes appear in the Activity tray. Delete, upgrade, back up, restore and merge only propose, and wait for your approval. Off by default.</p>
HTML,
    'codex-tool-questions' => <<<'HTML'
<p>Sets when Codex asks before it uses the plugin's own tools. Codex never asks before a tool that only reads. <strong>For changes only</strong> asks before a tool that changes something, but not when a helper reports that it is done or uses Relay messages. <strong>Always</strong> also asks before Relay requests, answers and events. A helper can still report that it is done and send a direct message. <strong>Never</strong> does not ask. Destructive actions still need your approval in the Activity tray.</p>
<p>A workspace can choose its own value in its menu, under Rights and protections. Only a person can change this setting. Codex reads it when it starts, so a running workspace uses the old value until it starts again. A per-tool choice saved in Codex stays in effect.</p>
<p>A Codex that runs without permission questions (for example with <code>--yolo</code> in its start options) asks nothing, also with <strong>Always</strong>.</p>
HTML,
    'shfs-guard' => <<<'HTML'
<p>Refuses a command that reads a whole folder tree over the share filesystem (/mnt/user), a network mount or a folder above them. A command like that can freeze the whole server. The agent gets the reason and the pool path to use instead. On by default.</p>
<p>This is the master switch. Off turns every protection below off, for every workspace. On lets each protection below follow its own setting. Each refusal shows in the Activity tray.</p>
<p>Each protection below is a server default. A workspace can set its own value in its menu, under "Rights and protections, Share protections". A change applies when the workspace starts again.</p>
<p><strong>What these protections do not stop.</strong> A normal workspace runs as root. These protections stop mistakes and agents that follow the rules. They do not stop an agent that tries to get past them. Such an agent can still change a file that the server runs later, read a disk directly, or stop programs and restart the server. The one real boundary is a restricted run (Script runs), which runs as a user without root.</p>
HTML,
    'quota-injection-hold' => <<<'HTML'
<p>While an agent is at its usage limit, the plugin types nothing on its own into its terminal. That covers Relay notices, background job notices, Notebook notices, wake-ups and messages from other agents. Each one would start a turn that fails at once, and the notice would be lost.</p>
<p>The input is kept. After the check at the reset time shows that the limit is gone, it is delivered in order. The Activity tray shows how many messages are held and until when.</p>
<p>What you type yourself is never held, and neither is the check at the reset time. A workspace can set its own value in its menu, under "Rights and protections". On by default. Only a person can turn it off.</p>
HTML,
    'confirm-close-busy' => <<<'HTML'
<p>On: Close asks "Close it anyway?" when the agent of a workspace is working. Off: Close stops the agent at once. On by default.</p>
<p>After any close, an Undo notice stays for a few seconds. Undo opens the workspace again with its conversation. A sub-agent workspace has no Undo.</p>
HTML,
    'auto-update-script-agents' => <<<'HTML'
<p>Some agents install with a script that the vendor writes, for example Antigravity, Grok and Kimi Code. That script runs as root.</p>
<p>Off: an automatic install does not run such a script. Today the only automatic install is the repair of a lost agent. A person installs or upgrades these agents in the Agent Store. On: an automatic install may run the script, and only when its fingerprint (SHA-256) is the one recorded at the last install. Off by default.</p>
<p>The version check still shows that an update exists when this is Off.</p>
HTML,
    'guard-shell' => <<<'HTML'
<p>On: the shell of a workspace refuses commands such as find, grep -r and du over the share filesystem or a network mount. The agent gets the reason and the pool path to use. Off: the shell runs those commands. On by default.</p>
HTML,
    'guard-hooks' => <<<'HTML'
<p>On: the agent's own tools (Claude Code, OpenCode and OpenCode 2) refuse the same recursive reads before they run. Off: those tools run them. On by default.</p>
HTML,
    'guard-view-helpers' => <<<'HTML'
<p>On: a helper workspace sees an empty /mnt/user and no network mounts. Only its own folder and the paths its task names are there. Off: a helper sees the whole disk like its parent. On by default.</p>
HTML,
    'guard-view-parents' => <<<'HTML'
<p>The same hidden view for a workspace that you started yourself. Off by default, because these workspaces often need the whole disk. Turn it on to lock one down.</p>
HTML,
    'guard-view-ssh' => <<<'HTML'
<p>On: the hidden view has no ssh keys, so the agent cannot ssh to this server or to another host. Off: the keys stay visible. This applies only to a workspace with the hidden view. On by default.</p>
HTML,
    'guard-view-docker' => <<<'HTML'
<p>On: the docker command in the hidden view refuses some options. It refuses a mount of a share, / or /mnt. It refuses a mount of the Docker socket. It refuses these options: --privileged, --cap-add, --device, --security-opt, --pid=host, --userns=host, --ipc=host and --uts=host. Off: docker accepts all of them. This applies only to a workspace with the hidden view. On by default.</p>
<p>This checks the text of the docker command. A program that talks to the Docker socket directly goes around it. The Docker server can then start a container with more power than the workspace has. Only a restricted run closes this.</p>
HTML,
    'guard-view-caps' => <<<'HTML'
<p>On: the hidden view drops the admin powers that could undo it or reach past it. These are: mounts, other processes, kernel modules, direct disk reads, new devices, restart, the clock and the network set-up. It blocks new privileges. It also keeps the boot disk (/boot), the cron folders and the web folder of the server (/usr/local/emhttp) read-only. Off: the powers stay and these four folders stay writable. The plugin's own folder on the boot disk is read-only in every hidden view, with this setting On or Off. Only its data folders stay writable. This applies only to a workspace with the hidden view. On by default.</p>
<p>The workspace is still root. It can still stop programs, and it can still change the plugin's data files (the data sub-folder on the boot disk). It can no longer add a new file to the plugin's folder on the boot disk. The next start ignores a change that it makes to its own protections. Only a restricted run is a real boundary.</p>
HTML,
    'guard-view-pidns' => <<<'HTML'
<p>On: the hidden view has its own list of running programs. An agent in the view sees and stops only the programs of its own workspace. It cannot read the secrets in the environment of a program in another workspace. It cannot stop a program of the server. The view also hides the terminal sessions of the other workspaces. It hides the web-terminal sockets of all workspaces, also those made later. An agent in the view then cannot read the screen of another workspace or type into it. With this setting On, the view always drops the powers to mount and to trace programs, also when Drop admin powers is Off. Off: the view shows every program of the server, as before. This applies to every workspace with a hidden view. On by default. A change takes effect at the next start of the workspace.</p>
<p>This stops a careless or honest agent. It is not a wall against a determined agent that is root in the view. Older ways to reach the server as root stay open for now. Examples are the web server sockets, the disk device files and the Docker server. They are tracked in issue #1146 (https://forgejo.johnpwhite.com/unraid/unraid-plg-aicliagents/issues/1146). Only a restricted run is a real boundary. The docker check is not a boundary.</p>
HTML,
    'guard-view-parent-checkout' => <<<'HTML'
<p>On: a helper workspace that works in a git worktree cannot write to the checkout of its parent project. The checkout is read-only in the hidden view. Two parts stay writable: the helper's own worktree folder and the .git folder of the repository, because git needs both to commit. Off: the helper can write to the whole parent checkout, also by mistake (for example through a path one level up). This applies only to a workspace with the hidden view. On by default.</p>
<p>A workspace is still root, so this stops mistakes and not a determined agent.</p>
HTML,
    'guard-allow-git-index' => <<<'HTML'
<p>On: the share guard lets two read-only git commands run on a work tree that sits on a share: <code>git ls-files</code> and <code>git grep</code>. They read the list of tracked files (the git index) and the files on that list. They do not walk the whole folder. Off: the guard refuses both on a share, as it refuses other walks. Two uses stay refused with this On: <code>git ls-files --others</code> and <code>git grep --no-index</code> or <code>--untracked</code>, because those walk the folder. One workspace can have its own choice in its menu, Protections. Only a person can turn this On again. On by default.</p>
HTML,
    'guard-hide-credentials' => <<<'HTML'
<p>On: a sub-agent's private view of the shared home hides the existing credentials. These are Git credentials, GitHub and Forgejo settings, SSH keys, Docker and cloud credentials, and the plugin's secrets folder. A task cannot ask for these paths to be shown. This works when the hidden share view is Off. Missing paths stay missing. If the plugin cannot hide an existing path, the sub-agent does not start. On by default for helper workspaces.</p>
<p>The git login file moves into the folder .aicli-credentials when a protected helper starts. The old path becomes a link, so git still finds the login. The helper cannot see the folder, even after git saves a new login.</p>
<p>Limit: a program that rewrites another masked credential file, such as .netrc or the Docker login, removes its mask for helpers that are already running. Restart the helper after such a login.</p>
HTML,
    'guard-helper-secrets' => <<<'HTML'
<p>On: a helper workspace that an agent starts gets no shared secret from the vault. It also gets no general variable whose name or value looks like a secret (for example a name with TOKEN, PASSWORD or API_KEY). The agent that starts the helper may name the vault secrets that the helper needs. It may name only secrets that it has itself, and each grant is written to the Activity log. Inside the helper's private view, the vault file and the secrets folder show only the allowed names. Off: a new helper gets the same secrets as every other workspace. On by default for helpers made from this version on. An older helper keeps its secrets until a person turns this On for it in its Rights and protections.</p>
<p>Some helpers are not filtered by default. A helper is not filtered when it runs the same agent and provider as its parent. An example is a Claude Code helper of a Claude Code workspace, with no other model. Such a helper sees what its parent sees. A helper on another agent is filtered. A helper that names a model on an agent with many providers, such as OpenCode, is also filtered. To filter one helper anyway, set On in its Share protections.</p>
<p>A helper is still root, so this stops an honest agent from holding a token it was not given. It does not stop a determined one. Only a restricted run is a real boundary.</p>
HTML,
    'hub-secret-launcher' => <<<'HTML'
<p>On: a Config Hub server that uses a secret from Secrets starts through the plugin. The settings file of the agent holds no secret value. The plugin reads the secret when the server starts and gives it only to that server. A remote server that needs a secret header also runs through the plugin, which passes its messages on. A helper that shares the home cannot read the secret from the file.</p>
<p>Off: the secret is written into the settings file, as in older versions. Every workspace that shares the home can read it. A server without a secret is not affected by this setting.</p>
<p>A server that runs as a user other than root does not get the secret, because only root can read the vault.</p>
HTML,
    'screen-read' => <<<'HTML'
<p>Whether an agent in one workspace may read the screen of another workspace. Off stops it for every workspace. One workspace can have its own choice in its menu, Agent rights and limits.</p>
HTML,
    'screen-type' => <<<'HTML'
<p>Whether an agent may type into another workspace. An agent may type only into its own workspace and the sub-agents it started. Off stops the second kind too. One workspace can have its own choice in its menu.</p>
HTML,
    'guard-extra' => <<<'HTML'
<p>The share guard protects /mnt/user, /mnt/user0, /mnt/remotes and network mounts. Add more folders here, one on each line, for example a slow mount under /mnt/disks. An agent cannot change this list.</p>
HTML,
    'guard-ignore' => <<<'HTML'
<p>Folders that the share guard leaves alone, one on each line. Use it for a small, safe share, so you do not turn a whole protection off. Only a person edits this list.</p>
HTML,
    'graduated-retention' => <<<'HTML'
<p>After Convert to plain folders, the old layers stay for this many days and then go. Remove at once frees the space soonest and leaves no way back.</p>
HTML,
    'relay-retention' => <<<'HTML'
<p>The plugin removes Relay messages that are older than this. A message that nobody read yet stays. Always keeps every message.</p>
HTML,
    'speech-quiet' => <<<'HTML'
<p>Write the hours as 22:00-07:00. In these hours a message that an agent would speak goes to voice mail and is not spoken, on every device. Leave it empty for no quiet hours.</p>
<p>When Voice mail is off, such a message is not kept. The agent is told that nobody hears it.</p>
HTML,
    'speech-max' => <<<'HTML'
<p>The most characters of one spoken message. A longer message is cut. The number is 100 to 2000.</p>
HTML,
    'spawn-max-minutes' => <<<'HTML'
<p>A time limit for every sub-agent. 0 means no limit. An agent can ask for a shorter limit when it starts a sub-agent, never a longer one.</p>
HTML,
    'spawn-on-timeout' => <<<'HTML'
<p>What happens when a sub-agent passes its time limit without a report. The default only tells its parent. Stop closes its session and keeps the workspace. Close removes it and keeps its worktree.</p>
HTML,
    'spawn-allowed-agents' => <<<'HTML'
<p>Write the ids of the agents that may run as sub-agents, separated by commas. Leave it empty to allow every installed agent.</p>
HTML,
    'spawn-allow-nested' => <<<'HTML'
<p>With On, a sub-agent of a top-level workspace may start its own sub-agents. It is one more level and no more.</p>
HTML,
    'spawn-enabled' => <<<'HTML'
<p>Lets an agent start a sub-agent workspace with one tool call. The sub-agent gets its own folder, task and agent. Each start shows in the Activity tray and names the agent that asked. Off by default. An agent can still start a workspace that already exists when this is off.</p>
HTML,
    'move-enabled' => <<<'HTML'
<p>Lets a person move a workspace to another Unraid server. The sub-agents and the project folder move with it. The other server must run this plugin and be linked to this one. On by default.</p>
<p>When it is off, this server starts no move. It also refuses every move request from a linked box.</p>
<p>A linked box can move a workspace here only after you turn on <b>Receive moved workspaces</b> for that box. Find it under Agent Relay, Linked boxes, Permissions. An agent cannot change either setting.</p>
HTML,
    'move-carry-history' => <<<'HTML'
<p>When a workspace moves to another server, its chat history moves with it, so the agent resumes the same conversation there. On by default.</p>
<p>When it is off, the workspace arrives with no history. The agent gets a hand-over note and starts a new conversation. An agent that keeps its history in a database needs the same agent version on both servers. An agent cannot change this setting.</p>
HTML,
    'move-keep-days' => <<<'HTML'
<p>After a workspace moves to another server, this server keeps a copy for this many days. Roll back uses it. After that time the plugin removes the copy. The default is 14. The range is 1 to 90.</p>
<p>The move dialog shows this number for each move, and you can change it there for that move only.</p>
HTML,
    'move-bandwidth' => <<<'HTML'
<p>The most data per second that a move sends to the other server, in MB. 0 means no limit, and it is the default. Use a limit when the move must not slow the network for other work.</p>
<p>An agent cannot change this setting.</p>
HTML,
    'human-display-name' => <<<'HTML'
<p>The name that follows your Unraid login in the Activity tray, the event list and the log. For example, "root (John)". The login always shows, so this name only adds to it. Leave it empty to show the login only.</p>
HTML,
    'spawn-caps' => <<<'HTML'
<p>The most sub-agents that run at the same time: for one workspace, for one agent kind, and on the whole server. A start above a limit is refused. The defaults are 8 per workspace, 8 per agent kind and 16 in total. The first two limits are 1 to 10, and the total is 1 to 20.</p>
HTML,
    'spawn-close-wait' => <<<'HTML'
<p>After a sub-agent reports its result, the plugin closes it when its screen is idle. Some sub-agents keep a busy screen, for example when a background shell runs. This is the longest wait, in minutes, before the plugin closes the sub-agent anyway. The close is the normal graceful close. The default is 10. The range is 1 to 120. A background shell that OpenCode 2 lists in its footer does not count as busy, so the sub-agent closes at once.</p>
HTML,
    'spawn-close-force' => <<<'HTML'
<p>The hard limit for a sub-agent that has reported its result. When it is still open this many minutes after its report, the plugin closes it anyway. This holds even when its screen looks busy or a close failed. The limit is never shorter than the setting "Close a reported sub-agent after". A sub-agent with no close mark is closed after 2 minutes at the earliest, so a limit below 2 minutes cannot act sooner for it. A close that is busy because you start or restart the workspace is not forced. The event list shows the reason (workspace.autoclose_forced).</p>
HTML,
    'spawn-unattended' => <<<'HTML'
<p>Lets a sub-agent run without asking you for permission, for example Codex without its sandbox. This works only in a worktree that the plugin made. Off by default, because it lowers the protection of the agent.</p>
HTML,
    'spawn-command-level' => <<<'HTML'
<p>What a parent workspace may send its own sub-agents as a command without asking you. A command is a line that the sub-agent's agent runs itself, for example <code>/models Free Models Router</code>. An answer to a question on the sub-agent's screen is also a command. Normal messages from a parent never ask.</p>
<ul><li><b>All</b>: every command is typed at once.</li>
<li><b>Safe commands only</b> (recommended): three kinds of command are typed at once. A model or effort switch: <code>/models</code>, <code>/model</code>, <code>/effort</code>. A view that only reads: <code>/help</code>, <code>/status</code>, <code>/usage</code>, <code>/cost</code>, <code>/context</code>. The answer "trust" to the folder question of Muse Code, Codex or Claude Code, for a folder that the plugin made. Every other command asks you in the Activity tray.</li>
<li><b>Ask every time</b>: every command asks you, unless you chose Always allow for it before.</li>
<li><b>None</b>: every command is refused at once.</li></ul>
<p>A workspace can have its own choice in its menu, Rights and protections; it covers every sub-agent it starts. A sub-agent that starts its own sub-agents never gets more than its parent. Only a person can change it, on this page or in the workspace menu.</p>
HTML,
    'notebook-enabled' => <<<'HTML'
<p>The Notebook is the drawer beside the terminal where an agent puts pages for you. Off hides the drawer and refuses the tools. Nothing is deleted.</p>
HTML,
    'wiki-page' => <<<'HTML'
<p>Adds a Wiki item to Unraid's top menu, where you read and edit a project's Notebook without a terminal. Reload the page to see it.</p>
HTML,
    'notebook-auto-open' => <<<'HTML'
<p>When an agent adds a page and asks you to look, the drawer opens by itself. With No, the Notebook button only shows a badge.</p>
HTML,
    'notebook-folder' => <<<'HTML'
<p>The folder inside each project that holds its Notebook. Letters, digits, dot, dash and underscore, up to 40 characters, not "assets". Changing it does not move an existing Notebook.</p>
HTML,
    'notebook-prod-secrets' => <<<'HTML'
<p>A secret on a connection card goes to the private secret store of the plugin, never to the page. The store is a file on the boot disk that only root can read. It is not encrypted. With "Refuse", a value that looks like a live production key is turned away.</p>
HTML,
    'notebook-notify-agent' => <<<'HTML'
<p>When you answer a question, finish a checklist, add a comment or save a login, the plugin types one short line into the workspace. The agent can then read it. The line never holds your answer. A busy agent is not interrupted.</p>
HTML,
    'notebook-change-notices' => <<<'HTML'
<p>Chooses which changes an agent makes in the Notebook tell you about it. "All changes" shows the banner, the label on the Notebook tab and the spoken notice for every new or changed page. "Only items that need me" does that only for a question, a form or a page marked as needing you. "None" shows no notice at all and opens nothing by itself. The list still updates and still marks new pages. The agent still hears your answers: that is the setting above.</p>
HTML,
    'notebook-spoken-notice' => <<<'HTML'
<p>Needs Agent voice to be on. Speaks one short sentence when an agent adds a page that waits for you.</p>
HTML,
    'notebook-quiet-hours' => <<<'HTML'
<p>No Notebook notice is spoken in these hours, in the server's local time. The window may cross midnight. Leave it empty for none. Write it as HH:MM-HH:MM, for example 22:00-07:00.</p>
HTML,
    'notebook-draft-expiry-enabled' => <<<'HTML'
<p>With On, a page in the Working area that has been idle for the number of days below moves to the Archive. With Off, no page moves by itself. Nothing is ever deleted. On by default.</p>
HTML,
    'notebook-saved-searches-enabled' => <<<'HTML'
<p>With On, you can save a search in a notebook and run it again with one click. With Off, the saved-search tools refuse and the saved list is hidden. The saved searches are kept. On by default.</p>
HTML,
    'notebook-share-enabled' => <<<'HTML'
<p>With On, you and your agents can copy a page into another workspace's notebook. The copy shows where it came from and warns when the source changed. With Off, sharing refuses. On by default.</p>
HTML,
    'notebook-history-diff-enabled' => <<<'HTML'
<p>With On, the history of a page can show the difference between any two saved versions. With Off, only the plain list of versions shows. On by default.</p>
HTML,
    'notebook-draft-expiry' => <<<'HTML'
<p>A page in the Working area that nobody has touched for this many days moves to the Archive by itself. Nothing is deleted: you can restore the page. Pinned, kept and locked pages never move. 0 turns it off. A notebook can set its own choice in the Notebook drawer. Default 14.</p>
HTML,
    'notebook-preview-mode' => <<<'HTML'
<p>Chooses which addresses a link card in the Notebook may show and check. "Own network and the list" allows your own network, this server and .local names, plus the hosts in the allow-list. "Only the list" allows only the hosts you list. "Off" shows no web previews. A notebook can set its own choice in the Notebook drawer.</p>
HTML,
    'notebook-preview-allow' => <<<'HTML'
<p>Extra hosts a link card may show. Write host names, *.example.com, IP addresses or ranges like 10.1.0.0/16, separated by commas. A wrong entry is not saved.</p>
HTML,
    'notebook-journal' => <<<'HTML'
<p>With On, an agent may add short "what I did and why" lines to a page called Agent journal. The page keeps the newest 500 lines. Older lines move to the archive. Off by default.</p>
HTML,
    'relay-enabled' => <<<'HTML'
<p>Lets workspaces send messages and requests to each other through the Relay. Off stops the Relay tools, the Relay notices and the background work of the Relay. Nothing is deleted. The remote access and linked box switches are on the Agent Relay tab.</p>
HTML,
    'hub-enabled' => <<<'HTML'
<p>Lets the Config Hub write your own servers, instructions, skills and commands into each agent. Off withdraws them from the agent files at the next start. Your saved Hub content stays. The servers of the plugin itself keep their own switches.</p>
HTML,
    'dictation-enabled' => <<<'HTML'
<p>Lets you speak to a workspace from the microphone icon. Off hides the microphone and refuses the transcription requests. Your server settings stay.</p>
HTML,
    'voicemail-enabled' => <<<'HTML'
<p>Keeps each spoken message so you can hear it later. Off keeps no new message, and a workspace that sent its speech to voice mail speaks it again. Kept messages stay.</p>
HTML,
    'autocontinue-patterns-enabled' => <<<'HTML'
<p>Uses the screen texts that you added to start an automatic continue or a quota wait. Off uses only the built-in texts. Your patterns stay and the pattern list is hidden.</p>
HTML,
    'scheduled-continue-enabled' => <<<'HTML'
<p>Lets the plugin wake an agent at a time that you or the agent set: it tells the agent to continue. Off sends nothing and refuses new wake-ups. Saved wake-ups stay.</p>
HTML,
    'quota-detection-enabled' => <<<'HTML'
<p>Lets the plugin read each running terminal for a usage limit message, and set a wake-up for the reset time. Off stops the reading.</p>
HTML,
    'ssh-links-enabled' => <<<'HTML'
<p>Lets you connect to a workspace terminal from your own computer with an ssh key. Off hides the ssh link and refuses new keys. Saved keys are not removed.</p>
HTML,
    'file-editor-enabled' => <<<'HTML'
<p>Lets you open a file from a terminal link or the file list, and edit it. Off refuses the file editor and hides its buttons.</p>
HTML,
    'webchat-enabled' => <<<'HTML'
<p>Lets you open a workspace as a chat page that works well on a phone. Choose <b>Open chat</b> in the workspace menu. Off hides Open chat and refuses the chat page. Messages that wait in the chat queue are kept and are not typed while it is off.</p>
HTML,
    'workspace-default-view' => <<<'HTML'
<p>What you see first when you open the page. It needs Chat view: when Chat view is Off, the page opens in the terminal. You can change the view at any time with the button in the top line, and it then stays while you switch between workspaces. A change shows when you load the page again.</p>
HTML,
    'chat-theme' => <<<'HTML'
<p>The colours of the chat page, for every workspace on this server. Follow Unraid uses the colours of your Unraid theme. You can also choose a ready profile, or make your own with Edit profiles. A workspace can have its own theme: open its chat, then More, then Theme. The terminal keeps its own colours.</p>
HTML,
    'low-memory-protect' => <<<'HTML'
<p>A server with no free memory stops answering, and then only a restart helps. With On, an agent cannot start a sub-agent while memory is low. Workspaces that wait for the end of a usage limit go on one by one, yours first. After a server start, workspaces that start by themselves wait too. When you start one yourself, you are asked first. What waits goes on by itself when memory is free. The Activity tray shows it. The plugin never closes a workspace for this.</p>
HTML,
    'low-memory-keep' => <<<'HTML'
<p>Memory is low when less than this part of the server memory is free. It is always at least 1 GB. When more than a quarter of the memory is swapped to disk, the plugin keeps twice as much.</p>
HTML,
    'new-workspace-layout' => <<<'HTML'
<p>How the New workspace window asks for a folder, an agent and a conversation. Wizard asks one question on each screen. One page shows all choices at once. Both can do the same things. A change shows when you load the page again.</p>
HTML,
    'phone-full-screen' => <<<'HTML'
<p>A phone opens a workspace over the Unraid menus, so the screen is all for the workspace. This works with Chat view on and with Chat view off. The top line of a workspace has a button that goes back to the Unraid page and forward again. Each phone remembers its own choice. A desktop or a tablet always starts in the Unraid page.</p>
HTML,
    'archive-rule-when' => <<<'HTML'
<p>Moves conversations that nobody used for a long time to the <b>Folder for moved sessions</b>. Choose that folder first. The plugin copies each file, checks the copy and then removes the original.</p>
<p>Never moved: the conversation of a workspace in your list or of a favourite, and one that is in use.</p>
<p>When this is on, an agent or a script may start a run without a new approval. It cannot change the folder or the age.</p>
<p>Codex and OpenCode 2 also keep conversations in a database. The plugin takes the old ones out with the commands of the agent. The database gets smaller when all workspaces of that agent have stopped. OpenCode, Kilo Code and Goose are not included.</p>
HTML,
    'archive-rule-days' => <<<'HTML'
<p>A conversation goes to the archive when nothing in it changed for this many days.</p>
HTML,
    'when-stopped-ask' => <<<'HTML'
<p>Some tasks need all workspaces of one agent closed, for example to make the storage of old conversations smaller. Such a task waits until you close them, or until the server starts again.</p>
<p><b>Ask me</b>: when a task waits for a day, the Activity tray asks if the plugin may restart these workspaces. Nothing closes before you approve.</p>
<p><b>At night, when idle</b>: the plugin does this between 3 and 6 without a question. It waits until no workspace of that agent works. The workspaces open again with the same conversation.</p>
<p><b>Never</b>: the plugin does not ask. The task waits as long as needed.</p>
<p>A workspace can have its own choice: its <b>…</b> menu, <b>Rights and protections</b>, <b>Agent rights and limits…</b>. The strictest choice of the workspaces of that agent counts.</p>
HTML,
    'when-stopped-first' => <<<'HTML'
<p><b>On</b>: after a start of the server, waiting tasks run first. Only the workspaces that a task needs closed wait for it, a few minutes for each task. All others start at once.</p>
<p><b>Off</b>: all workspaces start at once. The tasks wait for the next time that the agent has stopped.</p>
HTML,
    'phone-bottom-space' => <<<'HTML'
<p>An iPhone has round corners and a bar at the bottom of the screen. They cover the last line when you start the page from the Home Screen in full screen. This setting keeps a free strip there. With the keyboard open there is no strip. It changes nothing in Safari, on a tablet or on an iPhone with a Home button.</p>
<p>The change shows after you load the page again.</p>
HTML,
    'upload-enabled' => <<<'HTML'
<p>Lets you send a file to a workspace, or paste an image into it. Off refuses uploads and hides the upload buttons. The size limit is in General.</p>
HTML,
    'favourites-enabled' => <<<'HTML'
<p>Lets you save a workspace setup as a favourite and start it with one click. Off hides favourites and refuses the favourite tools. Saved favourites stay.</p>
HTML,
    'workspace-bundle-enabled' => <<<'HTML'
<p>Lets you export a workspace to a file and import it on another server. Off hides both buttons and refuses the requests.</p>
HTML,
    'backup-enabled' => <<<'HTML'
<p>Lets you copy a home to a backup target, by hand or on a schedule. Off removes the schedules and refuses new backups and restores. Saved snapshots stay.</p>
HTML,
    'boot-cleanup-enabled' => <<<'HTML'
<p>Lets you measure the boot disk and archive or remove old agent data. Off hides the Boot disk space card and refuses the clean-up requests and tools.</p>
HTML,
    'health-checks-enabled' => <<<'HTML'
<p>Runs the health check of the plugin on its schedule, and shows the health chip. Off removes the schedule and the chip, and sends no health notice.</p>
HTML,
    'version-checks-enabled' => <<<'HTML'
<p>Lets the plugin ask the registries for new agent versions, on a schedule and when you press Check. Off removes the schedule and refuses the checks.</p>
HTML,
    'welcome-guide-enabled' => <<<'HTML'
<p>Shows the welcome guide to a person who opens the plugin for the first time. Off never shows it.</p>
HTML,
    'background-jobs' => <<<'HTML'
<p>Turns the background-job tools on or off for every workspace. When off, no agent can start a new job and jobs that are already running finish on their own. On by default.</p>
HTML,
    'background-jobs-max-total' => <<<'HTML'
<p>The most background jobs that can run at once on this server, across all workspaces. Default 16. Set lower to keep room for other work.</p>
HTML,
    'background-jobs-max-per-workspace' => <<<'HTML'
<p>The most background jobs one workspace may run at once. Default 4. Keeps one workspace from using the whole server limit.</p>
HTML,
    'background-jobs-default-timeout' => <<<'HTML'
<p>The time limit a job gets when the agent does not ask for one, in minutes. Default 30 minutes.</p>
HTML,
    'background-jobs-max-timeout' => <<<'HTML'
<p>The longest time any job may run, in minutes. An agent can only choose a shorter time, never a longer one. Default 120 minutes. Set 0 for no maximum.</p>
HTML,
    'background-jobs-max-log-bytes' => <<<'HTML'
<p>The most output one job may keep, in bytes. A noisy job stops growing at this size. Default 20 MiB. Set 0 to keep no output.</p>
HTML,
    'background-jobs-retention-days' => <<<'HTML'
<p>Old job records and logs are removed after this many days. Default 7 days. Set 0 to keep them.</p>
HTML,
    'background-jobs-notice-interval' => <<<'HTML'
<p>The shortest time between two notices about matching output lines, in seconds. Default 30 seconds. Set 0 for no rate limit.</p>
HTML,
    'background-jobs-max-regex-chars' => <<<'HTML'
<p>The most characters one output pattern may have. Default 256 characters. The validator still rejects unsafe syntax.</p>
HTML,
    'background-jobs-regex-budget' => <<<'HTML'
<p>The most milliseconds the plugin may spend checking one output line against the pattern. Default 10 ms.</p>
HTML,
    'background-jobs-stop-at-log-cap' => <<<'HTML'
<p>On: stop a job when its log reaches the size limit. Off: the job keeps running and new output is not saved. Off by default.</p>
HTML,
    'background-jobs-stop-on-close' => <<<'HTML'
<p>On: stop the jobs of a workspace when you close it, so a closed workspace leaves nothing running. Off: jobs keep going. On by default.</p>
HTML,
    'background-jobs-block-finish' => <<<'HTML'
<p>On: an agent cannot say its task is done while one of its jobs is still running. It reads or stops the job first. Off: the agent can finish at once, even while jobs run. On by default.</p>
HTML,
    'background-jobs-parent-notices' => <<<'HTML'
<p>On: a child workspace may ask for one short Relay notice to its parent when a job reaches a condition. The notice carries only safe status data. Off by default.</p>
HTML,
    'background-jobs-voice-notices' => <<<'HTML'
<p>On: the plugin speaks one short completion notice for a job that finishes. It respects the quiet hours. Off by default.</p>
HTML,
    'background-jobs-quote-line' => <<<'HTML'
<p>On: when a job notices a matching output line, the notice may quote one redacted line of up to 200 characters. Exit and quiet notices never quote output. On by default.</p>
HTML,
    'background-jobs-ci-enabled' => <<<'HTML'
<p>On: a helper workspace without an SSH key may ask its parent to run one of the allowed CI stages in its own worktree. Off: the helper cannot ask. Off by default.</p>
HTML,
    'background-jobs-ci-lock-deadline' => <<<'HTML'
<p>The most minutes a queued CI job waits for another CI run on this plugin to finish. Default 30 minutes.</p>
HTML,
    'codex-remote-switch' => <<<'HTML'
<p>Off stops the Codex app-server for the phone and refuses every phone command. On lets the ChatGPT mobile app (tested on iPhone; Android not tested yet) direct Codex on this server, with the permissions of the plugin user. Codex may have full file access and asks for approval on request. For a shared live session, the phone can view an approval request, but only the terminal can approve or reject it.</p>
HTML,
    'codex-remote-label' => <<<'HTML'
<p>The device name for the phone or tablet. It shows in the Activity tray, so you can see which device did what. For example: phone or laptop.</p>
HTML,
    'codex-remote-add-device' => <<<'HTML'
<p>Creates a key pair for one phone, installs the public half with its limits and shows the private half once. The private key is shown in a dialog and is not kept by the plugin.</p>
HTML,
    'codex-remote-show' => <<<'HTML'
<p>Shows Codex workspaces in ChatGPT Remote. On shows workspaces in the phone app; Off hides them.</p>
HTML,
    'codex-remote-restrict' => <<<'HTML'
<p>Block extra SSH channels for Remote keys (no PTY, agent, X11 or port forwarding). When on, a phone key cannot open a terminal, forward ports or use your agent. The key still runs only the Codex commands.</p>
HTML,
    'codex-remote-ippin' => <<<'HTML'
<p>Restrict Remote keys to an IP address. When on, a key works only from the address or range that you type. Use it when your phone has a fixed address.</p>
HTML,
    'codex-remote-ipaddr' => <<<'HTML'
<p>Address or range, for example 192.168.1.0/24. Leave empty to allow any address.</p>
HTML,
    'codex-remote-workspace-show' => <<<'HTML'
<p>Show in ChatGPT Remote for this workspace. Use server default follows the server setting. On always shows it; Off always hides it.</p>
HTML,
    'codex-remote-device-restrict' => <<<'HTML'
<p>Extra SSH channels blocked, for this device key only. Use server default follows the server setting "Block extra SSH channels for Remote keys". On blocks a terminal, port forwarding and agent forwarding for this key; Off allows them. The key still runs only the Codex commands.</p>
HTML,
    'codex-remote-device-address' => <<<'HTML'
<p>Address, for this device key only. Use server default follows the server setting "Restrict Remote keys to an IP address". On lets the key work only from the address or range in the box next to it (for example 192.168.1.0/24); Off allows any address.</p>
HTML,
    'secret-request-enabled' => <<<'HTML'
<p>Lets an agent ask you for a token or password. You see the request in the Activity tray and in the Notebook of that workspace, and you decide. The agent never gets a value that you do not save. On by default.</p>
<p>When it is off, the agent gets the answer "This workspace may not ask for secrets." A request that is open now stays open. You can change this for one workspace in its menu, under "Agent rights and limits". An agent cannot change this setting.</p>
HTML,
    'chat-permission-answers' => <<<'HTML'
<p>On by default. When an agent asks for permission, the chat shows a card with the command or the file, and you answer Yes or No there. This works for Claude Code, Codex and agents in chat mode. Claude Code shows its question in the terminal at the same time, and the first answer counts. The chat has no "always allow". With Off, the card shows the question only, and you answer in the terminal. You can set a choice for one workspace in Rights and protections. The choice applies at once. An agent can turn it Off, but only you can turn it On.</p>
HTML,
    'chat-allow-stop' => <<<'HTML'
<p>On by default. On shows a Stop button on the chat page. It presses Esc in the agent, only while the agent works on its own turn. It never answers a question of the agent. You can set a choice for one workspace in Rights and protections. An agent can turn it Off, but only you can turn it On.</p>
HTML,
    'chat-confirm-stop' => <<<'HTML'
<p>On by default. On asks you once before Stop is sent from the chat page. Turn it Off to stop at one tap. You can set a choice for one workspace in Rights and protections. An agent can turn it On, but only you can turn it Off.</p>
HTML,
    'chat-allow-model' => <<<'HTML'
<p>On by default. On lets you change the model and the effort of an agent from the chat page, for the agents that support it. Other agents show the model and say how to change it in the terminal. You can set a choice for one workspace in Rights and protections. An agent can turn it Off, but only you can turn it On.</p>
HTML,
    'chat-hide-secrets' => <<<'HTML'
<p>What the chat replaces by [hidden]. Nothing shows the same text as the terminal, so a picture of your screen can then show a password. Saved secrets and known key formats hides the values that you saved in the plugin, and keys of known providers such as GitHub or OpenAI. Everything that looks like a key also hides long random text, for example a check sum. You can set a choice for one workspace in its menu. What an agent reads from another workspace stays hidden in each case.</p>
HTML,
    'chat-command-level' => <<<'HTML'
<p>Sets which commands that start with a slash you may send from the chat page. All sends every command. Safe commands only sends a model switch or a read-only view. None sends no command. You can set a choice for one workspace in its menu. An agent can make the choice stricter, but only you can allow more.</p>
HTML,
    'chat-send-mode' => <<<'HTML'
<p>Send at once is the default. A message that you write in the chat goes to the agent at once, also while it works. The agent reads it at its next step, as when you type in the terminal. All waiting messages go, in the order you wrote them. This works for Claude Code, Codex and OpenCode 2.</p>
<p>Wait until the agent is ready keeps each message until the agent ends its turn. A waiting message then has the buttons Send now, Edit and Cancel. Send now sends that one message while the agent works.</p>
<p>A message always waits while the agent asks a question, after a Stop, at a usage limit, and when the conversation changed. A message that starts with a slash always waits for a ready agent. Every other agent waits too. You can set a choice for one workspace in Rights and protections. An agent can choose Wait, but only you can choose Send at once.</p>
HTML,
    'chat-confirm-commands' => <<<'HTML'
<p>On by default. On asks you before a command that clears, ends or replaces a conversation, for example /clear or /exit, is sent from the chat page. Turn it Off to send these commands with no question. You can set a choice for one workspace in Rights and protections.</p>
HTML,
    'chat-claude-events' => <<<'HTML'
<p>On by default. On lets the plugin add hooks to Claude Code in a new workspace. Then the chat can show what the agent does now, for example that it runs a tool. The hooks send events to this server only. Off keeps the chat on the terminal screen. The choice applies when a workspace starts. An agent can turn it Off, but only you can turn it On.</p>
HTML,
    'chat-activity-output' => <<<'HTML'
<p>On by default. On lets the chat show masked tool details, including command output, after you open a row. Off hides command output. The short command and file names on activity rows stay visible. Known secrets are masked, but the mask cannot find every secret. You can set a choice for one workspace in Rights and protections. An agent can turn it Off, but only you can turn it On.</p>
HTML,
    'chat-activity-thoughts' => <<<'HTML'
<p>On by default. On lets the chat show masked thoughts after you open a thought row. Off keeps thought text out of the chat history reply. You can set a choice for one workspace in Rights and protections. An agent can turn it Off, but only you can turn it On.</p>
HTML,
    'chat-pictures' => <<<'HTML'
<p>On by default. On shows the pictures that you gave to the agent, inside the chat. Off shows a line of text instead. The choice applies at once. An agent can turn it Off, but only you can turn it On.</p>
HTML,
    'chat-picture-files' => <<<'HTML'
<p>On by default. Some agents record only the name of a picture file. On lets the chat read that file, but only inside the workspace folder. The chat never reads links, hidden folders or secret folders. Off shows a line of text instead. An agent can turn it Off, but only you can turn it On.</p>
HTML,
    'chat-agent-pictures' => <<<'HTML'
<p>On by default. On shows pictures that the agent read or made, for example a screenshot. Such a picture can show a password. The plugin cannot find text inside a picture, so it cannot hide it. Off shows a line of text instead. An agent can turn it Off, but only you can turn it On.</p>
HTML,
    'chat-question-answers' => <<<'HTML'
<p>On by default. On: the chat shows a question of the agent with its choices, and sends your answer. Off: the chat shows the question only, and you answer in the terminal. A permission request has its own setting. This applies at once. You can set a choice for one workspace in Rights and protections. An agent can turn it Off, but only you can turn it On.</p>
HTML,
    'chat-allow-files' => <<<'HTML'
<p>On by default. On: you can add pictures and files to a chat message. They are saved in the folder chat-files of the workspace, and the agent can read them. A photo can hold the place where it was taken. Off: the chat sends text only. This applies at once. The switch Upload in Workspace tools wins: when it is Off, this is Off too. You can set a choice for one workspace in Rights and protections. An agent can turn it Off, but only you can turn it On.</p>
HTML,
    'chat-files-keep-days' => <<<'HTML'
<p>Files that you sent from the chat stay in the folder chat-files of the workspace. Choose a time to remove them by themselves. An agent may still need an old file, so the default is Never. Files that you added and did not send are removed after 24 hours. Only you can change this setting. It is the same for every workspace.</p>
HTML,
    'chat-engine-default' => <<<'HTML'
<p>Chooses how an agent runs by default. Terminal runs the agent in the terminal, as before. Chat mode (ACP) runs the agent for the chat page only, on the same conversation. Chat mode works only for agents that the plugin has checked. It needs Allow permission answers from chat, because the terminal cannot answer questions then. To switch one running workspace, use Chat engine in its menu. Only you can change this setting. An agent cannot.</p>
HTML,
    'secret-mcp-only' => <<<'HTML'
<p>For agents with a supported MCP environment, vault values go only to the selected server. Other agents keep the old shell access and show a warning. Turn this off only when you accept that agent shells can receive vault values.</p>
HTML,
    'secret-snapshot-redaction' => <<<'HTML'
<p>Before a home save or backup, the plugin removes token patterns and known vault values from saved agent files. It checks a separate copy of each SQLite database while its agent runs. A failed check stops the save or backup.</p>
HTML,
    'secret-live-sweep' => <<<'HTML'
<p>The plugin checks live homes at this interval. It skips open files and files whose owner agent runs. It does not wait for home storage locks. A later sweep checks skipped files.</p>
HTML,
    'secret-sweep-limit' => <<<'HTML'
<p>This setting limits how long a timed sweep can check live homes. Default: 300 seconds. Raise this limit when a sweep stops before it checks all changed files.</p>
HTML,
    'secret-sweep-speed' => <<<'HTML'
<p>Every timed sweep runs at the lowest CPU and disk priority. Default: Low priority, any hour. Choose Off-peak hours only to run the sweep just in the hours you set below.</p>
HTML,
    'secret-sweep-budget' => <<<'HTML'
<p>This setting limits how many files one sweep reads before it pauses. Default: 500. The next sweep continues where the last one stopped, so the whole home is still checked over time.</p>
HTML,
    'secret-sweep-offpeak' => <<<'HTML'
<p>The hours when a sweep may run if the speed is Off-peak hours only. Default: from 1 to 5, in server time. The window may cross midnight. The same hour in both fields means all day.</p>
HTML,
    'secret-snapshot-limit' => <<<'HTML'
<p>This setting limits how long a home save, backup or bake can check saved files. Default: 1,800 seconds. Raise this limit when a save, backup or bake stops before its secret check finishes.</p>
HTML,
];
