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
cp_ensure_run_dir

RUNNING=1
CURL_PID=""
SLEEP_PID=""
declare -A CP_LAST=()     # command id -> uptime of last local dispatch (cooldown)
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

# Single instance: hold an exclusive lock for our whole lifetime. The short wait
# lets a loop that was just told to stop finish first (Stop, then Start at once).
# Children are started with 9>&- so they never hold the lock after we are gone.
exec 9>"$CP_LOCK_FILE" || exit 1
if ! flock -w 5 9; then
    cp_log "poll: another poll daemon already holds the lock - exiting"
    exit 0
fi
[[ $RUNNING -eq 1 ]] || exit 0
# We own the loop: record our own pid (robust across setsid/runuser/nohup).
echo $$ > "$CP_PID_FILE"

POLL_TIMEOUT=15           # network ceiling; the relay answers immediately (short-poll)
FPP_CHECK_SEC=60          # how often to look for a changed time zone or location in FPP

# Seconds since boot. Used for every delay here instead of the date, because a
# player with no clock battery can jump by years when it first gets the time.
cp_now() { local up _; read -r up _ < /proc/uptime; NOW="${up%%.*}"; }

# Interruptible sleep: a Stop (SIGTERM) aborts it immediately.
cp_nap() { sleep "$1" 9>&- & SLEEP_PID=$!; wait "$SLEEP_PID" 2>/dev/null; SLEEP_PID=""; }

# Identity of the saved config. Save replaces the file, so the inode changes too
# and two saves within one second are still seen as two.
cp_cfg_sig() { stat -c '%i-%Y' "$CP_CFG_FILE" 2>/dev/null || echo none; }

# Wait up to <sec>, but end early on Stop or when the settings are saved, so a
# long interval or back-off never delays a change.
cp_wait() {
    local left="$1" step
    while (( left > 0 )) && [[ $RUNNING -eq 1 ]]; do
        step=$(( left > 3 ? 3 : left ))
        cp_nap "$step"
        left=$(( left - step ))
        [[ "$(cp_cfg_sig)" == "$CFG_SIG" ]] || return 0
    done
}

# Read everything the loop uses from the config file.
cp_load_config() {
    RELAY_URL="$(cp_relay)"
    SHOW_ID="$(cp_cfg '.showId')"
    PAUSED="$(cp_cfg '.paused' 'false')"
    INTERVAL_SEC="$(cp_cfg '.poll.intervalSec' '3')"
    [[ "$INTERVAL_SEC" =~ ^[0-9]+$ && "$INTERVAL_SEC" -ge 1 ]] || INTERVAL_SEC=3
    MAXW="$(cp_cfg '.poll.maxWorkers' '8')"
    [[ "$MAXW" =~ ^[0-9]+$ && "$MAXW" -ge 1 ]] || MAXW=8
    CP_HDR="$(cp_keyfile "$(cp_showkey)")"
}

# Record how the relay is doing: relay.json for the settings page on every
# change, and one log line when a problem starts and when it ends. A problem that
# comes and goes is logged again at most every 10 minutes.
RELAY_KEY=""
PROBLEM_LOGGED=0
declare -A LOGGED_AT=()
cp_relay_state() {   # <key> <state> <reason>
    [[ "$1" != "$RELAY_KEY" || ! -f "$CP_RELAY_FILE" ]] || return 0
    RELAY_KEY="$1"
    cp_ensure_run_dir
    jq -cn --arg s "$2" --arg r "$3" '{state: $s, reason: $r, since: (now | floor)}' \
        > "${CP_RELAY_FILE}.tmp" 2>/dev/null && mv -f "${CP_RELAY_FILE}.tmp" "$CP_RELAY_FILE"
    cp_now
    case "$2" in
        connecting) ;;
        ok) if [[ $PROBLEM_LOGGED -eq 1 ]]; then cp_log "poll: relay is answering normally again"; PROBLEM_LOGGED=0; fi ;;
        *)  if [[ -z "${LOGGED_AT[$1]:-}" ]] || (( NOW - LOGGED_AT[$1] >= 600 )); then
                cp_log "poll: RELAY PROBLEM - $3 Visitor presses won't arrive until this clears. Retrying; not logged again until it changes."
                LOGGED_AT[$1]="$NOW"; PROBLEM_LOGGED=1
            fi ;;
    esac
}

CFG_SIG=""
REG_OK=0; REG_AT=0; REG_WAIT=5     # registration: accepted? / next try / back-off
REG_KEY=""; REG_STATE=""; REG_REASON=""
POLL_OK=1                          # did the last poll get a proper answer?
BACKOFF=2
PAUSE_NOTED=0
FPP_AT=0                           # next check of FPP's time zone and location
NOLOC_NOTED=0

while [[ $RUNNING -eq 1 ]]; do
    # Pick up saved settings (show rename, pause, limits, interval) at once.
    sig="$(cp_cfg_sig)"
    if [[ "$sig" != "$CFG_SIG" ]]; then
        first=$([[ -z "$CFG_SIG" ]] && echo 1 || echo 0)
        CFG_SIG="$sig"
        cp_load_config
        cp_log "poll: $([[ $first -eq 1 ]] && echo starting || echo 'settings changed') (relay=$RELAY_URL show=$SHOW_ID interval=${INTERVAL_SEC}s maxWorkers=$MAXW paused=$PAUSED pid=$$)"
        [[ $first -eq 1 ]] && cp_relay_state connecting connecting ""
        REG_OK=0; REG_AT=0; REG_WAIT=5; POLL_OK=1; BACKOFF=2; PAUSE_NOTED=0
    fi

    # Follow FPP's time zone and location: register again when they change.
    cp_now
    if [[ $REG_OK -eq 1 ]] && (( NOW >= FPP_AT )); then
        FPP_AT=$(( NOW + FPP_CHECK_SEC ))
        if cp_fpp_localization && [[ "${CP_FPP_TZ}|${CP_FPP_LAT}|${CP_FPP_LON}" != "$CP_REG_LOC" ]]; then
            cp_log "poll: FPP's time zone or location changed - updating the relay"
            REG_OK=0; REG_AT=0; REG_WAIT=5
        fi
    fi

    # Register until the relay accepts, backing off 5s..5min. While polls are
    # failing there is no point trying; the first good poll retries it at once.
    cp_now
    if [[ $REG_OK -eq 0 && $POLL_OK -eq 1 ]] && (( NOW >= REG_AT )); then
        if cp_relay_register; then
            REG_OK=1; FPP_AT=$(( NOW + FPP_CHECK_SEC ))
            if [[ -n "$CP_FPP_LAT" || "$(cp_cfg '.location.enabled')" != "true" ]]; then NOLOC_NOTED=0
            elif [[ $NOLOC_NOTED -eq 0 ]]; then
                cp_log "poll: location gating is on but FPP has no location, so visitors are NOT being checked. Set it in FPP's Settings > Localization."
                NOLOC_NOTED=1
            fi
        elif [[ $RUNNING -eq 1 ]]; then
            REG_KEY="$CP_DIAG_KEY"; REG_STATE="$CP_DIAG_STATE"; REG_REASON="$CP_DIAG_REASON"
            cp_relay_state "$REG_KEY" "$REG_STATE" "$REG_REASON"
            cp_now; REG_AT=$(( NOW + REG_WAIT ))
            REG_WAIT=$(( REG_WAIT * 2 > 300 ? 300 : REG_WAIT * 2 ))
        fi
        [[ $RUNNING -eq 1 ]] || break
    fi

    # Interruptible short-poll: ask the relay to answer immediately (hold=0) so
    # its Durable Object can go idle between polls (idle DOs aren't billed for
    # duration). The answer is read through a pipe, so a poll writes no file at
    # all. curl runs in the background, so a Stop aborts the request at once;
    # nothing is dispatched once a Stop has been seen.
    exec {POLL_FD}< <(exec curl -sS --max-time "$POLL_TIMEOUT" -G \
         -H "X-CrowdPlay-Show: ${SHOW_ID}" \
         -H @"$CP_HDR" \
         -w '\n%{http_code}' \
         --data-urlencode "show=${SHOW_ID}" --data "hold=0" \
         "${RELAY_URL%/}/api/poll" 2>/dev/null 9>&-)
    CURL_PID=$!
    RESP=""; IFS= read -r -d '' RESP <&"$POLL_FD"
    exec {POLL_FD}<&-
    wait "$CURL_PID" 2>/dev/null; rc=$?
    CURL_PID=""
    [[ $RUNNING -eq 1 ]] || break        # Stop requested during the poll -> no dispatch

    HTTP="${RESP##*$'\n'}"; RESP="${RESP%$'\n'*}"     # the status is the last line

    # A good answer is a JSON list of command ids, usually empty. Anything else
    # (an error object, a sign-in page) is a relay problem, never a command id.
    good=0; IDS=""
    if [[ $rc -eq 0 && "$RESP" == "[]" ]]; then
        good=1
    elif [[ $rc -eq 0 && -n "$RESP" ]]; then
        IDS="$(jq -r 'if type == "array" then .[] | strings else error("not a list") end' <<<"$RESP" 2>/dev/null)" && good=1
    fi
    if [[ $good -eq 0 ]]; then
        POLL_OK=0
        cp_relay_diag "$rc" "$HTTP" "$RESP"
        cp_relay_state "$CP_DIAG_KEY" "$CP_DIAG_STATE" "$CP_DIAG_REASON"
        cp_wait "$BACKOFF"
        BACKOFF=$(( BACKOFF * 2 > 30 ? 30 : BACKOFF * 2 ))
        continue
    fi
    if [[ $POLL_OK -eq 0 ]]; then POLL_OK=1; REG_AT=0; fi   # back: re-sync now
    BACKOFF=2
    if [[ $REG_OK -eq 1 ]]; then cp_relay_state ok ok ""
    elif [[ -n "$REG_KEY" ]]; then cp_relay_state "$REG_KEY" "$REG_STATE" "$REG_REASON"
    fi

    # Player-side pause (defence-in-depth). The relay already refuses visitor
    # presses while paused, so it normally returns nothing here; but if a buggy
    # or compromised relay ever handed us an id while the operator has the show
    # paused, we refuse to run it. Pause state comes from the config file, synced
    # above - independent of the relay.
    if [[ "$PAUSED" == "true" ]]; then
        if [[ -n "$IDS" && $PAUSE_NOTED -eq 0 ]]; then
            cp_log "dispatch: show is paused - ignoring relay commands"; PAUSE_NOTED=1
        fi
        cp_wait "$INTERVAL_SEC"; continue
    fi

    # Reap finished workers before applying the concurrency cap.
    if (( ${#WORKER_PIDS[@]} > 0 )); then
        live=()
        for p in "${WORKER_PIDS[@]}"; do kill -0 "$p" 2>/dev/null && live+=("$p"); done
        WORKER_PIDS=("${live[@]}")
    fi

    cp_now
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
        last="${CP_LAST[$CMD_ID]:-}"
        if [[ -n "$last" ]] && (( cd > 0 && NOW - last < cd )); then
            cp_log "dispatch: '$CMD_ID' in local cooldown ($(( cd - (NOW - last) ))s left) - dropping"
            continue
        fi
        bash "${HERE}/cp_exec.sh" "$CMD_ID" </dev/null 9>&- &
        WORKER_PIDS+=("$!")
        CP_LAST[$CMD_ID]="$NOW"
    done <<<"$IDS"

    # Pace the next poll so the relay's Durable Object idles (and stops billing
    # duration) in between. Interruptible, so a Stop during the nap is immediate.
    cp_wait "$INTERVAL_SEC"
done

# Shutdown: end any in-flight workers, drop the key header, release pid + lock.
if (( ${#WORKER_PIDS[@]} > 0 )); then
    for p in "${WORKER_PIDS[@]}"; do kill "$p" 2>/dev/null || true; done
fi
cp_keyfile_cleanup
rm -f "$CP_PID_FILE" "$CP_RELAY_FILE"
cp_log "poll: stopped"
