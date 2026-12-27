#!/bin/bash
# CrowdPlay outbound poll daemon. Runs as the fpp user (see cp_start_daemon).
#
# Registers this show's command catalog + location config with the relay, then
# short-polls /api/poll on an interval (hold=0, so the relay answers at once and
# its Durable Object can idle between polls), and dispatches returned command ids
# to cp_exec.sh (which re-checks the local allowlist). The player never accepts
# an inbound connection.
#
# The player enforces its OWN limits so a misbehaving or compromised relay can
# never make it fork unbounded work: a per-command local cooldown and a cap on
# the number of concurrent cp_exec workers. Excess ids are dropped and logged,
# never queued.
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=./cp_lib.sh
source "${HERE}/cp_lib.sh"
cp_ensure_dirs

# Single instance: hold an exclusive lock for our whole lifetime. A second
# daemon (e.g. a scheduled Start racing the postStart hook) exits here.
exec 9>"$CP_LOCK_FILE" || exit 1
if ! flock -n 9; then
    cp_log "poll: another poll daemon already holds the lock - exiting"
    exit 0
fi
# We own the loop: record our own pid (robust across setsid/runuser/nohup).
echo $$ > "$CP_PID_FILE"

RELAY_URL="$(cp_relay)"
SHOW_ID="$(cp_cfg '.showId')"
SHOW_KEY="$(cp_cfg '.showKey')"
INTERVAL_SEC="$(cp_cfg '.poll.intervalSec' '3')"
[[ "$INTERVAL_SEC" =~ ^[0-9]+$ && "$INTERVAL_SEC" -ge 1 ]] || INTERVAL_SEC=3
POLL_TIMEOUT=15           # network ceiling; the relay answers immediately (short-poll)
MAXW="$(cp_cfg '.poll.maxWorkers' '8')"
[[ "$MAXW" =~ ^[0-9]+$ && "$MAXW" -ge 1 ]] || MAXW=8

if [[ -z "$RELAY_URL" || -z "$SHOW_ID" ]]; then
    cp_log "poll: relayUrl/showId not configured - stopping"
    rm -f "$CP_PID_FILE"
    exit 1
fi

RUNNING=1
CURL_PID=""
SLEEP_PID=""
declare -A CP_LAST=()     # command id -> epoch of last local dispatch (cooldown)
WORKER_PIDS=()            # live cp_exec.sh child pids (concurrency cap)

# Stop at once: drop out of the loop and abort whatever we're blocked on - the
# in-flight poll or the inter-poll nap. The shutdown section below ends workers.
cp_shutdown() {
    RUNNING=0
    [[ -n "$CURL_PID" ]]  && kill "$CURL_PID"  2>/dev/null
    [[ -n "$SLEEP_PID" ]] && kill "$SLEEP_PID" 2>/dev/null
    true
}
trap cp_shutdown TERM INT

# Interruptible sleep: a Stop (SIGTERM) aborts it immediately instead of
# blocking for the full duration.
cp_nap() { sleep "$1" & SLEEP_PID=$!; wait "$SLEEP_PID" 2>/dev/null; SLEEP_PID=""; }

cp_log "poll: starting (relay=$RELAY_URL show=$SHOW_ID interval=${INTERVAL_SEC}s maxWorkers=$MAXW pid=$$)"
BACKOFF=1
CP_HDR="$(cp_keyfile "$SHOW_KEY")"

# Keep the running loop in step with the config file. The settings page re-syncs
# to the relay itself on Save, but a LONG-running loop otherwise keeps the values
# it read at startup - so a renamed show would poll the old Show ID forever, and
# a Save whose relay sync failed would never be retried. We watch the config
# mtime and, on any change (or until a register finally succeeds), re-read the
# Show ID/key and re-register. cp_sync_config sets SHOW_ID/SHOW_KEY/CP_HDR/PAUSED
# and REG_OK (0 => retry on the next pass).
REG_OK=1
CFG_MTIME=0
NET_OK=1       # relay reachable? log only on change, so an outage is visible but not spammed
OWN_OK=1       # Show ID ownership OK? (relay returns show-taken if another player claimed it)
cp_sync_config() {
    SHOW_ID="$(cp_cfg '.showId')"
    SHOW_KEY="$(cp_cfg '.showKey')"
    PAUSED="$(cp_cfg '.paused')"
    CP_HDR="$(cp_keyfile "$SHOW_KEY")"
    if cp_relay_register; then REG_OK=1; else REG_OK=0; fi
}
cp_sync_config
CFG_MTIME="$(stat -c %Y "$CP_CFG_FILE" 2>/dev/null || echo 0)"
[[ "$REG_OK" -eq 1 ]] || cp_log "poll: initial register failed (will keep polling and retry)"

while [[ $RUNNING -eq 1 ]]; do
    # Pick up config edits (show rename, pause, limits) and retry a register that
    # earlier failed, so a long-running loop never drifts from the saved config.
    m="$(stat -c %Y "$CP_CFG_FILE" 2>/dev/null || echo 0)"
    if [[ "$m" != "$CFG_MTIME" || "$REG_OK" -ne 1 ]]; then
        CFG_MTIME="$m"
        cp_sync_config
        cp_log "poll: config re-synced (show=$SHOW_ID paused=${PAUSED:-false} reg=$REG_OK)"
    fi

    # Interruptible short-poll: ask the relay to answer immediately (hold=0) so
    # its Durable Object can go idle between polls (idle DOs aren't billed for
    # duration). curl runs in the background and we wait on it, so a Stop aborts
    # the request at once; nothing is dispatched once a Stop has been seen.
    : > "$CP_RESP_TMP" 2>/dev/null || true
    curl -sS --max-time "$POLL_TIMEOUT" -G \
         -H "X-CrowdPlay-Show: ${SHOW_ID}" \
         -H @"$CP_HDR" \
         -o "$CP_RESP_TMP" \
         --data-urlencode "show=${SHOW_ID}" --data "hold=0" \
         "${RELAY_URL%/}/api/poll" 2>/dev/null &
    CURL_PID=$!
    wait "$CURL_PID" 2>/dev/null
    CURL_PID=""
    [[ $RUNNING -eq 1 ]] || break        # Stop requested during the poll -> no dispatch

    RESP="$(cat "$CP_RESP_TMP" 2>/dev/null)"

    case "$RESP" in
        *show-taken*)
            # Log once on the transition, not every 30s, so the log isn't flooded
            # while the Show ID stays claimed by another player.
            if [[ "$OWN_OK" -eq 1 ]]; then
                cp_log "poll: Show ID '${SHOW_ID}' is owned by another player - check the Show name in CrowdPlay settings. Backing off (silencing this until it clears)."
                OWN_OK=0
            fi
            cp_nap 30; continue ;;
    esac

    if [[ -z "$RESP" ]]; then
        # No response (network/timeout). Note the outage ONCE (on the transition)
        # so a persistent relay problem is visible in the log without a line per
        # poll; recovery is noted below. Re-poll with capped backoff.
        if [[ "$NET_OK" -eq 1 ]]; then
            cp_log "poll: relay unreachable (no response) - backing off and retrying; will note when it recovers"
            NET_OK=0
        fi
        cp_nap "$BACKOFF"
        BACKOFF=$(( BACKOFF < 30 ? BACKOFF * 2 : 30 ))
        continue
    fi

    # Got a valid, non-taken response: note recovery of either condition once.
    [[ "$NET_OK" -ne 1 ]] && { cp_log "poll: relay reachable again"; NET_OK=1; }
    [[ "$OWN_OK" -ne 1 ]] && { cp_log "poll: Show ID ownership resolved - polling normally"; OWN_OK=1; }
    BACKOFF=1

    # Player-side pause (defence-in-depth). The relay already refuses visitor
    # presses while paused, so it normally returns nothing here; but if a buggy
    # or compromised relay ever handed us an id while the operator has the show
    # paused, we refuse to run it. Pause state comes from the config file, synced
    # above - independent of the relay.
    if [[ "${PAUSED:-false}" == "true" ]]; then
        [[ -n "$RESP" && "$RESP" != "[]" ]] && cp_log "dispatch: show is paused - ignoring relay commands"
        cp_nap "$INTERVAL_SEC"; continue
    fi

    # Reap finished workers before applying the concurrency cap.
    if (( ${#WORKER_PIDS[@]} > 0 )); then
        live=()
        for p in "${WORKER_PIDS[@]}"; do kill -0 "$p" 2>/dev/null && live+=("$p"); done
        WORKER_PIDS=("${live[@]}")
    fi

    now="$(date +%s)"
    while IFS= read -r CMD_ID; do
        [[ -n "$CMD_ID" ]] || continue
        [[ $RUNNING -eq 1 ]] || break
        # Concurrency cap (cheap check first, so a flood can't even reach jq).
        if (( ${#WORKER_PIDS[@]} >= MAXW )); then
            cp_log "dispatch: worker cap ${MAXW} reached - dropping '$CMD_ID'"
            continue
        fi
        # Local per-command cooldown (defence-in-depth; the relay also enforces).
        cd="$(cp_cmd_cooldown "$CMD_ID")"; [[ "$cd" =~ ^[0-9]+$ ]] || cd=0
        last="${CP_LAST[$CMD_ID]:-0}"
        if (( cd > 0 && now - last < cd )); then
            cp_log "dispatch: '$CMD_ID' in local cooldown ($(( cd - (now - last) ))s left) - dropping"
            continue
        fi
        bash "${HERE}/cp_exec.sh" "$CMD_ID" &
        WORKER_PIDS+=("$!")
        CP_LAST[$CMD_ID]="$now"
    done < <(jq -r '.[]? // empty' <<<"$RESP" 2>/dev/null)

    # Pace the next poll so the relay's Durable Object idles (and stops billing
    # duration) in between. Interruptible, so a Stop during the nap is immediate.
    [[ $RUNNING -eq 1 ]] && cp_nap "$INTERVAL_SEC"
done

# Shutdown: end any in-flight workers, drop the key header, release pid + lock.
if (( ${#WORKER_PIDS[@]} > 0 )); then
    for p in "${WORKER_PIDS[@]}"; do kill "$p" 2>/dev/null || true; done
fi
cp_keyfile_cleanup
rm -f "$CP_PID_FILE" "$CP_RESP_TMP"
cp_log "poll: stopped"
