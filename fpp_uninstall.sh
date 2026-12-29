#!/bin/bash
set -uo pipefail

PLUGIN_ID="CrowdPlay"
SELF="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

log() { echo "[$PLUGIN_ID] $*"; }

# shellcheck source=scripts/cp_lib.sh
source "${SELF}/scripts/cp_lib.sh"

# End every poll loop and worker of ours, whichever version started them.
cp_stop_daemon wait
rm -rf "$CP_RUN_DIR"
chown -f fpp:fpp "$CP_LOG_FILE" 2>/dev/null || true
log "Stopped poll daemon."

if [[ "${FPP_PLUGIN_REINSTALL:-0}" == "1" ]]; then
    # First half of a Reinstall: keep the "enabled" flag, so the install that
    # follows starts CrowdPlay again if it was on (§2.12).
    find "$CP_STATE_DIR" -mindepth 1 ! -name enabled -delete 2>/dev/null || true
    log "Reinstall: keeping your settings and whether CrowdPlay was on."
    exit 0
fi

# A real uninstall: remove all runtime state (enabled flag, pid, lock, key
# header). It lives under plugindata, so FPP's delete of the plugin folder
# doesn't cover it. Settings and counts in the parent folder are left.
rm -rf "$CP_STATE_DIR"
rm -f "${CP_CFG_DIR}/.descriptions_json_sha256"   # left by v1.3.0 and older

# FPP has already taken our commands back by now if it loaded them through
# callbacks.sh. Only if they are still listed (installed before callbacks.sh
# existed and fppd not restarted since) is a restart needed to clear them.
# (set +u: FPP 10.0's scripts/common uses a variable it never set.)
if curl -s --max-time 5 http://127.0.0.1/api/commands 2>/dev/null | grep -q '"CrowdPlay - Start"'; then
    ( set +u; . "${FPPDIR:-/opt/fpp}/scripts/common" && setSetting restartFlag 1 ) >/dev/null 2>&1 || true
fi

log "fpp-CrowdPlay uninstalled. Your settings in plugindata/fpp-CrowdPlay/ were left intact."
exit 0
