<?php
// FPP's own location setting (Settings > Localization). CrowdPlay keeps no copy
// of it. Returns [lat, lon], or null when FPP has no usable location: never set
// (FPP then reports its default, in Colorado) or not a coordinate. Same test as
// cp_fpp_localization in scripts/cp_lib.sh. plugin.php has loaded FPP's
// config.php, so $settings and $settingInfos are there.
function cpFppLocation() {
  global $settings, $settingInfos;
  $num = function ($v) {
    $v = trim((string)$v);
    return preg_match('/^-?[0-9]+([.][0-9]+)?$/', $v) ? (float)$v : null;
  };
  $lat = $num($settings['Latitude'] ?? '');
  $lon = $num($settings['Longitude'] ?? '');
  if ($lat === null || $lon === null || abs($lat) > 90 || abs($lon) > 180) return null;
  if ($lat == 0 && $lon == 0) return null;
  if ($lat === $num($settingInfos['Latitude']['default'] ?? '')
      && $lon === $num($settingInfos['Longitude']['default'] ?? '')) return null;
  return [$lat, $lon];
}
