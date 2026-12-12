# Pork Hunt — Flying Pigs hunting page (prototype)

A mashup dashboard for the Flying Pigs International QRP Club:
awards + chat + spotting on one page, built around one question —
**who's on the air right now, and who do *you* still need?**

Header/footer link back to the club home page (`FPHUNT_HOME_URL`,
default https://fpqrp.org/). Compact header with the club logo
(`assets/flying-pigs-logo.svg`, also the favicon; larger on the
splash) — real estate belongs to the hunt list.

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
3. **💬 Sty messenger dock** — a fixed chat dock (bottom-right
   on desktop, bottom sheet on mobile) that stays on screen
   wherever you scroll, collapsible to a bar with an unread
   badge; open/closed state persists in localStorage. Plain
   text only — **no Morse** audio/readout/stars. It reads and
   writes the *same* shared `messages`/`presence` tables as
   `/chat/`, so hunt messages appear in the Morse chat (keyed
   there for those who want it — there is no Morse flag column;
   a typed message is stored as plain body text, 500-byte cap,
   exactly as the chat app stores it) and vice versa.
   Incremental polling (~5 s open, ~20 s closed for the unread
   badge), auto-scroll only when already at the bottom,
   presence names/count in the header, link to the full Morse
   chat. Logged-out visitors can read; sending needs login.
   A logged-in hunt viewer counts as present in the Sty via
   the presence heartbeat — without stealing the seat if
   another live session (e.g. chat on their phone) holds it.
   A slim "In the Sty now" presence panel remains in page flow.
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
   spotter **W8PIG** (club branding on every spot), ships
   **disabled + test mode**, one relay per member per 10 min
   plus a same-station repeat guard, comment sanitised against
   telnet injection, failures non-fatal with a clear message
   ("cluster relay is off — spot not sent"). Config constants
   mirror the spot page and auto-read `../spot/config.local.php`
   when present, so the two pages can't drift apart silently;
   `hunt/config.local.php` overrides. Relay attempts are logged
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
localStorage, About button reopens). Hunt list + chat refresh by
polling `api.php` every 30 s. Phone-first, real tables, club look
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

Page views are read-only. First hunt log/spot lazily creates
two small hunt tables in the shared DB: `hunt_logs` (which
`qsos` rows came from Pork Hunt — recent list, undo, badge)
and `hunt_spots` (spot-'em relay log / rate limit). Shares
`was.sqlite` and the
`FPSESSION` login with awards/chat/spot (installs as
`fpqrp.org/hunt/` beside them).

| Panel | Needs | If absent |
|---|---|---|
| Hunt list | spot page `spots` + `external_spots` | note says install `/spot/`; whichever table exists still shows |
| Badges/progress | awards `qsos` (+ `qrz_cache` for DX country) | public list, "no awards log yet" |
| Hunt logging | awards `qsos` (write) | read-only message, no log buttons work |
| Spot 'em relay | spot page cluster config (node, W8PIG) | ships disabled/test; button explains state |
| Chat | chat `presence` + `messages` | "Chat tables not found yet" |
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
   badges against a known needed state.

## Tests

`php tests/run-tests.php` — 93 tests: the original 23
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
spotted badge), PSK Reporter rows (badge, heard-by/best-SNR,
digital merge, needed-state badge, FT8 prefill mapping), mode
classification, and the messenger dock backend (history +
incremental fetch, bot/Javelina badges, chat-identical send
row, logged-out/empty/500-byte rules, presence heartbeat with
live-seat protection, absent-table degradation). Mode-chip
classification also under node: `node tests/filter-test.js`.
Mock cluster only — no real node is ever contacted. API also smoke-tested end-to-end (login, CSRF
reject, lookup, log+spot with relay disabled, undo) against a
seeded demo DB.

## Open questions

- Name: "Pork Hunt" vs alternatives (Pig Hunt, Bacon Hunt, The
  Hunt)? URL `/hunt/` assumed.
- Should worked/no-need piggies be hideable (filter chip)?
- WAP panel: link only until WAP merges into awards (per Wayne).
- GitHub repo + deploy only after Wayne approves samples.
