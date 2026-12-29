# ⚡ CrowdPlay — Put the Show in Their Hands

### *FPP Plugin: Let Your Audience Trigger Your Show — Live*

[![FPP Compatible](https://img.shields.io/badge/FPP-10.x%2B-red?style=for-the-badge&logo=raspberry-pi)](https://github.com/FalconChristmas/fpp)
[![Platform](https://img.shields.io/badge/Platform-Pi%20%7C%20BBB%20%7C%20Debian-c51a4a?style=for-the-badge&logo=raspberry-pi)](https://github.com/FalconChristmas/fpp)
[![Powered by Cloudflare](https://img.shields.io/badge/Relay-Cloudflare%20Workers-F38020?style=for-the-badge&logo=cloudflare)](https://workers.cloudflare.com/)
[![No Inbound Ports](https://img.shields.io/badge/Security-Zero%20Inbound%20Ports-2ea44f?style=for-the-badge&logo=letsencrypt)](#-the-security-story-why-this-is-safe)
[![License](https://img.shields.io/badge/License-Noncommercial-green?style=for-the-badge)](LICENSE)
[![GitHub](https://img.shields.io/badge/GitHub-focusedonsound-181717?style=for-the-badge&logo=github)](https://github.com/focusedonsound/fpp-CrowdPlay)

---

---

> **Turn every spectator into part of the show. CrowdPlay lets the people watching your display reach out and *make something happen* — wave a tree, fire a snow machine, launch a finale — from a button you drop onto your own website or your Remote Falcon page. One tap and the magic is in their hands… and your show player never touches the open internet. ⚡**

<p align="center">
  <img src="https://raw.githubusercontent.com/focusedonsound/fpp-CrowdPlay/master/icon.png"
       alt="CrowdPlay — tap the button, trigger the show"
       width="200" style="border-radius:16px;" />
  <br/>
  <em>Tap the button. Trigger the show. That's CrowdPlay.</em>
</p>

---

## 🎄 Table of Contents

- [What Is CrowdPlay?](#-what-is-crowdplay)
- [Feature Overview](#-feature-overview)
- [How It Works (Architecture)](#-how-it-works-architecture)
- [The Visitor Press Flow](#-the-visitor-press-flow)
- [The Security Story (Why This Is Safe)](#-the-security-story-why-this-is-safe)
- [What Is Stored and Sent](#-what-is-stored-and-sent)
- [Installation](#-installation)
- [Configuration](#-configuration)
- [Embedding the Button](#-embedding-the-button-anywhere)
- [Location Gate (Be-Near-the-Show)](#-location-gate-be-near-the-show)
- [Bot Protection](#-bot-protection)
- [Custom Button Images](#-custom-button-images)
- [Per-Control Scheduling](#-per-control-scheduling)
- [Free vs. Licensed](#-free-vs-licensed)
- [Config Reference](#-config-reference)
- [Credits](#-credits)
- [License](#-license)

---

## ⚡ What Is CrowdPlay?

**CrowdPlay** is a Falcon Player plugin that hands the controls of your light show to your audience — safely.

Hosted viewer pages (and Remote Falcon) are fantastic, but they only let visitors *request* or *vote* on whole sequences that queue up and play later. CrowdPlay fills the missing gap: the **fire-now moment**. A visitor taps a button and *right now* an effect plays on a prop, a snow machine kicks on, or your finale rips. You choose the FPP command behind each button, and the button does exactly what that command does.

You embed a button — on your **own website**, your **Remote Falcon** viewer page, anywhere that takes an `<iframe>` — and that's it. Behind the scenes the plugin asks a hosted relay for new presses every few seconds (**outbound** only) and runs only the commands **you** explicitly allowed. Your show player is **never reachable from the internet** — no port forwarding, no exposed hostname, no tunnel pointing at your box.

It's built by a Christmas lighting enthusiast, for Christmas lighting enthusiasts: install from the FPP Plugin Manager, name your show, pick the commands to expose, paste one embed snippet, hit Start. Go let the crowd play your show. ⚡

---

## ✨ Feature Overview

| Feature | Description |
|---|---|
| 🎮 Audience Triggers | Visitors fire your FPP **Commands** from a button you embed |
| 🧩 Embed Anywhere | Self-contained `<iframe>` widget — your site, Remote Falcon, any page |
| 🔒 Zero Inbound Ports | Player polls **outbound** only — never exposed to the internet |
| ✅ Allowlist-Only | The relay can only run commands you explicitly configured — never arbitrary ones |
| 🎚️ Your FPP Commands | Each control runs the FPP command or preset you pick. Effects play on top of the show; commands like `Start Playlist` or `Stop Now` interrupt it |
| 🕹️ One Button Per Control | Each exposed command is independently embeddable |
| ⏱️ Smart Rate Limiting | Per-command cooldowns, per-IP burst limits, hourly caps, duplicate suppression |
| 🤝 Per-Visitor Fair Play | Owner-set per-visitor cooldown + hourly cap (show-wide) so one person can't hog a button |
| 💬 Custom Messages | Licensed — put the visitor-facing messages (sent, cooling down, fair-play, closed) in your own voice |
| 🔗 Shared Lanes | Controls that share a prop or machine (fog/bubbles) can share a lane: their presses run one at a time. Cooldowns are per control, and every viewer sees the live countdown |
| 📍 Location Gate | Optional — require visitors to be physically near the show (GPS + geofence) |
| 🛡️ Bot Protection | Optional per-show Cloudflare Turnstile check |
| 🎨 Themed Widget | Custom button colors, headline, and badge removal (licensed) |
| 🖼️ Custom Button Images | Upload a PNG / JPG / WEBP / GIF / **SVG** per control (licensed) |
| 🗓️ Per-Control Scheduling | Limit a control to specific days & hours in FPP's time zone (licensed) |
| 🧮 Public Counters | Per-control year-over-year tallies ("234 cups of cocoa in 2025") you embed on your own site |
| 📊 Detailed Analytics | Per-control counts over Today/Week/Month/Year windows, plus denial diagnostics (licensed) |
| 🚀 Zero-Setup Hosting | Auto-generated Show ID + private key — a fresh install just works |

---

## 🏗️ How It Works (Architecture)

```
   ┌──────────────┐        taps a button        ┌────────────────────────────┐
   │   Visitor's  │ ──────────────────────────► │  Your webpage / Remote      │
   │    phone     │                             │  Falcon page (iframe widget)│
   └──────────────┘                             └──────────────┬─────────────┘
                                                               │  POST /api/trigger
                                                               ▼
                               ┌──────────────────────────────────────────────┐
                               │            CrowdPlay Relay                    │
                               │     (Cloudflare Worker + Durable Object)      │
                               │                                               │
                               │  • per-show command queue + resource lanes    │
                               │  • cooldowns · per-IP burst · hourly caps     │
                               │  • optional Turnstile bot check               │
                               │  • optional location (geofence) gate          │
                               │  • license validation (tier → limits)         │
                               └──────────────────────────────┬────────────────┘
                                                              ▲│
                   outbound short-poll ONLY                   ││  queued command id
                   (NO inbound ports on the player)           │▼
                               ┌──────────────────────────────────────────────┐
                               │            fpp-CrowdPlay plugin               │
                               │  • registers your allowlist on start          │
                               │  • short-polls the relay for queued presses   │
                               │  • runs ONLY allowlisted commands locally      │
                               └──────────────────────────────┬────────────────┘
                                                              │  POST /api/command
                                                              ▼
                               ┌──────────────────────────────────────────────┐
                               │         FPP  →  your lights / props           │
                               │   (Effect Start · Overlay Model · Command     │
                               │    Preset · snow machine · finale · …)        │
                               └──────────────────────────────────────────────┘
```

| Repo | What |
|---|---|
| **`fpp-CrowdPlay`** (this) | The FPP plugin: settings UI, outbound poll loop, local command execution + allowlist. |
| **`fpp-CrowdPlay-relay`** | The Cloudflare Worker + Durable Object relay: queue, rate limits, Turnstile, location gate, license validation, and the embeddable widget. |

---

## 🎬 The Visitor Press Flow

1. A visitor opens your page and taps a CrowdPlay button (on your site or Remote Falcon).
2. The widget `POST`s the request to the relay — with Turnstile and/or GPS coordinates if you enabled them.
3. The relay checks the rules: is the command allowed? off cooldown? under the IP/hourly limits? near enough? human?
4. If it passes, the press is **queued** in the show's Durable Object and the visitor sees a live status (queued / in-progress / cooldown countdown).
5. Your plugin — **short-polling** the relay outbound — pulls the queued command id.
6. The plugin matches it against your **local allowlist** and runs the real FPP command via `POST /api/command`.
7. The lights react **live**, the lane is held for the duration you set, then released so the next press can fire.

No inbound connection ever reaches your player. The relay can only ever name a command you configured — it can never make your box run something arbitrary.

---

## 🔒 The Security Story (Why This Is Safe)

This is the heart of CrowdPlay, so it's worth being explicit:

- **No port forwarding. No exposed hostname. No tunnel to your box.** The plugin makes *outbound* connections only and waits for work.
- **Allowlist-enforced locally.** Your player trusts only its own configured command list. The relay sends a command *id*; the plugin maps that id to the real FPP command. A command you didn't configure simply cannot run.
- **Owned by a private key.** Each install creates a private `showKey`, and the relay ties the show name to the first key that registers it (trust-on-first-use). Only your player can register/poll/complete for your show; the public Show ID in the embed URL can't be used to take it over.
- **The relay does the dirty work.** Bot protection, rate limiting, duplicate suppression, and the geofence all run at the edge — abuse is filtered *before* it ever becomes a queued command.

---

## 🔎 What Is Stored and Sent

**On the player**, in `plugindata/fpp-CrowdPlay/`:

- `crowdplay.json` — show name, private show key, license key, your controls and your CrowdPlay settings.
- `counts.json` — how often each control ran. No visitor data.

Both are readable only by FPP's own user, and both stay after an uninstall so a new install keeps your settings. While CrowdPlay runs, the relay's current status is kept in memory (`/dev/shm/fpp-CrowdPlay/`), not on the SD card.

**From the player to the relay** (`crowdplay-relay.nscilingo.workers.dev`), always over an outbound HTTPS connection:

| What | When |
|---|---|
| Show name and private show key | With every request |
| License key; pause, bot protection and per-visitor limits; custom messages and widget appearance; FPP's time zone | When CrowdPlay starts, when you Save or pause, and when FPP's time zone or location changes |
| Every control, **including those that aren't public**: ID, label, lane, cooldown, duration, public setting, button image, schedule and counter settings. Never the FPP command, its arguments or the preset name | Same |
| The show's coordinates (from FPP), radius, tolerance and what to do when a visitor shares no position | Same, only while the location gate is on |
| Press counts per control | After a press, only for controls with a public counter |
| That a control has finished | After each press |
| Button images you upload (they are public) | When you upload one |
| The hash of a visitor you block or unblock | When you do it |

**About visitors**, the relay records a hash of their IP address, the control they pressed and the time, to enforce the limits and to show you heavy users. The hash is SHA-256 with a secret salt per show; the address itself is not stored. Presses count for one hour and are then deleted at the next press or the next time you open the settings page. Daily totals per visitor are deleted after 3 days, the next time the plugin syncs. A blocked visitor stays blocked until you unblock them.

That clean-up only runs while the show is in use. After you stop using CrowdPlay, the relay keeps what it last held until you ask for it to be deleted: [open an issue](https://github.com/focusedonsound/fpp-CrowdPlay/issues) with your show name (never your show key).

---

## 📦 Installation

1. In FPP, open **Content Setup → Plugin Manager**.
2. Find **CrowdPlay** in the list and click **Install**.
3. When it finishes, open the **CrowdPlay** page from the FPP menu.
4. The installer seeds your **Show name/ID** and a private key and pre-fills the hosted relay, so a fresh install works with zero setup.
5. Name your show, add the commands to expose, copy one embed snippet, and click **Start**.

> **Tip:** add the **CrowdPlay – Start / Stop** commands to your FPP schedule to run CrowdPlay only during show hours. If it was on, CrowdPlay starts again by itself after an update, a Reinstall or an FPP restart.

---

## ⚙️ Configuration

Everything lives on the plugin's settings page:

- **Your show** — show name, optional license key (hosted relay is pre-filled for you).
- **Commands** — the allowlist editor. Each control is its own **card** (tap ⓘ next to a field for help). For each control you expose, set:
  - a **label** (what the visitor sees),
  - a **Command Preset** *or* an FPP **Command** + args. The control does whatever that command does in FPP: `FSEQ Effect Start` plays on top of the show, but `Start Playlist` or `Stop Now` **interrupts it**, so choose what visitors may trigger with care,
  - a **group/lane**, **cooldown**, **duration**, and whether it's **public-safe** (shown to visitors),
  - an optional **Public counter** (a noun like "cups of cocoa delivered", which windows to show, a starting count, and a copy-paste embed),
  - *(licensed)* an optional **button image** and a **⏰ schedule** (days/hours).
- **Time zone** — schedules, nightly limits and counters use FPP's own time zone (**Settings → Localization**); there is nothing to set in CrowdPlay.
- **Location gate**, **Bot protection**, **Widget appearance**, and **Counters & analytics** — see below.

Hit **Save** and your settings apply to the relay instantly — no Stop/Start needed.

---

## 🧩 Embedding the Button (Anywhere)

The settings page generates ready-to-paste snippets. Each public-safe control gets its own self-contained `<iframe>`, so you can place buttons independently across your page:

```html
<iframe
  src="https://crowdplay-relay.nscilingo.workers.dev/widget?show=YOUR_SHOW_ID&cmd=wave"
  width="240" height="96" style="border:0;"
  allow="geolocation"
  title="CrowdPlay — Wave the tree"></iframe>
```

- Works on your own website **and** on **Remote Falcon** (RF keeps `<iframe>` embeds).
- `allow="geolocation"` lets the location gate work when you enable it.
- Drop one iframe per control, or embed the all-in-one widget — your call.

---

## 📍 Location Gate (Be-Near-the-Show)

Want only the people *actually standing at your display* to trigger it? Turn on the **location gate**:

- The widget reads the visitor's **GPS** (browser Geolocation, needs HTTPS — the hosted relay is HTTPS).
- The relay checks the distance against your show's coordinates, server-side (haversine).
- A visitor is allowed when `distance ≤ radius + min(their GPS accuracy, your tolerance)` — it adapts to real-world GPS drift while capping spoofed accuracy claims.
- Your show's location is the one in **FPP Settings → Localization**. CrowdPlay keeps no copy, and follows a change within about a minute while it is running.
- The gate can't be turned on until FPP has a location set.
- While the gate is on, your show's coordinates are sent to the relay and kept there, along with the radius and tolerance. Turn the gate off and **Save** to remove them.
- A visitor's position is used for the distance check only and is **not stored**.

---

## 🛡️ Bot Protection

CrowdPlay ships with an **optional per-show Cloudflare Turnstile** check (off by default). The relay already hard-limits every press (cooldowns, per-IP burst, hourly caps, duplicate suppression, and the geofence), so most shows don't need it — but if you want an extra human-verification layer, flip it on from the **Bot protection** card.

---

## 🖼️ Custom Button Images

*(Licensed)* Give any control its own artwork instead of a plain text button. Click **Add** on a command, pick an image, and it uploads straight to the relay and shows as the button background in the widget.

- **Formats:** PNG, JPG, WEBP, GIF, and **SVG** (SVG scales crispest at any button size). **Max 512 KB.**
- Images are **content-addressed** and served from the relay's own origin — the widget never loads an off-origin resource.
- The whole image is shown (never cropped), on a **transparent** button so your host page's background shows through. The text label is hidden on image buttons (still read aloud to screen readers), and status like a cooldown countdown appears as a small caption *below* the artwork.
- **Security:** every image is served with a strict `Content-Security-Policy` and `X-Content-Type-Options: nosniff`, so even a scripted SVG opened directly can't execute.

---

## 🗓️ Per-Control Scheduling

*(Licensed)* Limit a control to **specific days and/or hours** — e.g. *"the Snow Machine only runs Fri–Sun, 6–9 pm."* Click the button under **Schedule** on a command (it reads **Always** until you set one) and pick the days plus a start/end time.

- All windows are evaluated in **FPP's time zone** (Settings → Localization) and are **DST-correct**.
- **Overnight windows** (e.g. 10 pm–2 am) are supported.
- Outside its window, visitors see the button **disabled with a "Back &lt;when&gt;" note** (e.g. *"Back Fri 5:00 pm"*) rather than it vanishing — and the relay **refuses the press server-side**, so the schedule can't be bypassed.
- Leave a control on **"Always"** for no restriction.

> 💡 **Free-tier tip:** per-control scheduling is licensed, but you can still schedule the *whole* widget on/off for free using FPP's own scheduler — add the **CrowdPlay – Start / Stop** commands to your FPP schedule.

---

## 🎟️ Free vs. Licensed

CrowdPlay is **fully usable for free.** Without a license key a show can expose up to **3 controls** and take **30 presses/hour** (shared across all controls) — enough to light up a yard and delight a crowd.

An **optional** license key, validated at the relay, raises those limits and unlocks the extras:

| | Free | Licensed |
|---|---|---|
| Exposed controls | up to 3 | unlimited |
| Presses per hour | 30 | raised with a license key |
| Themed widget (colors, headline) | — | ✅ |
| Custom button images (PNG/JPG/WEBP/GIF/SVG) | — | ✅ |
| Per-control scheduling (days/hours) | — | ✅ |
| "Powered by CrowdPlay" badge | shown | removable |
| Public counters + embeddable counter widget | ✅ | ✅ |
| Press counts for every time window (owner view) | ✅ | ✅ |
| Breakdown of denied presses | — | ✅ |

Everything about obtaining a license lives **off the plugin** — the plugin itself carries no pricing, promotion, or payment links, per FPP's plugin guidelines. See the project website for details.

---

## 🗂️ Config Reference

`plugindata/fpp-CrowdPlay/crowdplay.json`:

```jsonc
{
  "relayUrl": "",                                 // blank = built-in hosted relay
  "showId": "",                                   // seeded at install
  "showKey": "",                                  // private per-show key, sent as the relay auth header
  "licenseKey": "",                               // blank = Free tier
  "upgradeUrl": "",                               // optional "Details" link shown next to the license field
  "poll": { "intervalSec": 3 },  // seconds between outbound polls
  "commands": [
    {
      "id": "wave",
      "label": "Wave the tree",
      "fppCommand": "FSEQ Effect Start",
      "args": ["wave.fseq", false, true, true],   // effect, loop, bg, ifNotRunning
      "lane": "prop-tree",
      "cooldownSec": 10,
      "durationSec": 0,                            // how long the lane is held; 0 = instant (does not stop the effect)
      "publicSafe": true,
      "image": "/img/My%20Show/<hash>.svg",        // licensed: relay-hosted button image (optional)
      "schedule": {                                // licensed: day/hour window (optional; omit = always)
        "days": [5, 6, 0],                         //   0=Sun..6=Sat; omit/empty = any day
        "start": "18:00",                          //   "HH:MM" in FPP's time zone; start>end = overnight
        "end": "21:00"
      },
      "counter": {                                 // optional public counter (free)
        "enabled": true,
        "noun": "cups of cocoa delivered",         //   rendered as "{n} {noun} {window}"
        "windows": ["year", "lastYear", "lifetime"],//   which windows to expose publicly
        "showOnButton": false,                     //   also caption the trigger button
        "seed": 0, "seedYear": 2024                //   optional starting offset
      }
    }
  ],
  "location": {
    "enabled": false,
    "radiusM": 300, "toleranceM": 50,
    "onDenied": "strict"
  },
  "widget": { "buttonColor": "", "textColor": "", "headline": "", "hideBadge": false },  // licensed themed widget + badge removal
  "viewerLimits": { "cooldownSec": 90, "hourlyCap": 15 },  // per-visitor anti-abuse; 0 = off for each
  "messages": { "success": "", "cooldown": "", "viewerCooldown": "", "viewerCap": "", "alreadyQueued": "", "outsideHours": "" },  // licensed; blank = default; {s}/{n}/{when} tokens
  "turnstileRequired": false
}
```

A sibling file `plugindata/fpp-CrowdPlay/counts.json` holds the owner-authoritative public-counter numbers (per-control daily buckets kept ~70 days, plus per-year totals kept forever). It is written locally on every command execution and mirrored to the relay so the public counter matches your own number — it works whether or not the player is online.

---

## 🙌 Credits

Built by **Nick Scilingo** (focusedonsound) for the FPP / Christmas lighting community.
Part of the `fpp-*` plugin family alongside EncoreRadio, SLED, and more.

---

## 📄 License

Free for personal, hobbyist, and noncommercial use under the
[PolyForm Noncommercial License 1.0.0](LICENSE).
