/* Node-Tests für reine Frontend-Logik: node tests/frontend/run.js */
'use strict';
const fs = require('fs'), path = require('path'), assert = require('assert');
const core = require('../../js/tg-core.js'), i18n = require('../../js/tg-i18n.js');
let n = 0, failed = 0;
function test(name, fn) { n++; try { fn(); } catch (e) { failed++; console.log('FAIL ' + name + '\n  ' + (e && e.message)); } }
const JS = path.join(__dirname, '../../js');
const sources = fs.readdirSync(JS).filter((f) => /^tg-.*\.js$/.test(f) && f !== 'tg-i18n.js').map((f) => fs.readFileSync(path.join(JS, f), 'utf8'));

/* ---- i18n ---- */
test('i18n: de/en/it haben identische Schlüssel', () => {
  const k = (l) => Object.keys(i18n.dict[l]).sort();
  assert.deepStrictEqual(k('en'), k('de')); assert.deepStrictEqual(k('it'), k('de'));
});
test('i18n: keine leeren Texte, Platzhalter konsistent', () => {
  Object.keys(i18n.dict.de).forEach((key) => {
    ['de', 'en', 'it'].forEach((l) => { const s = i18n.dict[l][key]; assert.ok(s && s.length, l + ':' + key); });
    const ph = (s) => (s.match(/\{\w+\}/g) || []).sort().join();
    assert.strictEqual(ph(i18n.dict.en[key]), ph(i18n.dict.de[key]), 'Platzhalter ' + key);
    assert.strictEqual(ph(i18n.dict.it[key]), ph(i18n.dict.de[key]), 'Platzhalter it ' + key);
  });
});
test('i18n: alle im Code verwendeten Schlüssel existieren', () => {
  const used = new Set();
  sources.forEach((s) => { const re = /\bt\('([a-z0-9_]+)'(?!\s*\+)/g; let m; while ((m = re.exec(s))) used.add(m[1]); });
  const fm = /FIELD_MSG = \{([^}]*)\}/.exec(sources.join('\n')); if (fm) { fm[1].replace(/'(f_[a-z_]+)'/g, (a, k) => used.add(k)); }
  ['nav_today', 'nav_week', 'nav_month', 'nav_account', 'nav_absences', 'nav_bridge', 'nav_corrections', 'nav_team', 'nav_coverage', 'nav_elastic', 'nav_lifeclock', 'nav_detective', 'nav_headroom', 'nav_devices', 'nav_config', 'nav_settings', 'nav_help'].forEach((k) => used.add(k));
  const missing = [...used].filter((k) => i18n.dict.de[k] === undefined);
  assert.deepStrictEqual(missing, []);
});
test('i18n: dynamische Schlüsselfamilien vollständig', () => {
  const LANES = ['file', 'share', 'calendar', 'other'];
  const fam = { state_: ['none', 'working', 'pause', 'done'], res_: ['in', 'out', 'pause', 'resume'], rule_: ['DAY10', 'DAY8', 'BREAK30', 'BREAK45', 'REST11', 'SUN', 'WEEK48', 'ABSENT'], rule_short_: ['DAY10', 'DAY8', 'BREAK30', 'BREAK45', 'REST11', 'SUN', 'WEEK48', 'ABSENT'],
    kind_: ['vacation', 'sick', 'flex', 'trip'], status_: ['pending', 'approved', 'rejected'], src_: ['manual', 'correction', 'seed', 'scan', 'remote'], loc_: ['home', 'customer', 'trip'], ts_state_: ['open', 'confirmed', 'approved'], res_switch: [''], mode_: ['simple', 'pause', 'simple_d', 'pause_d'], heat_: [1, 2, 3, 4, 5], pair_step: [1, 2, 3],
    f_abs_: ['kind', 'date', 'range', 'long'],
    tip_: ['today', 'week', 'month', 'account', 'absences', 'bridge', 'corrections', 'team', 'coverage', 'elastic', 'lifeclock', 'detective', 'headroom', 'devices', 'config', 'settings', 'help', 'kiosk'],
    hr_r_: ['day10', 'avg', 'avg4', 'rest', 'week'], hr_win_: ['24w', '6m', '4w'], hr_l_: ['ok', 'soft', 'closed', 'plan', 'over'], hr_why_: ['over', 'near', 'avg', 'rest', 'low', 'week'], hr_g_: ['now', 'soon', 'ok', 'none'], hr_w_: ['day10', 'avg', 'rest', 'week'], hr_law_: [1, 2, 3, 4, 5, 6, 7], hr_d_: ['ok', 'okplan', 'due', 'missed'],
    chk_: ['roles', 'region', 'kiosk', 'phone', 'install', 'punch', 'roles_d', 'roles_t', 'region_d', 'region_t', 'kiosk_d', 'kiosk_t', 'phone_d', 'phone_t', 'install_d', 'install_t', 'punch_d', 'punch_t'],
    how_: ['1_t', '1_p', '2_t', '2_p', '3_t', '3_p'], go_pair_: [1, 2, 3, 'a1', 'a2'], help_priv_: [1, 2, 3],
    br_style_: ['short', 'mixed', 'long'], br_m_: ['any', 'prefer', 'avoid'], el_take_: [0, 1, 2], lc_range_: [0, 1, 2], dt_k_: LANES, dt_lane_: ['booked', 'found'].concat(LANES), dt_l_: ['booked', 'trace', 'case'], dt_v_: ['missing', 'open', 'short', 'free'], lc_l_: ['work', 'miss', 'zone', 'other'], el_l_: ['work', 'extra', 'free', 'ghost', 'done'],
    faq_: [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15].reduce((a, n) => a.concat([n + '_q', n + '_a']), []) };
  Object.keys(fam).forEach((p) => fam[p].forEach((s) => assert.ok(i18n.dict.de[p + s], p + s)));
});
test('i18n: Parameter-Ersetzung und Fallback', () => {
  i18n.setLang('en'); assert.strictEqual(i18n.t('hello', { name: 'X' }), 'Hello X'); assert.strictEqual(i18n.t('nope_key'), 'nope_key');
  i18n.setLang('xx'); assert.strictEqual(i18n.lang(), 'de'); assert.strictEqual(i18n.detect('it'), 'it');
});
test('i18n: Wochentage 7 je Sprache', () => { ['de', 'en', 'it'].forEach((l) => assert.strictEqual(i18n.dict[l].daynames.split(',').length, 7)); });

/* ---- 0.6: Brückentage-Planer ---- */
test('Planer: aus einer Auszeit werden Urlaubs- und Gleitzeitantrag', () => {
  const vac = ['2027-03-30', '2027-03-31', '2027-04-01', '2027-04-02'];
  assert.deepStrictEqual(core.bridgeRequests(vac, 0), [{ kind: 'vacation', fromDay: '2027-03-30', toDay: '2027-04-02', days: 4 }]);
  assert.deepStrictEqual(core.bridgeRequests(vac, 1), [{ kind: 'vacation', fromDay: '2027-03-30', toDay: '2027-04-01', days: 3 }, { kind: 'flex', fromDay: '2027-04-02', toDay: '2027-04-02', days: 1 }]);
  assert.deepStrictEqual(core.bridgeRequests(vac, 9).map((r) => r.kind), ['flex']); assert.deepStrictEqual(core.bridgeRequests([], 0), []);
});
test('Planer: Monatswunsch läuft im Kreis', () => {
  let w = { prefer: [], avoid: [7] };
  w = core.cycleMonth(w, 5); assert.deepStrictEqual(w, { prefer: [5], avoid: [7] });
  w = core.cycleMonth(w, 5); assert.deepStrictEqual(w, { prefer: [], avoid: [7, 5] });
  w = core.cycleMonth(w, 5); assert.deepStrictEqual(w, { prefer: [], avoid: [7] });
});
test('Planer: Jahresring kennt jeden Tag, auch über Neujahr', () => {
  const res = { year: 2027, days: 'h' + 'o'.repeat(2) + 'w'.repeat(359) + 'oow', blocks: [
    { from: '2026-12-31', to: '2027-01-05', vac: ['2027-01-04', '2027-01-05'] }, { from: '2027-12-29', to: '2028-01-02', vac: ['2027-12-29', '2027-12-31'] }] };
  const d = core.bridgeDays(res, { blocks: [{ id: 0, flex: 1 }, { id: 1, flex: 0 }] });
  assert.strictEqual(d.length, 365); assert.strictEqual(d.slice(0, 6).map((x) => x.c).join(''), 'HFFVGw'); assert.strictEqual(d[0].b, 0); assert.strictEqual(d[5].b, -1);
  assert.deepStrictEqual(d.slice(3, 5).map((x) => x.far), [1, 2]); assert.strictEqual(d[364].c, 'V'); assert.strictEqual(d[364].b, 1);
  assert.strictEqual(core.bridgeDays(res, null).map((x) => x.c).join(''), res.days);
});

/* ---- 0.15: Spielraum ---- */
const HV = JSON.parse(fs.readFileSync(path.join(__dirname, '../vectors/headroom.json'), 'utf8'));
// past: Funktion Tag -> [net, allow, code, worked]; heute = 2027-01-04 (Montag) 7:00
const hrModel = (more, pastOf) => {
  const today = '2027-01-04', from = core.addDays(today, -190), past = [];
  for (let i = 0; i < 190; i++) { const d = core.addDays(from, i), w = core.dow(d); past.push(pastOf ? pastOf(d, w) : w === 6 ? [0, 0, 's', 0] : w === 5 ? [0, 480, 'w', 0] : [480, 480, 'w', 1]); }
  const day = (d) => { const w = core.dow(d); return { day: d, kind: w === 6 ? 'sunday' : w === 5 ? 'off' : 'work', label: null, soll: w < 5 ? 480 : 0, allow: w < 6 ? 480 : 0, requested: null, state: 'plan', onPause: false, net: 0, pause: 0, start: null, end: null, blockStart: null, worked: false, usualStart: 480, usualPause: 45, len: 1440, dst: null }; };
  const recent = [4, 3, 2, 1].map((k) => { const d = core.addDays(today, -k), w = core.dow(d); return { day: d, kind: w === 6 ? 'sunday' : w === 5 ? 'off' : 'work', label: null, soll: w < 5 ? 480 : 0, missing: false, start: w < 5 ? 480 : null, end: w < 5 ? 1005 : null, net: w < 5 ? 480 : 0, pause: w < 5 ? 45 : 0, len: 1440, dst: null }; });
  const days = []; for (let i = 0; i <= 14; i++) { days.push(day(core.addDays(today, i))); }
  return Object.assign({ today, anchor: today, nowMin: 420, first: from, historyDays: 60, nights: 0, window: '24w', pastFrom: from, past, recent, days }, more || {});
};
test('Spielraum: gemeinsame Vektoren mit PHP', () => {
  HV.windowStart.forEach((v) => assert.strictEqual(core.hrWindowStart(v[0], v[1]), v[2], v.join()));
  HV.limit.forEach((c) => assert.deepStrictEqual(core.hrLimit(c.surplus, c.allow, c.span, c.win), { cap: c.cap, rule: c.rule }));
});
test('Spielraum: normale Woche, Decke 10 h, früherster Beginn 11 h nach Feierabend', () => {
  const r = core.hrSolve(hrModel(), { win: '24w' }), d = r.days;
  assert.deepStrictEqual([d[0].start, d[0].net, d[0].end, d[0].cap, d[0].rule, d[0].capEnd], [480, 480, 1005, 600, 'day10', 1125]);
  assert.strictEqual(d[1].floor, 1005 + 660 - 1440); assert.strictEqual(d[5].net, 0); assert.strictEqual(d[6].floor, null, 'nach einem freien Tag gibt es keine Ruhezeit-Grenze');
  assert.ok(Math.abs(r.avg - 400) < 1); assert.strictEqual(r.thin, false); assert.ok(d.every((x) => !x.warn.length));
});
test('Spielraum: später Feierabend verschiebt den nächsten Beginn, Woche über 48 h', () => {
  const a = core.hrSolve(hrModel(), { win: '24w' }), b = core.hrSolve(hrModel(), { win: '24w', pins: { '2027-01-04': 1380 } });
  assert.deepStrictEqual([b.days[1].floor, b.days[1].start, b.days[1].moved], [600, 600, true]); assert.ok(b.days[0].warn.indexOf('day10') >= 0);
  assert.deepStrictEqual(core.hrDiff(a, b), [{ day: '2027-01-05', what: 'start', from: 480, to: 600, rule: 'rest' }, { day: '2027-01-09', what: 'week', from: 480, to: 480 - (b.days[0].net - 480), rule: 'week' }]);
  const pins = {}; ['04', '05', '06', '07'].forEach((x) => { pins['2027-01-' + x] = 1125; });
  const w = core.hrSolve(hrModel(), { win: '24w', pins }); assert.strictEqual(w.days[3].net, 600); assert.strictEqual(w.days[4].soft, 480); assert.strictEqual(w.days[4].cap, 600); assert.deepStrictEqual(w.days[4].warn, []);
  pins['2027-01-08'] = 1065; assert.deepStrictEqual(core.hrSolve(hrModel(), { win: '24w', pins }).days[4].warn, ['week']);
});
test('Spielraum: Schnitt ausgeschöpft, ein langer Tag senkt die Decke der folgenden', () => {
  // 9:36 h an fünf Tagen = genau 48 h je Woche
  const m = hrModel({}, (d, w) => w === 6 ? [0, 0, 's', 0] : w === 5 ? [0, 480, 'w', 0] : [576, 480, 'w', 1]);
  const a = core.hrSolve(m, { win: '24w' }); assert.ok(Math.abs(a.avg - 480) < 2);
  const b = core.hrSolve(m, { win: '24w', pins: { '2027-01-04': 1125, '2027-01-05': 1125, '2027-01-06': 1125 } });
  assert.ok(b.days[2].cap <= a.days[2].cap && b.days[3].cap < a.days[3].cap); assert.strictEqual(b.days[3].rule, 'avg'); assert.ok(core.hrDiff(a, b).some((x) => x.what === 'cap' && x.rule === 'avg'));
});
test('Spielraum: drückende Wochen nennen den Tag, an dem sie herausfallen', () => {
  const m = hrModel({}, (d, w) => { const hot = d >= '2026-09-07' && d < '2026-09-14'; return w === 6 ? [0, 0, 's', 0] : w === 5 ? [hot ? 300 : 0, 480, 'w', hot ? 1 : 0] : [hot ? 600 : 480, 480, 'w', 1]; });
  const hot = core.hrWeeks(m, '24w').filter((w) => w.over > 0); assert.deepStrictEqual(hot.map((w) => [w.monday, w.over, w.out]), [['2026-09-07', 420, '2027-02-28']]);
  assert.strictEqual(core.hrWindowStart('2027-02-28', '24w'), '2026-09-14'); assert.strictEqual(core.hrWindowStart('2027-02-27', '24w'), '2026-09-13');
  const six = core.hrWeeks(m, '6m').filter((w) => w.over > 0)[0]; assert.strictEqual(core.hrWindowStart(six.out, '6m'), '2026-09-14');
});
test('Spielraum: laufender Tag rechnet wie der Feierabend-Rechner', () => {
  const m = hrModel({ nowMin: 780 }); Object.assign(m.days[0], { state: 'running', start: 480, net: 270, pause: 30, blockStart: 540, worked: true });
  const d = core.hrSolve(m, { win: '24w' }).days[0]; assert.strictEqual(d.end, 780 + 210); assert.strictEqual(d.capEnd, 780 + 330 + 15);
  const p = core.hrSolve(m, { win: '24w', pins: { '2027-01-04': 1200 } }).days[0]; assert.strictEqual(p.net, 270 + 420 - 15); assert.deepStrictEqual(p.warn, ['day10']);
  const back = core.hrSolve(m, { win: '24w', pins: { '2027-01-04': 600 } }).days[0]; assert.strictEqual(back.net, 270, 'Gearbeitetes lässt sich nicht wegziehen');
  Object.assign(m.days[0], { state: 'done', end: 750 }); const e = core.hrSolve(m, { win: '24w' }).days[0]; assert.deepStrictEqual([e.net, e.end], [270, 750]); assert.strictEqual(e.capEnd, 780 + 330, 'die Lücke seit dem Ausstempeln zählt als Pause');
});
test('Spielraum: heute nicht eingestempelt, üblicher Feierabend vorbei', () => {
  const d = core.hrSolve(hrModel({ nowMin: 1100 }), { win: '24w' }).days[0]; assert.deepStrictEqual([d.net, d.start], [0, 1100]);
  assert.strictEqual(core.hrSolve(hrModel({ nowMin: 970 }), { win: '24w' }).days[0].net, 0, 'am Nachmittag wird kein Arbeitstag bis in die Nacht erfunden');
  assert.strictEqual(core.hrSolve(hrModel({ nowMin: 602 }), { win: '24w' }).days[0].start, 605);
});
test('Spielraum: Zeitumstellung, Ruhezeit und Uhrzeit', () => {
  const spring = { len: 1380, dst: { at: 120, by: 60 } }, fall = { len: 1500, dst: { at: 180, by: -60 } }, norm = { len: 1440, dst: null };
  assert.strictEqual(core.hrWall(spring, 420), 480); assert.strictEqual(core.hrElapsed(spring, 480), 420); assert.strictEqual(core.hrElapsed(spring, 150), 120); assert.strictEqual(core.hrWall(spring, 1380), 1440);
  assert.strictEqual(core.hrWall(fall, 540), 480); assert.strictEqual(core.hrElapsed(fall, 480), 540); assert.strictEqual(core.hrElapsed(norm, 1500), 1500); assert.strictEqual(core.hrWall(fall, 1560), 1500);
  // Feierabend Samstag 22:00, Sonntag wird umgestellt: 11 h später ist es im Frühjahr 10:00 Uhr
  const m = hrModel(); m.days[6] = Object.assign({}, m.days[6], spring, { soll: 300 });
  const d = core.hrSolve(m, { win: '24w', pins: { '2027-01-09': 1320 } }).days[6]; assert.strictEqual(d.floor, 540); assert.strictEqual(core.hrWall(d.d, d.floor), 600);
});
test('Spielraum: wenige Daten begrenzen nichts, leeres Konto stürzt nicht ab', () => {
  const few = hrModel({ first: '2026-12-21' }, (d, w) => d < '2026-12-21' ? [0, 0, 'x', 0] : w === 6 ? [0, 0, 's', 0] : [600, 480, 'w', 1]);
  const r = core.hrSolve(few, { win: '24w' }); assert.strictEqual(r.thin, true); assert.strictEqual(r.days[1].cap, 600);
  const none = core.hrSolve(hrModel({ first: null }, () => [0, 0, 'x', 0]), { win: '6m' }); assert.strictEqual(none.avg, null); assert.strictEqual(none.thin, true); assert.deepStrictEqual(core.hrWeeks(hrModel({ first: null }, () => [0, 0, 'x', 0]), '24w'), []);
});
test('Spielraum: Ersatzruhetag für Sonntag (2 Wochen) und Feiertag (8 Wochen)', () => {
  const six = (d, w) => w === 6 ? [d === '2026-12-27' ? 300 : 0, 0, 's', d === '2026-12-27' ? 1 : 0] : d === '2026-12-25' ? [300, 0, 'h', 1] : [480, 480, 'w', 1];
  const m = hrModel({}, six); m.days.forEach((d) => { if (d.kind === 'off') { d.soll = 480; } });
  let u = core.hrDuties(m, core.hrSolve(m, { win: '24w' })); assert.deepStrictEqual(u.map((x) => [x.day, x.status, x.until]), [['2026-12-25', 'due', '2027-02-18'], ['2026-12-27', 'due', '2027-01-09']]);
  // ein freier Tag reicht nur für eine Pflicht, die dringendere zuerst
  u = core.hrDuties(m, core.hrSolve(m, { win: '24w', pins: { '2027-01-08': 0 } })); assert.deepStrictEqual(u.map((x) => x.free), [null, '2027-01-08']);
  const late = hrModel({}, (d, w) => w === 6 ? [d === '2026-12-20' ? 300 : 0, 0, 's', d === '2026-12-20' ? 1 : 0] : [480, 480, 'w', 1]); assert.strictEqual(core.hrDuties(late, core.hrSolve(late, { win: '24w' }))[0].status, 'missed');
  const sat = hrModel(); const s = core.hrDuties(sat, core.hrSolve(sat, { win: '24w', pins: { '2027-01-10': 840 } })); assert.deepStrictEqual(s.map((x) => [x.day, x.status, x.plan]), [['2027-01-10', 'ok', true]]);
});

/* ---- 0.8: Wunschfeierabend ---- */
const elDay = (i, extra) => Object.assign({ day: core.addDays('2026-12-28', i), kind: i < 5 ? 'work' : 'off', label: null, soll: i < 5 ? 480 : 0, state: 'open', net: 0, start: null, end: null, pause: 0, usualStart: 480, usualPause: 30, usualSource: 'weekday' }, extra || {});
const elWeek = (days) => ({ today: '2026-12-27', nowMin: 600, prevEndMin: null, days: days || [0, 1, 2, 3, 4, 5, 6].map((i) => elDay(i)) });
const EL = { earliest: 420, latest: 1140, cap: 600 };
const elOpt = (pins, more) => Object.assign({ pins: pins || {} }, EL, more || {});
test('Elastisch: ohne Wunsch ist jeder Tag der übliche', () => {
  const r = core.elasticSolve(elWeek(), elOpt());
  assert.deepStrictEqual(r.days.slice(0, 5).map((d) => [d.start, d.end, d.net, d.pause]), Array(5).fill([480, 990, 480, 30]));
  assert.deepStrictEqual([r.goal, r.total, r.short, r.over], [2400, 2400, 0, 0]);
});
test('Elastisch: früher gehen verteilt sich gleichmäßig auf die anderen Tage', () => {
  const r = core.elasticSolve(elWeek(), elOpt({ '2026-12-31': { end: 840 } }));
  assert.strictEqual(r.days[3].net, 360); assert.strictEqual(r.days[3].pause, 0);
  assert.strictEqual(r.total, 2400); assert.strictEqual(r.short, 0);
  const others = [0, 1, 2, 4].map((i) => r.days[i].net - 480);
  assert.strictEqual(others.reduce((a, b) => a + b), 120); assert.ok(Math.max(...others) - Math.min(...others) <= 5, String(others));
});
test('Elastisch: über 9 h kommen 45 min Pause dazu, über 10 h nie, der Rest wird ehrlich ausgewiesen', () => {
  const r = core.elasticSolve(elWeek(), elOpt({ '2026-12-31': { off: true }, '2027-01-01': { off: true } }));
  r.days.slice(0, 3).forEach((d) => { assert.strictEqual(d.net, 600); assert.strictEqual(d.pause, 45); assert.strictEqual(d.end - d.start, 645); });
  assert.deepStrictEqual([r.total, r.short], [1800, 600]);
});
test('Elastisch: enges Fenster verschiebt den Beginn nach vorn und überschreitet es nie', () => {
  const r = core.elasticSolve(elWeek(), elOpt({ '2026-12-31': { off: true } }, { latest: 1020 }));
  r.days.slice(0, 3).forEach((d) => { assert.ok(d.start >= 420 && d.end <= 1020, JSON.stringify(d)); assert.ok(d.start < 480); });
  assert.strictEqual(r.total + r.short, 2400);
});
test('Elastisch: gebuchte Tage zählen, Überstunden verkürzen den Rest', () => {
  const days = [0, 1, 2, 3, 4, 5, 6].map((i) => elDay(i, i < 2 ? { state: 'done', net: 570, start: 420, end: 1035, pause: 45 } : {}));
  const r = core.elasticSolve(Object.assign(elWeek(days), { today: '2026-12-30', nowMin: 420 }), elOpt());
  assert.deepStrictEqual(r.days.slice(0, 2).map((d) => d.status), ['done', 'done']);
  assert.deepStrictEqual(r.days.slice(2, 5).map((d) => d.net), [420, 420, 420]); assert.strictEqual(r.total, 2400);
});
test('Elastisch: laufender Tag behält Beginn und geleistete Zeit', () => {
  const days = [0, 1, 2, 3, 4, 5, 6].map((i) => elDay(i, i === 0 ? { state: 'running', net: 500, start: 450, pause: 40 } : {}));
  const r = core.elasticSolve(Object.assign(elWeek(days), { today: '2026-12-28', nowMin: 990 }), elOpt({ '2026-12-28': { end: 600 } }));
  const d = r.days[0]; assert.strictEqual(d.start, 450); assert.ok(d.end >= 990); assert.ok(d.net >= 500); assert.ok(d.pause >= 40);
});
test('Elastisch: Zeitkonto übernimmt, Ruhezeit zum Vortag wird eingehalten', () => {
  const a = core.elasticSolve(elWeek(), elOpt({ '2026-12-31': { off: true } }, { take: 480 }));
  assert.deepStrictEqual([a.target, a.total, a.short], [1920, 1920, 0]); assert.ok(a.days.filter((d) => d.status === 'flex').every((d) => d.net === 480));
  const b = core.elasticSolve(Object.assign(elWeek(), { prevEndMin: -60 }), elOpt());
  assert.ok(b.days[0].start + 60 >= 660, 'Montag erst 11 h nach 23:00');
  const c = core.elasticSolve(elWeek(), elOpt({ '2026-12-28': { end: 1380 }, '2026-12-29': { start: 420 } }));
  assert.deepStrictEqual(c.days[1].warn, ['rest']);
});
test('Elastisch: Zufallswochen halten immer alle Grenzen', () => {
  let seed = 7; const rnd = (n) => { seed = (seed * 16807) % 2147483647; return seed % n; };
  for (let k = 0; k < 600; k++) {
    const days = [0, 1, 2, 3, 4, 5, 6].map((i) => elDay(i, { soll: i < 5 ? 240 + rnd(5) * 60 : 0, usualStart: 360 + rnd(48) * 5, usualPause: rnd(3) * 30 }));
    const pins = {}; if (rnd(2)) pins[days[rnd(5)].day] = { off: true }; if (rnd(2)) pins[days[rnd(5)].day] = { end: 600 + rnd(120) * 5 };
    const o = { earliest: 300 + rnd(8) * 30, latest: 900 + rnd(18) * 30, cap: [480, 540, 600][rnd(3)], pins };
    const r = core.elasticSolve(elWeek(days), o);
    const latest = Math.min(o.latest, o.earliest + 780);
    r.days.forEach((d, i) => {
      if (d.status !== 'flex') return;
      assert.ok(d.net <= o.cap && d.net >= 0, 'cap ' + k);
      assert.ok(d.pause >= (d.net > 540 ? 45 : d.net > 360 ? 30 : 0), 'Pause ' + k);
      assert.strictEqual(d.end - d.start, d.net + d.pause);
      assert.ok(d.net === 0 || (d.start >= o.earliest && d.end <= latest), 'Fenster ' + k + JSON.stringify(d));
      const p = r.days[i - 1]; if (p && p.status === 'flex' && p.net && d.net) assert.ok(d.start + 1440 - p.end >= 660, 'Ruhe ' + k);
    });
    assert.strictEqual(r.total - r.target, r.over - r.short);
  }
});

/* ---- 0.9: Lebenszeit-Uhr ---- */
const lcDay = (day, a, b) => ({ day, blocks: [[a, b]] });
const lcEnd = { type: 'end', time: 1020, days: 31, travel: 0 };
test('Lebenszeit: leer, ein Tag, genau auf die Minute', () => {
  const e = core.lifeStats([], lcEnd); assert.deepStrictEqual([e.n, e.rate, e.streak, e.better, e.misses], [0, null, 0, null, []]);
  const one = core.lifeStats([lcDay('2026-12-28', 480, 1020)], lcEnd); assert.deepStrictEqual([one.n, one.kept, one.rate], [1, 1, 100]);
  assert.deepStrictEqual(core.lifeJudge(lcDay('2026-12-28', 480, 1021), lcEnd), { ok: false, over: 1 });
  assert.strictEqual(core.lifeJudge(lcDay('2027-01-02', 480, 1200), lcEnd), null, 'Samstag zählt nicht');
});
test('Lebenszeit: Wegzeit, Arbeitsbeginn, Nachtschicht', () => {
  assert.strictEqual(core.lifeJudge(lcDay('2026-12-28', 480, 1000), Object.assign({}, lcEnd, { travel: 30 })).over, 10);
  const p = { type: 'start', time: 510, days: 127, travel: 15 };
  assert.deepStrictEqual(core.lifeJudge(lcDay('2026-12-28', 500, 900), p), { ok: false, over: 25 });
  assert.strictEqual(core.lifeJudge(lcDay('2026-12-28', 525, 900), p).ok, true);
  assert.strictEqual(core.lifeJudge(lcDay('2026-12-28', 1320, 1800), lcEnd).over, 780);
});
test('Lebenszeit: Serie, Fehltage neueste zuerst, nie 100 % bei einem Fehltag', () => {
  const days = []; for (let i = 0; i < 280; i++) days.push(lcDay(core.addDays('2026-03-02', i), 480, i === 0 ? 1100 : 1000));
  const r = core.lifeStats(days, lcEnd); assert.strictEqual(r.rate, 99); assert.strictEqual(r.streak, r.n - 1); assert.strictEqual(r.misses[0].day, '2026-03-02');
});
test('Lebenszeit: früherer Beginn deckt 9 von 10 Tagen, sonst kein Vorschlag', () => {
  const days = []; for (let i = 0; i < 10; i++) days.push(lcDay(core.addDays('2026-12-07', i < 5 ? i : i + 2), 540, 1050 + (i === 9 ? 300 : i)));
  const r = core.lifeStats(days, lcEnd); assert.strictEqual(r.kept, 0); assert.deepStrictEqual(r.better, { start: 500, kept: 9 });
  assert.ok(r.better.start + (days[8].blocks[0][1] - 540) <= 1020);
  assert.strictEqual(core.lifeStats(days, { type: 'start', time: 600, days: 31, travel: 0 }).better, null);
});
test('Lebenszeit: Drift nur mit genug Daten, Wochentage ab 3 Buchungen', () => {
  assert.strictEqual(core.lifeDrift([lcDay('2026-12-28', 480, 1000)], '2027-01-05'), null);
  const days = []; for (let i = 84; i >= 1; i--) { const d = core.addDays('2027-01-10', -i); if (core.dow(d) < 5) days.push(lcDay(d, 480, i <= 28 ? 1040 : 1000)); }
  const r = core.lifeDrift(days, '2027-01-10'); assert.deepStrictEqual([r.diffEnd, r.diffStart, r.end], [40, 0, 1040]);
  const w = core.lifeWeekdays(days.slice(0, 2).concat(days.slice(5, 6)));
  assert.strictEqual(w.length, 7); assert.ok(w.every((x) => x.n >= 3 || x.first === null));
  assert.strictEqual(core.median([]), null); assert.strictEqual(core.median([5, 1]), 3);
});
test('Lebenszeit: Zifferblatt – 0 Uhr oben, 6 Uhr rechts, große Bögen', () => {
  assert.deepStrictEqual(core.dialPoint(0, 100, 200), [200, 100]); assert.deepStrictEqual(core.dialPoint(360, 100, 200), [300, 200]);
  assert.strictEqual(core.dialArc(600, 600, 100, 200), ''); assert.ok(core.dialArc(0, 900, 100, 200).includes(' 0 1 1 ')); assert.ok(core.dialArc(1320, 1800, 100, 200).includes(' 0 0 1 '));
});

/* ---- 0.13: Spurensuche ---- */
const tr = (m, label) => [m, 'file', label || 'a.odt', 1, 1];
const dtDay = (o) => Object.assign({ day: '2026-12-21', kind: 'work', tracked: true, entries: [], traces: [], events: [] }, o);
const dtO = { today: '2026-12-30' };
const dtEntry = (s, e, pause) => ({ id: 7, startMin: s, endMin: e, pauseMin: pause || 0, pending: false });
test('Spurensuche: leer, eine Spur, zu kurz – nie geraten', () => {
  assert.deepStrictEqual([core.detect(dtDay(), dtO).verdict, core.detect(dtDay(), dtO).proposal], ['quiet', null]);
  assert.strictEqual(core.detect(dtDay({ traces: [tr(500)] }), dtO).verdict, 'thin');
  assert.strictEqual(core.detect(dtDay({ traces: [tr(500), tr(510), tr(520)] }), dtO).proposal, null);
  assert.strictEqual(core.detect(dtDay({ kind: 'absence', traces: [tr(500), tr(600), tr(700)] }), dtO).verdict, 'free');
  assert.strictEqual(core.detect(dtDay({ tracked: false, traces: [tr(500), tr(600), tr(700)] }), dtO).verdict, 'thin');
});
test('Spurensuche: fehlender Tag mit Mittagspause und Nachzügler', () => {
  const r = core.detect(dtDay({ traces: [492, 540, 600, 655, 717, 775, 840, 900, 960, 1031, 1410].map((m) => tr(m)) }), dtO);
  assert.strictEqual(r.verdict, 'missing');
  assert.deepStrictEqual([r.proposal.start, r.proposal.end, r.proposal.pause, r.proposal.mode], [490, 1035, 65, 'add']);
  assert.strictEqual(r.proposal.net, 1035 - 490 - 65);
  assert.strictEqual(r.sessions.length, 2, 'die späte Spur ist eine eigene Phase');
});
test('Spurensuche: gesetzliche Pause, abgewählte Spuren, Termine nur auf Wunsch', () => {
  const d = dtDay({ traces: [480, 580, 690, 710, 800, 900, 1000].map((m) => tr(m)) });
  assert.strictEqual(core.detect(d, dtO).proposal.pause, 90, 'stille Zeit über Mittag zählt');
  const ig = { [core.traceKey(d.traces[6])]: true };
  assert.strictEqual(core.detect(d, { today: '2026-12-30', ignored: ig }).proposal.end, 900);
  const e = dtDay({ events: [[540, 960, 'Kunde']] });
  assert.strictEqual(core.detect(e, dtO).verdict, 'quiet');
  assert.strictEqual(core.detect(dtDay({ traces: [tr(535), tr(545), tr(970)], events: e.events }), { today: '2026-12-30', events: true }).proposal.end, 970);
});
test('Spurensuche: offene Buchung endet bei der letzten zusammenhängenden Spur', () => {
  const d = dtDay({ entries: [dtEntry(480, null)], traces: [tr(600), tr(700), tr(810), tr(930), tr(1047), tr(1400)] });
  const r = core.detect(d, dtO);
  assert.deepStrictEqual([r.verdict, r.proposal.start, r.proposal.end, r.proposal.mode], ['open', 480, 1050, 'correction']);
  assert.strictEqual(core.detect(dtDay({ entries: [dtEntry(480, null)] }), dtO).proposal, null);
});
test('Spurensuche: Spuren nach dem Ausstempeln – ändern bis 7 Tage, sonst Korrektur', () => {
  const traces = [tr(600), tr(1025), tr(1080), tr(1150)];
  const old = core.detect(dtDay({ entries: [dtEntry(480, 1020, 30)], traces }), dtO);
  assert.deepStrictEqual([old.verdict, old.outside.length, old.proposal.start, old.proposal.end, old.proposal.mode], ['short', 2, 480, 1150, 'correction']);
  assert.strictEqual(core.detect(dtDay({ day: '2026-12-28', entries: [dtEntry(480, 1020, 30)], traces }), dtO).proposal.mode, 'edit');
  assert.strictEqual(core.detect(dtDay({ entries: [dtEntry(480, 1020, 30)], traces: [tr(600), tr(1029)] }), dtO).verdict, 'ok', '10 Minuten Kulanz');
  assert.strictEqual(core.detect(dtDay({ entries: [dtEntry(480, 1020, 30)], traces: [tr(1380)] }), dtO).proposal, null, 'weit weg: kein Vorschlag');
  const two = core.detect(dtDay({ entries: [dtEntry(480, 700), dtEntry(760, 1020)], traces }), dtO);
  assert.deepStrictEqual([two.verdict, two.proposal], ['short', null]);
});
test('Spurensuche: Stille nach dem Ausstempeln ist Pause, nicht Arbeit', () => {
  const r = core.detect(dtDay({ entries: [dtEntry(480, 1020, 30)], traces: [tr(1100), tr(1180)] }), dtO);
  assert.deepStrictEqual([r.proposal.end, r.proposal.pause, r.proposal.net], [1180, 110, 590]);
});
test('Spurensuche: offene frühere Buchung sperrt spätere Tage', () => {
  const open = dtDay({ day: '2026-12-17', entries: [dtEntry(480, null)] });
  const later = dtDay({ day: '2026-12-22', traces: [480, 560, 660].map((m) => tr(m)) });
  assert.strictEqual(core.detOpenDay([open, later]), '2026-12-17');
  assert.strictEqual(core.detOpenDay([later]), null);
  assert.strictEqual(core.detect(later, { today: '2026-12-30', openDay: '2026-12-17' }).blocked, '2026-12-17');
  assert.strictEqual(core.detect(later, dtO).blocked, undefined);
});
test('Spurensuche: Fallliste über Jahreswechsel und Zeitumstellung', () => {
  const full = [480, 560, 660].map((m) => tr(m));
  const list = core.detCases([dtDay({ day: '2026-12-31', traces: full }), dtDay({ day: '2027-01-01', kind: 'holiday', traces: full }), dtDay({ day: '2027-03-29', traces: full })], { today: '2027-04-02' });
  assert.deepStrictEqual(list.map((c) => c.day.day), ['2026-12-31', '2027-03-29']);
  const pending = dtDay({ entries: [Object.assign(dtEntry(480, null), { pending: true })], traces: full });
  assert.deepStrictEqual(core.detCases([pending], { today: '2027-04-02' }), []);
});

/* ---- Zeit ---- */
test('Dauerformate', () => {
  assert.strictEqual(core.fmtHM(450), '7 h 30 min'); assert.strictEqual(core.fmtClockDur(65), '1:05'); assert.strictEqual(core.fmtH(450, 'de'), '7,5 h'); assert.strictEqual(core.fmtH(450, 'en'), '7.5 h');
  assert.strictEqual(core.fmtSignedHM(-30), '−0:30 h'); assert.strictEqual(core.fmtSignedHM(95), '+1:35 h'); assert.strictEqual(core.fmtSignedHM(0), '0:00 h');
  assert.strictEqual(core.fmtStopwatch(3725), '01:02:05');
});
test('Pause/Arbeitsblock: Dauer, Schwellen, Serveruhr', () => {
  const T0 = Date.parse('2026-11-19T05:14:00Z'), at = (min) => T0 + min * 60000;
  const pause = { state: 'pause', since: '2026-11-19T04:00:00Z', pauseSince: '2026-11-19T05:14:00Z' };
  const a = core.stateInfo(pause, at(347) + 48000, 0);
  assert.strictEqual(a.min, 347); assert.strictEqual(a.sec, 347 * 60 + 48); assert.strictEqual(a.ref, pause.pauseSince, 'Pause zählt ab pauseSince, nicht ab Blockbeginn');
  assert.strictEqual(core.fmtHM(a.min), '5 h 47 min'); assert.strictEqual(core.fmtStopwatch(a.sec), '05:47:48'); assert.strictEqual(a.warn, 'pause');
  assert.strictEqual(core.stateInfo(pause, at(90), 0).warn, null, '90 min ist noch normal'); assert.strictEqual(core.stateInfo(pause, at(91), 0).warn, 'pause');
  assert.strictEqual(core.LONG_PAUSE_MIN, 90); assert.strictEqual(core.LONG_WORK_MIN, 720);
  const work = { state: 'working', since: '2026-11-19T05:14:00Z', pauseSince: null };
  assert.strictEqual(core.stateInfo(work, at(252), 0).min, 252); assert.strictEqual(core.stateInfo(work, at(252), 0).warn, null);
  assert.strictEqual(core.stateInfo(work, at(719), 0).warn, null); assert.strictEqual(core.stateInfo(work, at(720), 0).warn, 'work');
  // Geräteuhr 5 min nachgehend: Serveruhr korrigiert
  const skew = core.skewOf('2026-11-19T05:19:00Z', Date.parse('2026-11-19T05:14:00Z')); assert.strictEqual(skew, 300000);
  assert.strictEqual(core.stateInfo(work, at(10), skew).min, 15); assert.strictEqual(core.skewOf(null, 5), 0); assert.strictEqual(core.skewOf('x', 5), 0);
  // Uhr vor dem Beginn (negativer Versatz) und fehlende Daten werden nie negativ
  assert.strictEqual(core.stateInfo(work, at(-5), 0).min, 0); assert.strictEqual(core.stateInfo({ state: 'pause', pauseSince: null }, at(5), 0).min, null);
  assert.strictEqual(core.stateInfo({ state: 'done', since: work.since }, at(5), 0).warn, null); assert.strictEqual(core.stateInfo(null, 0, 0).state, 'none');
});
test('Pause/Arbeitsblock: i18n-Schlüssel de/en/it', () => {
  ['go_work_dur', 'go_pause_dur', 'ring_pause', 'warn_pause_long', 'warn_work_long', 'act_resume_now', 'act_out_now', 'corr_fix', 'corr_fix_hint'].forEach((k) => ['de', 'en', 'it'].forEach((l) => assert.ok(i18n.dict[l][k], l + ':' + k)));
  ['go_work_dur', 'go_pause_dur'].forEach((k) => ['de', 'en', 'it'].forEach((l) => assert.ok(/\{time\}/.test(i18n.dict[l][k]) && /\{dur\}/.test(i18n.dict[l][k]), l + ':' + k)));
  assert.strictEqual(i18n.dict.de.warn_pause_long, 'Diese Pause ist ungewöhnlich lang. Hast du vergessen weiterzumachen oder auszustempeln?');
  assert.strictEqual(i18n.dict.de.warn_work_long, 'Du arbeitest seit über 12 Stunden – hast du vergessen auszustempeln?');
});
test('Statuszeile: Pause und Arbeit im Format "seit hh:mm Uhr · h min"', () => {
  i18n.setLang('de');
  assert.strictEqual(i18n.t('go_pause_dur', { time: '06:14', dur: core.fmtHM(347) }), 'In Pause seit 06:14 Uhr · 5 h 47 min');
  assert.strictEqual(i18n.t('go_work_dur', { time: '06:14', dur: core.fmtHM(252) }), 'Arbeitet seit 06:14 Uhr · 4 h 12 min');
  assert.strictEqual(i18n.dict.de.ring_pause, 'Pausendauer');
});
test('parseClock/clockOf/localToIso', () => {
  assert.strictEqual(core.parseClock('08:05'), 485); assert.strictEqual(core.parseClock('24:00'), null); assert.strictEqual(core.parseClock('8:5'), null); assert.strictEqual(core.clockOf(485), '08:05');
  assert.ok(/^2026-11-17T/.test(core.localToIso('2026-11-17', '08:00')));
});
test('Datum: Wochen, Monate, ISO-KW', () => {
  assert.strictEqual(core.monday('2026-11-18'), '2026-11-16'); assert.strictEqual(core.dow('2026-11-22'), 6); assert.strictEqual(core.addDays('2026-12-31', 1), '2027-01-01');
  assert.deepStrictEqual(core.isoWeek('2026-11-17'), { year: 2026, week: 47 }); assert.deepStrictEqual(core.isoWeek('2027-01-01'), { year: 2026, week: 53 }); assert.deepStrictEqual(core.isoWeek('2024-12-30'), { year: 2025, week: 1 });
  assert.strictEqual(core.addMonths('2026-12', 1), '2027-01'); assert.strictEqual(core.addMonths('2026-01', -1), '2025-12'); assert.strictEqual(core.daysInMonth('2024-02'), 29);
  assert.strictEqual(core.parseDay('2026-02-30'), null); assert.strictEqual(core.rangeDays('2026-11-01', '2026-11-03').length, 3);
  const g = core.monthGrid('2026-11'); assert.strictEqual(g[0][6], '2026-11-01'); assert.ok(g.every((w) => w.length === 7));
});
test('Netto/Live-Zähler', () => {
  assert.strictEqual(core.entryMinutes({ start: '2026-11-17T07:00:00Z', end: '2026-11-17T15:30:00Z', pauseMin: 30 }), 480);
  assert.strictEqual(core.liveNet(100, 'working', 0, 5 * 60000 + 100), 105); assert.strictEqual(core.liveNet(100, 'pause', 0, 9e9), 100);
});
test('Intl-Formate', () => { assert.strictEqual(core.clockTz('2026-11-17T07:02:00Z', 'Europe/Berlin'), '08:02'); assert.ok(/November/.test(core.fmtMonth('2026-11', 'de'))); assert.ok(/novembre/.test(core.fmtMonth('2026-11', 'it'))); });

/* ---- Charts ---- */
test('Chart: Ring-Geometrie und Grenzstufen', () => {
  const g = core.ringGeometry(50, 0.5); assert.ok(Math.abs(g.dash - Math.PI * 50) < 1e-9); assert.strictEqual(core.ringGeometry(50, 3).dash, g.circumference);
  assert.strictEqual(core.limitLevel(500, 600, 570), 'ok'); assert.strictEqual(core.limitLevel(580, 600, 570), 'warn'); assert.strictEqual(core.limitLevel(601, 600, 570), 'bad'); assert.strictEqual(core.ratio(5, 0), 0);
});
test('Chart: Balkenlayout', () => {
  const L = core.barLayout([{ value: 480 }, { value: 0 }, { value: 700 }], 300, 200, { minMax: 600 });
  assert.strictEqual(L.top, 720); assert.strictEqual(L.bars[1].h, 0); assert.ok(L.bars[2].h > L.bars[0].h); assert.ok(L.bars.every((b) => b.x >= L.padL && b.x + b.w <= 300));
  assert.ok(Math.abs(L.y(0) - (L.padT + L.ih)) < 1e-9); assert.strictEqual(core.niceMax(10, 120), 240);
});
test('Chart: Liniendiagramm', () => {
  const L = core.lineLayout([{ value: -300 }, { value: 0 }, { value: 600 }], 400, 200); assert.strictEqual(L.pts.length, 3); assert.ok(L.pts[2].y < L.pts[0].y); assert.ok(/^M/.test(L.d)); assert.ok(L.zeroY > L.pts[2].y && L.zeroY < L.pts[0].y);
  assert.ok(core.lineLayout([], 100, 100).pts.length === 0);
});
test('Chart: Timeline/Heatmap', () => {
  const t = core.timelineSegments([{ startMin: 450, endMin: 720 }, { startMin: 750, endMin: 1200, open: true }]); assert.strictEqual(t.lo, 360); assert.strictEqual(t.hi, 1320); assert.ok(t.segs[1].open && t.segs[1].left > t.segs[0].left);
  assert.strictEqual(core.heatLevel(0), 0); assert.strictEqual(core.heatLevel(480), 4); assert.strictEqual(core.heatLevel(650), 5); assert.strictEqual(core.heatLevel(100), 1);
});

/* ---- QR-Text ---- */
const CODE = '29123456.8f3c1a2b9d4e5f60';
test('QR: Punch-URL, nackter Code, Pair-URL', () => {
  assert.deepStrictEqual(core.parseScanText('https://cloud.example.org/apps/timeguardian/s/' + CODE), { kind: 'punch', code: CODE });
  assert.deepStrictEqual(core.parseScanText('https://cloud.example.org/index.php/apps/timeguardian/s/' + CODE + '?x=1'), { kind: 'punch', code: CODE });
  assert.deepStrictEqual(core.parseScanText('  ' + CODE + ' '), { kind: 'punch', code: CODE });
  const tok = 'a'.repeat(64); assert.deepStrictEqual(core.parseScanText('https://c.example/apps/timeguardian/pair/' + tok), { kind: 'pair', token: tok });
});
test('QR: fremde/ungültige Texte werden abgelehnt', () => {
  ['https://evil.example/login', 'javascript:alert(1)', '', '12345', 'https://c.example/apps/timeguardian/s/x', 'https://c.example/apps/timeguardian/pair/short', 'a'.repeat(700), null, 42, 'https://c.example/apps/files/s/' + CODE].forEach((x) => assert.strictEqual(core.parseScanText(x), null, String(x).slice(0, 30)));
});

/* ---- Regelvorschau ---- */
test('Regelvorschau', () => {
  const r = (b, pe, d) => core.previewRules(b, pe, d == null ? 1 : d).map((x) => x.rule).join();
  assert.strictEqual(r([{ startMin: 480, endMin: 990, pauseMin: 30 }]), '');
  assert.strictEqual(r([{ startMin: 480, endMin: 1200, pauseMin: 45 }]), 'DAY10');
  assert.strictEqual(r([{ startMin: 480, endMin: 1000, pauseMin: 30 }]), 'DAY8');
  assert.strictEqual(r([{ startMin: 480, endMin: 960, pauseMin: 10 }]), 'DAY8,BREAK30'.replace('DAY8,', ''));
  assert.strictEqual(r([{ startMin: 480, endMin: 1100, pauseMin: 30 }]), 'DAY8,BREAK45');
  assert.strictEqual(r([{ startMin: 480, endMin: 700, pauseMin: 0 }, { startMin: 760, endMin: 1000, pauseMin: 0 }]), '');
  assert.strictEqual(r([{ startMin: 420, endMin: 600, pauseMin: 0 }], -200), 'REST11');
  assert.strictEqual(r([{ startMin: 480, endMin: 600, pauseMin: 0 }], null, 6), 'SUN');
  assert.ok(core.blocksOverlap({ startMin: 100, endMin: 200 }, [{ startMin: 150, endMin: 300 }])); assert.ok(!core.blocksOverlap({ startMin: 100, endMin: 150 }, [{ startMin: 150, endMin: 300 }]));
});
test('Sonstiges: Initialen, clampStr', () => { assert.strictEqual(core.initials('Anna Maria Weber'), 'AW'); assert.strictEqual(core.initials(''), '?'); assert.strictEqual(core.clampStr('abcdef', 3), 'abc'); });


/* ---- PWA / Boot ---- */
const boot = require('../../js/tg-boot.js');
test('Boot: Plattform-Erkennung iPhone/iPad/Android/Desktop', () => {
  const ipSafari = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';
  const ipChrome = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/120.0 Mobile/15E148 Safari/604.1';
  const android = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Mobile Safari/537.36';
  const mac = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Safari/605.1.15';
  assert.deepStrictEqual([boot.detect(ipSafari, 'iPhone', 5).ios, boot.detect(ipSafari, 'iPhone', 5).safari], [true, true]);
  assert.deepStrictEqual([boot.detect(ipChrome, 'iPhone', 5).ios, boot.detect(ipChrome, 'iPhone', 5).safari], [true, false]);
  assert.strictEqual(boot.detect(mac, 'MacIntel', 5).ios, true, 'iPadOS gibt sich als Mac aus');
  assert.strictEqual(boot.detect(mac, 'MacIntel', 0).ios, false);
  const a = boot.detect(android, 'Linux armv8l', 5); assert.deepStrictEqual([a.android, a.chromium, a.ios, a.safari], [true, true, false, false]);
  assert.deepStrictEqual(boot.detect('', '', 0), { ios: false, android: false, safari: false, chromium: false, mobile: false });
});
test('Boot: fremde Manifest-Links werden entfernt, unseres steht genau einmal im Head', () => {
  // minimales DOM, nur was fixManifest braucht
  const mk = (rel, href, parent) => ({ rel, href, parentNode: parent, getAttribute: (k) => (k === 'href' ? href : rel) });
  const head = { children: [], querySelector: () => null, querySelectorAll: () => [], appendChild(n) { n.parentNode = head; head.children.push(n); }, removeChild(n) { head.children.splice(head.children.indexOf(n), 1); n.parentNode = null; } };
  const body = { children: [], removeChild(n) { body.children.splice(body.children.indexOf(n), 1); n.parentNode = null; } };
  const foreign = mk('manifest', '/apps/theming/manifest/timeguardian?v=1', head); head.children.push(foreign);
  const inBody = mk('manifest', '/apps/timeguardian/manifest', body); body.children.push(inBody);
  const el = { getAttribute: (k) => (k === 'data-manifest' ? '/apps/timeguardian/manifest' : null) };
  const doc = { head, readyState: 'complete', addEventListener() {}, documentElement: {}, getElementById: () => el, querySelectorAll: () => head.children.concat(body.children).filter((n) => n.rel === 'manifest'),
    createElement: () => { const o = { attrs: {}, parentNode: null, setAttribute(k, v) { o.attrs[k] = v; if (k === 'rel') { o.rel = v; } if (k === 'href') { o.href = v; } }, getAttribute: (k) => o.attrs[k] }; return o; } };
  const src = fs.readFileSync(path.join(JS, 'tg-boot.js'), 'utf8');
  const sandbox = { document: doc, URL, navigator: {}, location: { href: 'https://c.example/apps/timeguardian/go', pathname: '/apps/timeguardian/go' }, addEventListener() {}, localStorage: {} };
  sandbox.self = sandbox; sandbox.window = sandbox;
  new Function('self', 'module', src).call(sandbox, sandbox, undefined);
  const links = head.children.filter((n) => n.rel === 'manifest');
  assert.strictEqual(links.length, 1); assert.strictEqual(links[0].href, '/apps/timeguardian/manifest'); assert.strictEqual(body.children.length, 0);
  assert.strictEqual(sandbox.TG.pwa.fixManifest(), 0, 'zweiter Lauf ändert nichts');
});
test('Service-Worker: keine Navigation, keine Offline-Seite, kein API-Zugriff', () => {
  const sw = fs.readFileSync(path.join(JS, 'tg-sw.js'), 'utf8');
  assert.ok(!/offlinePage|<!doctype|Offline/i.test(sw.replace(/\/\*[\s\S]*?\*\//g, '').replace(/\/\/.*$/gm, '')), 'keine Offline-Seite');
  assert.ok(/req\.mode === 'navigate'\) \{ return; \}/.test(sw)); assert.ok(sw.includes("'/api/'")); assert.ok(/tg-shell-v([2-9]|\d\d)/.test(sw));
});
test('Seiten: keine Inline-Skripte, Daten nie per innerHTML', () => {
  fs.readdirSync(path.join(__dirname, '../../templates')).forEach((f) => assert.ok(!/<script/i.test(fs.readFileSync(path.join(__dirname, '../../templates', f), 'utf8')), f));
  sources.forEach((s, i) => assert.ok(!/\.innerHTML\s*=/.test(s), 'innerHTML in Quelle ' + i));
});
test('i18n: Benennung je Sprache', () => {
  assert.strictEqual(i18n.dict.de.app_name, 'Zeit-Wächter'); assert.strictEqual(i18n.dict.en.app_name, 'TimeGuardian'); assert.strictEqual(i18n.dict.it.app_name, 'Guardiano ore');
  ['de', 'en', 'it'].forEach((l) => assert.ok(!/Timesheet Guardian|Il Guardiano delle ore/.test(JSON.stringify(i18n.dict[l]))));
});
test('Verbotene Verweise fehlen im Frontend', () => {
  const bad = new RegExp(['dan', 'iele|mich', 'elin|mik', 'web'].join(''), 'i');
  sources.forEach((s, i) => assert.ok(!bad.test(s), 'Verweis in Quelle ' + i));
});

/* ---- Kurz-Code, Scanner (iOS), Standalone-Seiten ---- */
test('Kurz-Code: normalisieren, prüfen, formatieren (Alphabet ohne 0/O/1/I)', () => {
  assert.strictEqual(core.normalizePairCode(' abcd-efgh '), 'ABCDEFGH'); assert.strictEqual(core.formatPairCode('abcdefgh'), 'ABCD-EFGH'); assert.strictEqual(core.formatPairCode('abcdefghjk'), 'ABCD-EFGH');
  assert.ok(core.validPairCode('abcd efgh')); assert.ok(core.validPairCode('ABCD-EFGH'));
  ['ABCD-EFG0', 'ABCD-EFGO', 'ABCD-EFG1', 'ABCD-EFGI', 'ABC', '', 'a'.repeat(64), null].forEach((x) => assert.ok(!core.validPairCode(x), String(x)));
  assert.strictEqual(core.parseScanText('ABCD-EFGH'), null, 'ein Kurz-Code ist kein Stempel-Code');
});
test('Scanner: iOS-tauglich (playsinline, muted, autoplay, Rückseitenkamera, Fehlerhinweise, jsQR-Fallback)', () => {
  const sc = fs.readFileSync(path.join(JS, 'tg-scanner.js'), 'utf8');
  ['playsinline', 'muted', 'autoplay', 'playsInline = true', "facingMode: { ideal: 'environment' }", 'NotAllowedError', 'OverconstrainedError', 'scan_denied_ios', 'jsQR'].forEach((k) => assert.ok(sc.includes(k), k));
  assert.ok(/BarcodeDetector' in root/.test(sc) && /loadJsQR\(\)/.test(sc), 'BarcodeDetector fehlt auf iOS: jsQR');
  ['de', 'en', 'it'].forEach((l) => assert.ok(/Safari/.test(i18n.dict[l].scan_denied_ios), l));
});
test('Standalone: /go koppelt per Koppel-QR und Code direkt in der App', () => {
  const pj = fs.readFileSync(path.join(JS, 'tg-punch.js'), 'utf8');
  assert.ok(/kind === 'pair'\) \{ pairWith\('token'/.test(pj), 'Koppel-QR im Scanner wird direkt eingelöst');
  assert.ok(pj.includes("pairWith('code'") && pj.includes('pairRedeemCode'), 'Code-Eingabe');
  assert.ok(pj.includes('autocapitalize') && pj.includes('ABCD-EFGH'));
  assert.ok(/pair_app_t/.test(pj), 'Hinweis auf der Kopplungsseite im Browser');
});
test('Standalone: Request-Token kommt aus #tg-root, kein Nextcloud-Core nötig', () => {
  const api = fs.readFileSync(path.join(JS, 'tg-api.js'), 'utf8');
  assert.ok(api.includes("getAttribute('data-requesttoken')") && api.includes('tg-root'));
  const app = fs.readFileSync(path.join(JS, 'tg-app.js'), 'utf8');
  assert.ok(app.includes(": base + '/sw.js'") && app.includes(": base + '/'"), 'Service-Worker-URL ohne OC.generateUrl');
});
test('Service-Worker: Cache-Version erhöht', () => { assert.ok(/tg-shell-v([7-9]|\d\d)/.test(fs.readFileSync(path.join(JS, 'tg-sw.js'), 'utf8'))); });

/* ---- 0.2: die neuen Funktionen sind in der Oberfläche erreichbar (nicht nur in der API) ---- */
test('0.2: Oberfläche nutzt Stundenzettel, Urlaubskonto, Stempeln ohne Kiosk und Projekte', () => {
  const src = (f) => fs.readFileSync(path.join(JS, f), 'utf8');
  const time = src('tg-views-time.js'), people = src('tg-views-people.js'), misc = src('tg-views-misc.js'), punch = src('tg-punch.js'), ui = src('tg-ui.js');
  ['api.timesheet(', 'api.timesheetPdfUrl(', 'api.timesheetPageUrl(', 'api.confirmMonth(', "action: 'switch'", 'M.remoteDialog(', 'M.projectDialog('].forEach((k) => assert.ok(time.includes(k), 'Heute/Monat: ' + k));
  ['api.vacation(', 'api.setCarry(', 'api.teamTimesheets(', 'api.approveMonth(', 'api.reopenMonth(', 'api.teamZipUrl(', 'api.teamProjects(', 'remoteOk:', 'vacDays:', "teamExportUrl(ym, 'projects')", 'vacationWarning', 'vac_default_scaled', 'defaultFullYear', 'vac_carry_save'].forEach((k) => assert.ok(people.includes(k), 'Abwesenheiten/Team: ' + k));
  ['api.addProject(', 'api.updateProject(', 'api.projects(true)', 'requireProject:', 'remotePunch:', 'vacationDays:', 'vacationExpiry:'].forEach((k) => assert.ok(misc.includes(k), 'Konfiguration: ' + k));
  ['ui.remoteDialog(', 'ui.projectDialog(', 'ui.projectSelect(', "action: 'switch'"].forEach((k) => assert.ok(punch.includes(k), 'Telefon: ' + k));
  ['function remoteDialog', 'function projectDialog', "remote: true"].forEach((k) => assert.ok(ui.includes(k), 'tg-ui: ' + k));
  assert.ok(!/projects: projIn/.test(misc), 'alte Projekt-Textliste entfernt');
});
test('0.2: Modell normalisiert Projekte aus Status und /api/me', () => {
  global.self = global; require('../../js/tg-app.js');
  const m = global.TG.model;
  assert.deepStrictEqual(m.projects(['A', { id: 2, code: 'P-1', name: 'Bau', active: false }, { code: '' }]), [{ code: 'A', name: 'A', active: true }, { id: 2, code: 'P-1', name: 'Bau', active: false }]);
  const st = m.status({ state: { state: 'working', project: 'P-1', location: 'home' }, projects: ['A'], requireProject: true, remote: { allowed: true } });
  assert.strictEqual(st.project, 'P-1'); assert.strictEqual(st.location, 'home'); assert.strictEqual(st.projects[0].code, 'A'); assert.strictEqual(st.requireProject, true); assert.deepStrictEqual(st.remote.locations, ['home', 'customer', 'trip']);
  assert.strictEqual(m.status({ state: 'done' }).projects, null);
});

/* ---- 0.3: Smart Fix, Live-Anwesenheit, Appell, Zuschläge, Design ---- */
test('0.3: Smart Fix übersetzt Vorschläge in genau einen API-Aufruf', () => {
  assert.deepStrictEqual(core.fixRequest({ mode: 'edit', entryId: 7, fix: { pauseMin: 30 } }), { op: 'updateEntry', id: 7, body: { pauseMin: 30 } });
  assert.deepStrictEqual(core.fixRequest({ mode: 'delete', entryId: 9, fix: {} }), { op: 'deleteEntry', id: 9 });
  assert.deepStrictEqual(core.fixRequest({ mode: 'add', day: '2026-11-25', fix: { start: '08:00', end: '16:30', pauseMin: 30 } }, 'SF'), { op: 'addEntry', body: { day: '2026-11-25', start: '08:00', end: '16:30', pauseMin: 30, note: 'SF' } });
  assert.deepStrictEqual(core.fixRequest({ mode: 'correction', entryId: 4, fix: { end: '16:30', pauseMin: 30 } }, 'vergessen'), { op: 'addCorrection', body: { entryId: 4, reason: 'vergessen', end: '16:30', pauseMin: 30 } });
  assert.strictEqual(core.fixRequest({ mode: 'correction', fix: {} }), null, 'ohne Buchung kein Antrag');
  assert.strictEqual(core.fixRequest(null), null); assert.strictEqual(core.fixRequest({ mode: 'magic', entryId: 1 }), null);
  assert.ok(core.fixRequest({ mode: 'correction', entryId: 1, fix: { pauseMin: 45 } }).body.reason.length >= 3, 'Antrag braucht eine Begründung');
});
test('0.3: Appell zählt nur Personen vor Ort', () => {
  const ppl = [{ key: 'a', onSite: true }, { key: 'b', onSite: true }, { key: 'c', onSite: false }];
  assert.deepStrictEqual(core.rollCallSummary(ppl, {}), { total: 2, safe: 0, missing: 2, done: false });
  assert.deepStrictEqual(core.rollCallSummary(ppl, { a: true, c: true }), { total: 2, safe: 1, missing: 1, done: false });
  assert.deepStrictEqual(core.rollCallSummary(ppl, { a: true, b: true }), { total: 2, safe: 2, missing: 0, done: true });
  assert.strictEqual(core.rollCallSummary([], {}).done, false, 'leere Liste ist kein Erfolg');
});
test('0.3: Tafel-Segmente und Zuschlagsliste', () => {
  const sg = core.boardSegments({ in: 4, pause: 1, remote: 0, absent: 2, done: 1, out: 2 }, 10);
  assert.deepStrictEqual(sg.map((x) => x.key), ['in', 'pause', 'absent', 'done', 'out']); assert.strictEqual(sg[0].pct, 40);
  assert.ok(Math.abs(sg.reduce((a, x) => a + x.pct, 0) - 100) < 0.5); assert.deepStrictEqual(core.boardSegments({}, 0), []);
  assert.deepStrictEqual(core.surchargeList({ night25: 90, night40: 0, sunday: 30, holiday125: 0, holiday150: 0 }), [{ key: 'night25', min: 90 }, { key: 'sunday', min: 30 }]);
  assert.deepStrictEqual(core.surchargeList(undefined), []);
  assert.strictEqual(core.tween(0, 100, 0, 900), 0); assert.strictEqual(core.tween(0, 100, 900, 900), 100); assert.strictEqual(core.tween(0, -60, 2000, 900), -60); assert.ok(core.tween(0, 100, 450, 900) > 50, 'ease-out');
});
test('0.3: i18n-Familien Smart Fix, Tafel, Zuschläge, Lohnarten', () => {
  const fam = { sf_: ['forgot_out_t', 'forgot_out_p', 'missing_break_t', 'missing_break_p', 'double_scan_t', 'double_scan_p', 'missing_day_t', 'missing_day_p'],
    pr_st_: ['in', 'pause', 'remote', 'absent', 'done', 'out'], sc_: ['night25', 'night40', 'sunday', 'holiday125', 'holiday150', 'night25_h', 'night40_h', 'sunday_h', 'holiday125_h', 'holiday150_h'],
    wage_: ['work', 'overtime', 'night25', 'night40', 'sunday', 'holiday125', 'holiday150', 'vacation', 'sick'] };
  Object.keys(fam).forEach((p) => fam[p].forEach((x) => ['de', 'en', 'it'].forEach((l) => assert.ok(i18n.dict[l][p + x], l + ':' + p + x))));
  core.BOARD_ORDER.forEach((k) => assert.ok(i18n.dict.de['pr_st_' + k], k)); core.SURCHARGE_KEYS.forEach((k) => assert.ok(i18n.dict.en['sc_' + k], k));
  assert.ok(/§ 4 ArbZG/.test(i18n.dict.de.sf_missing_break_p)); assert.ok(/§ 3b EStG/.test(i18n.dict.en.sc_title));
});
test('0.3: Oberfläche nutzt die neuen Endpunkte und Bausteine', () => {
  const src = (f) => fs.readFileSync(path.join(JS, f), 'utf8');
  const apiSrc = src('tg-api.js'), time = src('tg-views-time.js'), people = src('tg-views-people.js'), kiosk = src('tg-kiosk.js'), misc = src('tg-views-misc.js'), ui = src('tg-ui.js'), main = src('tg-main.js');
  ["'/api/assistant'", "'/api/presence'"].forEach((k) => assert.ok(apiSrc.includes(k), k));
  ['api.assistant()', 'core.fixRequest(', 'smartFixCard(ctx)', 'surchargeCard(', 'ui.countUp(', 'balanceMeter('].forEach((k) => assert.ok(time.includes(k), 'Zeit: ' + k));
  ['api.presence()', 'rollCall(', "teamExportUrl(ym, 'datev')", 'payrollNo:', 'core.rollCallSummary('].forEach((k) => assert.ok(people.includes(k), 'Team: ' + k));
  ['api.presence()', 'tg-kchip', 'is-new'].forEach((k) => assert.ok(kiosk.includes(k), 'Kiosk: ' + k)); assert.ok(!kiosk.includes('api.teamOverview('), 'Kiosk braucht keine Chef-Übersicht mehr');
  ['kioskBoard:', 'wageTypes:'].forEach((k) => assert.ok(misc.includes(k), 'Konfiguration: ' + k));
  ['function illus', 'function countUp', 'prefers-reduced-motion'].forEach((k) => assert.ok(ui.includes(k), 'ui: ' + k)); assert.ok(main.includes('ui.illus('), 'leere Zustände mit Illustration');
});
test('0.3: Design-Schicht: Bewegung abschaltbar, Hell/Dunkel über Variablen, keine festen Farben für Status', () => {
  const css = ['tg-common.css', 'tg-main.css', 'tg-kiosk.css'].map((f) => fs.readFileSync(path.join(__dirname, '../../css', f), 'utf8')).join('\n');
  assert.ok((css.match(/prefers-reduced-motion: reduce/g) || []).length >= 4, 'reduced motion in jeder Datei');
  assert.ok(/--color-element-success/.test(css) && /--color-success-text/.test(css), 'Nextcloud-32-Statusfarben');
  ['.tg-sf__i', '.tg-board__bar', '.tg-chipp', '.tg-rc__p', '.tg-sc__bar', '.tg-kchip', '.tg-illus', '.tg-skel'].forEach((k) => assert.ok(css.includes(k), k));
  assert.ok(/html\.tg-rc-open body > \*:not\(\.tg-rc\)/.test(css), 'Appell druckt nur die Liste');
});

/* ---- 0.11: Überstunden-Übertrag ---- */
test('0.11: Stundeneingabe mit Vorzeichen, Komma und Doppelpunkt', () => {
  [['12:30', 750], ['-4:15', -255], ['\u22124:15', -255], ['+8', 480], ['12,5', 750], ['12.25 h', 735], ['0', 0], ['-0', 0], ['130:00', 7800]].forEach(([s, m]) => assert.strictEqual(core.parseHours(s), m, s));
  ['', 'abc', '12:60', '12:5', '1,234', '--3', '99999'].forEach((s) => assert.strictEqual(core.parseHours(s), null, s));
  [750, -255, 7800, 0].forEach((m) => assert.strictEqual(core.parseHours(core.fmtSignedHM(m)), m, 'Anzeige lässt sich wieder einlesen'));
  const people = fs.readFileSync(path.join(JS, 'tg-views-people.js'), 'utf8');
  assert.ok(people.includes('api.setOvertimeCarry(') && people.includes('overtimeForm(r.overtimeCarry)'));
});

/* ---- 0.12: Gleitzeit in Stunden ---- */
test('0.12: Gleitzeit in Stunden und Hinweis an freien Tagen', () => {
  const people = fs.readFileSync(path.join(JS, 'tg-views-people.js'), 'utf8'), time = fs.readFileSync(path.join(JS, 'tg-views-time.js'), 'utf8');
  assert.ok(people.includes('api.flexCost(') && people.includes('minutes: min || undefined'));
  assert.ok(time.includes("t('flex_free')") && !/!!\(d\.absence \|\| d\.holiday\)/.test(time + people), 'Teilgleitzeit gilt nicht als Abwesenheitstag');
});

/* ---- 0.14: krank im Urlaub, Wirkung der Gleitzeit, Tooltip ---- */
test('0.14: Tooltip ohne doppelten Wochentag, Gleitzeit mit Wirkung', () => {
  const people = fs.readFileSync(path.join(JS, 'tg-views-people.js'), 'utf8'), time = fs.readFileSync(path.join(JS, 'tg-views-time.js'), 'utf8');
  assert.strictEqual((time.match(/tip: F\.day\(d\.day\)/g) || []).length, 2); assert.ok(!/(names\[i\]|dn) \+ ' ' \+ F\.day/.test(time));
  assert.ok(/^Mo\.?, 14\.12\.$/.test(core.fmtDayShort('2026-12-14', 'de')));
  assert.ok(time.includes("t('flex_why'") && people.includes("t('abs_overlap')") && people.includes("t('sick_replaces'"));
});

console.log((n - failed) + '/' + n + ' Tests bestanden');
process.exit(failed ? 1 : 0);
