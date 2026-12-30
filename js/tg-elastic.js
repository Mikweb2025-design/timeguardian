/* TimeGuardian – Wunschfeierabend: einen Tag am Griff ziehen, die übrige Woche biegt sich mit. Gerechnet wird mit core.elasticSolve. */
(function (root) {
  'use strict';
  var TG = root.TG = root.TG || {};
  var core = TG.core, ui = TG.ui, api = TG.api, h = ui.h, M = TG.main, F = M.F;
  var t = function (k, p) { return TG.i18n.t(k, p); };
  var views = TG.views = TG.views || {};
  var SNAP = 15;

  function clock(min) { return core.pad(Math.floor(min / 60) % 24) + ':' + core.pad(min % 60); }
  function dur(min) { return Math.floor(min / 60) + ':' + core.pad(min % 60) + ' h'; }
  function dayName(d) { return F.dayNames()[core.dow(d)]; }

  views.elastic = { title: 'el_title', render: function (ctx) {
    var KEY = 'tg.elastic.' + ctx.me.uid, saved = {};
    try { saved = JSON.parse(api.store('get', KEY) || '{}') || {}; } catch (e) { saved = {}; }
    var num = function (v, min, max) { return typeof v === 'number' && v >= min && v <= max ? v : null; };
    var O = { earliest: num(saved.earliest, 0, 1200), latest: num(saved.latest, 240, 1440), cap: [480, 540, 600].indexOf(saved.cap) >= 0 ? saved.cap : 600 };
    var model = null, res = null, pins = {}, takeMode = 0, rows = [], axis = [0, 1440], seq = 0, dragging = null;

    var title = h('h2', { 'class': 'tg-el__title' }), sub = h('p', { 'class': 'tg-el__sub' }), meter = h('div', { 'class': 'tg-el__meter', 'aria-hidden': 'true' }), sum = h('div', { 'class': 'tg-el__sum' });
    var navBox = h('div'), quick = h('div', { 'class': 'tg-btnrow tg-el__quick' }), notes = h('div'), board = h('div', { 'class': 'tg-el__board' }), ctrl = h('div', { 'class': 'tg-el__ctrl' });
    var live = h('div', { 'class': 'sr-only', 'aria-live': 'polite' });
    var hero = h('section', { 'class': 'tg-card tg-el__hero' }, h('div', { 'class': 'tg-el__head' }, h('div', { 'class': 'tg-el__words' }, title, sub), sum), meter, quick);
    var wrap = h('div', { 'class': 'tg-grid tg-el' }, h('p', { 'class': 'tg-lead' }, t('el_lead')), navBox, hero, notes, h('section', { 'class': 'tg-card tg-el__plan' }, board, legend()), ctrl, live);

    function legend() {
      return h('ul', { 'class': 'tg-el__legend' }, [['work', 'el_l_work'], ['extra', 'el_l_extra'], ['free', 'el_l_free'], ['ghost', 'el_l_ghost'], ['done', 'el_l_done']].map(function (x) { return h('li', null, h('i', { 'class': 'tg-el__key tg-el__key--' + x[0] }), t(x[1])); }));
    }
    function opts() {
      var e = O.earliest !== null ? O.earliest : model.window.earliest, l = O.latest !== null ? O.latest : model.window.latest;
      l = core.clamp(l, e + 240, Math.min(1440, e + 780));
      return { earliest: e, latest: l, cap: O.cap, pins: pins, take: 0 };
    }
    function save() { api.store('set', KEY, JSON.stringify({ earliest: O.earliest, latest: O.latest, cap: O.cap })); }
    // wie viel die Woche höchstens aus dem Zeitkonto nehmen kann: nur das, was Wünsche und freie Tage weglassen
    function takeable() {
      var gap = 0;
      model.days.forEach(function (d) {
        var p = pins[d.day], x = res.days.filter(function (y) { return y.day === d.day; })[0];
        if (p && x.status === 'pinned') { gap += Math.max(0, x.soll - x.net); }
      });
      return Math.max(0, Math.min(model.balanceMin, gap));
    }
    function solve() {
      var o = opts();
      res = core.elasticSolve(model, o);
      var most = takeable();
      if (takeMode && most) { o.take = takeMode === 2 ? most : Math.round(most / 10) * 5; res = core.elasticSolve(model, o); }
    }

    /* ---------- Laden ---------- */
    function load(week) {
      var my = ++seq;
      hero.setAttribute('aria-busy', 'true');
      return api.elastic(week).then(function (r) { if (my === seq && ctx.isCurrent()) { hero.removeAttribute('aria-busy'); take(r); } }, function (e) { if (my === seq) { hero.removeAttribute('aria-busy'); ui.toast(M.valMsg(e), 'err'); } });
    }
    function take(r) { model = r; pins = {}; takeMode = 0; solve(); renderNav(); renderCtrl(); build(); update(true); }
    var onResize = ui.debounce(function () { if (model) { update(true); } }, 150);
    root.addEventListener('resize', onResize);
    ctx.onLeave(function () { root.removeEventListener('resize', onResize); });
    function renderNav() {
      var sunday = core.addDays(model.monday, 6), w = core.isoWeek(model.monday);
      ui.mount(navBox, M.periodNav(t('el_week', { n: w.week !== undefined ? w.week : w }),
        function () { if (model.week > 0) { load(model.week - 1); } }, function () { if (model.week < model.maxWeek) { load(model.week + 1); } },
        model.week !== 0 ? function () { load(0); } : null, core.fmtDayMonth(model.monday, F.lang()) + ' – ' + core.fmtDayMonth(sunday, F.lang())));
      var b = navBox.querySelectorAll('.tg-iconbtn');
      if (b.length === 2) { b[0].disabled = model.week <= 0; b[1].disabled = model.week >= model.maxWeek; }
    }

    /* ---------- Zeilen ---------- */
    function pct(min) { return (min - axis[0]) / (axis[1] - axis[0]) * 100; }
    function setAxis() {
      var o = opts(), lo = o.earliest, hi = o.latest;
      res.days.forEach(function (x) { if (x.start !== null) { lo = Math.min(lo, x.start, x.baseStart === null ? x.start : x.baseStart); hi = Math.max(hi, x.end, x.baseEnd || 0); } });
      axis = [Math.floor(lo / 60) * 60, Math.ceil(hi / 60) * 60];
    }
    function build() {
      setAxis(); rows = []; ui.clear(board);
      var hours = h('div', { 'class': 'tg-el__hours', 'aria-hidden': 'true' }), step = axis[1] - axis[0] > 720 ? 180 : 120;
      for (var m = Math.ceil(axis[0] / step) * step; m <= axis[1]; m += step) {
        hours.appendChild(h('span', { style: 'left:' + pct(m) + '%', 'class': pct(m) < 4 ? 'is-first' : pct(m) > 96 ? 'is-last' : '' }, clock(m === 1440 ? 0 : m)));
      }
      board.appendChild(h('div', { 'class': 'tg-el__row tg-el__row--axis' }, h('div'), hours, h('div')));
      res.days.forEach(function (x, i) {
        var d = model.days[i];
        if (d.kind === 'off' && d.state !== 'done' || (d.kind === 'off' && !d.net)) { return; }
        rows.push(row(d, i, step));
        board.appendChild(rows[rows.length - 1].el);
      });
      if (!rows.length) { board.appendChild(M.empty(t('el_none'), 'calendar')); }
    }
    function row(d, i, step) {
      var R = { i: i, d: d };
      var name = h('b', null, dayName(d.day)), date = h('span', null, core.fmtDayMonth(d.day, F.lang()));
      R.big = h('div', { 'class': 'tg-el__big' });
      var lbl = h('div', { 'class': 'tg-el__day' }, h('div', { 'class': 'tg-el__name' }, name, date, d.day === model.today ? h('em', null, t('today_btn')) : null), R.big);
      R.track = h('div', { 'class': 'tg-el__track', style: '--step:' + (60 / (axis[1] - axis[0]) * 100) + '%;--off:' + pct(Math.ceil(axis[0] / 60) * 60) + '%' });
      R.ghost = h('i', { 'class': 'tg-el__ghost' });
      R.a = h('i', { 'class': 'tg-el__bar' }); R.b = h('i', { 'class': 'tg-el__bar' });
      R.extraA = h('i', { 'class': 'tg-el__extra' }); R.extraB = h('i', { 'class': 'tg-el__extra' });
      R.free = h('span', { 'class': 'tg-el__free' });
      R.note = h('span', { 'class': 'tg-el__note' });
      [R.ghost, R.free, R.a, R.b, R.extraA, R.extraB, R.note].forEach(function (x) { R.track.appendChild(x); });
      var editable = d.kind === 'work' && d.state !== 'done';
      if (editable) {
        R.hStart = d.state === 'running' ? null : handle(R, 'start');
        R.hEnd = handle(R, 'end');
        if (R.hStart) { R.track.appendChild(R.hStart); }
        R.track.appendChild(R.hEnd);
      }
      R.net = h('div', { 'class': 'tg-el__net' });
      R.delta = h('span', { 'class': 'tg-el__delta' });
      var tools = h('div', { 'class': 'tg-el__tools' }, R.net, R.delta);
      if (editable && d.state !== 'running') {
        R.off = h('button', { type: 'button', 'class': 'tg-el__off', onclick: function () { if (pins[d.day] && pins[d.day].off) { delete pins[d.day]; } else { pins[d.day] = { off: true }; } solve(); update(); } }, t('el_off'));
        tools.appendChild(R.off);
      }
      if (editable) {
        R.reset = h('button', { type: 'button', 'class': 'tg-iconbtn tg-el__reset', 'aria-label': t('el_reset_day', { day: F.day(d.day) }), title: t('el_reset_day', { day: F.day(d.day) }), onclick: function () { delete pins[d.day]; solve(); update(); (R.hEnd || R.off).focus(); } }, ui.icon('refresh', 16));
        tools.appendChild(R.reset);
      }
      R.el = h('div', { 'class': 'tg-el__row', role: 'group', 'aria-label': F.day(d.day) }, lbl, R.track, tools);
      return R;
    }

    /* ---------- Griffe ---------- */
    function setPin(R, side, min) {
      var d = R.d, x = res.days[R.i], p = pins[d.day] && !pins[d.day].off ? pins[d.day] : {};
      var o = opts(), lo = o.earliest, hi = o.latest;
      var other = side === 'end' ? (p.start !== undefined ? p.start : x.status === 'pinned' || d.state === 'running' ? x.start : x.baseStart) : (p.end !== undefined ? p.end : x.baseEnd);
      if (other === null) { other = x.baseStart; }
      if (side === 'end') { lo = Math.max(other, d.day === model.today ? model.nowMin : 0); hi = Math.max(hi, lo); } else { if (d.day === model.today) { lo = Math.max(lo, model.nowMin); } hi = Math.max(lo, other); }
      p[side] = core.clamp(min, lo, hi);
      pins[d.day] = p;
      solve(); update();
    }
    function value(R, side) { var x = res.days[R.i]; return x.start === null ? (side === 'start' ? x.baseStart : x.baseEnd) : x[side]; }
    function handle(R, side) {
      var el = h('button', { type: 'button', 'class': 'tg-el__h tg-el__h--' + side, role: 'slider', 'aria-orientation': 'horizontal', 'aria-label': t(side === 'end' ? 'el_h_end' : 'el_h_start', { day: F.day(R.d.day) }) }, h('i'));
      el.addEventListener('keydown', function (e) {
        var step = { ArrowLeft: -SNAP, ArrowDown: -SNAP, ArrowRight: SNAP, ArrowUp: SNAP, PageDown: -60, PageUp: 60 }[e.key];
        if (!step) { return; }
        e.preventDefault();
        setPin(R, side, Math.round((value(R, side) + step) / SNAP) * SNAP);
      });
      el.addEventListener('pointerdown', function (e) {
        if (e.button > 0) { return; }
        e.preventDefault(); el.focus({ preventScroll: true });
        try { el.setPointerCapture(e.pointerId); } catch (err) { /* ignore */ }
        dragging = { el: el, grab: e.clientX - (R.track.getBoundingClientRect().left + R.track.clientWidth * pct(value(R, side)) / 100) };
        R.el.classList.add('is-drag');
      });
      el.addEventListener('pointermove', function (e) {
        if (!dragging || dragging.el !== el) { return; }
        var box = R.track.getBoundingClientRect(), min = axis[0] + (e.clientX - dragging.grab - box.left) / box.width * (axis[1] - axis[0]);
        setPin(R, side, Math.round(min / SNAP) * SNAP);
      });
      ['pointerup', 'pointercancel', 'lostpointercapture'].forEach(function (n) { el.addEventListener(n, function () { if (dragging && dragging.el === el) { dragging = null; R.el.classList.remove('is-drag'); speak(); } }); });
      return el;
    }

    /* ---------- Zeichnen ---------- */
    function span(el, a, z) { el.hidden = !(z - a > 0); if (!el.hidden) { el.style.left = pct(a) + '%'; el.style.width = (pct(z) - pct(a)) + '%'; } }
    function update(fresh) {
      rows.forEach(function (R) {
        var x = res.days[R.i], d = R.d, has = x.start !== null && x.end > x.start;
        var cls = 'tg-el__row is-' + x.status + (R.el.classList.contains('is-drag') ? ' is-drag' : '') + (x.pin && x.pin.off ? ' is-off' : '');
        R.el.className = cls;
        // Pause sitzt in der Mitte des Blocks
        var cut = has ? x.start + Math.round((x.end - x.start - x.pause) / 2 / 5) * 5 : 0;
        span(R.a, has ? x.start : 0, has ? (x.pause ? cut : x.end) : 0);
        span(R.b, has && x.pause ? cut + x.pause : 0, has && x.pause ? x.end : 0);
        var moving = x.status === 'flex' || x.status === 'pinned';
        span(R.ghost, moving ? x.baseStart : 0, moving ? x.baseEnd : 0);
        // Verlängerung gegenüber dem normalen Tag
        span(R.extraA, moving && has ? x.start : 0, moving && has ? Math.min(x.baseStart, x.end) : 0);
        span(R.extraB, moving && has ? Math.max(x.baseEnd, x.start) : 0, moving && has ? x.end : 0);
        var freed = 0;
        if (x.status === 'pinned') {
          var from = has ? x.end : x.baseStart;
          freed = Math.max(0, x.baseEnd - from);
          span(R.free, freed >= 15 ? from : 0, freed >= 15 ? x.baseEnd : 0);
          R.free.textContent = R.track.clientWidth * (pct(x.baseEnd) - pct(from)) / 100 >= 120 ? t('el_free', { time: core.fmtHM(freed) }) : '';
        } else { span(R.free, 0, 0); R.free.textContent = ''; }
        var note = x.status === 'free' ? (d.kind === 'holiday' ? d.label : d.kind === 'off' ? '' : t('kind_' + d.label)) : d.missing ? t('el_missing') : d.flexMin ? t('kind_flex') + ' ' + F.hm(d.flexMin) : d.requested ? t('el_requested', { kind: t('kind_' + d.requested) }) : '';
        R.note.textContent = note; R.note.hidden = !note;
        R.note.classList.toggle('is-warn', d.missing);
        R.big.textContent = x.status === 'free' ? '–' : x.pin && x.pin.off ? t('el_is_free') : !has ? '–' : d.state === 'running' && !x.pin ? t('el_until', { time: clock(x.end) }) : clock(x.start) + '–' + clock(x.end);
        R.net.textContent = x.status === 'free' ? '' : dur(x.net);
        var delta = x.status === 'free' ? 0 : x.net - x.soll;
        R.delta.textContent = delta ? F.sgn(delta) : '';
        R.delta.className = 'tg-el__delta' + (delta > 0 ? ' is-plus' : delta < 0 ? ' is-minus' : '');
        var warn = x.warn.indexOf('rest') >= 0 ? t('el_w_rest') : x.warn.indexOf('day10') >= 0 ? t('el_w_day10') : '';
        if (warn) { R.note.textContent = warn; R.note.hidden = false; R.note.classList.add('is-warn'); }
        R.el.classList.toggle('has-note', !R.note.hidden);
        [['start', R.hStart], ['end', R.hEnd]].forEach(function (p) {
          var el = p[1]; if (!el) { return; }
          el.hidden = !!(x.pin && x.pin.off);
          var v = value(R, p[0]);
          el.style.left = pct(v) + '%';
          el.setAttribute('aria-valuemin', String(axis[0])); el.setAttribute('aria-valuemax', String(axis[1])); el.setAttribute('aria-valuenow', String(v)); el.setAttribute('aria-valuetext', clock(v));
        });
        if (R.off) { R.off.setAttribute('aria-pressed', x.pin && x.pin.off ? 'true' : 'false'); }
        if (R.reset) { R.reset.classList.toggle('is-on', !!x.pin); R.reset.disabled = !x.pin; }
      });
      renderHero(); renderNotes();
      if (!fresh && !dragging) { speak(); }
    }
    var speak = ui.debounce(function () { live.textContent = title.textContent + ' ' + sub.textContent; }, 500);

    function words() {
      var pinned = res.days.filter(function (x) { return x.status === 'pinned'; }), flex = res.days.filter(function (x) { return x.status === 'flex'; });
      var head, parts = [];
      if (!res.flexDays && !pinned.length) { return [t('el_t_done'), t('el_s_done', { net: dur(res.total), goal: dur(res.goal) })]; }
      // ohne Wunsch: was schon gebucht ist, kann die Woche trotzdem verschieben
      var drift = flex.reduce(function (a, x) { return a + x.net - x.soll; }, 0);
      if (!pinned.length) { head = drift < 0 ? t('el_t_ahead', { time: core.fmtHM(-drift) }) : drift > 0 ? t('el_t_behind', { time: core.fmtHM(drift) }) : t('el_t_start'); }
      else if (pinned.length === 1) {
        var p = pinned[0], n = F.dayLong(p.day).split(/[,\s]/)[0];
        head = p.pin.off ? t('el_t_off', { day: n }) : p.end < p.baseEnd ? t('el_t_leave', { day: n, time: clock(p.end) }) : p.start > p.baseStart ? t('el_t_late', { day: n, time: clock(p.start) }) : t('el_t_one', { day: n, range: clock(p.start) + '–' + clock(p.end) });
      } else { head = t('el_t_many', { n: pinned.length }); }
      var moved = flex.filter(function (x) { return x.net !== x.soll; });
      if (moved.length) {
        var same = moved.every(function (x) { return x.net - x.soll === moved[0].net - moved[0].soll; }) && moved.length > 1;
        var list = moved.map(function (x) { return dayName(x.day); }).join(', ');
        parts.push(same ? t('el_s_same', { days: list, time: F.sgn(moved[0].net - moved[0].soll) }) : t('el_s_moved', { list: moved.map(function (x) { return dayName(x.day) + ' ' + F.sgn(x.net - x.soll); }).join(' · ') }));
      } else if (!pinned.length) { parts.push(t('el_s_start')); }
      if (res.take) { parts.push(t('el_s_take', { time: core.fmtHM(res.take) })); }
      if (res.short) { parts.push(t('el_s_short', { time: core.fmtHM(res.short) })); }
      if (res.over) { parts.push(t('el_s_over', { time: core.fmtHM(res.over) })); }
      return [head, parts.join(' ')];
    }
    function renderHero() {
      var w = words();
      title.textContent = w[0]; sub.textContent = w[1];
      hero.classList.toggle('is-short', res.short > 0);
      ui.mount(sum, [h('b', null, dur(res.total)), h('span', null, t('el_of', { time: dur(res.target) })), M.pill(res.short ? '−' + dur(res.short) : res.over ? '+' + dur(res.over) : t('el_even'), res.short ? 'bad' : res.over ? 'info' : 'ok')]);
      // Wochenbalken: ein Stück je Tag, gemessen am Ziel
      var max = Math.max(res.goal, res.total + res.take, 1);
      while (meter.children.length < 8) { meter.appendChild(h('i')); }
      for (var i = 0; i < 8; i++) {
        var el = meter.children[i], x = i < 7 ? res.days[i] : null, v = i < 7 ? x.net : res.take;
        el.style.width = (v / max * 100) + '%';
        el.className = i === 7 ? 'is-take' : 'is-' + x.status;
        el.hidden = !v;
      }
      var most = takeable(), flexDay = lastFlex();
      var keep = quick.contains(root.document.activeElement) ? root.document.activeElement.getAttribute('data-f') : null;
      var chips = [];
      if (!Object.keys(pins).length && flexDay) {
        chips.push(chip('pm', t('el_q_afternoon', { day: dayName(flexDay.day) }), 'sun', function () { pins[flexDay.day] = { end: Math.max(flexDay.start + 240, 750) }; solve(); update(); }));
        var firstDay = res.days.filter(function (x) { return x.status === 'flex' && x.day !== model.today; })[0];
        if (firstDay) { chips.push(chip('am', t('el_q_late', { day: dayName(firstDay.day) }), 'clock', function () { pins[firstDay.day] = { start: firstDay.baseStart + 120 }; solve(); update(); })); }
      }
      if (Object.keys(pins).length) {
        if (most > 0) {
          chips.push(h('div', { 'class': 'tg-seg', role: 'group', 'aria-label': t('el_take') }, [0, 1, 2].map(function (m) {
            return h('button', { type: 'button', 'class': 'tg-seg__btn' + (takeMode === m ? ' is-active' : ''), 'aria-pressed': takeMode === m ? 'true' : 'false', 'data-f': 'take' + m, onclick: function () { takeMode = m; solve(); update(); } }, t('el_take_' + m));
          })));
        }
        chips.push(chip('copy', t('el_copy'), 'doc', copy));
        chips.push(chip('reset', t('el_reset'), 'refresh', function () { pins = {}; takeMode = 0; solve(); update(); }));
      }
      if (!res.flexDays && model.week < model.maxWeek) { chips.push(chip('next', t('el_next'), 'arrowR', function () { load(model.week + 1); })); }
      ui.mount(quick, chips);
      if (keep) { var again = quick.querySelector('[data-f="' + keep + '"]'); if (again) { again.focus({ preventScroll: true }); } }
    }
    function lastFlex() { var l = res.days.filter(function (x) { return x.status === 'flex'; }); return l.length > 1 ? l[l.length - 1] : null; }
    function chip(key, label, icon, fn) { var b = M.btn(label, icon, fn, 'tg-btn--sm'); b.setAttribute('data-f', key); return b; }
    function copy() {
      var text = res.days.filter(function (x) { return x.status === 'pinned' || x.status === 'flex'; }).map(function (x) { return F.day(x.day) + ': ' + (x.start === null || x.end <= x.start ? t('el_is_free') : clock(x.start) + '–' + clock(x.end)); }).join('\n');
      var done = function () { ui.toast(t('copied'), 'ok'); }, fail = function () { ui.modal(t('el_copy'), h('pre', { 'class': 'tg-el__pre' }, text), [{ label: t('close'), value: null }]); };
      if (root.navigator.clipboard && root.navigator.clipboard.writeText) { root.navigator.clipboard.writeText(text).then(done, fail); } else { fail(); }
    }
    function banner(kind, icon, text, link) { return h('div', { 'class': 'tg-banner' + (kind ? ' tg-banner--' + kind : '') }, ui.icon(icon, 18), h('span', null, text, link ? [' ', link] : null)); }
    function renderNotes() {
      var out = [];
      if (model.days.some(function (d) { return d.missing; })) { out.push(banner('warn', 'warn', t('el_missing_h'), h('a', { href: '#/today' }, t('el_fix')))); }
      if (res.week48) { out.push(banner('warn', 'warn', t('el_w_week48'))); }
      if (model.historyDays < 5 && res.flexDays) { out.push(banner('', 'info', t('el_thin'))); }
      ui.mount(notes, out);
    }

    /* ---------- Rahmen ---------- */
    function renderCtrl() {
      var o = opts();
      function times(from, to) { var l = []; for (var m = from; m <= to; m += 30) { l.push([m, m === 1440 ? '24:00' : clock(m)]); } return l; }
      var a = ui.select(times(Math.min(240, o.earliest), Math.max(720, o.earliest)), o.earliest, { 'class': 'tg-input' });
      var b = ui.select(times(o.earliest + 240, Math.min(1440, o.earliest + 780)), o.latest, { 'class': 'tg-input' });
      var c = ui.select([[480, '8 h'], [540, '9 h'], [600, '10 h']], O.cap, { 'class': 'tg-input' });
      function changed() { save(); solve(); renderCtrl(); build(); update(); }
      a.addEventListener('change', function () { O.earliest = +a.value; O.latest = opts().latest; changed(); });
      b.addEventListener('change', function () { O.earliest = opts().earliest; O.latest = +b.value; changed(); });
      c.addEventListener('change', function () { O.cap = +c.value; changed(); });
      var open = ctrl.querySelector('details');
      open = !!(open && open.open);
      var active = ctrl.contains(root.document.activeElement) ? root.document.activeElement.id : null;
      ui.mount(ctrl, h('details', { 'class': 'tg-card tg-el__opts', open: open }, h('summary', null, ui.icon('tune', 18), t('el_frame', { from: clock(o.earliest), to: o.latest === 1440 ? '24:00' : clock(o.latest), cap: O.cap / 60 })),
        h('div', { 'class': 'tg-el__fields' }, ui.field(t('el_earliest'), a, null, 'tg-el-a'), ui.field(t('el_latest'), b, null, 'tg-el-b'), ui.field(t('el_cap'), c, null, 'tg-el-c')),
        h('p', { 'class': 'tg-hint' }, t('el_how'))));
      if (active) { var again = root.document.getElementById(active); if (again) { again.focus({ preventScroll: true }); } }
    }

    return api.elastic(ctx.params.w).then(function (r) {
      root.setTimeout(function () { if (ctx.isCurrent()) { take(r); } }, 0);
      return wrap;
    });
  } };
})(typeof self !== 'undefined' ? self : this);
