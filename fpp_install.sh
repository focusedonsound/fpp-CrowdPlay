#!/bin/bash
set -euo pipefail

PLUGIN_ID="CrowdPlay"

FPPDIR="${FPPDIR:-}"
SRCDIR="${SRCDIR:-}"
PLUGINDIR="${PLUGINDIR:-}"

MEDIA_DIR="/home/fpp/media"
CFG_DIR="${MEDIA_DIR}/plugindata/fpp-CrowdPlay"
# Runtime state lives under plugindata (NOT the plugin folder) so it survives an
# update/reinstall, which deletes and recreates the plugin folder. Matches
# scripts/cp_lib.sh CP_STATE_DIR.
STATE_DIR="${MEDIA_DIR}/plugindata/fpp-CrowdPlay/state"
LOG_DIR="${MEDIA_DIR}/logs"
PLUGIN_SELF_DIR="${MEDIA_DIR}/plugins/fpp-CrowdPlay"

log() { echo "[$PLUGIN_ID] $*"; }

ensure_dir() { [[ -d "$1" ]] || mkdir -p "$1"; }

parse_args() {
  while [[ $# -gt 0 ]]; do
    case "$1" in
      *=*)
        key="${1%%=*}"; val="${1#*=}"
        if [[ "$key" =~ ^[A-Za-z_][A-Za-z0-9_]*$ ]]; then export "$key=$val"; fi
        shift ;;
      *) shift ;;
    esac
  done
}

parse_args "$@"

log "Installing fpp-CrowdPlay..."

ensure_dir "$CFG_DIR"
ensure_dir "$STATE_DIR"
ensure_dir "$LOG_DIR"
chmod 755 "$CFG_DIR" 2>/dev/null || true

# Resolve where we are installed, then load the shared helpers.
if [[ -n "$PLUGINDIR" && -d "$PLUGINDIR/fpp-CrowdPlay" ]]; then
  SELF="$PLUGINDIR/fpp-CrowdPlay"
else
  SELF="$PLUGIN_SELF_DIR"
fi
# shellcheck source=scripts/cp_lib.sh
source "$SELF/scripts/cp_lib.sh"

# This is also the update path, and FPP does NOT run preStop for an update: a
# loop started by the previous version is still running that version's code. End
# it here, before its pid/lock files go. cp_stop_daemon finds it by what it is
# running, so this also covers v1.2.0 and older, which kept poll.pid in the
# plugin folder. It is started again at the end of this script if it was on.
cp_stop_daemon wait
rm -f "${STATE_DIR}/poll.pid" "${STATE_DIR}/poll.lock" "${STATE_DIR}"/poll.resp* "${STATE_DIR}"/relay.json* 2>/dev/null || true

# One-time migration from the old state location (plugin folder) to plugindata:
# carry over the 'enabled' flag, everything else there is transient.
OLD_STATE_DIR="${SELF}/state"
if [[ -d "$OLD_STATE_DIR" ]]; then
  if [[ -f "$OLD_STATE_DIR/enabled" ]]; then touch "$STATE_DIR/enabled"; fi
  rm -rf "$OLD_STATE_DIR"
  log "Migrated runtime state from the plugin folder to plugindata."
fi

# Seed a default config on first install (never overwrite an existing one).
#
# CrowdPlay uses one hosted relay for everyone; the plugin defaults to it at
# runtime (see scripts/cp_lib.sh and www/index.php), so the seeded config leaves
# relayUrl blank and the user never has to deploy anything. Each install also gets:
#   - a unique Show ID   (public; appears in the embed URL) so two shows on the
#     shared relay never collide, and
#   - a private Show Key (secret) that proves this player owns the Show ID, so
#     nobody who sees your public Show ID can hijack, drain, or overwrite it.
CFG_FILE="${CFG_DIR}/crowdplay.json"
if [[ ! -f "$CFG_FILE" ]]; then
  # Collision-resistant Show ID with NOTHING taken from the player: the hostname
  # can contain a family name or address, and the Show ID is public (it appears
  # in the embed URL and QR code). Use "show-" + random, matching save.php. The
  # operator can set a friendlier name in the settings page. (§14.3)
  RAND6="$(openssl rand -hex 4 2>/dev/null || head -c4 /dev/urandom | od -An -tx1 | tr -d ' \n')"
  SHOW_KEY="$(openssl rand -hex 16 2>/dev/null || head -c16 /dev/urandom | od -An -tx1 | tr -d ' \n')"
  SHOW_ID="show-${RAND6}"

  cat > "$CFG_FILE" <<JSON
{
  "relayUrl": "",
  "showId": "${SHOW_ID}",
  "showKey": "${SHOW_KEY}",
  "licenseKey": "",
  "poll": { "intervalSec": 3 },
  "commands": [],
  "location": { "enabled": false, "radiusM": 300, "toleranceM": 50, "onDenied": "strict" }
}
JSON
  chmod 600 "$CFG_FILE" 2>/dev/null || true
  log "Seeded default config at $CFG_FILE (showId=${SHOW_ID})"
fi

# v1.3.2 and older kept their own copy of the show's coordinates and time zone.
# FPP's settings are used now, so remove the copies (§3.9).
if jq -e 'has("showTz") or ((.location // {}) | has("lat") or has("lon"))' "$CFG_FILE" >/dev/null 2>&1; then
  (
    flock -w 5 9 || exit 0
    TMP="$(mktemp "${CFG_FILE}.XXXXXX")" || exit 0
    if jq 'del(.showTz, .location.lat, .location.lon)' "$CFG_FILE" > "$TMP" && [[ -s "$TMP" ]]; then
      chmod 600 "$TMP" && mv -f "$TMP" "$CFG_FILE"
      log "The time zone and show location now come from FPP (Settings > Localization); removed CrowdPlay's own copies."
    else
      rm -f "$TMP"
    fi
  ) 9>>"${CFG_FILE}.lock" || true
fi

# Make scripts executable (fppd runs command scripts via execve).
chmod +x "$SELF"/callbacks.sh "$SELF"/commands/*.sh "$SELF"/scripts/*.sh 2>/dev/null || true

# The plugin manager runs this installer as root, but FPP's web UI (PHP) and
# fppd both run as the 'fpp' user - so hand ownership of the data dirs (and the
# seeded config) to fpp, or the settings page can't save and the daemon can't
# read its config.
if id fpp >/dev/null 2>&1; then
  chown -R fpp:fpp "$CFG_DIR" "$STATE_DIR" 2>/dev/null || true
  # cp_stop_daemon above may just have created the log as root.
  chown -f fpp:fpp "$CP_LOG_FILE" 2>/dev/null || true
fi

# No fppd restart is requested: FPP registers CrowdPlay - Start/Stop right after
# this script because the plugin has a callbacks.sh (§2.8). Older versions
# tracked that with a hash file; drop it.
rm -f "${CFG_DIR}/.descriptions_json_sha256"

# If CrowdPlay was on before this update or Reinstall, start it again on the new
# code. With fppd stopped, leave it to postStart.sh when fppd comes back.
if [[ -f "$STATE_DIR/enabled" ]]; then
  if pgrep -x fppd >/dev/null 2>&1; then
    cp_start_daemon && log "CrowdPlay was on - started it again."
  else
    log "CrowdPlay was on - it starts again when FPPD starts."
  fi
fi

log "fpp-CrowdPlay installed. Open the CrowdPlay page to configure your show and commands."
