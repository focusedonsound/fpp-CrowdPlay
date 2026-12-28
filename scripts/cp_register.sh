#!/bin/bash
# One-shot: push the current CrowdPlay config (exposed commands + location gate
# + widget style) to the relay. save.php and pause.php run this right after
# writing settings so edits apply immediately. Prints REGISTER_OK, or
# "REGISTER_FAIL <reason>" so the page can say what is wrong. Best effort: a
# running poll loop retries a failed sync by itself.
DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=./cp_lib.sh
. "$DIR/cp_lib.sh"
cp_ensure_dirs
if cp_relay_register; then
    echo "REGISTER_OK"
else
    cp_log "register: $CP_DIAG_REASON"
    echo "REGISTER_FAIL $CP_DIAG_REASON"
fi
