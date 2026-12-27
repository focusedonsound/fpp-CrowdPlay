#!/bin/bash
set -uo pipefail

PLUGIN_ID="CrowdPlay"
MEDIA_DIR="/home/fpp/media"
STATE_DIR="${MEDIA_DIR}/plugindata/fpp-CrowdPlay/state"

log() { echo "[$PLUGIN_ID] $*"; }

# Disable (so nothing resumes it) and stop the poll daemon + its workers. Use the
# shared helper when the library is still present so the whole process group is
# signalled; fall back to a direct kill if it isn't.
rm -f "${STATE_DIR}/enabled"
if [[ -f "${PLUGIN_DIR:-${MEDIA_DIR}/plugins/fpp-CrowdPlay}/scripts/cp_lib.sh" ]]; then
  # shellcheck source=/dev/null
  source "${MEDIA_DIR}/plugins/fpp-CrowdPlay/scripts/cp_lib.sh" 2>/dev/null && cp_stop_daemon || true
else
  PID_FILE="${STATE_DIR}/poll.pid"
  if [[ -f "$PID_FILE" ]]; then
    PID="$(cat "$PID_FILE" 2>/dev/null)"
    [[ -n "$PID" ]] && { kill -TERM "-${PID}" 2>/dev/null || kill "$PID" 2>/dev/null; } || true
    rm -f "$PID_FILE"
  fi
fi
log "Stopped poll daemon."

# Remove the whole runtime-state dir (pid/lock/enabled/poll response and the
# show-key header). It now lives under plugindata so FPP's plugin-folder delete
# no longer clears it - we must. crowdplay.json and counts.json sit in
# plugindata/fpp-CrowdPlay/ (the parent, not state/) and are left intact.
rm -rf "${STATE_DIR}"

# The CrowdPlay - Start/Stop commands are defined in commands/descriptions.json,
# which fppd only reads at its own startup. This script is the only code that runs
# before the plugin directory is deleted, so ask fppd to restart (FPP's own
# mechanism, not a raw service/host command) so the now-gone commands stop
# lingering in the command list.
( set +u; . "${FPPDIR:-/opt/fpp}/scripts/common" 2>/dev/null && setSetting restartFlag 1 ) 2>/dev/null || true

# Leave plugindata/fpp-CrowdPlay/ in place so reinstalling keeps settings.
log "fpp-CrowdPlay uninstalled. Your settings in plugindata/fpp-CrowdPlay/ were left intact."
