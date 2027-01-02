/* TimeGuardian – reine Logik (ohne DOM), im Browser als window.TG.core, in Node per require(). */
(function (root, factory) {
  var api = factory();
  if (typeof module === 'object' && module.exports) { module.exports = api; }
  root.TG = root.TG || {};
  root.TG.core = api;
})(typeof self !== 'undefined' ? self : this, function () {
  'use strict';

  var DAY_MS = 86400000;

  function pad(n) { return (n < 10 ? '0' : '') + n; }

  /* ---------- Datum (Kalendertage als 'YYYY-MM-DD', rein UTC-rechnerisch) ---------- */
  function parseDay(s) {
    var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(s || ''));
    if (!m) { return null; }
    var t = Date.UTC(+m[1], +m[2] - 1, +m[3]);
    var d = new Date(t);
    if (d.getUTCMonth() !== +m[2] - 1) { return null; }
    return t;
  }
  function fmtDay(t) { var d = new Date(t); return d.getUTCFullYear() + '-' + pad(d.getUTCMonth() + 1) + '-' + pad(d.getUTCDate()); }
  function addDays(s, n) { return fmtDay(parseDay(s) + n * DAY_MS); }
  function dow(s) { return (new Date(parseDay(s)).getUTCDay() + 6) % 7; } // Montag = 0
  function monday(s) { return addDays(s, -dow(s)); }
  function localDay(d) { d = d || new Date(); return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }
  function isoWeek(s) {
    var t = parseDay(s), d = new Date(t);
    var wd = (d.getUTCDay() + 6) % 7;
    var thu = new Date(t + (3 - wd) * DAY_MS);
    var y = thu.getUTCFullYear();
    var jan1 = Date.UTC(y, 0, 1);
    return { year: y, week: Math.floor((thu.getTime() - jan1) / DAY_MS / 7) + 1 };
  }
  function ymOf(s) { return String(s).slice(0, 7); }
  function addMonths(ym, n) {
    var y = +ym.slice(0, 4), m = +ym.slice(5, 7) - 1 + n;
    y += Math.floor(m / 12); m = ((m % 12) + 12) % 12;
    return y + '-' + pad(m + 1);
  }
  function daysInMonth(ym) { return new Date(Date.UTC(+ym.slice(0, 4), +ym.slice(5, 7), 0)).getUTCDate(); }
  function monthDays(ym) {
    var n = daysInMonth(ym), out = [];
    for (var i = 1; i <= n; i++) { out.push(ym + '-' + pad(i)); }
    return out;
  }
  function rangeDays(from, to) {
    var out = [], a = parseDay(from), b = parseDay(to);
    if (a === null || b === null || b < a) { return out; }
    for (var t = a; t <= b && out.length < 800; t += DAY_MS) { out.push(fmtDay(t)); }
    return out;
  }

  /* ---------- Dauern ---------- */
  function toInt(v) { v = Math.round(Number(v)); return isFinite(v) ? v : 0; }
  // 450 -> "7 h 30 min"
  function fmtHM(min) {
    min = toInt(min);
    var sign = min < 0 ? '-' : '';
    min = Math.abs(min);
    return sign + Math.floor(min / 60) + ' h ' + pad(min % 60) + ' min';
  }
  // 450 -> "7:30"
  function fmtClockDur(min) {
    min = toInt(min);
    var sign = min < 0 ? '-' : '';
    min = Math.abs(min);
    return sign + Math.floor(min / 60) + ':' + pad(min % 60);
  }
  // 450 -> "7,5 h" (de/it) / "7.5 h" (en)
  function fmtH(min, lang) {
    var h = Math.round(Number(min) / 6) / 10;
    var t = h.toFixed(1);
    return (lang === 'en' ? t : t.replace('.', ',')) + ' h';
  }
  function fmtSigned(min, lang) {
    min = toInt(min);
    return (min > 0 ? '+' : min < 0 ? '−' : '') + fmtH(Math.abs(min), lang);
  }
  function fmtSignedHM(min) {
    min = toInt(min);
    return (min > 0 ? '+' : min < 0 ? '−' : '') + fmtClockDur(Math.abs(min)) + ' h';
  }
  // "HH:MM" -> Minuten (oder null)
  function parseClock(s) {
    var m = /^([01]?\d|2[0-3]):([0-5]\d)$/.exec(String(s == null ? '' : s).trim());
    return m ? +m[1] * 60 + +m[2] : null;
  }
  // Stundenzahl mit Vorzeichen -> Minuten: "12:30", "-3:15", "12,5", "+40" (oder null)
  function parseHours(s) {
    s = String(s == null ? '' : s).replace(/\s*h$/i, '').replace(/\s+/g, '').replace(/^[\u2212\u2013]/, '-');
    var m = /^([+-]?)(\d{1,4})(?::([0-5]\d)|[.,](\d{1,2}))?$/.exec(s);
    if (!m) { return null; }
    var min = +m[2] * 60 + (m[3] ? +m[3] : m[4] ? Math.round(+('0.' + m[4]) * 60) : 0);
    return m[1] === '-' && min ? -min : min;
  }
  function clockOf(min) { min = toInt(min); return pad(Math.floor(min / 60)) + ':' + pad(min % 60); }
  function isoToLocalClock(iso) {
    var d = new Date(iso);
    if (isNaN(d.getTime())) { return ''; }
    return pad(d.getHours()) + ':' + pad(d.getMinutes());
  }
  function isoToLocalDay(iso) { var d = new Date(iso); return isNaN(d.getTime()) ? '' : localDay(d); }
  function localToIso(day, clock) {
    var m = parseClock(clock), p = /^(\d{4})-(\d{2})-(\d{2})$/.exec(day || '');
    if (m === null || !p) { return null; }
    return new Date(+p[1], +p[2] - 1, +p[3], Math.floor(m / 60), m % 60, 0).toISOString();
  }

  /* ---------- Buchungen ---------- */
  function entryMinutes(e, nowMs) {
    if (!e || !e.start) { return 0; }
    var s = Date.parse(e.start);
    var en = e.end ? Date.parse(e.end) : (nowMs || Date.now());
    if (isNaN(s) || isNaN(en) || en < s) { return 0; }
    return Math.max(0, Math.round((en - s) / 60000) - toInt(e.pauseMin != null ? e.pauseMin : e.pause_min));
  }
  // Live-Netto: Basis (Server) + Zeit seit Abfrage, nur im Zustand working
  function liveNet(base, state, fetchedAtMs, nowMs) {
    base = toInt(base);
    if (state !== 'working') { return base; }
    var add = Math.floor(Math.max(0, (nowMs - fetchedAtMs)) / 60000);
    return base + add;
  }
  function sinceMinutes(sinceIso, nowMs) {
    var t = Date.parse(sinceIso);
    if (isNaN(t)) { return 0; }
    return Math.max(0, Math.floor((nowMs - t) / 60000));
  }
  /* Pause/Arbeitsblock: wie lange läuft der aktuelle Zustand, und ist er verdächtig lang? Schwellen wie serverseitig
   * (LiveWarnings::FORGOT_AT = 12 h, PunchMachine::LONG_PAUSE_MIN = 90 min). skewMs = Serveruhr minus Geräteuhr (0 wenn unbekannt). */
  var LONG_PAUSE_MIN = 90, LONG_WORK_MIN = 720;
  function stateInfo(st, nowMs, skewMs) {
    var out = { state: (st && st.state) || 'none', ref: null, min: null, sec: null, warn: null };
    if (!st) { return out; }
    var ref = st.state === 'pause' ? st.pauseSince : st.state === 'working' ? st.since : null, t = ref ? Date.parse(ref) : NaN;
    if (isNaN(t)) { return out; }
    var ms = Math.max(0, (nowMs + (skewMs || 0)) - t);
    out.ref = ref; out.sec = Math.floor(ms / 1000); out.min = Math.floor(ms / 60000);
    if (st.state === 'pause' && out.min > LONG_PAUSE_MIN) { out.warn = 'pause'; }
    if (st.state === 'working' && out.min >= LONG_WORK_MIN) { out.warn = 'work'; }
    return out;
  }
  function skewOf(serverNowIso, deviceNowMs) {
    var t = serverNowIso ? Date.parse(serverNowIso) : NaN;
    return isNaN(t) ? 0 : t - deviceNowMs;
  }
  function fmtStopwatch(sec) {
    sec = Math.max(0, Math.floor(sec));
    return pad(Math.floor(sec / 3600)) + ':' + pad(Math.floor(sec / 60) % 60) + ':' + pad(sec % 60);
  }

  /* ---------- Kennzahlen / Ringe ---------- */
  function clamp(x, a, b) { return Math.min(b, Math.max(a, x)); }
  function ratio(v, max) { return max > 0 ? clamp(v / max, 0, 1) : 0; }
  function ringGeometry(r, frac) {
    var c = 2 * Math.PI * r;
    return { circumference: c, dash: c * clamp(frac, 0, 1), gap: c };
  }
  // Fortschrittsfarbe: ok / warn / bad nach Anteil an der Grenze
  function limitLevel(min, limitMin, warnAtMin) {
    if (min > limitMin) { return 'bad'; }
    if (min >= (warnAtMin != null ? warnAtMin : limitMin * 0.9)) { return 'warn'; }
    return 'ok';
  }

  /* ---------- Chart-Berechnungen ---------- */
  function niceMax(maxMin, stepMin) {
    stepMin = stepMin || 120;
    return Math.max(stepMin * 2, Math.ceil(maxMin / stepMin) * stepMin);
  }
  function yTicks(maxMin, stepMin) {
    var out = [];
    for (var v = 0; v <= maxMin + 0.1; v += stepMin) { out.push(v); }
    return out;
  }
  // Balkendiagramm: items [{label,value,flag}] -> Rechtecke im Koordinatensystem
  function barLayout(items, W, H, opts) {
    opts = opts || {};
    var padL = opts.padL != null ? opts.padL : 36, padR = opts.padR != null ? opts.padR : 8, padT = opts.padT != null ? opts.padT : 14, padB = opts.padB != null ? opts.padB : 26;
    var maxVal = Math.max.apply(null, items.map(function (i) { return i.value; }).concat([0]));
    var top = opts.max || niceMax(Math.max(maxVal, opts.minMax || 0), opts.step || 120);
    var iw = W - padL - padR, ih = H - padT - padB;
    var slot = items.length ? iw / items.length : iw;
    var bw = Math.min(opts.maxBar || 44, slot * (opts.fill || 0.62));
    var bars = items.map(function (it, i) {
      var h = it.value > 0 ? Math.max(2, (it.value / top) * ih) : 0;
      return { x: padL + slot * i + (slot - bw) / 2, y: padT + ih - h, w: bw, h: h, cx: padL + slot * i + slot / 2, item: it, index: i };
    });
    return { bars: bars, top: top, padL: padL, padT: padT, ih: ih, iw: iw, W: W, H: H, y: function (v) { return padT + ih - (v / top) * ih; } };
  }
  // Liniendiagramm (Saldo): points [{label,value}] -> Pfad
  function lineLayout(points, W, H, opts) {
    opts = opts || {};
    var padL = opts.padL != null ? opts.padL : 44, padR = opts.padR != null ? opts.padR : 12, padT = opts.padT != null ? opts.padT : 14, padB = opts.padB != null ? opts.padB : 28;
    var vals = points.map(function (p) { return p.value; });
    var lo = Math.min.apply(null, vals.concat([0])), hi = Math.max.apply(null, vals.concat([0]));
    var step = opts.step || 300;
    lo = Math.floor(lo / step) * step; hi = Math.ceil(hi / step) * step;
    if (hi === lo) { hi = lo + step; }
    var iw = W - padL - padR, ih = H - padT - padB;
    var n = points.length;
    function X(i) { return padL + (n > 1 ? iw * i / (n - 1) : iw / 2); }
    function Y(v) { return padT + ih - ((v - lo) / (hi - lo)) * ih; }
    var pts = points.map(function (p, i) { return { x: X(i), y: Y(p.value), p: p }; });
    var d = pts.map(function (q, i) { return (i ? 'L' : 'M') + r1(q.x) + ' ' + r1(q.y); }).join(' ');
    var zero = Y(0);
    var area = pts.length ? d + ' L' + r1(pts[pts.length - 1].x) + ' ' + r1(zero) + ' L' + r1(pts[0].x) + ' ' + r1(zero) + ' Z' : '';
    return { pts: pts, d: d, area: area, zeroY: zero, lo: lo, hi: hi, step: step, padL: padL, padT: padT, ih: ih, iw: iw, Y: Y };
  }
  function r1(x) { return Math.round(x * 10) / 10; }
  // Tagesbalken (Floating-Bar): erster Beginn bis letztes Ende in Tagesminuten
  function dayBlockLayout(blocks, H, t0, t1) {
    t0 = t0 == null ? 5 * 60 : t0; t1 = t1 == null ? 24 * 60 : t1;
    return blocks.map(function (b) {
      var a = clamp(b.startMin, t0, t1), z = clamp(b.endMin, t0, t1);
      return { y: (a - t0) / (t1 - t0) * H, h: Math.max(3, (z - a) / (t1 - t0) * H), b: b };
    });
  }
  // Timeline für „Heute“: items [{startMin,endMin,open,entry}] -> Prozentpositionen (Spanne mindestens 06:00-22:00)
  function timelineSegments(items) {
    var lo = 6 * 60, hi = 22 * 60;
    items.forEach(function (s) { lo = Math.min(lo, Math.floor(s.startMin / 60) * 60); hi = Math.max(hi, Math.ceil(Math.max(s.endMin, s.startMin + 1) / 60) * 60); });
    lo = Math.max(0, lo); hi = Math.min(24 * 60, hi);
    var span = hi - lo;
    return { lo: lo, hi: hi, segs: items.map(function (s) { return { left: (s.startMin - lo) / span * 100, width: Math.max(0.6, (Math.max(s.endMin, s.startMin + 1) - s.startMin) / span * 100), open: !!s.open, startMin: s.startMin, endMin: s.endMin, entry: s.entry }; }) };
  }
  // Heatmap-Stufe 0..4 aus Minuten
  function heatLevel(min, targetDayMin) {
    if (!min) { return 0; }
    var t = targetDayMin || 480;
    if (min > 600) { return 5; }
    if (min >= t) { return 4; }
    if (min >= t * 0.75) { return 3; }
    if (min >= t * 0.4) { return 2; }
    return 1;
  }
  // Kalenderraster für Monat: Wochen als Arrays (null = leer)
  function monthGrid(ym) {
    var first = ym + '-01', pad0 = dow(first), days = monthDays(ym), cells = [], i;
    for (i = 0; i < pad0; i++) { cells.push(null); }
    days.forEach(function (d) { cells.push(d); });
    while (cells.length % 7) { cells.push(null); }
    var weeks = [];
    for (i = 0; i < cells.length; i += 7) { weeks.push(cells.slice(i, i + 7)); }
    return weeks;
  }

  /* ---------- QR-Text ---------- */
  var CODE_RE = /^[A-Za-z0-9_-]{1,32}\.[A-Za-z0-9_-]{8,128}$/;
  var TOKEN_RE = /^[A-Za-z0-9_-]{20,128}$/;
  // Erkennt App-URLs (…/apps/timeguardian/s/<code> oder …/pair/<token>) bzw. nackten Code.
  // Gibt nur Teile zurück, nie eine fremde URL: Navigation baut die App selbst.
  /* Short pairing code ABCD-EFGH: alphabet without 0/O/1/I (same as PairCode.php) */
  var PAIR_CODE_RE = /^[ABCDEFGHJKLMNPQRSTUVWXYZ2-9]{8}$/;
  function normalizePairCode(s) { return String(s == null ? '' : s).toUpperCase().replace(/[\s\-._]+/g, ''); }
  function validPairCode(s) { return PAIR_CODE_RE.test(normalizePairCode(s)); }
  function formatPairCode(s) { var c = normalizePairCode(s); return c.length > 4 ? c.slice(0, 4) + '-' + c.slice(4, 8) : c; }

  function parseScanText(text) {
    if (typeof text !== 'string') { return null; }
    var s = text.trim();
    if (!s || s.length > 600) { return null; }
    var m = /\/apps\/timeguardian\/(?:index\.php\/)?(s|pair)\/([^/?#\s]+)/.exec(s);
    if (m) {
      var part = safeDecode(m[2]);
      if (m[1] === 's' && CODE_RE.test(part)) { return { kind: 'punch', code: part }; }
      if (m[1] === 'pair' && TOKEN_RE.test(part)) { return { kind: 'pair', token: part }; }
      return null;
    }
    if (/^[a-z][a-z0-9+.-]*:/i.test(s) || s.indexOf('/') >= 0) { return null; }
    if (CODE_RE.test(s)) { return { kind: 'punch', code: s }; }
    return null;
  }
  function safeDecode(x) { try { return decodeURIComponent(x); } catch (e) { return ''; } }
  function sameApp(text, origin) {
    try { return new URL(text).origin === origin; } catch (e) { return false; }
  }


  /* ---------- Zeitzone / Datumsformate (Intl) ---------- */
  var clockFmt = {};
  function clockTz(iso, tz) {
    var d = new Date(iso);
    if (isNaN(d.getTime())) { return ''; }
    try {
      var f = clockFmt[tz || ''] || (clockFmt[tz || ''] = new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit', hour12: false, timeZone: tz || undefined }));
      return f.format(d).replace(/^24/, '00');
    } catch (e) { return isoToLocalClock(iso); }
  }
  var LOCALES = { de: 'de-DE', en: 'en-GB', it: 'it-IT' };
  function fmtDayShort(day, lang) { // "Mo., 17.11."
    var t = parseDay(day); if (t === null) { return String(day || ''); }
    return new Date(t).toLocaleDateString(LOCALES[lang] || 'de-DE', { weekday: 'short', day: '2-digit', month: '2-digit', timeZone: 'UTC' });
  }
  function fmtDayLong(day, lang) { // "Dienstag, 17. November 2026"
    var t = parseDay(day); if (t === null) { return String(day || ''); }
    return new Date(t).toLocaleDateString(LOCALES[lang] || 'de-DE', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' });
  }
  function fmtDayMonth(day, lang) { // "17. Nov."
    var t = parseDay(day); if (t === null) { return String(day || ''); }
    return new Date(t).toLocaleDateString(LOCALES[lang] || 'de-DE', { day: 'numeric', month: 'short', timeZone: 'UTC' });
  }
  function fmtMonth(ym, lang) {
    var t = parseDay(ym + '-01'); if (t === null) { return String(ym || ''); }
    return new Date(t).toLocaleDateString(LOCALES[lang] || 'de-DE', { month: 'long', year: 'numeric', timeZone: 'UTC' });
  }
  function fmtMonthShort(ym, lang) {
    var t = parseDay(ym + '-01'); if (t === null) { return String(ym || ''); }
    return new Date(t).toLocaleDateString(LOCALES[lang] || 'de-DE', { month: 'short', timeZone: 'UTC' });
  }
  function fmtDateTime(iso, lang, tz) {
    var d = new Date(iso); if (isNaN(d.getTime())) { return ''; }
    try { return d.toLocaleString(LOCALES[lang] || 'de-DE', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit', timeZone: tz || undefined }); } catch (e) { return d.toLocaleString(); }
  }

  /* ---------- 0.6: Brückentage-Planer (reine Logik) ---------- */
  // Aus den Urlaubstagen einer Auszeit werden ein oder zwei Anträge; die letzten `flex` Tage sind Gleitzeit
  function bridgeRequests(vac, flex) {
    var cut = vac.length - clamp(flex || 0, 0, vac.length), out = [];
    [['vacation', vac.slice(0, cut)], ['flex', vac.slice(cut)]].forEach(function (x) {
      if (x[1].length) { out.push({ kind: x[0], fromDay: x[1][0], toDay: x[1][x[1].length - 1], days: x[1].length }); }
    });
    return out;
  }
  // Monatswunsch: neutral -> bevorzugt -> gesperrt -> neutral
  function cycleMonth(wish, m) {
    var has = function (l) { return l.indexOf(m) >= 0; }, without = function (l) { return l.filter(function (x) { return x !== m; }); };
    if (has(wish.prefer)) { return { prefer: without(wish.prefer), avoid: wish.avoid.concat([m]) }; }
    if (has(wish.avoid)) { return { prefer: wish.prefer, avoid: without(wish.avoid) }; }
    return { prefer: wish.prefer.concat([m]), avoid: wish.avoid };
  }
  // Zustand jedes Tages im Jahresring: Buchstabe aus der API plus V (Urlaubstag), G (Gleitzeit), F (frei in der Auszeit), H (Feiertag in der Auszeit)
  function bridgeDays(res, plan) {
    var first = parseDay(res.year + '-01-01'), n = res.days.length;
    var out = res.days.split('').map(function (c) { return { c: c, b: -1, far: 0 }; });
    (plan ? plan.blocks : []).forEach(function (ref, k) {
      var b = res.blocks[ref.id], cut = b.vac.length - ref.flex, near = [];
      var a = Math.round((parseDay(b.from) - first) / DAY_MS), z = Math.round((parseDay(b.to) - first) / DAY_MS), i;
      for (i = a; i <= z; i++) {
        var v = b.vac.indexOf(fmtDay(first + i * DAY_MS));
        if (v < 0) { near.push(i); }
        if (i >= 0 && i < n) { out[i].b = k; out[i].c = v >= cut ? 'G' : v >= 0 ? 'V' : out[i].c === 'h' ? 'H' : 'F'; }
      }
      for (i = Math.max(0, a); i <= Math.min(n - 1, z); i++) { out[i].far = near.length ? Math.min.apply(null, near.map(function (x) { return Math.abs(x - i); })) : 0; }
    });
    return out;
  }

  /* ---------- 0.8: Wunschfeierabend (reine Logik) ---------- */
  // Zeiten in Minuten ab Mitternacht. Pause nach § 4 ArbZG, mindestens die gewohnte bzw. schon genommene.
  var EL_STEP = 5, EL_SHORTEST = 240, EL_REST = 660, EL_DAY10 = 600;
  function elasticPause(net, usual) { return net > 360 ? Math.max(net > 540 ? 45 : 30, usual || 0) : 0; }
  // größte Nettozeit, die in eine Anwesenheit von g Minuten passt
  function elasticNet(g, usual, taken) {
    var n = Math.max(0, Math.floor(g - (taken || 0)));
    while (n > 0 && n + Math.max(taken || 0, elasticPause(n, usual)) > g) { n--; }
    return n;
  }
  function elasticGross(net, usual, taken) { return net + Math.max(taken || 0, elasticPause(net, usual)); }
  function ceil5(x) { return Math.ceil(x / EL_STEP) * EL_STEP; }

  /**
   * Biegt die Woche: feste Tage (gebucht oder mit Wunsch) bleiben, die übrigen Arbeitstage teilen sich den Rest.
   * o: {earliest, latest, cap, take, pins: {day: {start, end, off}}}
   */
  function elasticSolve(model, o) {
    var earliest = o.earliest, latest = Math.min(o.latest, earliest + 1440 - EL_REST), cap = Math.min(o.cap || EL_DAY10, EL_DAY10);
    var pins = o.pins || {}, goal = 0, fixed = 0, flex = [];
    var days = model.days.map(function (d) {
      var x = { day: d.day, kind: d.kind, status: 'free', soll: d.soll, net: 0, pause: 0, start: null, end: null, baseStart: null, baseEnd: null, pin: null, warn: [] };
      var work = d.kind === 'work', today = d.day === model.today, pin = pins[d.day] || null;
      if (work) { goal += d.soll; }
      if (d.state === 'done') {
        x.status = 'done'; x.net = d.net; x.start = d.start; x.end = d.end; x.pause = d.pause; fixed += d.net;
        return x;
      }
      if (!work) { return x; }
      var running = d.state === 'running';
      var bs = running ? d.start : d.usualStart;
      if (!running && today) { bs = Math.max(bs, ceil5(model.nowMin)); }
      var taken = running ? d.pause : 0;
      x.baseStart = bs; x.baseEnd = bs + elasticGross(d.soll, d.usualPause, taken);
      x.src = d; x.taken = taken; x.running = running;
      if (pin && (pin.off && !running || pin.start !== undefined || pin.end !== undefined)) {
        x.status = 'pinned'; x.pin = pin;
        if (pin.off && !running) { fixed += 0; return x; }
        var s = running || pin.start === undefined ? bs : pin.start;
        var e = pin.end === undefined ? x.baseEnd : pin.end;
        if (running) { e = Math.max(e, model.nowMin); } else if (today) { s = Math.max(s, ceil5(model.nowMin)); }
        e = Math.max(e, s);
        x.start = s; x.end = e; x.net = Math.max(running ? d.net : 0, elasticNet(e - s, d.usualPause, taken));
        x.pause = e - s - x.net; fixed += x.net;
        return x;
      }
      x.status = 'flex'; flex.push(x);
      return x;
    });

    // Grenzen je beweglichem Tag: Fenster, 10-h-Grenze, Ruhezeit zu festen Nachbarn
    flex.forEach(function (x) {
      var i = days.indexOf(x), prev = i > 0 ? days[i - 1] : null, next = days[i + 1] || null, d = x.src;
      var prevEnd = prev ? (prev.end === null || prev.status === 'flex' ? null : prev.end - 1440) : model.prevEndMin;
      var from = earliest, to = latest;
      if (!x.running) {
        if (prevEnd !== null && prevEnd !== undefined) { from = Math.max(from, prevEnd + EL_REST); }
        if (d.day === model.today) { from = Math.max(from, ceil5(model.nowMin)); }
      }
      if (next && next.status !== 'flex' && next.start !== null) { to = Math.min(to, next.start + 1440 - EL_REST); }
      x.from = x.running ? d.start : from; x.to = to;
      var fit = elasticNet(Math.max(0, x.to - x.from), d.usualPause, x.taken);
      x.lo = x.running ? d.net : 0;
      x.hi = Math.max(x.lo, Math.min(cap, fit));
      if (!x.running) { x.lo = Math.min(EL_SHORTEST, x.soll, x.hi); }
      x.net = Math.max(x.lo, Math.min(x.hi, x.soll));
    });

    var take = Math.max(0, o.take || 0);
    var need = goal - take - fixed;
    var diff = need - flex.reduce(function (a, x) { return a + x.net; }, 0);
    // Wasserfüllung in 5-Minuten-Schritten: alle bewegen sich gleich weit vom Soll weg
    while (diff !== 0) {
      var up = diff > 0, best = null;
      flex.forEach(function (x) {
        if (up ? x.net >= x.hi : x.net <= x.lo) { return; }
        if (!best || (up ? x.net - x.soll < best.net - best.soll : x.net - x.soll > best.net - best.soll)) { best = x; }
      });
      if (!best) { break; }
      var step = Math.min(EL_STEP, Math.abs(diff), up ? best.hi - best.net : best.net - best.lo);
      best.net += up ? step : -step;
      diff += up ? -step : step;
    }

    flex.forEach(function (x) {
      var d = x.src, gross = elasticGross(x.net, d.usualPause, x.taken);
      // zuerst hinten verlängern; reicht das Fenster nicht, früher anfangen
      var s = x.running ? d.start : Math.max(x.from, Math.min(x.baseStart, x.to - gross));
      x.start = s; x.end = s + gross; x.pause = gross - x.net;
      if (x.running) { x.end = Math.max(x.end, model.nowMin); }
    });

    var total = 0, last = model.prevEndMin === undefined ? null : model.prevEndMin;
    days.forEach(function (x) {
      total += x.net;
      if (x.status === 'pinned' || x.status === 'flex') {
        if (x.net > EL_DAY10) { x.warn.push('day10'); }
        if (x.status === 'pinned' && x.start !== null && !x.running && last !== null && x.start - last < EL_REST) { x.warn.push('rest'); }
      }
      last = x.end === null ? null : x.end - 1440;
      delete x.src; delete x.running; delete x.taken; delete x.from; delete x.to; delete x.lo; delete x.hi;
    });
    var target = goal - take;
    return { days: days, goal: goal, take: take, target: target, total: total, short: Math.max(0, target - total), over: Math.max(0, total - target), flexDays: flex.length, week48: total > 2880 };
  }

  /* ---------- 0.15: Spielraum (reine Logik) ---------- */
  // Minuten sind vergangene Minuten ab der örtlichen Mitternacht des Tages; an Umstellungstagen weicht die Uhr davon ab.
  var HR_DAY10 = 600, HR_DAY8 = 480, HR_REST = 660, HR_WEEK = 2880, HR_SPAN = 28;
  function hrWall(d, e) { return e >= d.len ? e - d.len + 1440 : d.dst && e >= d.dst.at ? e + d.dst.by : e; } // ab 1440: Folgetag
  function hrElapsed(d, w) {
    if (w >= 1440) { return w - 1440 + d.len; }
    if (!d.dst) { return w; }
    return w - d.dst.by >= d.dst.at ? w - d.dst.by : Math.min(w, d.dst.at);
  }
  // erster Tag des Ausgleichszeitraums, der mit `day` endet (Spiegel von Headroom::windowStart)
  function hrWindowStart(day, win) {
    if (win !== '6m') { return addDays(day, win === '4w' ? -27 : -167); }
    var ym = addMonths(ymOf(day), -6);
    return addDays(ym + '-01', Math.min(+day.slice(8, 10), daysInMonth(ym)));
  }
  // höchste Nettozeit eines Tages (Spiegel von Headroom::limit)
  function hrLimit(surplus, allow, span, win) {
    if (span >= (win === '4w' ? 27 : HR_SPAN) && allow + surplus < HR_DAY10) { return { cap: Math.max(HR_DAY8, allow + surplus), rule: 'avg' }; }
    return { cap: HR_DAY10, rule: 'day10' };
  }
  function hrBetween(a, b) { return Math.round((parseDay(b) - parseDay(a)) / DAY_MS); }

  /**
   * Rechnet den Korridor: erst die Vergangenheit, dann Tag für Tag nach vorn. Jeder Tag bekommt seine Decke aus allem davor.
   * o: {win: '24w'|'6m'|'4w', pins: {day: Uhrzeit des Feierabends in Minuten, ab 1440 am Folgetag; 0 = frei}}
   */
  function hrSolve(model, o) {
    var win = o.win, pins = o.pins || {}, P = [0], net = [], allow = [];
    model.past.forEach(function (p) { net.push(p[0]); allow.push(p[1]); P.push(P[P.length - 1] + p[1] - p[0]); });
    var base = model.past.length;
    function limitAt(i, day, al) { // i = Index des Tages ab pastFrom
      var from = Math.max(0, hrBetween(model.pastFrom, hrWindowStart(day, win)));
      var s0 = model.first === null ? i : Math.max(from, hrBetween(model.pastFrom, model.first));
      var l = hrLimit(P[i] - P[from], al, Math.max(0, i - s0), win);
      l.surplus = P[i] - P[from]; l.span = Math.max(0, i - s0); l.from = from;
      return l;
    }
    function weekBefore(i, day) { var s = 0; for (var k = Math.max(0, i - dow(day)); k < i; k++) { s += net[k]; } return s; }
    function finish(x, l, i) {
      x.cap = l.cap; x.rule = l.rule; x.surplus = l.surplus; x.week = weekBefore(i, x.day);
      x.soft = Math.max(0, Math.min(l.cap, HR_WEEK - x.week));
    }
    var prev = null;
    function floorOf(len) { return prev === null ? null : Math.max(0, prev + HR_REST - len); }

    var recent = model.recent.map(function (d, k) {
      var i = base - model.recent.length + k, x = { day: d.day, d: d, kind: d.kind, label: d.label, past: true, missing: d.missing, start: d.start, end: d.end, net: d.net, pause: d.pause };
      x.floor = k ? floorOf(model.recent[k - 1].len) : null;
      finish(x, limitAt(i, d.day, d.kind === 'work' || d.kind === 'off' || d.kind === 'flex' ? HR_DAY8 : 0), i);
      x.capEnd = d.start === null ? null : d.start + elasticGross(x.cap, 0, d.pause); x.softEnd = d.start === null ? null : d.start + elasticGross(x.soft, 0, d.pause);
      x.warn = warns(x);
      prev = d.end;
      return x;
    });
    function warns(x) {
      var w = [];
      if (x.net > x.cap) { w.push(x.net > HR_DAY10 ? 'day10' : 'avg'); }
      if (x.net > 0 && x.floor !== null && x.start < x.floor) { w.push('rest'); }
      if (x.net > 0 && x.week <= HR_WEEK && x.week + x.net > HR_WEEK) { w.push('week'); }
      return w;
    }

    var days = model.days.map(function (d, k) {
      var i = base + k, now = k === 0, l = limitAt(i, d.day, d.allow), x = { day: d.day, d: d, kind: d.kind, label: d.label, past: false, state: d.state, requested: d.requested };
      var before = k ? model.days[k - 1] : model.recent[model.recent.length - 1];
      x.floor = before ? floorOf(before.len) : null;
      var pin = pins[d.day] === undefined ? null : hrElapsed(d, pins[d.day]);
      x.pinned = pin !== null; x.moved = false;
      finish(x, l, i);
      if (d.state === 'plan') {
        var usual = hrElapsed(d, d.usualStart), s = usual;
        if (x.floor !== null && x.floor > s) { s = ceil5(x.floor); x.moved = true; }
        var late = d.day === model.today && model.nowMin > s, isToday = d.day === model.today;
        var t0 = isToday && model.anchor === model.today ? model.nowMin : 0;
        if (late && t0) { s = ceil5(t0); x.moved = false; }
        x.start = s;
        x.endOf = function (n) { return n > 0 ? s + elasticGross(n, d.usualPause, 0) : s; };
        if (pin !== null) { x.net = pin > s ? elasticNet(pin - s, d.usualPause, 0) : 0; x.end = Math.max(s, pin); }
        else {
          // nicht eingestempelt und der halbe übliche Tag ist vorbei: kein ganzer Arbeitstag wird mehr angenommen
          x.net = late && t0 > usual + elasticGross(d.soll, d.usualPause, 0) / 2 ? 0 : d.soll;
          x.end = x.endOf(x.net);
        }
        x.pause = x.end - s - x.net;
        if (!x.net) { x.end = x.start; x.pause = 0; }
      } else {
        // laufender Tag: dieselbe Rechnung wie der Feierabend-Rechner (gesetzliche Pause, schon genommene zählt)
        var gap = d.state === 'done' && model.nowMin - d.end >= 15 ? model.nowMin - d.end : 0, pause = d.pause + gap;
        x.start = d.start;
        x.endOf = function (n) { return n <= d.net ? (d.state === 'done' && n === d.net ? d.end : model.nowMin - (d.net - n)) : model.nowMin + n - d.net + Math.max(0, elasticPause(n, 0) - pause); };
        if (pin !== null) {
          var n = d.net + Math.max(0, pin - model.nowMin);
          while (n > d.net && x.endOf(n) > pin) { n--; }
          x.net = n; x.end = n > d.net ? pin : x.endOf(d.net);
        } else { x.net = d.state === 'done' ? d.net : Math.max(d.net, d.soll); x.end = d.state === 'running' && x.net === d.net ? model.nowMin : x.endOf(x.net); }
        x.pause = Math.max(0, x.end - x.start - x.net);
      }
      x.capEnd = x.endOf(x.cap); x.softEnd = x.endOf(x.soft);
      x.warn = warns(x);
      net.push(x.net); allow.push(d.allow); P.push(P[P.length - 1] + d.allow - x.net);
      prev = x.net > 0 || d.state !== 'plan' ? x.end : null;
      x.after = { surplus: P[i + 1] - P[Math.max(0, hrBetween(model.pastFrom, hrWindowStart(addDays(d.day, 1), win)))] };
      return x;
    });

    // Schnitt je Werktag über den Zeitraum, der gestern endete
    var a = limitAt(base, model.anchor, 0), sumN = 0, sumA = 0;
    for (var q = a.from; q < base; q++) { sumN += net[q]; sumA += allow[q]; }
    return { win: win, recent: recent, days: days, net: net, allow: allow,
      avg: sumA > 0 ? sumN * HR_DAY8 / sumA : null, surplus: a.surplus, span: a.span, thin: a.span < (win === '4w' ? 27 : HR_SPAN),
      full: a.span >= base - a.from - 1 && a.from > 0, from: model.pastFrom && addDays(model.pastFrom, a.from), missing: model.past.slice(a.from).filter(function (p) { return p[2] === 'm'; }).length };
  }

  // Wochen im Zeitraum: wie weit über oder unter 8 h je Werktag, und an welchem Tag sie ganz herausgefallen sind
  function hrWeeks(model, win) {
    var from = Math.max(0, hrBetween(model.pastFrom, hrWindowStart(model.anchor, win))), out = [], cur = null;
    for (var i = from; i < model.past.length; i++) {
      var day = addDays(model.pastFrom, i), p = model.past[i], mon = monday(day);
      if (!cur || cur.monday !== mon) { cur = { monday: mon, last: day, net: 0, allow: 0, missing: 0, days: 0 }; out.push(cur); }
      cur.last = day; cur.net += p[0]; cur.allow += p[1];
      if (p[2] === 'm') { cur.missing++; }
      if (p[2] !== 'x') { cur.days++; }
    }
    out = out.filter(function (w) { return w.days; });
    out.forEach(function (w) {
      w.over = w.net - w.allow;
      var d = addDays(w.last, win === '4w' ? 27 : win === '6m' ? 180 : 167);
      while (hrWindowStart(d, win) <= w.last) { d = addDays(d, 1); }
      w.out = d;
    });
    return out;
  }

  /**
   * Ersatzruhetage (§ 11 Abs. 3): jeder gearbeitete Sonntag braucht innerhalb von zwei Wochen, jeder Feiertag auf einem
   * Werktag innerhalb von acht Wochen einen ganz freien Werktag; der Arbeitstag zählt mit, der freie Tag darf davor liegen.
   */
  function hrDuties(model, res) {
    var base = model.past.length, D = model.past.map(function (p, i) { return { day: addDays(model.pastFrom, i), code: p[2], worked: !!p[3] }; });
    res.days.forEach(function (x, k) {
      var code = x.kind === 'sunday' ? 's' : x.kind === 'holiday' ? 'h' : x.kind === 'absence' ? 'a' : 'w';
      var spill = D.length && k && res.days[k - 1].end > res.days[k - 1].d.len && res.days[k - 1].net > 0;
      D.push({ day: x.day, code: code, worked: x.net > 0 || x.d.worked || !!spill, plan: !x.d.worked });
    });
    var duties = [], first = model.first === null ? D.length : Math.max(0, hrBetween(model.pastFrom, model.first));
    D.forEach(function (d, i) {
      var sunday = dow(d.day) === 6;
      if (!d.worked || d.code === 'x' || !(sunday || d.code === 'h')) { return; }
      var reach = sunday ? 13 : 55;
      duties.push({ day: d.day, i: i, sunday: sunday, from: i - reach, to: i + reach, until: addDays(d.day, reach), free: null, plan: !!d.plan });
    });
    for (var i = first; i < D.length; i++) {
      if (D[i].code !== 'w' || D[i].worked) { continue; }
      var best = null;
      duties.forEach(function (u) { if (u.free === null && u.from <= i && u.to >= i && (!best || u.to < best.to)) { best = u; } });
      if (best) { best.free = D[i].day; best.freePlan = i >= base; }
    }
    return duties.filter(function (u) {
      u.status = u.free !== null ? 'ok' : u.to < base ? 'missed' : 'due';
      return u.from >= first || u.status !== 'missed';
    });
  }

  // was ein Wunsch an den anderen Tagen verschiebt: [{day, what: 'start'|'cap'|'soft', from, to, rule}]
  function hrDiff(a, b) {
    var out = [];
    b.days.forEach(function (y, k) {
      var x = a.days[k];
      if (y.pinned) { return; }
      if (y.start !== x.start && y.net > 0) { out.push({ day: y.day, what: 'start', from: hrWall(x.d, x.start), to: hrWall(y.d, y.start), rule: 'rest' }); }
      if (y.cap !== x.cap && (y.net > 0 || (y.kind !== 'sunday' && y.kind !== 'holiday'))) { out.push({ day: y.day, what: 'cap', from: x.cap, to: y.cap, rule: y.cap < x.cap ? y.rule : x.rule }); }
      // ein freier Werktag trägt weniger, oder ein geplanter Tag bringt die Woche neu über 48 h
      if ((y.warn.indexOf('week') >= 0 && x.warn.indexOf('week') < 0) || (!y.net && y.kind === 'off' && y.soft < x.soft && y.soft < y.cap)) { out.push({ day: y.day, what: 'week', from: x.soft, to: y.soft, rule: 'week' }); }
    });
    return out;
  }

  /* ---------- Regelvorschau für manuelle Buchung (Spiegel der Server-Regeln, Server ist maßgeblich) ---------- */
  // blocks: [{startMin,endMin,pauseMin}] des Tages inkl. Kandidat; prevEndMin: Ende des Vortags relativ zu 00:00 dieses Tages (negativ) oder null
  function previewRules(blocks, prevEndMin, dowIdx) {
    var out = [];
    if (!blocks.length) { return out; }
    var b = blocks.slice().sort(function (x, y) { return x.startMin - y.startMin; });
    var net = 0, declared = 0, gaps = 0, i;
    for (i = 0; i < b.length; i++) {
      net += Math.max(0, b[i].endMin - b[i].startMin - (b[i].pauseMin || 0));
      declared += b[i].pauseMin || 0;
      if (i > 0) { var g = b[i].startMin - b[i - 1].endMin; if (g >= 15) { gaps += g; } }
    }
    var pauseTotal = declared + gaps;
    if (net > 600) { out.push({ rule: 'DAY10', level: 'verstoss', value: net }); }
    else if (net > 480) { out.push({ rule: 'DAY8', level: 'hinweis', value: net }); }
    if (net > 540 && pauseTotal < 45) { out.push({ rule: 'BREAK45', level: 'verstoss', value: pauseTotal }); }
    else if (net > 360 && pauseTotal < 30) { out.push({ rule: 'BREAK30', level: 'verstoss', value: pauseTotal }); }
    if (dowIdx === 6 && net > 0) { out.push({ rule: 'SUN', level: 'verstoss', value: net }); }
    if (prevEndMin != null) {
      var rest = b[0].startMin - prevEndMin;
      if (rest < 660) { out.push({ rule: 'REST11', level: 'verstoss', value: Math.max(0, rest) }); }
    }
    return out;
  }
  function blocksOverlap(a, others) {
    return others.some(function (o) { return a.startMin < o.endMin && a.endMin > o.startMin; });
  }

  /* ---------- 0.3: Smart Fix, Anwesenheitstafel, Zuschläge, Animation ---------- */
  // Vorschlag aus /api/assistant -> konkreter API-Aufruf (rein, damit testbar). reason = Text für Korrekturanträge.
  function fixRequest(sg, reason) {
    if (!sg || !sg.mode) { return null; }
    var f = sg.fix || {};
    if (sg.mode === 'edit' && sg.entryId) { return { op: 'updateEntry', id: sg.entryId, body: { pauseMin: f.pauseMin } }; }
    if (sg.mode === 'delete' && sg.entryId) { return { op: 'deleteEntry', id: sg.entryId }; }
    if (sg.mode === 'add') { return { op: 'addEntry', body: { day: sg.day, start: f.start, end: f.end, pauseMin: f.pauseMin || 0, note: reason || null } }; }
    if (sg.mode === 'correction' && sg.entryId) {
      var b = { entryId: sg.entryId, reason: reason || 'Smart Fix' };
      if (f.end) { b.end = f.end; }
      if (f.pauseMin != null) { b.pauseMin = f.pauseMin; }
      return { op: 'addCorrection', body: b };
    }
    return null;
  }
  // Evakuierung/Appell: wer ist (laut Liste) vor Ort, wer ist schon abgehakt
  function rollCallSummary(people, checked) {
    var list = (people || []).filter(function (p) { return p.onSite; }), safe = 0;
    list.forEach(function (p) { if (checked && checked[p.key]) { safe++; } });
    return { total: list.length, safe: safe, missing: list.length - safe, done: list.length > 0 && safe === list.length };
  }
  // Anteile der Tafel für den Segmentbalken (Prozent, Summe 100 bei total > 0)
  var BOARD_ORDER = ['in', 'pause', 'remote', 'absent', 'done', 'out'];
  function boardSegments(counts, total) {
    var out = [];
    if (!total) { return out; }
    BOARD_ORDER.forEach(function (k) { var n = (counts && counts[k]) || 0; if (n > 0) { out.push({ key: k, n: n, pct: Math.round(n / total * 1000) / 10 }); } });
    return out;
  }
  // Zuschlagsstunden: nur Arten mit Minuten, in fester Reihenfolge
  var SURCHARGE_KEYS = ['night25', 'night40', 'sunday', 'holiday125', 'holiday150'];
  function surchargeList(s) {
    return SURCHARGE_KEYS.filter(function (k) { return s && s[k] > 0; }).map(function (k) { return { key: k, min: s[k] }; });
  }
  function easeOutCubic(x) { x = clamp(x, 0, 1); return 1 - Math.pow(1 - x, 3); }
  // Zwischenwert einer Zählanimation (ganzzahlig) nach elapsed von ms
  function tween(from, to, elapsed, ms) { return Math.round(from + (to - from) * easeOutCubic(ms > 0 ? elapsed / ms : 1)); }

  /* ---------- Sonstiges ---------- */
  function initials(name) {
    var p = String(name || '?').trim().split(/\s+/).filter(Boolean);
    if (!p.length) { return '?'; }
    return (p[0][0] + (p.length > 1 ? p[p.length - 1][0] : '')).toUpperCase();
  }
  function deviceLabelDefault(ua, who) {
    ua = String(ua || '');
    var dev = /iPhone/.test(ua) ? 'iPhone' : /iPad/.test(ua) ? 'iPad' : /Android/.test(ua) ? 'Android' : /Macintosh/.test(ua) ? 'Mac' : /Windows/.test(ua) ? 'Windows' : '';
    return dev;
  }
  function clampStr(s, n) { s = String(s == null ? '' : s); return s.length > n ? s.slice(0, n) : s; }
  function csvDownloadName(prefix, ym) { return prefix + '-' + ym + '.csv'; }
  function sum(arr, f) { return arr.reduce(function (a, x) { return a + (f ? f(x) : x); }, 0); }

  /* ---------- Lebenszeit-Uhr (0.9): Versprechen gegen die eigenen Buchungen ---------- */
  function median(list) {
    var a = list.slice().sort(function (x, y) { return x - y; }), n = a.length;
    return !n ? null : n % 2 ? a[(n - 1) / 2] : Math.round((a[n / 2 - 1] + a[n / 2]) / 2);
  }
  function lifeFirst(d) { return d.blocks[0][0]; }
  function lifeLast(d) { return d.blocks[d.blocks.length - 1][1]; }
  /* p: { type: 'end' (Feierabend bis time) | 'start' (nicht vor time), time, days (Maske, Bit 0 = Montag), travel }.
     Ergebnis null, wenn das Versprechen an diesem Wochentag nicht gilt. */
  function lifeJudge(d, p) {
    if (!(p.days >> dow(d.day) & 1)) { return null; }
    var over = p.type === 'start' ? p.time - (lifeFirst(d) - p.travel) : lifeLast(d) + p.travel - p.time;
    return { ok: over <= 0, over: Math.max(0, over) };
  }
  function lifeStats(days, p) {
    var n = 0, kept = 0, streak = 0, best = 0, run = 0, misses = [], starts = [];
    days.forEach(function (d) {
      var j = lifeJudge(d, p);
      if (!j) { return; }
      n++;
      if (j.ok) { kept++; run++; best = Math.max(best, run); } else { run = 0; misses.push({ day: d.day, first: lifeFirst(d), last: lifeLast(d), over: j.over }); }
      starts.push(p.time - p.travel - (lifeLast(d) - lifeFirst(d)));
    });
    streak = run;
    var better = null;
    if (p.type !== 'start' && n >= 5 && kept < n) {
      // spätester Beginn je Tag, der bei gleicher Anwesenheit gereicht hätte; gesucht: 9 von 10 Tagen
      var l = starts.slice().sort(function (a, b) { return b - a; });
      var at = Math.floor(l[Math.ceil(n * 0.9) - 1] / 5) * 5;
      var would = l.filter(function (x) { return x >= at; }).length;
      if (at >= 300 && would > kept) { better = { start: at, kept: would }; }
    }
    return { n: n, kept: kept, rate: n ? Math.floor(kept * 100 / n) : null, streak: streak, best: best, misses: misses.reverse(), better: better };
  }
  /* Die letzten 4 Wochen gegen die 8 Wochen davor; null, wenn dafür zu wenig gebucht ist */
  function lifeDrift(days, today) {
    var a = addDays(today, -28), b = addDays(today, -84);
    var recent = days.filter(function (d) { return d.day >= a; }), before = days.filter(function (d) { return d.day >= b && d.day < a; });
    if (recent.length < 8 || before.length < 12) { return null; }
    var end = median(recent.map(lifeLast)), start = median(recent.map(lifeFirst));
    return { end: end, start: start, diffEnd: end - median(before.map(lifeLast)), diffStart: start - median(before.map(lifeFirst)), n: recent.length, m: before.length };
  }
  /* Übliche Spanne je Wochentag (Median, ab 3 Buchungen) */
  function lifeWeekdays(days) {
    return [0, 1, 2, 3, 4, 5, 6].map(function (w) {
      var l = days.filter(function (d) { return dow(d.day) === w; });
      return { dow: w, n: l.length, first: l.length >= 3 ? median(l.map(lifeFirst)) : null, last: l.length >= 3 ? median(l.map(lifeLast)) : null };
    });
  }
  /* Bogen auf dem 24-h-Zifferblatt, 0 Uhr oben, im Uhrzeigersinn */
  function dialPoint(min, r, c) { var a = min / 1440 * 2 * Math.PI; return [Math.round((c + r * Math.sin(a)) * 100) / 100, Math.round((c - r * Math.cos(a)) * 100) / 100]; }
  function dialArc(from, to, r, c) {
    var len = Math.min(1439, to - from);
    if (!(len > 0)) { return ''; }
    var a = dialPoint(from, r, c), z = dialPoint(from + len, r, c);
    return 'M' + a[0] + ' ' + a[1] + 'A' + r + ' ' + r + ' 0 ' + (len > 720 ? 1 : 0) + ' 1 ' + z[0] + ' ' + z[1];
  }

  /* ---------- Spurensuche (0.13): aus eigenen Spuren den Tag rekonstruieren ---------- */
  var DET_GAP = 120, DET_MIN_N = 3, DET_MIN_SPAN = 60, DET_EDGE = 10;
  function down5(m) { return Math.floor(m / 5) * 5; }
  function up5(m) { return Math.min(1439, Math.ceil(m / 5) * 5); }
  function breakFor(gross) { return gross <= 360 ? 0 : gross - 30 <= 540 ? 30 : 45; }
  function traceKey(x) { return x[0] + '|' + x[1] + '|' + x[2] + '|' + x[3]; }
  /* Punkte (Minute) und Termine zu zusammenhängenden Phasen verbinden */
  function detSessions(points) {
    var l = points.slice().sort(function (a, b) { return a[0] - b[0] || a[1] - b[1]; }), out = [];
    l.forEach(function (p) {
      var x = out[out.length - 1];
      if (x && p[0] - x.e <= DET_GAP) { x.e = Math.max(x.e, p[1]); x.n++; } else { out.push({ s: p[0], e: p[1], n: 1 }); }
    });
    return out;
  }
  /* längste stille Zeit über Mittag (30 bis 90 min) als mögliche Pause */
  function detQuiet(points, s, e) {
    var l = points.filter(function (p) { return p[0] >= s && p[0] <= e; }).sort(function (a, b) { return a[0] - b[0]; });
    var best = 0, reach = l.length ? l[0][1] : 0;
    l.forEach(function (p) {
      var g = p[0] - reach;
      if (g >= 30 && reach < 870 && p[0] > 660 && g > best) { best = g; }
      reach = Math.max(reach, p[1]);
    });
    return down5(Math.min(90, best));
  }
  /* d: { day, kind, tracked, entries, traces, events }; o: { today, ignored: {key: true}, events: bool }.
     verdict: missing | open | short (Spuren außerhalb der Buchung) | ok | thin | quiet | free.
     proposal nur, wenn genug Spuren da sind – nichts wird aus Gewohnheiten erfunden. */
  function detect(d, o) {
    var ignored = o.ignored || {};
    var traces = d.traces.filter(function (x) { return !ignored[traceKey(x)]; });
    var points = traces.map(function (x) { return [x[0], x[0]]; });
    if (o.events) { points = points.concat((d.events || []).map(function (x) { return [x[0], x[1]]; })); }
    var sessions = detSessions(points);
    var main = sessions.reduce(function (a, x) { return !a || x.n * 30 + (x.e - x.s) > a.n * 30 + (a.e - a.s) ? x : a; }, null);
    var res = { verdict: 'quiet', sessions: sessions, main: main, proposal: null, outside: [], used: traces.length };
    var entries = d.entries || [], open = entries.filter(function (x) { return x.endMin === null; })[0];
    var make = function (s, e, pause, mode, entry) {
      var p = Math.max(pause, breakFor(e - s));
      if (e - s - p <= 0) { return null; }
      return { start: s, end: e, pause: p, net: e - s - p, mode: mode, entry: entry || null, long: e - s - p > 600 };
    };
    var age = Math.round((parseDay(o.today) - parseDay(d.day)) / DAY_MS);
    if (entries.length) {
      var covered = function (m) { return entries.some(function (x) { return x.endMin !== null && m >= x.startMin - DET_EDGE && m <= x.endMin + DET_EDGE; }); };
      if (open) {
        var after = detSessions(points.filter(function (p) { return p[0] >= open.startMin; }).concat([[open.startMin, open.startMin]]))[0];
        res.verdict = 'open';
        if (entries.length === 1 && after && after.n > 1 && after.e - open.startMin >= DET_MIN_SPAN && !open.pending) {
          res.proposal = make(open.startMin, up5(after.e), open.pauseMin, 'correction', open);
        }
        return res;
      }
      res.outside = traces.filter(function (x) { return !covered(x[0]); });
      res.verdict = res.outside.length ? 'short' : 'ok';
      if (res.outside.length && entries.length === 1) {
        var en = entries[0], s0 = en.startMin, e0 = en.endMin, grown = true;
        var times = res.outside.map(function (x) { return x[0]; }).sort(function (a, b) { return a - b; });
        var near = function (m) { if (m > e0 && m - e0 <= DET_GAP) { e0 = m; grown = true; } if (m < s0 && s0 - m <= DET_GAP) { s0 = m; grown = true; } };
        while (grown) { grown = false; times.forEach(near); }
        if (!en.pending && e0 <= 1439 && (s0 < en.startMin || e0 > en.endMin)) {
          // längere Stille zwischen Ausstempeln und nächster Spur war keine Arbeit: zählt als Pause
          var next = times.filter(function (m) { return m > en.endMin; })[0];
          var away = e0 > en.endMin && next - en.endMin >= 45 ? down5(next - en.endMin) : 0;
          res.proposal = make(s0 < en.startMin ? down5(s0) : s0, e0 > en.endMin ? up5(e0) : e0, en.pauseMin + away, age <= 7 ? 'edit' : 'correction', en);
        }
      }
      return res;
    }
    if (d.kind !== 'work') { res.verdict = 'free'; return res; }
    if (!traces.length && !(o.events && (d.events || []).length)) { return res; }
    if (!main || main.n < DET_MIN_N || main.e - main.s < DET_MIN_SPAN) { res.verdict = 'thin'; return res; }
    var s = down5(main.s), e = up5(main.e);
    res.verdict = d.tracked ? 'missing' : 'thin';
    // eine noch offene frühere Buchung überschneidet sich mit allem danach: erst sie schließen
    if (o.openDay && d.day > o.openDay && res.verdict === 'missing') { res.blocked = o.openDay; }
    res.proposal = make(s, e, e - s > 300 ? detQuiet(points, s, e) : 0, 'add', null);
    return res;
  }
  function detOpenDay(days) {
    var d = days.filter(function (x) { return x.entries.some(function (e) { return e.endMin === null; }); })[0];
    return d ? d.day : null;
  }
  function detCases(days, o) {
    return days.map(function (d) { return { day: d, result: detect(d, o) }; }).filter(function (c) {
      var r = c.result;
      if (c.day.entries.some(function (e) { return e.pending; })) { return false; } // Antrag liegt beim Chef
      return r.verdict === 'missing' || r.verdict === 'open' || (r.verdict === 'short' && (r.proposal || r.outside.length >= 2));
    });
  }

  return {
    DAY_MS: DAY_MS, pad: pad, parseDay: parseDay, fmtDay: fmtDay, addDays: addDays, dow: dow, monday: monday, localDay: localDay, isoWeek: isoWeek,
    ymOf: ymOf, addMonths: addMonths, daysInMonth: daysInMonth, monthDays: monthDays, rangeDays: rangeDays,
    fmtHM: fmtHM, fmtClockDur: fmtClockDur, fmtH: fmtH, fmtSigned: fmtSigned, fmtSignedHM: fmtSignedHM, parseClock: parseClock, parseHours: parseHours, clockOf: clockOf,
    isoToLocalClock: isoToLocalClock, isoToLocalDay: isoToLocalDay, localToIso: localToIso,
    entryMinutes: entryMinutes, liveNet: liveNet, sinceMinutes: sinceMinutes, fmtStopwatch: fmtStopwatch,
    stateInfo: stateInfo, skewOf: skewOf, LONG_PAUSE_MIN: LONG_PAUSE_MIN, LONG_WORK_MIN: LONG_WORK_MIN,
    clamp: clamp, ratio: ratio, ringGeometry: ringGeometry, limitLevel: limitLevel,
    niceMax: niceMax, yTicks: yTicks, barLayout: barLayout, lineLayout: lineLayout, dayBlockLayout: dayBlockLayout, timelineSegments: timelineSegments,
    heatLevel: heatLevel, monthGrid: monthGrid,
    normalizePairCode: normalizePairCode, validPairCode: validPairCode, formatPairCode: formatPairCode,
    parseScanText: parseScanText, sameApp: sameApp, CODE_RE: CODE_RE, TOKEN_RE: TOKEN_RE,
    clockTz: clockTz, fmtDayShort: fmtDayShort, fmtDayLong: fmtDayLong, fmtDayMonth: fmtDayMonth, fmtMonth: fmtMonth, fmtMonthShort: fmtMonthShort, fmtDateTime: fmtDateTime,
    previewRules: previewRules, blocksOverlap: blocksOverlap,
    hrWall: hrWall, hrElapsed: hrElapsed, hrWindowStart: hrWindowStart, hrLimit: hrLimit, hrSolve: hrSolve, hrWeeks: hrWeeks, hrDuties: hrDuties, hrDiff: hrDiff,
    elasticSolve: elasticSolve, elasticPause: elasticPause, detect: detect, detCases: detCases, detOpenDay: detOpenDay, detSessions: detSessions, traceKey: traceKey, median: median, lifeJudge: lifeJudge, lifeStats: lifeStats, lifeDrift: lifeDrift, lifeWeekdays: lifeWeekdays, dialPoint: dialPoint, dialArc: dialArc, elasticNet: elasticNet, elasticGross: elasticGross, bridgeRequests: bridgeRequests, cycleMonth: cycleMonth, bridgeDays: bridgeDays,
    fixRequest: fixRequest, rollCallSummary: rollCallSummary, boardSegments: boardSegments, BOARD_ORDER: BOARD_ORDER, surchargeList: surchargeList, SURCHARGE_KEYS: SURCHARGE_KEYS, easeOutCubic: easeOutCubic, tween: tween,
    initials: initials, deviceLabelDefault: deviceLabelDefault, clampStr: clampStr, csvDownloadName: csvDownloadName, sum: sum
  };
});
