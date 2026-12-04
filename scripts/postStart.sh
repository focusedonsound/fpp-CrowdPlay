#!/bin/bash
# FPP postStart hook (run by fppd after it starts). Resumes CrowdPlay polling
# after an fppd (re)start, but ONLY if the operator left it enabled by running
# "CrowdPlay - Start". This keeps the poll loop tied to fppd's lifecycle so it
# survives a restart mid-show instead of staying dead until the next scheduled
# Start.
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=./cp_lib.sh
source "${HERE}/cp_lib.sh"

[[ -f "$CP_ENABLED_FILE" && -f "$CP_CFG_FILE" ]] || exit 0
cp_start_daemon
