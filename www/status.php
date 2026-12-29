<?php
// Read-only liveness endpoint for the settings page: is the poll loop actually
// running, does the operator want it on, and how is the relay answering it
// (relay.json, which the running loop keeps in RAM). Safe as GET - it changes nothing.
header('Content-Type: application/json');
header('Cache-Control: no-store');

$media = getenv('MEDIADIR') ?: '/home/fpp/media';
$state = $media . '/plugindata/fpp-CrowdPlay/state';

// Trust poll.pid only if that process really is our loop: a leftover file after
// a power cut can name an unrelated one (same test as cp_lib.sh cp_is_script).
$running = false;
$pid = (int) trim((string) @file_get_contents($state . '/poll.pid'));
if ($pid > 0) {
    $argv = explode("\0", (string) @file_get_contents("/proc/$pid/cmdline"));
    $running = basename($argv[0]) === 'bash'
        && substr($argv[1] ?? '', -33) === '/fpp-CrowdPlay/scripts/cp_poll.sh';
}

$relay = null;
if ($running) {
    $r = json_decode((string) @file_get_contents('/dev/shm/fpp-CrowdPlay/relay.json'), true);
    if (is_array($r)) $relay = ['state' => (string) ($r['state'] ?? ''), 'reason' => (string) ($r['reason'] ?? ''),
                                'since' => (int) ($r['since'] ?? 0)];
}

echo json_encode(['running' => $running, 'enabled' => is_file($state . '/enabled'), 'relay' => $relay]);
