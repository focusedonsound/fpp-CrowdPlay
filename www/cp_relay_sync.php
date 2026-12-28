<?php
// Push the saved settings to the relay now (scripts/cp_register.sh) and report
// how it went: ["relaySync" => ok|failed|skipped, "relayReason" => why it failed].
// Best effort: the settings are already saved, and a running poll loop retries.
function cpRelaySync() {
  $script = __DIR__ . "/../scripts/cp_register.sh";
  if (!is_file($script)) return ["relaySync" => "skipped", "relayReason" => ""];
  $out = (string)@shell_exec("timeout 18 /bin/bash " . escapeshellarg($script) . " 2>/dev/null");
  if (strpos($out, "REGISTER_OK") !== false) return ["relaySync" => "ok", "relayReason" => ""];
  $why = preg_match('/REGISTER_FAIL (.+)/', $out, $m) ? trim($m[1]) : "The relay did not answer in time.";
  return ["relaySync" => "failed", "relayReason" => $why];
}
