<?php
// Public-counter dashboard data for the settings page. Computes every time
// window locally from the owner-authoritative counts.json (so it works online
// or not), then best-effort fetches the relay's denial breakdown + reconciliation
// (a licensed "detailed analytics" extra). Read-only GET - changes nothing.
declare(strict_types=1);
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$cfgFile    = "/home/fpp/media/plugindata/fpp-CrowdPlay/crowdplay.json";
$countsFile = "/home/fpp/media/plugindata/fpp-CrowdPlay/counts.json";
$cfg    = is_file($cfgFile)    ? json_decode(@file_get_contents($cfgFile), true)    : [];
$counts = is_file($countsFile) ? json_decode(@file_get_contents($countsFile), true) : [];
if (!is_array($cfg))    $cfg = [];
if (!is_array($counts)) $counts = [];

$tz          = (string)($cfg['showTz'] ?? '');
$commandsCfg = $cfg['commands'] ?? [];
$daily       = is_array($counts['daily']  ?? null) ? $counts['daily']  : [];
$yearly      = is_array($counts['yearly'] ?? null) ? $counts['yearly'] : [];

// "Now" in the show timezone, so day/week/month/year boundaries match the relay.
try { $zone = $tz !== '' ? new DateTimeZone($tz) : new DateTimeZone('UTC'); }
catch (Exception $e) { $zone = new DateTimeZone('UTC'); }
$now         = new DateTime('now', $zone);
$todayKey    = $now->format('Y-m-d');
$curYear     = $now->format('Y');
$monthPrefix = $now->format('Y-m');
$weekKeys = [];
for ($i = 0; $i < 7; $i++) { $d = (clone $now)->modify("-$i day"); $weekKeys[] = $d->format('Y-m-d'); }

// Window math from daily buckets + per-year rollups + seed. yearly is the
// authoritative source for year/last-year/lifetime (the plugin bumps it on every
// execution); daily powers today/week/month. lifetime never double-counts.
function cp_windows($dmap, $ymap, int $seed, string $todayKey, string $curYear, string $monthPrefix, array $weekKeys): array {
  $dmap = is_array($dmap) ? $dmap : [];
  $ymap = is_array($ymap) ? $ymap : [];
  $today = (int)($dmap[$todayKey] ?? 0);
  $week = 0; foreach ($weekKeys as $k) $week += (int)($dmap[$k] ?? 0);
  $month = 0; $ydaily = 0;
  foreach ($dmap as $k => $v) {
    if (strpos((string)$k, $monthPrefix) === 0) $month += (int)$v;
    if (substr((string)$k, 0, 4) === $curYear)  $ydaily += (int)$v;
  }
  $year = max((int)($ymap[$curYear] ?? 0), $ydaily);
  $lastYear = (int)($ymap[(string)((int)$curYear - 1)] ?? 0);
  $lifetime = $seed; foreach ($ymap as $v) $lifetime += (int)$v;
  return ['today' => $today, 'week' => $week, 'month' => $month,
          'year' => $year, 'lastYear' => $lastYear, 'lifetime' => $lifetime];
}

$out = [];
foreach ($commandsCfg as $c) {
  if (!is_array($c)) continue;
  $id = (string)($c['id'] ?? ''); if ($id === '') continue;
  $ctr  = is_array($c['counter'] ?? null) ? $c['counter'] : null;
  $seed = $ctr && isset($ctr['seed']) ? (int)$ctr['seed'] : 0;
  $out[] = [
    'id'            => $id,
    'label'         => (string)($c['label'] ?? $id),
    'enabled'       => (bool)($ctr && !empty($ctr['enabled'])),
    'noun'          => $ctr ? (string)($ctr['noun'] ?? '') : '',
    'exposeWindows' => $ctr && is_array($ctr['windows'] ?? null) ? $ctr['windows'] : [],
    'windows'       => cp_windows($daily[$id] ?? [], $yearly[$id] ?? [], $seed, $todayKey, $curYear, $monthPrefix, $weekKeys),
  ];
}

$resp = ['tz' => $tz !== '' ? $tz : 'UTC', 'commands' => $out, 'lastSyncTs' => $counts['lastExecTs'] ?? null];

// Relay-side denial breakdown + reconciliation (licensed; relay returns
// detailed:false on free). Best-effort - the dashboard works without it.
$relay = rtrim((string)($cfg['relayUrl'] ?? ''), '/');
$show  = (string)($cfg['showId'] ?? '');
$skey  = (string)($cfg['showKey'] ?? '');
if ($relay !== '' && $show !== '' && $skey !== '' && function_exists('curl_init')) {
  $ch = curl_init($relay . "/api/show/" . rawurlencode($show) . "/counters");
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 6,
    CURLOPT_HTTPHEADER => ["X-CrowdPlay-Key: " . $skey],
  ]);
  $r = curl_exec($ch);
  curl_close($ch);
  if (is_string($r) && $r !== '') { $rj = json_decode($r, true); if (is_array($rj)) $resp['relay'] = $rj; }
}

echo json_encode($resp);
