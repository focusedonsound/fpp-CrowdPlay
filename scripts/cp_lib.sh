#!/bin/bash
# Shared helpers for fpp-CrowdPlay. Source this; don't execute it.
# shellcheck shell=bash

CP_MEDIA_DIR="${MEDIADIR:-/home/fpp/media}"
CP_CFG_DIR="${CP_MEDIA_DIR}/plugindata/fpp-CrowdPlay"
CP_CFG_FILE="${CP_CFG_DIR}/crowdplay.json"
# Runtime state (pid/lock/enabled flag/show-key header). Lives
# under plugindata, NOT the plugin folder: FPP deletes the plugin folder on every
# update/reinstall, which would strand the show-key header and drop the enabled
# flag mid-show. plugindata survives updates (§14.9).
CP_STATE_DIR="${CP_MEDIA_DIR}/plugindata/fpp-CrowdPlay/state"
CP_LOG_FILE="${CP_MEDIA_DIR}/logs/plugin-fpp-CrowdPlay.log"
# State that changes while the loop runs: RAM, not the SD card (§5). Emptied at
# every reboot, so the "enabled" flag must not go here.
CP_RUN_DIR="/dev/shm/fpp-CrowdPlay"

# Path to the persistent, mode-600 auth-header file holding the private show
# key. curl reads the header with `-H @file` instead of taking the key on the
# command line (where `ps` would expose it). This is a SINGLE plugin-owned file
# under the state dir - NOT a per-call /tmp file - so an interrupted curl (e.g.
# the daemon killed mid-poll) can never orphan a secret-bearing file in /tmp.
# It holds no more than crowdplay.json already does (same mode-600, same dir
# tree) and is removed at Stop (cp_cmd_stop.sh) and uninstall (fpp_uninstall.sh).
CP_KEY_HDR="${CP_STATE_DIR}/showkey.hdr"

# Local public-counter store (the owner-authoritative "deliveries actually run"
# numbers). Lives in plugindata beside crowdplay.json so it persists across
# plugin upgrades and is readable/writable online or not. Daily buckets are kept
# ~70 days (enough for today/week/month); per-year rollups are kept forever and
# power year / last-year / lifetime.
CP_COUNTS_FILE="${CP_CFG_DIR}/counts.json"
CP_COUNTS_LOCK="${CP_STATE_DIR}/counts.lock"

# Directory this library lives in (= the plugin's scripts/ dir).
CP_SCRIPTS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

# Poll-daemon lifecycle state.
CP_PID_FILE="${CP_STATE_DIR}/poll.pid"
CP_LOCK_FILE="${CP_STATE_DIR}/poll.lock"
CP_ENABLED_FILE="${CP_STATE_DIR}/enabled"   # present = operator wants polling on
CP_RELAY_FILE="${CP_RUN_DIR}/relay.json"  # what the running loop last heard from the relay (shown on the page)

# Write/refresh the key header file and print its path. Idempotent: callers can
# reuse the returned path for the life of the process without re-creating it.
cp_keyfile() {
    local k="$1" tmp
    mkdir -p "$CP_STATE_DIR" 2>/dev/null || return 1
    # Write to a temp file in the SAME dir, then atomically rename it over the
    # target. A plain `> $CP_KEY_HDR` truncates-then-writes, so a concurrent
    # reader (another cp_exec.sh worker's `curl -H @file`, or the poll daemon)
    # could catch the momentarily-empty file and send a blank auth header.
    # rename(2) within one filesystem is atomic: readers see old or new, never
    # empty. Temp stays in the state dir so the rename isn't a cross-device copy.
    tmp="$(mktemp "${CP_KEY_HDR}.XXXXXX" 2>/dev/null)" || return 1
    ( umask 077; printf 'X-CrowdPlay-Key: %s\n' "$k" > "$tmp" ) || { rm -f "$tmp"; return 1; }
    chmod 600 "$tmp" 2>/dev/null
    mv -f "$tmp" "$CP_KEY_HDR" || { rm -f "$tmp"; return 1; }
    printf '%s' "$CP_KEY_HDR"
}

# Remove the persistent key-header file (called at Stop / uninstall).
cp_keyfile_cleanup() { rm -f "$CP_KEY_HDR" "${CP_KEY_HDR}".* 2>/dev/null || true; }

cp_ts()  { date '+%Y-%m-%d %H:%M:%S'; }
cp_log() { echo "[$(cp_ts)] [fpp-CrowdPlay] $*" >> "$CP_LOG_FILE"; }

cp_ensure_dirs() {
    mkdir -p "$CP_CFG_DIR" "$CP_STATE_DIR" "${CP_MEDIA_DIR}/logs" 2>/dev/null || true
}

# Create the RAM folder, owned by fpp (the loop and the web page both run as fpp;
# a start from FPP itself runs as root).
cp_ensure_run_dir() {
    [[ -d "$CP_RUN_DIR" ]] || mkdir -m 700 "$CP_RUN_DIR" 2>/dev/null || true
    [[ "$(id -u)" -ne 0 ]] || chown -hR fpp:fpp "$CP_RUN_DIR" 2>/dev/null || true
}

# --- Poll-daemon lifecycle --------------------------------------------------
# The poll loop ALWAYS runs as the fpp user, even when Start is invoked by fppd
# (root) through an FPP Command or the postStart hook, so the web UI (also fpp)
# can always stop it. setsid gives the daemon its own process group, so Stop can
# signal the daemon together with any in-flight cp_exec workers.
#
# Stop never relies on poll.pid alone. A plugin update runs only fpp_install.sh
# (no preStop), so a loop can outlive its PID file or have written it somewhere
# else (v1.2.0 and older kept it in the plugin folder). cp_our_pids finds our
# processes by what they are actually running.

# cp_is_script <pid> <script> -> 0 if <pid> is "bash .../fpp-CrowdPlay/scripts/<script>".
# Matches the exact argv, so an editor, a tail or a grep that merely mentions the
# script is never taken for it (FPP runs Stop as root). Sets CP_ARGV. A process
# that is just ending has an empty command line: not ours, and not an error.
cp_is_script() {
    CP_ARGV=()
    [[ "$1" =~ ^[0-9]+$ ]] || return 1
    { mapfile -d '' -t CP_ARGV < "/proc/$1/cmdline"; } 2>/dev/null || return 1
    [[ "${CP_ARGV[0]:-}" =~ (^|/)bash$ && "${CP_ARGV[1]:-}" == */fpp-CrowdPlay/scripts/"$2" ]]
}

# cp_our_pids -> every live poll loop and command worker of this plugin, one per
# line. The owner's own "Test" runs (cp_exec.sh --test) are left alone.
cp_our_pids() {
    local pid
    for pid in $(pgrep -f 'fpp-CrowdPlay/scripts/cp_(poll|exec)\.sh' 2>/dev/null); do
        if cp_is_script "$pid" cp_poll.sh; then echo "$pid"
        elif cp_is_script "$pid" cp_exec.sh && [[ "${CP_ARGV[2]:-}" != "--test" ]]; then echo "$pid"
        fi
    done
}

# cp_daemon_running -> 0 if the loop named in poll.pid is alive and really ours
cp_daemon_running() {
    local pid
    [[ -f "$CP_PID_FILE" ]] || return 1
    pid="$(cat "$CP_PID_FILE" 2>/dev/null)"
    cp_is_script "$pid" cp_poll.sh
}

# cp_signal <SIG> <pid>... -> signal each process with its whole group (a loop's
# group holds its workers and their sleeps). Never signals the caller's own group.
cp_signal() {
    local sig="$1" pid pg mine; shift
    mine="$(ps -o pgid= -p $$ 2>/dev/null | tr -d ' ')"
    for pid in "$@"; do
        pg="$(ps -o pgid= -p "$pid" 2>/dev/null | tr -d ' ')" || true
        [[ -n "$pg" ]] || continue
        if [[ "$pg" -gt 1 && "$pg" != "$mine" ]]; then kill "-$sig" -- "-$pg" 2>/dev/null || true
        else kill "-$sig" "$pid" 2>/dev/null || true
        fi
    done
}

# cp_start_daemon -> launch the poll loop as fpp (idempotent; returns at once)
cp_start_daemon() {
    local stray
    cp_ensure_dirs
    cp_ensure_run_dir
    if cp_daemon_running; then
        cp_log "start: poll daemon already running pid=$(cat "$CP_PID_FILE" 2>/dev/null)"
        return 0
    fi
    [[ -f "$CP_CFG_FILE" ]] || { cp_log "start: config not found ($CP_CFG_FILE) - configure CrowdPlay first"; return 1; }
    # Anything of ours still alive without a valid poll.pid is a leftover (a loop
    # that is just stopping, or workers of one that crashed). End it, so there is
    # only ever one loop; the new one waits for the lock by itself.
    mapfile -t stray < <(cp_our_pids)
    if (( ${#stray[@]} > 0 )); then
        cp_log "start: ending leftover process(es) first: ${stray[*]}"
        cp_signal TERM "${stray[@]}"
    fi
    if [[ "$(id -u)" -eq 0 ]]; then
        # Invoked as root (fppd / postStart). Hand the log + state to fpp so the
        # fpp-run daemon can write them, then launch the loop as fpp.
        chown -f fpp:fpp "$CP_LOG_FILE" 2>/dev/null || true
        chown -fR fpp:fpp "$CP_STATE_DIR" 2>/dev/null || true
        runuser -u fpp -- setsid bash "${CP_SCRIPTS_DIR}/cp_poll.sh" </dev/null >/dev/null 2>&1 &
    else
        setsid bash "${CP_SCRIPTS_DIR}/cp_poll.sh" </dev/null >/dev/null 2>&1 &
    fi
    cp_log "start: poll daemon launch requested (runs as fpp)"
    return 0
}

# cp_stop_daemon [signal|async|wait] -> stop every poll loop and worker of ours.
#   signal  send TERM and return. For the preStop hook: FPP must never wait
#           (§2.5), and systemd ends anything left when fppd's service stops.
#   async   send TERM and return; a detached watchdog KILLs what ignores it. For
#           the CrowdPlay - Stop command, which also runs without FPP stopping.
#   wait    (default) return once they have ended. Only for install/uninstall,
#           which replace or delete the files next. fppd does not wait on those.
cp_stop_daemon() {
    local mode="${1:-wait}" pids i
    mapfile -t pids < <(cp_our_pids)
    rm -f "$CP_PID_FILE" "$CP_RELAY_FILE"
    if (( ${#pids[@]} == 0 )); then
        cp_log "stop: no poll daemon running"
        cp_keyfile_cleanup
        return 0
    fi
    cp_signal TERM "${pids[@]}"
    cp_log "stop: signalled ${pids[*]}"
    case "$mode" in
        signal) ;;
        async)
            setsid bash "${CP_SCRIPTS_DIR}/cp_reap.sh" "${pids[@]}" </dev/null >/dev/null 2>&1 & ;;
        *)
            cp_reap "${pids[@]}" ;;
    esac
    cp_keyfile_cleanup
}

# cp_reap <pid>... -> wait up to 3s for our processes to end, then KILL the rest.
# Re-checks what each PID is running, so a reused number is never hit.
cp_reap() {
    local pid i left
    for i in 1 2 3 4 5 6 7; do
        left=()
        for pid in "$@"; do
            if cp_is_script "$pid" cp_poll.sh || cp_is_script "$pid" cp_exec.sh; then left+=("$pid"); fi
        done
        (( ${#left[@]} > 0 )) || return 0
        (( i < 7 )) && sleep 0.5
    done
    cp_log "stop: ${left[*]} ignored TERM - killing"
    cp_signal KILL "${left[@]}"
}

# cp_cmd_cooldown <id> -> that command's cooldownSec from the local allowlist (0 if unset)
cp_cmd_cooldown() {
    jq -r --arg id "$1" 'first(.commands[]? | select(.id==$id) | .cooldownSec) // 0' "$CP_CFG_FILE" 2>/dev/null
}

# cp_cfg <jq-filter> [default] -> value from crowdplay.json
cp_cfg() {
    local filter="$1" def="${2:-}"
    [[ -f "$CP_CFG_FILE" ]] || { printf '%s' "$def"; return; }
    local v
    v="$(jq -r "$filter // empty" "$CP_CFG_FILE" 2>/dev/null)"
    [[ -n "$v" ]] && printf '%s' "$v" || printf '%s' "$def"
}

# cp_local_fpp_api -> the local FPP command endpoint
cp_local_fpp_api() { printf '%s' 'http://127.0.0.1/api/command'; }

# --- FPP's own settings (§3.9) ----------------------------------------------
# The time zone and the show's location are FPP settings (Settings > Localization).
# CrowdPlay keeps no copy: it reads them whenever it needs them.

# cp_fpp_setting <name> -> {"value","default"} of an FPP setting, or fails if FPP
# didn't answer. FPP reports its default as the value of a setting nobody has set.
cp_fpp_setting() {
    curl -sf --max-time 5 "http://127.0.0.1/api/settings/$1" 2>/dev/null \
        | jq -ce 'select(has("value")) | {value: (.value | tostring), default: (.default // "" | tostring)}' 2>/dev/null
}

# cp_fpp_tz -> FPP's time zone, e.g. America/New_York
cp_fpp_tz() { cp_fpp_setting TimeZone | jq -r '.value' 2>/dev/null; }

# cp_fpp_localization -> sets CP_FPP_TZ, and CP_FPP_LAT/CP_FPP_LON when location
# gating is on (left empty when FPP has no usable location: unset, so still FPP's
# default in Colorado, or not a coordinate; same test as www/cp_fpp.php).
# Returns 1 if FPP didn't answer.
cp_fpp_localization() {
    local lat lon both
    CP_FPP_LAT=""; CP_FPP_LON=""
    CP_FPP_TZ="$(cp_fpp_tz)"
    [[ -n "$CP_FPP_TZ" ]] || return 1
    [[ "$(cp_cfg '.location.enabled')" == "true" ]] || return 0
    lat="$(cp_fpp_setting Latitude)"  || return 1
    lon="$(cp_fpp_setting Longitude)" || return 1
    both="$(printf '%s\n%s\n' "$lat" "$lon" | jq -rs '
        def num: gsub("^\\s+|\\s+$"; "") | if test("^-?[0-9]+([.][0-9]+)?$") then tonumber else null end;
        (.[0].value | num) as $lat | (.[1].value | num) as $lon
        | if $lat == null or $lon == null then empty
          elif $lat < -90 or $lat > 90 or $lon < -180 or $lon > 180 then empty
          elif $lat == 0 and $lon == 0 then empty
          elif $lat == (.[0].default | num) and $lon == (.[1].default | num) then empty
          else "\($lat) \($lon)" end' 2>/dev/null)"
    [[ -z "$both" ]] || read -r CP_FPP_LAT CP_FPP_LON <<<"$both"
}

# Relay address.
# The relay is hosted for everyone; when the config leaves relayUrl blank (the
# default a fresh install seeds), fall back to the built-in hosted relay.
CP_DEFAULT_RELAY="https://crowdplay-relay.nscilingo.workers.dev"
cp_relay()   { local u; u="$(cp_cfg '.relayUrl')"; [[ -n "$u" ]] || u="$CP_DEFAULT_RELAY"; printf '%s' "${u%/}"; }
cp_show()    { cp_cfg '.showId'; }
cp_license() { cp_cfg '.licenseKey'; }
# Private ownership secret - proves this player owns the (public) Show ID.
# Sent as X-CrowdPlay-Key on register/poll/complete; never in the embed URL.
cp_showkey() { cp_cfg '.showKey'; }

# --- Relay replies ----------------------------------------------------------
# cp_relay_diag <curl-rc> <http-code> <body> -> explain a failed relay call.
# Sets CP_DIAG_STATE (unreachable|refused|error), CP_DIAG_KEY (a stable id for
# "the same problem as before") and CP_DIAG_REASON (one sentence for the operator).
cp_relay_diag() {
    local rc="$1" http="$2" body="$3" err=""
    CP_DIAG_STATE="unreachable"; CP_DIAG_KEY="curl-$rc"
    case "$rc" in
        0) ;;
        5|6)  CP_DIAG_REASON="The relay's address could not be looked up. Check this player's internet connection and DNS."; return ;;
        7)    CP_DIAG_REASON="Could not connect to the relay. Check this player's internet connection."; return ;;
        28)   CP_DIAG_REASON="The relay did not answer in time. Check this player's internet connection."; return ;;
        51|60|77|83|90|91)
              CP_DIAG_KEY="certificate"
              CP_DIAG_REASON="The relay's security certificate could not be verified. The usual cause is a wrong clock: check this device's date and time (it thinks it is $(date '+%Y-%m-%d %H:%M'))."; return ;;
        35)   CP_DIAG_REASON="A secure connection to the relay could not be set up. Check this device's date and time (it thinks it is $(date '+%Y-%m-%d %H:%M')) and its internet connection."; return ;;
        *)    CP_DIAG_REASON="The connection to the relay failed (curl error $rc)."; return ;;
    esac
    err="$(jq -r 'if type=="object" then (.error // empty | tostring) else empty end' <<<"$body" 2>/dev/null \
           | tr -cd 'A-Za-z0-9 ._-' | head -c 60)"
    if [[ "$err" == "show-taken" ]]; then
        CP_DIAG_STATE="refused"; CP_DIAG_KEY="show-taken"
        CP_DIAG_REASON="The relay refused this show: the Show name is already claimed by another player. Choose a different Show name and Save."
    elif [[ -n "$err" ]]; then
        CP_DIAG_STATE="refused"; CP_DIAG_KEY="refused-$err"
        CP_DIAG_REASON="The relay refused this show ($err). Check the Show name and license key."
    else
        CP_DIAG_STATE="error"; CP_DIAG_KEY="http-$http"
        CP_DIAG_REASON="The relay sent an unexpected answer (HTTP ${http:-unknown}). This is a problem at the relay or something in between, such as a network sign-in page."
    fi
}

# Register the exposed-command catalog + location config with the relay.
# Sends ONLY what the relay needs to queue/gate/render - never fppCommand/args
# (those stay local; the relay never sees the raw FPP command).
# Time zone and location come from FPP; the location only while gating is on.
# CP_REG_LOC remembers what was sent, so the loop can tell when FPP's change.
# On failure returns 1 with CP_DIAG_* set and logs nothing: the poll loop retries
# this, so the CALLER decides what is worth a log line.
cp_relay_register() {
    local relay show skey payload jqerr resp http rc
    relay="$(cp_relay)"; show="$(cp_show)"; skey="$(cp_showkey)"
    [[ -n "$relay" && -n "$show" ]] || {
        CP_DIAG_STATE="error"; CP_DIAG_KEY="no-show"; CP_DIAG_REASON="No Show name is set yet."; return 1; }
    cp_fpp_localization || {
        CP_DIAG_STATE="error"; CP_DIAG_KEY="fpp-settings"
        CP_DIAG_REASON="FPP did not report its time zone and location settings."; return 1; }
    CP_REG_LOC="${CP_FPP_TZ}|${CP_FPP_LAT}|${CP_FPP_LON}"
    # Build the registration payload. IMPORTANT: use explicit "{key: .field}"
    # form - jq 1.6 (shipped with FPP) does NOT accept the "{field}" object
    # shorthand and fails to compile the whole program, producing no output.
    # Capture jq's stderr so a failure says WHY instead of a vague message.
    jqerr="$(mktemp 2>/dev/null)"
    # The license key is read straight from the config FILE inside jq (never
    # passed as --arg), and the payload is piped to curl with --data-binary @-
    # below, so the key never appears in any process's argv (ps) - §14.4.
    # The location goes in through the environment for the same reason.
    payload="$(CP_LAT="$CP_FPP_LAT" CP_LON="$CP_FPP_LON" jq -c --arg show "$show" --arg tz "$CP_FPP_TZ" \
        '{show: $show,
          licenseKey: (.licenseKey // ""),
          location: ( (.location // {}) as $loc
                      | if $loc.enabled and env.CP_LAT != "" then
                          { enabled: true, lat: (env.CP_LAT | tonumber), lon: (env.CP_LON | tonumber),
                            radiusM: $loc.radiusM, toleranceM: $loc.toleranceM,
                            onDenied: $loc.onDenied }
                        else { enabled: false } end ),
          turnstileRequired: (.turnstileRequired // false),
          paused: (.paused // false),
          viewerLimits: (.viewerLimits // null),
          messages: (.messages // null),
          style: (.widget // null),
          tz: $tz,
          commands: [ .commands[]? | {
              id: .id,
              label: .label,
              lane: .lane,
              cooldownSec: .cooldownSec,
              durationSec: .durationSec,
              publicSafe: .publicSafe,
              image: .image,
              schedule: (.schedule // null),
              counter: (.counter // null)
          } ]}' \
        "$CP_CFG_FILE" 2>"${jqerr:-/dev/null}")"
    if [[ -z "$payload" ]]; then
        CP_DIAG_STATE="error"; CP_DIAG_KEY="config"
        CP_DIAG_REASON="The saved settings could not be read${jqerr:+ ($(tr '\n' ' ' < "$jqerr" 2>/dev/null | head -c 200))}."
        [[ -n "$jqerr" ]] && rm -f "$jqerr"
        return 1
    fi
    [[ -n "$jqerr" ]] && rm -f "$jqerr"
    local hdr; hdr="$(cp_keyfile "$skey")"
    # The HTTP status is appended on its own last line, then split off.
    resp="$(printf '%s' "$payload" | curl -sS --max-time 15 -X POST "${relay}/api/register" \
        -H 'Content-Type: application/json' -H @"$hdr" \
        -w '\n%{http_code}' --data-binary @- 2>/dev/null)"
    rc=$?
    http="${resp##*$'\n'}"; resp="${resp%$'\n'*}"
    if [[ "$rc" -eq 0 ]] && jq -e '.ok == true' <<<"$resp" >/dev/null 2>&1; then
        cp_log "register: ok (show=$show) -> $resp"
        return 0
    fi
    cp_relay_diag "$rc" "$http" "$resp"
    return 1
}

# --- Public counters (plugin-authoritative local store) ---------------------
# cp_count_dates -> "<today> <year> <oldest daily bucket to keep, 70 days ago>" in
# FPP's time zone (the system's if FPP doesn't answer). Years are never pruned.
cp_count_dates() {
    local tz; tz="$(cp_fpp_tz)"
    if [[ -n "$tz" ]]; then export TZ="$tz"; fi
    echo "$(date +%F) $(date +%Y) $(date -d '70 days ago' +%F)"
}

# Record one successful command execution: bump today's daily bucket AND the
# per-year rollup, then prune daily buckets older than the cutoff. Serialised
# with flock so concurrent cp_exec workers can't clobber the file.
cp_count_increment() {
    local id="$1" day year cutoff tmp cur
    [[ -n "$id" ]] || return 0
    cp_ensure_dirs
    read -r day year cutoff <<<"$(cp_count_dates)"
    (
        flock -w 5 9 || exit 0
        cur="$([[ -f "$CP_COUNTS_FILE" ]] && cat "$CP_COUNTS_FILE" 2>/dev/null)"
        [[ -n "$cur" ]] || cur='{"version":1,"daily":{},"yearly":{}}'
        tmp="$(mktemp "${CP_COUNTS_FILE}.XXXXXX" 2>/dev/null)" || exit 0
        # Explicit {key: val} assignments only - jq 1.6 (FPP) rejects {field}.
        if printf '%s' "$cur" | jq -c --arg id "$id" --arg day "$day" --arg year "$year" --arg cutoff "$cutoff" '
              .version = 1
              | .daily  = (.daily  // {})
              | .yearly = (.yearly // {})
              | .daily[$id]  = ((.daily[$id]  // {}) | .[$day]  = ((.[$day]  // 0) + 1))
              | .yearly[$id] = ((.yearly[$id] // {}) | .[$year] = ((.[$year] // 0) + 1))
              | .daily[$id]  = (.daily[$id] | with_entries(select(.key >= $cutoff)))
              | .lastExecTs  = (now | floor)' > "$tmp" 2>/dev/null; then
            chmod 600 "$tmp" 2>/dev/null
            mv -f "$tmp" "$CP_COUNTS_FILE" 2>/dev/null || rm -f "$tmp"
        else
            rm -f "$tmp"
        fi
    ) 9>"$CP_COUNTS_LOCK"
}

# Push the local rollups to the relay so the PUBLIC counter matches the owner's
# number exactly. Plugin-authoritative: the relay replaces its stored values.
# Best-effort - a relay hiccup never affects the local count.
cp_count_push() {
    local relay show skey payload hdr enabled
    relay="$(cp_relay)"; show="$(cp_show)"; skey="$(cp_showkey)"
    [[ -n "$relay" && -n "$show" ]] || return 0
    [[ -f "$CP_COUNTS_FILE" ]] || return 0
    # Counts leave the player ONLY for controls whose public counter is enabled;
    # if none is, nothing is sent (matches the privacy block). Local counting in
    # counts.json is unaffected -- it stays on the player for the owner dashboard.
    enabled="$(jq -c '[.commands[]? | select(.counter.enabled == true) | .id]' "$CP_CFG_FILE" 2>/dev/null)"
    [[ -n "$enabled" && "$enabled" != "[]" ]] || return 0
    payload="$(jq -c --arg show "$show" --argjson ids "$enabled" '
        ($ids) as $k
        | { show: $show,
            daily:  ((.daily  // {}) | with_entries(select(.key as $x | $k | index($x)))),
            yearly: ((.yearly // {}) | with_entries(select(.key as $x | $k | index($x)))) }' \
        "$CP_COUNTS_FILE" 2>/dev/null)"
    [[ -n "$payload" ]] || return 0
    hdr="$(cp_keyfile "$skey")"
    curl -sS --max-time 15 -X POST "${relay}/api/counts" \
        -H 'Content-Type: application/json' -H @"$hdr" \
        -d "$payload" >/dev/null 2>&1 || true
}

# Report a finished command so the relay releases its resource lane.
cp_relay_complete() {
    local id="$1" relay show skey
    relay="$(cp_relay)"; show="$(cp_show)"; skey="$(cp_showkey)"
    [[ -n "$relay" && -n "$show" ]] || return 0
    local hdr; hdr="$(cp_keyfile "$skey")"
    curl -sS --max-time 10 -X POST "${relay}/api/complete" \
        -H 'Content-Type: application/json' -H @"$hdr" \
        -d "$(jq -cn --arg s "$show" --arg i "$id" '{show:$s,id:$i}')" >/dev/null 2>&1 || true
}
