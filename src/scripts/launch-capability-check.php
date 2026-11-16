#!/usr/bin/env php
<?php

require_once dirname(__DIR__) . '/includes/AICliAgentsManager.php';

$path = $argv[1] ?? '';
$agentId = $argv[2] ?? '';
$installedVersion = $argv[3] ?? '';
$versionWasPassed = array_key_exists(3, $argv);
if ($path === '' || preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', $agentId) !== 1 || !is_file($path)) {
    fwrite(STDERR, "Saved launch flags could not be checked. Start a new workspace to rebuild them safely.\n");
    exit(2);
}

$data = json_decode((string)@file_get_contents($path), true);
if (!is_array($data)) {
    fwrite(STDERR, "Saved launch flags could not be read. Start a new workspace to rebuild them safely.\n");
    exit(2);
}

$args = is_string($data['args'] ?? null) ? $data['args'] : '';
$promptMode = is_string($data['prompt_mode'] ?? null) ? $data['prompt_mode'] : '';
$savedCapabilities = is_array($data['capabilities'] ?? null) ? $data['capabilities'] : [];
$savedCapabilities = array_merge(
    $savedCapabilities,
    \AICliAgents\Services\AgentLaunchProfile::savedCapabilitiesForArgs($agentId, $args, $promptMode)
);
$error = \AICliAgents\Services\AgentLaunchProfile::savedCapabilityError(
    $agentId,
    $savedCapabilities,
    $versionWasPassed ? $installedVersion : \AICliAgents\Services\AgentRegistry::getInstalledVersion($agentId)
);
if ($error !== null) {
    fwrite(STDERR, $error . "\n");
    exit(3);
}

fwrite(STDOUT, $args);
