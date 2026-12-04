#!/bin/bash
# FPP Command: CrowdPlay - Start
# Marks CrowdPlay enabled (so it resumes after an fppd restart via
# scripts/postStart.sh) and starts the outbound poll daemon. The daemon always
# runs as the fpp user, even when this command is run by fppd as root.
set -uo pipefail

HERE="$(cd "$(dirname "$(dirname "$0")")/scripts" && pwd)"
# shellcheck source=../scripts/cp_lib.sh
source "${HERE}/cp_lib.sh"

cp_ensure_dirs
: > "$CP_ENABLED_FILE" 2>/dev/null || touch "$CP_ENABLED_FILE"
cp_start_daemon
