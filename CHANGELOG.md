# Changelog

## [0.15.0] - 2027-01-02

* **Headroom (everyone).** How much you may still work, before it becomes a problem. The new page "Headroom" answers it from your own bookings: the latest clock-out today, the earliest start tomorrow (11 h of rest, § 5 ArbZG), the next break, and whether your average can still carry long days.
* **The corridor.** Your hours fly between a floor and a ceiling that is computed for each of the next 14 days from the past. Drag a day up, type a time or use the arrow keys, and the floor and ceiling of the following days move at once, with the rule behind it. Nothing you try is saved or sent.
* **The average of § 3 ArbZG** over 24 weeks or six calendar months (four weeks for night work, § 6 (2)): which weeks push it up, and the day on which each of them leaves the period. Vacation, illness and public holidays balance nothing and cost nothing; days without a complete booking are left out and named.
* **Substitute days of rest** (§ 11 (3) ArbZG): which Sundays and public holidays with work still need a free working day, and by when.
* **Team line for managers:** who needs relief now, who is getting tight, each with the reason. Grouped by need, sorted by name, not a ranking. Same permissions as the team overview.
* Night shifts over midnight, nights on which the clocks change and a project switch after midnight are counted exactly. A calculation aid, not legal advice: collective agreements may differ.
* New endpoints `GET /api/headroom` (own data only) and `GET /api/headroom/team` (managers), both read only. No database change. German, English, Italian.

## [0.14.0] - 2026-12-30

* **Krank im Urlaub.** Kranktage lassen sich jetzt eintragen, obwohl für die Zeit schon Urlaub (oder Gleitzeit, Dienstreise) besteht. Mit der Genehmigung nimmt die App sie aus dem Urlaub heraus, teilt ihn wenn nötig in zwei Teile und schreibt die Urlaubstage wieder gut. Der Chef sieht vorher, welcher Zeitraum gekürzt wird; Kalender und Änderungsprotokoll ziehen mit.
* Andere Überschneidungen von Abwesenheiten werden verständlich erklärt, statt von einer „Buchung“ zu sprechen.
* **Gleitzeit zeigt ihre Wirkung.** Woche, Monat, Zeitkonto und Arbeitszeitnachweis nennen jetzt, wie viele Stunden durch Gleitzeit wirklich abgebaut wurden. Wer trotz Gleitzeit sein volles Soll gebucht hat, sieht 0:00 und den Grund dafür. Das Formular sagt es bei vergangenen Tagen schon vor dem Senden. Die Berechnung des Saldos ist unverändert.
* Behoben: Im Tooltip der Diagramme stand der Wochentag doppelt („Mo Mo., 14.12.“).
* API: `takenMin` an Gleittagen, `flexMin` in `history` und in der Zusammenfassung des Nachweises, `netMin` bei `GET /api/absences/flex`, `replaces` bei offenen Anträgen. Keine Datenbankänderung. Deutsch, Englisch, Italienisch.

## [0.13.0] - 2026-12-30

* **Day detective (everyone).** Forgot to clock in or out? The new page "Day detective" reconstructs the day from your own traces in Nextcloud (activity: files, shares, calendar, plus your appointments) and draws it on a timeline: booked time, the reconstructed time, and every trace under it. Drag the ends, untick what was not work, and take it over with one click into the usual booking, edit or correction dialog.
* The last 31 days at a glance, open cases marked: a missing booking, a forgotten clock-out, activity after you had clocked out. The break follows § 4 ArbZG or the quiet time around noon; a longer silence after clocking out counts as a break; more than 10 hours is flagged.
* Nothing is guessed: fewer than three traces or less than an hour give no suggestion. An earlier booking that is still open is pointed out first, because it overlaps everything after it.
* Only for you: traces are read on request, never stored, and managers have no access. New endpoint `GET /api/traces` (own data only, read only). Needs the Nextcloud app "Activity" for file traces. No database change. German, English, Italian.

## [0.12.0] - 2026-12-30

* **Gleitzeit in Stunden.** Bei *Abwesenheiten → Gleitzeit* gibt es jetzt „Nur Stunden“, z. B. `3` oder `2:30`, wenn jemand früher gehen möchte. Der Chef sieht und genehmigt die Stunden. Gestempelt wird, was wirklich gearbeitet wurde; die fehlenden Stunden gehen dadurch vom Zeitkonto ab, nicht doppelt. Die Person gilt an dem Tag weiter als anwesend.
* **Gleitzeit an freien Tagen wird erklärt.** Wer Gleitzeit für einen Tag beantragt, der laut Person kein Arbeitstag oder ein Feiertag ist (Soll 0), bekommt jetzt einen klaren Hinweis statt eines Antrags ohne Wirkung. Schon genehmigte Tage dieser Art tragen in Woche und Monat den Vermerk „kein Arbeitstag, kein Abzug“.
* Das Formular zeigt vor dem Senden, wie viel vom Zeitkonto abgeht; die Listen zeigen bei Gleitzeit Stunden statt Tagen.
* Stundenzettel, Kalendereintrag, Benachrichtigung, Prognose, elastische Woche und Brückentage-Planer berücksichtigen die Stunden. In der Lohn-CSV zählt `flex_days` nur ganze Tage.
* Eine neue, leere Datenbankspalte, neuer Endpunkt `GET /api/absences/flex`. Deutsch, Englisch, Italienisch.

## [0.11.0] - 2026-12-29

* **Überstunden-Übertrag je Person.** Chefs tragen unter *Team → Person* ein, wie viele Überstunden jemand ins laufende oder nächste Jahr mitnimmt (`12:30`, `12,5` oder `-4:15` für Minusstunden). Der Wert ist der Startsaldo des Zeitkontos am 1. Januar und ersetzt alles, was vorher gezählt wurde. So lässt sich die App zum Jahreswechsel mit den vorhandenen Überstunden einführen. Ohne Eintrag läuft der Saldo wie bisher automatisch weiter.
* Der Übertrag lässt sich schon im alten Jahr eintragen und wirkt erst ab dem 1. Januar. Er zählt in Zeitkonto, Prognose, Team-Übersicht, Stundenzettel und Lohn-CSV; ältere Monate behalten ihren Saldo. Bei aktiver Überstunden-Aufteilung geht er ganz aufs Ausgleichskonto, die Auszahlungssumme beginnt neu.
* Die Seite „Zeitkonto“ zeigt den Übertrag oben und im Monat, in dem er gilt. Jede Änderung steht im Änderungsprotokoll.
* Neuer Endpunkt `PUT /api/team/person/{uid}/overtime`; `GET /api/account` liefert zusätzlich `carry`. Eine neue, leere Datenbankspalte. Deutsch, Englisch, Italienisch.

## [0.10.0] - 2026-12-29

* **Überstunden-Aufteilung (opt-in).** Überstunden werden ab jetzt automatisch aufgeteilt: jeder Monat mit Plus wird nach dem eingestellten Anteil geteilt, z. B. 25 % Ausgleichskonto und 75 % Auszahlung. Minusstunden mindern das Ausgleichskonto, ausgezahlt wird nie etwas Negatives. Der Anteil ist frei wählbar von 0 bis 100 % und steht standardmäßig auf 25 %; die Aufteilung ist aus (der ganze Saldo bleibt im Zeitkonto) und wird in der Konfiguration aktiviert.
* **Zeitkonto:** Bei aktiver Aufteilung zeigt die Seite „Zeitkonto“ zwei neue Kennzahlen (Ausgleichskonto-Saldo, Auszahlung gesamt) und die Monatsübersicht zwei zusätzliche Spalten je Monat (Aufteilung Konto / Auszahlung). `GET /api/account` liefert dafür ein Feld `split` (`enabled`, `accountPct`, `accountBalanceMin`, `payoutTotalMin`); die Monatsreihen enthalten zusätzlich `accountMin`, `payoutMin`, `accountBalanceMin`, `payoutTotalMin`. Die Gleichung bleibt wahr: Saldo = Konto + Auszahlung.
* **Lohn-CSV:** vier neue Spalten am Ende der Zeile (`account_share_min`, `payout_share_min`, `account_end_min`, `payout_end_min`): die Aufteilung des Monats und die fortlaufenden Summen; bei aus ist die Auszahlung 0.
* **Konfiguration:** neue Schlüssel `overtimeSplit` (aus/ein) und `overtimeAccountPct` (ganze Zahl 0–100, Standard 25), per `GET/POST /api/admin/config` und im Konfigurationsdialog sichtbar, mit Live-Vorschau („Aktuell: 25 % Ausgleichskonto · 75 % Auszahlung“).
* Deutsch, Englisch, Italienisch.

## [0.9.1] - 2026-12-29

* **Urlaubskonto: anteiliger Standard wird sichtbar erklärt.** Bei Teilzeit wird der Firmenstandard (z. B. 24 Tage bei 5-Tage-Woche) auf die Arbeitstage umgerechnet (24 × 4/5 = 19 Tage); ein eigener Wert je Person gilt unverändert. Urlaubskonto, Personendialog und Stundenzettel (PDF/Druck) zeigen diese Berechnung jetzt direkt an („Standard 24 Tage × 4/5 Arbeitstage“), der Platzhalter im Personendialog zeigt den bereits umgerechneten Wert, und die Hinweise in Konfiguration und Personendialog erklären die Umrechnung. Hinweis in der Konfiguration ergänzt.
* **Personendialog:** Der Knopf für den Resturlaub heißt jetzt „Übertrag speichern“ (DE/EN/IT), damit er nicht mit dem Speichern der Personendaten verwechselt wird.
* API `GET /api/vacation` und Stundenzettel liefern zusätzlich `defaultFullYear` und `workdays`; der Stundenzettel zeigt die Zeile „Berechnung“ bei umgerechnetem Standard.

## [0.9.0] - 2026-12-26

* **Life clock (everyone).** New page "Life clock": every completed working day is a ring on a 24-hour dial, the newest outside. Say what matters to you ("done by 17:00 on Tuesdays, 20 min travel", "no work before 8:30") and the dial shows how often your time stayed yours; work that reached into it lights up.
* Traceable: point at a ring (or use the arrow keys) to see the day, and open it in the week view. The missed days are listed with the minutes.
* Useful: if starting earlier would have helped, it says at what time and on how many of the days, with the same hours at work. It also says whether your finishing time has slipped later (last 4 weeks against the 8 before). Too little data is called too little.
* Only for you: the promises stay in the browser and are never sent. New endpoint `GET /api/lifeclock` (own bookings only, read only). No database change. German, English, Italian.

## [0.8.0] - 2026-12-23

* **Elastic week (everyone).** New page "Elastic week": drag the end of a day to where you need it and the other working days of the week stretch to make up for it, live. Titles say it plainly ("Thursday you can leave at 14:00"). Free afternoons and late starts are one tap, a whole day off too.
* The law stays in: breaks per § 4 ArbZG (at least your usual one), never more than 10 h a day, 11 h rest, your own frame (earliest start, latest end, daily maximum). What does not fit is shown, not hidden. Holidays, vacation, what is already booked and today's running shift are taken into account.
* If your time account has overtime, take all or half of the difference from it instead of making it up. Copy the plan as text. Nothing is booked, saved or sent to managers.
* Your usual start and break are the median of your own bookings of the last 12 weeks. New endpoint `GET /api/elastic` (own week only, read only). No database change. German, English, Italian.

## [0.7.0] - 2026-12-23

* **Coverage radar (managers).** New page "Coverage radar": a map of the next 4 weeks (up to 12) showing how many people will probably be working in every half hour, and where the gaps are. The next gap is named with day, time and chance. You set how many people are needed and from when to when.
* **What if I approve this?** Every open absence request says whether approving it opens new gaps, and when. Preview it on the map, then approve it from there.
* Evidence, not a black box: click any half hour to see, per person, on which earlier same weekdays it was booked, and who is absent. The chance of being understaffed is computed exactly (checked against all outcomes in the tests). People with fewer than 10 booked days in 12 weeks are listed, not guessed.
* New endpoints `GET /api/coverage` and `GET /api/coverage/slot` (managers only, read only). No database change. German, English, Italian.

## [0.6.0] - 2026-12-22

* **Bridge-day planner.** New page "Bridge days": it finds the best use of your remaining vacation days and shows the rate for every break ("4 days -> 10 days off"). It knows the public holidays of your state, your own working days (part-timers get other bridges), your carry-over with its expiry date and everything you already planned or requested. Drag the number of days and the year ring re-flows live.
* Wishes: many short or few long breaks, months to prefer or to keep free, a minimum time between breaks, optionally whole flex days from the time account. Days that would expire are planned first; if some cannot be used in time, the page says so.
* The plan is computed exactly (dynamic programming, checked against brute force in the tests), for this year and the next one. In November and December the page opens with next year.
* One click turns a break into a normal absence request, after a confirmation and with the usual approval.
* Managers see for every break who of their team is already away. Everybody else gets no data about colleagues, not even a number.
* New endpoint `GET /api/bridge` (own plan, read only). No database change.

## [0.5.0] - 2026-12-20

* **Time account forecast.** The account page shows where your balance will be at the end of the month or the year if you work the remaining days as planned: public holidays of your state, your working-day mask and approved vacation, sick leave and business trips are included. Try "what if I leave 30 minutes earlier every day" with one tap (-60 / -30 / as planned / +30 / +60 minutes), see how many minutes per day would bring you to zero, and follow the balance on a weekly chart. New endpoint `GET /api/forecast`. Computed on request, nothing is stored or sent anywhere. German, English, Italian.

## [0.4.0] - 2026-12-20

* **Clock-out calculator on the phone.** The `/go` page now shows the earliest lawful clock-out (§ 3 and § 4 ArbZG: break needed after 6 h and 9 h, 10 h limit) and the time the daily target is reached, with a live countdown, a progress bar and plain warnings (break missing, 10 h limit near). Breaks already taken count; a running break counts from its start. The numbers come from the same constants as the rules and live warnings. `GET /api/status` gained a `feierabend` object.

## [0.3.1] - 2026-12-20

* New headline picture for the Nextcloud App Store ("Scan in. Stay legal.") and a new screenshot order. No code changes.

## [0.3.0] - 2026-12-01

* **Presence board and emergency roll call.** Live view of who is in, on a break, working remotely, absent or gone, with the time since the last punch. The roll call lists the people physically on site right now (one tap, printable). Managers see names and details; a kiosk account only sees names and a neutral "absent".
* **Surcharges and payroll export.** Night, Sunday and holiday hours according to § 3b EStG (25 %, 40 %, 50 %, 125 %, 150 %), computed per entry with the break taken off proportionally. A DATEV-style payroll export (personnel number, wage type, hours, days, month) with configurable wage types.
* **Smart Fix.** TimeGuardian finds the usual mistakes in your own bookings and proposes the concrete repair: a forgotten clock-out (usual end time of that weekday, capped at 10 h net with the break § 4 requires), a missing break, a double scan shorter than three minutes, a working day without any booking. Every fix goes through the normal audited correction or entry API.
* API documentation for the presences, surcharges, payroll export and Smart Fix endpoints; translations de/en/it.

## [0.2.1] - 2026-11-29

The 0.2.0 features are now usable in the interface (0.2.0 shipped them in the API only):
* Today and the phone start page: choose the project when clocking in (mandatory if configured), switch project during the day, clock in without the kiosk (home office, customer, business trip) with project and note; current project and location are shown.
* Month: timesheet card with PDF download, print view, confirm month, sign-off history.
* Absences: vacation account (entitlement, carry-over and expiry, taken, planned, requested, remaining) with a year switch; warning when a request exceeds the balance.
* Team: month closing for every person (approve, reopen with reason, PDF), ZIP of all timesheets, hours per project with CSV; person dialog with remote punching, vacation days, joining/leaving date, federal state and manual carry-over.
* Configuration: projects / cost centres (add, rename, deactivate), "require a project", main switch for clocking in without the kiosk, vacation days and carry-over expiry.
* The service worker is allowed by the page's content security policy (no console error any more).
* API documentation for all new endpoints; translations de/en/it.

## [0.2.0] - 2026-11-29

Monthly PDF timesheet with employee confirmation and chef approval (audit log, reopen on correction request).
Annual vacation entitlement: pro-rata, part-time, carry-over (default expiry 31.3), balance per employee/team/PDF/export.
Remote punching (home office/client/travel + note), enabled per person by chef + global switch (default off).
Projects/cost centres: chef-managed list, optional, selection at punch-in, mid-day change, report by project.

## [0.1.5] - 2026-11-19

Break and working duration are shown clearly and correctly; forgotten breaks are caught.

* Fix: on the stamp page (`/go`, `/s/{code}`) the break counter and "break since" used the start of the entry instead of the start of the
  break, so a short break looked hours long. They now use `pauseSince`
* Status line on the stamp page and on the Nextcloud page "Today": "On break since 06:14 · 5 h 47 min" and "Working since 06:14 · 4 h 12 min"
  (current block only), updated every second; the ring is labelled "Break duration". Times are shown in the timezone from the API,
  durations use the server clock (`now` in `/api/status`, `/api/me`, `/api/punch`) when it is delivered
* A break longer than 90 minutes, or more than 12 hours of work in one stretch, shows a yellow notice with "Resume now" / "Clock out now"
  and a link to the corrections page in Nextcloud
* Fix: "End" while on a break failed with `invalid_transition`. `out` is now allowed from a break: up to 90 minutes the break is booked
  and the entry ends now; a longer break is treated as forgotten and the entry ends where the break began (net time and rest-time
  rules stay right)
* Service worker cache `tg-shell-v5`

## [0.1.4] - 2026-11-18

App Store metadata: screenshots, repository, bug tracker and documentation links, release archive as tar.gz. No functional change.

## [0.1.3] - 2026-11-18

iPhone: the installed home-screen app now opens the stamp app and can be paired inside the app.

* Cause of the broken iPhone install: `/go`, `/s/{code}` and `/pair/{token}` were rendered in Nextcloud's guest layout. Its
  `<head>` carries Nextcloud's own manifest (`start_url` "/" = Nextcloud login), Nextcloud's touch icon and the title "Nextcloud";
  our manifest was only swapped in by JavaScript afterwards, which iOS Safari ignores for "Add to Home Screen"
* The three public pages are now complete standalone HTML documents (`lib/Http/StandalonePageResponse.php`, `lib/Domain/StandalonePage.php`)
  with their own `<head>`: exactly one manifest link, 180x180 `apple-touch-icon`, localized title and
  `apple-mobile-web-app-*` tags, `viewport-fit=cover`, safe-area padding, no Nextcloud core JavaScript. Own CSP (own files only, no
  nonce duty) and `Feature-Policy`/`Permissions-Policy` with `camera=(self)` (Nextcloud sends `camera 'none'` otherwise). Main page
  and kiosk stay in the Nextcloud layout. The CSRF token for session punches is passed as `data-requesttoken`
* Pairing in the installed app (iOS home-screen apps have their own storage; a QR scanned with the camera always opens Safari):
  new short one-time code `ABCD-EFGH` (8 characters, no `0 O 1 I`, 5 minutes, only a keyed hash stored). `POST /api/pair` returns
  `code`, `POST /api/pair/redeem` accepts `{token}` or `{code}`. Strict rate limit on the code path: 10 wrong attempts per IP and
  hour. New migration (`code_hash`, table `tg_pairfail`)
* Devices page shows the code large next to the QR. `/go` shows the steps for an unpaired phone (add to Home Screen, open the app,
  scan the pairing QR or enter the code); the scanner inside `/go` redeems a pairing QR directly. `/pair/{token}` in an iPhone
  browser tells people with the installed app to continue there; pairing in the browser without installing still works
* Scanner on iOS: `playsinline`, `muted`, `autoplay`, fallback to any camera when the rear camera constraint fails, clear hint for a
  denied camera permission (Settings / Safari / Camera), jsQR fallback as before
* Cache version raised (`tg-shell-v4`); the service worker still never touches navigations

## [0.1.2] - 2026-11-18

Cache bump so browsers reload the fixed assets of 0.1.1.

## [0.1.1] - 2026-11-18

Fixes and orientation. The app is now installable as a PWA and explains itself.

* Fix: the service worker no longer intercepts page navigations and never shows an "Offline" page while online. It only
  touches `js`, `css` and `img` files of the app; cache version raised, old workers are replaced at once
* PWA: the pages replace Nextcloud's own `<link rel="manifest">` with the app manifest (`js/tg-boot.js`, runs first on all four
  pages and keeps exactly one manifest link in the head). The manifest has `id`, localized name, `start_url` `/go`, scope,
  standalone display, icons 192/512/maskable and theme colour
* New public start page `GET /go` for the installed app: status ("clocked in since ..."), big "Scan QR code" button, pause /
  resume / end by mode, instructions for pairing an unpaired phone, link to the full reports
* "Install as an app" card on the start page, devices page, `/go` and after pairing: install button for Chrome/Edge/Android,
  illustrated steps for iPhone/iPad Safari, hidden when the app already runs standalone. The scanner on `/go` also reads the pairing QR
* Start page: role tile ("You are: manager and employee"), live setup checklist for managers (`GET /api/setup`), "How it works" in three
  steps, call to pair a phone
* New page "Configuration" for managers (`GET/PUT /api/config`): every uncritical setting with a help text; the three group names stay
  with Nextcloud administrators but are visible. New page "Help" with FAQ and privacy summary
* Administration settings restructured: status block, sections with explanations, links to the app, kiosk and `/go`
* Consistent name per language: de Zeit-Wächter, en TimeGuardian, it Guardiano ore (info.xml, menu, page titles, manifest)
* Tooltips on every menu entry, explanatory empty states, friendlier errors

## [0.1.0] - 2026-11-17

First release.

* Punching by rotating kiosk QR code, QR login pairing of phones, device tokens
* ArbZG rules DAY10, DAY8, BREAK30, BREAK45, REST11, SUN, WEEK48, ABSENT with de/en/it texts
* Time account, public holidays of all 16 federal states, part-time targets
* Absence and correction workflows with notifications, calendar entries and an append-only audit log
* Live warnings, weekly manager report, retention job
* Team overview, CSV (detail and payroll) and JSON export
* Dashboard widget, admin and personal settings, PWA manifest and service worker
* Optional integrations: calendar, Deck, Talk, signed webhook
