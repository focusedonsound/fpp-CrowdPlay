<?php
// Owner preview/test (issue #7). Runs one saved control locally on this player
// via cp_exec.sh --test, so the owner can try a button without going through the
// relay — no hourly cap consumed, no events, no public-counter change.
//
// It runs ONLY by command id against the saved allowlist (cp_exec.sh enforces
// that), so this can never run an arbitrary FPP command. POST-only, like save.php
// (FPP has no login; a GET could be fired by a forged request on another page).
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  http_response_code(405);
  echo json_encode(["ok" => false, "message" => "POST required"]);
  exit;
}

$id = isset($_POST['id']) ? trim((string)$_POST['id']) : '';
// Command ids are slugs; constrain hard before passing to the shell.
if ($id === '' || !preg_match('/^[A-Za-z0-9._-]{1,120}$/', $id)) {
  echo json_encode(["ok" => false, "message" => "Save this control first, then Test."]);
  exit;
}

$script = __DIR__ . "/../scripts/cp_exec.sh";
if (!is_file($script)) {
  echo json_encode(["ok" => false, "message" => "Executor script is missing."]);
  exit;
}

// Run it and capture the real exit code (0 = ran; 1 = not allow-listed / failed;
// 2 = bad id; 124 = timed out). cp_exec logs detail to the plugin log.
$cmd = "timeout 15 /bin/bash " . escapeshellarg($script) . " --test " . escapeshellarg($id)
     . " >/dev/null 2>&1; echo CPRC:$?";
$out = @shell_exec($cmd);
$rc = (is_string($out) && preg_match('/CPRC:(\d+)/', $out, $m)) ? (int)$m[1] : 1;

if ($rc === 0) {
  echo json_encode(["ok" => true, "ran" => $id]);
} else {
  $msg = ($rc === 1 || $rc === 2)
    ? "Couldn't run it — Save this control first, then Test."
    : "Test timed out — is FPPD running?";
  echo json_encode(["ok" => false, "message" => $msg]);
}
