#!/bin/bash
# FPP loads a plugin's commands (commands/descriptions.json) right after install
# or update, but only if the plugin has a callbacks script (guidelines §2.8).
# This is here just for that, so CrowdPlay - Start/Stop work without an fppd
# restart. The lifecycle events themselves need nothing: scripts/postStart.sh and
# preStop.sh handle fppd starting and stopping. Must return at once (§2.5).
[[ "${1:-}" == "--list" ]] && echo "lifecycle"
exit 0
