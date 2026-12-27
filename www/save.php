<?php
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// FPP has no login by default, so a state-changing action must never run on
// a GET - a plain <img>/<iframe> on any page an operator has open would
// otherwise trigger it. This save rewrites the exposed-command allowlist and
// relay credentials, so it is POST-only.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  http_response_code(405);
  echo json_encode(["status" => "ERROR", "message" => "POST required"]);
  exit;
}

$configFile = "/home/fpp/media/plugindata/fpp-CrowdPlay/crowdplay.json";
require_once __DIR__ . "/cp_config_lock.php";

function cpRespond($ok, $msg, $extra = []) {
  echo json_encode(array_merge(["status" => $ok ? "OK" : "ERROR", "message" => $msg], $extra));
  exit;
}

// Strip CR/LF from any scalar that gets written back out or forwarded to the
// relay, so a value can never splice a new line into a generated request.
function cpClean($s) { return str_replace(["\r", "\n", "<", ">"], "", (string)$s); }

// Truncate to at most $n characters on a UTF-8 character boundary. FPP's PHP has
// no mbstring, and a byte-based substr() can split a multibyte character, leaving
// invalid UTF-8 that makes json_encode() return false and (historically) wiped
// the whole config on Save. This counts codepoints by their leading byte so a
// cut never lands mid-character, with or without mbstring.
function cpTrunc($s, $n) {
  $s = (string)$s;
  if (function_exists('mb_substr')) return mb_substr($s, 0, $n, 'UTF-8');
  $len = strlen($s);
  if ($len <= $n) return $s; // fast path: fewer bytes than the char cap => already within it
  $i = 0; $count = 0;
  while ($i < $len && $count < $n) {
    $c = ord($s[$i]);
    $i += ($c < 0x80) ? 1 : (($c < 0xE0) ? 2 : (($c < 0xF0) ? 3 : 4));
    $count++;
  }
  return substr($s, 0, min($i, $len));
}

function cpDefaultConfig() {
  return [
    "relayUrl" => "https://crowdplay-relay.nscilingo.workers.dev",
    "upgradeUrl" => "",
    "showId" => "",
    "showKey" => "",
    "licenseKey" => "",
    "fppApi" => "http://127.0.0.1/api/command",
    "poll" => ["mode" => "shortpoll", "intervalSec" => 3],
    "commands" => [],
    "location" => ["enabled" => false, "lat" => null, "lon" => null,
                   "radiusM" => 300, "toleranceM" => 50, "onDenied" => "strict"],
    "turnstileRequired" => false,
    // Global pause / kill switch (issue #6). Toggled by pause.php, never by the
    // main settings form, so the default load + array_replace_recursive preserve
    // whatever pause.php last set across an ordinary Save.
    "paused" => false,
    "viewerLimits" => ["cooldownSec" => 90, "hourlyCap" => 15, "dailyCap" => 0, "perControlDailyCap" => 0],
    "messages" => ["success" => "", "cooldown" => "", "viewerCooldown" => "",
                   "viewerCap" => "", "alreadyQueued" => "", "outsideHours" => "",
                   "paused" => "", "viewerDailyCap" => "", "viewerControlDailyCap" => ""],
    "showTz" => "",
    "widget" => ["buttonColor" => "", "textColor" => "", "headline" => "", "hideBadge" => false],
    "ui" => ["onboardingSeen" => false, "onboardingTourEnabled" => true],
  ];
}

$dir = dirname($configFile);
if (!is_dir($dir))       cpRespond(false, "Config directory missing: $dir");
if (!is_writable($dir))  cpRespond(false, "Config directory not writable: $dir");

// Held across the whole read-merge-write below.
$lock = cpConfigLockAuto($configFile);

$cfg = cpDefaultConfig();
if (file_exists($configFile)) {
  $j = json_decode(@file_get_contents($configFile), true);
  if (is_array($j)) $cfg = array_replace_recursive($cfg, $j);
}

// ---- Relay credentials ----
// relayUrl is deliberately NOT accepted from the page. FPP has no login by
// default, so honoring a POSTed relayUrl would let any request the operator's
// browser can be made to send (a forged form/image on another page) silently
// repoint the player at a rogue relay - which would then receive the show key
// and license key and could trigger the allowlisted commands from anywhere.
// The effective relay defaults to the hosted CrowdPlay relay; a self-hoster
// sets relayUrl by editing crowdplay.json directly. Any existing stored value
// is preserved by the config load above.
if (isset($_POST['showId']))     $cfg['showId']     = cpClean(trim($_POST['showId']));
if (isset($_POST['licenseKey'])) $cfg['licenseKey'] = cpClean(trim($_POST['licenseKey']));
if (isset($_POST['fppApi']) && trim($_POST['fppApi']) !== '')
  $cfg['fppApi'] = cpClean(trim($_POST['fppApi']));
if (isset($_POST['intervalSec'])) {
  $iv = (int)$_POST['intervalSec'];
  $cfg['poll']['intervalSec'] = ($iv >= 1 && $iv <= 30) ? $iv : 3;
  $cfg['poll']['mode'] = "shortpoll";
  unset($cfg['poll']['holdSec']);   // legacy long-poll field no longer used
}

// ---- Location gate ----
$cfg['location']['enabled']  = !empty($_POST['locEnabled']);
if (isset($_POST['locLat']) && $_POST['locLat'] !== '') $cfg['location']['lat'] = (float)$_POST['locLat'];
if (isset($_POST['locLon']) && $_POST['locLon'] !== '') $cfg['location']['lon'] = (float)$_POST['locLon'];
if (isset($_POST['locRadius']))    $cfg['location']['radiusM']    = max(0, (int)$_POST['locRadius']);
if (isset($_POST['locTolerance'])) $cfg['location']['toleranceM'] = max(0, (int)$_POST['locTolerance']);
if (isset($_POST['locOnDenied']))
  $cfg['location']['onDenied'] = ($_POST['locOnDenied'] === 'lenient') ? 'lenient' : 'strict';

// ---- Bot protection (human check) ----
$cfg['turnstileRequired'] = !empty($_POST['tsRequired']);

// Per-visitor anti-abuse limits (0 = off for each). dailyCap + perControlDailyCap
// are the per-evening budgets (issue #8); default off so existing shows are
// unchanged until the owner sets them.
$vlCd       = isset($_POST['vlCooldown'])     ? (int)$_POST['vlCooldown']     : 90;
$vlCap      = isset($_POST['vlCap'])          ? (int)$_POST['vlCap']          : 15;
$vlDaily    = isset($_POST['vlDaily'])        ? (int)$_POST['vlDaily']        : 0;
$vlCtrlDay  = isset($_POST['vlControlDaily']) ? (int)$_POST['vlControlDaily'] : 0;
$cfg['viewerLimits'] = [
  "cooldownSec"        => max(0, min(86400, $vlCd)),
  "hourlyCap"          => max(0, min(100000, $vlCap)),
  "dailyCap"           => max(0, min(100000, $vlDaily)),
  "perControlDailyCap" => max(0, min(100000, $vlCtrlDay)),
];

// ---- Custom viewer-facing messages (licensed; relay applies only on a licensed
// show). Empty string = use the built-in default for that message. Plain text
// only; {s}/{n}/{when} placeholders are preserved for the widget to fill. ----
$cfg['messages'] = [];
foreach (["success", "cooldown", "viewerCooldown", "viewerCap", "alreadyQueued", "outsideHours",
          "paused", "viewerDailyCap", "viewerControlDailyCap"] as $mk) {
  $mv = isset($_POST["msg_$mk"]) ? (string)$_POST["msg_$mk"] : "";
  $mv = trim(preg_replace('/\s+/', ' ', strip_tags($mv)));
  $cfg['messages'][$mk] = cpTrunc($mv, 200);
}

// ---- Show time zone (for per-control schedules; premium) ----
// Stored as an IANA name (e.g. "America/New_York"). Accept only a plausible
// name so it can't smuggle anything into the relay payload; the relay re-checks
// it against Intl and falls back to UTC if it's bogus.
if (isset($_POST['showTz'])) {
  $tz = trim((string)$_POST['showTz']);
  $cfg['showTz'] = preg_match('#^[A-Za-z][A-Za-z0-9_+\-/]{1,63}$#', $tz) ? $tz : "";
}

// Sanitize one per-control schedule {days:[0..6], start:"HH:MM", end:"HH:MM"}.
// Returns null when it restricts nothing (treated as always-available).
$cpSchedule = function ($s) {
  if (!is_array($s)) return null;
  $days = [];
  if (isset($s['days']) && is_array($s['days'])) {
    foreach ($s['days'] as $d) {
      if (is_numeric($d)) { $d = (int)$d; if ($d >= 0 && $d <= 6) $days[$d] = true; }
    }
  }
  $days = array_keys($days); sort($days);
  $hm = function ($v) {
    if (!is_string($v) && !is_numeric($v)) return "";
    if (!preg_match('/^(\d{1,2}):(\d{2})$/', trim((string)$v), $m)) return "";
    $h = (int)$m[1]; $mi = (int)$m[2];
    if ($h > 23 || $mi > 59) return "";
    return sprintf('%02d:%02d', $h, $mi);
  };
  $start = $hm($s['start'] ?? '');
  $end   = $hm($s['end'] ?? '');
  $everyDay = (count($days) === 0 || count($days) === 7);
  if ($everyDay && $start === "" && $end === "") return null;
  $out = [];
  if (!$everyDay) $out['days'] = array_values($days);
  if ($start !== "") $out['start'] = $start;
  if ($end !== "")   $out['end']   = $end;
  return $out ?: null;
};

// Sanitize one per-control public-counter config. Returns null when the counter
// is off (so nothing is stored). Counters are a free feature; the relay re-checks.
$cpCounter = function ($c) {
  if (!is_array($c) || empty($c['enabled'])) return null;
  $WINS = ['today', 'week', 'month', 'year', 'lastYear', 'lifetime'];
  $noun = isset($c['noun']) ? cpTrunc(trim(str_replace(['<', '>'], '', (string)$c['noun'])), 40) : '';
  $windows = [];
  if (isset($c['windows']) && is_array($c['windows'])) {
    foreach ($c['windows'] as $w) if (in_array($w, $WINS, true) && !in_array($w, $windows, true)) $windows[] = $w;
  }
  if (!$windows) $windows = ['lifetime'];
  $out = ['enabled' => true, 'noun' => $noun !== '' ? $noun : 'pressed',
          'windows' => $windows, 'showOnButton' => !empty($c['showOnButton'])];
  $seed = isset($c['seed']) ? (int)$c['seed'] : 0;
  if ($seed > 0) $out['seed'] = min($seed, 1000000000000);
  $sy = isset($c['seedYear']) ? (int)$c['seedYear'] : 0;
  if ($sy >= 2000 && $sy <= 2100) $out['seedYear'] = $sy;
  return $out;
};

// ---- Widget appearance (premium; relay ignores it on the free tier) ----
// Validate here too so the stored config stays clean even before the relay
// sees it: colors must be hex, headline is short and strip-tagged.
$hexColor = function ($v) {
  $v = trim((string)$v);
  return preg_match('/^#[0-9a-fA-F]{3,8}$/', $v) ? $v : "";
};
if (isset($_POST['wgButtonColor'])) $cfg['widget']['buttonColor'] = $hexColor($_POST['wgButtonColor']);
if (isset($_POST['wgTextColor']))   $cfg['widget']['textColor']   = $hexColor($_POST['wgTextColor']);
if (isset($_POST['wgHeadline']))
  $cfg['widget']['headline'] = cpTrunc(cpClean(trim(str_replace(['<', '>'], '', $_POST['wgHeadline']))), 60);
// Hide the "Powered by CrowdPlay" badge (premium). Stored unconditionally; the
// relay keeps the badge on free shows, so this only takes effect with a license.
$cfg['widget']['hideBadge'] = !empty($_POST['wgHideBadge']);

// ---- Command allowlist ----
// The UI serializes the editor rows into a single JSON field.
if (isset($_POST['commandsJson'])) {
  $cmds = json_decode($_POST['commandsJson'], true);
  if (!is_array($cmds)) cpRespond(false, "Commands payload was not valid JSON.");

  $clean = [];
  $seen = [];
  foreach ($cmds as $c) {
    if (!is_array($c)) continue;

    $id = cpClean(trim($c['id'] ?? ''));
    if ($id === '') $id = preg_replace('/[^a-z0-9]+/', '-', strtolower(cpClean($c['label'] ?? '')));
    $id = trim($id, '-');
    if ($id === '') cpRespond(false, "Every command needs an id or a label.");
    if (isset($seen[$id])) cpRespond(false, "Duplicate command id: '$id'.");
    $seen[$id] = true;

    // A control runs EITHER a saved FPP Command Preset (by name) or a raw
    // FPP command + args. A preset carries its own args, so none are needed.
    $preset     = cpClean(trim($c['preset'] ?? ''));
    $fppCommand = cpClean(trim($c['fppCommand'] ?? ''));
    if ($preset === '' && $fppCommand === '')
      cpRespond(false, "Command '$id' has no FPP command or preset selected.");

    // Args: accept an array, or a JSON-array string typed in the UI. Only a
    // raw command uses them - a preset carries its own.
    $args = $c['args'] ?? [];
    if ($preset !== '') {
      $args = [];
    } else {
      if (is_string($args)) {
        $args = trim($args);
        if ($args === '') $args = [];
        else {
          $decoded = json_decode($args, true);
          if (!is_array($decoded)) cpRespond(false, "Command '$id' args must be a JSON array, e.g. [\"wave.fseq\", false, true, true].");
          $args = $decoded;
        }
      }
      if (!is_array($args)) $args = [];
    }

    $mode = (($c['mode'] ?? 'overlay') === 'interrupt') ? 'interrupt' : 'overlay';

    // Per-control button image (premium). Keep only a relay-hosted /img/ path
    // (what upload.php returns); drop anything else. The relay re-validates and
    // ignores it on free shows, so this is cosmetic belt-and-suspenders.
    $image = trim((string)($c['image'] ?? ''));
    if (!preg_match('#^/img/[A-Za-z0-9._/%-]{1,200}$#', $image)) $image = '';

    // Per-control schedule (premium; relay enforces the gate + premium check).
    $schedule = $cpSchedule($c['schedule'] ?? null);
    // Per-control public counter (free feature; relay re-validates).
    $counter = $cpCounter($c['counter'] ?? null);

    $row = [
      "id"          => $id,
      "label"       => cpClean(trim($c['label'] ?? $id)),
      "preset"      => $preset,
      "fppCommand"  => $fppCommand,
      "args"        => $args,
      "mode"        => $mode,
      "lane"        => cpClean(trim($c['lane'] ?? 'default')) ?: 'default',
      "cooldownSec" => max(0, (int)($c['cooldownSec'] ?? 0)),
      "durationSec" => max(0, (int)($c['durationSec'] ?? 0)),
      "publicSafe"  => !empty($c['publicSafe']),
      "image"       => $image,
    ];
    if ($schedule !== null) $row["schedule"] = $schedule;
    if ($counter !== null)  $row["counter"]  = $counter;
    $clean[] = $row;
  }
  $cfg['commands'] = $clean;
}

// ---- Show identity invariants ----
// CrowdPlay uses one hosted relay, so never leave the relay blank. And always
// keep a Show ID + a private Show Key: the key is set once (by the installer or
// here) and never exposed in the form, so array_replace_recursive preserves it
// across saves; we only mint one if it's genuinely missing (pre-key configs).
if (trim((string)($cfg['relayUrl'] ?? '')) === '')
  $cfg['relayUrl'] = "https://crowdplay-relay.nscilingo.workers.dev";
if (trim((string)($cfg['showId'] ?? '')) === '')
  $cfg['showId'] = 'show-' . bin2hex(random_bytes(3));
if (trim((string)($cfg['showKey'] ?? '')) === '')
  $cfg['showKey'] = bin2hex(random_bytes(16));

// ---- Atomic write ----
// Encode FIRST and bail if it fails: json_encode() returns false on invalid
// UTF-8 (e.g. a truncated multibyte char), and writing that false as "" would
// replace a good config with a 0-byte file - the exact way Save could wipe a
// show's key/license. Never touch the live file unless we have real JSON.
$json = json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
if ($json === false || $json === '' || $json[0] !== '{')
  cpRespond(false, "Could not save: the settings contain characters that can't be encoded. Your existing configuration was left unchanged.");
$tmp = $configFile . ".tmp";
$ok = @file_put_contents($tmp, $json, LOCK_EX);
if ($ok === false || $ok < strlen($json)) { @unlink($tmp); cpRespond(false, "Could not write config."); }
@chmod($tmp, 0600);
if (!@rename($tmp, $configFile)) { @unlink($tmp); cpRespond(false, "Could not save config."); }

// Push the new config to the relay right now so changes (location gating,
// commands, cooldowns, widget style) take effect immediately - no CrowdPlay
// Stop/Start needed to re-register. Best effort: a relay hiccup never blocks
// the local save; the reported flag just drives the UI message. The poll
// daemon (cp_poll.sh) also re-registers on its next start as a backstop.
$relaySync = "skipped";
$regScript = __DIR__ . "/../scripts/cp_register.sh";
if (is_file($regScript)) {
  $out = @shell_exec("timeout 18 /bin/bash " . escapeshellarg($regScript) . " 2>&1");
  $relaySync = (is_string($out) && strpos($out, "REGISTER_OK") !== false) ? "ok" : "failed";
}

cpRespond(true, "Saved.", ["commands" => count($cfg['commands']), "relaySync" => $relaySync]);
