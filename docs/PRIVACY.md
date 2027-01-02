# Privacy

TimeGuardian stores working time data of employees. This document lists what is stored, why, and for how long. It is a
technical description, not legal advice; employers remain responsible for their own data protection documentation.

## Data catalog

| Table | Content | Purpose |
|---|---|---|
| `tg_entry` | user ID, day, start, end, break minutes, optional project and note, source | working time record (ArbZG § 16 (2)) |
| `tg_stamp` | user ID, instant, action (in, out, pause, resume), device ID, source, keyed hash of the IP address | audit trail of punches, rate limiting |
| `tg_device` | user ID, SHA-256 hash of the device token, label, creation, last use, expiry, revoked flag | QR login of phones; the token itself is never stored |
| `tg_pair` | user ID, SHA-256 hash of the pairing token, expiry, used flag | one-time pairing |
| `tg_absence` | user ID, kind (vacation, sick, flex, trip), period, status, decider, note | absence management. "Sick" is health related data: restrict the manager group accordingly |
| `tg_correction` | user ID, entry, proposed values, reason, status, decider | correction workflow |
| `tg_audit` | actor, user ID, instant, kind, old and new values | append-only change log |
| `tg_user_conf` | user ID, weekly target, working days, mode, language, warning state | personal settings |
| `tg_violation` | user ID, day, rule, level, value | materialized rule hits for fast display |

IP addresses are never stored in clear text: only an HMAC with the instance secret is kept, which allows comparing but not reading them.
Tokens are never stored or logged in clear text.

## Who sees what

* Employees see only their own data.
* Managers (members of the configured manager group) see the data of team members.
* Nextcloud administrators see nothing through the app unless they are also managers. (They can of course read the database.)
* The optional webhook sends events (user ID, display name, action, rule hits) to the URL the admin configures.
* The optional Talk, Deck and calendar integrations place names, days and rule hits into those apps, where their own permissions apply.

**Coverage radar (managers only).** It derives from the bookings of the last 12 weeks how regularly each person is at work at a given
weekday and time. That is an evaluation of behaviour: check with your works council (§ 87 (1) no. 6 BetrVG) and tell your staff.
Nothing is stored; the result is computed when the page is opened.

**Elastic week.** Each person only sees their own week. The wishes stay in the browser and are not stored or sent; only the chosen
frame (earliest start, latest end, daily maximum) is remembered in the browser's local storage.

**Life clock.** Each person only sees their own bookings. The promises ("done by 17:00 on Tuesdays", their names and travel
time) are stored in the browser's local storage only. They are never sent to the server and nobody else can read them.

**Headroom.** Each person sees their own page. What they drag there stays in the browser; only the chosen averaging period is kept
in the browser's local storage. Managers get one line per team member they may already see (hours left today, average, reasons),
grouped by need and sorted by name, computed when the page is opened and never stored. It serves the protection of employees, but it
is still an evaluation: agree on it with your works council (§ 87 (1) no. 6 BetrVG).

**Day detective.** When a person opens the page, the app reads their own actions from the Nextcloud activity stream of the last
31 days (time, file or event name) and their own calendar appointments, to suggest times for days they forgot to book. Only that
person gets the data; there is no way for managers or administrators to ask for it through the app. Nothing is copied or stored.
Only what the person then books or requests, with a note naming the source, becomes visible to managers like any other booking.
Tell employees about this and involve the works council where one exists.

## Legal basis

Typically the employment relationship and the statutory duty to record working time beyond 8 hours per day and to keep the records for
two years (§ 16 (2) ArbZG; § 26 BDSG in Germany, Art. 6 (1) (b) and (c) GDPR). Check the works agreement or other local requirements.

## Retention and deletion

* The daily job deletes entries, stamps, absences, violations, corrections and audit rows older than the retention period (default 730 days, configurable 30 to 3650).
* Deleting a Nextcloud user deletes all of their time data immediately.
* Disabling a user keeps the data (statutory retention) but revokes all device tokens.

## Data subject rights

* Access and portability (Art. 15, 20): every user can download a JSON export of everything stored about them (`/apps/timeguardian/api/export.json`) and CSV files per month.
* Rectification: through correction requests, every change is logged.
* Erasure: see above; for earlier deletion delete the user or lower the retention period.
