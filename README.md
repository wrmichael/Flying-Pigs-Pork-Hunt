# Pork Hunt — Flying Pigs hunting page (prototype)

A mashup dashboard for the Flying Pigs International QRP Club:
awards + chat + spotting on one page, built around one question —
**who's on the air right now, and who do *you* still need?**

Header/footer link back to the club home page (`FPHUNT_HOME_URL`,
default https://fpqrp.org/). Compact header with the club logo
(`assets/flying-pigs-logo.svg`, also the favicon; larger on the
splash) — real estate belongs to the hunt list.

**FP numbers are negative** (e.g. FP -4286) everywhere here: hunt
table, who-line, chat badges, quick-log/manual prefill (the FP#
field shows -4286), roster lookup, the JSON API, the session, hunt
chat presence/messages, and the Spot 'em cluster/DX Summit/Spothole comment
(`FP -2041 QRP ...`). Javelina is 0. Inputs accept either sign and
are converted (stored negative in `qsos.fp` / `owner_fpn`, as
awards already did); roster/spot rows of either sign are matched by
magnitude, and the shared awards roster is never rewritten.

## Panels

1. **🎯 On the air now (hero)** — one hunt list merging the spot
   page's two tables: *Piggies in the Sty* (self-spots) and
   *Piggies in the Wild* (RBN/cluster via HamQTH, plus FT8/FT4
   reception reports via PSK Reporter — PSK badge, "heard by N,
   best -7 dB"). Same piggie in both merges into one row with
   all source badges (digital rows merge across the ~3 kHz
   watering hole). Mode chips (All / CW / SSB / FT8-Digi) and
   band chips (bands currently on the air) filter the list,
   persist in localStorage, and the header count reflects the
   filter. FT8/FT4 rows prefill the log form as FT8/FT4
   (stored as Digital with dB RST handling, awards-style). Logged in,
   every row is cross-referenced against your awards log (`qsos`)
   and badged/sorted needed-first:
   - **Needed state** (standard WAS, cutoff 2026-12-08)
   - **Needed country** (DX; roster country or QRZ cache)
   - **Needed for WAS-<year>** (worked before, not this year)
   - **New piggie for you** (FP number never in your log)
   Your own spot is flagged "you" and sorted last. Logged out,
   the list is public with no personal badges.
2. **🏆 Your hunt progress** — WAS x/50, WAS-year, CONUS x/48,
   DX progress to next level (Piglet/Hog/Boar/Flying Pig),
   needed-state chips, pigs worked. Links to `/awards/`.
3. **💬 Hunt chat rooms + messenger dock** — Pork Hunt has
   its *own* multi-room text chat (not the Sty Morse chat,
   which stays a separate room linked from the dock). A
   fixed dock (bottom-right desktop, bottom sheet mobile)
   stays on screen wherever you scroll, collapsible with an
   unread badge; open state and last room persist in
   localStorage. Default room **Hunt HQ** (renameable in
   admin settings) always exists; logged-in members create
   public rooms ("40m CW", "FT8 watering hole", "Sprint
   tonight") with an optional topic, switch via the room
   selector (presence count + per-room unread), and chat
   with presence scoped to the room being viewed. No
   passwords/private rooms in v1. Logged-out visitors read
   Hunt HQ only; sending/creating needs login. Creator or
   club admin can close a room (Hunt HQ cannot be closed);
   rooms idle 7 days auto-archive and messages older than
   7 days are pruned, via hourly-throttled housekeeping on
   poll. **Listen** toggle (default OFF, persisted) keys
   new messages in the current room as `DE CALLSIGN
   message` in Morse via WebAudio (5-40 WPM slider, default
   18, 600 Hz, queued one at a time, off stops keying
   immediately; per-message ▶ replay). Text always stays
   visible - messenger first, no stars/hiding. Storage:
   `hunt_rooms` / `hunt_messages` / `hunt_presence` /
   `hunt_settings` in the shared DB, lazy-created.
   **Admin settings** at `admin.php` (same admin identity
   as awards/spot: config callsign+FP# pairs or roster
   super/is_admin) adjust archive days, retention days,
   max rooms per creator, creation cooldown, max message
   bytes, chat on/off kill switch, and the default room
   name - bounded, CSRF-protected, effective immediately.
4. **Real-time hunt logging** — every hunt row (logged in, not
   your own spot) has **Log it** and **Spot 'em** buttons opening
   a compact prefilled form (callsign, FP#, name, state/country,
   freq, band, mode, RST 599 defaults, date/UTC now, comment
   "Pork Hunt" + power when known). Saving writes to the shared
   awards log (`qsos`) with validation mirroring awards v4.8.0
   exactly, so hunt-logged QSOs are indistinguishable from
   awards-logged ones. Exact dupes (same call/date/UTC, the
   awards import rule) block; same piggie+band+day asks to
   confirm. The list, badges, progress bars and needed chips
   refresh immediately; a toast says what it counted toward
   ("KY counts toward WAS (19/50) + WAS-2026") with **Undo** and
   a "Spot them for the other piggies?" offer. A **Logged this
   hunt** panel lists today's hunt logs with per-entry undo
   (owner-checked; undo only removes hunt-logged rows).
5. **Spot 'em** — spot the piggie you're hunting to the DX
   cluster so other piggies can hunt them too. Spotting another
   station is normal cluster etiquette (unlike self-spotting);
   the form still asks you to affirm you actually heard/worked
   them, since cluster spots must be real reports. Relay reuses
   the spotting page's design/config: telnet `DX` command,
   DX Summit web spot, or Spothole API spot over HTTPS
   (transport chosen on the spot page admin; for hosting that
   blocks telnet ports — DX Summit web spots propagate with a
   `-@` spotter suffix), spotter per spotter
   mode (fixed **W8PIG** or the hunter's own call), ships
   **disabled + test mode**, one relay per member per 10 min
   plus a same-station repeat guard (both skipped for callsigns in
   `FPHUNT_CLUSTER_RATE_EXEMPT` — defaults to `AC9HP` as a debugging
   aid while the relay is brought up; remove it / set `''` once the
   relay is proven), comment sanitised against
   telnet injection, failures non-fatal with a clear message
   ("cluster relay is off — spot not sent"). Relay settings are
   edited once on the spotting page admin (transport
   telnet/dxsummit/spothole, host, port, spotter mode
   fixed/member, Spothole API key + upstream Cluster
   credentials, test connection) and stored in the shared
   `spot_cluster_settings` table, which hunt inherits; hunt
   admin shows them read-only. Config constants
   mirror the spot page and auto-read `../spot/config.local.php`
   when present, so the two pages can't drift apart silently;
   `hunt/config.local.php` overrides (an `ssl://`/`tls://` host
   prefix for TLS-wrapped nodes, often port 443, is inherited
   as-is and connects with SNI; certificate verification defaults
   off via `FPHUNT_CLUSTER_TLS_VERIFY` — self-signed node certs are
   common and spot data is public — and connect failures log the
   real PHP/OpenSSL error, never a bare `(0)`). On the DX Summit
   transport, test mode validates the payload and probes the
   endpoint with a GET only (no spot submitted); a real spot
   POSTs JSON and `sent` requires DX Summit's `{"status":"ok"}`.
   The endpoint is undocumented (verified from dxsummit.fi's own
   JS 2026-12-13) — see the spotting page README for setup and
   the courtesy-note recommendation; DX Summit stays available
   as the backup transport. On the **Spothole** transport
   (spothole.app, documented API — key from M0TRT, entered once
   on the spot page admin and inherited here like every other
   relay setting; hunt admin shows key/password set/not set
   only, and neither secret is ever logged), a real spot POSTs
   JSON with an `X-API-Key` header and `sent` requires HTTP
   201; 401/403/422 log `rejected` quoting the response body,
   anything else `failed`, and a missing key logs `failed`
   ("Spothole API key not configured") without posting. Test
   mode probes `GET /api/v3/options` and reports key/credential
   presence only — no spot submitted. Spothole can re-post to
   a DX cluster node via upstream Cluster credentials
   (home node default `spothole.app:7300`), but only when the
   credential callsign's base matches the spotter — so
   upstream needs **fixed W8PIG spotter mode** (an SSID like
   `W8PIG-1` is fine); in member mode, or with no upstream
   password set, spots go to Spothole only and the relay log
   says so. Comment is `FP -nnnn QRP <mode> <power>W <state>`
   (power when known, ~60 chars). HTTPS POSTs prefer cURL with
   an explicit `Content-Length` (stream fallback likewise);
   secrets are trimmed on use, and a Spothole rejection logs
   payload size/key names only. `test_ok`/`sent` require a verified cluster session
   (recognisable greeting/prompt back from the node); a silent
   or TLS-garbage endpoint logs `failed`, a node error logs
   `rejected` — never a false success. Relay attempts are logged
   in `hunt_spots` and mirrored into the spot page's
   `spot_relay_log` for its admin view. Rows show a
   "Spotted ✓ HH:MMZ" badge afterwards.
6. **Log / spot someone** — manual panel for a station who
   isn't on the list (worked or just heard): any callsign,
   roster lookup prefills FP#/name/state for Flying Pigs,
   non-members allowed (awards behaviour), with **Log it** /
   **Spot 'em** (relay only, no log entry) / **Log + Spot**
   from the same form. If that piggie is on the hunt list,
   their row updates (Worked ✓ / Spotted ✓).
7. **Spot yourself** — prominent link to `/spot/`.
8. **🐖 Worked All Pigs** — link panel to the existing WAP page
   (`/wap/`). Low priority until WAP merges into awards; nothing
   scraped or embedded.

First visit shows a splash explaining the page (remembered in
localStorage, About button reopens). Hunt list refreshes by
polling `api.php` every 30 s; the chat dock polls faster
(~5 s open, ~20 s closed). Phone-first, real tables, club look
shared with the spot page.

## Why not frames/iframes?

Wayne floated frames; a native dashboard wins: iframes of three
apps mean triple scrollbars, broken phone layout, three logins to
keep in sync, and — decisively — no cross-reference. The whole
point of the mashup ("a piggie in a state you need is on 7.060
right now") requires joining spots against the awards log, which
only a native page reading the shared DB can do. All three apps
already share `was.sqlite` + `FPSESSION` SSO, so panels are cheap
read-only queries and the full apps stay one click away.

## Data dependencies + graceful degradation

First hunt log/spot lazily creates `hunt_logs` (which
`qsos` rows came from Pork Hunt — recent list, undo, badge)
and `hunt_spots` (spot-'em relay log / rate limit); first
chat use lazily creates the hunt chat tables above. Shares
`was.sqlite` and the
`FPSESSION` login with awards/chat/spot (installs as
`fpqrp.org/hunt/` beside them).

| Panel | Needs | If absent |
|---|---|---|
| Hunt list | spot page `spots` + `external_spots` | note says install `/spot/`; whichever table exists still shows |
| Badges/progress | awards `qsos` (+ `qrz_cache` for DX country) | public list, "no awards log yet" |
| Hunt logging | awards `qsos` (write) | read-only message, no log buttons work |
| Spot 'em relay | spot page admin relay settings (shared DB table; config = defaults) | ships disabled/test; button explains state |
| Hunt chat | own `hunt_*` tables (lazy-created) | dock hidden/unavailable note; kill switch in admin |
| Login | awards `users` / Javelina `chat_users` + `members` roster | login error, public view still works |

Logging validation mirrors awards v4.8.0 (`fpwas_validate_qso` /
`fpwas_validate_dx_qso`): countable SPC = WAS row, country-only
= DX row, neither invalid; owner/FP numbers stored negative
(Javelina owner 0); band required, freq optional kHz
(1000–60000); RST `[1-5][1-9][1-9]`, Digital dB reports stored
as 599 (FT8/FT4/PSK/RTTY map to Digital); US/Canada country
dropped on a WAS row. `qsos` has no power column, so spot power
rides in the comment ("Pork Hunt 5W"). Javelina members log
exactly as in awards. Logged-out visitors get no log/spot
actions. CSRF on every POST.

Counting mirrors awards v4.8.0: standard awards count QSOs dated
on/after 2026-12-08 (`FPHUNT_COUNT_FROM` in config — keep in sync
with awards `FPWAS_COUNT_FROM`), yearly WAS is calendar-year with
no cutoff, DC counts as MD, US/Canada are not DX. Only callsign /
FP# / first name / state are ever displayed. CSRF on login/logout.
PHP 7.4 compatible.

## Install sketch (when approved)

1. Copy `flying-pigs-hunt/` contents to `public_html/hunt/`
   (beside `awards/`, `chat/`, `spot/`).
2. Only if the DB lives elsewhere, create `hunt/config.local.php`
   setting `FPHUNT_WAS_DB_PATH`. No install.php, no schema.
3. Visit `/hunt/`, log in with the awards/chat password, confirm
   badges against a known needed state. Admins: `admin.php`
   for hunt chat settings (linked from the top panel).

### Optional: /chase/ (Flying Pig Chase)

Same page, chase wording everywhere (title, splash, buttons,
chat dock — factory "Hunt HQ" shows as "Chase HQ"; an
admin-renamed room and user-created rooms keep their names).
One codebase: brand auto-detects from the URL path, so /hunt/
and /chase/ share the database, login, rooms and settings.
Footer cross-links the two. Install /chase/ any of these ways:

1. **Apache rewrite (works over plain FTP):** create
   `public_html/chase/`, upload `chase-htaccess.txt` into it
   renamed to `.htaccess`. /chase/ then serves the hunt/ files
   while the URL stays /chase/. One update updates both.
2. **Symlink** (SSH: `ln -s hunt chase` in public_html, or
   cPanel File Manager if it offers symlinks). Plain FTP
   cannot create symlinks.
3. **Copy** the folder to `public_html/chase/` — works, but
   every update must be applied to both copies (and each copy
   has its own config.local.php).

Force a brand regardless of URL in config.local.php:
`define('FPHUNT_BRAND','chase');` (or `'hunt'`; default
`'auto'`).


## Tests

`php tests/run-tests.php` — the full suite (incl. hunt/chase brand detection, wording swap, room-name rules): the original 23
(counting, merge, badges, sort, degradation) plus hunt logging
(insert correctness, negative FP#, Digital/dB, DX row, US-country
drop, validation rejects, exact-dupe block, same-day confirm,
badge/progress recompute, recent list, owner-checked undo,
Javelina, logged-out, no-qsos read-only), manual entry (roster
lookup incl. SK exclusion, non-member log), and spot-'em
(command format, telnet-injection stripping, disabled/test-mode
messaging, heard affirmation, own-call/logged-out blocks, mock
cluster send + W8PIG login + DX command, relay-log mirror,
spot-only creates no QSO, actor + same-station rate limits,
spotted badge; DX Summit + Spothole transports via mock HTTP —
payload shape, upstream-credential rules, missing-key/
401/422/500 handling, test-mode GET-only, settings
inheritance, secrets never logged), PSK Reporter rows (badge, heard-by/best-SNR,
digital merge, needed-state badge, FT8 prefill mapping), mode
classification, and hunt chat rooms (Hunt HQ seeding, Sty
isolation, send/history/incremental, room create/duplicate/
rate-limit/cooldown, message+presence isolation, close
permissions incl. roster-admin, settings defaults/bounds/
persistence/rename/kill switch, 7-day archive + prune with
backdated fixtures, housekeeping throttle, read-only DB
degradation). Node: `node tests/filter-test.js` (mode chips)
and `node tests/morse-test.js` (Listen encoding/timing/
gating).
Mock cluster only — no real node is ever contacted. API also smoke-tested end-to-end (login, CSRF
reject, lookup, log+spot with relay disabled, undo) against a
seeded demo DB.

## Open questions

- Name: "Pork Hunt" vs alternatives (Pig Hunt, Bacon Hunt, The
  Hunt)? URL `/hunt/` assumed.
- Should worked/no-need piggies be hideable (filter chip)?
- WAP panel: link only until WAP merges into awards (per Wayne).
- GitHub repo + deploy only after Wayne approves samples.

## Discord webhook relay

"Spot 'em" also posts to the FP Discord channel when the
Discord webhook relay is enabled on the spot page admin
(settings inherited via `spot_cluster_settings`; hunt admin
shows them read-only). Same message format as Sty self-spots,
mentions disabled, webhook URL write-only/never logged,
identical messages deduped for 60 seconds. Works even while
the cluster relay is off.
