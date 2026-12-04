#!/bin/bash
# CrowdPlay outbound poll daemon. Runs as the fpp user (see cp_start_daemon).
#
# Registers this show's command catalog + location config with the relay, holds
# an outbound long-poll to /api/poll, and dispatches returned command ids to
# cp_exec.sh (which re-checks the local allowlist). The player never accepts an
# inbound connection.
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
HOLD_SEC="$(cp_cfg '.poll.holdSec' '25')"
MAXW="$(cp_cfg '.poll.maxWorkers' '8')"
[[ "$MAXW" =~ ^[0-9]+$ && "$MAXW" -ge 1 ]] || MAXW=8

if [[ -z "$RELAY_URL" || -z "$SHOW_ID" ]]; then
    cp_log "poll: relayUrl/showId not configured - stopping"
    rm -f "$CP_PID_FILE"
    exit 1
fi

RUNNING=1
CURL_PID=""
declare -A CP_LAST=()     # command id -> epoch of last local dispatch (cooldown)
WORKER_PIDS=()            # live cp_exec.sh child pids (concurrency cap)

# Stop at once: drop out of the loop and abort the in-flight poll. The shutdown
# section below ends any running workers.
cp_shutdown() { RUNNING=0; [[ -n "$CURL_PID" ]] && kill "$CURL_PID" 2>/dev/null || true; }
trap cp_shutdown TERM INT

cp_log "poll: starting (relay=$RELAY_URL show=$SHOW_ID hold=${HOLD_SEC}s maxWorkers=$MAXW pid=$$)"
cp_relay_register || cp_log "poll: initial register failed (will still poll)"
BACKOFF=1
CP_HDR="$(cp_keyfile "$SHOW_KEY")"

while [[ $RUNNING -eq 1 ]]; do
    # Interruptible long-poll: run curl in the background and wait on it, so a
    # Stop (SIGTERM) aborts the request immediately instead of blocking for up to
    # --max-time. Nothing is dispatched once a Stop has been seen.
    : > "$CP_RESP_TMP" 2>/dev/null || true
    curl -sS --max-time "$((HOLD_SEC + 10))" \
         -H "X-CrowdPlay-Show: ${SHOW_ID}" \
         -H @"$CP_HDR" \
         -o "$CP_RESP_TMP" \
         "${RELAY_URL%/}/api/poll?show=${SHOW_ID}&hold=${HOLD_SEC}" 2>/dev/null &
    CURL_PID=$!
    wait "$CURL_PID" 2>/dev/null
    CURL_PID=""
    [[ $RUNNING -eq 1 ]] || break        # Stop requested during the poll -> no dispatch

    RESP="$(cat "$CP_RESP_TMP" 2>/dev/null)"

    case "$RESP" in
        *show-taken*)
            cp_log "poll: Show ID '${SHOW_ID}' is owned by another player - check the Show name in CrowdPlay settings. Backing off."
            sleep 30; continue ;;
    esac

    if [[ -z "$RESP" ]]; then
        # timeout / transient - re-poll with capped backoff
        sleep "$BACKOFF"
        BACKOFF=$(( BACKOFF < 30 ? BACKOFF * 2 : 30 ))
        continue
    fi
    BACKOFF=1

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
done

# Shutdown: end any in-flight workers, drop the key header, release pid + lock.
if (( ${#WORKER_PIDS[@]} > 0 )); then
    for p in "${WORKER_PIDS[@]}"; do kill "$p" 2>/dev/null || true; done
fi
cp_keyfile_cleanup
rm -f "$CP_PID_FILE" "$CP_RESP_TMP"
cp_log "poll: stopped"
