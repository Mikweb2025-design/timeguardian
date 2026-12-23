/* TimeGuardian – Besetzungsradar (nur Chefs): Karte der kommenden Wochen, Lücken, Wirkung offener Anträge. Gerechnet wird auf dem Server (Domain\Coverage). */
(function (root) {
  'use strict';
  var TG = root.TG = root.TG || {};
  var core = TG.core, ui = TG.ui, api = TG.api, h = ui.h, s = ui.s, M = TG.main, F = M.F;
  var t = function (k, p) { return TG.i18n.t(k, p); };
  var views = TG.views = TG.views || {};

  function clock(min) { return min >= 1440 ? '24:00' : core.clockOf(min); }
  function span(g) { return clock(g.fromMin) + '–' + clock(g.toMin); }
  function num(x) { var v = x.toFixed(1); return F.lang() === 'en' ? v : v.replace('.', ','); }

  views.coverage = { title: 'cv_title', chef: true, render: function (ctx) {
    var KEY = 'tg.coverage.' + ctx.me.uid, saved = {};
    try { saved = JSON.parse(api.store('get', KEY) || '{}') || {}; } catch (e) { saved = {}; }
    var int = function (v, d, lo, hi) { return typeof v === 'number' && v % 1 === 0 && v >= lo && v <= hi ? v : d; };
    var W = { min: int(saved.min, 1, 1, 20), from: int(saved.from, 540, 0, 1410), to: int(saved.to, 1020, 30, 1440), page: 0, assume: [] };
    if (W.from % 30 || W.to % 30 || W.from >= W.to) { W.from = 540; W.to = 1020; }
    var res = null, seq = 0, cells = [], shape = '', sel = null, cur = [0, 0], first = true;

    var wrap = h('div', { 'class': 'tg-grid tg-cv' });
    var hero = h('section', { 'class': 'tg-card tg-cv__hero' });
    var gauge = h('div', { 'class': 'tg-cv__gauge' }), head = h('div', { 'class': 'tg-cv__head' }), ctrl = h('div', { 'class': 'tg-cv__ctrl' });
    var mapCard = h('section', { 'class': 'tg-card tg-cv__mapcard' }), mapHead = h('div', { 'class': 'tg-cv__maphead' }), map = h('div', { 'class': 'tg-cv__map', role: 'grid' }), legend = h('ul', { 'class': 'tg-cv__legend' });
    var detail = h('div', { 'class': 'tg-cv__detail', 'aria-live': 'polite' }), reqs = h('div', { 'class': 'tg-cv__reqs' }), foot = h('div', { 'class': 'tg-cv__foot' }), live = h('div', { 'class': 'sr-only', 'aria-live': 'polite' });
    hero.appendChild(gauge); hero.appendChild(head); hero.appendChild(ctrl);
    mapCard.appendChild(mapHead); mapCard.appendChild(map); mapCard.appendChild(legend); mapCard.appendChild(detail);

    function query() { return { page: W.page, min: W.min, from: W.from, to: W.to, assume: W.assume.join(',') }; }
    function fetchData() {
      return api.coverage(query()).catch(function (e) {
        // ein angehakter Antrag wurde inzwischen entschieden
        if (e && e.code === 'not_found' && W.assume.length) { W.assume = []; return api.coverage(query()); }
        throw e;
      });
    }
    function reload() {
      var my = ++seq;
      api.store('set', KEY, JSON.stringify({ min: W.min, from: W.from, to: W.to }));
      wrap.setAttribute('aria-busy', 'true');
      return fetchData().then(function (r) { if (my === seq && ctx.isCurrent()) { wrap.removeAttribute('aria-busy'); take(r); } }, function (e) { if (my === seq) { wrap.removeAttribute('aria-busy'); ui.toast(M.valMsg(e), 'err'); } });
    }

    /* ---------- Kopf ---------- */
    function ringGauge(pct) {
      var r = 52, c = 2 * Math.PI * r;
      var tone = pct === null ? '' : res.gapSlots > 0 ? ' is-gap' : res.safeSlots < res.neededSlots ? ' is-thin' : ' is-ok';
      return h('div', { 'class': 'tg-cv__ring' + tone, role: 'img', 'aria-label': pct === null ? t('cv_nothing') : t('cv_safe_aria', { pct: pct }) },
        s('svg', { viewBox: '0 0 128 128', 'aria-hidden': 'true' }, s('circle', { cx: 64, cy: 64, r: r, 'class': 'tg-cv__track' }),
          s('circle', { cx: 64, cy: 64, r: r, 'class': 'tg-cv__arc', 'stroke-dasharray': c.toFixed(1), 'stroke-dashoffset': (c * (1 - (pct || 0) / 100)).toFixed(1), transform: 'rotate(-90 64 64)' })),
        h('div', { 'class': 'tg-cv__pct', 'aria-hidden': 'true' }, h('b', null, pct === null ? '–' : pct + ' %'), h('span', null, t('cv_safe'))));
    }
    function renderHead() {
      var pct = res.neededSlots && res.counted.length ? Math.floor(res.safeSlots / res.neededSlots * 100) : null;
      ui.mount(gauge, ringGauge(pct));
      var g = res.gaps[0], out = [];
      if (!res.counted.length) { out.push(h('h2', null, t('cv_thin_t')), h('p', { 'class': 'tg-muted' }, t('cv_thin_p', { n: res.minDays }))); }
      else if (g) {
        out.push(h('div', { 'class': 'tg-cv__eyebrow is-gap' }, ui.icon('warn', 16), t('cv_next_gap')),
          h('h2', null, F.dayLong(g.date)),
          h('p', { 'class': 'tg-cv__time' }, span(g)),
          h('p', { 'class': 'tg-muted' }, t(res.need.min === 1 ? 'cv_risk_1' : 'cv_risk_n', { pct: g.risk, n: res.need.min })),
          h('p', { 'class': 'tg-muted' }, t('cv_gap_total', { h: num(res.gapSlots / 2), n: res.gaps.length })),
          h('div', null, M.btn(t('cv_show'), 'calendar', function () { jump(g); }, 'tg-btn--sm')));
      } else {
        out.push(h('div', { 'class': 'tg-cv__eyebrow is-ok' }, ui.icon('check', 16), t('cv_no_gap_e')), h('h2', null, t('cv_no_gap_t')),
          h('p', { 'class': 'tg-muted' }, t(res.need.min === 1 ? 'cv_no_gap_p1' : 'cv_no_gap_pn', { n: res.need.min })));
      }
      var shown = res.requests.filter(function (q) { return q.assumed; }).length; // nur was in diesen Wochen wirkt
      if (shown) { out.push(h('p', { 'class': 'tg-cv__assume' }, ui.icon('info', 16), h('span', null, t(shown === 1 ? 'cv_assuming_1' : 'cv_assuming_n', { n: shown })))); }
      ui.mount(head, out);
    }
    function timeSelect(value, lo, hi, onPick, key) {
      var opts = [];
      for (var m = lo; m <= hi; m += 30) { opts.push([m, clock(m)]); }
      var el = ui.select(opts, value, { 'class': 'tg-input', 'data-f': key });
      el.addEventListener('change', function () { onPick(+el.value); });
      return el;
    }
    function renderCtrl() {
      var a = root.document.activeElement, keep = a && ctrl.contains(a) ? a.getAttribute('data-f') : null;
      var minIn = ui.select([1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20].map(function (n) { return [n, String(n)]; }), W.min, { 'class': 'tg-input', 'data-f': 'min' });
      minIn.addEventListener('change', function () { W.min = +minIn.value; reload(); });
      ui.mount(ctrl, [ui.field(t('cv_min'), minIn),
        h('div', { 'class': 'tg-cv__times' }, ui.field(t('cv_from'), timeSelect(W.from, 0, 1410, function (v) { W.from = v; if (W.to <= v) { W.to = v + 30; } renderCtrl(); reload(); }, 'from')),
          ui.field(t('cv_to'), timeSelect(W.to, W.from + 30, 1440, function (v) { W.to = v; reload(); }, 'to'))),
        h('p', { 'class': 'tg-hint' }, t('cv_days_h'))]);
      if (keep) { var again = ctrl.querySelector('[data-f="' + keep + '"]'); if (again) { again.focus({ preventScroll: true }); } }
    }

    /* ---------- Karte ---------- */
    function rowRange() {
      var lo = res.need.fromMin / 30, hi = res.need.toMin / 30 - 1;
      res.days.forEach(function (d) { d.e.forEach(function (e, i) { if (e >= 0.2) { lo = Math.min(lo, i); hi = Math.max(hi, i); } }); });
      return [lo, hi];
    }
    function build(rows) {
      cells = [];
      var names = F.dayNames();
      var head0 = h('div', { 'class': 'tg-cv__row tg-cv__row--head', role: 'row' }, h('span', { role: 'columnheader' }));
      res.days.forEach(function (d, x) {
        var w = core.dow(d.date);
        head0.appendChild(h('span', { role: 'columnheader', 'class': 'tg-cv__dh' + (w === 0 ? ' is-mon' : '') + (d.open ? '' : ' is-closed') + (d.date === res.today ? ' is-today' : ''), title: F.dayLong(d.date) + (d.holiday ? ' · ' + d.holiday : ''), 'aria-label': F.dayLong(d.date) },
          h('i', { 'aria-hidden': 'true' }, names[w].slice(0, 1)), h('b', { 'aria-hidden': 'true', 'data-x': x }, String(+d.date.slice(8)))));
      });
      var out = [head0];
      for (var i = rows[0]; i <= rows[1]; i++) {
        var row = h('div', { 'class': 'tg-cv__row' + (i % 2 === 0 ? ' is-hour' : ''), role: 'row' }, h('span', { role: 'rowheader', 'class': 'tg-cv__th', 'aria-label': clock(i * 30) }, i % 2 === 0 ? clock(i * 30) : ''));
        var line = [];
        for (var x = 0; x < res.days.length; x++) {
          var b = h('button', { type: 'button', role: 'gridcell', tabindex: '-1', 'data-x': x, 'data-y': i - rows[0] });
          b.style.animationDelay = (x * 22) + 'ms';
          row.appendChild(b); line.push(b);
        }
        cells.push(line); out.push(row);
      }
      map.style.setProperty('--cols', String(res.days.length));
      ui.mount(map, out);
      cur = [Math.min(cur[0], res.days.length - 1), Math.min(cur[1], cells.length - 1)];
    }
    function cellText(d, i) {
      var out = F.day(d.date) + ' ' + clock(i * 30) + '–' + clock(i * 30 + 30) + ': ' + t('cv_expected', { n: num(d.e[i]) });
      if (d.r[i] !== null) { out += ', ' + t('cv_cell_risk', { pct: d.r[i] }); }
      return out;
    }
    function paint() {
      var rows = rowRange(), key = W.page + ':' + rows.join('-') + ':' + res.days[0].date;
      if (key !== shape) { shape = key; build(rows); sel = null; ui.clear(detail); }
      var max = 0.5;
      res.days.forEach(function (d) { d.e.forEach(function (e) { max = Math.max(max, e); }); });
      cells.forEach(function (line, y) {
        var i = rows[0] + y;
        line.forEach(function (b, x) {
          var d = res.days[x], r = d.r[i];
          var state = !res.counted.length ? 'off' : r === null ? 'out' : r >= 50 ? 'gap' : r >= 20 ? 'thin' : 'ok';
          b.className = 'tg-cv__c tg-cv__c--' + state + (core.dow(d.date) === 0 ? ' is-mon' : '') + (first ? ' is-in' : '') + (sel && sel[0] === x && sel[1] === y ? ' is-sel' : '');
          b.style.setProperty('--a', String(Math.round(d.e[i] / max * 100)));
          var label = cellText(d, i);
          b.setAttribute('aria-label', label); b.title = label;
          b.tabIndex = x === cur[0] && y === cur[1] ? 0 : -1;
        });
      });
      first = false;
      map.setAttribute('aria-label', t('cv_map_label', { from: F.day(res.days[0].date), to: F.day(res.days[res.days.length - 1].date) }));
      ui.mount(legend, [['ok', 'cv_l_ok'], ['thin', 'cv_l_thin'], ['gap', 'cv_l_gap'], ['out', 'cv_l_out']].map(function (x) { return h('li', null, h('i', { 'class': 'tg-cv__key tg-cv__c--' + x[0] }), t(x[1])); }));
      ui.mount(mapHead, M.periodNav(F.day(res.days[0].date) + ' – ' + F.day(res.days[res.days.length - 1].date), function () { turn(-1); }, function () { turn(1); }, W.page ? function () { turn(-W.page); } : null, t('cv_page', { n: W.page + 1, of: res.pages })));
      var btns = mapHead.querySelectorAll('.tg-iconbtn');
      btns[0].disabled = W.page === 0; btns[1].disabled = W.page === res.pages - 1;
    }
    function turn(n) { var p = core.clamp(W.page + n, 0, res.pages - 1); if (p !== W.page) { W.page = p; first = true; reload(); } }

    function focusCell(x, y, open) {
      if (!cells[y] || !cells[y][x]) { return; }
      cells[cur[1]][cur[0]].tabIndex = -1;
      cur = [x, y]; cells[y][x].tabIndex = 0; cells[y][x].focus({ preventScroll: !open });
    }
    map.addEventListener('keydown', function (e) {
      var d = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }[e.key];
      if (!d || !e.target.hasAttribute('data-x')) { return; }
      e.preventDefault();
      focusCell(+e.target.getAttribute('data-x') + d[0], +e.target.getAttribute('data-y') + d[1]);
    });
    map.addEventListener('click', function (e) {
      var b = e.target.closest('button[data-x]');
      if (b) { pick(+b.getAttribute('data-x'), +b.getAttribute('data-y')); }
    });
    function pick(x, y) {
      if (sel && cells[sel[1]] && cells[sel[1]][sel[0]]) { cells[sel[1]][sel[0]].classList.remove('is-sel'); }
      sel = [x, y]; cells[y][x].classList.add('is-sel');
      focusCell(x, y);
      showDetail();
    }
    function jump(g) {
      var x = -1; res.days.forEach(function (d, i) { if (d.date === g.date) { x = i; } });
      var y = g.fromMin / 30 - rowRange()[0];
      if (x >= 0) { pick(x, y); detail.scrollIntoView({ block: 'nearest', behavior: 'auto' }); }
    }
    var dseq = 0;
    function showDetail() {
      var x = sel[0], i = rowRange()[0] + sel[1], d = res.days[x], my = ++dseq;
      api.coverageSlot({ date: d.date, slot: i, assume: W.assume.join(',') }).then(function (r) {
        if (my !== dseq || !ctx.isCurrent() || !sel) { return; }
        var rows = r.people.map(function (p) {
          var status = p.away ? (p.away === 'holiday' ? t('cv_holiday') : t('kind_' + p.away)) : p.of ? t('cv_hits', { hits: p.hits, of: p.of, day: F.dayNames()[core.dow(d.date)] }) : t('cv_no_day');
          return h('li', { 'class': 'tg-cv__p' + (p.away ? ' is-away' : '') },
            h('b', null, p.name), h('span', { 'class': 'tg-cv__ps' }, status),
            h('span', { 'class': 'tg-cv__dots', role: 'img', 'aria-label': p.past.map(function (q) { return F.day(q.day) + ': ' + t(q['in'] ? 'cv_in' : 'cv_out'); }).join(', ') },
              p.past.map(function (q) { return h('i', { 'class': q['in'] ? 'is-in' : '', title: F.day(q.day) + ': ' + t(q['in'] ? 'cv_in' : 'cv_out') }); })));
        });
        var val = d.r[i];
        ui.mount(detail, [h('header', { 'class': 'tg-cv__dhead' }, h('h3', null, F.dayLong(d.date) + ' · ' + span(r)),
          h('p', { 'class': 'tg-muted' }, t('cv_expected', { n: num(d.e[i]) }) + (val === null ? (d.holiday ? ' · ' + d.holiday : ' · ' + t('cv_l_out')) : ' · ' + t('cv_cell_risk', { pct: val })))),
          h('ul', { 'class': 'tg-cv__people' }, rows), h('p', { 'class': 'tg-hint' }, t('cv_dots_h'))]);
      }, function (e) { if (my === dseq) { ui.mount(detail, h('p', { 'class': 'tg-formerr' }, M.valMsg(e))); } });
    }

    /* ---------- Offene Anträge ---------- */
    function renderReqs() {
      var a = root.document.activeElement, keep = a && reqs.contains(a) ? a.getAttribute('data-f') : null;
      var title = h('div', null, h('h2', null, t('cv_req_t')), h('p', { 'class': 'tg-hint' }, t('cv_req_h')));
      if (!res.requests.length) { ui.mount(reqs, [title, h('div', { 'class': 'tg-card' }, M.empty(t('cv_req_none'), 'check'))]); return; }
      ui.mount(reqs, [title, h('div', { 'class': 'tg-cv__reqlist' }, res.requests.map(function (q) {
        var range = q.from === q.to ? F.day(q.from) : F.day(q.from) + ' – ' + F.day(q.to);
        var tone = !q.counted ? 'unknown' : q.addedMin > 0 ? 'bad' : 'ok';
        var verdict = !q.counted ? t('cv_v_unknown') : q.addedMin > 0 ? t('cv_v_bad', { h: num(q.addedMin / 60) }) : t('cv_v_ok');
        var cb = h('input', { type: 'checkbox', checked: q.assumed, 'data-f': 'c' + q.id });
        cb.addEventListener('change', function () { W.assume = W.assume.filter(function (id) { return id !== q.id; }); if (cb.checked) { W.assume.push(q.id); } reload(); });
        return h('article', { 'class': 'tg-card tg-cv__req is-' + tone + (q.assumed ? ' is-on' : '') },
          h('header', null, h('h3', null, q.name), h('span', { 'class': 'tg-muted' }, t('kind_' + q.kind) + ' · ' + range)),
          h('p', { 'class': 'tg-cv__verdict' }, ui.icon(tone === 'ok' ? 'check' : tone === 'bad' ? 'warn' : 'info', 18), h('span', null, verdict)),
          q.spans.length ? h('ul', { 'class': 'tg-cv__spans' }, q.spans.map(function (x) { return h('li', null, F.day(x.date) + ' · ' + span(x)); })) : null,
          q.partial ? h('p', { 'class': 'tg-hint' }, t('cv_partial')) : null,
          h('label', { 'class': 'tg-switch' }, cb, h('span', null, t('cv_preview'))),
          q.canDecide ? h('div', { 'class': 'tg-btnrow' }, M.btn(t('approve'), 'check', function () { approve(q, range, verdict); }, 'tg-btn--sm tg-btn--primary')) : null);
      }))]);
      if (keep) { var again = reqs.querySelector('[data-f="' + keep + '"]'); if (again) { again.focus({ preventScroll: true }); } }
    }
    function approve(q, range, verdict) {
      ui.confirm(t('cv_approve_t'), q.name + ': ' + t('kind_' + q.kind) + ', ' + range + '. ' + verdict, t('approve'), t('cancel'), false).then(function (ok) {
        if (!ok) { return; }
        api.decideAbsence(q.id, 'approve').then(function () {
          ui.toast(t('approved'), 'ok');
          W.assume = W.assume.filter(function (id) { return id !== q.id; });
          ctx.reloadMe().then(M.renderNav, function () { /* ignore */ });
          reload();
        }, function (e) { ui.toast(M.valMsg(e), 'err'); reload(); });
      });
    }

    function renderFoot() {
      var out = [h('p', { 'class': 'tg-hint' }, t('cv_basis', { from: F.day(res.history.from), to: F.day(res.history.to), n: res.counted.length }))];
      if (res.thin.length) { out.push(h('p', { 'class': 'tg-hint' }, t('cv_thin_list', { n: res.minDays }) + ' ' + res.thin.map(function (p) { return p.name + ' (' + p.days + ')'; }).join(', '))); }
      if (res.truncated) { out.push(h('p', { 'class': 'tg-hint' }, t('cv_truncated'))); }
      ui.mount(foot, out);
    }
    function take(r) {
      res = r;
      renderCtrl(); renderHead(); paint(); renderReqs(); renderFoot();
      if (sel) { showDetail(); }
      live.textContent = res.counted.length ? t('cv_gap_total', { h: num(res.gapSlots / 2), n: res.gaps.length }) : t('cv_thin_t');
    }

    return fetchData().then(function (r) {
      [h('p', { 'class': 'tg-lead' }, t('cv_lead')), hero, mapCard, reqs, foot, live].forEach(function (x) { wrap.appendChild(x); });
      take(r);
      return wrap;
    });
  } };
})(typeof self !== 'undefined' ? self : this);
