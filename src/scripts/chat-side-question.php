#!/usr/bin/env php
<?php
/**
 * chat-side-question.php <workspace id> <question id>: asks the agent one side question of the chat and saves its answer.
 * Started by SideQuestion::ask() for a person. Spec: docs/specs/WEB_CHAT_SIDE_QUESTION.md (#1569).
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }

$_SERVER['DOCUMENT_ROOT'] = '/usr/local/emhttp';
require_once dirname(__DIR__) . '/includes/AICliAgentsManager.php';

\AICliAgents\Services\SideQuestion::run((string)($argv[1] ?? ''), (string)($argv[2] ?? ''));
exit(0);
