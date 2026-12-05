#!/bin/bash
# FPP preStop hook (run by fppd before it stops). Stops the poll daemon cleanly
# so it doesn't outlive fppd. Leaves the "enabled" flag intact so postStart
# resumes polling when fppd comes back.
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=./cp_lib.sh
source "${HERE}/cp_lib.sh"

cp_stop_daemon
