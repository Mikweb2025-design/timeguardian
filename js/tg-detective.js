/* TimeGuardian – Spurensuche: aus den eigenen Spuren in Nextcloud (Dateien, Kalender, Teilen) vergessene Zeiten
 * rekonstruieren. Gebucht wird nur über die normalen Dialoge, nachdem die Person die Werte gesehen hat. */
(function (root) {
  'use strict';
  var TG = root.TG = root.TG || {};
  var core = TG.core, ui = TG.ui, api = TG.api, h = ui.h, s = ui.s, M = TG.main, F = M.F;
  var t = function (k, p) { return TG.i18n.t(k, p); };
  var views = TG.views = TG.views || {};
  var doc = root.document;
  var LANES = ['file', 'share', 'calendar', 'other'];

  function clock(m) { return core.pad(Math.floor(m / 60) % 24) + ':' + core.pad(m % 60); }
  function span(a, b) { return clock(a) + '–' + (b === null ? '…' : clock(b)); }
  function mins(m) { return m < 60 ? m + ' min' : core.fmtHM(m); }
  function fileUrl(id) {
    var el = doc.getElementById('tg-root'), base = (el && el.getAttribute('data-base')) || '';
    return base.replace(/\/apps\/timeguardian$/, '') + '/f/' + id;
  }
  function traceText(x) { return (x[2] || t('dt_k_' + x[1])) + (x[4] > 1 ? ' ×' + x[4] : ''); }

  views.detective = { title: 'nav_detective', render: function (ctx) {
    var PREF = 'tg.det.' + ctx.me.uid, data = null, sel = null, ignored = {}, adj = null, width = 0;
    var withEvents = api.store('get', PREF) === '1';
    var wrap = h('div', { 'class': 'tg-dt' }), stage = null;

    function opts() { return { today: data.today, ignored: ignored[sel] || {}, events: withEvents, openDay: core.detOpenDay(data.days) }; }
    function dayOf(d) { return data.days.filter(function (x) { return x.day === d; })[0]; }
    function hasAnything(d) { return d.traces.length || d.events.length || d.entries.length; }
    function cases() { return core.detCases(data.days, { today: data.today, events: withEvents }).reverse(); }

    function draw() {
      var seen = data.days.filter(hasAnything);
      if (!data.days.some(function (d) { return d.traces.length || d.events.length; })) {
        ui.mount(wrap, [sources(), h('section', { 'class': 'tg-card tg-dt__none' }, M.empty(t(data.sources.activity ? 'dt_none' : 'dt_noactivity'), 'clock'), h('p', { 'class': 'tg-hint' }, t('dt_intro')),
          h('a', { 'class': 'tg-btn tg-btn--primary', href: '#/week' }, t('nav_week')))]);
        return;
      }
      var list = cases();
      if (!sel || !dayOf(sel)) {
        var want = ctx.params && ctx.params.d;
        sel = want && dayOf(want) ? want : (list.length ? list[0].day.day : seen[seen.length - 1].day);
      }
      var keep = wrap.contains(doc.activeElement) ? doc.activeElement.getAttribute('data-f') : null;
      ui.mount(wrap, [sources(), casesBar(list), hero(), h('div', { 'class': 'tg-dt__cols' }, evidence(), how())]);
      if (keep) { var again = wrap.querySelector('[data-f="' + keep + '"]'); if (again) { again.focus({ preventScroll: true }); } }
    }

    function sources() {
      var warn = [];
      if (!data.sources.activity) { warn.push(t('dt_noactivity')); }
      if (data.sources.truncated) { warn.push(t('dt_truncated')); }
      return warn.length ? h('div', { 'class': 'tg-banner', role: 'status' }, ui.icon('warn', 20), h('div', null, warn.join(' '))) : null;
    }

    /* ---------- 31 Tage als Fallakten ---------- */
    function casesBar(list) {
      var open = {}; list.forEach(function (c) { open[c.day.day] = c.result; });
      var tiles = data.days.map(function (d) {
        var r = open[d.day], bar = h('span', { 'class': 'tg-dt__mini', 'aria-hidden': 'true' });
        var pos = function (m) { return Math.max(0, Math.min(100, (m - 360) / 960 * 100)); };
        d.entries.forEach(function (e) { var b = e.endMin === null ? e.startMin + 30 : e.endMin; bar.appendChild(h('i', { 'class': 'is-booked', style: 'bottom:' + pos(e.startMin) + '%;height:' + Math.max(3, pos(b) - pos(e.startMin)) + '%' })); });
        d.traces.forEach(function (x) { bar.appendChild(h('u', { style: 'bottom:' + pos(x[0]) + '%' })); });
        var label = F.dayLong(d.day) + ': ' + (r ? t('dt_v_' + r.verdict) : d.kind !== 'work' ? t('dt_v_free') : t('dt_n_traces', { n: d.traces.length }));
        return h('button', { type: 'button', 'class': 'tg-dt__tile' + (d.day === sel ? ' is-active' : '') + (r ? ' is-case is-' + r.verdict : '') + (d.kind !== 'work' ? ' is-free' : ''), 'aria-pressed': d.day === sel ? 'true' : 'false', 'aria-label': label, title: label, 'data-f': 'd' + d.day,
          onclick: function () { sel = d.day; adj = null; draw(); } }, bar, h('b', null, String(+d.day.slice(8))), h('span', { 'aria-hidden': 'true' }, F.dayNames()[core.dow(d.day)].slice(0, 2)));
      });
      var strip = h('div', { 'class': 'tg-dt__strip', role: 'group', 'aria-label': t('dt_days') }, tiles);
      root.requestAnimationFrame(function () {
        var a = strip.querySelector('.is-active');
        if (a && strip.scrollWidth > strip.clientWidth) { strip.scrollLeft = a.offsetLeft - strip.offsetLeft - strip.clientWidth / 2; }
      });
      return h('section', { 'class': 'tg-card tg-dt__cases' },
        h('header', null, h('h2', null, list.length === 0 ? t('dt_clear') : list.length === 1 ? t('dt_cases_1') : t('dt_cases', { n: list.length })),
          h('ul', { 'class': 'tg-dt__legend' }, ['booked', 'trace', 'case'].map(function (k) { return h('li', null, h('i', { 'class': 'tg-dt__key is-' + k, 'aria-hidden': 'true' }), t('dt_l_' + k)); }))),
        strip);
    }

    /* ---------- Der Tag ---------- */
    function hero() {
      var d = dayOf(sel), r = core.detect(d, opts()), p = r.proposal && !r.blocked ? Object.assign({}, r.proposal) : null;
      if (p && adj && adj.day === sel) { p.start = adj.start; p.end = adj.end; p.pause = adj.pause; p.net = p.end - p.start - p.pause; p.long = p.net > 600; p.moved = true; }
      var first = r.main ? r.main.s : null, last = r.main ? r.main.e : null, title, sub;
      if (r.verdict === 'missing') { title = t('dt_h_missing', { start: clock(r.proposal.start), end: clock(r.proposal.end) }); sub = t('dt_s_missing', { n: r.used }) + (r.blocked ? ' ' + t('dt_blocked', { day: F.day(r.blocked) }) : ''); }
      else if (r.verdict === 'open') { title = r.proposal ? t('dt_h_open', { end: clock(r.proposal.end) }) : t('dt_h_open_x'); sub = t('dt_s_open', { start: clock(d.entries.filter(function (e) { return e.endMin === null; })[0].startMin) }); }
      else if (r.verdict === 'short') { title = r.proposal ? t('dt_h_short', { start: clock(r.proposal.start), end: clock(r.proposal.end) }) : t('dt_h_outside', { n: r.outside.length }); sub = t('dt_s_short', { n: r.outside.length }); }
      else if (r.verdict === 'ok') { title = t('dt_h_ok'); sub = t('dt_s_ok', { n: r.used }); }
      else if (r.verdict === 'thin') { title = d.tracked ? t('dt_h_thin') : t('dt_h_before'); sub = d.tracked ? t('dt_s_thin', { n: r.used }) : t('dt_s_before', { start: first === null ? '–' : clock(first), end: last === null ? '–' : clock(last) }); }
      else if (r.verdict === 'free') { title = t(d.kind === 'absence' ? 'dt_h_absence' : 'dt_h_free'); sub = t('dt_n_traces', { n: r.used }); }
      else { title = t('dt_h_quiet'); sub = t('dt_s_quiet'); }

      if (d.entries.some(function (e) { return e.pending; })) { sub = t('dt_pending'); }

      var actions = h('div', { 'class': 'tg-btnrow tg-dt__act' }), facts = h('div', { 'class': 'tg-dt__facts', 'aria-live': 'polite' });
      var go = null, reset = null;
      function label() {
        if (reset) { reset.hidden = !(adj && adj.day === sel); }
        if (go) { go.lastChild.textContent = t(p.mode === 'add' ? 'dt_go_add' : p.mode === 'edit' ? 'dt_go_edit' : 'dt_go_corr', { start: clock(p.start), end: clock(p.end) }); }
        ui.mount(facts, p ? [fact(clock(p.start), t('dt_start')), fact(clock(p.end), t('dt_end')), fact(p.pause + ' min', t('pause_short')), fact(core.fmtHM(p.net), t('dt_net'), 'is-net'),
          p.long ? h('p', { 'class': 'tg-dt__long' }, t('dt_long')) : null] : []);
      }
      function fact(v, l, cls) { return h('div', { 'class': 'tg-dt__fact' + (cls ? ' ' + cls : '') }, h('b', null, v), h('span', null, l)); }
      if (p) {
        go = M.btn('', 'check', function () { apply(d, p); }, 'tg-btn--primary');
        go.appendChild(h('span')); go.setAttribute('data-f', 'go'); actions.appendChild(go);
        reset = M.btn(t('dt_reset'), 'refresh', function () { adj = null; draw(); }, 'tg-btn--sm'); reset.setAttribute('data-f', 'reset'); actions.appendChild(reset);
      }
      if (r.blocked) { actions.appendChild(M.btn(t('dt_first', { day: F.day(r.blocked) }), 'warn', function () { sel = r.blocked; adj = null; draw(); }, 'tg-btn--primary')); }
      actions.appendChild(h('a', { 'class': 'tg-link', href: '#/week?d=' + d.day }, t('dt_week')));
      label();

      stage = h('div', { 'class': 'tg-dt__stage' });
      var paint = function () { width = stage.clientWidth || 800; ui.mount(stage, board(d, r, p, label)); };
      root.requestAnimationFrame(paint);
      var sw = null;
      if (d.events.length) {
        var box = h('input', { type: 'checkbox', 'data-f': 'ev', onchange: function () { withEvents = box.checked; api.store('set', PREF, withEvents ? '1' : '0'); adj = null; draw(); } });
        box.checked = withEvents;
        sw = h('label', { 'class': 'tg-dt__check' }, box, h('span', null, t('dt_events')));
      }
      return h('section', { 'class': 'tg-card tg-dt__hero is-' + r.verdict },
        h('p', { 'class': 'tg-dt__kicker' }, F.dayLong(d.day)), h('h2', { 'class': 'tg-dt__title' }, title), h('p', { 'class': 'tg-dt__sub' }, sub),
        stage, p ? h('p', { 'class': 'tg-hint' }, t(r.verdict === 'open' ? 'dt_drag_end' : 'dt_drag')) : null, sw, facts, actions);
    }

    /* Zeitstrahl: gebuchte Zeit, Rekonstruktion (verschiebbar), darunter die Spuren nach Herkunft */
    function board(d, r, p, onMove) {
      var W = Math.max(280, width), narrow = W < 560, LEFT = narrow ? 8 : 118, RIGHT = 14;
      var lanes = LANES.filter(function (k) { return d.traces.some(function (x) { return x[1] === k; }) || (k === 'calendar' && d.events.length); });
      var all = [];
      d.traces.forEach(function (x) { all.push(x[0]); });
      d.events.forEach(function (x) { all.push(x[0], x[1]); });
      d.entries.forEach(function (e) { all.push(e.startMin, Math.min(1440, e.endMin === null ? e.startMin : e.endMin)); });
      if (p) { all.push(p.start, p.end); }
      var lo = Math.max(0, Math.floor((Math.min.apply(null, all.concat([480])) - 30) / 60) * 60), hi = Math.min(1440, Math.ceil((Math.max.apply(null, all.concat([1080])) + 30) / 60) * 60);
      var x = function (m) { return Math.round((LEFT + (m - lo) / (hi - lo) * (W - LEFT - RIGHT)) * 10) / 10; };
      var ROW = narrow ? 52 : 46, y = 26, H, svg;
      var rows = [['booked', y], ['found', y + ROW]];
      lanes.forEach(function (k, i) { rows.push([k, y + ROW * (2 + i) + 8]); });
      H = y + ROW * (2 + lanes.length) + 16;
      svg = s('svg', { viewBox: '0 0 ' + W + ' ' + H, width: W, height: H, 'class': 'tg-dt__svg', role: 'group', 'aria-label': t('dt_board', { day: F.dayLong(d.day) }) });
      var step = (hi - lo) / 60 > (narrow ? 8 : 14) ? ((hi - lo) / 60 > (narrow ? 16 : 28) ? 240 : 120) : 60;
      for (var m = lo; m <= hi; m += step) {
        svg.appendChild(s('line', { x1: x(m), y1: 18, x2: x(m), y2: H - 4, 'class': 'tg-dt__grid' }));
        svg.appendChild(s('text', { x: x(m), y: 12, 'class': 'tg-dt__hour', 'text-anchor': m === lo ? 'start' : m >= hi - step / 2 ? 'end' : 'middle', text: core.pad(m / 60 % 24) }));
      }
      var pos = {};
      rows.forEach(function (row) {
        pos[row[0]] = row[1];
        var name = t('dt_lane_' + row[0]);
        // schmal: Beschriftung über der Zeile, sonst links daneben
        svg.appendChild(s('text', { x: narrow ? LEFT : LEFT - 14, y: narrow ? row[1] + 11 : row[1] + ROW / 2 + 1, 'class': 'tg-dt__lane', 'text-anchor': narrow ? 'start' : 'end', text: name }));
      });
      var mid = function (k) { return pos[k] + (narrow ? 33 : ROW / 2 - 3); }, TH = narrow ? 26 : 30;
      var bar = function (a, b, k, cls, text) {
        var w = Math.max(3, x(b) - x(a));
        svg.appendChild(s('rect', { x: x(a), y: mid(k) - TH / 2, width: w, height: TH, rx: 8, 'class': cls }));
        if (text && w > 80) { svg.appendChild(s('text', { x: x(a) + w / 2, y: mid(k) + 4.5, 'class': cls + '-t', 'text-anchor': 'middle', text: text })); }
      };
      d.entries.forEach(function (e) {
        var b = e.endMin === null ? Math.min(1440, e.startMin + 45) : Math.min(1440, e.endMin);
        bar(e.startMin, b, 'booked', e.endMin === null ? 'tg-dt__open' : 'tg-dt__booked', span(e.startMin, e.endMin));
      });
      if (!d.entries.length) { svg.appendChild(s('text', { x: x((lo + hi) / 2), y: mid('booked') + 4.5, 'class': 'tg-dt__nothing', 'text-anchor': 'middle', text: t('dt_nothing') })); }
      // Termine als Balken in der Kalenderzeile
      d.events.forEach(function (ev) {
        var rect = s('rect', { x: x(ev[0]), y: mid('calendar') - 8, width: Math.max(3, x(ev[1]) - x(ev[0])), height: 16, rx: 5, 'class': 'tg-dt__ev' + (withEvents ? ' is-on' : '') });
        rect.appendChild(s('title', { text: span(ev[0], ev[1]) + ' ' + ev[2] }));
        svg.appendChild(rect);
      });
      var off = ignored[d.day] || {};
      d.traces.forEach(function (tr, i) {
        var cx = x(tr[0]), cy = mid(tr[1]), isOff = !!off[core.traceKey(tr)];
        var out = r.outside.indexOf(tr) >= 0;
        svg.appendChild(s('line', { x1: cx, y1: pos.booked + 4, x2: cx, y2: cy, 'class': 'tg-dt__drop' + (isOff ? ' is-off' : '') }));
        var c = s('circle', { cx: cx, cy: cy, r: Math.min(10, 5 + Math.sqrt(tr[4] - 1)), 'class': 'tg-dt__dot is-' + tr[1] + (isOff ? ' is-off' : '') + (out ? ' is-out' : ''), style: 'animation-delay:' + Math.min(900, i * 40) + 'ms' });
        c.appendChild(s('title', { text: clock(tr[0]) + ' ' + traceText(tr) }));
        c.addEventListener('click', function () {
          var row = wrap.querySelector('[data-f="t' + i + '"]');
          if (row) { row.focus(); }
        });
        svg.appendChild(c);
      });
      if (p) { slider(svg, p, x, mid('found'), TH, lo, hi, W, LEFT, RIGHT, onMove); }
      else { svg.appendChild(s('text', { x: x((lo + hi) / 2), y: mid('found') + 4.5, 'class': 'tg-dt__nothing', 'text-anchor': 'middle', text: t(r.verdict === 'ok' ? 'dt_match' : r.blocked ? 'dt_waiting' : 'dt_noguess') })); }
      return svg;
    }

    function slider(svg, p, x, cy, TH, lo, hi, W, LEFT, RIGHT, onMove) {
      var rect = s('rect', { y: cy - TH / 2, height: TH, rx: 8, 'class': 'tg-dt__found' });
      var text = s('text', { y: cy + 4.5, 'class': 'tg-dt__found-t', 'text-anchor': 'middle' });
      svg.appendChild(rect); svg.appendChild(text);
      var fixedStart = p.entry && p.entry.endMin === null;
      var handles = ['start', 'end'].map(function (side) {
        var locked = side === 'start' && fixedStart;
        var g = s('g', locked ? { 'class': 'tg-dt__handle is-locked' } : { 'class': 'tg-dt__handle', tabindex: '0', role: 'slider', 'aria-label': t('dt_' + side), 'aria-valuemin': String(lo), 'aria-valuemax': String(hi), 'data-f': 'h' + side });
        g.appendChild(s('rect', { x: -14, y: cy - TH / 2 - 8, width: 28, height: TH + 16, 'class': 'tg-dt__hit' }));
        g.appendChild(s('rect', { x: -4, y: cy - TH / 2 - 4, width: 8, height: TH + 8, rx: 4, 'class': 'tg-dt__grip' }));
        if (!locked) {
          g.addEventListener('keydown', function (e) {
            var by = { ArrowLeft: -5, ArrowDown: -5, ArrowRight: 5, ArrowUp: 5, PageDown: -30, PageUp: 30 }[e.key];
            if (by === undefined) { return; }
            e.preventDefault(); move(side, p[side] + by);
          });
          g.addEventListener('pointerdown', function (e) {
            e.preventDefault(); g.focus();
            try { g.setPointerCapture(e.pointerId); } catch (err) { /* ignore */ }
            var onM = function (ev) {
              var box = svg.getBoundingClientRect(), px = (ev.clientX - box.left) / box.width * W;
              move(side, Math.round((lo + (px - LEFT) / (W - LEFT - RIGHT) * (hi - lo)) / 5) * 5);
            };
            var onU = function () { g.removeEventListener('pointermove', onM); g.removeEventListener('pointerup', onU); g.removeEventListener('pointercancel', onU); };
            g.addEventListener('pointermove', onM); g.addEventListener('pointerup', onU); g.addEventListener('pointercancel', onU);
          });
        }
        svg.appendChild(g);
        return g;
      });
      function place() {
        var w = Math.max(3, x(p.end) - x(p.start));
        rect.setAttribute('x', x(p.start)); rect.setAttribute('width', w);
        text.setAttribute('x', x(p.start) + w / 2); text.textContent = w > 96 ? span(p.start, p.end) : '';
        handles.forEach(function (g, i) {
          var v = i ? p.end : p.start;
          g.setAttribute('transform', 'translate(' + x(v) + ' 0)');
          if (g.getAttribute('role')) { g.setAttribute('aria-valuenow', String(v)); g.setAttribute('aria-valuetext', clock(v)); }
        });
      }
      function move(side, to) {
        var v = side === 'start' ? core.clamp(to, lo, p.end - 15) : core.clamp(to, p.start + 15, Math.min(1439, hi));
        if (v === p[side]) { return; }
        p[side] = v;
        var gross = p.end - p.start, law = gross <= 360 ? 0 : gross - 30 <= 540 ? 30 : 45;
        p.pause = Math.max(law, p.entry ? p.entry.pauseMin : 0, law ? p.basePause || 0 : 0);
        if (p.pause >= gross) { p.pause = law; }
        p.net = gross - p.pause; p.long = p.net > 600;
        adj = { day: sel, start: p.start, end: p.end, pause: p.pause };
        place(); onMove();
      }
      p.basePause = p.basePause === undefined ? p.pause : p.basePause;
      place();
    }

    /* Die Werte gehen in die normalen Dialoge: dort prüft die Person sie und speichert selbst. */
    function apply(d, p) {
      var done;
      if (p.mode === 'add') {
        done = M.entryDialog(null, { day: d.day, start: clock(p.start), end: clock(p.end), pauseMin: p.pause, note: t('dt_note') });
      } else if (p.mode === 'edit') {
        done = M.entryDialog({ id: p.entry.id, day: d.day, startHM: clock(p.start), endHM: clock(p.end), pauseMin: p.pause, project: p.entry.project, note: p.entry.note });
      } else {
        done = M.correctionDialog({ id: p.entry.id, day: d.day, startHM: clock(p.start), endHM: clock(p.end), pauseMin: p.pause, origPauseMin: p.entry.pauseMin, origStartHM: clock(p.entry.startMin), origEndHM: p.entry.endMin === null ? '' : clock(p.entry.endMin) }, t('dt_note'));
      }
      done.then(function (res) {
        if (!res) { return null; }
        ui.toast(t(p.mode === 'correction' ? 'dt_sent' : 'saved'), 'ok');
        adj = null;
        return api.traces().then(function (next) { data = next; draw(); });
      });
    }

    /* ---------- Belege ---------- */
    function evidence() {
      var d = dayOf(sel), off = ignored[d.day] = ignored[d.day] || {}, r = core.detect(d, opts());
      var items = d.traces.map(function (tr, i) {
        var key = core.traceKey(tr), box = h('input', { type: 'checkbox', 'data-f': 't' + i, 'aria-label': t('dt_use', { what: clock(tr[0]) + ' ' + traceText(tr) }), onchange: function () { if (box.checked) { delete off[key]; } else { off[key] = true; } adj = null; draw(); } });
        box.checked = !off[key];
        var what = tr[3] ? h('a', { href: fileUrl(tr[3]), target: '_blank', rel: 'noopener' }, traceText(tr)) : h('span', null, traceText(tr));
        return h('li', { 'class': (off[key] ? 'is-off' : '') + (r.outside.indexOf(tr) >= 0 ? ' is-out' : '') }, box, h('b', null, clock(tr[0])), h('i', { 'class': 'tg-dt__key is-' + tr[1], 'aria-hidden': 'true' }), what, h('small', null, t('dt_k_' + tr[1])));
      });
      var evs = d.events.map(function (ev) { return h('li', null, h('span'), h('b', null, clock(ev[0])), h('i', { 'class': 'tg-dt__key is-event', 'aria-hidden': 'true' }), h('span', null, (ev[2] || t('dt_k_calendar')) + ' (' + span(ev[0], ev[1]) + ')'), h('small', null, t('dt_appt'))); });
      return M.card(t('dt_evidence'), items.length || evs.length ? [h('p', { 'class': 'tg-hint' }, t('dt_evidence_h')), h('ul', { 'class': 'tg-dt__ev-list' }, items, evs)] : h('p', { 'class': 'tg-hint' }, t('dt_s_quiet')));
    }
    function how() {
      return M.card(t('dt_how_t'), [h('p', null, t('dt_how')), h('p', { 'class': 'tg-dt__priv' }, ui.icon('shield', 18), h('span', null, t('dt_private'))), h('p', { 'class': 'tg-hint' }, t('dt_limits'))]);
    }

    var onResize = ui.debounce(function () {
      if (stage && stage.isConnected && data && Math.abs(stage.clientWidth - width) > 4) { draw(); }
    }, 150);
    root.addEventListener('resize', onResize);
    ctx.onLeave(function () { root.removeEventListener('resize', onResize); });

    return api.traces().then(function (r) { data = r; draw(); return wrap; });
  } };
})(typeof self !== 'undefined' ? self : this);
