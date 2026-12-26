/* TimeGuardian – Lebenszeit-Uhr: ein Jahr auf einem 24-Stunden-Zifferblatt, gemessen an dem, was dir wichtig ist. */
(function (root) {
  'use strict';
  var TG = root.TG = root.TG || {};
  var core = TG.core, ui = TG.ui, api = TG.api, h = ui.h, s = ui.s, M = TG.main, F = M.F;
  var t = function (k, p) { return TG.i18n.t(k, p); };
  var views = TG.views = TG.views || {};
  var C = 280, R0 = 86, R1 = 226, RANGES = [91, 182, 366], MIN_DAYS = 5, MAX_P = 6;

  function clock(min) { return core.pad(Math.floor(min / 60) % 24) + ':' + core.pad(min % 60); }
  function mins(m) { return m < 60 ? m + ' min' : core.fmtHM(m); }
  function span(d) { return d.blocks.map(function (b) { return clock(b[0]) + '–' + clock(b[1]); }).join(', '); }
  function daysText(mask) {
    var names = F.dayNames(), on = [0, 1, 2, 3, 4, 5, 6].filter(function (i) { return mask >> i & 1; });
    if (on.length === 7) { return t('lc_everyday'); }
    var run = on.length > 2 && on[on.length - 1] - on[0] === on.length - 1;
    return run ? names[on[0]] + '–' + names[on[on.length - 1]] : on.map(function (i) { return names[i]; }).join(', ');
  }
  function clean(p, i) {
    if (!p || (p.type !== 'end' && p.type !== 'start')) { return null; }
    var int = function (v, a, b) { return typeof v === 'number' && v % 1 === 0 && v >= a && v <= b; };
    if (!int(p.time, 0, 1439) || !int(p.days, 1, 127) || !int(p.travel, 0, 240)) { return null; }
    return { id: i, name: typeof p.name === 'string' ? p.name.slice(0, 40) : '', type: p.type, time: p.time, days: p.days, travel: p.travel };
  }
  function pName(p) { return p.name || t(p.type === 'start' ? 'lc_p_morning' : 'lc_p_evening'); }
  function rule(p) { return daysText(p.days) + ' · ' + t(p.type === 'start' ? 'lc_rule_start' : 'lc_rule_end', { time: clock(p.time) }) + (p.travel ? ' · ' + t('lc_rule_travel', { n: p.travel }) : ''); }

  views.lifeclock = { title: 'lc_title', render: function (ctx) {
    var KEY = 'tg.life.' + ctx.me.uid, saved = {};
    try { saved = JSON.parse(api.store('get', KEY) || '{}') || {}; } catch (e) { saved = {}; }
    var list = (Array.isArray(saved.p) ? saved.p : []).map(clean).filter(Boolean).slice(0, MAX_P);
    if (!list.length) { list = [{ id: 0, name: '', type: 'end', time: 1080, days: 31, travel: 0 }]; }
    var sel = Math.min(Math.max(0, saved.sel | 0), list.length - 1), range = RANGES.indexOf(saved.range) >= 0 ? saved.range : 182;
    var data = null, days = [], cursor = null, wrap = h('div', { 'class': 'tg-lc' });

    function save() { list.forEach(function (p, i) { p.id = i; }); api.store('set', KEY, JSON.stringify({ p: list, sel: sel, range: range })); }

    function draw() {
      days = data.days.filter(function (d) { return d.day >= core.addDays(data.today, -range); });
      cursor = null;
      if (data.days.length < MIN_DAYS) {
        ui.mount(wrap, h('section', { 'class': 'tg-card tg-lc__none' }, M.empty(t('lc_thin', { n: data.days.length, min: MIN_DAYS }), 'clock'), h('p', { 'class': 'tg-hint' }, t('lc_intro')), h('a', { 'class': 'tg-btn tg-btn--primary', href: '#/today' }, t('nav_today'))));
        return;
      }
      var keep = wrap.contains(root.document.activeElement) ? root.document.activeElement.getAttribute('data-f') : null;
      var p = list[sel], st = core.lifeStats(days, p);
      ui.mount(wrap, [hero(p, st), promises(), h('div', { 'class': 'tg-lc__cols' }, misses(p, st), weekdays(p))]);
      if (keep) { var again = wrap.querySelector('[data-f="' + keep + '"]'); if (again) { again.focus({ preventScroll: true }); } }
    }

    /* ---------- Zifferblatt ---------- */
    function dial(p, st) {
      var N = days.length, step = Math.min(9, (R1 - R0) / Math.max(1, N)), base = R1 - step * N;
      var rad = function (i) { return Math.round((base + step * (i + 0.5)) * 100) / 100; };
      var svg = s('svg', { viewBox: '0 0 ' + (2 * C) + ' ' + (2 * C), 'class': 'tg-lc__dial', role: 'slider', tabindex: '0', 'aria-label': t('lc_dial', { n: N }), 'aria-valuemin': '1', 'aria-valuemax': String(Math.max(1, N)), 'aria-valuenow': String(Math.max(1, N)), 'data-f': 'dial' });
      var mid = (R0 + R1) / 2, limit = p.type === 'start' ? p.time + p.travel : p.time - p.travel;
      svg.appendChild(s('circle', { cx: C, cy: C, r: mid, 'class': 'tg-lc__face', 'stroke-width': R1 - R0 + 12 }));
      // „deine Zeit“: ab Feierabend bis Mitternacht bzw. von Mitternacht bis zum Arbeitsbeginn
      var zone = p.type === 'start' ? core.dialArc(0, p.time, mid, C) : core.dialArc(p.time, 1440, mid, C);
      if (zone) { svg.appendChild(s('path', { d: zone, 'class': 'tg-lc__zone', 'stroke-width': R1 - R0 + 12 })); }
      for (var m = 0; m < 1440; m += 60) {
        var big = m % 180 === 0, a = core.dialPoint(m, R1 + 8, C), z = core.dialPoint(m, R1 + (big ? 17 : 12), C);
        svg.appendChild(s('line', { x1: a[0], y1: a[1], x2: z[0], y2: z[1], 'class': 'tg-lc__tick' }));
        if (big) { var q = core.dialPoint(m, R1 + 34, C); svg.appendChild(s('text', { x: q[0], y: q[1] + 5, 'class': 'tg-lc__hour', 'text-anchor': 'middle', text: core.pad(m / 60) })); }
      }
      var rings = s('g', { 'class': 'tg-lc__rings', 'aria-hidden': 'true' }), w = Math.max(1, step * (step > 3 ? 0.72 : 1.15));
      days.forEach(function (d, i) {
        var j = core.lifeJudge(d, p), r = rad(i);
        // Alter als Farbe: außen (neu) Primärfarbe, nach innen violett
        var g = s('g', { style: 'animation-delay:' + Math.round(i / N * 700) + 'ms;--age:' + Math.round(N < 2 ? 100 : i / (N - 1) * 100) + '%' });
        d.blocks.forEach(function (b) {
          var parts = [[b[0], b[1], j ? 'work' : 'other']];
          if (j && !j.ok) {
            parts = p.type === 'start' ? [[b[0], Math.min(b[1], limit), 'miss'], [Math.max(b[0], limit), b[1], 'work']] : [[b[0], Math.min(b[1], limit), 'work'], [Math.max(b[0], limit), b[1], 'miss']];
          }
          parts.forEach(function (x) { if (x[1] > x[0]) { g.appendChild(s('path', { d: core.dialArc(x[0], x[1], r, C), 'class': 'tg-lc__arc is-' + x[2], 'stroke-width': (x[2] === 'miss' ? Math.max(3, w) : w).toFixed(2) })); } });
        });
        rings.appendChild(g);
      });
      svg.appendChild(rings);
      var h1 = core.dialPoint(p.time, R0 - 6, C), h2 = core.dialPoint(p.time, R1 + 6, C);
      svg.appendChild(s('line', { x1: h1[0], y1: h1[1], x2: h2[0], y2: h2[1], 'class': 'tg-lc__hand' }));
      var hi = s('g', { 'class': 'tg-lc__hi', 'aria-hidden': 'true' }); svg.appendChild(hi);
      var l1 = s('text', { x: C, y: C - 30, 'class': 'tg-lc__c1', 'text-anchor': 'middle' }), l2 = s('text', { x: C, y: C + 18, 'class': 'tg-lc__c2', 'text-anchor': 'middle' }), l3 = s('text', { x: C, y: C + 46, 'class': 'tg-lc__c3', 'text-anchor': 'middle' });
      [l1, l2, l3].forEach(function (x) { svg.appendChild(x); });
      var open = h('a', { 'class': 'tg-link tg-lc__open', hidden: '' });

      function show(i) {
        cursor = i;
        ui.clear(hi);
        if (i === null) {
          l1.textContent = t('lc_kept'); l2.textContent = st.n ? st.rate + ' %' : '–'; l3.textContent = t('lc_of', { kept: st.kept, n: st.n });
          l2.setAttribute('class', 'tg-lc__c2'); open.setAttribute('hidden', '');
          svg.setAttribute('aria-valuenow', String(Math.max(1, N))); svg.setAttribute('aria-valuetext', l1.textContent + ' ' + l2.textContent + ', ' + l3.textContent);
          return;
        }
        var d = days[i], j = core.lifeJudge(d, p), r = rad(i);
        hi.appendChild(s('circle', { cx: C, cy: C, r: r, 'class': 'tg-lc__guide' }));
        d.blocks.forEach(function (b) { hi.appendChild(s('path', { d: core.dialArc(b[0], b[1], r, C), 'class': 'tg-lc__arc is-hi' + (j && !j.ok ? ' is-miss' : ''), 'stroke-width': Math.max(5, w) })); });
        l1.textContent = F.day(d.day); l2.textContent = clock(d.blocks[0][0]) + '–' + clock(d.blocks[d.blocks.length - 1][1]); l2.setAttribute('class', 'tg-lc__c2 is-day');
        l3.textContent = !j ? t('lc_free_rule') : j.ok ? t('lc_ok') : t('lc_over', { time: mins(j.over) });
        open.setAttribute('href', '#/week?d=' + d.day); open.textContent = t('lc_open', { day: F.day(d.day) }); open.removeAttribute('hidden');
        svg.setAttribute('aria-valuenow', String(i + 1)); svg.setAttribute('aria-valuetext', F.dayLong(d.day) + ', ' + span(d) + ', ' + l3.textContent);
      }
      function hit(e) {
        if (!N) { return; }
        var box = svg.getBoundingClientRect(), x = (e.clientX - box.left) / box.width * 2 * C - C, y = (e.clientY - box.top) / box.height * 2 * C - C;
        var r = Math.sqrt(x * x + y * y);
        if (r < base - 6 || r > R1 + 6) { return; }
        var i = core.clamp(Math.floor((r - base) / step), 0, N - 1);
        if (i !== cursor) { show(i); }
      }
      svg.addEventListener('pointermove', function (e) { if (e.pointerType === 'mouse') { hit(e); } });
      svg.addEventListener('pointerdown', hit);
      svg.addEventListener('keydown', function (e) {
        if (!N) { return; }
        var at = cursor === null ? N : cursor, to = { ArrowLeft: at - 1, ArrowDown: at - 1, ArrowRight: at + 1, ArrowUp: at + 1, PageDown: at - 5, PageUp: at + 5, Home: 0, End: N - 1 }[e.key];
        if (e.key === 'Escape') { e.preventDefault(); show(null); return; }
        if (e.key === 'Enter' && cursor !== null) { ctx.go('week', { d: days[cursor].day }); return; }
        if (to === undefined) { return; }
        e.preventDefault(); show(core.clamp(to, 0, N - 1));
      });
      show(null);
      return h('figure', { 'class': 'tg-lc__fig' }, svg, h('figcaption', null, h('span', { 'class': 'tg-hint' }, t('lc_ring_hint')), open));
    }

    /* ---------- Kopf ---------- */
    function hero(p, st) {
      var title = !st.n ? t('lc_h_none') : p.type === 'start' ? t('lc_h_start', { time: clock(p.time), kept: st.kept, n: st.n }) : t('lc_h_end', { time: clock(p.time), kept: st.kept, n: st.n });
      var lines = [];
      if (st.n) { lines.push(st.kept === st.n ? t('lc_all') : st.streak > 1 ? t('lc_streak', { n: st.streak }) : t('lc_best', { n: st.best })); }
      var drift = core.lifeDrift(data.days, data.today), notes = [];
      if (st.better) {
        notes.push(h('div', { 'class': 'tg-lc__tip' }, ui.icon('spark', 20), h('div', null, h('b', null, t('lc_better_t', { time: clock(st.better.start) })), h('span', null, t('lc_better', { kept: st.better.kept, n: st.n }))),
          h('a', { 'class': 'tg-link', href: '#/elastic' }, t('nav_elastic'))));
      }
      if (drift) {
        var d = drift.diffEnd, key = d >= 10 ? 'lc_drift_later' : d <= -10 ? 'lc_drift_earlier' : 'lc_drift_same';
        notes.push(h('div', { 'class': 'tg-lc__tip' + (d >= 10 ? ' is-later' : '') }, ui.icon(d >= 10 ? 'moon' : 'sun', 20), h('div', null, h('b', null, t(key, { n: Math.abs(d) })), h('span', null, t('lc_drift', { time: clock(drift.end), n: drift.n, m: drift.m })))));
      }
      var legend = h('ul', { 'class': 'tg-lc__legend' }, ['work', 'miss', 'zone', 'other'].map(function (k) { return h('li', null, h('i', { 'class': 'tg-lc__key is-' + k }), t('lc_l_' + k)); }));
      var seg = h('div', { 'class': 'tg-seg', role: 'group', 'aria-label': t('lc_range') }, RANGES.map(function (r, i) {
        return h('button', { type: 'button', 'class': 'tg-seg__btn' + (r === range ? ' is-active' : ''), 'aria-pressed': r === range ? 'true' : 'false', 'data-f': 'r' + r, onclick: function () { range = r; save(); draw(); } }, t('lc_range_' + i));
      }));
      return h('section', { 'class': 'tg-card tg-lc__hero' }, dial(p, st), h('div', { 'class': 'tg-lc__words' },
        h('p', { 'class': 'tg-lc__kicker' }, pName(p)), h('h2', { 'class': 'tg-lc__title' }, title), h('p', { 'class': 'tg-lc__sub' }, lines.join(' ')),
        h('div', { 'class': 'tg-lc__tips' }, notes), seg, legend));
    }

    /* ---------- Versprechen ---------- */
    function promises() {
      var cards = list.map(function (p, i) {
        var st = core.lifeStats(days, p);
        return h('button', { type: 'button', 'class': 'tg-lc__p' + (i === sel ? ' is-active' : ''), 'aria-pressed': i === sel ? 'true' : 'false', 'data-f': 'p' + i, onclick: function () { sel = i; save(); draw(); } },
          h('span', { 'class': 'tg-lc__pname' }, pName(p)), h('b', null, st.n ? st.rate + ' %' : '–'), h('span', { 'class': 'tg-lc__prule' }, rule(p)),
          h('span', { 'class': 'tg-lc__bar', 'aria-hidden': 'true' }, h('i', { style: 'width:' + (st.rate || 0) + '%' })));
      });
      var tools = [];
      if (list.length < MAX_P) { tools.push(tool('add', t('lc_add'), 'plus', function () { edit(null); })); }
      tools.push(tool('edit', t('edit'), 'edit', function () { edit(sel); }));
      if (list.length > 1) { tools.push(tool('del', t('delete'), 'trash', function () { list.splice(sel, 1); sel = 0; save(); draw(); })); }
      return M.card(t('lc_promises'), [h('p', { 'class': 'tg-hint' }, t('lc_promises_h')), h('div', { 'class': 'tg-lc__ps' }, cards), h('div', { 'class': 'tg-btnrow' }, tools)]);
    }
    function tool(key, label, icon, fn) { var b = M.btn(label, icon, fn, 'tg-btn--sm'); b.setAttribute('data-f', key); return b; }
    function edit(index) {
      var p = index === null ? { name: '', type: 'end', time: 1020, days: 31, travel: 0 } : list[index];
      var name = h('input', { type: 'text', maxlength: '40', 'class': 'tg-input', value: p.name, placeholder: t('lc_name_ph'), autocomplete: 'off' });
      var type = ui.select([['end', t('lc_type_end')], ['start', t('lc_type_start')]], p.type, { 'class': 'tg-input' });
      var time = h('input', { type: 'time', 'class': 'tg-input', value: clock(p.time) });
      var travel = h('input', { type: 'number', min: '0', max: '240', step: '5', 'class': 'tg-input', value: String(p.travel), inputmode: 'numeric' });
      var mask = p.days, err = h('div', { 'class': 'tg-formerr', role: 'alert', hidden: '' });
      var boxes = h('div', { 'class': 'tg-lc__days', role: 'group', 'aria-label': t('lc_days') }, F.dayNames().map(function (n, i) {
        var b = h('button', { type: 'button', 'class': 'tg-lc__dbtn', 'aria-pressed': mask >> i & 1 ? 'true' : 'false', onclick: function () { mask ^= 1 << i; b.setAttribute('aria-pressed', mask >> i & 1 ? 'true' : 'false'); } }, n);
        return b;
      }));
      var body = h('div', { 'class': 'tg-form' }, ui.field(t('lc_name'), name), ui.field(t('lc_type'), type), ui.field(t('lc_time'), time),
        h('div', { 'class': 'tg-field' }, h('label', null, t('lc_days')), boxes), ui.field(t('lc_travel'), travel, t('lc_travel_h')), err);
      ui.modal(t(index === null ? 'lc_add' : 'lc_edit'), body, [{ label: t('cancel'), value: null }, { label: t('save'), primary: true, action: function (box, close) {
        var next = clean({ name: name.value.trim(), type: type.value, time: core.parseClock(time.value), days: mask, travel: parseInt(travel.value, 10) || 0 }, 0);
        if (!next) { err.textContent = t('lc_invalid'); err.removeAttribute('hidden'); return; }
        if (index === null) { list.push(next); sel = list.length - 1; } else { list[index] = next; }
        save(); close(true); draw();
      } }]);
    }

    /* ---------- Belege ---------- */
    function misses(p, st) {
      var body;
      if (!st.n) { body = h('p', { 'class': 'tg-hint' }, t('lc_h_none')); }
      else if (!st.misses.length) { body = h('div', { 'class': 'tg-ok' }, ui.icon('check', 20), h('span', null, t('lc_all'))); }
      else {
        body = h('div', null, h('ul', { 'class': 'tg-lc__miss' }, st.misses.slice(0, 8).map(function (x) {
          return h('li', null, h('a', { href: '#/week?d=' + x.day }, h('b', null, F.day(x.day)), h('span', null, clock(x.first) + '–' + clock(x.last)), h('em', null, t('lc_over', { time: mins(x.over) }))));
        })), st.misses.length > 8 ? h('p', { 'class': 'tg-hint' }, t('lc_more', { n: st.misses.length - 8 })) : null);
      }
      return M.card(t('lc_misses'), body);
    }
    function weekdays(p) {
      var rows = core.lifeWeekdays(days).filter(function (w) { return w.n; });
      var lo = 360, hi = 1200;
      rows.forEach(function (w) { if (w.first !== null) { lo = Math.min(lo, Math.floor(w.first / 60) * 60); hi = Math.max(hi, Math.ceil(w.last / 60) * 60); } });
      lo = Math.min(lo, Math.floor(p.time / 60) * 60); hi = Math.max(hi, Math.ceil(p.time / 60) * 60);
      var pc = function (m) { return (m - lo) / (hi - lo) * 100; };
      var body = h('ul', { 'class': 'tg-lc__wd' }, rows.map(function (w) {
        var on = p.days >> w.dow & 1;
        return h('li', null, h('b', null, F.dayNames()[w.dow]),
          h('span', { 'class': 'tg-lc__track', 'aria-hidden': 'true' }, w.first === null ? null : h('i', { style: 'left:' + pc(w.first) + '%;width:' + (pc(w.last) - pc(w.first)) + '%' }), on ? h('u', { style: 'left:' + pc(p.time) + '%' }) : null),
          h('span', { 'class': 'tg-lc__wdt' }, w.first === null ? t('lc_few', { n: w.n }) : clock(w.first) + '–' + clock(w.last)));
      }));
      return M.card(t('lc_weekdays'), [body, h('p', { 'class': 'tg-hint' }, t('lc_weekdays_h') + (data.open ? ' ' + t('lc_open_days', { n: data.open }) : ''))]);
    }

    return api.lifeclock().then(function (r) { data = r; draw(); return wrap; });
  } };
})(typeof self !== 'undefined' ? self : this);
