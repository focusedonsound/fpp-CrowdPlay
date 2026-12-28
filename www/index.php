<?php
// fpp-CrowdPlay settings page.
$configFile = "/home/fpp/media/plugindata/fpp-CrowdPlay/crowdplay.json";
$cfg = file_exists($configFile) ? json_decode(@file_get_contents($configFile), true) : [];
if (!is_array($cfg)) $cfg = [];

// The relay is hosted for everyone; a fresh install seeds relayUrl blank, so
// default to the built-in hosted relay for the embed snippet and status checks.
$relayUrl   = $cfg['relayUrl']   ?? '';
if ($relayUrl === '') $relayUrl = 'https://crowdplay-relay.nscilingo.workers.dev';
$showId     = $cfg['showId']     ?? '';
$licenseKey = $cfg['licenseKey'] ?? '';
$fppApi     = $cfg['fppApi']     ?? 'http://127.0.0.1/api/command';
$intervalSec = $cfg['poll']['intervalSec'] ?? 3;
$loc        = $cfg['location'] ?? [];
$widget     = $cfg['widget']   ?? [];
$hideBadge  = !empty($widget['hideBadge']);
$commands   = $cfg['commands']  ?? [];
$showTz     = $cfg['showTz']    ?? '';
// Per-visitor anti-abuse limits. New installs default to a moderate setting
// (90s between a visitor's presses, 15/hr); existing configs without the key
// show those same starting values until saved.
$vl         = $cfg['viewerLimits'] ?? [];
$vlCooldown = $vl['cooldownSec'] ?? 90;
$vlCap      = $vl['hourlyCap']   ?? 15;
// Per-evening budgets (issue #8); 0 = off, so existing shows are unchanged.
$vlDaily    = $vl['dailyCap'] ?? 0;
$vlCtrlDay  = $vl['perControlDailyCap'] ?? 0;
// Global pause / kill switch (issue #6).
$paused     = !empty($cfg['paused']);
// Custom viewer-facing messages (licensed). Blank = use the built-in default.
$msgs       = $cfg['messages'] ?? [];
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES);
$configured = ($relayUrl !== '' && $showId !== '');
// Optional, operator-set link to off-plugin license-key info. Blank by default:
// FPP's plugin guidelines forbid pricing/promotion or payment links in a plugin,
// so nothing ships pointing at a purchase page. Set it in config if you want a link.
$upgradeUrl = $cfg['upgradeUrl'] ?? '';

// Plugin version shown in the page header. Prefer the committed VERSION file
// (always correct for a release checkout, and works even when PHP's shell_exec
// is disabled or git tags weren't fetched); fall back to the git tag.
$cpVersion = '';
$cpRoot = dirname(__DIR__);
if (is_file($cpRoot . '/VERSION')) {
    $v = trim((string)@file_get_contents($cpRoot . '/VERSION'));
    if ($v !== '') $cpVersion = 'v' . ltrim($v, 'v');
}
if ($cpVersion === '') {
    $g = @trim((string)@shell_exec('git -C ' . escapeshellarg($cpRoot) . ' describe --tags --abbrev=0 2>/dev/null'));
    if ($g !== '') $cpVersion = $g;
}

// #21: "Release notes" link by the version pill. Derive the repo home from
// pluginInfo.json; link to this version's GitHub release (notes live there -
// releaseNotesStyle: gitRelease), falling back to the releases index.
$homeURL = 'https://github.com/focusedonsound/fpp-CrowdPlay';
$piFile = $cpRoot . '/pluginInfo.json';
if (is_file($piFile)) {
    $pi = json_decode((string)@file_get_contents($piFile), true);
    if (is_array($pi) && !empty($pi['homeURL'])) $homeURL = rtrim((string)$pi['homeURL'], '/');
}
$releaseUrl = $homeURL . '/releases' . ($cpVersion !== '' ? '/tag/' . rawurlencode($cpVersion) : '');

// #20: short state summaries for the collapsible optional cards.
$msgsSet = 0; foreach (($cfg['messages'] ?? []) as $mv) { if (trim((string)$mv) !== '') $msgsSet++; }
$ctrOn = 0; foreach (($commands ?? []) as $cc) { if (!empty($cc['counter']['enabled'])) $ctrOn++; }
$widgetCustom = (($widget['buttonColor'] ?? '') !== '' || ($widget['textColor'] ?? '') !== '' || ($widget['headline'] ?? '') !== '' || $hideBadge);
$fold = [
  'loc'  => !empty($loc['enabled']) ? 'on · ' . (int)($loc['radiusM'] ?? 300) . 'm' : 'off',
  'fair' => ($vlCooldown == 0 && $vlCap == 0) ? 'off'
              : (($vlCooldown > 0 ? (int)$vlCooldown . 's' : '—') . ' · ' . ($vlCap > 0 ? (int)$vlCap . '/hr' : '—')),
  'bot'  => !empty($cfg['turnstileRequired']) ? 'on' : 'off',
  'wg'   => $widgetCustom ? 'custom' : 'default',
  'msgs' => $msgsSet > 0 ? ($msgsSet . ' set') : 'default',
  'ctr'  => $ctrOn > 0 ? ($ctrOn . ' public') : 'private',
];
?>

<style>
  /* CrowdPlay settings page. The page is served inside FPP's chrome (wrap=1), so
     interactive controls use FPP's own Bootstrap 5.3 components (.form-control,
     .form-select, .form-switch, .btn, .card, .badge) and inherit FPP's theme.
     Only a handful of layout helpers, the command-card grid and the small
     schedule popover are scoped here; their colors come from FPP/Bootstrap
     tokens so the page matches FPP in both light and dark. */
  #cpWrap{
    --cp-ink:var(--bs-body-color,#1f2430);
    --cp-muted:var(--bs-secondary-color,#6b7280);
    --cp-line:var(--fpp-border,var(--bs-border-color,#dee2e6));
    --cp-card:var(--fpp-bg-card,var(--bs-body-bg,#fff));
    --cp-bg:var(--fpp-bg-page,var(--bs-tertiary-bg,#f8f9fa));
    --cp-brand:var(--bs-primary,#6d5bff);
    --cp-good:var(--bs-success,#1e9e63);
    --cp-bad:var(--bs-danger,#d6455b);
    max-width:960px; margin:0 auto; padding:4px 2px 48px; color:var(--cp-ink);
  }
  #cpWrap .cp-mark{flex:0 0 auto}
  #cpWrap .cp-sub{color:var(--cp-muted); font-size:.8125rem; line-height:1.45; margin:.25rem 0 .75rem}
  #cpWrap .cp-ci{width:20px;height:20px;flex:0 0 auto;color:var(--cp-brand)}
  #cpWrap .cp-grid2{display:grid; grid-template-columns:1fr 1fr; gap:12px}
  #cpWrap .cp-inline{display:flex; gap:10px; align-items:flex-end; flex-wrap:wrap}
  @media (max-width:560px){ #cpWrap .cp-grid2{grid-template-columns:1fr} }

  /* Command editor: one card per command. */
  #cpWrap .cp-cmds{display:flex; flex-direction:column; gap:12px}
  #cpWrap .cp-cmd{border:1px solid var(--cp-line); border-radius:var(--bs-border-radius,.5rem); padding:14px 15px; background:var(--cp-bg)}
  #cpWrap .cp-cmd-head{display:flex; align-items:center; gap:10px; margin-bottom:13px}
  #cpWrap .cp-cmd-head .f-label{flex:1}
  #cpWrap .cp-cmd-body{display:grid; grid-template-columns:repeat(auto-fit,minmax(150px,1fr)); gap:12px 14px; align-items:end}
  #cpWrap .cp-fld{display:flex; flex-direction:column; gap:4px; min-width:0}
  #cpWrap .cp-fld-wide{grid-column:1 / -1}
  #cpWrap .cp-flab{font-size:.68rem; letter-spacing:.04em; text-transform:uppercase; color:var(--cp-muted); font-weight:700}
  /* Tap-to-reveal field help: an (i) that toggles a readable note (touch, mouse
     and keyboard). No title on it: FPP turns that into a tooltip that would
     cover the next button on a phone. */
  #cpWrap .cp-help{display:inline-flex; align-items:center; justify-content:center; width:44px; height:44px; margin:-10px 0 -10px -6px; padding:0; border:0; background:none; color:var(--cp-muted); font-size:1.15rem; line-height:1; cursor:pointer; vertical-align:middle}
  #cpWrap .cp-help:hover,#cpWrap .cp-help[aria-expanded="true"]{color:var(--cp-ink)}
  #cpWrap .cp-help:focus-visible{outline:2px solid currentColor; outline-offset:-8px; border-radius:50%}
  #cpWrap .cp-help-text{display:block; margin-top:3px; font-size:.72rem; line-height:1.35; color:var(--cp-muted); text-transform:none; letter-spacing:normal; font-weight:400}
  #cpWrap .cp-help-text[hidden]{display:none}
  /* Phones: scroll the wide stats table inside its card, wrap card titles. */
  @media (max-width:560px){ #cpWrap .cp-stats{display:block; overflow-x:auto} #cpWrap summary h2,#cpWrap h2.h6{flex-wrap:wrap} }
  #cpWrap .cp-imgwrap{display:flex; align-items:center; gap:7px; flex-wrap:wrap}
  #cpWrap .f-imgprev{width:34px;height:34px;object-fit:contain;border-radius:6px}
  #cpWrap .f-schedbtn.on{border-color:var(--cp-brand); color:var(--cp-brand)}

  /* Embed snippets + analytics table. */
  #cpWrap .cp-embed{font-family:ui-monospace,Menlo,Consolas,monospace; font-size:12px}
  #cpWrap table.cp-stats{width:100%; border-collapse:collapse; font-size:13px}
  #cpWrap table.cp-stats th{text-align:left; color:var(--cp-muted); font-size:11px; text-transform:uppercase; letter-spacing:.04em; padding:6px 8px; border-bottom:1px solid var(--cp-line)}
  #cpWrap table.cp-stats td{padding:7px 8px; border-bottom:1px solid var(--cp-line)}
  #cpWrap table.cp-stats td.n{text-align:right; font-variant-numeric:tabular-nums; font-weight:600}
  #cpWrap table.cp-stats th.t{text-align:right}
  #cpWrap details.cp-ctr{border-top:1px dashed var(--cp-line); margin-top:4px; padding-top:8px}

  /* Sticky action bar. */
  #cpWrap .cp-actions{position:sticky; bottom:0; display:flex; align-items:center; gap:10px; flex-wrap:wrap;
    background:var(--cp-card); border:1px solid var(--cp-line); border-radius:var(--bs-border-radius,.5rem);
    padding:12px 16px; box-shadow:0 -6px 20px -14px rgba(0,0,0,.3); margin-top:4px}
  #cpWrap #cpMsg{margin-left:auto; font-weight:600; font-size:.85rem; min-height:1.2em}
  @media (max-width:560px){ #cpWrap #cpMsg{margin-left:0; width:100%} }
  #cpWrap .cp-muted{color:var(--cp-muted)}

  /* Per-control schedule popover (small custom floating editor). */
  .cp-schedpop{position:absolute; z-index:1000; background:var(--cp-card); color:var(--cp-ink);
    border:1px solid var(--cp-line); border-radius:var(--bs-border-radius,.5rem); box-shadow:0 14px 34px -12px rgba(0,0,0,.45);
    padding:13px; width:256px; font-size:13px}
  .cp-schedttl{font-weight:600; margin-bottom:7px}
  .cp-sddays{display:flex; gap:5px; flex-wrap:wrap}
  .cp-sd{display:inline-flex; align-items:center; gap:4px; font-size:12px; border:1px solid var(--cp-line);
    border-radius:7px; padding:4px 7px; cursor:pointer; user-select:none}
  .cp-sd input{margin:0}
  .cp-schedhint{font-size:11px; color:var(--cp-muted); margin:6px 0 0}
  .cp-sdtimes{display:flex; gap:12px; margin-top:9px}
  .cp-sdtimes label{display:flex; flex-direction:column; font-size:11px; gap:3px; color:var(--cp-muted)}
  .cp-sdbtns{display:flex; justify-content:space-between; margin-top:12px}

  /* #1: FPP's global input sizing stretches Bootstrap switch/checkbox inputs
     into wide green pills - pin explicit sizes (scoped to the plugin page). */
  #cpWrap .form-check-input{width:1em !important; height:1em !important; flex:0 0 auto; margin-top:.25em}
  #cpWrap .form-switch .form-check-input{width:2em !important}

  /* #20: collapsible optional cards. Collapsed by default; a <summary> shows the
     title + a one-line state summary, so the page stays scannable. */
  #cpWrap details.cp-fold>summary{cursor:pointer; display:flex; align-items:center; gap:10px; list-style:none}
  #cpWrap details.cp-fold>summary::-webkit-details-marker{display:none}
  #cpWrap details.cp-fold>summary>h2{margin-bottom:0 !important}
  #cpWrap details.cp-fold>summary .cp-foldstate{margin-left:auto; font-size:.76rem; font-weight:600; color:var(--cp-muted); text-align:right; white-space:nowrap}
  #cpWrap details.cp-fold>summary::after{content:"\25B8"; color:var(--cp-muted); flex:0 0 auto; transition:transform .15s}
  #cpWrap details.cp-fold[open]>summary::after{transform:rotate(90deg)}
  #cpWrap details.cp-fold[open]>summary{padding-bottom:.35rem}
  #cpWrap details.cp-fold>.cp-foldbody{padding-top:.25rem}
</style>

<div id="cpWrap">
  <header class="cp-hero d-flex align-items-center gap-3 flex-wrap mb-3">
    <svg class="cp-mark" width="44" height="44" viewBox="0 0 512 512" aria-hidden="true">
      <defs>
        <linearGradient id="cpBtn" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#FFD66B"/><stop offset="1" stop-color="#FF9F1C"/></linearGradient>
        <radialGradient id="cpGlow" cx="0.5" cy="0.5" r="0.5"><stop offset="0" stop-color="#FFD66B" stop-opacity="0.95"/><stop offset="1" stop-color="#FFD66B" stop-opacity="0"/></radialGradient>
      </defs>
      <rect x="150" y="86" width="196" height="340" rx="34" fill="#6d5bff"/>
      <rect x="168" y="116" width="160" height="280" rx="16" fill="#1C1340"/>
      <rect x="226" y="100" width="44" height="8" rx="4" fill="#CBB8FF"/>
      <circle cx="248" cy="236" r="104" fill="url(#cpGlow)"/>
      <circle cx="248" cy="236" r="84" fill="none" stroke="#FFD66B" stroke-opacity="0.30" stroke-width="7"/>
      <circle cx="248" cy="236" r="66" fill="none" stroke="#FFD66B" stroke-opacity="0.55" stroke-width="7"/>
      <circle cx="248" cy="236" r="50" fill="url(#cpBtn)"/>
      <g transform="rotate(26 300 360)"><rect x="276" y="236" width="56" height="170" rx="28" fill="#ffffff"/><circle cx="304" cy="250" r="30" fill="#ffffff"/></g>
    </svg>
    <div class="me-auto">
      <h1 class="h4 mb-0 d-flex align-items-center gap-2">CrowdPlay<?php if ($cpVersion !== ''): ?> <span class="badge text-bg-secondary align-middle" style="font-size:.55em"><?= $h($cpVersion) ?></span><?php endif; ?> <a href="<?= $h($releaseUrl) ?>" target="_blank" rel="noopener" class="cp-muted text-decoration-none align-middle" style="font-size:.62rem;font-weight:600" title="What&rsquo;s new in this version (opens GitHub)">Release&nbsp;notes&nbsp;&rarr;</a></h1>
      <div class="text-secondary small">Put the show in their hands.</div>
    </div>
    <span class="badge rounded-pill <?= $configured ? 'text-bg-secondary' : 'text-bg-warning' ?>" id="cpStatusBadge"><?= $configured ? 'Checking…' : 'Not configured' ?></span>
  </header>

  <!-- Global pause banner (issue #6): shown only while visitor control is frozen. -->
  <div id="cpPausedBar" class="alert alert-warning d-flex align-items-center gap-2 py-2 px-3 mb-3<?= $paused ? '' : ' d-none' ?>" role="alert" style="font-size:.85rem">
    <span aria-hidden="true">⏸</span><span><strong>Visitor controls are paused.</strong> Every press is refused with a friendly message until you resume.</span>
  </div>

  <!-- Shown while the running loop can't get a proper answer from the relay. -->
  <div id="cpRelayBar" class="alert alert-danger py-2 px-3 mb-3 d-none" role="alert" style="font-size:.85rem">
    <strong>Visitor presses aren&rsquo;t reaching this player.</strong> <span id="cpRelayWhy"></span> <span id="cpRelaySince"></span>
  </div>

  <form id="cpForm" onsubmit="return false;">
    <!-- Relay -->
    <section class="card mb-3" id="cpCardRelay"><div class="card-body">
      <h2 class="h6 fw-bold d-flex align-items-center gap-2 mb-1"><svg class="cp-ci" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M5 12.5a7 7 0 0 1 14 0"/><path d="M8 15a4 4 0 0 1 8 0"/><circle cx="12" cy="18" r="1.4" fill="currentColor" stroke="none"/></svg>Your show</h2>
      <p class="cp-sub">CrowdPlay is hosted for you &mdash; there's nothing to deploy and no port to open. This player is already connected; just give your show a name.</p>
      <label class="form-label fw-semibold small mb-1" for="showId">Show name <span class="cp-muted fw-normal">&mdash; appears in your embed link; must be unique</span></label>
      <input type="text" class="form-control" id="showId" name="showId" value="<?= $h($showId) ?>" placeholder="my-show">
      <label class="form-label fw-semibold small mb-1 mt-3" for="licenseKey">License key <span class="cp-muted fw-normal">(optional)</span></label>
      <input type="password" class="form-control" id="licenseKey" name="licenseKey" autocomplete="off" value="<?= $h($licenseKey) ?>" placeholder="paste your license key">
      <p class="cp-sub mt-2 mb-0" style="font-size:.78rem">CrowdPlay works without a key. A license key is optional and raises the per-hour and control limits.<?php if ($upgradeUrl !== ''): ?> <a href="<?= $h($upgradeUrl) ?>" target="_blank" rel="noopener">Details</a>.<?php endif; ?></p>
      <!-- Relay URL is hosted for everyone; kept as a hidden field (feeds the embed
           snippet builder and the save path) rather than a self-host setting. -->
      <input type="hidden" id="relayUrl" name="relayUrl" value="<?= $h($relayUrl) ?>">
      <details class="mt-3">
        <summary class="cp-sub mb-0" style="cursor:pointer">Advanced</summary>
        <div class="cp-grid2 mt-2">
          <div><label class="form-label fw-semibold small mb-1" for="fppApi">Local FPP command API</label>
            <input type="text" class="form-control" id="fppApi" name="fppApi" value="<?= $h($fppApi) ?>"></div>
          <div><label class="form-label fw-semibold small mb-1" for="intervalSec">Poll interval seconds (1&ndash;30)</label>
            <input type="number" class="form-control" id="intervalSec" name="intervalSec" min="1" max="30" value="<?= $h($intervalSec) ?>"></div>
        </div>
      </details>
    </div></section>

    <!-- Location -->
    <details class="card mb-3 cp-fold" id="cpCardLoc" data-fold="loc">
      <summary class="card-body cp-foldsum">
      <h2 class="h6 fw-bold d-flex align-items-center gap-2 mb-1"><svg class="cp-ci" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 21s-6-5.3-6-10a6 6 0 1 1 12 0c0 4.7-6 10-6 10z"/><circle cx="12" cy="11" r="2.3"/></svg>Location gating</h2><span class="cp-foldstate"><?= $h($fold['loc']) ?></span></summary>
      <div class="card-body cp-foldbody">
      <p class="cp-sub">Optionally require a visitor to be near the show. Checked at the relay from the visitor's device; coordinates aren't stored.</p>
      <div class="form-check form-switch">
        <input class="form-check-input" type="checkbox" id="locEnabled" name="locEnabled" <?= !empty($loc['enabled']) ? 'checked' : '' ?>>
        <label class="form-check-label fw-semibold" for="locEnabled">Require visitors to be near the show</label>
      </div>
      <div class="cp-inline mt-3">
        <div style="flex:1 1 150px"><label class="form-label fw-semibold small mb-1" for="locLat">Latitude</label>
          <input type="text" class="form-control" id="locLat" name="locLat" value="<?= $h($loc['lat'] ?? '') ?>"></div>
        <div style="flex:1 1 150px"><label class="form-label fw-semibold small mb-1" for="locLon">Longitude</label>
          <input type="text" class="form-control" id="locLon" name="locLon" value="<?= $h($loc['lon'] ?? '') ?>"></div>
        <button type="button" class="btn btn-secondary" onclick="cpUseFppLocation()">Use FPP's location</button>
        <button type="button" class="btn btn-secondary" onclick="cpUseMyLocation()">Use my location</button>
      </div>
      <p class="cp-sub mt-2">&ldquo;Use FPP's location&rdquo; pulls the coordinates FPP already has in <strong>Settings &rarr; Localization</strong> (works here on FPP's HTTP page). &ldquo;Use my location&rdquo; reads this device's GPS but needs an HTTPS page. You can also <a href="https://www.google.com/maps" target="_blank" rel="noopener">look up your coordinates</a> (right-click your spot in Google Maps) and type them in.</p>
      <div class="cp-grid2">
        <div><label class="form-label fw-semibold small mb-1" for="locRadius">Allowed radius (m)</label>
          <input type="number" class="form-control" id="locRadius" name="locRadius" min="0" value="<?= $h($loc['radiusM'] ?? 300) ?>"></div>
        <div><label class="form-label fw-semibold small mb-1" for="locTolerance">Device tolerance (m) <span class="cp-muted fw-normal">&mdash; GPS drift</span></label>
          <input type="number" class="form-control" id="locTolerance" name="locTolerance" min="0" value="<?= $h($loc['toleranceM'] ?? 50) ?>"></div>
      </div>
      <label class="form-label fw-semibold small mb-1 mt-3" for="locOnDenied">If the visitor denies location permission</label>
      <select class="form-select" id="locOnDenied" name="locOnDenied">
        <option value="strict" <?= (($loc['onDenied'] ?? 'strict') === 'strict') ? 'selected' : '' ?>>Deny the request (strict)</option>
        <option value="lenient" <?= (($loc['onDenied'] ?? '') === 'lenient') ? 'selected' : '' ?>>Allow anyway (lenient)</option>
      </select>
    </div></details>

    <!-- Fair play: per-visitor limits -->
    <details class="card mb-3 cp-fold" id="cpCardFair" data-fold="fair">
      <summary class="card-body cp-foldsum">
      <h2 class="h6 fw-bold d-flex align-items-center gap-2 mb-1"><svg class="cp-ci" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 3v18M6 7h12M9 7l-3 6a3 3 0 0 0 6 0L9 7zM15 7l-3 6a3 3 0 0 0 6 0l-3-6z"/></svg>Fair play &mdash; per-visitor limits</h2><span class="cp-foldstate"><?= $h($fold['fair']) ?></span></summary>
      <div class="card-body cp-foldbody">
      <p class="cp-sub">Keep one person from hogging a button all night. These apply <strong>per visitor</strong> (by their device/network) across <strong>all</strong> your controls, so everyone else keeps playing. Set either field to <strong>0</strong> to turn it off. (A determined abuser can change networks to get a new identity &mdash; turn on the human check below to raise the bar further.)</p>
      <?php
        // Short hover helpers for each Fair-play field (issue follow-up): applied
        // to BOTH the label and the input box so a hover over either shows it.
        $tipCooldown = 'The shortest time one visitor must wait between their own presses, across all your controls. Stops rapid repeat-tapping. 0 turns it off.';
        $tipCap      = 'The most presses one visitor can make in any rolling 60-minute window, across all your controls. 0 turns it off.';
        $tipDaily    = 'The most presses one visitor can make in a single show night, across all controls. Resets daily in your show time zone. 0 turns it off.';
        $tipCtrlDay  = 'The most presses one visitor can make on a single control per night. Lets them spread presses across controls but not spam just one. 0 turns it off.';
      ?>
      <div class="cp-grid2 mt-2">
        <div><label class="form-label fw-semibold small mb-1" for="vlCooldown">Seconds between a visitor&rsquo;s own presses <button type="button" class="cp-help" aria-label="Help" aria-expanded="false">&#9432;</button></label>
          <span class="cp-help-text" hidden><?= $h($tipCooldown) ?></span>
          <input type="number" class="form-control" id="vlCooldown" name="vlCooldown" min="0" max="86400" value="<?= $h($vlCooldown) ?>"></div>
        <div><label class="form-label fw-semibold small mb-1" for="vlCap">Max presses per visitor per hour <button type="button" class="cp-help" aria-label="Help" aria-expanded="false">&#9432;</button></label>
          <span class="cp-help-text" hidden><?= $h($tipCap) ?></span>
          <input type="number" class="form-control" id="vlCap" name="vlCap" min="0" max="100000" value="<?= $h($vlCap) ?>"></div>
      </div>
      <div class="cp-grid2 mt-2">
        <div><label class="form-label fw-semibold small mb-1" for="vlDaily">Max presses per visitor per night <span class="cp-muted fw-normal">&mdash; 0 = off</span> <button type="button" class="cp-help" aria-label="Help" aria-expanded="false">&#9432;</button></label>
          <span class="cp-help-text" hidden><?= $h($tipDaily) ?></span>
          <input type="number" class="form-control" id="vlDaily" name="vlDaily" min="0" max="100000" value="<?= $h($vlDaily) ?>"></div>
        <div><label class="form-label fw-semibold small mb-1" for="vlControlDaily">Max per visitor, per control, per night <span class="cp-muted fw-normal">&mdash; 0 = off</span> <button type="button" class="cp-help" aria-label="Help" aria-expanded="false">&#9432;</button></label>
          <span class="cp-help-text" hidden><?= $h($tipCtrlDay) ?></span>
          <input type="number" class="form-control" id="vlControlDaily" name="vlControlDaily" min="0" max="100000" value="<?= $h($vlCtrlDay) ?>"></div>
      </div>
      <p class="cp-sub mt-2 mb-0">The per-night budgets reset each day in your <strong>Show time zone</strong> (set under Exposed commands).</p>
    </div></details>

    <!-- Bot protection -->
    <details class="card mb-3 cp-fold" id="cpCardBot" data-fold="bot">
      <summary class="card-body cp-foldsum">
      <h2 class="h6 fw-bold d-flex align-items-center gap-2 mb-1"><svg class="cp-ci" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 3l7 3v5c0 4.5-3 7.8-7 9-4-1.2-7-4.5-7-9V6z"/><path d="M9 12l2 2 4-4"/></svg>Bot protection</h2><span class="cp-foldstate"><?= $h($fold['bot']) ?></span></summary>
      <div class="card-body cp-foldbody">
      <p class="cp-sub">Add a Cloudflare &ldquo;confirm you&rsquo;re human&rdquo; check before a press goes through. <strong>Off by default</strong> &mdash; the relay already rate-limits every press (cooldown, per-visitor burst limit, hourly cap, duplicate-press guard), so most shows don&rsquo;t need this. Turning it on can occasionally show a challenge, and some phone browsers struggle with it inside an embedded page, so leave it off unless you&rsquo;re seeing abuse.</p>
      <div class="form-check form-switch">
        <input class="form-check-input" type="checkbox" id="tsRequired" name="tsRequired" <?= !empty($cfg['turnstileRequired']) ? 'checked' : '' ?>>
        <label class="form-check-label fw-semibold" for="tsRequired">Require a human check (Turnstile)</label>
      </div>
    </div></details>

    <!-- Commands -->
    <section class="card mb-3" id="cpCardCmd"><div class="card-body">
      <h2 class="h6 fw-bold d-flex align-items-center gap-2 mb-1"><svg class="cp-ci" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="16" rx="2.5"/><path d="M7 9h6M7 13h10"/></svg>Exposed commands</h2>
      <p class="cp-sub">Only commands you add here can be triggered. For each one, pick a <b>Command Preset</b> you built in FPP (Content&nbsp;Setup&nbsp;&rarr;&nbsp;Command&nbsp;Presets &mdash; easiest, no JSON) or a raw FPP command with its arguments. What you pick stays on this player &mdash; the relay only learns the label, lane, cooldown, duration and (optional) button image.</p>
      <div id="cpCmdBody" class="cp-cmds"></div>
      <button type="button" class="btn btn-outline-primary w-100 mt-3" onclick="cpAddRow()">+ Add command</button>
      <p class="cp-sub mt-3 mb-0">Without a license key, a show can expose up to <b>3</b> controls and take <b>30</b> presses per hour (shared across all controls). A license key raises both limits. <b>Custom button images</b> are a licensed feature &mdash; add a PNG/JPG/WEBP/GIF (max 512&nbsp;KB) per control; free shows show plain text buttons.</p>
      <div class="d-flex align-items-center gap-2 flex-wrap mt-3">
        <label class="form-label fw-semibold small mb-0" for="showTz">Show time zone</label>
        <?php
          $tzList = ['America/New_York','America/Chicago','America/Denver','America/Phoenix',
                     'America/Los_Angeles','America/Anchorage','Pacific/Honolulu','America/Toronto',
                     'America/Halifax','America/Puerto_Rico','Europe/London','Europe/Paris',
                     'Europe/Berlin','Australia/Sydney','Pacific/Auckland','UTC'];
          if ($showTz !== '' && !in_array($showTz, $tzList, true)) array_unshift($tzList, $showTz);
        ?>
        <select class="form-select form-select-sm" id="showTz" name="showTz" style="max-width:260px">
          <?php foreach ($tzList as $tz): ?>
            <option value="<?= $h($tz) ?>" <?= ($showTz === $tz ? 'selected' : '') ?>><?= $h($tz) ?></option>
          <?php endforeach; ?>
        </select>
        <span class="cp-muted small">Used for the per-control <b>Schedule</b> windows above.</span>
      </div>
    </div></section>

    <!-- Widget appearance (premium) -->
    <details class="card mb-3 cp-fold" id="cpCardStyle" data-fold="wg">
      <summary class="card-body cp-foldsum">
      <h2 class="h6 fw-bold d-flex align-items-center gap-2 mb-1"><svg class="cp-ci" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 3a9 9 0 1 0 0 18c1.2 0 2-.9 2-2 0-1.2-1-1.8-1-2.8 0-.7.6-1.2 1.4-1.2H17a4 4 0 0 0 4-4c0-4.4-4-8-9-8z"/><circle cx="7.5" cy="10.5" r="1.1" fill="currentColor" stroke="none"/><circle cx="12" cy="7.5" r="1.1" fill="currentColor" stroke="none"/><circle cx="16.5" cy="10.5" r="1.1" fill="currentColor" stroke="none"/></svg>Widget appearance</h2><span class="cp-foldstate"><?= $h($fold['wg']) ?></span></summary>
      <div class="card-body cp-foldbody">
      <p class="cp-sub">Match the buttons to your site. Applied on licensed shows; without a license key the widget uses the default look. Changes apply when you Save.</p>
      <div class="cp-grid2">
        <div><label class="form-label fw-semibold small mb-1" for="wgButtonColor">Button color</label>
          <input type="color" class="form-control form-control-color" id="wgButtonColor" name="wgButtonColor" value="<?= $h(($widget['buttonColor'] ?? '') ?: '#6d5bff') ?>"></div>
        <div><label class="form-label fw-semibold small mb-1" for="wgTextColor">Text color</label>
          <input type="color" class="form-control form-control-color" id="wgTextColor" name="wgTextColor" value="<?= $h(($widget['textColor'] ?? '') ?: '#ffffff') ?>"></div>
      </div>
      <label class="form-label fw-semibold small mb-1 mt-3" for="wgHeadline">Headline <span class="cp-muted fw-normal">&mdash; shown above the buttons; optional</span></label>
      <input type="text" class="form-control" id="wgHeadline" name="wgHeadline" maxlength="60" value="<?= $h($widget['headline'] ?? '') ?>" placeholder="Control the lights!">
      <div class="form-check form-switch mt-3">
        <input class="form-check-input" type="checkbox" id="wgHideBadge" name="wgHideBadge" <?= $hideBadge ? 'checked' : '' ?>>
        <label class="form-check-label fw-semibold" for="wgHideBadge">Hide the &ldquo;Powered by CrowdPlay&rdquo; badge <span class="badge text-bg-light border ms-1">licensed</span></label>
      </div>
      <p class="cp-sub mt-1 mb-0">Off by default &mdash; the small badge appears on every widget. Turning it off needs a license key; the relay keeps the badge on free shows.</p>
    </div></details>

    <!-- Custom messages (licensed) -->
    <details class="card mb-3 cp-fold" id="cpCardMsgs" data-fold="msgs">
      <summary class="card-body cp-foldsum">
      <h2 class="h6 fw-bold d-flex align-items-center gap-2 mb-1"><svg class="cp-ci" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>Custom messages <span class="badge text-bg-light border ms-1">licensed</span></h2><span class="cp-foldstate"><?= $h($fold['msgs']) ?></span></summary>
      <div class="card-body cp-foldbody">
      <p class="cp-sub">Put the little messages visitors see in your own voice. Leave a field blank to use the default shown in it. Applied on licensed shows &mdash; without a license key the widget uses the defaults. <strong>Save</strong> to apply.</p>
      <p class="cp-sub mb-2">Placeholders you can use: <code>{s}</code> = seconds left (cooldown messages), <code>{n}</code> = place in line (sent message), <code>{eta}</code> = estimated wait, e.g. &ldquo;1m30s&rdquo; (sent message), <code>{when}</code> = when it reopens (closed message).</p>
      <div class="mb-2"><label class="form-label fw-semibold small mb-1" for="msg_success">Button pressed (success)</label>
        <input type="text" class="form-control" id="msg_success" name="msg_success" maxlength="200" value="<?= $h($msgs['success'] ?? '') ?>" placeholder="Sent ✓ - #{n} in line (~{eta})"></div>
      <div class="mb-2"><label class="form-label fw-semibold small mb-1" for="msg_cooldown">Control cooling down</label>
        <input type="text" class="form-control" id="msg_cooldown" name="msg_cooldown" maxlength="200" value="<?= $h($msgs['cooldown'] ?? '') ?>" placeholder="Just a moment - try again in {s}s."></div>
      <div class="mb-2"><label class="form-label fw-semibold small mb-1" for="msg_viewerCooldown">Same visitor too soon (fair play)</label>
        <input type="text" class="form-control" id="msg_viewerCooldown" name="msg_viewerCooldown" maxlength="200" value="<?= $h($msgs['viewerCooldown'] ?? '') ?>" placeholder="Your next turn is in {s}s - let others have a go!"></div>
      <div class="mb-2"><label class="form-label fw-semibold small mb-1" for="msg_viewerCap">Visitor hit their hourly limit (fair play)</label>
        <input type="text" class="form-control" id="msg_viewerCap" name="msg_viewerCap" maxlength="200" value="<?= $h($msgs['viewerCap'] ?? '') ?>" placeholder="You've had your turns for now - give someone else a chance!"></div>
      <div class="mb-2"><label class="form-label fw-semibold small mb-1" for="msg_alreadyQueued">Already on its way</label>
        <input type="text" class="form-control" id="msg_alreadyQueued" name="msg_alreadyQueued" maxlength="200" value="<?= $h($msgs['alreadyQueued'] ?? '') ?>" placeholder="Already on its way!"></div>
      <div class="mb-2"><label class="form-label fw-semibold small mb-1" for="msg_outsideHours">Control closed (outside its hours)</label>
        <input type="text" class="form-control" id="msg_outsideHours" name="msg_outsideHours" maxlength="200" value="<?= $h($msgs['outsideHours'] ?? '') ?>" placeholder="This one opens {when} - check back then!"></div>
      <div class="mb-2"><label class="form-label fw-semibold small mb-1" for="msg_paused">Controls paused (kill switch)</label>
        <input type="text" class="form-control" id="msg_paused" name="msg_paused" maxlength="200" value="<?= $h($msgs['paused'] ?? '') ?>" placeholder="The show paused the controls for a moment — check back soon! 🎄"></div>
      <div class="mb-2"><label class="form-label fw-semibold small mb-1" for="msg_viewerDailyCap">Visitor hit their nightly limit (fair play)</label>
        <input type="text" class="form-control" id="msg_viewerDailyCap" name="msg_viewerDailyCap" maxlength="200" value="<?= $h($msgs['viewerDailyCap'] ?? '') ?>" placeholder="That's all your turns for tonight — come back tomorrow! 🎄"></div>
      <div class="mb-0"><label class="form-label fw-semibold small mb-1" for="msg_viewerControlDailyCap">Visitor maxed out one control for the night</label>
        <input type="text" class="form-control" id="msg_viewerControlDailyCap" name="msg_viewerControlDailyCap" maxlength="200" value="<?= $h($msgs['viewerControlDailyCap'] ?? '') ?>" placeholder="You've maxed out this one for today — try another! 🎁"></div>
    </div></details>

    <!-- Embed -->
    <section class="card mb-3" id="cpCardEmbed"><div class="card-body">
      <h2 class="h6 fw-bold d-flex align-items-center gap-2 mb-1"><svg class="cp-ci" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M8 9l-4 3 4 3M16 9l4 3-4 3"/></svg>Embed</h2>
      <p class="cp-sub">Each control is its own button, so you can place them anywhere on your site or Remote Falcon page. Copy one snippet per control below &mdash; or grab all buttons as a single widget.</p>
      <label class="form-label fw-semibold small mb-1" for="cpEmbed">One button per control <span class="cp-muted fw-normal">&mdash; paste each wherever you like</span></label>
      <textarea class="form-control cp-embed" id="cpEmbed" rows="8" readonly onclick="this.select()"></textarea>
      <button type="button" class="btn btn-secondary btn-sm mt-2" onclick="cpCopyEmbed()">Copy per-control code</button>
      <details class="mt-3">
        <summary class="cp-sub mb-0" style="cursor:pointer">Or: all buttons as one widget</summary>
        <textarea class="form-control cp-embed mt-2" id="cpEmbedAll" rows="3" readonly onclick="this.select()"></textarea>
        <button type="button" class="btn btn-secondary btn-sm mt-2" onclick="cpCopyEmbed('cpEmbedAll')">Copy single-widget code</button>
      </details>
      <!-- QR code (issue #14): a scannable link straight to the full widget, for a
           printed yard sign. Generated entirely in the browser (vendored library,
           no network), so it works on an offline FPP box. -->
      <div class="mt-3" id="cpQrWrap">
        <button type="button" class="btn btn-secondary btn-sm" onclick="cpShowQr()">Show QR code</button>
        <span class="cp-muted small ms-2">A scan-to-play link to your full widget &mdash; print it for a yard sign.</span>
        <div id="cpQrBox" class="mt-2" style="display:none">
          <img id="cpQrImg" alt="QR code linking to your CrowdPlay show" width="200" height="200" style="image-rendering:pixelated;background:#fff;border:1px solid var(--cp-line);border-radius:8px;padding:6px">
          <div class="mt-2 d-flex gap-2 flex-wrap align-items-center">
            <a id="cpQrDl" class="btn btn-outline-secondary btn-sm" download="crowdplay-qr.png" href="#">Download PNG</a>
            <code id="cpQrUrl" class="small cp-muted" style="word-break:break-all"></code>
          </div>
        </div>
      </div>
    </div></section>

    <!-- Counters & analytics -->
    <details class="card mb-3 cp-fold" id="cpCardStats" data-fold="ctr">
      <summary class="card-body cp-foldsum">
      <h2 class="h6 fw-bold d-flex align-items-center gap-2 mb-1"><svg class="cp-ci" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/></svg>Counters &amp; analytics</h2><span class="cp-foldstate"><?= $h($fold['ctr']) ?></span></summary>
      <div class="card-body cp-foldbody">
      <p class="cp-sub">How many times each control has actually run on this player, over several time windows &mdash; counted locally so it works online or not. Turn a control's <b>Public counter</b> (in its card above) on to show these numbers on your own site. Denial diagnostics are a licensed extra.</p>
      <div id="cpStats" class="cp-muted">Loading&hellip;</div>
      <button type="button" class="btn btn-secondary btn-sm mt-3" onclick="cpLoadCounts()">Refresh</button>
      <hr class="my-3">
      <div class="fw-semibold small mb-1">Moderation <span class="cp-muted fw-normal">&mdash; block an abusive visitor. IPs are hashed; no addresses are ever stored.</span></div>
      <div id="cpMod" class="cp-muted small">Loading&hellip;</div>
      <button type="button" class="btn btn-secondary btn-sm mt-2" onclick="cpLoadModeration()">Refresh moderation</button>
    </div></details>

    <div class="cp-actions">
      <button type="button" class="btn btn-primary" onclick="cpSave()">Save</button>
      <button type="button" class="btn btn-secondary" onclick="cpStart()">Start now</button>
      <button type="button" class="btn btn-secondary" onclick="cpStop()">Stop now</button>
      <!-- Instant pause/resume (issue #6): freezes visitor control without a
           Stop/Start. Separate from the main Save so it takes effect at once. -->
      <button type="button" id="cpPauseBtn" data-paused="<?= $paused ? '1' : '0' ?>" class="btn <?= $paused ? 'btn-warning' : 'btn-outline-warning' ?>" onclick="cpTogglePause()" title="Instantly freeze or resume all visitor control — no Stop/Start needed"><?= $paused ? 'Resume controls' : 'Pause controls' ?></button>
      <span id="cpMsg"></span>
    </div>
    <p class="cp-sub mt-2" style="font-size:.78rem"><b>Start now</b> works immediately. To have CrowdPlay start automatically before your show, add the <b>CrowdPlay&nbsp;-&nbsp;Start</b> command to your schedule.</p>
  </form>
</div>

<!-- Vendored QR generator (qrcode-generator 1.4.4, MIT). Inlined so it needs no
     network and works on an offline FPP box. Exposes a global `qrcode()`. -->
<script><?php @readfile($cpRoot . '/www/vendor/qrcode.min.js'); ?></script>
<script>
const CP_PLUGIN = 'fpp-CrowdPlay';
const cpUrl = (p) => 'plugin.php?plugin=' + CP_PLUGIN + '&nopage=1&page=www/' + p;
const EXISTING = <?= json_encode($commands ?: [], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
function msg(t, err){ const m=document.getElementById('cpMsg'); m.textContent=t; m.style.color = err ? 'var(--cp-bad)' : 'var(--cp-good)'; }

// A control runs either a saved FPP Command Preset (easiest - you build it in
// FPP with dropdowns, no JSON) or a raw FPP command + args. Both lists are
// loaded from FPP: presets from /api/configfile/commandPresets.json, commands
// from /api/commands. An option's value is "preset:<name>" or "cmd:<name>".
let cpFppCmdNames = [];
let cpFppPresets  = [];
function cpMkOpt(type, name){
  const o=document.createElement('option');
  o.value=type+':'+name; o.dataset.type=type; o.dataset.name=name; o.textContent=name;
  return o;
}
// Show the Args box only for a raw command; a preset carries its own args.
function cpSyncArgsVisibility(sel){
  const card=sel.closest('.cp-cmd'); if(!card) return;
  const args=card.querySelector('.f-args'); if(!args) return;
  const opt=sel.selectedOptions && sel.selectedOptions[0];
  const isPreset = opt && opt.dataset.type==='preset';
  // A preset carries its own args, so hide the Args field entirely for presets
  // (it's only meaningful for a raw FPP command).
  const fld=args.closest('.cp-fld'); if(fld) fld.style.display = isPreset ? 'none' : '';
  args.disabled = !!isPreset;
  if(isPreset) args.value='';
}
// Build a row's dropdown (grouped presets + commands), keeping the saved value
// even if the lists haven't loaded yet or FPP no longer lists it.
function cpFillCmdSelect(sel, selected){
  const want = (selected != null && selected !== '') ? selected : (sel.value || sel.dataset.value || '');
  sel.innerHTML = '';
  const ph=document.createElement('option'); ph.value=''; ph.textContent='— choose a command —'; sel.appendChild(ph);
  if(cpFppPresets.length){
    const g=document.createElement('optgroup'); g.label='Command Presets';
    cpFppPresets.slice().sort((a,b)=>a.localeCompare(b)).forEach(n=>g.appendChild(cpMkOpt('preset',n)));
    sel.appendChild(g);
  }
  const g2=document.createElement('optgroup'); g2.label = cpFppPresets.length ? 'FPP Commands (advanced)' : 'FPP Commands';
  cpFppCmdNames.slice().sort((a,b)=>a.localeCompare(b)).forEach(n=>g2.appendChild(cpMkOpt('cmd',n)));
  sel.appendChild(g2);
  sel.value = want || '';
  if((want||'') && sel.value !== want){            // saved value not in the lists - keep it anyway
    const i=want.indexOf(':'); const type=want.slice(0,i)==='preset'?'preset':'cmd'; const name=want.slice(i+1);
    sel.appendChild(cpMkOpt(type, name)); sel.value=want;
  }
  sel.dataset.value = sel.value;
  cpSyncArgsVisibility(sel);
  sel.onchange = () => { sel.dataset.value = sel.value; cpSyncArgsVisibility(sel); };
}
// Re-populate every row's dropdown once a list arrives, preserving each choice.
function cpRefreshCmdSelects(){
  document.querySelectorAll('#cpCmdBody .f-cmd').forEach(sel => cpFillCmdSelect(sel, sel.value || sel.dataset.value || ''));
}

// A command is one card: a prominent Label + Runs picker at the top, then a
// labeled grid of the rest (timing, behavior, schedule, image, visibility).
// Field classes (.f-label, .f-cmd, ...) are unchanged so the collector and all
// the wiring keep working.
const CP_FLD = (cls, labelHtml, controlHtml, help) =>
  '<div class="cp-fld ' + cls + '">'
  + '<span class="cp-flab">' + labelHtml
  + (help ? ' <button type="button" class="cp-help" aria-label="Help" aria-expanded="false">&#9432;</button>' : '')
  + '</span>'
  + (help ? '<span class="cp-help-text" hidden>' + help + '</span>' : '')
  + controlHtml + '</div>';
function cpRow(c = {}) {
  const card = document.createElement('div');
  card.className = 'cp-cmd';
  card.innerHTML =
    '<div class="cp-cmd-head">'
      + '<input type="text" class="form-control f-label" placeholder="Button label — e.g. Make Santa Wave" title="The button text your visitors see.">'
      + '<button type="button" class="btn btn-sm btn-outline-secondary cp-test" title="Run this now on the player to try it — doesn\'t count toward stats or limits (Save first)">Test</button>'
      + '<button type="button" class="btn btn-sm btn-outline-danger cp-rm" title="Remove this command" aria-label="Remove command" onclick="this.closest(\'.cp-cmd\').remove()">&times;</button>'
    + '</div>'
    + '<div class="cp-cmd-body">'
      + CP_FLD('cp-fld-wide', 'Runs',
          '<select class="form-select form-select-sm f-cmd"></select>',
          'What this control runs: a saved FPP Command Preset (it carries its own arguments), or an FPP Command. It does exactly what that command does in FPP: an effect plays on top of the show, but Start Playlist or Stop Now will interrupt it. Manage these in FPP under Content Setup.')
      + CP_FLD('cp-fld-wide f-argsfld', 'Args (JSON)',
          '<input type="text" class="form-control form-control-sm f-args" placeholder="[]">',
          'Only for a raw FPP Command (a preset carries its own). A JSON array of arguments in order, e.g. [&quot;Wave.fseq&quot;, false, true, true]. Leave blank for none.')
      + CP_FLD('', 'Lane',
          '<input type="text" class="form-control form-control-sm f-lane" value="default">',
          'Resource-group name. Same lane = presses run one at a time (queued); different lanes run at once. Put controls that share a prop on the same lane. &quot;default&quot; is fine if unsure.')
      + CP_FLD('', 'Cooldown (s)',
          '<input type="number" class="form-control form-control-sm f-cool" min="0" value="0">',
          'Minimum seconds before this control can be pressed again, by anyone. Prevents spamming. 0 = no cooldown.')
      + CP_FLD('', 'Duration (s)',
          '<input type="number" class="form-control form-control-sm f-dur" min="0" value="0">',
          'How long the effect runs before its lane frees up. Paces the queue when a press has no natural end. 0 = treat as instant.')
      + CP_FLD('', 'ID',
          '<input type="text" class="form-control form-control-sm f-id" placeholder="auto from label">',
          'Internal id, also used in the embed URL. Leave blank to auto-fill it from the Label. Must be unique.')
      + CP_FLD('', 'Schedule',
          '<span class="cp-schedcell"><input type="hidden" class="f-sched">'
            + '<button type="button" class="btn btn-sm btn-outline-secondary f-schedbtn" title="Set days/hours this control is available" style="white-space:nowrap">Always</button></span>',
          'Optional (premium): limit this control to certain days/hours. Outside its window visitors see it disabled with a &quot;Back &lt;when&gt;&quot; note. Times use the Show time zone below.')
      + CP_FLD('', 'Image',
          '<div class="cp-imgwrap">'
            + '<img class="f-imgprev" alt="" style="display:none">'
            + '<input type="hidden" class="f-img">'
            + '<input type="file" class="f-imgfile" accept="image/png,image/jpeg,image/webp,image/gif,image/svg+xml" style="display:none">'
            + '<button type="button" class="btn btn-sm btn-outline-secondary f-imgbtn">Add</button>'
            + '<button type="button" class="btn btn-sm btn-outline-secondary f-imgclr" title="Remove image" style="display:none">&times;</button>'
          + '</div>',
          'Optional button background image (premium). PNG, JPG, WEBP, GIF or SVG, up to 512 KB. SVG scales crispest.')
      + CP_FLD('', 'Public',
          '<div class="form-check form-switch mb-0"><input class="form-check-input f-pub" type="checkbox" checked><span class="form-check-label small">Visible to visitors</span></div>',
          'If checked, visitors can see and press this control. Uncheck to keep it owner-only / hidden from the widget.')
      + '<details class="cp-ctr cp-fld-wide">'
        + '<summary class="cp-flab" style="cursor:pointer">Public counter</summary>'
        + '<div class="pt-2">'
          + '<div class="form-check form-switch mb-2"><input class="form-check-input f-ctr-en" type="checkbox"><span class="form-check-label small">Show a public counter for this control</span></div>'
          + '<label class="form-label small mb-1">Noun <span class="cp-muted fw-normal">&mdash; &ldquo;{n} <b>cups of cocoa delivered</b> this year&rdquo;</span></label>'
          + '<input type="text" class="form-control form-control-sm f-ctr-noun" maxlength="40" placeholder="cups of cocoa delivered">'
          + '<div class="small fw-semibold mt-2 mb-1">Windows to show publicly</div>'
          + '<div class="d-flex flex-wrap gap-2">'
            + '<label class="cp-sd"><input type="checkbox" class="f-ctr-win" value="today">Today</label>'
            + '<label class="cp-sd"><input type="checkbox" class="f-ctr-win" value="week">This week</label>'
            + '<label class="cp-sd"><input type="checkbox" class="f-ctr-win" value="month">This month</label>'
            + '<label class="cp-sd"><input type="checkbox" class="f-ctr-win" value="year">This year</label>'
            + '<label class="cp-sd"><input type="checkbox" class="f-ctr-win" value="lastYear">Last year</label>'
            + '<label class="cp-sd"><input type="checkbox" class="f-ctr-win" value="lifetime">Lifetime</label>'
          + '</div>'
          + '<div class="cp-grid2 mt-2">'
            + '<div><label class="form-label small mb-1">Starting count <span class="cp-muted fw-normal">(optional)</span></label><input type="number" class="form-control form-control-sm f-ctr-seed" min="0" placeholder="0"></div>'
            + '<div><label class="form-label small mb-1">Counted as of year</label><input type="number" class="form-control form-control-sm f-ctr-seedyear" min="2000" max="2100" placeholder="e.g. 2024"></div>'
          + '</div>'
          + '<div class="form-check form-switch mt-2"><input class="form-check-input f-ctr-btn" type="checkbox"><span class="form-check-label small">Also show the count on the trigger button</span></div>'
          + '<label class="form-label small mb-1 mt-2">Embed this counter on your site</label>'
          + '<textarea class="form-control cp-embed f-ctr-embed" rows="2" readonly onclick="this.select()"></textarea>'
        + '</div>'
      + '</details>'
    + '</div>';
  card.querySelector('.f-label').value = c.label || '';
  card.querySelector('.f-id').value = c.id || '';
  card.querySelector('.f-args').value = (c.args && c.args.length) ? JSON.stringify(c.args) : '';
  cpFillCmdSelect(card.querySelector('.f-cmd'),
    c.preset ? ('preset:'+c.preset) : (c.fppCommand ? ('cmd:'+c.fppCommand) : ''));
  card.querySelector('.f-lane').value = c.lane || 'default';
  card.querySelector('.f-cool').value = c.cooldownSec || 0;
  card.querySelector('.f-dur').value = c.durationSec || 0;
  card.querySelector('.f-pub').checked = (c.publicSafe !== false);
  card.querySelector('.f-img').value = c.image || '';
  cpImgRender(card);
  cpImgWire(card);
  card.querySelector('.f-sched').value = (c.schedule && typeof c.schedule==='object') ? JSON.stringify(c.schedule) : '';
  cpSchedRender(card);
  cpSchedWire(card);
  // Public counter config.
  const ctr = (c.counter && typeof c.counter==='object') ? c.counter : {};
  card.querySelector('.f-ctr-en').checked = !!ctr.enabled;
  card.querySelector('.f-ctr-noun').value = ctr.noun || '';
  (Array.isArray(ctr.windows) ? ctr.windows : []).forEach(w=>{ const cb=card.querySelector('.f-ctr-win[value="'+w+'"]'); if(cb) cb.checked=true; });
  card.querySelector('.f-ctr-seed').value = ctr.seed || '';
  card.querySelector('.f-ctr-seedyear').value = ctr.seedYear || '';
  card.querySelector('.f-ctr-btn').checked = !!ctr.showOnButton;
  cpCtrEmbed(card);
  card.querySelector('.cp-test').onclick = () => cpTestRow(card);
  return card;
}

// Owner preview/test (issue #7): run this control locally on the player to try
// it, bypassing the relay — so it consumes no cap and doesn't move the counters.
// Runs the SAVED command by id (cp_exec.sh enforces the allowlist), so Save first.
async function cpTestRow(card){
  const id = card.querySelector('.f-id').value.trim()
    || card.querySelector('.f-label').value.trim().toLowerCase().replace(/[^a-z0-9]+/g,'-').replace(/^-+|-+$/g,'');
  if(!id){ msg('Give this control a label first.', true); return; }
  const btn=card.querySelector('.cp-test'); const was=btn.textContent;
  btn.disabled=true; btn.textContent='Testing…';
  try{
    const fd=new FormData(); fd.set('id', id);
    const r=await fetch(cpUrl('test_run.php'),{method:'POST',body:fd,cache:'no-store'});
    const d=await r.json();
    if(d && d.ok) msg('Test fired ✓ — ran “'+id+'” on the player (not counted, no limits).');
    else msg((d && d.message) || 'Test failed.', true);
  }catch(e){ msg('Test failed — is FPPD running?', true); }
  finally{ btn.disabled=false; btn.textContent=was; }
}
function cpAddRow(c){ document.getElementById('cpCmdBody').appendChild(cpRow(c)); }

// Per-control image (premium). The stored value is the relay-relative path
// (/img/...) that register sends on; preview against the relay origin.
function cpImgRender(tr){
  const path = tr.querySelector('.f-img').value || '';
  const prev = tr.querySelector('.f-imgprev');
  const add  = tr.querySelector('.f-imgbtn');
  const clr  = tr.querySelector('.f-imgclr');
  if(path){
    // Load the preview through the plugin's own origin (img.php proxy): FPP's
    // UI sets a strict CSP (img-src 'self') that blocks loading the image
    // straight from the relay origin.
    prev.src = cpUrl('img.php') + '&src=' + encodeURIComponent(path);
    prev.style.display='inline-block'; clr.style.display='inline-block'; add.textContent='Change';
  } else {
    prev.removeAttribute('src'); prev.style.display='none'; clr.style.display='none'; add.textContent='Add';
  }
}
function cpImgWire(tr){
  const file = tr.querySelector('.f-imgfile');
  tr.querySelector('.f-imgbtn').onclick = ()=> file.click();
  tr.querySelector('.f-imgclr').onclick = ()=>{ tr.querySelector('.f-img').value=''; file.value=''; cpImgRender(tr); };
  file.onchange = async ()=>{
    const f = file.files && file.files[0]; if(!f) return;
    if(f.size > 512*1024){ msg('Image too large (max 512 KB).', true); file.value=''; return; }
    const add = tr.querySelector('.f-imgbtn'); const was = add.textContent; add.textContent='Uploading…'; add.disabled=true;
    try{
      const res = await fetch(cpUrl('upload.php'), { method:'POST', headers:{'Content-Type': f.type}, body: f });
      const d = await res.json().catch(()=>({}));
      if(res.ok && d && d.ok && d.url){ tr.querySelector('.f-img').value = d.url; cpImgRender(tr); msg('Image added — press Save to publish it.', false); }
      else { msg((d && d.message) || 'Upload failed.', true); }
    } catch(e){ msg('Upload failed: '+e, true); }
    finally { add.disabled=false; if(tr.querySelector('.f-img').value==='') add.textContent=was; file.value=''; }
  };
}

// ---- Per-control schedule (premium). A small popover edits days + a start/end
// time; the result is stored as JSON in the row's hidden .f-sched input and
// summarised on the button. Times use the show time zone chosen below; the
// relay enforces the window (and the premium gate) server-side.
function cpT(hm){ const m=/^(\d{1,2}):(\d{2})$/.exec(hm||''); if(!m) return hm||''; let h=+m[1],mi=+m[2]; const ap=h<12?'a':'p'; let hh=h%12; if(hh===0)hh=12; return hh+(mi?(':'+(mi<10?'0'+mi:mi)):'')+ap; }
function cpDaysLabel(days){ const D=['Su','Mo','Tu','We','Th','Fr','Sa']; const s=days.slice().sort((a,b)=>a-b);
  const contiguous=(s[s.length-1]-s[0]+1)===s.length; if(contiguous && s.length>=3) return D[s[0]]+'–'+D[s[s.length-1]];
  return s.map(d=>D[d]).join(','); }
function cpSchedSummary(sch){
  if(!sch||typeof sch!=='object') return 'Always';
  const days=(sch.days&&sch.days.length&&sch.days.length<7)?sch.days:null;
  const dayStr=days?cpDaysLabel(days):'';
  let t=''; if(sch.start&&sch.end) t=cpT(sch.start)+'–'+cpT(sch.end);
  else if(sch.start) t='from '+cpT(sch.start); else if(sch.end) t='until '+cpT(sch.end);
  if(dayStr&&t) return dayStr+' '+t; if(dayStr) return dayStr; if(t) return t; return 'Always';
}
function cpSchedRead(tr){ const raw=tr.querySelector('.f-sched').value; if(!raw) return null; try{ return JSON.parse(raw); }catch(e){ return null; } }
function cpSchedRender(tr){
  const btn=tr.querySelector('.f-schedbtn'); const sum=cpSchedSummary(cpSchedRead(tr));
  btn.textContent=sum; btn.classList.toggle('on', sum!=='Always');
}
function cpSchedWire(tr){ tr.querySelector('.f-schedbtn').onclick=function(){ cpSchedOpen(tr, this); }; }

let _cpSchedPop=null, _cpSchedRow=null, _cpSchedBtn=null;
function cpSchedPopEl(){
  if(_cpSchedPop) return _cpSchedPop;
  const p=document.createElement('div'); p.className='cp-schedpop'; p.style.display='none';
  const D=['Sun','Mon','Tue','Wed','Thu','Fri','Sat']; let days='';
  for(let i=0;i<7;i++){ days+='<label class="cp-sd"><input type="checkbox" class="cp-sd-cb" value="'+i+'">'+D[i].slice(0,2)+'</label>'; }
  p.innerHTML='<div class="cp-schedttl">Available on</div><div class="cp-sddays">'+days+'</div>'
    +'<div class="cp-schedhint">No day checked = every day</div>'
    +'<div class="cp-sdtimes"><label>From<input type="time" class="form-control form-control-sm cp-sd-start"></label><label>To<input type="time" class="form-control form-control-sm cp-sd-end"></label></div>'
    +'<div class="cp-schedhint">Both times blank = all day</div>'
    +'<div class="cp-sdbtns"><button type="button" class="btn btn-sm btn-outline-secondary cp-sd-clear">Clear</button>'
    +'<button type="button" class="btn btn-sm btn-primary cp-sd-done">Done</button></div>';
  // Append inside #cpWrap (not <body>) so the popover inherits the plugin's CSS
  // variables (--cp-card background, --cp-ink text). #cpWrap is position:static,
  // so our document-relative top/left still place it correctly.
  (document.getElementById('cpWrap') || document.body).appendChild(p);
  p.querySelector('.cp-sd-clear').onclick=()=>cpSchedApply(true);
  p.querySelector('.cp-sd-done').onclick=()=>cpSchedApply(false);
  document.addEventListener('mousedown', (e)=>{ if(_cpSchedPop && _cpSchedPop.style.display!=='none' && !_cpSchedPop.contains(e.target) && e.target!==_cpSchedBtn) cpSchedClose(); });
  _cpSchedPop=p; return p;
}

// Tap-to-reveal field help: a (i) button toggles the readable note next to it,
// so help is reachable on touch (where a title tooltip never shows) as well as
// by mouse and keyboard. Delegated so it covers dynamically-added command rows.
document.addEventListener('click', function(e){
  var b = e.target.closest && e.target.closest('.cp-help'); if(!b) return;
  e.preventDefault();
  var host = b.closest('.cp-fld') || b.parentElement.parentElement || b.parentElement;
  var t = host && host.querySelector('.cp-help-text'); if(!t) return;
  var show = t.hasAttribute('hidden');
  if(show){ t.removeAttribute('hidden'); } else { t.setAttribute('hidden',''); }
  b.setAttribute('aria-expanded', show ? 'true' : 'false');
});

function cpSchedOpen(tr, btn){
  const p=cpSchedPopEl(); _cpSchedRow=tr; _cpSchedBtn=btn;
  const sch=cpSchedRead(tr)||{}; const days=sch.days||[];
  p.querySelectorAll('.cp-sd-cb').forEach(cb=>{ cb.checked=days.indexOf(parseInt(cb.value,10))>=0; });
  p.querySelector('.cp-sd-start').value=sch.start||''; p.querySelector('.cp-sd-end').value=sch.end||'';
  p.style.display='block';
  const r=btn.getBoundingClientRect(); const pw=p.offsetWidth||256;
  let left=window.scrollX+r.left, top=window.scrollY+r.bottom+6;
  const maxLeft=window.scrollX+document.documentElement.clientWidth-pw-8;
  if(left>maxLeft) left=maxLeft; if(left<8) left=8;
  p.style.left=left+'px'; p.style.top=top+'px';
}
function cpSchedClose(){ if(_cpSchedPop) _cpSchedPop.style.display='none'; _cpSchedRow=null; _cpSchedBtn=null; }
function cpSchedApply(clear){
  if(!_cpSchedRow){ cpSchedClose(); return; }
  const p=_cpSchedPop; let sch=null;
  if(!clear){
    const days=[]; p.querySelectorAll('.cp-sd-cb').forEach(cb=>{ if(cb.checked) days.push(parseInt(cb.value,10)); });
    const start=p.querySelector('.cp-sd-start').value||''; const end=p.querySelector('.cp-sd-end').value||'';
    const everyDay=(days.length===0||days.length===7);
    if(!(everyDay && !start && !end)){ sch={}; if(!everyDay) sch.days=days.sort((a,b)=>a-b); if(start) sch.start=start; if(end) sch.end=end; }
  }
  _cpSchedRow.querySelector('.f-sched').value=sch?JSON.stringify(sch):'';
  cpSchedRender(_cpSchedRow); cpSchedClose();
}

function cpCollect(){
  const rows=[];
  document.querySelectorAll('#cpCmdBody .cp-cmd').forEach(tr=>{
    const v=(s)=>tr.querySelector(s);
    const label=v('.f-label').value.trim();
    const sel=v('.f-cmd'); const opt=sel.selectedOptions && sel.selectedOptions[0];
    const type=opt?opt.dataset.type:''; const name=opt?(opt.dataset.name||''):'';
    if(!label && !name) return;
    const row={ id:v('.f-id').value.trim(), label,
      lane:v('.f-lane').value.trim()||'default',
      cooldownSec:parseInt(v('.f-cool').value||'0',10), durationSec:parseInt(v('.f-dur').value||'0',10),
      publicSafe:v('.f-pub').checked, image:v('.f-img').value.trim() };
    const schRaw=v('.f-sched').value.trim();
    if(schRaw){ try{ const s=JSON.parse(schRaw); if(s&&typeof s==='object') row.schedule=s; }catch(e){} }
    if(type==='preset'){ row.preset=name; row.fppCommand=''; row.args=''; }
    else { row.preset=''; row.fppCommand=name; row.args=v('.f-args').value.trim(); }
    if(v('.f-ctr-en').checked){
      const wins=[]; tr.querySelectorAll('.f-ctr-win:checked').forEach(cb=>wins.push(cb.value));
      row.counter={ enabled:true, noun:v('.f-ctr-noun').value.trim(), windows:wins,
        showOnButton:v('.f-ctr-btn').checked,
        seed:parseInt(v('.f-ctr-seed').value||'0',10)||0,
        seedYear:parseInt(v('.f-ctr-seedyear').value||'0',10)||0 };
    }
    rows.push(row);
  });
  return rows;
}

async function cpSave(){
  const fd=new FormData(document.getElementById('cpForm'));
  fd.set('locEnabled', document.getElementById('locEnabled').checked ? '1' : '');
  fd.set('tsRequired', document.getElementById('tsRequired').checked ? '1' : '');
  fd.set('wgHideBadge', document.getElementById('wgHideBadge').checked ? '1' : '');
  fd.set('commandsJson', JSON.stringify(cpCollect()));
  try{
    const res=await fetch(cpUrl('save.php'),{method:'POST',body:fd,cache:'no-store'});
    const d=await res.json();
    if(d.status==='OK'){
      if(d.relaySync==='ok') msg('Saved ✓ ('+(d.commands??0)+' commands) — pushed to the relay, changes are live.');
      else if(d.relaySync==='failed') msg('Saved ✓ ('+(d.commands??0)+' commands), but not synced to the relay yet. '+cpSyncHint(d), true);
      else msg('Saved ✓ ('+(d.commands??0)+' commands).');
      cpUpdateEmbed(); cpRefreshStatus(); }
    else msg(d.message||'Save failed', true);
  }catch(e){ msg('Network error saving', true); }
}

// Whether the "CrowdPlay - Start" FPP Command is registered yet (set by
// cpLoadFppCommands from /api/commands). null = unknown, false = not registered
// (needs an fppd restart before it can be SCHEDULED - the buttons below work
// either way because they run the start/stop scripts directly, not via fppd).
let cpStartCmdRegistered = null;

// What to tell the operator when the settings are saved here but the relay
// didn't take them. A running loop keeps retrying; a stopped one syncs on Start.
let cpRunning = false;
function cpSyncHint(d){
  return (d.relayReason ? d.relayReason + ' ' : '')
    + (cpRunning ? 'CrowdPlay keeps retrying by itself.' : 'It will sync when you press Start now.');
}

async function cpPluginAction(file){
  try{
    const r = await fetch(cpUrl(file), {method:'POST', cache:'no-store'});
    return await r.json();
  }catch(e){ return { ok:false, message:'request failed — is FPPD running?' }; }
}
async function cpStart(){
  const d = await cpPluginAction('start.php');
  if(d && d.ok){
    let m = 'Started ✓ — ' + (d.message || 'running.');
    if(cpStartCmdRegistered === false){
      m += '  Tip: to schedule a start before your show, restart FPPD once — FPP doesn’t list the “CrowdPlay - Start” command yet.';
    }
    msg(m, false);
    cpRefreshStatus();
  } else {
    msg('Start failed: ' + ((d && d.message) || 'unknown error'), true);
  }
}
async function cpStop(){
  const d = await cpPluginAction('stop.php');
  msg((d && d.ok) ? 'Stopped ✓' : ('Stop failed: ' + ((d && d.message) || 'unknown error')), !(d && d.ok));
  cpRefreshStatus();
}

// Global pause / kill switch (issue #6). Flips the relay-side `paused` flag via
// pause.php (which re-registers immediately), so visitor control freezes/resumes
// within ~1s without a Stop/Start. Reflects the result in the button + banner.
function cpSetPausedUI(p){
  const btn=document.getElementById('cpPauseBtn');
  if(btn){ btn.dataset.paused = p?'1':'0'; btn.textContent = p?'Resume controls':'Pause controls';
    btn.className = 'btn ' + (p?'btn-warning':'btn-outline-warning'); }
  const bar=document.getElementById('cpPausedBar'); if(bar) bar.classList.toggle('d-none', !p);
}
async function cpTogglePause(){
  const btn=document.getElementById('cpPauseBtn'); if(!btn) return;
  const to = btn.dataset.paused==='1' ? '0' : '1';
  btn.disabled=true;
  try{
    const fd=new FormData(); fd.set('to', to);
    const r=await fetch(cpUrl('pause.php'),{method:'POST',body:fd,cache:'no-store'});
    const d=await r.json();
    if(d && d.ok){
      cpSetPausedUI(!!d.paused);
      const live = d.relaySync==='ok';
      msg(d.paused
        ? (live ? 'Paused ✓ — visitor controls frozen (live).'
                : 'Paused on this player ✓ — presses won’t run, but visitors don’t see it yet. ' + cpSyncHint(d))
        : (live ? 'Resumed ✓ — visitor controls are live again.'
                : 'Resumed on this player, but visitors still see it as paused. ' + cpSyncHint(d)),
        d.relaySync==='failed');
    } else { msg((d && d.message) || 'Could not change pause state', true); }
  }catch(e){ msg('Network error changing pause state', true); }
  finally{ btn.disabled=false; }
}

function cpUseMyLocation(){
  if(!navigator.geolocation){ msg('This browser has no geolocation.', true); return; }
  // FPP's settings page is served over plain HTTP; browsers only expose
  // geolocation on a secure context (HTTPS or localhost), so this button
  // can't work from a LAN IP. Guide the user to manual entry instead.
  if(window.isSecureContext === false){
    msg('Your browser blocks location on this non-HTTPS page. Enter latitude/longitude by hand below — use the "look it up" link.', true);
    return;
  }
  msg('Getting location…');
  navigator.geolocation.getCurrentPosition(
    p=>{ document.getElementById('locLat').value=p.coords.latitude.toFixed(6);
         document.getElementById('locLon').value=p.coords.longitude.toFixed(6); msg('Location captured ✓'); },
    err=>{
      const m = (err&&err.code===1)?'permission denied':(err&&err.code===2)?'position unavailable':(err&&err.code===3)?'timed out':'unknown error';
      msg('Could not get location ('+m+'). On a non-HTTPS page browsers often block this — enter latitude/longitude by hand below.', true);
    },
    {enableHighAccuracy:true,timeout:10000});
}

// Pull the show's coordinates from FPP Settings > Localization. The plugin page
// is served BY FPP, so these requests are same-origin and work over plain HTTP
// (unlike browser geolocation). FPP returns {name,value,...}; lat/lon are .value.
function cpFetchFppLatLon(){
  return Promise.all([
    fetch('/api/settings/Latitude',{cache:'no-store'}).then(function(r){return r.ok?r.json():null;}).catch(function(){return null;}),
    fetch('/api/settings/Longitude',{cache:'no-store'}).then(function(r){return r.ok?r.json():null;}).catch(function(){return null;})
  ]).then(function(a){
    var lat=parseFloat(a[0]&&a[0].value), lon=parseFloat(a[1]&&a[1].value);
    if(!isFinite(lat)||!isFinite(lon)||(lat===0&&lon===0)) return null;
    return {lat:lat, lon:lon};
  });
}
function cpUseFppLocation(){
  msg('Reading FPP location…');
  cpFetchFppLatLon().then(function(c){
    if(!c){ msg('Could not read FPP’s location. Set it in FPP Settings → Localization, or enter coordinates by hand.', true); return; }
    document.getElementById('locLat').value=c.lat.toFixed(6);
    document.getElementById('locLon').value=c.lon.toFixed(6);
    msg('Filled from FPP Settings → Localization ✓');
  });
}
// The page never fills in the operator's coordinates on its own - they are a
// potential home address and must not be sent to the relay unless the owner
// turns the location gate on and explicitly populates them with the "Use FPP's
// location" / "Use my location" buttons above (privacy guideline §14.2/§14.3).

function cpEmbedBase(){ return document.getElementById('relayUrl').value.trim().replace(/\/+$/,''); }
// Mirror save.php's id derivation so the embed's cmd id matches what the relay
// stores (id if given, else a slug of the label).
function cpCmdId(c){
  let id=(c.id||'').trim();
  if(!id) id=(c.label||'').toLowerCase().replace(/[^a-z0-9]+/g,'-').replace(/^-+|-+$/g,'');
  return id;
}
// One <iframe> per public-safe control, each firing just that command.
function cpEmbedPerCommand(){
  const relay=cpEmbedBase(), show=document.getElementById('showId').value.trim();
  if(!relay || !show) return '(set a Show name, add a control, then Save)';
  const rows=cpCollect().filter(c=>c.publicSafe && cpCmdId(c) && c.label);
  if(!rows.length) return '(add at least one public control above, then Save)';
  const showE=encodeURIComponent(show);
  return rows.map(c=>{
    const id=encodeURIComponent(cpCmdId(c));
    return '<!-- '+c.label+' -->\n<iframe src="'+relay+'/widget?show='+showE+'&cmd='+id+'"\n        width="240" height="118" style="border:0" allow="geolocation"></iframe>';
  }).join('\n\n');
}
// All controls stacked in one widget.
function cpEmbedCode(){
  const relay=cpEmbedBase(), show=encodeURIComponent(document.getElementById('showId').value.trim());
  return (relay && show)
    ? '<iframe src="'+relay+'/widget?show='+show+'"\n        width="320" height="420" style="border:0"\n        allow="geolocation"></iframe>'
    : '(set a Show name and Save)';
}
function cpUpdateEmbed(){
  document.getElementById('cpEmbed').value = cpEmbedPerCommand();
  const a=document.getElementById('cpEmbedAll'); if(a) a.value = cpEmbedCode();
  cpUpdateCounterEmbeds();
}
// Per-control public-counter embed snippet (<iframe src=…/counter?…>). One per
// counter-enabled control, built from the live relay + show + id + chosen windows.
function cpCtrEmbed(card){
  const ta=card.querySelector('.f-ctr-embed'); if(!ta) return;
  const en=card.querySelector('.f-ctr-en').checked;
  if(!en){ ta.value='(enable the counter above, then Save)'; return; }
  const relay=cpEmbedBase(), show=document.getElementById('showId').value.trim();
  const idv=card.querySelector('.f-id').value.trim()
    || card.querySelector('.f-label').value.trim().toLowerCase().replace(/[^a-z0-9]+/g,'-').replace(/^-+|-+$/g,'');
  if(!relay || !show || !idv){ ta.value='(set a Show name and a label, then Save)'; return; }
  const wins=[]; card.querySelectorAll('.f-ctr-win:checked').forEach(cb=>wins.push(cb.value));
  const q=wins.length?('&windows='+encodeURIComponent(wins.join(','))):'';
  ta.value='<iframe src="'+relay+'/counter?show='+encodeURIComponent(show)+'&cmd='+encodeURIComponent(idv)+q+'"\n        width="320" height="60" style="border:0"></iframe>';
}
function cpUpdateCounterEmbeds(){ document.querySelectorAll('#cpCmdBody .cp-cmd').forEach(cpCtrEmbed); }
function cpCopyEmbed(which){
  const t=document.getElementById(which||'cpEmbed'); t.select();
  navigator.clipboard ? navigator.clipboard.writeText(t.value).then(()=>msg('Embed code copied ✓')) : document.execCommand('copy');
}

// QR code (issue #14): encode the full-widget URL and render it to a canvas as a
// real PNG (so Download gives a proper .png), entirely client-side.
function cpQrTargetUrl(){
  const relay=cpEmbedBase(), show=document.getElementById('showId').value.trim();
  return (relay && show) ? (relay+'/widget?show='+encodeURIComponent(show)) : '';
}
function cpShowQr(){
  const url=cpQrTargetUrl();
  if(!url){ msg('Set a Show name (and Save) first.', true); return; }
  if(typeof qrcode==='undefined'){ msg('QR code library didn’t load.', true); return; }
  try{
    const qr=qrcode(0,'M'); qr.addData(url); qr.make();
    const n=qr.getModuleCount(), quiet=4, scale=8, size=(n+quiet*2)*scale;
    const cv=document.createElement('canvas'); cv.width=cv.height=size;
    const ctx=cv.getContext('2d');
    ctx.fillStyle='#fff'; ctx.fillRect(0,0,size,size);
    ctx.fillStyle='#000';
    for(let r=0;r<n;r++) for(let c=0;c<n;c++) if(qr.isDark(r,c)) ctx.fillRect((c+quiet)*scale,(r+quiet)*scale,scale,scale);
    const dataUrl=cv.toDataURL('image/png');
    document.getElementById('cpQrImg').src=dataUrl;
    document.getElementById('cpQrDl').href=dataUrl;
    document.getElementById('cpQrUrl').textContent=url;
    document.getElementById('cpQrBox').style.display='block';
  }catch(e){ msg('Could not generate the QR code.', true); }
}

// Live status badge in the header. Beyond "is it configured", ask status.php
// whether the poll daemon is actually running on this player.
function cpShowRelay(relay){
  const bad = !!relay && relay.state!=='ok' && relay.state!=='connecting';
  document.getElementById('cpRelayBar').classList.toggle('d-none', !bad);
  if(!bad) return;
  document.getElementById('cpRelayWhy').textContent = relay.reason||'';
  document.getElementById('cpRelaySince').textContent =
    relay.since ? 'Since '+new Date(relay.since*1000).toLocaleTimeString()+'; retrying by itself.' : 'Retrying by itself.';
}
async function cpRefreshStatus(quiet){
  const badge=document.getElementById('cpStatusBadge');
  const configured = document.getElementById('relayUrl').value.trim() && document.getElementById('showId').value.trim();
  const set=(cls,txt)=>{ badge.className='badge rounded-pill '+cls; badge.textContent=txt; };
  if(!configured){ cpShowRelay(null); set('text-bg-warning','Not configured'); return; }
  if(!quiet) set('text-bg-secondary','Checking…');
  try{
    const r=await fetch(cpUrl('status.php'),{cache:'no-store'});
    const d=await r.json();
    cpRunning = !!d.running;
    const rs = d.relay && d.relay.state;
    cpShowRelay(d.relay);
    if(d.running && rs==='ok') set('text-bg-success','Running');
    else if(d.running && rs==='refused') set('text-bg-danger','Relay refused this show');
    else if(d.running && rs && rs!=='connecting') set('text-bg-danger','Can’t reach the relay');
    else if(d.running) set('text-bg-secondary','Connecting…');
    else if(d.enabled) set('text-bg-warning','Enabled — not running');
    else set('text-bg-secondary','Stopped');
  }catch(e){ set('text-bg-secondary','Configured'); }
}

async function cpLoadFppCommands(){
  try{
    const res=await fetch('/api/commands',{cache:'no-store'});
    const list=await res.json();
    const names=[];
    (Array.isArray(list)?list:[]).forEach(c=>{ const name=(typeof c==='string')?c:(c&&c.name);
      if(name) names.push(name); });
    cpFppCmdNames = names;
    cpStartCmdRegistered = names.includes('CrowdPlay - Start');
    cpRefreshCmdSelects();
  }catch(e){}
}

// Saved FPP Command Presets (build them in FPP with dropdowns, then pick one
// here - no JSON). Loaded from FPP's commandPresets.json.
async function cpLoadPresets(){
  try{
    const res=await fetch('/api/configfile/commandPresets.json',{cache:'no-store'});
    const data=await res.json();
    const cmds=(data && Array.isArray(data.commands)) ? data.commands : [];
    cpFppPresets = cmds.map(p=>p && p.name).filter(Boolean);
    cpRefreshCmdSelects();
  }catch(e){}
}

// Escape for HTML, INCLUDING quotes, so a value is safe in an attribute as well
// as in element text (the old textContent->innerHTML trick left " and ' raw).
function cpEsc(s){ return (s==null?'':String(s)).replace(/[&<>"']/g,function(c){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];}); }
// A relay visitor hash is a SHA-256 hex digest. Treat anything else as hostile.
function cpIsHash(h){ return typeof h==='string' && /^[0-9a-f]{64}$/i.test(h); }
async function cpLoadCounts(){
  const el=document.getElementById('cpStats'); el.textContent='Loading…';
  try{
    const r=await fetch(cpUrl('counts.php'),{cache:'no-store'});
    const d=await r.json();
    const cmds=(d&&d.commands)||[];
    if(!cmds.length){ el.innerHTML='<div class="cp-muted">Add a control and run it — its counts will show up here.</div>'; return; }
    let html='<div class="cp-tablewrap" style="overflow-x:auto"><table class="cp-stats"><thead><tr>'
      +'<th>Control</th><th class="t">Today</th><th class="t">This week</th><th class="t">This month</th><th class="t">This year</th><th class="t">Last year</th><th class="t">Lifetime</th>'
      +'</tr></thead><tbody>';
    cmds.forEach(c=>{ const w=c.windows||{};
      const pub = c.enabled ? ' <span class="badge text-bg-success" style="font-size:.6em;vertical-align:middle">public</span>' : '';
      html+='<tr><td>'+cpEsc(c.label)+pub+'</td>'
        +'<td class="n">'+(w.today|0)+'</td><td class="n">'+(w.week|0)+'</td><td class="n">'+(w.month|0)+'</td>'
        +'<td class="n">'+(w.year|0)+'</td><td class="n">'+(w.lastYear|0)+'</td><td class="n">'+(w.lifetime|0)+'</td></tr>'; });
    html+='</tbody></table></div>';
    // Denial breakdown + reconciliation (licensed; relay returns detailed:false on free).
    const relay=d.relay;
    if(relay && relay.detailed){
      const den=relay.denials||{}; const ids=Object.keys(den);
      html+='<div class="fw-semibold small mt-3 mb-1">Denied presses (last 30 days, from relay)</div>';
      if(!ids.length){ html+='<div class="cp-muted small">No denials recorded.</div>'; }
      else{ html+='<ul class="small mb-0 ps-3">'; ids.forEach(id=>{ const byr=den[id]||{};
        const parts=Object.keys(byr).map(k=>cpEsc(k)+': '+(byr[k]|0)).join(', ');
        html+='<li><b>'+cpEsc(id)+'</b> — '+parts+'</li>'; }); html+='</ul>'; }
    } else {
      html+='<div class="cp-muted small mt-3">Denial breakdown &amp; relay reconciliation are part of detailed analytics — add a license key and Save.</div>';
    }
    el.innerHTML=html;
  }catch(e){ el.textContent='Could not load counts.'; }
}

// Moderation (issue #9): list recent heavy visitors (hashed) + the blocklist,
// with a Block / Unblock action. IPs never appear — only a short hash label.
async function cpLoadModeration(){
  const el=document.getElementById('cpMod'); if(!el) return; el.textContent='Loading…';
  try{
    const r=await fetch(cpUrl('moderation.php'),{cache:'no-store'});
    const d=await r.json();
    el.textContent='';
    if(d.error){
      const s=document.createElement('span'); s.className='cp-muted';
      s.textContent = d.error==='not-configured'?'Set a Show name and Save first.'
        : d.error==='relay-unreachable'?'Couldn’t reach the relay — try Refresh again in a moment.'
        : String(d.error);
      el.appendChild(s); return;
    }
    const heavy=d.heavy||[], blocked=d.blocked||[];
    const blockedSet={}; blocked.forEach(b=>{ if(cpIsHash(b.hash)) blockedSet[b.hash]=true; });
    // Build every row with DOM nodes (textContent/dataset), never innerHTML, so
    // nothing the relay returns can become markup or script in the FPP page. Any
    // entry without a clean 64-hex hash is dropped.
    function cpModRow(v, forceBlocked){
      if(!cpIsHash(v.hash)) return null;
      const isB=forceBlocked||!!blockedSet[v.hash];
      const li=document.createElement('li'); li.className='d-flex align-items-center gap-2 py-1';
      const code=document.createElement('code'); code.textContent=(v.label!=null?String(v.label):'')+'…'; li.appendChild(code);
      if(v.count!=null){ const sp=document.createElement('span'); sp.className='cp-muted'; const n=v.count|0; sp.textContent=n+' press'+(n===1?'':'es'); li.appendChild(sp); }
      const btn=document.createElement('button'); btn.type='button';
      btn.className='btn btn-sm '+(isB?'btn-outline-success':'btn-outline-danger')+' ms-auto';
      btn.dataset.h=v.hash; btn.dataset.a=isB?'unblock':'block'; btn.textContent=isB?'Unblock':'Block';
      btn.addEventListener('click',function(){ cpBlock(btn); });
      li.appendChild(btn); return li;
    }
    const h1=document.createElement('div'); h1.className='mb-1'; h1.textContent='Most active visitors (last hour)'; el.appendChild(h1);
    if(!heavy.length){ const m=document.createElement('div'); m.className='cp-muted mb-2'; m.textContent='No visitor activity in the last hour.'; el.appendChild(m); }
    else{ const ul=document.createElement('ul'); ul.className='list-unstyled mb-2';
      heavy.forEach(v=>{ const li=cpModRow(v,false); if(li) ul.appendChild(li); }); el.appendChild(ul); }
    const extra=blocked.filter(b=>!heavy.some(h=>h.hash===b.hash));
    if(extra.length){ const h2=document.createElement('div'); h2.className='mb-1 mt-2'; h2.textContent='Blocked (quiet now)'; el.appendChild(h2);
      const ul=document.createElement('ul'); ul.className='list-unstyled mb-0';
      extra.forEach(b=>{ const li=cpModRow(b,true); if(li) ul.appendChild(li); }); el.appendChild(ul); }
  }catch(e){ el.textContent='Could not load moderation.'; }
}
async function cpBlock(btn){
  const hash=btn.dataset.h, action=btn.dataset.a;
  btn.disabled=true;
  try{
    const fd=new FormData(); fd.set('hash',hash); fd.set('action',action);
    const r=await fetch(cpUrl('moderation.php'),{method:'POST',body:fd,cache:'no-store'});
    const d=await r.json();
    if(d && d.ok){ msg(action==='block'?'Visitor blocked ✓':'Visitor unblocked ✓'); cpLoadModeration(); }
    else { msg('Moderation failed'+((d&&d.error)?(': '+d.error):''), true); btn.disabled=false; }
  }catch(e){ msg('Moderation request failed', true); btn.disabled=false; }
}

(EXISTING.length ? EXISTING : [{}]).forEach(cpAddRow);
// Default the Show time zone to the operator's own zone when none is saved yet
// (they're almost always configuring from near the show). Add it to the list if
// the browser reports one we don't already offer.
<?php if ($showTz === ''): ?>
try{
  const tzSel=document.getElementById('showTz');
  const tz=(Intl.DateTimeFormat().resolvedOptions().timeZone)||'';
  if(tzSel && tz){
    if(![].some.call(tzSel.options, o=>o.value===tz)){ const o=document.createElement('option'); o.value=tz; o.textContent=tz; tzSel.insertBefore(o, tzSel.firstChild); }
    tzSel.value=tz;
  }
}catch(e){}
<?php endif; ?>
cpLoadFppCommands();
cpLoadPresets();
cpUpdateEmbed();
cpLoadCounts();
cpLoadModeration();
cpRefreshStatus();
setInterval(()=>{ if(!document.hidden) cpRefreshStatus(true); }, 5000);
// Relay URL is fixed (hosted for everyone) - only the show name affects the embed.
document.getElementById('showId').addEventListener('input', ()=>{ cpUpdateEmbed(); cpRefreshStatus(); });
// Keep the per-control embeds in sync as labels/ids/public toggles change.
document.getElementById('cpCmdBody').addEventListener('input', cpUpdateEmbed);
document.getElementById('cpCmdBody').addEventListener('change', cpUpdateEmbed);

// #20: remember each collapsible card's open/closed state per browser. Cards are
// collapsed by default (no `open` in markup); a stored '1' reopens one. Storage
// is best-effort (private windows / blocked site data throw), so wrap it.
(function(){
  document.querySelectorAll('#cpWrap details.cp-fold').forEach(function(d){
    var k='cpfold:'+(d.getAttribute('data-fold')||d.id);
    try{ if(localStorage.getItem(k)==='1') d.open=true; }catch(e){}
    d.addEventListener('toggle', function(){ try{ localStorage.setItem(k, d.open?'1':'0'); }catch(e){} });
  });
})();
</script>
