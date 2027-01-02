/* TimeGuardian – Spielraum: wie lange noch, bevor es ein Problem wird. Die Stunden fliegen in einem Korridor, dessen Decke
 * jeden Tag aus der Vergangenheit berechnet wird. Gerechnet wird mit core.hrSolve, hier wird nur gezeichnet. */
(function (root) {
  'use strict';
  var TG = root.TG = root.TG || {};
  var core = TG.core, ui = TG.ui, api = TG.api, h = ui.h, s = ui.s, M = TG.main, F = M.F;
  var t = function (k, p) { return TG.i18n.t(k, p); };
  var views = TG.views = TG.views || {};
  var SNAP = 15, WINS = ['24w', '6m', '4w'];

  function hm(min) { return core.pad(Math.floor(min / 60) % 24) + ':' + core.pad(Math.round(min) % 60); }
  function dur(min) { return core.fmtClockDur(Math.round(min)) + ' h'; }
  // Uhrzeit eines Tages, mit Hinweis wenn sie schon zum Folgetag gehört
  function at(d, e) { var w = core.hrWall(d, e); return w >= 1440 ? t('hr_next', { time: hm(w) }) : hm(w); }
  function reduced() { return root.matchMedia && root.matchMedia('(prefers-reduced-motion: reduce)').matches; }
  function ruleText(rule, win) { return t('hr_r_' + (rule === 'avg' && win === '4w' ? 'avg4' : rule)); }
  function label(x) { return !x.label ? '' : x.kind === 'holiday' || (x.kind === 'sunday' && ['vacation', 'sick', 'trip'].indexOf(x.label) < 0) ? x.label : t('kind_' + x.label); }

  views.headroom = { title: 'hr_title', render: function (ctx) {
    if (ctx.me.isChef) {
      var team = ctx.params.v === 'team';
      ctx.setActions(h('div', { 'class': 'tg-seg', role: 'group', 'aria-label': t('hr_title') }, [['', 'hr_me'], ['team', 'hr_team']].map(function (x) {
        var on = (x[0] === 'team') === team;
        return h('button', { type: 'button', 'class': 'tg-seg__btn' + (on ? ' is-active' : ''), 'aria-pressed': on ? 'true' : 'false', onclick: function () { ctx.go('headroom', x[0] ? { v: x[0] } : null); } }, t(x[1]));
      })));
      if (team) { return api.headroomTeam().then(teamView); }
    }
    return api.headroom().then(function (m) { return own(ctx, m); });
  } };

  /* ======================= Eigene Seite ======================= */
  function own(ctx, model) {
    var KEY = 'tg.headroom.' + ctx.me.uid, win = model.window;
    try { var sv = JSON.parse(api.store('get', KEY) || '{}') || {}; if (WINS.indexOf(sv.win) >= 0) { win = sv.win; } } catch (e) { /* ignore */ }
    var pins = {}, sel = 0, page = 0, base = null, res = null, axis = [0, 1440], shown = null, cols = [], handles = [], raf = 0, drag = null, loaded = Date.now();

    var hero = h('section', { 'class': 'tg-card tg-hr__hero' }), notes = h('div', { 'class': 'tg-hr__notes' });
    var ask = h('div', { 'class': 'tg-hr__ask' }), stage = h('div', { 'class': 'tg-hr__stage' }), effect = h('div', { 'class': 'tg-hr__effect', 'aria-live': 'polite' });
    var svg = s('svg', { 'class': 'tg-hr__svg', role: 'group', 'aria-label': t('hr_chart') });
    var back = s('g', { 'aria-hidden': 'true' }), front = s('g');
    svg.appendChild(defs()); svg.appendChild(back); svg.appendChild(front); stage.appendChild(svg);
    var pager = h('div', { 'class': 'tg-hr__pager' }), lower = h('div', { 'class': 'tg-hr__cols' }), rules = h('div');
    var flight = h('section', { 'class': 'tg-card tg-hr__flight' }, ask, pager, stage, legend(), effect);
    var wrap = h('div', { 'class': 'tg-hr' }, hero, notes, flight, lower, rules);

    if (model.first === null && model.days[0].state === 'plan') {
      ui.mount(wrap, [h('section', { 'class': 'tg-card tg-hr__none' }, M.empty(t('hr_empty'), 'clock'), h('p', { 'class': 'tg-hint' }, t('hr_empty_h')), h('a', { 'class': 'tg-btn tg-btn--primary', href: '#/today' }, t('nav_today'))), rulesCard()]);
      return wrap;
    }

    function solve() { base = core.hrSolve(model, { win: win }); res = Object.keys(pins).length ? core.hrSolve(model, { win: win, pins: pins }) : base; }
    function all() { solve(); renderHero(); renderNotes(); renderLower(); ui.mount(rules, rulesCard()); build(); }

    /* ---------- Kopf: die drei Antworten ---------- */
    function headline() {
      var d = base.days[0], time = at(d.d, d.capEnd), why = ruleText(d.rule, win);
      if (d.state === 'running') {
        if (d.net > d.cap) { return [t('hr_t_over', { time: at(d.d, d.capEnd) }), t('hr_s_over', { net: dur(d.net), cap: dur(d.cap), rule: why })]; }
        var need = Math.max(0, core.elasticPause(d.cap, 0) - d.d.pause);
        return [t(model.anchor !== model.today ? 'hr_t_night' : 'hr_t_run', { time: time }), t('hr_s_run', { net: dur(d.d.net), left: dur(d.cap - d.d.net), rule: why }) + (need ? ' ' + t('hr_s_break', { n: need }) : '')];
      }
      if (d.state === 'done') { return d.net < d.cap ? [t('hr_t_done', { left: dur(d.cap - d.net) }), t('hr_s_done', { net: dur(d.net), time: time, rule: why })] : [t('hr_t_full'), t('hr_s_over', { net: dur(d.net), cap: dur(d.cap), rule: why })]; }
      if (d.kind === 'absence' || d.kind === 'flex' || d.kind === 'holiday') { return [t('hr_t_free', { why: label(d) }), t('hr_s_free')]; }
      if (d.kind === 'sunday' && !d.net) { return [t('hr_t_sunday'), t('hr_s_sunday')]; }
      if (!d.net) { return [t(d.kind === 'off' ? 'hr_t_off' : 'hr_t_late'), t('hr_s_late', { start: at(d.d, d.start), time: time, rule: why })]; }
      return [t('hr_t_plan', { time: time }), t('hr_s_plan', { start: at(d.d, d.start), cap: dur(d.cap), n: d.capEnd - d.start - d.cap, rule: why })];
    }
    function tile(icon, name, value, sub, tone) { return h('div', { 'class': 'tg-hr__tile' + (tone ? ' is-' + tone : '') }, ui.icon(icon, 20), h('div', null, h('span', null, name), h('b', null, value), sub ? h('small', null, sub) : null)); }
    function renderHero() {
      var w = headline(), d = base.days[0], n = base.days[1], tiles = [];
      if (d.d.blockStart !== null && d.state === 'running' && !d.d.onPause) {
        var by = d.d.blockStart + 360;
        tiles.push(tile('pause', t('hr_break'), at(d.d, by), t(by < model.nowMin ? 'hr_break_late' : 'hr_break_h'), by < model.nowMin ? 'bad' : by - model.nowMin <= 30 ? 'warn' : ''));
      }
      var late = n.net > 0 ? core.hrElapsed(n.d, n.d.usualStart) + d.d.len - 660 : null;
      var closed = (n.kind === 'sunday' || n.kind === 'holiday') && !n.net;
      tiles.push(tile('sun', t('hr_start', { day: F.day(n.day) }), n.floor ? at(n.d, n.floor) : t('hr_any'), d.net > 0 ? t(d.state === 'done' ? 'hr_start_done' : 'hr_start_h', { time: at(d.d, d.end) }) + (late !== null && d.state !== 'done' ? ' ' + t('hr_start_for', { start: hm(n.d.usualStart), time: at(d.d, late) }) : '') + (closed ? ' ' + t('hr_start_shut') : '') : t('hr_start_free')));
      tiles.push(tile('chart', t('hr_avg'), base.avg === null || base.thin ? '–' : dur(base.avg), base.thin ? t('hr_avg_thin', { n: base.span }) : t('hr_avg_h', { win: t('hr_win_' + win) }), !base.thin && base.avg > 480 ? 'bad' : ''));
      if (!base.thin) { tiles.push(tile('clock', t(base.surplus < 0 ? 'hr_debt' : 'hr_stock'), dur(Math.abs(base.surplus)), t(base.surplus < 0 ? 'hr_debt_h' : 'hr_stock_h'), base.surplus < 0 ? 'bad' : base.surplus < 960 ? 'warn' : '')); }
      var seg = h('div', { 'class': 'tg-seg', role: 'group', 'aria-label': t('hr_win') }, WINS.map(function (k) {
        return h('button', { type: 'button', 'class': 'tg-seg__btn' + (k === win ? ' is-active' : ''), 'aria-pressed': k === win ? 'true' : 'false', 'data-f': k, onclick: function () { win = k; api.store('set', KEY, JSON.stringify({ win: k })); all(); var b = hero.querySelector('[data-f="' + k + '"]'); if (b) { b.focus({ preventScroll: true }); } } }, t('hr_win_' + k));
      }));
      ui.mount(hero, [h('div', { 'class': 'tg-hr__words' }, h('p', { 'class': 'tg-hr__kicker' }, F.dayLong(model.today) + ', ' + at(model.days[0], model.nowMin)), h('h2', { 'class': 'tg-hr__title' }, w[0]), h('p', { 'class': 'tg-hr__sub' }, w[1])),
        h('div', { 'class': 'tg-hr__tiles' }, tiles), h('div', { 'class': 'tg-hr__win' }, h('span', null, t('hr_win')), seg)]);
    }
    function banner(kind, icon, text, link) { return h('div', { 'class': 'tg-banner' + (kind ? ' tg-banner--' + kind : '') }, ui.icon(icon, 18), h('span', null, text, link ? [' ', link] : null)); }
    function renderNotes() {
      var out = [];
      if (base.missing) { out.push(banner('warn', 'warn', t('hr_n_missing', { n: base.missing }), h('a', { href: '#/detective' }, t('nav_detective')))); }
      if (model.nights >= 48) { out.push(banner('', 'moon', t('hr_n_night', { n: model.nights }))); }
      if (!base.thin && !base.full) { out.push(banner('', 'info', t('hr_n_part', { n: base.span }))); }
      if (model.historyDays < 5) { out.push(banner('', 'info', t('hr_n_usual'))); }
      ui.mount(notes, out);
    }

    /* ---------- Korridor ---------- */
    function legend() {
      return h('ul', { 'class': 'tg-hr__legend' }, ['ok', 'soft', 'closed', 'plan', 'over'].map(function (k) { return h('li', null, h('i', { 'class': 'tg-hr__key is-' + k }), t('hr_l_' + k)); }));
    }
    function defs() {
      var hatch = function (id, cls) { return s('pattern', { id: id, width: 7, height: 7, patternUnits: 'userSpaceOnUse', patternTransform: 'rotate(45)' }, s('rect', { width: 2, height: 7, 'class': cls })); };
      return s('defs', null, hatch('tg-hr-sky', 'tg-hr__h1'), hatch('tg-hr-shut', 'tg-hr__h2'));
    }
    // Spalte -> Zahlen für die Zeichnung, alles als Uhrzeit
    function numbers(x) {
      var d = x.d, ref = x.start;
      if (ref === null) { var same = res.days.filter(function (y) { return core.dow(y.day) === core.dow(x.day); })[0]; ref = same ? same.d.usualStart : 510; }
      var wall = function (e) { return core.hrWall(d, e); }, gross = function (n) { return ref + core.elasticGross(n, 0, x.pause || 0); };
      return { start: wall(ref), end: x.net > 0 ? wall(x.end) : wall(ref), cap: wall(x.capEnd === null ? gross(x.cap) : x.capEnd), soft: wall(x.softEnd === null ? gross(x.soft) : x.softEnd), floor: x.floor === null ? 0 : wall(x.floor), on: x.net > 0 ? 1 : 0 };
    }
    var W = 0, H = 0, PL = 46, PR = 12, PT = 26, PB = 44, cw = 0;
    function X(i) { return PL + cw * i; }
    function Y(m) { return PT + (axis[1] - Math.max(axis[0], Math.min(axis[1], m))) / (axis[1] - axis[0]) * (H - PT - PB); }
    function narrow() { return stage.clientWidth < 640; }
    function setAxis() {
      var lo = 1440, hi = 0;
      base.recent.concat(base.days, res.days).forEach(function (x) {
        if (x.kind === 'absence' || shut(x)) { return; }
        var n = numbers(x); lo = Math.min(lo, n.start - 60); hi = Math.max(hi, n.cap + 45, n.on ? n.end + 45 : 0);
        if (n.on && n.floor > 0) { lo = Math.min(lo, n.floor - 30); }
      });
      if (hi <= lo) { lo = 360; hi = 1200; }
      axis = [Math.max(0, Math.floor(lo / 60) * 60), Math.ceil(hi / 60) * 60 + 60];
    }
    function build() {
      if (!stage.clientWidth) { return; }
      var small = narrow();
      W = stage.clientWidth; H = small ? 380 : 440; PL = small ? 44 : 48;
      cols = small ? res.days.slice(page * 7, page * 7 + 7 + (page ? 1 : 0)) : res.recent.concat(res.days);
      if (small && (sel < page * 7 || sel >= page * 7 + 8)) { sel = page * 7; }
      cw = (W - PL - PR) / cols.length;
      svg.setAttribute('viewBox', '0 0 ' + W + ' ' + H); svg.setAttribute('height', H);
      ui.mount(pager, small ? h('div', { 'class': 'tg-seg', role: 'group', 'aria-label': t('hr_days') }, [0, 1].map(function (p) {
        var a = res.days[p * 7], z = res.days[p ? 14 : 6];
        return h('button', { type: 'button', 'class': 'tg-seg__btn' + (p === page ? ' is-active' : ''), 'aria-pressed': p === page ? 'true' : 'false', onclick: function () { page = p; build(); } }, core.fmtDayMonth(a.day, F.lang()) + ' – ' + core.fmtDayMonth(z.day, F.lang()));
      })) : null);
      setAxis();
      ui.clear(front); handles = [];
      cols.forEach(function (x, i) { if (!x.past && x.kind !== 'absence') { handles.push(handle(x.day, i)); } });
      shown = null; paint(true);
    }
    function refreshCols() {
      var by = {}; res.recent.concat(res.days).forEach(function (x) { by[x.day] = x; });
      cols = cols.map(function (x) { return by[x.day]; });
    }
    // neuer Stand: beim Ziehen sofort, sonst weich
    function paint(now) {
      refreshCols();
      var goal = cols.map(numbers), from = shown;
      root.cancelAnimationFrame(raf);
      if (now || !from || reduced()) { shown = goal; draw(); }
      else {
        var t0 = null, step = function (ts) {
          t0 = t0 === null ? ts : t0; var k = core.easeOutCubic(Math.min(1, (ts - t0) / 320));
          shown = goal.map(function (g, i) { var o = {}; Object.keys(g).forEach(function (q) { o[q] = from[i][q] + (g[q] - from[i][q]) * k; }); return o; });
          draw(); if (k < 1) { raf = root.requestAnimationFrame(step); }
        };
        raf = root.requestAnimationFrame(step);
      }
      renderAsk(); renderEffect();
    }
    function shut(x) { return (x.kind === 'sunday' || x.kind === 'holiday') && !x.net; }
    // Kante über mehrere Tage: Plateau je Tag, weiche Übergänge
    function edge(a, z, key, back) {
      var p = [], soft = cw * 0.2, i;
      for (i = a; i <= z; i++) { p.push([X(i) + (i === a ? 0 : soft), Y(shown[i][key])], [X(i + 1) - (i === z ? 0 : soft), Y(shown[i][key])]); }
      if (back) { p.reverse(); }
      var out = p[0][0].toFixed(1) + ' ' + p[0][1].toFixed(1);
      for (i = 1; i < p.length; i++) {
        var u = p[i - 1], v = p[i], mid = (u[0] + v[0]) / 2;
        out += i % 2 ? ' L' + v[0].toFixed(1) + ' ' + v[1].toFixed(1) : ' C' + mid.toFixed(1) + ' ' + u[1].toFixed(1) + ' ' + mid.toFixed(1) + ' ' + v[1].toFixed(1) + ' ' + v[0].toFixed(1) + ' ' + v[1].toFixed(1);
      }
      return out;
    }
    function draw() {
      ui.clear(back);
      var add = function (tag, a) { var e = s(tag, a); back.appendChild(e); return e; }, bottom = H - PB, i, small = narrow();
      add('rect', { x: PL, y: PT, width: W - PL - PR, height: bottom - PT, 'class': 'tg-hr__sky' });
      add('rect', { x: PL, y: PT, width: W - PL - PR, height: bottom - PT, fill: 'url(#tg-hr-sky)' });
      var runs = [], run = null;
      cols.forEach(function (x, k) { if (shut(x) || x.kind === 'absence') { run = null; return; } if (!run) { run = [k, k]; runs.push(run); } run[1] = k; });
      runs.forEach(function (r) {
        add('path', { d: 'M' + edge(r[0], r[1], 'cap') + ' L' + edge(r[0], r[1], 'floor', true) + 'Z', 'class': 'tg-hr__air' });
        add('path', { d: 'M' + edge(r[0], r[1], 'cap') + ' L' + edge(r[0], r[1], 'soft', true) + 'Z', 'class': 'tg-hr__softair' });
      });
      var step = axis[1] - axis[0] > 1080 || small ? 180 : 120;
      for (var m = Math.ceil(axis[0] / step) * step; m <= axis[1]; m += step) {
        add('line', { x1: PL, x2: W - PR, y1: Y(m), y2: Y(m), 'class': 'tg-hr__grid' });
        add('text', { x: PL - 8, y: Y(m) + 4, 'class': 'tg-hr__axis', 'text-anchor': 'end', text: hm(m) });
      }
      runs.forEach(function (r) {
        add('path', { d: 'M' + edge(r[0], r[1], 'cap'), 'class': 'tg-hr__ceil' });
        if (shown.slice(r[0], r[1] + 1).some(function (n) { return n.floor > axis[0]; })) { add('path', { d: 'M' + edge(r[0], r[1], 'floor'), 'class': 'tg-hr__floor' }); }
      });
      cols.forEach(function (x, k) {
        var n = shown[k], cx = X(k) + cw / 2, bw = Math.min(30, cw * 0.5), away = x.kind === 'absence';
        if (shut(x) || away) {
          add('rect', { x: X(k), y: PT, width: cw, height: bottom - PT, 'class': 'tg-hr__shut' + (away ? ' is-away' : '') });
          if (!away) { add('rect', { x: X(k), y: PT, width: cw, height: bottom - PT, fill: 'url(#tg-hr-shut)' }); }
          var name = away || x.label ? label(x) : t('hr_sunday'), ty = (PT + bottom) / 2;
          add('text', { x: cx, y: ty, 'class': 'tg-hr__side', 'text-anchor': 'middle', transform: 'rotate(-90 ' + cx + ' ' + ty + ')', dy: 4, text: name });
        }
        if (!x.past && res.days[sel] && x.day === res.days[sel].day) { add('rect', { x: X(k) + 1, y: PT, width: cw - 2, height: bottom - PT, 'class': 'tg-hr__sel', rx: 6 }); }
        if (n.on > 0.01) {
          var over = Math.max(0, n.end - n.cap), top = n.end - over, low = Math.max(0, n.floor - n.start);
          add('rect', { x: cx - bw / 2, y: Y(top), width: bw, height: Math.max(0, Y(n.start) - Y(top)), rx: 5, 'class': 'tg-hr__bar' + (x.past || (x.state === 'done' && !x.pinned) ? ' is-past' : ''), style: 'opacity:' + n.on });
          if (over > 0.5) { add('rect', { x: cx - bw / 2, y: Y(n.end), width: bw, height: Y(top) - Y(n.end), rx: 5, 'class': 'tg-hr__bar is-over' }); }
          if (low > 0.5) { add('rect', { x: cx - bw / 2, y: Y(n.start + low), width: bw, height: Y(n.start) - Y(n.start + low), rx: 5, 'class': 'tg-hr__bar is-over' }); }
        }
        if (x.missing) { add('text', { x: cx, y: Y((axis[0] + axis[1]) / 2), 'class': 'tg-hr__miss', 'text-anchor': 'middle', text: '?' }); }
        if (!x.past && !shut(x) && !away) {
          // die Zahl steht über der Decke, aber nie unter dem Griff
          var ly = Y(n.cap) - 7, gy = Y(n.on > 0.5 ? n.end : n.start);
          if (gy - 11 < ly + 3 && gy + 11 > ly - 11) { ly = gy - 15; }
          add('text', { x: cx, y: Math.max(13, ly), 'class': 'tg-hr__cap' + (x.rule === 'avg' ? ' is-avg' : ''), 'text-anchor': 'middle', text: hm(n.cap) });
          if (n.floor > axis[0] + 20 && x.net > 0) { add('text', { x: cx, y: Y(n.floor) + 19 > bottom ? Y(n.floor) - 6 : Y(n.floor) + 15, 'class': 'tg-hr__floort', 'text-anchor': 'middle', text: hm(n.floor) }); }
        }
        var today = x.day === model.today;
        if (today) { add('rect', { x: cx - Math.min(23, cw / 2 - 1), y: bottom + 5, width: Math.min(46, cw - 2), height: 35, rx: 9, 'class': 'tg-hr__today' }); }
        add('text', { x: cx, y: bottom + 20, 'class': 'tg-hr__dow' + (today ? ' is-today' : ''), 'text-anchor': 'middle', text: F.dayNames()[core.dow(x.day)] });
        add('text', { x: cx, y: bottom + 34, 'class': 'tg-hr__date' + (today ? ' is-today' : ''), 'text-anchor': 'middle', text: F.lang() === 'de' ? +x.day.slice(8) + '.' + (+x.day.slice(5, 7)) + '.' : +x.day.slice(8) + '/' + (+x.day.slice(5, 7)) });
      });
      // Flugbahn: die Feierabende der Arbeitstage
      var line = [], trail = [];
      cols.forEach(function (x, k) { if (shown[k].on > 0.5) { var p = [X(k) + cw / 2, Y(shown[k].end)]; (x.past ? trail : line).push(p); if (x.past) { line[0] = p; } } });
      [[trail, 'is-trail'], [line, '']].forEach(function (l) {
        if (l[0].length < 2) { return; }
        var d = 'M' + l[0][0].join(' ');
        for (i = 1; i < l[0].length; i++) { var a = l[0][i - 1], b = l[0][i], mx = (a[0] + b[0]) / 2; d += ' C' + mx + ' ' + a[1] + ' ' + mx + ' ' + b[1] + ' ' + b[0] + ' ' + b[1]; }
        add('path', { d: d, 'class': 'tg-hr__line ' + l[1] });
      });
      var ti = -1; cols.forEach(function (x, k) { if (!x.past && x.day === model.anchor && !shut(x) && x.kind !== 'absence') { ti = k; } });
      if (ti >= 0) { var ny = core.hrWall(model.days[0], model.nowMin); if (ny > axis[0] && ny < axis[1]) { add('line', { x1: X(ti) + 2, x2: X(ti + 1) - 2, y1: Y(ny), y2: Y(ny), 'class': 'tg-hr__now' }); } }
      handles.forEach(function (o) { place(o); });
    }
    function byDay(day) { return res.days.filter(function (x) { return x.day === day; })[0]; }
    function place(o) {
      var x = byDay(o.day), n = shown[o.i], cx = X(o.i) + cw / 2, cy = Y(n.on > 0.5 ? n.end : n.start);
      o.hit.setAttribute('x', X(o.i)); o.hit.setAttribute('y', cy - 22); o.hit.setAttribute('width', cw); o.hit.setAttribute('height', 44);
      o.dot.setAttribute('cx', cx); o.dot.setAttribute('cy', cy); o.dot.setAttribute('r', x.net ? 8 : 6);
      o.grip.setAttribute('d', x.net ? 'M' + (cx - 3) + ' ' + (cy - 1.5) + 'h6M' + (cx - 3) + ' ' + (cy + 1.5) + 'h6' : 'M' + (cx - 3) + ' ' + cy + 'h6M' + cx + ' ' + (cy - 3) + 'v6');
      var v = x.net ? core.hrWall(x.d, x.end) : core.hrWall(x.d, x.start);
      o.el.setAttribute('class', 'tg-hr__hd' + (x.net ? '' : ' is-free') + (x.warn.indexOf('day10') >= 0 || x.warn.indexOf('avg') >= 0 || x.warn.indexOf('rest') >= 0 ? ' is-over' : '') + (x.pinned ? ' is-pinned' : ''));
      o.el.setAttribute('aria-valuemin', String(axis[0])); o.el.setAttribute('aria-valuemax', String(Math.max(axis[1], v))); o.el.setAttribute('aria-valuenow', String(Math.round(v)));
      o.el.setAttribute('aria-valuetext', x.net ? t('hr_aria', { time: at(x.d, x.end), net: dur(x.net), cap: at(x.d, x.capEnd) }) : t('hr_aria_free'));
    }
    function select(day) { res.days.forEach(function (x, k) { if (x.day === day) { sel = k; } }); }
    function pin(day, wall, now) {
      var x = byDay(day), lo = x.state === 'plan' ? core.hrWall(x.d, x.start) : core.hrWall(x.d, x.state === 'done' ? x.d.end : model.nowMin);
      pins[day] = x.state === 'plan' && wall <= lo ? 0 : Math.max(lo, wall);
      if (x.state === 'done' && pins[day] <= core.hrWall(x.d, model.nowMin)) { delete pins[day]; }
      select(day); solve(); paint(now);
    }
    function handle(day, i) {
      var el = s('g', { role: 'slider', tabindex: '0', 'aria-orientation': 'vertical', 'aria-label': t('hr_h', { day: F.dayLong(day) }) });
      var o = { el: el, day: day, i: i, hit: s('rect', { 'class': 'tg-hr__hit' }), dot: s('circle', { 'class': 'tg-hr__dot' }), grip: s('path', { 'class': 'tg-hr__grip' }) };
      el.appendChild(o.hit); el.appendChild(o.dot); el.appendChild(o.grip); front.appendChild(el);
      var value = function () { var x = byDay(day); return core.hrWall(x.d, x.net ? x.end : x.start); };
      el.addEventListener('keydown', function (e) {
        var d = { ArrowUp: SNAP, ArrowRight: SNAP, ArrowDown: -SNAP, ArrowLeft: -SNAP, PageUp: 60, PageDown: -60 }[e.key], v = value();
        if (e.key === 'Escape' && pins[day] !== undefined) { e.preventDefault(); delete pins[day]; solve(); paint(); return; }
        if (e.key === 'Home') { e.preventDefault(); pin(day, 0); return; }
        if (e.key === 'End') { e.preventDefault(); pin(day, core.hrWall(byDay(day).d, byDay(day).capEnd)); return; }
        if (!d) { return; }
        e.preventDefault(); pin(day, d > 0 ? Math.floor((v + d) / SNAP) * SNAP : Math.ceil((v + d) / SNAP) * SNAP);
        if (value() > axis[1] - 15) { setAxis(); paint(true); }
      });
      el.addEventListener('focus', function () { select(day); draw(); renderAsk(); renderEffect(); });
      el.addEventListener('pointerdown', function (e) {
        if (e.button > 0) { return; }
        e.preventDefault(); el.focus({ preventScroll: true });
        try { el.setPointerCapture(e.pointerId); } catch (err) { /* ignore */ }
        drag = { day: day, y: e.clientY, from: value() }; svg.classList.add('is-drag');
      });
      el.addEventListener('pointermove', function (e) {
        if (!drag || drag.day !== day) { return; }
        if (Math.abs(e.clientY - drag.y) < 3 && !drag.moved) { return; }
        drag.moved = true;
        var m = drag.from + (drag.y - e.clientY) / (H - PT - PB) * (axis[1] - axis[0]);
        pin(day, Math.round(core.clamp(m, axis[0], axis[1]) / SNAP) * SNAP, true);
      });
      ['pointerup', 'pointercancel', 'lostpointercapture'].forEach(function (n) { el.addEventListener(n, function () { if (drag && drag.day === day) { drag = null; svg.classList.remove('is-drag'); } }); });
      return o;
    }

    /* ---------- Was wäre, wenn ---------- */
    var timeIn = h('input', { type: 'time', 'class': 'tg-input', step: '300', 'aria-label': t('hr_until') }), askT = h('b'), chips = h('div', { 'class': 'tg-btnrow' });
    ui.mount(ask, [h('label', { 'class': 'tg-hr__q' }, askT, timeIn), chips]);
    timeIn.addEventListener('change', function () {
      var v = core.parseClock(timeIn.value), x = res.days[sel];
      if (v === null || x.kind === 'absence') { return; }
      // eine Uhrzeit vor dem Beginn meint den Folgetag, wenn sie in der Nacht liegt
      if (v < core.hrWall(x.d, x.start) && v <= 480) { v += 1440; }
      pin(x.day, v); setAxis(); paint(true);
    });
    function renderAsk() {
      var x = res.days[sel], first = x.day === model.today;
      askT.textContent = t(first ? 'hr_ask_today' : 'hr_ask', { day: F.day(x.day) });
      timeIn.disabled = x.kind === 'absence';
      if (root.document.activeElement !== timeIn) { timeIn.value = x.net ? hm(core.hrWall(x.d, x.end)) : ''; }
      var keep = chips.contains(root.document.activeElement) ? root.document.activeElement.getAttribute('data-f') : null, list = [], b0 = base.days[sel];
      if (x.kind !== 'absence') {
        var w = core.hrWall(b0.d, b0.net ? b0.end : b0.start), up = (Math.floor(w / 60) + 1) * 60;
        var opts = b0.net ? [up, up + 120] : [core.hrWall(b0.d, b0.endOf(240))];
        opts.forEach(function (m, k) { list.push(chip('c' + k, hm(m), m)); });
        if (b0.capEnd > (b0.state === 'plan' ? b0.start : model.nowMin)) { list.push(chip('cap', t('hr_to_cap', { time: hm(core.hrWall(x.d, x.capEnd)) }), core.hrWall(x.d, x.capEnd))); }
      }
      // steht immer da, damit beim Ziehen nichts springt
      var undo = mark('reset', M.btn(t('hr_reset'), 'refresh', function () { pins = {}; solve(); setAxis(); paint(); var f = handles[0]; if (f) { f.el.focus({ preventScroll: true }); } }, 'tg-btn--sm'));
      undo.disabled = !Object.keys(pins).length; list.push(undo);
      ui.mount(chips, list);
      if (keep) { var again = chips.querySelector('[data-f="' + keep + '"]'); if (again) { again.focus({ preventScroll: true }); } }
    }
    function mark(k, b) { b.setAttribute('data-f', k); return b; }
    function chip(k, text, wall) { return mark(k, M.btn(text, null, function () { pin(res.days[sel].day, wall); if (wall > axis[1] - 30) { setAxis(); paint(true); } }, 'tg-btn--sm')); }
    function line(tone, icon, text, strong) { return h('li', { 'class': 'is-' + tone }, ui.icon(icon, 18), h('span', null, strong ? [h('b', null, strong), ' '] : null, text)); }
    function renderEffect() {
      var x = res.days[sel], out = [], next = res.days[sel + 1], diff = res === base ? [] : core.hrDiff(base, res).filter(function (y) { return y.day !== x.day; });
      if (x.kind === 'absence') { ui.mount(effect, h('ul', null, line('plain', 'sun', label(x), F.day(x.day)))); return; }
      var bad = x.warn.indexOf('day10') >= 0 || x.warn.indexOf('avg') >= 0;
      out.push(line(x.net ? (bad ? 'bad' : 'ok') : 'plain', bad ? 'warn' : x.net ? 'check' : 'sun', x.net ? t('hr_e_day', { from: at(x.d, x.start), to: at(x.d, x.end), net: dur(x.net), n: Math.round(x.pause) }) : t('hr_e_free', { time: at(x.d, x.capEnd) }), F.day(x.day)));
      x.warn.forEach(function (w) { out.push(line(w === 'week' ? 'soft' : 'bad', w === 'week' ? 'info' : 'warn', t('hr_w_' + w, { cap: dur(x.cap), time: x.floor === null ? '' : at(x.d, x.floor), net: dur(x.week + x.net) }))); });
      if (x.moved && x.net) { out.push(line('soft', 'info', t('hr_e_moved', { time: at(x.d, x.start) }))); }
      if (x.requested) { out.push(line('plain', 'info', t('el_requested', { kind: t('kind_' + x.requested) }))); }
      if (x.net && (x.kind === 'sunday' || x.kind === 'holiday')) { out.push(line('soft', 'info', t('hr_w_shut', { date: F.day(core.addDays(x.day, x.kind === 'sunday' ? 13 : 55)) }))); }
      if (x.net && next && next.floor && !diff.some(function (y) { return y.day === next.day && y.what === 'start'; })) { out.push(line('plain', 'clock', t('hr_e_next', { time: at(next.d, next.floor) }), F.day(next.day))); }
      if (res !== base) {
        // gleiche Folgen an mehreren Tagen werden eine Zeile
        var lines = [];
        diff.forEach(function (y) {
          var same = lines.filter(function (l) { return l.what === y.what && l.to === y.to && l.from === y.from && l.rule === y.rule; })[0];
          if (same && y.what !== 'week') { same.last = y.day; same.n++; } else { lines.push({ what: y.what, from: y.from, to: y.to, rule: y.rule, day: y.day, last: y.day, n: 1 }); }
        });
        lines.slice(0, 4).forEach(function (y) {
          var r = ruleText(y.rule, win);
          out.push(line(y.what === 'cap' && y.to > y.from ? 'ok' : 'soft', y.what === 'start' ? 'clock' : 'chart', y.what === 'start' ? t('hr_e_start', { to: hm(y.to), from: hm(y.from), rule: r }) : y.what === 'cap' ? t('hr_e_cap', { to: dur(y.to), from: dur(y.from), rule: r }) : t('hr_e_week', { to: dur(y.to) }), y.n > 1 ? t('hr_e_days', { n: y.n, from: F.day(y.day), to: F.day(y.last) }) : F.day(y.day)));
        });
        if (lines.length > 4) { out.push(line('plain', 'info', t('hr_e_more', { n: lines.length - 4 }))); }
        var a = base.days[sel].after.surplus, b = x.after.surplus;
        if (!base.thin && a !== b) { out.push(line('plain', 'clock', t('hr_e_stock', { from: core.fmtSignedHM(a), to: core.fmtSignedHM(b) }))); }
      }
      ui.mount(effect, h('ul', null, out));
    }

    /* ---------- Schnitt und Ersatzruhetage ---------- */
    function renderLower() {
      var weeks = core.hrWeeks(model, win).filter(function (w, i) { return i || w.net || w.allow; }), push = weeks.filter(function (w) { return w.over > 0; }).sort(function (a, b) { return b.over - a.over || (a.monday < b.monday ? -1 : 1); });
      var body = [];
      if (weeks.length) { body.push(weekChart(weeks)); }
      body.push(h('p', { 'class': 'tg-hint' }, t(push.length ? 'hr_push' : 'hr_push_none')));
      if (push.length) {
        var row = function (w) {
          return h('li', null, h('a', { href: '#/week?d=' + w.monday }, h('b', null, t('hr_wk', { n: core.isoWeek(w.monday).week, day: core.fmtDayMonth(w.monday, F.lang()) })), h('em', null, '+' + dur(w.over)), h('span', null, t('hr_out', { date: core.fmtDayMonth(w.out, F.lang()) + ' ' + w.out.slice(0, 4) }))));
        };
        body.push(h('ul', { 'class': 'tg-hr__push' }, push.slice(0, 5).map(row)));
        if (push.length > 5) { body.push(h('details', { 'class': 'tg-hr__rest' }, h('summary', null, t('hr_push_more', { n: push.length - 5 })), h('ul', { 'class': 'tg-hr__push' }, push.slice(5).map(row)))); }
      }
      var duties = core.hrDuties(model, base), cut = core.addDays(model.today, -28);
      var show = duties.filter(function (u) { return u.status === 'due' || (u.status === 'missed' && u.until >= cut) || u.until >= model.today; }).sort(function (a, b) { return a.until < b.until ? -1 : 1; });
      var suns = duties.length ? model.past.slice(Math.max(0, model.past.length - 182)).filter(function (p, i) { return p[3] && core.dow(core.addDays(model.anchor, i - Math.min(182, model.past.length))) === 6; }).length : 0;
      var rest = show.length ? h('ul', { 'class': 'tg-hr__duty' }, show.slice(0, 8).map(function (u) {
        var key = u.status === 'ok' ? (u.freePlan ? 'okplan' : 'ok') : u.status;
        return h('li', { 'class': 'is-' + u.status }, ui.icon(u.status === 'ok' ? 'check' : 'warn', 20), h('div', null, h('b', null, F.day(u.day) + ' · ' + t(u.sunday ? 'hr_sunday' : 'hr_holiday')), h('span', null, t('hr_d_' + key, { date: F.day(u.status === 'ok' ? u.free : u.until) }))));
      })) : h('div', { 'class': 'tg-ok' }, ui.icon('check', 20), h('span', null, t('hr_duty_none')));
      ui.mount(lower, [M.card(t('hr_avg_t', { win: t('hr_win_' + win) }), body), M.card(t('hr_duty_t'), [rest, h('p', { 'class': 'tg-hint' }, t('hr_duty_h') + (suns ? ' ' + t('hr_suns', { n: suns }) : ''))])]);
    }
    function weekChart(weeks) {
      var w = 560, H2 = 168, top = 3600, pb = 22, pt = 8, bw = w / weeks.length, y = function (m) { return pt + (1 - Math.min(m, top) / top) * (H2 - pt - pb); };
      weeks.forEach(function (x) { top = Math.max(top, x.net); });
      var g = s('svg', { viewBox: '0 0 ' + w + ' ' + H2, 'class': 'tg-hr__weeks', role: 'img', 'aria-label': t('hr_weeks_aria', { n: weeks.length, m: weeks.filter(function (x) { return x.over > 0; }).length }) });
      weeks.forEach(function (x, i) {
        var a = s('g', null, s('title', { text: t('hr_wk', { n: core.isoWeek(x.monday).week, day: core.fmtDayMonth(x.monday, F.lang()) }) + ': ' + dur(x.net) + ' / ' + dur(x.allow) }));
        a.appendChild(s('rect', { x: i * bw, y: pt, width: bw, height: H2 - pt - pb, fill: 'transparent' }));
        var lim = Math.min(x.net, x.allow);
        a.appendChild(s('rect', { x: i * bw + bw * 0.16, y: y(lim), width: bw * 0.68, height: y(0) - y(lim), 'class': 'tg-hr__wb', rx: 2 }));
        if (x.over > 0) { a.appendChild(s('rect', { x: i * bw + bw * 0.16, y: y(x.net), width: bw * 0.68, height: y(lim) - y(x.net), 'class': 'tg-hr__wb is-over', rx: 2 })); }
        a.appendChild(s('line', { x1: i * bw + 1, x2: (i + 1) * bw - 1, y1: y(x.allow), y2: y(x.allow), 'class': 'tg-hr__wl' }));
        g.appendChild(a);
        if (i % (weeks.length > 12 ? 4 : 1) === 0 && i * bw < w - 50) { g.appendChild(s('text', { x: i * bw + 2, y: H2 - 5, 'class': 'tg-hr__axis', text: core.fmtDayMonth(x.monday, F.lang()) })); }
      });
      return h('div', null, g, h('p', { 'class': 'tg-hint' }, t('hr_weeks_h')));
    }

    /* ---------- Leben ---------- */
    var wasSmall = null, lastW = 0, onResize = ui.debounce(function () { if (stage.clientWidth && stage.clientWidth !== lastW) { lastW = stage.clientWidth; if (wasSmall !== narrow()) { page = 0; wasSmall = narrow(); } build(); } }, 120);
    root.addEventListener('resize', onResize);
    ctx.onLeave(function () { root.removeEventListener('resize', onResize); root.cancelAnimationFrame(raf); });
    var start0 = { now: model.nowMin, net: model.days[0].net, pause: model.days[0].pause };
    ctx.every(60000, function () {
      if (drag) { return; }
      var gone = Math.floor((Date.now() - loaded) / 60000), d = model.days[0];
      if (!Object.keys(pins).length && (gone >= 30 || core.hrWall(model.days[0], model.nowMin) < 1440 && start0.now + gone >= d.len && model.anchor === model.today)) { ctx.reload(); return; }
      model.nowMin = start0.now + gone;
      if (d.state === 'running') { if (d.onPause) { d.pause = start0.pause + gone; } else { d.net = start0.net + gone; } }
      solve(); if (!hero.contains(root.document.activeElement)) { renderHero(); } paint(true);
    });
    solve(); renderHero(); renderNotes(); renderLower(); ui.mount(rules, rulesCard());
    root.setTimeout(function () { if (ctx.isCurrent()) { lastW = stage.clientWidth; wasSmall = narrow(); build(); } }, 0);
    return wrap;
  }

  function rulesCard() {
    return h('section', { 'class': 'tg-card tg-hr__law' }, h('p', { 'class': 'tg-hr__legal' }, ui.icon('info', 20), h('span', null, h('b', null, t('hr_legal_t')), ' ', t('hr_legal'))),
      h('details', null, h('summary', null, t('hr_how')), h('ul', { 'class': 'tg-bullets' }, [1, 2, 3, 4, 5, 6, 7].map(function (n) { return h('li', null, t('hr_law_' + n)); })),
        h('p', null, h('a', { href: 'https://www.gesetze-im-internet.de/arbzg/', target: '_blank', rel: 'noopener noreferrer' }, t('hr_law_link')))));
  }

  /* ======================= Team (nur Chefs) ======================= */
  function teamView(r) {
    var by = { now: [], soon: [], ok: [], none: [] }, cmp = function (a, b) { return a.name.localeCompare(b.name, F.lang()); };
    r.people.forEach(function (p) { (by[p.level] || by.ok).push(p); });
    function person(p) {
      return h('li', { 'class': 'tg-hr__p is-' + p.level }, h('span', { 'class': 'tg-avatar', 'aria-hidden': 'true' }, core.initials(p.name)),
        h('div', { 'class': 'tg-hr__pn' }, h('b', null, p.name), h('ul', null, p.reasons.map(function (k) { return h('li', null, t('hr_why_' + k, { cap: dur(p.capMin), net: dur(p.netMin), left: dur(p.leftMin), avg: p.avgMin === null ? '' : dur(p.avgMin), stock: dur(Math.abs(p.surplusMin)), week: dur(p.weekMin) })); }))),
        h('div', { 'class': 'tg-hr__pv' }, h('p', null, h('span', null, t('hr_p_left')), ' ', h('b', null, dur(p.leftMin))), h('p', null, h('span', null, t('hr_p_avg')), ' ', h('b', null, p.avgMin === null ? '–' : dur(p.avgMin)))));
    }
    var out = [h('p', { 'class': 'tg-lead' }, t('hr_team_p'))];
    ['now', 'soon'].forEach(function (k) {
      var l = by[k].sort(cmp);
      out.push(M.card(t('hr_g_' + k) + ' (' + l.length + ')', l.length ? h('ul', { 'class': 'tg-hr__people' }, l.map(person)) : h('div', { 'class': 'tg-ok' }, ui.icon('check', 20), h('span', null, t('hr_g_empty')))));
    });
    ['ok', 'none'].forEach(function (k) {
      var l = by[k].sort(cmp);
      if (l.length) { out.push(h('details', { 'class': 'tg-card tg-hr__calm' }, h('summary', null, t('hr_g_' + k) + ' (' + l.length + ')'), h('p', null, l.map(function (p) { return p.name; }).join(', ')))); }
    });
    if (r.truncated) { out.push(h('p', { 'class': 'tg-hint' }, t('hr_team_cut', { n: r.people.length }))); }
    out.push(h('p', { 'class': 'tg-hint' }, t('hr_team_h')));
    return h('div', { 'class': 'tg-hr' }, out);
  }
})(typeof self !== 'undefined' ? self : this);
