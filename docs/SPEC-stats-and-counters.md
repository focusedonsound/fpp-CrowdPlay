# CrowdPlay — Stats & Public Counters (Design Spec)

**Status:** Draft · not built · supersedes backlog issue #4
**Author:** Nick Scilingo
**Last updated:** 2026-12-03

---

## 1. Motivation

CrowdPlay already keeps *lite* stats (per-control all-time total + last hour). A tester
(Jason, "hot cocoa deliveries") asked for something different: **public, year-over-year
counters the show owner can display as part of the show's story**, e.g.

> "☕ 234 cups of cocoa delivered in 2025 · 123 in 2026"

…embedded on their own site or Remote Falcon page. This is a **show scoreboard**, not an
analytics dashboard. This spec covers the counters feature end-to-end, plus the owner-facing
metrics that back it.

### Goals
- Durable **per-control counts** over multiple time windows: **Today, This week, This month,
  This year, Last year, Lifetime**.
- **Owner chooses which windows to expose** publicly, per counter.
- **Owner-facing metrics live in the plugin page** and are viewable there, online or not.
- A **public read API** so other tools (Jason's plugin, an RF page) can consume the numbers.
- A ready-made **embeddable counter widget** for owners who don't want to build their own.
- An optional **count caption on the trigger button** itself.
- **Custom label/noun** per counter ("cups of cocoa delivered", not "pressed").
- A **seed/offset** so a counter can start from a pre-existing number.

### Non-goals (for this spec)
- Deep per-visitor analytics, funnels, or geographic heat maps (separate backlog items
  #10 / #11).
- Any pricing/payment UI (stays off-plugin, per FPP rules — see §10).

---

## 2. Terminology

| Term | Meaning |
|---|---|
| **Press / trigger** | A visitor tapping a control in the widget. |
| **Delivery / execution** | A press the **plugin actually ran** on the FPP box (a successful press). |
| **Denial** | A press the **relay refused** (too-far, cooldown, outside-hours, rate limit, hourly cap). The plugin never sees these. |
| **Counter** | A per-control, owner-configured public tally with a noun and a chosen set of windows. |
| **Window** | A time range: `today`, `week`, `month`, `year`, `lastYear`, `lifetime`. |

All window boundaries are evaluated in the **show time zone** (`showTz`, already stored for
scheduling). Week starts **Sunday** by default (see Open Questions).

---

## 3. Architecture — where counts live

Two counting points, because of how CrowdPlay works and its security model:

- The **relay** observes *every* press — including **denials** — and is the only component
  that can serve a **public** counter (the plugin has **no inbound internet** by design).
- The **plugin** only ever learns about commands it **executes**. That execution count is the
  truest "deliveries actually run on your box", and it lives **locally**, so the owner owns a
  durable copy that works offline and survives a relay/show reset.

### Source-of-truth model (plugin-authoritative)
1. **Plugin** increments a **local daily bucket** each time it executes a command. This is the
   owner-facing source of truth, rendered in the plugin page from local data — **online or not**.
2. **Plugin pushes** rolled-up totals to the relay (on execute/complete batches + a periodic
   sync) so the **public counter matches the owner's number exactly**.
3. **Relay** keeps its own daily buckets of **allowed + denied** presses — used for the public
   counter fallback, for **denial diagnostics**, and for **reconciliation** against the pushed
   numbers.

> If the plugin is offline, the public counter simply serves the last pushed value (stale, not
> wrong) until the plugin reconnects. Denials are always relay-native and shown in the plugin
> page labeled "(from relay)".

---

## 4. Data model

### 4.1 Plugin local store — `plugindata/fpp-CrowdPlay/counts.json`
```jsonc
{
  "version": 1,
  "daily":  { "<cmd_id>": { "2026-12-03": 12, "2026-12-02": 31, ... } },  // ~13 months kept
  "yearly": { "<cmd_id>": { "2025": 234, "2026": 1204 } },                // kept forever
  "lastSyncTs": 1733200000
}
```
- **Daily buckets** power Today / Week / Month / This-year.
- **Yearly rollups** power Last-year / Lifetime and are **never pruned**.
- When a day ages out of the ~13-month daily window it is already folded into its yearly
  rollup, so nothing is lost for year/lifetime.
- **Lifetime** = `sum(yearly[cmd]) + seed[cmd]`.
- JSON (not SQLite) to match `crowdplay.json` and avoid a hard PHP-sqlite dependency. Written
  with the same atomic temp-file + lock pattern as `save.php`.

### 4.2 Relay store (Durable Object)
- `counts_daily(cmd_id, day, allowed, denied)` — day = `YYYY-MM-DD` in `showTz`.
- `counts_denied(cmd_id, day, reason, n)` — denial breakdown for diagnostics.
- `counts_pushed(cmd_id, year, n)` + `counts_pushed_daily` — the plugin-authoritative numbers
  the public counter serves. Same ~13-month daily / forever-yearly retention.

### 4.3 Per-control config (added to each command in `crowdplay.json`)
```jsonc
"counter": {
  "enabled": true,
  "noun": "cups of cocoa delivered",          // rendered as "{n} {noun} {window-label}"
  "windows": ["today", "month", "year", "lifetime"],  // which to EXPOSE publicly
  "showOnButton": false,                        // also show a caption on the trigger button
  "seed": 500,                                  // optional starting offset…
  "seedYear": 2024                              // …attributed to this year (optional)
}
```
The plugin page always shows **all** windows to the owner; `windows` only controls what the
**public** counter/endpoint/button caption display.

---

## 5. Counting rules

- **Plugin:** on each successful command execution, `daily[cmd][today_in_showTz] += 1`. At year
  boundaries the previous year's dailies are summed into `yearly`.
- **Relay:** on each allowed trigger, `counts_daily.allowed += 1`; on each denial,
  `counts_daily.denied += 1` and `counts_denied[reason] += 1`.
- **Window math (from daily + yearly):**
  - `today` = today's bucket
  - `week` = sum last 7 days (Sun–Sat, showTz)
  - `month` = calendar month-to-date
  - `year` = calendar year-to-date (dailies) — reconciled with `yearly` for closed years
  - `lastYear` = `yearly[year-1]`
  - `lifetime` = `sum(yearly) + seed`

---

## 6. Surfaces

### 6.1 Plugin page — owner dashboard (local data)
Extend the existing analytics panel to a full window table, rendered from `counts.json`:

| Control | Today | This week | This month | This year | Last year | Lifetime |
|---|---|---|---|---|---|---|
| ☕ Hot Cocoa | 12 | 40 | 357 | 1,204 | 234 | 2,184 |

Plus, when online, a **"Denials (from relay)"** mini-section (too-far / cooldown / outside-hours
/ rate-limit / hourly-cap) and an **in-sync** indicator comparing local vs. relay totals.

The plugin page is also the **control center** for each counter (likely on the command card):
- **noun** template, **windows** checklist, **seed/seedYear**, **showOnButton** toggle;
- a **copy-paste embed snippet** for the counter widget (like the button embed snippets).

### 6.2 Public counts API (relay)
```
GET /api/show/<id>/counts   → 200
{
  "tz": "America/New_York",
  "asOf": 1733200000,
  "commands": [
    { "id": "cocoa", "label": "Hot Cocoa", "noun": "cups of cocoa delivered",
      "windows": { "today": 12, "week": 40, "month": 357,
                   "year": 1204, "lastYear": 234, "lifetime": 2184 } }
  ]
}
```
- Aggregate only (no PII). Serves the **plugin-pushed** numbers.
- Returns only commands/windows the owner **enabled for public**. (The owner dashboard reads
  everything separately.)
- This is what Jason consumes directly in his own plugin / RF page.

### 6.3 Embeddable counter widget (relay)
```
GET /counter?show=<id>&cmd=cocoa[&windows=today,year][&theme=…]
```
A small styled iframe: "☕ 357 cups of cocoa delivered this month · 2,184 all-time". Inherits
the premium widget theme. `windows` query param can override the configured set.

### 6.4 Button caption (relay widget)
When `showOnButton` is set, the trigger button shows a count caption in the existing caption
slot (the one used for cooldown / schedule text), e.g. "357 delivered this month". Fed by new
counter fields on `publicList`.

---

## 7. Sync protocol (plugin ↔ relay)

- Plugin pushes rollups on: (a) command-complete batches, (b) a periodic timer (e.g. every N
  minutes while running), (c) Save. Payload is authenticated with the Show Key (same as
  register/poll/complete):
  ```
  POST /api/counts  { show, daily:{cmd:{day:n}}, yearly:{cmd:{year:n}}, seed:{cmd:{n,year}} }
  ```
- Relay stores it as `counts_pushed*` and serves it publicly.
- Reconciliation: relay compares pushed `allowed` totals to its own observed `allowed`; the
  plugin page surfaces any drift. Relay never overwrites the plugin's authoritative number.

---

## 8. Privacy

- Counters are **aggregate counts only** — no IP, location, or visitor identity. The relay's
  existing raw `events` (IP) table keeps its 1-hour prune; nothing visitor-identifying is added
  or retained longer.
- **`pluginInfo.json` `privacy` block must be updated** to declare: "aggregate per-control press
  counts are retained locally on the player and mirrored to the relay for an optional public
  counter." (FPP requires the disclosure to match the code — see [[reference_fpp_monetization_rules]]
  / the privacy-block listing requirement.)

---

## 9. Compliance (FPP listing)

- No pricing, payment, or subscription references anywhere in the plugin/repo — counters are a
  feature, not a storefront. (See the monetization rules verified 2026-12-02.)
- **Free vs. licensed gating is an open decision** (see Open Questions). The public "deliveries"
  counter is strong, low-cost marketing; a basic lifetime counter could be free with the richer
  windows licensed.

---

## 10. Config reference additions

`crowdplay.json`:
- Per command: optional `counter { enabled, noun, windows[], showOnButton, seed, seedYear }`.
- New sibling file `counts.json` (local store, §4.1).

---

## 11. Phased build plan

- **Phase 1 — unblock Jason.** Relay daily buckets (allowed) + `GET /api/show/<id>/counts`
  JSON. Jason consumes it directly; no UI needed.
- **Phase 2 — owner visibility.** Plugin local `counts.json` + the plugin-page window table +
  plugin→relay push (`POST /api/counts`). Plugin becomes authoritative.
- **Phase 3 — the product.** Per-control counter config UI (noun, windows checklist, seed,
  showOnButton) + the embeddable `/counter` widget + copy-embed snippet.
- **Phase 4 — polish.** Button caption + denial breakdown + in-sync indicator + CSV export.

---

## 12. Open questions

1. **Week start** — default **Sunday** (US-typical); make it configurable later?
2. **Authority model** — this spec assumes **plugin-authoritative with push** so the owner's
   local number is the real one. Alternative: relay-independent counting (simpler, no push, but
   two numbers that can drift). Confirm plugin-authoritative.
3. **Free vs. licensed** — are counters a free delight, fully licensed, or a split (basic free /
   rich windows licensed)?
4. **Local store format** — JSON (proposed) vs SQLite. JSON avoids a PHP-sqlite dependency.
5. **Multi-button aggregate** — a single counter that sums several controls (e.g. all cocoa
   buttons)? Deferred unless requested.
6. **Reset / correction** — should the owner be able to edit/reset a counter (vs. only seed)?
   Risk: it's a public number; an audit note may be warranted.
