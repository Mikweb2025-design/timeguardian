# TimeGuardian HTTP API

Base path: `/apps/timeguardian` (with `index.php/` in front when the server has no pretty URLs; always build URLs
with Nextcloud's `generateUrl('/apps/timeguardian/...')`). All API responses are JSON (`Content-Type: application/json`)
unless stated otherwise.

## Conventions

| Topic | Rule |
|---|---|
| Field names | camelCase |
| Instants | ISO 8601 UTC with `Z`, e.g. `2026-11-17T07:02:00Z` |
| Days | `YYYY-MM-DD`, in the configured time zone (default `Europe/Berlin`) |
| Minutes of day | `startHM` / `endHM` are local `HH:MM` strings (convenience, already time-zone correct) |
| Durations | integers in minutes, suffix `Min` |
| Errors | HTTP status + `{"error": "<code>", "message": "<localized text>"}` |
| Languages | `de`, `en`, `it`; text fields (`text`, `message`, `name` of holidays) are localized for the caller |
| CSRF | Session endpoints need the normal Nextcloud header `requesttoken: <OC.requestToken>`. `POST /api/punch` and `GET /api/status` also accept a device token (see below); with a session they check the CSRF token themselves |

Roles: **user** (logged in, member of the team group, or any user when the team group is empty), **manager**
(member of the configured manager group, "Chef"), **admin** (Nextcloud admin). Admin is not manager.
A user never sees another user's data; a manager sees team members only.

### Error codes

| code | HTTP | meaning |
|---|---|---|
| `unauthorized` | 401 | no session and no valid device token |
| `forbidden` | 403 | role/ownership check failed |
| `not_in_team` | 403 | user is not in the team group |
| `not_found` | 404 | unknown id (also used when the caller may not see it) |
| `validation` | 400 | input invalid, field list in `fields` (array of codes, see below) |
| `invalid_code` | 400 | QR code expired, forged or malformed |
| `code_required` | 400 | punching in needs a scanned code |
| `invalid_transition` | 409 | action not allowed in current state (`state` is included) |
| `too_fast` | 429 | less than 2 minutes after the last punch |
| `rate_limited` | 429 | device rate limit (30 punches/hour) or IP rate limit |
| `locked` | 409 | entry older than 7 days: file a correction instead |
| `overlap` | 409 | overlaps another entry |
| `already_decided` | 409 | absence/correction already approved or rejected |
| `token_invalid` / `token_expired` / `token_used` | 400/410 | pairing token problems |
| `csrf` | 412 | session punch without valid CSRF token |
| `disabled` | 409 | feature switched off by the admin |
| `remote_disabled` | 403 | punch without kiosk code, but remote punching is off globally or for this person |
| `project_required` | 400 | "require a project" is on and active projects exist; the list is returned in `projects` |
| `month_locked` | 409 | the change touches an approved month (`ym`); only a correction request can change it |
| `month_not_ended` | 409 | a month can be confirmed/approved only after it has ended |
| `month_open_entry` | 409 | the month still has a running entry |

Validation field codes (`fields`): `day`, `day_future`, `day_old`, `start`, `end`, `order`, `future`, `pause`,
`pause_long`, `project`, `kind`, `date`, `range`, `long`, `reason`, `entryId`, `mode`, `lang`, `weeklyMin`, `daysMask`.

## Object shapes

### Entry
```json
{
  "id": 41, "uid": "anna", "day": "2026-11-17",
  "start": "2026-11-17T07:02:00Z", "end": "2026-11-17T15:31:00Z",
  "startHM": "08:02", "endHM": "16:31",
  "pauseMin": 30, "netMin": 479, "running": false,
  "project": "Support", "note": null, "source": "scan",
  "createdAt": "2026-11-17T07:02:11Z", "updatedAt": "2026-11-17T15:31:04Z",
  "editable": true
}
```
`end`/`endHM` are `null` for an open entry (`running: true`); `netMin` then counts up to now.
`source`: `scan | manual | correction | seed`. `editable`: own entry, day not older than 7 days.

### Violation
```json
{ "uid": "anna", "day": "2026-11-12", "rule": "DAY10", "level": "verstoss",
  "value": 640, "text": "Mehr als 10 Stunden gearbeitet (10,7 h) · § 3 ArbZG" }
```
Rules: `DAY10 DAY8 BREAK30 BREAK45 REST11 SUN WEEK48 ABSENT`; `level`: `verstoss` (violation) or `hinweis` (hint).
`value` is minutes (net minutes, break minutes for BREAK*, rest minutes for REST11).

### Day (inside week / month / person)
```json
{ "day": "2026-11-17", "dow": 1, "isToday": true, "holiday": null,
  "absence": null, "sollMin": 480, "netMin": 479, "pauseMin": 30, "creditMin": 0, "deltaMin": -1,
  "firstHM": "08:02", "lastHM": "16:31", "entries": [ /* Entry */ ], "violations": [ /* Violation */ ] }
```
`dow`: Monday = 0. `holiday`: `{"key":"newyear","name":"Neujahr"}` or null. `absence`: `{"id":3,"kind":"vacation"}` (approved only) or null.
On finished flex days with a target `absence.takenMin` (since 0.14) = minutes that really came off the account.
`creditMin` = minutes credited by approved vacation/sick/business trip (flex time is not credited).

### State
```json
{ "state": "working", "since": "2026-11-17T07:02:00Z", "openEntryId": 41, "pauseSince": null, "now": "2026-11-17T09:30:12Z" }
```
`state`: `none | working | pause | done`. `since` is the start of the current working stretch (state `working`) or the start of the
open entry (state `pause`). `pauseSince` is set in state `pause` and is the instant the break began. `now` is the server clock; clients
use it to correct their own clock for live durations (`GET /api/status` carries it at top level as well).

## Pages (HTML)

| Route | Auth | Notes |
|---|---|---|
| `GET /` | session | template `main` (layout `user`) |
| `GET /kiosk` | manager, kiosk group member or admin | template `kiosk` (layout `user`); others are redirected to `/` |
| `GET /go` | public | start page of the installed app (`start_url` of the manifest). A paired phone shows its status and the QR scanner, an unpaired one the pairing steps (add to Home Screen, open the app, scan the pairing QR or enter the code). Needs no Nextcloud login. Delivered as a standalone HTML document (own `<head>` with the app manifest, `apple-touch-icon` and title; no Nextcloud layout, no core JavaScript) with its own CSP and `camera=(self)` |
| `GET /s/{code}` | public | standalone page (same document type as `/go`), parameter `code` (string, raw from URL) |
| `GET /pair/{token}` | public | standalone page (same document type as `/go`), parameter `token` (string, raw from URL) |
| `GET /manifest` | public | PWA manifest JSON (`application/manifest+json`): `id`, localized `name`/`short_name` (de Zeit-Wächter, en TimeGuardian, it Guardiano ore, chosen by `Accept-Language`), `start_url` = `<base>go`, `scope` = `<base>`, `display: standalone`, icons 192, 512, maskable 512 and SVG, `theme_color`. The pages replace Nextcloud's own `<link rel="manifest">` with this one (`js/tg-boot.js`) |
| `GET /sw.js` | public | contents of `js/tg-sw.js`, header `Service-Worker-Allowed` set to the app base path |

## Own data

### `GET /api/me`
```json
{
  "uid": "anna", "name": "Anna Weber",
  "isChef": false, "isKiosk": false, "isAdmin": false,
  "lang": "de", "timezone": "Europe/Berlin", "today": "2026-11-17",
  "conf": { "weeklyMin": 2400, "daysMask": 31, "mode": "simple", "lang": "de", "canSetTarget": false },
  "state": { "state": "working", "since": "2026-11-17T07:02:00Z", "openEntryId": 41, "pauseSince": null },
  "todaySummary": { "day": "2026-11-17", "netMin": 212, "pauseMin": 0, "sollMin": 480, "entries": [ /* Entry */ ] },
  "week": { /* see GET /api/week */ },
  "account": { "balanceMin": 95, "asOf": "2026-11-16", "todaySollMin": 480, "todayNetMin": 212 },
  "deviceCount": 1,
  "projects": ["Support", "Interna"],
  "features": { "calendar": true, "deck": false, "talk": false, "webhook": false, "liveWarnings": true },
  "pendingDecisions": { "absences": 0, "corrections": 0 }
}
```
`pendingDecisions` is only non-zero for managers.

### `GET /api/setup`
Roles for everybody in the team, the setup checklist for managers only (`checklist` is `null` for others).
```json
{
  "roles": { "isChef": true, "isAdmin": false, "chefs": ["Anna Weber"], "chefGroup": "tg-chef", "teamGroup": "tg-team", "kioskGroup": "",
             "memberCount": 4, "members": ["..."], "chefGroupExists": true, "teamGroupExists": true },
  "checklist": {
    "steps": [
      { "id": "roles",   "kind": "auto", "done": true,  "params": { "chefs": 1, "members": 4 } },
      { "id": "region",  "kind": "auto", "done": false, "params": {} },
      { "id": "kiosk",   "kind": "auto", "done": false, "params": { "seenAt": null } },
      { "id": "phone",   "kind": "auto", "done": false, "params": { "devices": 0 } },
      { "id": "install", "kind": "hint", "done": null,  "params": {} },
      { "id": "punch",   "kind": "auto", "done": false, "params": { "punches": 0 } }
    ],
    "required": 5, "doneCount": 1, "complete": false
  }
}
```
`memberCount`, `members`, `chefGroupExists` and `teamGroupExists` are only present for managers. `region` is done when
the federal state and the default weekly hours were stored once (not just defaults). `kiosk` is done once a kiosk page
polled `GET /api/kiosk/code`. `install` can only be judged by the browser, so the server reports `done: null`.

### `GET /api/config` / `PUT /api/config` (manager)
The configuration page for managers (who are not necessarily Nextcloud admins). `GET` returns
```json
{ "config": { /* same object as GET /api/admin/config */ }, "locked": ["chefGroup", "teamGroup", "kioskGroup"],
  "canEditGroups": false, "roles": { /* as in GET /api/setup */ },
  "thresholds": { "warnDayMin": 570, "warnBreakMin": 345, "forgottenMin": 720, "limitDayMin": 600 } }
```
`PUT` takes any subset of the keys of `config` (see `POST /api/admin/config`) and returns the same shape as `GET`.
Managers may write everything except the keys in `locked`; sending one of those answers `403 forbidden` with the keys
in `fields`, unless the caller is also a Nextcloud admin. Employees get `403 forbidden` for both methods.

### `GET /api/settings` / `PUT /api/settings`
`PUT {"mode":"simple|pause","lang":"de|en|it"}` (both optional) -> `conf` object as above. The weekly target is
set by managers via `PUT /api/team/person/{uid}/target`.

### `GET /api/entries?from=YYYY-MM-DD&to=YYYY-MM-DD`
Own entries, at most 366 days. -> `{"entries":[Entry,...]}` sorted by start.

### `POST /api/entries`
Manual booking. Body (start/end are local `HH:MM` together with `day`, or ISO instants for overnight work):
```json
{ "day": "2026-11-16", "start": "08:00", "end": "16:30", "pauseMin": 30, "project": "Support", "note": "x" }
```
Days up to 31 days back, not in the future, no overlap. -> `201 {"entry": Entry, "newViolations": [Violation], "violations": [Violation]}`
(`violations` = all of that day). Error `validation` with `fields`.

### `PUT /api/entries/{id}`
Same fields, all optional. Own entries only, day not older than 7 days (else `locked`). -> `{"entry","newViolations","violations"}`.

### `DELETE /api/entries/{id}`
Own entry, not older than 7 days. -> `{"deleted": true}`. Every change is written to the audit log.

### `GET /api/week?date=YYYY-MM-DD`
Default today. ISO week Monday to Sunday containing `date`.
```json
{
  "from": "2026-11-16", "to": "2026-11-22", "kw": 47, "year": 2026,
  "targetMin": 2400, "limitMin": 2880,
  "sollMin": 1920, "netMin": 1240, "creditMin": 0, "deltaMin": -680,
  "days": [ /* 7 x Day */ ], "violations": [ /* Violation, the whole week */ ]
}
```

### `GET /api/month?ym=YYYY-MM`
Since 0.3 also `"surcharges": {"night25": 90, "night40": 0, "sunday": 0, "holiday125": 0, "holiday150": 0}` (minutes, § 3b EStG).

Same structure with `ym`, `from`, `to`, `days` (one per calendar day), totals `sollMin netMin creditMin deltaMin`, `violations`,
and `byProject`: `[{"project":"Support","netMin":900}]`.

### `GET /api/account`
```json
{ "balanceMin": 95, "asOf": "2026-11-16", "since": "2026-02-02", "carry": null,
  "history": [ { "ym": "2026-10", "sollMin": 10080, "istMin": 10200, "creditMin": 480, "deltaMin": 600, "balanceMin": 90 } ],
  "split": { "enabled": false, "accountPct": 25, "accountBalanceMin": 95, "payoutTotalMin": 0 } }
```
`balanceMin` = cumulative (net + credits - target) up to and including yesterday. `history` = last 12 months, oldest first,
`balanceMin` is the running balance at the end of that month. Target: weekly minutes divided over the working days mask;
public holidays of the configured federal state have target 0; vacation, sick leave and business trips credit the target
for the day, flex time does not.

`carry` (since 0.11) = overtime a manager carried into a year, e.g. `{"year": 2027, "day": "2027-01-01", "minutes": 750}`, or
`null`. The balance starts again from `minutes` on that day; the history entry of the month where it applies has `carryMin`.
With the split on, it belongs to the time-off account and the payout total starts at 0.

With the overtime split enabled (`overtimeSplit`, `overtimeAccountPct` in the configuration), every month with a positive
`deltaMin` is split: `round(deltaMin * accountPct / 100)` goes to the time-off account, the rest is payout. A month with a
negative `deltaMin` reduces the time-off account in full; payout is never negative. In that case each history entry also
carries `accountMin`, `payoutMin`, `accountBalanceMin` and `payoutTotalMin`, and `split.enabled` is `true` with
`balanceMin = accountBalanceMin + payoutTotalMin`. With the split off, `accountBalanceMin = balanceMin` and `payoutTotalMin = 0`.

### `GET /api/forecast?horizon=month|year&dailyDeltaMin=0` (since 0.5)
Time account forecast: where the balance ends if the remaining working days are worked as planned, plus a what-if
(`dailyDeltaMin`, -240..240 minutes per worked day, e.g. -30 = leave half an hour earlier every day).
```json
{ "horizon": "month", "from": "2026-12-21", "to": "2026-12-31", "startBalanceMin": 95, "dailyDeltaMin": 0,
  "endBalanceMin": 95, "changeMin": 0, "workDays": 6, "targetMin": 2880, "creditMin": 960, "zeroDeltaPerDayMin": -16,
  "points": [ { "day": "2026-12-21", "balanceMin": 95 } ],
  "scenarios": [ { "dailyDeltaMin": -60, "endBalanceMin": -265 } ] }
```
Starts today (the account ends yesterday). Holidays of the configured state and the working-day mask are respected;
approved vacation, sick leave and business trips credit the day's target, an approved flex day does not.
`zeroDeltaPerDayMin` = minutes per worked day that would bring the balance to zero (`null` without working days).
`scenarios` = end balance for -60, -30, 0, +30, +60. Deterministic, computed on request, nothing is stored or sent.

### `GET /api/assistant` (since 0.3)
Smart Fix: suggestions for the caller's own bookings, computed from the last 8 weeks.
```json
{
  "suggestions": [
    { "id": "forgot_out:2026-11-25:41", "kind": "forgot_out", "day": "2026-11-25", "entryId": 41, "level": "bad",
      "mode": "correction", "fix": { "end": "16:30", "pauseMin": 30 }, "facts": { "startHM": "07:45", "runningMin": 1455, "netMin": 495, "usual": true } }
  ],
  "typical": { "startHM": "08:00", "endHM": "16:30" }, "asOf": "...Z"
}
```
`kind`: `forgot_out` (open entry on an earlier day or running for 12 h; end = usual end of that weekday, max. 10 h net, break
per § 4), `missing_break` (`fix.pauseMin` = new break of the longest entry), `double_scan` (entry shorter than 3 minutes),
`missing_day` (working day without bookings, absence or holiday; `fix` = usual start, end, break). `mode` says how the
client applies it: `edit` (`PUT /api/entries/{id}`), `correction` (`POST /api/corrections`), `delete`
(`DELETE /api/entries/{id}`), `add` (`POST /api/entries`). Nothing is changed by this endpoint.

### `GET /api/violations?from=&to=`
-> `{"violations":[Violation,...]}` newest first (max 366 days).

## Punching

### Authentication of the two punch endpoints
Either the Nextcloud session (+ CSRF `requesttoken`) or the header `X-TG-Device: <deviceToken>`.
A device token gives access to nothing else.

### `POST /api/punch`
```json
{ "code": "29123456.8f3c...", "action": "in|out|pause|resume", "project": "Support", "note": "optional" }
```
* `code` is the raw code from the scanned URL `/s/<code>`. It is **required** for `in` and when no `action` is given.
* `action` is optional. Without it the next step is derived: `none/done -> in`; `working -> out` (mode `simple`) or `pause` (mode `pause`); `pause -> resume`.
* `out` is also allowed while on a break. A break of up to 90 minutes is booked as taken and the entry ends now. A longer break is assumed forgotten: the entry ends where the break began and the break is not booked (the net time stays right; the end can be corrected afterwards). `resume` books the whole break as `pauseMin`.
* In mode `simple` a second block on the same day is allowed; the gap becomes the break (gaps of 15 minutes or more count as break).
* Server time is used; clients cannot send a time.

Response:
```json
{
  "ok": true, "action": "in", "name": "Anna Weber", "mode": "simple",
  "state": { "state": "working", "since": "2026-11-17T07:02:00Z", "openEntryId": 41, "pauseSince": null },
  "entry": { /* Entry */ },
  "netMinToday": 0, "weekNetMin": 1240,
  "newViolations": []
}
```
Errors: `invalid_code`, `code_required`, `invalid_transition` (409, with `state`), `too_fast`, `rate_limited`, `unauthorized`, `csrf`,
`remote_disabled`, `project_required`, `validation` (`project`, `location`).

Since 0.2:
* **Projects**: `project` is the code of an active project (`GET /api/projects`); a name is accepted too. Without managed
  projects any free text is allowed as before. With "require a project" on, `in` without a project answers `project_required`.
* **Project switch** `{"action":"switch","project":"P-100"}` while working: the running entry ends now and a new one starts
  with the other project, without a break (same block, same location). The 2-minute gap applies.
* **Remote punch** (no kiosk): `{"action":"in","remote":true,"location":"home|customer|trip","project":"…","note":"…"}` without
  `code`. Allowed only when the global switch `remotePunch` and the person's `remoteOk` are on; authentication stays the
  session or the device token. The entry gets `source: "remote"` and `location`; all ArbZG checks apply. Limit: 12 remote
  punches per person and hour on top of the device and IP limits.

### `GET /api/status`
```json
{ "name": "Anna Weber", "mode": "simple", "state": "working", "since": "2026-11-17T07:02:00Z",
  "pauseSince": null, "netMinToday": 212, "weekNetMin": 1240, "targetMin": 2400, "limitMin": 2880,
  "project": "P-100", "location": null, "projects": [{ "id": 3, "code": "P-100", "name": "Neubau", "active": true }],
  "requireProject": false, "remote": { "allowed": true, "locations": ["home", "customer", "trip"] },
  "feierabend": { "status": "live", "state": "working", "netMin": 212, "pauseMin": 0, "targetMin": 480, "nowMin": 662,
    "breakNeededNowMin": 0, "breakNeededContractMin": 30, "earliestMin": 662, "contractMin": 972,
    "progressPct": 44, "warnings": ["break_soon"] } }
```

`feierabend` is the clock-out calculator (`Domain/Feierabend`): minutes of the local day for the earliest lawful clock-out
(`earliestMin`, null when already over the 10 h limit) and for reaching the daily target (`contractMin`), the break still needed
(§ 4 ArbZG) and warning keys (`break_due`, `break_soon`, `break_too_short`, `day10_near`, `day10_over`, `target_reached`,
`target_over_limit`). `status` is `nodata` (nothing today), `live` or `final`.

## Pairing

### `POST /api/pair` (session)
-> `201 {"token": "<64 hex>", "code": "ABCD-EFGH", "url": "https://host/apps/timeguardian/pair/<token>", "qrText": "<same as url>", "expires": "2026-11-17T07:07:00Z", "expiresInSec": 300}`.
Token and `code` are single use (redeeming either one burns both) and live 5 minutes. Only hashes are stored (SHA-256 of the token, a
keyed HMAC of the code). The short `code` has 8 characters from `ABCDEFGHJKLMNPQRSTUVWXYZ23456789` (no `0 O 1 I`), shown as `ABCD-EFGH`.
It exists because an iPhone home-screen app has its own storage: a QR scanned with the camera always opens Safari, so the person
types the code (or scans the QR with the scanner inside the app).

### `POST /api/pair/redeem` (public, rate limited)
`{"token": "<64 hex>", "label": "iPhone"}` **or** `{"code": "ABCD-EFGH", "label": "iPhone"}` (case, spaces and the dash are ignored) -> `{"deviceToken": "<64 hex>", "name": "Anna Weber", "expiresAt": "2027-05-16T07:03:00Z"}`.
Store `deviceToken` in `localStorage` and send it as `X-TG-Device`. The token is valid 180 days and renews on use.
Errors: `token_invalid` (400), `token_expired` (410), `token_used` (410), `rate_limited` (429).
The `code` path is rate limited strictly: every wrong, expired or already used code counts as a failure for the caller's IP address;
after 10 failures within an hour further code attempts answer `rate_limited` until the oldest failure is an hour old. The long token path is not affected.

### `GET /api/devices` (session)
`{"devices":[{"id":5,"label":"iPhone","createdAt":"...Z","lastUsed":"...Z","expiresAt":"...Z","revoked":false}]}`

### `DELETE /api/devices/{id}` (session, own devices) -> `{"revoked": true}`

## Absences

### `GET /api/absences?scope=mine|pending|team&from=&to=`
`mine` (default): own. `pending`: managers, requests waiting for a decision. `team`: managers, all team absences in the range.
```json
{ "absences": [ { "id": 3, "uid": "anna", "name": "Anna Weber", "kind": "vacation", "fromDay": "2026-12-21",
  "toDay": "2026-12-31", "days": 7, "minutes": null, "flexMin": null, "status": "pending", "decidedBy": null, "decidedAt": null, "note": null,
  "createdAt": "...Z" } ] }
```
`kind`: `vacation | sick | flex | trip`; `status`: `pending | approved | rejected`; `days` = working days in the range (mask, no holidays).
Flex time (since 0.12): `minutes` = only these minutes of one day (null = whole days), `flexMin` = what it takes from the time account,
0 when the range has no working day.

### `GET /api/absences/flex?from=&to=` (since 0.12) -> `{"flexMin": 450, "netMin": null}`
Target minutes a flex request over this range would leave open (own account). `netMin` (since 0.14): booked minutes when the range is
one finished day, else null.

### `POST /api/absences`
`{"kind":"vacation","fromDay":"2026-12-21","toDay":"2026-12-31","note":"optional"}` -> `201 {"absence": {...}}`. Managers are notified.
With `"kind":"flex"` optionally `"minutes":180` for a few hours of one day (at most the target of that day). Flex time on days without a
target is refused (`400`, field `free`). Hours are not deducted a second time: the day is booked as worked and simply ends short.
`overlap` (409) when there is already an absence. Exception (since 0.14): `sick` may lie within a vacation, flex time or trip; approving it
takes the sick days out of them (shortened, split in two or removed). `scope=pending` lists them in `replaces`.
Range: from at most 90 days back, to at most 365 days ahead, at most 60 days.

### `DELETE /api/absences/{id}` own, pending or approved (removes the calendar entry) -> `{"deleted": true}`

### `POST /api/absences/{id}/decide` (manager)
`{"decision":"approve|reject","note":"optional"}` -> `{"absence": {...}}`. The requester is notified; on approval a calendar
entry is created (if enabled). A manager cannot decide their own request unless the admin allows self approval.

## Corrections

### `GET /api/corrections?scope=mine|pending&status=`
```json
{ "corrections": [ { "id": 2, "uid": "anna", "name": "Anna Weber", "entryId": 41, "day": "2026-11-02",
  "current": { "start": "...Z", "end": "...Z", "startHM": "08:02", "endHM": "16:31", "pauseMin": 30 },
  "proposed": { "start": "...Z", "end": "...Z", "startHM": "08:00", "endHM": "16:30", "pauseMin": 45 },
  "reason": "Forgot to clock out", "status": "pending", "decidedBy": null, "decidedAt": null, "createdAt": "...Z" } ] }
```

### `POST /api/corrections`
`{"entryId":41,"start":"08:00","end":"16:30","pauseMin":45,"reason":"..."}` (`start`/`end` local `HH:MM` on the entry's day, or ISO;
all optional but at least one; `reason` 3-500 characters) -> `201 {"correction": {...}}`.

### `POST /api/corrections/{id}/decide` (manager)
`{"decision":"approve|reject","note":"optional"}` -> `{"correction": {...}, "entry": Entry|null}`. Approval rewrites the entry
(source `correction`) and re-checks the rules; the old and new values land in the audit log.

## Manager

### `GET /api/team/overview?week=YYYY-MM-DD`
```json
{
  "week": { "from": "2026-11-16", "to": "2026-11-22", "kw": 47, "year": 2026 },
  "people": [ { "uid": "anna", "name": "Anna Weber", "state": "working", "since": "...Z", "netMin": 1240, "sollMin": 1920,
      "balanceMin": 95, "days": [ { "day": "2026-11-16", "netMin": 480 } ], "violations": { "verstoss": 0, "hinweis": 1 } } ],
  "presentNow": ["anna"],
  "violations": [ /* Violation + "name" */ ],
  "topOvertime": [ { "uid": "ben", "name": "Ben Keller", "balanceMin": 1260 } ],
  "pending": { "absences": 1, "corrections": 0 }
}
```
`days` always has 7 items (Monday to Sunday).

### `GET /api/team/person/{uid}?from=&to=`
`{"user":{"uid","name","state":State},"entries":[Entry],"days":[Day],"violations":[Violation],"account":{...as /api/account}}` (max 366 days). Team members only.

### `PUT /api/team/person/{uid}/target` (manager)
`{"weeklyMin":1200,"daysMask":7}` -> `{"conf": {...}}`. `daysMask`: bit 0 = Monday ... bit 6 = Sunday (Mon-Fri = 31).

### `GET /api/team/export.csv?ym=YYYY-MM&format=detail|payroll|projects|datev`
CSV download (UTF-8 with BOM, RFC 4180, formula injection protected). Managers only.

`format=datev` (since 0.3): wage type rows for the payroll import, semicolon separated, decimal comma:
`Personalnummer;Name;Lohnart;Bezeichnung;Stunden;Tage;Abrechnungsmonat`. One row per person and wage type with a value:
worked hours, overtime (positive month delta), night 25 % (20-6), night 40 % (0-4, work began before midnight), Sunday,
holiday 125 %, holiday 150 % (24.12. from 14:00, 25./26.12., 1.5.), vacation days, sick days. Wage type numbers come
from `wageTypes` in `/api/config`, the personnel number from `payrollNo` of the person (else the user id).

`format=payroll` (since 0.10): `uid,name,month,target_min,net_min,credit_min,delta_min,vacation_days,sick_days,flex_days,trip_days,holidays,balance_end_min,account_share_min,payout_share_min,account_end_min,payout_end_min`.
The four added columns at the end show the month's split (`account_share_min`, `payout_share_min`) and the running totals
(`account_end_min`, `payout_end_min`); with the split off, `payout_share_min` and `payout_end_min` are 0.

### `GET /api/presence` (manager; kiosk account when `kioskBoard` is on)
Live presence board.
```json
{
  "counts": { "in": 4, "pause": 1, "remote": 2, "absent": 1, "done": 3, "out": 2 },
  "total": 13, "onSite": 5, "rollCall": 5, "detailed": true, "asOf": "2026-11-26T09:12:00Z",
  "people": [ { "key": "3f9a1c0b7d2e", "name": "Anna Weber", "initials": "AW", "status": "in", "since": "...Z", "onSite": true,
      "uid": "anna", "location": null, "absence": null } ]
}
```
`status`: `in` (working on site), `pause`, `remote` (clocked in without the kiosk), `absent` (approved absence today),
`done` (clocked out today), `out`. `onSite` people form the emergency roll call. A kiosk account gets neither `uid`,
`location` nor the absence reason (`absent` only), and `rollCall` is `null`; a kiosk account without the switch gets 403.

### `GET /api/audit?uid=&from=&to=`
`{"audit":[{"id":9,"at":"...Z","actor":"boss","uid":"anna","kind":"entry.update","entity":"entry","entityId":41,"before":{...},"after":{...}}]}`
Managers (team members) or the user themself. Append-only.

### `PUT /api/team/person/{uid}/target` keys since 0.2
Besides `weeklyMin` and `daysMask`: `remoteOk` (bool), `vacDays` (int 0–60 or `null` = company default converted to the
working days), `entryDay` / `exitDay` (`YYYY-MM-DD` or `null`, pro-rata vacation), `state` (federal state for holidays or
`null` = company). Every change is written to the audit log (`conf.update`).

### `GET /api/coverage?page=&min=&from=&to=&assume=` (since 0.7, managers only)
Coverage radar: who will probably be working in 28 days starting today + `page` x 28 (`page` 0..2). Read only, nothing is stored.
`min` people wanted (1..20, default 1), `from`/`to` opening time in minutes (multiples of 30, default 540/1020), `assume` comma
separated ids of open absence requests to treat as approved (an id that is not an open request of somebody you see gives 404).
```json
{ "today": "2026-12-23", "page": 0, "pages": 3, "need": { "min": 2, "fromMin": 540, "toMin": 1020 },
  "days": [ { "date": "2026-12-23", "open": true, "holiday": null, "e": [0, "... 48 half hours"], "r": [null, 100, 0], "away": 1 } ],
  "gaps": [ { "date": "2026-12-28", "fromMin": 960, "toMin": 1020, "risk": 72 } ], "neededSlots": 304, "safeSlots": 270, "gapSlots": 12,
  "requests": [ { "id": 7, "name": "Ben Keller", "kind": "vacation", "from": "2027-01-04", "to": "2027-01-08", "addedMin": 330,
                  "spans": [ { "date": "2027-01-04", "fromMin": 540, "toMin": 600 } ], "counted": true, "canDecide": true, "partial": false, "assumed": false } ],
  "counted": ["Anna Weber"], "thin": [ { "name": "New Person", "days": 3 } ], "minDays": 10, "truncated": false,
  "history": { "from": "2026-09-30", "to": "2026-12-22" } }
```
`e` = expected number of people per half hour, `r` = chance in percent of fewer than `min` people (only inside the opening time on
company working days), a gap starts at 50 %. A person is counted from 10 booked days in the last 84 days.

### `GET /api/coverage/slot?date=&slot=&assume=` (since 0.7, managers only)
The evidence for one half hour (`slot` 0..47): per person `hits` of `of` past same weekdays, the dates behind it (`past`) and why
somebody is `away`.

### `GET /api/bridge?year=&style=&gap=&prefer=&avoid=&skip=&flex=` (since 0.6)
Bridge-day planner: the best breaks for the caller's remaining vacation days. Always the own plan. Read only, nothing is stored;
a break becomes a request through `POST /api/absences`.

`year`: this or next year (default: next year from November on). `style`: `short` (breaks up to one week), `mixed` (default),
`long` (from one week off). `gap`: minimum number of days between two breaks, 0..60 (default 7). `prefer`, `avoid`: months, e.g.
`6,7`. `skip`: days not to be used, e.g. `2027-05-07`. `flex=1`: add the whole flex days the time account covers today.
```json
{ "year": 2027, "years": [2026, 2027], "today": "2026-12-22", "state": "BE", "daysMask": 31, "options": { "style": "mixed", "gap": 7 },
  "vacation": { "left": 34, "entitlement": 30, "carry": 4, "risk": 4, "expires": "2027-03-31", "approved": 0, "pending": 0, "preview": true },
  "flex": { "days": 1, "balanceMin": 520, "dayMin": 480 }, "days": "hoo...", "holidays": [ { "day": "2027-05-06", "name": "Ascension Day" } ],
  "blocks": [ { "from": "2027-05-06", "to": "2027-05-09", "daysOff": 4, "cost": 1, "vac": ["2027-05-07"], "holidays": [], "requestFrom": null,
                "team": { "of": 5, "peak": 2, "names": ["Ben Keller"], "tight": true } } ],
  "plans": [ { "days": 1, "used": 1, "vacUsed": 1, "flexUsed": 0, "daysOff": 4, "unplaced": 0, "expiring": 3, "blocks": [ { "id": 0, "flex": 0 } ] } ],
  "teamVisible": true }
```
`plans[n]` is the plan for `n` vacation days (0 up to what is left, at most 60), `blocks[].id` points into `blocks`, `flex` = how many
of the last days of that break are flex time. `risk` = carried-over days that expire on `expires` when unused, `expiring` = how many of
them this plan does not use. `preview`: the carry-over is computed from the running year and may still change. `requestFrom`: the
break is more than 365 days ahead and can be requested from that day on. `days`: one letter per day of the year (`w` working day,
`o` free weekday, `h` public holiday, `x` not employed, own absences `v` vacation, `p` requested, `f` flex, `s` sick, `t` trip).
`team` is only filled for managers (colleagues away on the vacation days, approved or requested, without the reason); for everybody
else it is always `null` and `teamVisible` is `false`.

### `GET /api/elastic?week=` (since 0.8)
The caller's own week for the elastic week planner. There is no user parameter. Read only, nothing is stored. `week`: 0 (this
week) to 8 (default: 0, or 1 on a free weekend day). All times are minutes after local midnight.
```json
{ "week": 0, "maxWeek": 8, "monday": "2026-12-28", "today": "2026-12-29", "nowMin": 600, "balanceMin": 260, "historyDays": 41,
  "prevEndMin": null, "window": { "earliest": 420, "latest": 1140 },
  "days": [ { "day": "2026-12-28", "kind": "work", "label": null, "requested": null, "soll": 480, "state": "done", "net": 490,
              "start": 480, "end": 1000, "pause": 30, "missing": false, "usualStart": 480, "usualPause": 30, "usualSource": "weekday" } ] }
```
`kind`: `work`, `off`, `holiday`, `absence` (approved vacation, sick, trip), `flex` (approved flex day). `state`: `done`,
`running`, `open`. `missing`: a past working day without a complete booking. The redistribution itself is computed in the browser.

### `GET /api/headroom` (since 0.15)
The caller's own working time as the base of the headroom page. There is no user parameter. Read only, nothing is stored. All
minutes of a day count from its local midnight as elapsed time, so a day on which the clocks change has `len` 1380 or 1500.
```json
{ "today": "2027-01-04", "anchor": "2027-01-04", "nowMin": 840, "first": "2026-02-02", "historyDays": 58,
  "nights": 0, "window": "24w", "pastFrom": "2026-06-28",
  "past": [[480, 480, "w", 1]],
  "recent": [{ "day": "2027-01-03", "kind": "sunday", "label": null, "soll": 0, "missing": false, "start": null, "end": null, "net": 0, "pause": 0, "len": 1440, "dst": null }],
  "days": [{ "day": "2027-01-04", "kind": "work", "label": null, "soll": 480, "allow": 480, "requested": null, "state": "running", "onPause": false,
    "net": 315, "pause": 45, "start": 480, "end": null, "blockStart": 765, "worked": true, "usualStart": 480, "usualPause": 45, "len": 1440, "dst": null }] }
```
* `anchor` is yesterday while a night shift that began yesterday is still running, otherwise today. `days` runs from `anchor` to today + 14.
* `past`: one entry per day from `pastFrom` to the day before `anchor`: net minutes, minutes the average of § 3 ArbZG allows on that day,
  a code (`w` working day Monday to Saturday, `s` Sunday, `h` public holiday, `a` absence, `m` booking missing or open, `x` before the first booking) and 1 if the calendar day was touched by work.
* `window`: suggested period for the average, `4w` from 48 days with night work on (§ 6 (2) ArbZG), else `24w`. The page can also use six calendar months.
* `state`: `plan`, `running` or `done`. `net` and `pause` of a running day come from the clock-out calculator.

### `GET /api/headroom/team` (since 0.15, managers)
One line for every person the manager may see, at most 200 (`truncated`). The list is not a ranking and carries no order.
```json
{ "truncated": false, "people": [{ "uid": "anna", "name": "Anna", "level": "soon", "reasons": ["low"], "state": "running",
  "netMin": 315, "capMin": 600, "rule": "day10", "leftMin": 285, "avgMin": 470, "surplusMin": 540, "weekMin": 315, "missing": 0, "window": "24w" }] }
```
`level`: `now`, `soon`, `ok`, `none` (no bookings). `reasons`: `over`, `near`, `avg`, `rest`, `low`, `week`. `403 forbidden` for everyone else.

### `GET /api/lifeclock` (since 0.9)
The caller's own bookings of the last 366 days for the life clock. There is no user parameter. Read only. Only completed days
before today; days with a booking that was never closed are left out and counted in `open`. Blocks are wall clock minutes after
local midnight of the day (more than 1440 for night shifts).
```json
{ "today": "2026-12-29", "from": "2025-12-28", "open": 0, "days": [ { "day": "2026-12-28", "blocks": [[480, 750], [780, 1020]] } ] }
```
The comparison with your own times is computed in the browser.

### `GET /api/traces` (since 0.13)
Day detective: the caller's own traces of the last 31 days before today, next to what is booked. There is no user parameter.
Read only, nothing is stored. Traces are the entries of the Nextcloud activity stream that the caller caused and received
(entries written by TimeGuardian's own calendar events are left out). Minutes are wall clock minutes after local midnight.
```json
{ "today": "2026-12-30", "sources": { "activity": true, "truncated": false }, "days": [ {
  "day": "2026-12-22", "kind": "work", "tracked": true, "entries": [], "events": [[600, 660, "Meeting"]],
  "traces": [[492, "file", "offer.odt", 1234, 1]] } ] }
```
`kind`: `work`, `off`, `holiday`, `absence`. A trace is `[minute, "file"|"share"|"calendar"|"other", label, fileId|null, count]`.
The reconstruction is computed in the browser; booking it uses the normal entry and correction endpoints.

### `PUT /api/team/person/{uid}/vacation` (manager)
`{"year": 2026, "carry": 3}` sets the carried-over days of a year by hand (`null` = computed again). Returns
`{"vacation": Vacation}`; logged as `vacation.carry`.

### `PUT /api/team/person/{uid}/overtime` (manager)
`{"year": 2027, "minutes": 750}` sets the overtime carried into a year (negative = time owed, at most 2000 h, `null` = not set,
the balance runs on). It counts from 1 January of that year. Returns `{"overtimeCarry": [{"year", "minutes"}], "account": {...as
/api/account}}`; logged as `overtime.carry`. `GET /api/team/person/{uid}` returns `overtimeCarry` too.

### `GET /api/team/projects?ym=YYYY-MM` (manager)
`{"ym", "rows": [{"project", "projectName", "uid", "name", "netMin"}], "totals": [{"project", "projectName", "netMin"}], "projects": [...]}`

### `GET /api/team/timesheets?ym=YYYY-MM` (manager)
`{"ym", "people": [{"uid", "name", "canDecide", "signoff": Signoff}]}`

### `GET /api/team/timesheets.zip?ym=YYYY-MM` (manager)
ZIP with one PDF timesheet per visible team member (`timesheet-YYYY-MM-<uid>.pdf`).

## Projects

### `GET /api/projects?all=0|1`
Active projects for everybody in the team (`all=1`: also inactive ones, managers only):
`{"projects": [{"id", "code", "name", "active"}], "requireProject": false}`

### `POST /api/projects` (manager)
`{"code": "P-100", "name": "Neubau", "active": true}` -> `201 {"project": …}`. Codes are unique (`code_taken`).

### `PUT /api/projects/{id}` (manager)
`{"name": "…", "active": false}`; the code cannot change because entries refer to it. Inactive projects stay in reports.

## Vacation account

### `GET /api/vacation?year=YYYY&uid=`
Own account (managers: also `uid` of a team member). `Vacation`:
```json
{ "year": 2026, "entitlement": 28, "carry": 2, "carryUsed": 0, "carryExpired": 2, "carryExpires": "2026-03-31", "carryAtRisk": 0,
  "taken": 10, "planned": 8, "approved": 18, "pending": 3, "remaining": 10, "remainingAfterPending": 7,
  "fullYear": 28, "months": 12, "basis": "default|person", "carryManual": false, "defaultDays": 30, "defaultFullYear": 28, "workdays": 4, "expiry": "03-31",
  "daysMask": 31, "state": "BE", "holidays": ["2026-01-01", "…"], "entryDay": null, "exitDay": null, "uid": "anna" }
```
Days are working days of the person (weekends and public holidays of their federal state do not count). The entitlement is
pro rata for part-time (`daysMask`) and for joining/leaving during the year (`basis: default`: company default × `workdays` / 5; `basis: person` uses the personal value unchanged, then pro rata for joining/leaving). `defaultFullYear` is the scaled company default before the pro-rata factor, `workdays` the number of working days in the week; carried-over days expire on `expiry`
(`MM-DD`, admin setting `vacationExpiry`, default `03-31`). `POST /api/absences` with `kind: "vacation"` returns
`vacationWarning: {"exceeds": true, "days", "left", "year"}` when the request exceeds the balance (it is still created).

## Monthly timesheet

### `GET /api/timesheet?ym=YYYY-MM&uid=`
`{"uid", "name", "ym", "rows": [...], "summary": {...}, "findings": [...], "vacation": Vacation, "signoff": Signoff, "projects": [...],
"canConfirm", "canApprove", "canReopen"}`. `Signoff`: `{"state": "open|confirmed|approved", "locked", "ended", "confirmedBy", "confirmedAt",
"approvedBy", "approvedAt", "reopenedBy", "reopenedAt", "reopenReason"}`.

### `GET /api/timesheet.pdf?ym=YYYY-MM&uid=`
PDF (A4): daily rows with start, end, break, net, target, difference, absences/holidays, project and remote marks; totals,
time account at month end, vacation account, hours per project, ArbZG findings, signature lines for employee and manager.

### `GET /timesheet?ym=YYYY-MM&uid=` (page)
The same sheet as a printable HTML page (own strict CSP, no scripts).

### `POST /api/timesheet/confirm`
`{"ym": "2026-10"}` – the employee confirms their own month (after it ended, no running entry). Logged as `month.confirm`.

### `POST /api/timesheet/approve` (manager)
`{"uid": "anna", "ym": "2026-10"}` – approves and locks the month (`month.approve`). Entries, absences and own edits that
touch a locked month answer `month_locked`; an approved correction request reopens the month (`month.reopen`).

### `POST /api/timesheet/reopen` (manager)
`{"uid": "anna", "ym": "2026-10", "reason": "optional"}` – back to `open` (`month.reopen`).

## Export (own data)
* `GET /api/export.csv?ym=YYYY-MM&format=detail|payroll` -> CSV download
* `GET /api/export.json` -> JSON download with every record stored about the caller (GDPR art. 15/20)

## Kiosk

### `GET /api/kiosk/code` (manager, kiosk group member or admin)
```json
{ "url": "https://host/apps/timeguardian/s/29123456.8f3c...", "qrText": "https://host/apps/timeguardian/s/29123456.8f3c...",
  "window": 29123456, "expiresInSec": 37, "windowSec": 60 }
```
The code changes every 60 seconds; the server accepts the current and the previous window. Poll every 20 s.

## Admin

### `GET /api/admin/config` (Nextcloud admin) / `POST /api/admin/config`
```json
{
  "chefGroup": "tg-chef", "teamGroup": "tg-team", "kioskGroup": "",
  "state": "BE", "timezone": "Europe/Berlin",
  "defaultWeeklyMin": 2400, "defaultDaysMask": 31, "retentionDays": 730,
  "projects": ["Support", "Interna"],
  "selfApproval": false, "liveWarnings": true,
  "overtimeSplit": false, "overtimeAccountPct": 25,
  "integrations": { "notifications": true, "calendar": false, "absenceCalendar": true, "deck": false, "talk": false },
  "deckStackId": null, "talkRoomToken": "",
  "webhookUrl": "", "hasWebhookSecret": false
}
```
`POST` accepts any subset of these keys plus `webhookSecret` (write only; empty string clears it). The secret is never returned.
Unknown keys are ignored; invalid values answer `validation`. `overtimeAccountPct` is a whole number from 0 to 100: the share
of monthly overtime credited to the time-off account, the rest is payout (default 25, i.e. 25/75); `overtimeSplit` turns the
automatic split on or off (default off).
