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
// The id must be one of the saved controls, compared as-is (an id may contain
// spaces or accents). cp_exec.sh checks the same list again.
$cfg = json_decode((string)@file_get_contents("/home/fpp/media/plugindata/fpp-CrowdPlay/crowdplay.json"), true);
$known = array_map('strval', array_column(is_array($cfg['commands'] ?? null) ? $cfg['commands'] : [], 'id'));
if ($id === '' || !in_array($id, $known, true)) {
  echo json_encode(["ok" => false, "message" => "Save this control first, then Test."]);
  exit;
}

$script = __DIR__ . "/../scripts/cp_exec.sh";
if (!is_file($script)) {
  echo json_encode(["ok" => false, "message" => "Executor script is missing."]);
  exit;
}

// escapeshellarg() drops non-ASCII bytes unless the locale is UTF-8.
setlocale(LC_CTYPE, 'C.UTF-8', 'en_US.UTF-8');
// Run it and capture the real exit code (0 = ran; 1 = not allow-listed / failed;
// 2 = bad id; 124 = timed out). cp_exec logs detail to the plugin log.
$cmd = "timeout 15 /bin/bash " . escapeshellarg($script) . " --test " . escapeshellarg($id)
     . " 2>/dev/null; echo CPRC:$?";
$out = @shell_exec($cmd);
$rc = (is_string($out) && preg_match('/CPRC:(\d+)/', $out, $m)) ? (int)$m[1] : 1;

$why = trim((string)preg_replace('/CPRC:\d+\s*$/', '', (string)$out));   // why FPP refused it

if ($rc === 0) {
  echo json_encode(["ok" => true, "ran" => $id]);
} else {
  $msg = ($rc === 1 || $rc === 2)
    ? "Nothing ran. " . ($why !== '' ? $why : "See plugin-fpp-CrowdPlay.log for the reason.")
    : "Test timed out — is FPPD running?";
  echo json_encode(["ok" => false, "message" => $msg]);
}
