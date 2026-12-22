/* TimeGuardian – Ansicht Brückentage-Planer: Jahresring, Wünsche, Vorschläge. Gerechnet wird auf dem Server (Domain\BridgePlan). */
(function (root) {
  'use strict';
  var TG = root.TG = root.TG || {};
  var core = TG.core, ui = TG.ui, api = TG.api, h = ui.h, s = ui.s, M = TG.main, F = M.F;
  var t = function (k, p) { return TG.i18n.t(k, p); };
  var views = TG.views = TG.views || {};
  var TAU = Math.PI * 2, SEAM = 0.05; // Lücke zwischen Dezember und Januar (Bogenmaß)
  // Strahllänge je Tag, bezogen auf einen Ring von 640 px
  var R0 = 184, LEN = { w: 5, o: 13, h: 38, x: 3, v: 30, p: 30, f: 30, s: 18, t: 18, V: 86, G: 86, F: 64, H: 76 };
  var GAPS = [0, 7, 14, 28, 42, 56];

  function reduced() { try { return root.matchMedia('(prefers-reduced-motion: reduce)').matches; } catch (e) { return false; } }
  function range(a, b) { return a === b ? core.fmtDayMonth(a, F.lang()) : core.fmtDayMonth(a, F.lang()) + ' – ' + core.fmtDayMonth(b, F.lang()); }
  function wdRange(a, b) { return a === b ? F.day(a) : F.day(a) + ' – ' + F.day(b); }
  function nDays(n) { return t(n === 1 ? 'br_day_1' : 'br_day_n', { n: n }); }

  /* ---------- Jahresring ---------- */
  function yearRing(onHover, onPick) {
    var el = h('div', { 'class': 'tg-yr' }), svg = null, center = h('div', { 'class': 'tg-yr__c' });
    var res = null, plan = null, size = 0, geo = null, rays = [], cur = [], state = [], raf = 0, hot = -1;
    var gBlocks, gRays, gLabels;

    function ang(i) { return -Math.PI / 2 + SEAM / 2 + (i + 0.5) * (TAU - SEAM) / res.days.length; }
    function pt(r, a) { return (geo.c + r * Math.cos(a)).toFixed(2) + ' ' + (geo.c + r * Math.sin(a)).toFixed(2); }
    function sector(i0, i1, r0, r1) {
      var half = (TAU - SEAM) / res.days.length / 2, a = ang(i0) - half, b = ang(i1) + half, big = b - a > Math.PI ? 1 : 0;
      return 'M' + pt(r0, a) + ' L' + pt(r1, a) + ' A' + r1 + ' ' + r1 + ' 0 ' + big + ' 1 ' + pt(r1, b) + ' L' + pt(r0, b) + ' A' + r0 + ' ' + r0 + ' 0 ' + big + ' 0 ' + pt(r0, a) + ' Z';
    }
    function place(i) {
      var a = rays[i].a, r = geo.r + cur[i];
      rays[i].el.setAttribute('x2', (geo.c + r * Math.cos(a)).toFixed(2));
      rays[i].el.setAttribute('y2', (geo.c + r * Math.sin(a)).toFixed(2));
    }
    function build() {
      size = Math.round(core.clamp(el.clientWidth || 560, 260, 600));
      var margin = size < 420 ? 20 : 24, k;
      // Ring so groß wie möglich: Strahl + Beschriftung müssen hineinpassen
      k = (size / 2 - margin) / (R0 + LEN.V);
      geo = { c: size / 2, r: R0 * k, k: k };
      svg = s('svg', { viewBox: '0 0 ' + size + ' ' + size, width: size, height: size, 'class': 'tg-yr__svg', role: 'img', 'aria-label': '' });
      gBlocks = s('g'); gRays = s('g'); gLabels = s('g', { 'class': 'tg-yr__labels' });
      svg.appendChild(gBlocks);
      svg.appendChild(gRays);
      var first = core.parseDay(res.year + '-01-01'), w = (TAU * geo.r / res.days.length * 0.62).toFixed(2);
      rays = []; cur = []; state = [];
      for (var i = 0; i < res.days.length; i++) {
        var a = ang(i), day = core.fmtDay(first + i * core.DAY_MS);
        var ln = s('line', { x1: (geo.c + geo.r * Math.cos(a)).toFixed(2), y1: (geo.c + geo.r * Math.sin(a)).toFixed(2), 'stroke-width': w, 'class': 'tg-yr__d' });
        rays.push({ el: ln, a: a, day: day });
        cur.push(0); state.push('');
        gRays.appendChild(ln);
        place(i);
      }
      for (var m = 1; m <= 12; m++) {
        var ym = res.year + '-' + core.pad(m), a0 = Math.round((core.parseDay(ym + '-01') - first) / core.DAY_MS), mid = ang(a0 + (core.daysInMonth(ym) - 1) / 2), rr = geo.r - (size < 420 ? 13 : 17);
        svg.appendChild(s('text', { x: (geo.c + rr * Math.cos(mid)).toFixed(1), y: (geo.c + rr * Math.sin(mid)).toFixed(1), 'class': 'tg-yr__m', 'text-anchor': 'middle', 'dominant-baseline': 'central' }, core.fmtMonthShort(ym, F.lang()).replace('.', '')));
        if (a0 > 0) { var b = ang(a0 - 0.5); svg.appendChild(s('path', { d: 'M' + pt(geo.r - 7, b) + ' L' + pt(geo.r - 2, b), 'class': 'tg-yr__tick' })); }
      }
      if (res.today.slice(0, 4) === String(res.year)) {
        var ta = ang(Math.round((core.parseDay(res.today) - first) / core.DAY_MS));
        svg.appendChild(s('circle', { cx: (geo.c + (geo.r - 5) * Math.cos(ta)).toFixed(1), cy: (geo.c + (geo.r - 5) * Math.sin(ta)).toFixed(1), r: 3.5, 'class': 'tg-yr__today' }, s('title', null, t('today_btn'))));
      }
      svg.appendChild(gLabels);
      ui.mount(el, [svg, center]);
      el.style.setProperty('--inner', Math.round((geo.r - (size < 420 ? 26 : 34)) * 2) + 'px');
    }
    function paint(i, c) { rays[i].el.setAttribute('class', 'tg-yr__d tg-yr__d--' + c + (c >= 'A' && c <= 'Z' ? ' is-up' : '')); state[i] = c; }
    function update() {
      var days = core.bridgeDays(res, plan), from = cur.slice(), to = days.map(function (d) { return LEN[d.c] * geo.k; });
      if (raf) { root.cancelAnimationFrame(raf); raf = 0; }
      // wachsende Tage bekommen ihre Farbe sofort, schrumpfende erst am Ende
      days.forEach(function (d, i) { if (to[i] >= from[i] || reduced()) { paint(i, d.c); } });
      drawBlocks();
      if (reduced() || !root.requestAnimationFrame) { days.forEach(function (d, i) { cur[i] = to[i]; place(i); }); return; }
      var t0 = null, MS = 420;
      raf = root.requestAnimationFrame(function step(ts) {
        if (t0 === null) { t0 = ts; }
        var busy = false;
        for (var i = 0; i < to.length; i++) {
          if (cur[i] === to[i]) { if (state[i] !== days[i].c) { paint(i, days[i].c); } continue; }
          var x = (ts - t0 - Math.min(days[i].far * 45, 260)) / MS; // wächst aus den freien Tagen heraus
          if (x >= 1) { cur[i] = to[i]; paint(i, days[i].c); } else { busy = true; cur[i] = from[i] + (to[i] - from[i]) * core.easeOutCubic(x); }
          place(i);
        }
        raf = busy ? root.requestAnimationFrame(step) : 0;
      });
    }
    function drawBlocks() {
      ui.clear(gBlocks); ui.clear(gLabels);
      var first = core.parseDay(res.year + '-01-01'), n = res.days.length, lastX = [], out = geo.r + LEN.V * geo.k;
      (plan ? plan.blocks : []).forEach(function (ref, k) {
        var b = res.blocks[ref.id], a = Math.max(0, Math.round((core.parseDay(b.from) - first) / core.DAY_MS)), z = Math.min(n - 1, Math.round((core.parseDay(b.to) - first) / core.DAY_MS));
        gBlocks.appendChild(s('path', { d: sector(a, z, geo.r - 1, out + 4), 'class': 'tg-yr__b', 'data-k': k }));
        var p = gBlocks.lastChild;
        p.addEventListener('pointerenter', function () { onHover(k); });
        p.addEventListener('pointerleave', function () { onHover(-1); });
        p.addEventListener('click', function () { onPick(k); });
        var mid = ang((a + z) / 2), rl = out + (size < 420 ? 11 : 14), x = geo.c + rl * Math.cos(mid), y = geo.c + rl * Math.sin(mid), wd = size < 420 ? 20 : 26;
        if (lastX.some(function (q) { return Math.abs(q[0] - x) < wd && Math.abs(q[1] - y) < 15; })) { return; }
        lastX.push([x, y]);
        gLabels.appendChild(s('text', { x: x.toFixed(1), y: y.toFixed(1), 'class': 'tg-yr__l', 'data-k': k, 'text-anchor': 'middle', 'dominant-baseline': 'central' }, String(b.daysOff)));
      });
    }
    function highlight(k) {
      hot = k;
      el.classList.toggle('has-hot', k >= 0);
      Array.prototype.forEach.call(svg.querySelectorAll('[data-k]'), function (x) { x.classList.toggle('is-hot', +x.getAttribute('data-k') === k); });
      var days = k >= 0 ? core.bridgeDays(res, plan) : [];
      rays.forEach(function (r, i) { r.el.classList.toggle('is-hot', k >= 0 && days[i].b === k); });
    }
    return {
      el: el, center: center, highlight: highlight,
      set: function (r, p, label) {
        var fresh = !res || res.year !== r.year || res.days.length !== r.days.length || !svg;
        res = r; plan = p; hot = -1;
        if (fresh) { build(); }
        svg.setAttribute('aria-label', label);
        el.classList.remove('has-hot');
        update();
      },
      resize: function () { if (res && Math.abs(Math.round(core.clamp(el.clientWidth || 560, 260, 600)) - size) > 1) { var lb = svg.getAttribute('aria-label'); build(); svg.setAttribute('aria-label', lb); update(); } },
      stop: function () { if (raf) { root.cancelAnimationFrame(raf); } }
    };
  }

  /* ---------- Ansicht ---------- */
  views.bridge = { title: 'br_title', render: function (ctx) {
    var KEY = 'tg.bridge.' + ctx.me.uid, saved = {};
    try { saved = JSON.parse(api.store('get', KEY) || '{}') || {}; } catch (e) { saved = {}; }
    var list = function (v) { return Array.isArray(v) ? v.filter(function (m) { return m >= 1 && m <= 12 && m % 1 === 0; }) : []; };
    var W = {
      year: /^\d{4}$/.test(ctx.params.y || '') ? ctx.params.y : '', style: ['short', 'mixed', 'long'].indexOf(saved.style) >= 0 ? saved.style : 'mixed', gap: GAPS.indexOf(saved.gap) >= 0 ? saved.gap : 7,
      prefer: list(saved.prefer), avoid: list(saved.avoid), flex: saved.flex === true, skip: []
    };
    var res = null, n = null, seq = 0;
    function query() { return { year: W.year, style: W.style, gap: W.gap, prefer: W.prefer.join(','), avoid: W.avoid.join(','), skip: W.skip.join(','), flex: W.flex ? '1' : undefined }; }
    function fetchPlan() {
      return api.bridge(query()).catch(function (e) {
        // Lesezeichen auf ein Jahr, das nicht mehr planbar ist
        if (e && e.code === 'validation' && W.year) { W.year = ''; return api.bridge(query()); }
        throw e;
      });
    }

    var wrap = h('div', { 'class': 'tg-grid tg-br' });
    var ring = yearRing(function (k) { focusBlock(k, false); }, function (k) { focusBlock(k, true); });
    var ctrl = h('div', { 'class': 'tg-br__ctrl' }), notes = h('div', { 'class': 'tg-br__notes' }), cards = h('div', { 'class': 'tg-br__cards' }), live = h('div', { 'class': 'sr-only', 'aria-live': 'polite' });
    var hero = h('section', { 'class': 'tg-card tg-br__hero' }, h('div', { 'class': 'tg-br__ringbox' }, ring.el, legend()), ctrl);
    var numOut = h('output', { 'class': 'tg-br__num' }), slider = h('input', { type: 'range', min: '0', step: '1', 'class': 'tg-br__range', id: 'tg-br-n' });
    slider.addEventListener('input', function () { n = +slider.value; show(); });

    function legend() {
      return h('ul', { 'class': 'tg-br__legend' }, [['V', 'br_l_vac'], ['G', 'kind_flex'], ['F', 'br_l_free'], ['h', 'br_l_hol'], ['v', 'br_l_abs'], ['o', 'br_l_we']].map(function (x) { return h('li', { 'class': 'tg-br__l' + x[0] }, h('i', { 'class': 'tg-br__key tg-br__key--' + x[0] }), t(x[1])); }));
    }
    function plan() { return res.plans[n] || res.plans[0]; }
    function reload() {
      var my = ++seq;
      api.store('set', KEY, JSON.stringify({ style: W.style, gap: W.gap, prefer: W.prefer, avoid: W.avoid, flex: W.flex }));
      hero.setAttribute('aria-busy', 'true');
      return fetchPlan().then(function (r) { if (my === seq && ctx.isCurrent()) { hero.removeAttribute('aria-busy'); take(r); } }, function (e) { if (my === seq) { hero.removeAttribute('aria-busy'); ui.toast(M.valMsg(e), 'err'); } });
    }
    var later = ui.debounce(reload, 180);

    function take(r) {
      var before = res; res = r;
      var max = r.plans.length - 1;
      // bei neuem Jahr alles verplanen, sonst die gewählte Zahl behalten
      if (!before || before.year !== r.year || n === null || n === before.plans.length - 1) { n = max; }
      n = Math.min(n, max);
      W.year = String(r.year);
      renderCtrl(); show();
    }

    /* ---- Wünsche ---- */
    function seg(label, items, active, onPick) {
      return h('div', { 'class': 'tg-seg', role: 'group', 'aria-label': label }, items.map(function (it) {
        return h('button', { type: 'button', 'class': 'tg-seg__btn' + (it[0] === active ? ' is-active' : ''), 'aria-pressed': it[0] === active ? 'true' : 'false', 'data-f': label + it[0], onclick: function () { if (it[0] !== active) { onPick(it[0]); } } }, it[1]);
      }));
    }
    function renderCtrl() {
      var active = root.document.activeElement, keep = active && ctrl.contains(active) ? (active.getAttribute('data-f') || active.id) : null;
      var max = res.plans.length - 1;
      slider.max = String(max); slider.value = String(n); slider.disabled = max === 0;
      var gap = ui.select(GAPS.map(function (g) { return [g, g === 0 ? t('br_gap_0') : g === 7 ? t('br_gap_1w') : t('br_gap_w', { n: g / 7 })]; }), W.gap, { 'class': 'tg-input', 'data-f': 'gap' });
      gap.addEventListener('change', function () { W.gap = +gap.value; later(); });
      var months = h('div', { 'class': 'tg-br__months', role: 'group', 'aria-label': t('br_months') });
      for (var m = 1; m <= 12; m++) { months.appendChild(monthChip(m)); }
      var flexRow = null;
      if (res.flex.days > 0) {
        var cb = h('input', { type: 'checkbox', checked: W.flex, 'data-f': 'flex' });
        cb.addEventListener('change', function () { W.flex = cb.checked; later(); });
        flexRow = h('div', null, h('label', { 'class': 'tg-switch' }, cb, h('span', null, t(res.flex.days === 1 ? 'br_flex_1' : 'br_flex_n', { n: res.flex.days }))), h('div', { 'class': 'tg-hint' }, t('br_flex_h', { time: F.sgn(res.flex.balanceMin) })));
      }
      ui.mount(ctrl, [
        h('div', { 'class': 'tg-br__year' }, seg(t('br_year'), res.years.map(function (y) { return [y, String(y)]; }), res.year, function (y) { W.year = String(y); W.skip = []; reload(); })),
        h('div', { 'class': 'tg-br__days' }, h('div', { 'class': 'tg-br__dayshead' }, h('label', { 'for': 'tg-br-n' }, t('br_use')), numOut), slider,
          h('div', { 'class': 'tg-br__scale', 'aria-hidden': 'true' }, h('span', null, '0'), h('span', null, t('br_left', { n: max }))),
          h('p', { 'class': 'tg-hint' }, budgetText())),
        h('div', { 'class': 'tg-br__f' }, h('span', { 'class': 'tg-br__fl' }, t('br_style')), seg(t('br_style'), ['short', 'mixed', 'long'].map(function (x) { return [x, t('br_style_' + x)]; }), W.style, function (x) { W.style = x; renderCtrl(); later(); })),
        h('div', { 'class': 'tg-br__f' }, h('span', { 'class': 'tg-br__fl' }, t('br_months')), months, h('div', { 'class': 'tg-hint' }, t('br_months_h'))),
        ui.field(t('br_gap'), gap), flexRow,
        W.skip.length ? h('button', { type: 'button', 'class': 'tg-link', 'data-f': 'reset', onclick: function () { W.skip = []; reload(); } }, ui.icon('refresh', 16), t('br_skip_reset')) : null
      ]);
      if (keep) { var again = Array.prototype.filter.call(ctrl.querySelectorAll('[data-f], #tg-br-n'), function (x) { return (x.getAttribute('data-f') || x.id) === keep; })[0]; if (again) { again.focus({ preventScroll: true }); } }
    }
    function budgetText() {
      var v = res.vacation, out = t('br_budget', { ent: v.entitlement, carry: v.carry, used: v.approved + v.pending });
      return v.preview ? out + ' ' + t('br_preview', { year: res.year - 1 }) : out;
    }
    function monthChip(m) {
      var st = W.prefer.indexOf(m) >= 0 ? 'prefer' : W.avoid.indexOf(m) >= 0 ? 'avoid' : 'any', ym = res.year + '-' + core.pad(m);
      return h('button', { type: 'button', 'class': 'tg-br__mo is-' + st, 'data-f': 'm' + m, 'aria-label': core.fmtMonth(ym, F.lang()) + ': ' + t('br_m_' + st), onclick: function () {
        var w = core.cycleMonth(W, m); W.prefer = w.prefer; W.avoid = w.avoid; renderCtrl(); later();
      } }, core.fmtMonthShort(ym, F.lang()).replace('.', ''));
    }

    /* ---- Ergebnis ---- */
    function summary(p) { return t('br_sum', { used: nDays(p.used), off: p.daysOff, blocks: p.blocks.length === 1 ? t('br_block_1') : t('br_block_n', { n: p.blocks.length }) }); }
    function swap(a, b, cap, sub, cls) {
      return [h('div', { 'class': 'tg-yr__cap' }, cap), h('div', { 'class': 'tg-swap' + (cls || '') }, h('span', { 'class': 'tg-swap__a' }, String(a)), h('span', { 'class': 'tg-swap__ar', 'aria-hidden': 'true' }, ui.icon('arrowR', 26)), h('span', { 'class': 'sr-only' }, ' → '), h('span', { 'class': 'tg-swap__b' }, String(b))), h('div', { 'class': 'tg-yr__sub' }, sub)];
    }
    function center(k) {
      var p = plan();
      if (k >= 0 && p.blocks[k]) { var b = res.blocks[p.blocks[k].id]; ui.mount(ring.center, swap(b.cost, b.daysOff, range(b.from, b.to), t('br_swap_cap'))); return; }
      if (!p.blocks.length) { ui.mount(ring.center, [h('div', { 'class': 'tg-yr__y' }, String(res.year)), h('div', { 'class': 'tg-yr__sub' }, t('br_center_none'))]); return; }
      ui.mount(ring.center, swap(p.used, p.daysOff, String(res.year), t('br_swap_cap')));
    }
    function focusBlock(k, scroll) {
      ring.highlight(k); center(k);
      Array.prototype.forEach.call(cards.children, function (c, i) { c.classList.toggle('is-hot', i === k); });
      if (scroll && cards.children[k]) { cards.children[k].scrollIntoView({ block: 'center', behavior: reduced() ? 'auto' : 'smooth' }); var b = cards.children[k].querySelector('button'); if (b) { b.focus({ preventScroll: true }); } }
    }
    var speak = ui.debounce(function () { live.textContent = summary(plan()); }, 600);
    function show() {
      var p = plan();
      numOut.textContent = nDays(n);
      slider.setAttribute('aria-valuetext', summary(p));
      slider.style.setProperty('--p', (res.plans.length > 1 ? n / (res.plans.length - 1) * 100 : 0) + '%');
      ring.set(res, p, t('br_ring_label', { year: res.year }) + ' ' + summary(p));
      hero.classList.toggle('has-flex', W.flex);
      center(-1); renderNotes(p); renderCards(p); speak();
    }
    function banner(kind, icon, text) { return h('div', { 'class': 'tg-banner' + (kind ? ' tg-banner--' + kind : '') }, ui.icon(icon, 18), h('span', null, text)); }
    function renderNotes(p) {
      var v = res.vacation, out = [];
      if (p.expiring > 0) { out.push(banner('warn', 'warn', t(p.expiring === 1 ? 'br_expire_1' : 'br_expire_n', { n: p.expiring, date: core.fmtDayMonth(v.expires, F.lang()) }))); }
      else if (v.risk > 0 && p.blocks.length) { out.push(banner('', 'check', t(v.risk === 1 ? 'br_saved_1' : 'br_saved_n', { n: v.risk, date: core.fmtDayMonth(v.expires, F.lang()) }))); }
      if (p.unplaced > 0 && p.unplaced > p.expiring && p.blocks.length) { out.push(banner('', 'info', t(p.unplaced === 1 ? 'br_unplaced_1' : 'br_unplaced_n', { n: p.unplaced }))); }
      ui.mount(notes, out);
    }
    function strip(b, flex) {
      var hol = {}, cut = b.vac.length - flex; b.holidays.forEach(function (x) { hol[x.day] = x.name; });
      var names = F.dayNames();
      return h('div', { 'class': 'tg-br__strip' + (b.daysOff > 16 ? ' is-long' : ''), 'aria-hidden': 'true' }, core.rangeDays(b.from, b.to).map(function (d) {
        var v = b.vac.indexOf(d), c = v >= cut ? 'G' : v >= 0 ? 'V' : hol[d] ? 'h' : 'F';
        return h('span', { 'class': 'tg-br__cell tg-br__cell--' + c, title: F.day(d) + (hol[d] ? ' · ' + hol[d] : '') }, h('i', null, names[core.dow(d)].slice(0, 1)), h('b', null, String(+d.slice(8))));
      }));
    }
    function reqText(r) { return t('kind_' + r.kind) + ': ' + wdRange(r.fromDay, r.toDay) + ' (' + t(r.days === 1 ? 'br_wd_1' : 'days_n', { n: r.days }) + ')'; }
    function renderCards(p) {
      if (!p.blocks.length) {
        var why = res.plans.length === 1 && !p.blocks.length && res.vacation.left === 0 ? t('br_none_left', { year: res.year }) : n === 0 ? t('br_none_zero') : t('br_none_fit');
        cards.classList.add('is-empty'); ui.mount(cards, h('div', { 'class': 'tg-card' }, M.empty(why, 'calendar'))); return;
      }
      cards.classList.remove('is-empty');
      ui.mount(cards, p.blocks.map(function (ref, k) {
        var b = res.blocks[ref.id], reqs = core.bridgeRequests(b.vac, ref.flex), tm = b.team;
        var ask = M.btn(t('br_ask'), 'plus', function () { request(b, reqs); }, 'tg-btn--sm tg-btn--primary');
        if (b.requestFrom) { ask.disabled = true; }
        var card = h('article', { 'class': 'tg-card tg-br__card', 'aria-label': range(b.from, b.to) },
          h('header', { 'class': 'tg-br__chead' }, h('div', null, h('h3', null, range(b.from, b.to)), b.holidays.length ? h('div', { 'class': 'tg-muted' }, b.holidays.map(function (x) { return x.name; }).join(', ')) : null),
            h('div', { 'class': 'tg-br__rate' }, h('span', null, nDays(b.cost)), ui.icon('arrowR', 18), h('span', { 'class': 'sr-only' }, ' → '), h('b', null, t('br_off_n', { n: b.daysOff })))),
          strip(b, ref.flex),
          h('ul', { 'class': 'tg-br__req' }, reqs.map(function (r) { return h('li', null, reqText(r)); })),
          tm && tm.names.length ? h('div', { 'class': 'tg-br__team' + (tm.tight ? ' is-tight' : '') }, ui.icon(tm.tight ? 'warn' : 'users', 18), h('span', null, t(tm.tight ? 'br_team_tight' : 'br_team', { n: tm.peak, of: tm.of }) + ' ' + (tm.names.length > 6 ? tm.names.slice(0, 6).join(', ') + ' ' + t('br_more', { n: tm.names.length - 6 }) : tm.names.join(', ')))) : null,
          b.requestFrom ? h('p', { 'class': 'tg-hint' }, t('br_later', { date: core.fmtDayLong(b.requestFrom, F.lang()) })) : null,
          h('div', { 'class': 'tg-btnrow' }, ask, M.btn(t('br_other'), 'refresh', function () { W.skip = W.skip.concat(b.vac.filter(function (d) { return W.skip.indexOf(d) < 0; })).slice(-100); reload(); }, 'tg-btn--sm')));
        card.addEventListener('pointerenter', function () { focusBlock(k, false); });
        card.addEventListener('pointerleave', function () { focusBlock(-1, false); });
        card.addEventListener('focusin', function () { focusBlock(k, false); });
        return card;
      }));
    }

    /* ---- Antrag über den normalen Weg (Genehmigung wie immer) ---- */
    function request(b, reqs) {
      var err = h('div', { 'class': 'tg-formerr', role: 'alert', hidden: '' }), done = 0, warn = null;
      var body = h('div', null, h('p', null, t('br_ask_p', { off: b.daysOff, range: range(b.from, b.to) })), h('ul', { 'class': 'tg-br__req' }, reqs.map(function (r) { return h('li', null, reqText(r)); })), h('p', { 'class': 'tg-hint' }, t('br_ask_h')), err);
      ui.modal(t(reqs.length > 1 ? 'br_ask_t2' : 'br_ask_t'), body, [{ label: t('cancel'), value: null }, { label: t('abs_send'), primary: true, action: function (box, close) {
        var btn = box.querySelector('.tg-btn--primary'); btn.disabled = true; err.setAttribute('hidden', '');
        (function next() {
          if (done >= reqs.length) { close(true); return; }
          var r = reqs[done];
          api.addAbsence({ kind: r.kind, fromDay: r.fromDay, toDay: r.toDay, note: t('br_title') }).then(function (x) { done++; warn = (x && x.absence && x.absence.vacationWarning) || warn; next(); }, function (e) {
            btn.disabled = false;
            err.textContent = (done ? t('br_ask_part') + ' ' : '') + (e && e.data && e.data.fields ? e.data.fields.map(function (f) { return t('f_abs_' + f); }).join(' ') : e && e.code === 'overlap' ? t('br_overlap') : M.valMsg(e));
            err.removeAttribute('hidden');
          });
        })();
      } }]).then(function (ok) {
        if (!ok && !done) { return; }
        if (warn && warn.exceeds) { ui.toast(t('vac_exceeds', { days: String(warn.days), left: String(warn.left), year: String(warn.year) }), 'warn', 9000); } else if (ok) { ui.toast(t('abs_sent'), 'ok'); }
        ctx.reloadMe().then(M.renderNav, function () { /* ignore */ });
        n = Math.max(0, n - reqs.filter(function (r) { return r.kind === 'vacation'; }).reduce(function (a, r) { return a + r.days; }, 0));
        reload();
      });
    }

    var onResize = ui.debounce(function () { ring.resize(); }, 120);
    root.addEventListener('resize', onResize);
    ctx.onLeave(function () { root.removeEventListener('resize', onResize); ring.stop(); });
    return fetchPlan().then(function (r) {
      [h('p', { 'class': 'tg-lead' }, t('br_lead')), hero, notes, h('div', { 'class': 'tg-br__listhead' }, h('h2', null, t('br_list')), h('p', { 'class': 'tg-hint' }, t(r.teamVisible ? 'br_team_chef' : 'br_team_none'))), cards, live].forEach(function (x) { wrap.appendChild(x); });
      // erst nach dem Einhängen messen und zeichnen
      root.setTimeout(function () { if (ctx.isCurrent()) { take(r); } }, 0);
      return wrap;
    });
  } };
})(typeof self !== 'undefined' ? self : this);
