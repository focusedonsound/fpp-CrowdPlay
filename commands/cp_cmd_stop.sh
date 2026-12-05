#!/bin/bash
# FPP Command: CrowdPlay - Stop
# Marks CrowdPlay disabled (so it does NOT resume on the next fppd start) and
# stops the poll daemon together with any in-flight command workers.
set -uo pipefail

HERE="$(cd "$(dirname "$(dirname "$0")")/scripts" && pwd)"
# shellcheck source=../scripts/cp_lib.sh
source "${HERE}/cp_lib.sh"

cp_ensure_dirs
rm -f "$CP_ENABLED_FILE"
# async: return immediately so fppd's main loop is never held; a detached
# watchdog does the wait + KILL fallback (see cp_stop_daemon).
cp_stop_daemon async
