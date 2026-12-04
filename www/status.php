<?php
// Read-only liveness endpoint for the settings page: reports whether the poll
// daemon is actually running (not just whether it was configured) and whether
// the operator has CrowdPlay enabled. Safe as GET - it changes nothing.
header('Content-Type: application/json');

$media   = getenv('MEDIADIR') ?: '/home/fpp/media';
$state   = $media . '/plugins/fpp-CrowdPlay/state';
$pidFile = $state . '/poll.pid';
$enabled = is_file($state . '/enabled');

$running = false;
if (is_file($pidFile)) {
    $pid = (int) trim(@file_get_contents($pidFile));
    // On Linux /proc/<pid> exists iff the process is alive. The daemon runs as
    // fpp and this page runs as fpp, so the check needs no extra privilege.
    if ($pid > 0 && is_dir("/proc/$pid")) {
        $running = true;
    }
}

echo json_encode(['running' => $running, 'enabled' => $enabled]);
