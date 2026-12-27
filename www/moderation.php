<?php
// Moderation proxy (issue #9). GET → recent heavy IPs (hashed) + the blocklist
// from the relay; POST {action, hash} → block/unblock a hashed IP. The private
// Show Key is added server-side so it never reaches the browser. POST is
// state-changing, so it must be POST (FPP has no login; a GET could be forged).
declare(strict_types=1);
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$configFile = "/home/fpp/media/plugindata/fpp-CrowdPlay/crowdplay.json";
$cfg = file_exists($configFile) ? json_decode(@file_get_contents($configFile), true) : [];
if (!is_array($cfg)) $cfg = [];

$relay = rtrim((string)($cfg['relayUrl'] ?? ''), '/');
$show  = (string)($cfg['showId'] ?? '');
$key   = (string)($cfg['showKey'] ?? '');
if ($relay === '' || $show === '') { echo json_encode(["error" => "not-configured"]); exit; }

// One relay call (GET or POST JSON), returning [body, httpCode].
function cpRelayCall(string $method, string $url, string $key, ?string $payload): array {
  if (function_exists('curl_init')) {
    $ch = curl_init($url);
    $opts = [
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_TIMEOUT => 12,
      CURLOPT_HTTPHEADER => ["X-CrowdPlay-Key: " . $key, "Content-Type: application/json"],
    ];
    if ($method === 'POST') { $opts[CURLOPT_POST] = true; $opts[CURLOPT_POSTFIELDS] = (string)$payload; }
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$body, $code];
  }
  $http = ["method" => $method, "timeout" => 12, "ignore_errors" => true,
           "header" => "X-CrowdPlay-Key: " . $key . "\r\nContent-Type: application/json\r\n"];
  if ($method === 'POST') $http["content"] = (string)$payload;
  $ctx = stream_context_create(["http" => $http]);
  $body = @file_get_contents($url, false, $ctx);
  return [$body, ($body === false ? 0 : 200)];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $action = (isset($_POST['action']) && $_POST['action'] === 'unblock') ? 'unblock' : 'block';
  $hash = isset($_POST['hash']) ? trim((string)$_POST['hash']) : '';
  if (!preg_match('/^[0-9a-f]{64}$/', $hash)) { echo json_encode(["error" => "bad-hash"]); exit; }
  $url = $relay . "/api/show/" . rawurlencode($show) . "/block";
  [$body, $code] = cpRelayCall('POST', $url, $key, json_encode(["hash" => $hash, "action" => $action]));
} else {
  $url = $relay . "/api/show/" . rawurlencode($show) . "/moderation";
  [$body, $code] = cpRelayCall('GET', $url, $key, null);
  // Defense in depth: drop any heavy/blocked entry whose hash isn't a clean
  // 64-hex SHA-256 digest, so a buggy or compromised relay can never push an odd
  // value into the settings page (the browser also re-checks before rendering).
  if (is_string($body) && $body !== '') {
    $j = json_decode($body, true);
    if (is_array($j)) {
      foreach (['heavy', 'blocked'] as $kk) {
        if (isset($j[$kk]) && is_array($j[$kk])) {
          $j[$kk] = array_values(array_filter($j[$kk], function ($e) {
            return is_array($e) && isset($e['hash']) && is_string($e['hash'])
              && preg_match('/^[0-9a-f]{64}$/i', $e['hash']);
          }));
        }
      }
      $re = json_encode($j);
      if ($re !== false) $body = $re;
    }
  }
}

if ($body === false || $body === null || $body === '') { echo json_encode(["error" => "relay-unreachable"]); exit; }
http_response_code($code ?: 200);
echo $body; // already JSON from the relay
