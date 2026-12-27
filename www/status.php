<?php
// Read-only liveness endpoint for the settings page: reports whether the poll
// daemon is actually running (not just whether it was configured) and whether
// the operator has CrowdPlay enabled. Safe as GET - it changes nothing.
header('Content-Type: application/json');

$media   = getenv('MEDIADIR') ?: '/home/fpp/media';
$state   = $media . '/plugindata/fpp-CrowdPlay/state';
$pidFile = $state . '/poll.pid';
$enabled = is_file($state . '/enabled');

$running = false;
if (is_file($pidFile)) {
    $pid = (int) trim(@file_get_contents($pidFile));
    // On Linux /proc/<pid> exists iff the process is alive, but a leftover
    // poll.pid after a power cut can match an unrelated process that reused the
    // number. Trust it only if the process's own cmdline is our poll loop
    // (matches cp_lib.sh cp_pid_is_ours), so the page never shows a false
    // "running". The daemon and this page both run as fpp - no extra privilege.
    if ($pid > 0 && is_dir("/proc/$pid")) {
        $cl = @file_get_contents("/proc/$pid/cmdline");
        if ($cl !== false && strpos($cl, 'cp_poll.sh') !== false) $running = true;
    }
}

echo json_encode(['running' => $running, 'enabled' => $enabled]);
