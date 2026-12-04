#!/bin/bash
# Shared helpers for fpp-CrowdPlay. Source this; don't execute it.
# shellcheck shell=bash

CP_MEDIA_DIR="${MEDIADIR:-/home/fpp/media}"
CP_CFG_DIR="${CP_MEDIA_DIR}/plugindata/fpp-CrowdPlay"
CP_CFG_FILE="${CP_CFG_DIR}/crowdplay.json"
CP_STATE_DIR="${CP_MEDIA_DIR}/plugins/fpp-CrowdPlay/state"
CP_LOG_FILE="${CP_MEDIA_DIR}/logs/plugin-fpp-CrowdPlay.log"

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
CP_RESP_TMP="${CP_STATE_DIR}/poll.resp"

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

# --- Poll-daemon lifecycle --------------------------------------------------
# The poll loop ALWAYS runs as the fpp user, even when Start is invoked by fppd
# (root) through an FPP Command or the postStart hook, so the web UI (also fpp)
# can always stop it. setsid gives the daemon its own process group, so Stop can
# signal the daemon together with any in-flight cp_exec workers.

# cp_daemon_running -> 0 if the poll daemon is alive
cp_daemon_running() {
    local pid
    [[ -f "$CP_PID_FILE" ]] || return 1
    pid="$(cat "$CP_PID_FILE" 2>/dev/null)"
    [[ -n "$pid" ]] && kill -0 "$pid" 2>/dev/null
}

# cp_start_daemon -> launch the poll loop as fpp (idempotent)
cp_start_daemon() {
    cp_ensure_dirs
    if cp_daemon_running; then
        cp_log "start: poll daemon already running pid=$(cat "$CP_PID_FILE" 2>/dev/null)"
        return 0
    fi
    [[ -f "$CP_CFG_FILE" ]] || { cp_log "start: config not found ($CP_CFG_FILE) - configure CrowdPlay first"; return 1; }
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

# cp_stop_daemon -> stop the poll loop and its workers at once
cp_stop_daemon() {
    local pid i
    if [[ -f "$CP_PID_FILE" ]]; then
        pid="$(cat "$CP_PID_FILE" 2>/dev/null)"
        if [[ -n "$pid" ]] && kill -0 "$pid" 2>/dev/null; then
            # Negative pid signals the daemon's whole process group (daemon + workers).
            kill -TERM "-${pid}" 2>/dev/null || kill -TERM "$pid" 2>/dev/null || true
            for i in 1 2 3 4 5 6; do kill -0 "$pid" 2>/dev/null || break; sleep 0.5; done
            if kill -0 "$pid" 2>/dev/null; then
                kill -KILL "-${pid}" 2>/dev/null || kill -KILL "$pid" 2>/dev/null || true
            fi
            cp_log "stop: signalled poll daemon group pid=$pid"
        fi
        rm -f "$CP_PID_FILE"
    else
        cp_log "stop: no poll daemon running"
    fi
    cp_keyfile_cleanup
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
cp_local_fpp_api() { cp_cfg '.fppApi' 'http://127.0.0.1/api/command'; }

# Relay coordinates.
# The relay is hosted for everyone; when the config leaves relayUrl blank (the
# default a fresh install seeds), fall back to the built-in hosted relay.
CP_DEFAULT_RELAY="https://crowdplay-relay.nscilingo.workers.dev"
cp_relay()   { local u; u="$(cp_cfg '.relayUrl')"; [[ -n "$u" ]] || u="$CP_DEFAULT_RELAY"; printf '%s' "${u%/}"; }
cp_show()    { cp_cfg '.showId'; }
cp_license() { cp_cfg '.licenseKey'; }
# Private ownership secret - proves this player owns the (public) Show ID.
# Sent as X-CrowdPlay-Key on register/poll/complete; never in the embed URL.
cp_showkey() { cp_cfg '.showKey'; }

# Register the exposed-command catalog + location config with the relay.
# Sends ONLY what the relay needs to queue/gate/render - never fppCommand/args
# (those stay local; the relay never sees the raw FPP command).
cp_relay_register() {
    local relay show lic skey payload jqerr resp
    relay="$(cp_relay)"; show="$(cp_show)"; lic="$(cp_license)"; skey="$(cp_showkey)"
    [[ -n "$relay" && -n "$show" ]] || { cp_log "register: relayUrl/showId not set"; return 1; }
    # Build the registration payload. IMPORTANT: use explicit "{key: .field}"
    # form - jq 1.6 (shipped with FPP) does NOT accept the "{field}" object
    # shorthand and fails to compile the whole program, producing no output.
    # Capture jq's stderr so a failure says WHY instead of a vague message.
    jqerr="$(mktemp 2>/dev/null)"
    payload="$(jq -c --arg show "$show" --arg lic "$lic" \
        '{show: $show,
          licenseKey: $lic,
          location: ( (.location // {}) as $loc
                      | if $loc.enabled then
                          { enabled: true, lat: $loc.lat, lon: $loc.lon,
                            radiusM: $loc.radiusM, toleranceM: $loc.toleranceM,
                            onDenied: $loc.onDenied }
                        else { enabled: false } end ),
          turnstileRequired: (.turnstileRequired // false),
          style: (.widget // null),
          tz: (.showTz // null),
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
        cp_log "register: could not build payload${jqerr:+ ($(tr '\n' ' ' < "$jqerr" 2>/dev/null))}"
        [[ -n "$jqerr" ]] && rm -f "$jqerr"
        return 1
    fi
    [[ -n "$jqerr" ]] && rm -f "$jqerr"
    local hdr; hdr="$(cp_keyfile "$skey")"
    resp="$(curl -sS --max-time 15 -X POST "${relay}/api/register" \
        -H 'Content-Type: application/json' -H @"$hdr" \
        -d "$payload" 2>/dev/null)"
    cp_log "register: -> ${resp:-<no response>}"
    # Report whether the relay actually accepted the config, so callers (e.g.
    # save.php) can tell the user the settings synced vs. need a retry. The
    # long-poll daemon tolerates a non-zero return and keeps polling regardless.
    if [[ -z "$resp" ]]; then
        cp_log "register: no response from relay ${relay} (unreachable?)"
        return 1
    fi
    case "$resp" in
        *show-taken*)
            cp_log "register: SHOW ID TAKEN - another player already claimed '${show}'. Pick a different Show name in the CrowdPlay settings."
            return 1 ;;
    esac
    case "$resp" in
        *'"ok":true'*|*'"ok": true'*) return 0 ;;
        *) cp_log "register: relay rejected the config"; return 1 ;;
    esac
}

# --- Public counters (plugin-authoritative local store) ---------------------
cp_showtz() { cp_cfg '.showTz'; }
# Today's date / current year in the show timezone (falls back to the system tz).
cp_count_day()  { local tz; tz="$(cp_showtz)"; if [[ -n "$tz" ]]; then TZ="$tz" date +%F 2>/dev/null || date +%F; else date +%F; fi; }
cp_count_year() { local tz; tz="$(cp_showtz)"; if [[ -n "$tz" ]]; then TZ="$tz" date +%Y 2>/dev/null || date +%Y; else date +%Y; fi; }
# Oldest daily bucket to keep (~70 days ago). Yearly rollups are never pruned.
cp_count_cutoff() {
    local tz; tz="$(cp_showtz)"
    if [[ -n "$tz" ]]; then TZ="$tz" date -d '70 days ago' +%F 2>/dev/null || date -d '70 days ago' +%F 2>/dev/null || date +%F
    else date -d '70 days ago' +%F 2>/dev/null || date +%F; fi
}

# Record one successful command execution: bump today's daily bucket AND the
# per-year rollup, then prune daily buckets older than the cutoff. Serialised
# with flock so concurrent cp_exec workers can't clobber the file.
cp_count_increment() {
    local id="$1" day year cutoff tmp cur
    [[ -n "$id" ]] || return 0
    cp_ensure_dirs
    day="$(cp_count_day)"; year="$(cp_count_year)"; cutoff="$(cp_count_cutoff)"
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
    local relay show skey payload hdr
    relay="$(cp_relay)"; show="$(cp_show)"; skey="$(cp_showkey)"
    [[ -n "$relay" && -n "$show" ]] || return 0
    [[ -f "$CP_COUNTS_FILE" ]] || return 0
    payload="$(jq -c --arg show "$show" '{show:$show, daily:(.daily // {}), yearly:(.yearly // {})}' "$CP_COUNTS_FILE" 2>/dev/null)"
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
