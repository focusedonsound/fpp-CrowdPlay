#!/bin/bash
# FPP preStop hook (run before fppd stops). Tells the poll loop to end and
# returns at once: FPP waits for this script, so it must not wait for the loop
# (§2.5). Leaves the "enabled" flag so postStart resumes polling when fppd is
# back.
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=./cp_lib.sh
source "${HERE}/cp_lib.sh"

cp_stop_daemon signal
