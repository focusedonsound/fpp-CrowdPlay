#!/bin/bash
# Detached watchdog for "CrowdPlay - Stop": waits briefly for the signalled
# processes to end and KILLs any that ignored it, so the command itself can
# return at once and fppd never waits.
set -uo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=./cp_lib.sh
source "${HERE}/cp_lib.sh"
cp_reap "$@"
