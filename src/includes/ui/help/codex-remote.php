<?php
declare(strict_types=1);

return [
    'codex-remote-conversations' => <<<'HTML'
<p>Choose which Codex conversations ChatGPT Remote can show. ChatGPT Remote shows only conversations in the folders of workspaces that are running with sharing on and without file or credential protection. The default shows all of them. You can limit this to the workspaces that you set to Show. A conversation in a folder with no running shared workspace is not shown.</p>
HTML,
    'codex-remote-share' => <<<'HTML'
<p>When sharing is on, your terminal and ChatGPT Remote use the same running Codex session. Both can follow live updates and send input. The phone can view approval requests, but only the terminal can approve or reject them. Off blocks phone access at once; the terminal can finish its current work. On takes effect the next time the workspace starts.</p>
HTML,
    'codex-remote-message-size' => <<<'HTML'
<p>Reject a message that is larger than this limit. This includes messages from your phone and from Codex. No limit removes this lower limit. The router still limits one message and unfinished input to 64 MiB.</p>
HTML,
    'codex-remote-buffer-size' => <<<'HTML'
<p>When the phone or Codex is slow, the router pauses reads while the other side's queue drains. It closes the phone connection if a complete message cannot fit. No limit removes this lower limit. Each output queue and unfinished input buffer still has a 64 MiB safety limit.</p>
HTML,
    'codex-remote-max-connections' => <<<'HTML'
<p>Refuse new phone connections when this many connections are active or waiting to connect. The default is 16. You can set a value from 1 to 64.</p>
HTML,
    'codex-remote-max-connections-device' => <<<'HTML'
<p>Refuse new connections from one phone when it reaches this limit. The default is 4. You can set a value from 1 to 16. A device can have its own limit: choose Custom in the settings of that device. Only a person can change it.</p>
HTML,
    'codex-remote-stalled-timeout' => <<<'HTML'
<p>Close the phone connection if it cannot receive queued data for this long. This does not stop Codex. Enter 0 for No timeout.</p>
HTML,
    'codex-remote-setup-timeout' => <<<'HTML'
<p>Close the phone connection if the router cannot connect to Codex and finish setup in this time. This does not stop Codex. Enter 0 for No timeout.</p>
HTML,
    'codex-remote-upgrade-stop' => <<<'HTML'
<p>A plugin update keeps the shared Codex service of each workspace whose terminal runs, so the terminal stays connected. Off stops that service only when the update changes Codex itself. On stops it at every update. For one workspace you can choose Use server default, On or Off next to its name.</p>
HTML,
    'codex-remote-upgrade-block' => <<<'HTML'
<p>After an update stops the phone service, new shared Codex service starts wait this long. The default is 5 minutes (300 seconds). Tick No block for no wait. You can set a value up to 60 minutes. A workspace can have its own time: choose Custom or No block in its row. Only a person can change it.</p>
HTML,
];
