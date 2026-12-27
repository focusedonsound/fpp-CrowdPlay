<?php
// Global pause / kill switch (issue #6). Flips crowdplay.json's `paused` flag and
// re-registers with the relay right away, so visitor control freezes (or resumes)
// within about a second — no CrowdPlay Stop/Start, and independent of the poll
// daemon (the relay holds the flag, so it bites even if polling has stopped).
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// POST-only: this changes state, and FPP has no login by default, so a GET could
// be fired by a forged <img>/<iframe> on another page the operator has open.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  http_response_code(405);
  echo json_encode(["ok" => false, "message" => "POST required"]);
  exit;
}

$configFile = "/home/fpp/media/plugindata/fpp-CrowdPlay/crowdplay.json";
require_once __DIR__ . "/cp_config_lock.php";

function cpOut($ok, $extra = []) {
  echo json_encode(array_merge(["ok" => $ok], $extra));
  exit;
}

if (!file_exists($configFile))
  cpOut(false, ["message" => "CrowdPlay isn't configured yet — set a show name and Save first."]);

// Held across the read-modify-write below (same lock save.php uses).
$lock = cpConfigLockAuto($configFile);

$cfg = json_decode(@file_get_contents($configFile), true);
if (!is_array($cfg)) cpOut(false, ["message" => "Config is unreadable."]);

// Desired state: explicit `to` (1/0) lets the UI set it idempotently; otherwise
// flip whatever is stored now.
if (isset($_POST['to'])) {
  $paused = ($_POST['to'] === '1' || $_POST['to'] === 'true');
} else {
  $paused = empty($cfg['paused']);
}
$cfg['paused'] = $paused;

// Atomic write (mode 600, temp-then-rename), matching save.php. Encode first and
// bail on failure so a bad encode can never replace the config with a 0-byte file.
$json = json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
if ($json === false || $json === '' || $json[0] !== '{')
  cpOut(false, ["message" => "Could not save: config could not be encoded; left unchanged."]);
$tmp = $configFile . ".tmp";
$w = @file_put_contents($tmp, $json, LOCK_EX);
if ($w === false || $w < strlen($json)) { @unlink($tmp); cpOut(false, ["message" => "Could not write config."]); }
@chmod($tmp, 0600);
if (!@rename($tmp, $configFile)) { @unlink($tmp); cpOut(false, ["message" => "Could not save config."]); }

// Push the new flag to the relay now. Best effort: the local state is already
// saved; relaySync just tells the UI whether it took effect live or needs a
// retry (Start) to sync.
$relaySync = "skipped";
$regScript = __DIR__ . "/../scripts/cp_register.sh";
if (is_file($regScript)) {
  $out = @shell_exec("timeout 18 /bin/bash " . escapeshellarg($regScript) . " 2>&1");
  $relaySync = (is_string($out) && strpos($out, "REGISTER_OK") !== false) ? "ok" : "failed";
}

cpOut(true, ["paused" => $paused, "relaySync" => $relaySync]);
