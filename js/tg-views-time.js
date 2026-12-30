/* TimeGuardian – Ansichten Heute, Woche, Monat, Zeitkonto. */
(function (root) {
  'use strict';
  var TG = root.TG = root.TG || {};
  var core = TG.core, ui = TG.ui, api = TG.api, h = ui.h, M = TG.main, F = M.F;
  var t = function (k, p) { return TG.i18n.t(k, p); };
  var views = TG.views = TG.views || {};

  function sessionPunch(body) { return api.req('POST', '/api/punch', { body: body, device: 'never' }); }
  function table(headers, rows, cls) {
    var thead = h('thead', null, h('tr', null, headers.map(function (x) { return h('th', { scope: 'col', 'class': x[1] || '' }, x[0]); })));
    var tbody = h('tbody', null, rows.map(function (r) {
      return h('tr', { 'class': r.cls || '' }, r.cells.map(function (c, i) { return h('td', { 'data-label': headers[i][0], 'class': (headers[i][1] || '') + (c && c.cls ? ' ' + c.cls : '') }, c && c.node !== undefined ? c.node : c); }));
    }));
    return h('div', { 'class': 'tg-tablewrap' }, h('table', { 'class': 'tg-table ' + (cls || '') }, thead, tbody));
  }
  function dayFlag(d) {
    var v = d.violations || [];
    if (v.some(function (x) { return x.level === 'verstoss'; })) { return 'bad'; }
    return v.length ? 'hint' : '';
  }
  function kindLabel(k, min) { return t('kind_' + k) + (min ? ' ' + F.hm(min) : ''); }
  // Gleitzeit an einem Tag ohne Soll bewirkt nichts: das steht am Tag, damit niemand auf einen Abzug wartet
  function absencePill(d) {
    var a = d.absence;
    if (a.kind === 'flex' && !d.sollMin) { return M.pill(t('flex_free'), 'info'); }
    var pill = M.pill(kindLabel(a.kind, a.minutes) + (a.takenMin != null ? ' · ' + t('flex_taken', { time: F.hm(a.takenMin) }) : ''), 'info');
    // voll gebucht trotz Gleitzeit: nichts abgebaut, der Grund steht dabei
    return a.takenMin != null && a.takenMin < Math.min(a.minutes || d.sollMin, d.sollMin) ? h('span', null, pill, h('small', { 'class': 'tg-muted tg-flexwhy' }, t('flex_why', { net: F.hm(d.netMin), soll: F.hm(d.sollMin) }))) : pill;
  }

  /* Eintragszeile mit Aktionen */
  function entryLine(e, onChange) {
    var act = [];
    if (!e.running) {
      if (e.editable) {
        act.push(h('button', { type: 'button', 'class': 'tg-iconbtn', title: t('edit'), 'aria-label': t('edit'), onclick: function () { M.entryDialog(e).then(function (r) { if (r) { ui.toast(t('saved'), 'ok'); onChange(); } }); } }, ui.icon('edit', 18)));
        act.push(h('button', { type: 'button', 'class': 'tg-iconbtn tg-iconbtn--danger', title: t('delete'), 'aria-label': t('delete'), onclick: function () {
          ui.confirm(t('del_entry_t'), t('del_entry_p', { time: e.startHM + '–' + (e.endHM || '…') }), t('delete'), t('cancel'), true).then(function (ok) {
            if (ok) { api.deleteEntry(e.id).then(function () { ui.toast(t('deleted'), 'ok'); onChange(); }, function (err) { ui.toast(M.valMsg(err), 'err'); }); }
          });
        } }, ui.icon('trash', 18)));
      } else {
        act.push(h('button', { type: 'button', 'class': 'tg-btn tg-btn--sm', onclick: function () { M.correctionDialog(e).then(function (r) { if (r) { ui.toast(t('corr_sent'), 'ok'); onChange(); } }); } }, ui.icon('edit', 16), t('corr_ask')));
      }
    }
    return h('li', { 'class': 'tg-eline' + (e.running ? ' is-running' : '') },
      h('span', { 'class': 'tg-eline__t' }, e.startHM + '–' + (e.endHM || t('running'))),
      h('span', { 'class': 'tg-eline__m' }, F.hm(e.netMin) + (e.pauseMin ? ' · ' + t('pause_short') + ' ' + e.pauseMin + ' min' : '')),
      e.project ? M.pill(M.projectName(e.project)) : null,
      e.location ? M.pill(t('loc_' + e.location), 'remote') : null,
      e.source && e.source !== 'scan' ? h('span', { 'class': 'tg-eline__src' }, t('src_' + e.source)) : null,
      h('span', { 'class': 'tg-eline__a' }, act));
  }

  /* ================= HEUTE ================= */
  views.today = { title: 'nav_today', render: function (ctx) {
    return Promise.all([ctx.reloadMe(), api.setup().then(function (r) { return r; }, function () { return null; })]).then(function (r) { return buildToday(ctx, r[0], r[1]); });
  } };
  function buildToday(ctx, me, setup) {
    var st = function () { return TG.main.S.me.status; };
    var ts = me.todaySummary || {};
    var entries = ts.entries || [];
    var wrap = h('div', { 'class': 'tg-grid' });
    var ringSvg = TG.charts.ring({ size: 232, rings: [{ r: 100, width: 15, frac: 0, cls: 'tg-lv-ok', marks: [0.8] }, { r: 78, width: 9, frac: 0, cls: 'tg-lv-ok' }] });
    var stateEl = h('div', { 'class': 'tg-ringc__state' }), bigEl = h('div', { 'class': 'tg-ringc__big' }), smallEl = h('div', { 'class': 'tg-ringc__small' });
    var ringBox = h('div', { 'class': 'tg-ringc' }, ringSvg, h('div', { 'class': 'tg-ringc__center' }, stateEl, bigEl, smallEl));
    var legend = h('ul', { 'class': 'tg-legend' },
      h('li', null, h('i', { 'class': 'tg-dot tg-dot--a' }), t('legend_day')), h('li', null, h('i', { 'class': 'tg-dot tg-dot--b' }), t('legend_week')));

    function runPunch(body, msgKey) {
      return function () {
        sessionPunch(body).then(function () { ui.vibrate(30); ui.toast(t(msgKey), 'ok'); ctx.reload(); }, function (err) { ui.toast(err && err.code === 'offline' ? t('err_offline_p') : M.valMsg(err), 'err'); });
      };
    }
    function actionButtons() {
      var s = st(), mode = me.conf.mode, out = [];
      var run = runPunch;
      var cur = TG.main.S.me, projects = cur.projects || [];
      if (s.state === 'none' || s.state === 'done') {
        out.push(M.btn(t('act_in_scan'), 'camera', function () {
          // mit Projekten: erst Projekt wählen (Pflicht, wenn eingestellt), dann den Kiosk-Code scannen
          var pre = projects.length ? M.projectDialog(t('proj_pick_t'), null, cur.requireProject, projects) : Promise.resolve({});
          pre.then(function (extra) {
            if (!extra) { return; }
            M.scanDialog(extra.project ? { project: extra.project } : null).then(function (r) {
              if (!r) { return; }
              if (r.ok) { ui.vibrate(30); ui.toast(t('res_' + (r.res.action || 'in'), { time: F.clock(new Date().toISOString()) }), 'ok'); ctx.reload(); }
              else { ui.toast(r.err && r.err.code === 'invalid_code' ? t('err_expired_p') : M.valMsg(r.err), 'err'); }
            });
          });
        }, 'tg-btn--primary tg-btn--lg tg-btn--go'));
        if (cur.remote && cur.remote.allowed) {
          out.push(M.btn(t('remote_btn'), 'pin', function () {
            M.remoteDialog(cur).then(function (body) {
              if (!body) { return; }
              sessionPunch(body).then(function () { ui.vibrate(30); ui.toast(t('res_in', { time: F.clock(new Date().toISOString()) }), 'ok'); ctx.reload(); }, function (err) { ui.toast(M.valMsg(err), 'err'); });
            });
          }, 'tg-btn--lg tg-btn--remote'));
        }
      } else if (s.state === 'working') {
        if (mode === 'pause') { out.push(M.btn(t('act_pause'), 'pause', run({ action: 'pause' }, 'res_pause'), 'tg-btn--primary tg-btn--lg tg-btn--warn')); out.push(M.btn(t('act_end'), 'stop', function () { ui.confirm(t('confirm_end_t'), t('confirm_end_p'), t('act_end_do'), t('cancel')).then(function (ok) { if (ok) { run({ action: 'out' }, 'res_out')(); } }); }, 'tg-btn--lg')); }
        else { out.push(M.btn(t('act_out'), 'stop', function () { ui.confirm(t('confirm_end_t'), t('confirm_end_p'), t('act_end_do'), t('cancel')).then(function (ok) { if (ok) { run({ action: 'out' }, 'res_out')(); } }); }, 'tg-btn--primary tg-btn--lg tg-btn--stop')); }
      } else if (s.state === 'pause') {
        out.push(M.btn(t('act_resume'), 'play', run({ action: 'resume' }, 'res_resume'), 'tg-btn--primary tg-btn--lg tg-btn--go'));
        out.push(M.btn(t('act_end'), 'stop', run({ action: 'out' }, 'res_out'), 'tg-btn--lg'));
      }
      if (s.state === 'working' && projects.length) {
        out.push(M.btn(t('proj_switch'), 'swap', function () {
          M.projectDialog(t('proj_switch_t'), s.project, cur.requireProject, projects).then(function (r) {
            if (!r) { return; }
            sessionPunch({ action: 'switch', project: r.project }).then(function () { ui.toast(t('res_switch', { time: F.clock(new Date().toISOString()) }), 'ok'); ctx.reload(); }, function (err) { ui.toast(M.valMsg(err), 'err'); });
          });
        }, 'tg-btn--lg'));
      }
      return out;
    }
    var lineEl = h('div', { 'class': 'tg-goline', 'aria-live': 'off', hidden: '' }), alertSlot = h('div', { 'class': 'tg-alertslot' }), alertKey = null;
    var kNet = h('div'), kSoll = h('div'), kWeek = h('div'), kBal = h('div');
    function tick() {
      var cur = TG.main.S.me, s = cur.status, now = Date.now(), ft = TG.main.S.fetchedAt;
      var net = core.liveNet((cur.todaySummary || {}).netMin || 0, s.state, ft, now);
      var wk = core.liveNet(cur.week.netMin || 0, s.state, ft, now), target = (cur.week.targetMin || cur.conf.weeklyMin || 2400);
      TG.charts.updateRing(ringSvg, [core.ratio(net, 600), core.ratio(wk, target)], [core.limitLevel(net, 600, 570), wk > (cur.week.limitMin || 2880) ? 'bad' : 'ok']);
      var info = core.stateInfo(s, now, TG.main.S.skew);
      stateEl.textContent = s.state === 'pause' ? t('ring_pause') : t('state_' + s.state); stateEl.className = 'tg-ringc__state tg-st-' + s.state;
      if (s.state === 'working' || s.state === 'pause') {
        bigEl.textContent = info.sec !== null ? core.fmtStopwatch(info.sec) : core.fmtClockDur(net);
        smallEl.textContent = info.ref ? t(s.state === 'pause' ? 'pause_since' : 'since_block', { time: F.clock(info.ref) }) : '';
      } else { bigEl.textContent = core.fmtClockDur(net) + ' h'; smallEl.textContent = s.state === 'done' ? t('done_today') : t('not_started'); }
      var live = s.state === 'working' || s.state === 'pause';
      lineEl.textContent = (live && info.ref) ? t(s.state === 'working' ? 'go_work_dur' : 'go_pause_dur', { time: F.clock(info.ref), dur: F.hm(info.min) }) : '';
      lineEl.className = 'tg-goline tg-goline--' + s.state;
      if (live && info.ref) { lineEl.removeAttribute('hidden'); } else { lineEl.setAttribute('hidden', ''); }
      if ((info.warn || '') !== alertKey) {
        alertKey = info.warn || '';
        ui.mount(alertSlot, info.warn ? [ui.stateAlert({ kind: info.warn, fixHref: '#/corrections', onResume: runPunch({ action: 'resume' }, 'res_resume'),
          onOut: function () { ui.confirm(t('confirm_end_t'), t('confirm_end_p'), t('act_end_do'), t('cancel')).then(function (ok) { if (ok) { runPunch({ action: 'out' }, 'res_out')(); } }); } })] : []);
      }
      var soll = (cur.todaySummary || {}).sollMin || 0;
      ui.mount(kNet, kpiNode(t('net_today'), F.hm(net), net > 600 ? t('limit_over', { time: F.hm(net - 600) }) : t('limit_left', { time: F.hm(600 - net) }), net > 600 ? 'bad' : net >= 570 ? 'warn' : ''));
      ui.mount(kSoll, kpiNode(t('soll_today'), soll ? F.hm(soll) : '–', soll ? (net >= soll ? t('soll_done', { time: F.hm(net - soll) }) : t('soll_left', { time: F.hm(soll - net) })) : t('no_target_today'), ''));
      ui.mount(kWeek, kpiNode(t('week'), core.fmtClockDur(wk) + ' / ' + core.fmtClockDur(target) + ' h', t('week_limit_hint'), wk > (cur.week.limitMin || 2880) ? 'bad' : ''));
      var bal = (cur.account.balanceMin || 0);
      ui.mount(kBal, kpiNode(t('balance'), F.sgn(bal), t('balance_asof', { date: cur.account.asOf ? F.day(cur.account.asOf) : '–' }), bal < 0 ? 'warn' : ''));
    }
    function kpiNode(l, v, sub, tone) { return M.kpi(l, v, sub, tone); }
    function curInfo() {
      var s = st();
      if ((s.state !== 'working' && s.state !== 'pause') || (!s.project && !s.location)) { return null; }
      return h('div', { 'class': 'tg-badges tg-curinfo' }, s.project ? M.pill(t('proj_now', { name: M.projectName(s.project) }), 'info') : null, s.location ? M.pill(t('loc_' + s.location), 'remote') : null);
    }

    var greet = h('div', { 'class': 'tg-hero__text' },
      h('div', { 'class': 'tg-hello' }, t('hello', { name: me.name })), h('div', { 'class': 'tg-muted' }, F.dayLong(F.today())), curInfo(), lineEl, alertSlot,
      h('div', { 'class': 'tg-hero__actions' }, actionButtons()),
      h('div', { 'class': 'tg-hero__sub' }, M.btn(t('entry_new'), 'plus', function () { M.entryDialog(null).then(function (r) { if (r) { ui.toast(t('saved'), 'ok'); if (r.newViolations && r.newViolations.length) { ui.toast(r.newViolations.map(function (v) { return v.text; }).join(' '), 'warn', 7000); } ctx.reload(); } }); }, 'tg-btn--sm')),
      legend);
    // Einführung oben, solange noch etwas einzurichten ist; danach rückt sie ans Ende und der Tag steht vorn
    var introNodes = TG.home ? TG.home.intro(ctx, me, setup) : [];
    var chk = setup && setup.checklist, settled = me.deviceCount > 0 && !(chk && !chk.complete);
    if (!settled) { introNodes.forEach(function (n) { wrap.appendChild(n); }); }
    wrap.appendChild(h('section', { 'class': 'tg-card tg-hero tg-hero--' + st().state }, ringBox, greet));
    wrap.appendChild(h('div', { 'class': 'tg-kpis' }, kNet, kSoll, kWeek, kBal));
    wrap.appendChild(smartFixCard(ctx));

    // Timeline
    var nowMin = (function () { var c = F.clock(new Date().toISOString()); return core.parseClock(c) || 0; })();
    var items = entries.filter(function (e) { return e.startHM; }).map(function (e) { return { startMin: core.parseClock(e.startHM), endMin: e.endHM ? core.parseClock(e.endHM) : nowMin, open: !e.endHM, entry: e }; });
    var tl = core.timelineSegments(items);
    var bar = h('div', { 'class': 'tg-tl', role: 'img', 'aria-label': t('timeline') });
    tl.segs.forEach(function (sg) { bar.appendChild(h('span', { 'class': 'tg-tl__seg' + (sg.open ? ' is-open' : ''), style: 'left:' + sg.left + '%;width:' + sg.width + '%', title: core.clockOf(sg.startMin) + '–' + (sg.open ? t('running') : core.clockOf(sg.endMin)) })); });
    var ticks = h('div', { 'class': 'tg-tl__ticks', 'aria-hidden': 'true' });
    for (var hr = Math.ceil(tl.lo / 60); hr * 60 <= tl.hi; hr += (tl.hi - tl.lo > 600 ? 2 : 1)) { ticks.appendChild(h('span', { style: 'left:' + ((hr * 60 - tl.lo) / (tl.hi - tl.lo) * 100) + '%' }, String(hr))); }
    var list = h('ul', { 'class': 'tg-elist' }, entries.map(function (e) { return entryLine(e, function () { ctx.reload(); }); }));
    wrap.appendChild(M.card(t('timeline'), entries.length ? [h('div', { 'class': 'tg-tlwrap' }, bar, ticks), list] : M.empty(t('no_entries_today'), 'clock')));

    // Hinweise der Woche
    var viol = (me.week.violations || []);
    wrap.appendChild(M.card(t('violations_week'), M.violationList(viol), h('a', { 'class': 'tg-link', href: '#/week' }, t('nav_week'))));

    if (settled) { introNodes.forEach(function (n) { wrap.appendChild(n); }); }

    ctx.every(1000, tick); tick();
    ctx.every(60000, function () { ctx.reloadMe().then(function () { tick(); M.renderNav(); }, function () { /* offline */ }); });
    return wrap;
  }

  /* ================= SMART FIX (0.3) ================= */
  var SF_ICON = { forgot_out: 'clock', missing_break: 'pause', double_scan: 'swap', missing_day: 'calendar' };
  function sfText(sg) {
    var f = sg.facts || {};
    if (sg.kind === 'forgot_out') { return t('sf_forgot_out_p', { start: f.startHM || '' }); }
    if (sg.kind === 'missing_break') { return t('sf_missing_break_p', { net: F.hm(f.netMin || 0), pause: String(f.pauseMin || 0), need: String(f.requiredMin || 30) }); }
    if (sg.kind === 'double_scan') { return t('sf_double_scan_p', { start: f.startHM || '', end: f.endHM || '' }); }
    return t('sf_missing_day_p');
  }
  function sfFixText(sg) {
    var x = sg.fix || {}, f = sg.facts || {};
    var out = sg.mode === 'delete' ? t('sf_fix_delete') : sg.kind === 'forgot_out' ? t('sf_fix_end', { end: x.end, pause: String(x.pauseMin) })
      : sg.kind === 'missing_break' ? t('sf_fix_pause', { pause: String(x.pauseMin) }) : t('sf_fix_add', { start: x.start, end: x.end, pause: String(x.pauseMin) });
    return out + (f.usual ? ' · ' + t('sf_usual') : '');
  }
  function sfReason(sg) { return sg.kind === 'forgot_out' ? t('sf_reason_forgot') : sg.kind === 'missing_break' ? t('sf_reason_break') : t('sf_note_add'); }
  function sfApply(sg) {
    var r = core.fixRequest(sg, sfReason(sg));
    if (!r) { return Promise.reject(new Error('fix')); }
    if (r.op === 'updateEntry') { return api.updateEntry(r.id, r.body); }
    if (r.op === 'deleteEntry') { return api.deleteEntry(r.id); }
    if (r.op === 'addEntry') { return api.addEntry(r.body); }
    return api.addCorrection(r.body);
  }
  function sfEntry(sg) {
    return api.entries(sg.day, sg.day).then(function (res) { return TG.model.list(res, 'entries').filter(function (e) { return e.id === sg.entryId; })[0] || null; });
  }
  function sfAdjust(sg) {
    var x = sg.fix || {};
    if (sg.mode === 'add') { return M.entryDialog(null, { day: sg.day, start: x.start, end: x.end, pauseMin: x.pauseMin, note: t('sf_note_add') }); }
    return sfEntry(sg).then(function (e) {
      if (!e) { return null; }
      if (sg.mode === 'edit') { return M.entryDialog(Object.assign({}, e, { pauseMin: x.pauseMin != null ? x.pauseMin : e.pauseMin })); }
      return M.correctionDialog(Object.assign({}, e, { origEndHM: e.endHM || null, endHM: x.end || e.endHM, pauseMin: x.pauseMin != null ? x.pauseMin : e.pauseMin }), sfReason(sg));
    });
  }
  function smartFixCard(ctx) {
    var body = h('div', { 'class': 'tg-sf__body-wrap' }, h('div', { 'class': 'tg-skel' }, h('i'), h('i'), h('i')));
    var countEl = h('span', { 'class': 'tg-sf__count', hidden: '' });
    var card = h('section', { 'class': 'tg-card tg-section tg-sf' },
      h('header', { 'class': 'tg-section__head' }, h('div', { 'class': 'tg-sf__head' }, h('span', { 'class': 'tg-sf__badge' }, ui.icon('spark', 20)), h('div', null, h('h2', null, t('sf_title'), countEl), h('p', { 'class': 'tg-hint' }, t('sf_sub'))))), body);
    function done(li, msg) {
      ui.toast(msg, 'ok'); ui.vibrate(20);
      li.classList.add('is-fixed');
      root.setTimeout(function () { ctx.reload(); }, 650);
    }
    function render(list) {
      if (!list.length) {
        card.classList.add('tg-sf--clean');
        ui.mount(body, h('div', { 'class': 'tg-sf__clean' }, ui.illus('check'), h('div', null, h('b', null, t('sf_clean_t')), h('p', { 'class': 'tg-hint' }, t('sf_clean')))));
        return;
      }
      countEl.textContent = String(list.length); countEl.removeAttribute('hidden');
      ui.mount(body, h('ul', { 'class': 'tg-sf__list' }, list.map(function (sg, i) {
        var li = h('li', { 'class': 'tg-sf__i tg-sf__i--' + sg.level, style: '--i:' + i });
        var applyBtn = M.btn(sg.mode === 'correction' ? t('sf_apply_req') : t('sf_apply'), sg.mode === 'delete' ? 'trash' : 'spark', function () {
          applyBtn.disabled = true;
          var go = sg.mode === 'delete' ? ui.confirm(t('del_entry_t'), t('del_entry_p', { time: (sg.facts.startHM || '') + '–' + (sg.facts.endHM || '') }), t('delete'), t('cancel'), true) : Promise.resolve(true);
          go.then(function (ok) {
            if (!ok) { applyBtn.disabled = false; return; }
            sfApply(sg).then(function () { done(li, sg.mode === 'correction' ? t('sf_done_req') : t('sf_done_edit')); }, function (e) { applyBtn.disabled = false; ui.toast(M.valMsg(e), 'err'); });
          });
        }, 'tg-btn--sm tg-btn--primary');
        var adjBtn = sg.mode !== 'delete' ? M.btn(t('sf_adjust'), 'edit', function () { sfAdjust(sg).then(function (r) { if (r) { done(li, sg.mode === 'correction' ? t('sf_done_req') : t('sf_done_edit')); } }); }, 'tg-btn--sm') : null;
        var absBtn = sg.kind === 'missing_day' ? h('a', { 'class': 'tg-btn tg-btn--sm', href: '#/absences' }, ui.icon('sun', 16), t('sf_absence')) : null;
        ui.mount(li, [h('span', { 'class': 'tg-sf__ic', 'aria-hidden': 'true' }, ui.icon(SF_ICON[sg.kind] || 'warn', 20)),
          h('div', { 'class': 'tg-sf__main' },
            h('div', { 'class': 'tg-sf__t' }, h('b', null, t('sf_' + sg.kind + '_t')), h('span', { 'class': 'tg-muted' }, F.day(sg.day)), sg.mode === 'correction' ? M.pill(t('sf_needs_ok'), 'info') : null),
            h('div', { 'class': 'tg-sf__p' }, sfText(sg)),
            h('div', { 'class': 'tg-sf__fix' }, ui.icon('spark', 14), h('span', null, sfFixText(sg)))),
          h('div', { 'class': 'tg-sf__act' }, applyBtn, adjBtn, absBtn)]);
        return li;
      })));
    }
    api.assistant().then(function (r) { if (ctx.isCurrent()) { render((r && r.suggestions) || []); } }, function () { if (card.parentNode) { card.parentNode.removeChild(card); } });
    return card;
  }

  /* ================= WOCHE ================= */
  function weekDays(wk, ctx) {
    var names = F.dayNames(), today = F.today();
    return wk.days.map(function (d, i) {
      return { date: d.day, label: names[i], net: d.netMin, flag: dayFlag(d), absent: !!((d.absence && !d.absence.minutes) || d.holiday), today: d.day === today, weekend: i >= 5,
        tip: F.day(d.day) + ': ' + F.hm(d.netMin) + (d.holiday ? ' · ' + d.holiday.name : '') + (d.absence ? ' · ' + kindLabel(d.absence.kind, d.absence.minutes) : '') };
    });
  }
  function dayTableRows(days, ctx) {
    return days.filter(function (d) { return d.entries.length || d.holiday || d.absence || d.violations.length || d.sollMin; }).map(function (d) {
      var badges = [];
      if (d.holiday) { badges.push(M.pill(d.holiday.name, 'info')); }
      if (d.absence) { badges.push(absencePill(d)); }
      (d.violations || []).forEach(function (v) { badges.push(M.pill(t('rule_short_' + v.rule), v.level === 'verstoss' ? 'bad' : 'warn')); });
      var delta = d.deltaMin;
      return { cls: (d.isToday ? 'is-today ' : '') + (dayFlag(d) === 'bad' ? 'is-bad' : ''), cells: [
        { node: h('b', null, F.day(d.day)) },
        { node: d.entries.length ? h('ul', { 'class': 'tg-elist tg-elist--in' }, d.entries.map(function (e) { return entryLine(e, function () { ctx.reload(); }); })) : h('span', { 'class': 'tg-muted' }, '–') },
        d.pauseMin ? d.pauseMin + ' min' : '–',
        d.netMin ? F.hm(d.netMin) : '–',
        d.sollMin ? F.hm(d.sollMin) : '–',
        { node: d.sollMin || d.netMin ? h('span', { 'class': delta < 0 ? 'tg-neg' : delta > 0 ? 'tg-pos' : '' }, F.sgn(delta)) : '–' },
        { node: h('span', { 'class': 'tg-badges' }, badges) }
      ] };
    });
  }
  var DAY_HEADERS = function () { return [[t('col_day')], [t('col_time'), 'tg-col-time'], [t('col_pause')], [t('col_net')], [t('col_soll')], [t('col_delta')], [t('col_notes')]]; };

  views.week = { title: 'nav_week', render: function (ctx) {
    var date = ctx.params.d || F.today();
    if (core.parseDay(date) === null) { date = F.today(); }
    return api.week(date).then(function (wk) {
      var wrap = h('div', { 'class': 'tg-grid' });
      var label = t('week_label', { kw: wk.kw, year: wk.year });
      var sub = F.day(wk.from) + ' – ' + F.day(wk.to);
      ctx.setActions([M.btn(t('print'), 'print', function () { root.print(); }, 'tg-btn--sm'), h('a', { 'class': 'tg-btn tg-btn--sm', href: api.exportCsvUrl(core.ymOf(wk.from), 'detail'), download: '' }, ui.icon('download', 16), t('csv'))]);
      ctx.setPrint(h('div', { 'class': 'tg-printhead__in' }, h('b', null, t('week_label', { kw: wk.kw, year: wk.year })), h('span', null, ' · ' + sub)));
      wrap.appendChild(M.periodNav(label, function () { ctx.go('week', { d: core.addDays(wk.from, -7) }); }, function () { ctx.go('week', { d: core.addDays(wk.from, 7) }); }, function () { ctx.go('week'); }, sub));
      var bad = wk.violations.filter(function (v) { return v.level === 'verstoss'; }).length, hints = wk.violations.length - bad;
      wrap.appendChild(h('div', { 'class': 'tg-kpis' },
        M.kpi(t('col_net'), F.hm(wk.netMin), t('of_target', { target: F.hm(wk.targetMin) }), wk.netMin > wk.limitMin ? 'bad' : ''),
        M.kpi(t('col_soll'), F.hm(wk.sollMin), wk.creditMin ? t('credit_n', { time: F.hm(wk.creditMin) }) : null),
        M.kpi(t('col_delta'), F.sgn(wk.deltaMin), null, wk.deltaMin < 0 ? 'warn' : ''),
        M.kpi(t('violations'), String(bad), t('hints_n', { n: hints }), bad ? 'bad' : '')));
      var days = weekDays(wk, ctx);
      wrap.appendChild(M.card(t('chart_hours'), [h('div', { 'class': 'tg-chartbox' }, TG.charts.bars(days, { W: 600, H: 250, dayTarget: 480, dayLimit: 600, showValues: true, label: t('chart_hours') + ' ' + label })), chartLegend()]));
      var blocks = wk.days.map(function (d, i) { return { label: F.dayNames()[i], startMin: d.firstHM ? core.parseClock(d.firstHM) : null, endMin: d.lastHM ? core.parseClock(d.lastHM) : null, flag: dayFlag(d), today: d.day === F.today(), weekend: i >= 5 }; });
      if (blocks.some(function (b) { return b.startMin !== null; })) { wrap.appendChild(M.card(t('chart_blocks'), h('div', { 'class': 'tg-chartbox' }, TG.charts.dayBlocks(blocks, { W: 600, H: 280 })), null, 'tg-noprint-sm')); }
      wrap.appendChild(M.card(t('days_title'), table(DAY_HEADERS(), dayTableRows(wk.days, ctx), 'tg-table--days'), null, 'tg-section--table'));
      wrap.appendChild(M.card(t('violations_week'), M.violationList(wk.violations)));
      return wrap;
    });
  } };
  function chartLegend() {
    return h('ul', { 'class': 'tg-legend' }, h('li', null, h('i', { 'class': 'tg-dot tg-dot--ok' }), t('legend_ok')), h('li', null, h('i', { 'class': 'tg-dot tg-dot--hint' }), t('legend_hint')), h('li', null, h('i', { 'class': 'tg-dot tg-dot--bad' }), t('legend_bad')),
      h('li', null, h('i', { 'class': 'tg-line tg-line--target' }), t('legend_8h')), h('li', null, h('i', { 'class': 'tg-line tg-line--limit' }), t('legend_10h')));
  }

  /* ================= MONAT ================= */
  views.month = { title: 'nav_month', render: function (ctx) {
    var ym = ctx.params.m && /^\d{4}-\d{2}$/.test(ctx.params.m) ? ctx.params.m : core.ymOf(F.today());
    return Promise.all([api.month(ym), api.timesheet(ym).catch(function () { return null; })]).then(function (res) {
      var mo = res[0], ts = res[1];
      var wrap = h('div', { 'class': 'tg-grid' });
      var label = core.fmtMonth(ym, TG.i18n.lang());
      ctx.setActions([M.btn(t('print'), 'print', function () { root.print(); }, 'tg-btn--sm'),
        h('a', { 'class': 'tg-btn tg-btn--sm', href: api.timesheetPdfUrl(ym), download: '' }, ui.icon('doc', 16), t('ts_pdf')),
        h('a', { 'class': 'tg-btn tg-btn--sm', href: api.exportCsvUrl(ym, 'detail'), download: '' }, ui.icon('download', 16), t('csv')),
        h('a', { 'class': 'tg-btn tg-btn--sm', href: api.exportCsvUrl(ym, 'payroll'), download: '' }, ui.icon('download', 16), t('csv_payroll'))]);
      ctx.setPrint(h('div', { 'class': 'tg-printhead__in' }, h('b', null, label)));
      wrap.appendChild(M.periodNav(label, function () { ctx.go('month', { m: core.addMonths(ym, -1) }); }, function () { ctx.go('month', { m: core.addMonths(ym, 1) }); }, function () { ctx.go('month'); }));
      var bad = mo.violations.filter(function (v) { return v.level === 'verstoss'; }).length;
      wrap.appendChild(h('div', { 'class': 'tg-kpis' }, M.kpi(t('col_net'), F.hm(mo.netMin)), M.kpi(t('col_soll'), F.hm(mo.sollMin), mo.creditMin ? t('credit_n', { time: F.hm(mo.creditMin) }) : null),
        M.kpi(t('col_delta'), F.sgn(mo.deltaMin), null, mo.deltaMin < 0 ? 'warn' : ''), M.kpi(t('violations'), String(bad), t('hints_n', { n: mo.violations.length - bad }), bad ? 'bad' : '')));
      if (ts) { wrap.appendChild(timesheetCard(ctx, ts, ym)); }
      var today = F.today();
      var items = mo.days.map(function (d) {
        return { date: d.day, label: String(+d.day.slice(8)), net: d.netMin, flag: dayFlag(d), absent: !!((d.absence && !d.absence.minutes) || d.holiday), today: d.day === today, weekend: d.dow >= 5, tip: F.day(d.day) + ': ' + F.hm(d.netMin) + (d.holiday ? ' · ' + d.holiday.name : '') + (d.absence ? ' · ' + kindLabel(d.absence.kind, d.absence.minutes) : '') };
      });
      wrap.appendChild(M.card(t('chart_hours'), [h('div', { 'class': 'tg-chartbox tg-chartbox--scroll' }, TG.charts.bars(items, { W: 760, H: 250, dayTarget: 480, dayLimit: 600, showValues: false, maxBar: 18, fill: 0.7, label: t('chart_hours') + ' ' + label })), chartLegend()]));
      if (mo.byProject && mo.byProject.length) {
        wrap.appendChild(M.card(t('by_project'), h('div', { 'class': 'tg-chartbox' }, TG.charts.hBars(mo.byProject.map(function (p) { return { name: p.project || t('no_project'), value: p.netMin }; }), { W: 560 }))));
      }
      var sc = core.surchargeList(mo.surcharges);
      if (sc.length) { wrap.appendChild(surchargeCard(sc)); }
      wrap.appendChild(M.card(t('days_title'), table(DAY_HEADERS(), dayTableRows(mo.days, ctx), 'tg-table--days'), null, 'tg-section--table'));
      wrap.appendChild(M.card(t('violations_month'), M.violationList(mo.violations)));
      return wrap;
    });
  } };

  /* Zuschlagsstunden § 3b EStG (0.3) */
  var SC_ICON = { night25: 'moon', night40: 'moon', sunday: 'sun', holiday125: 'calendar', holiday150: 'calendar' };
  function surchargeCard(list) {
    var max = Math.max.apply(null, list.map(function (x) { return x.min; }).concat([1]));
    return M.card(t('sc_title'), [h('ul', { 'class': 'tg-sc' }, list.map(function (x, i) {
      return h('li', { 'class': 'tg-sc__i tg-sc__i--' + x.key, style: '--i:' + i },
        h('span', { 'class': 'tg-sc__ic' }, ui.icon(SC_ICON[x.key], 18)),
        h('span', { 'class': 'tg-sc__l' }, t('sc_' + x.key), h('small', null, t('sc_' + x.key + '_h'))),
        h('b', { 'class': 'tg-sc__v' }, F.hm(x.min)),
        h('span', { 'class': 'tg-sc__bar' }, h('i', { style: 'width:' + Math.max(4, Math.round(x.min / max * 100)) + '%' })));
    })), h('p', { 'class': 'tg-hint' }, t('sc_hint'))], null, 'tg-sc-card');
  }

  /* Monatsabschluss: Stundenzettel als PDF, Bestätigung durch die Person, Freigabe durch den Chef */
  var TS_TONE = { open: 'warn', confirmed: 'info', approved: 'ok' };
  function signoffInfo(so) {
    var out = [], tz = TG.main.S.me && TG.main.S.me.timezone, lang = TG.i18n.lang();
    if (so.confirmedAt) { out.push(t('ts_confirmed_by', { name: so.confirmedByName || so.confirmedBy, date: core.fmtDateTime(so.confirmedAt, lang, tz) })); }
    if (so.approvedAt) { out.push(t('ts_approved_by', { name: so.approvedByName || so.approvedBy, date: core.fmtDateTime(so.approvedAt, lang, tz) })); }
    if (so.state === 'open' && so.reopenedAt) { out.push(t('ts_reopened_by', { name: so.reopenedByName || so.reopenedBy, date: core.fmtDateTime(so.reopenedAt, lang, tz) }) + (so.reopenReason ? ' (' + so.reopenReason + ')' : '')); }
    return out;
  }
  function timesheetCard(ctx, ts, ym) {
    var so = ts.signoff || { state: 'open' }, sum = ts.summary || {};
    var acts = [h('a', { 'class': 'tg-btn tg-btn--primary', href: api.timesheetPdfUrl(ym), download: '' }, ui.icon('download', 18), t('ts_pdf')),
      h('a', { 'class': 'tg-btn', href: api.timesheetPageUrl(ym), target: '_blank', rel: 'noopener' }, ui.icon('print', 18), t('ts_print'))];
    if (ts.canConfirm) {
      acts.push(M.btn(t('ts_confirm'), 'check', function () {
        ui.confirm(t('ts_confirm_t'), t('ts_confirm_p', { month: core.fmtMonth(ym, TG.i18n.lang()) }), t('ts_confirm'), t('cancel')).then(function (ok) {
          if (!ok) { return; }
          api.confirmMonth(ym).then(function () { ui.toast(t('ts_confirmed'), 'ok'); ctx.reload(); }, function (e) { ui.toast(M.valMsg(e), 'err'); });
        });
      }, 'tg-btn--go'));
    }
    var hint = so.state === 'approved' ? t('ts_locked_hint') : (!so.ended ? t('ts_not_ended') : (so.state === 'confirmed' ? t('ts_wait_chef') : t('ts_confirm_hint')));
    return M.card(t('ts_title'), [
      h('div', { 'class': 'tg-tshead' }, M.pill(t('ts_state_' + so.state), TS_TONE[so.state]), so.locked ? M.pill(t('ts_locked'), 'bad') : null,
        h('span', { 'class': 'tg-muted' }, t('ts_summary', { net: F.hm(sum.netMin || 0), soll: F.hm(sum.sollMin || 0), bal: F.sgn(sum.balanceMin || 0) }))),
      signoffInfo(so).map(function (x) { return h('div', { 'class': 'tg-muted' }, x); }),
      h('p', { 'class': 'tg-hint' }, hint), h('div', { 'class': 'tg-btnrow' }, acts)], null, 'tg-ts');
  }

  /* ================= ZEITKONTO ================= */
  // Zeiger zwischen −40 h und +40 h, fährt beim Öffnen von der Mitte an seinen Platz
  function balanceMeter(bal) {
    var span = 2400, knob = h('i', { style: 'left:50%' });
    root.setTimeout(function () { knob.style.left = (50 + core.clamp(bal / span, -1, 1) * 50) + '%'; }, 60);
    return h('div', null, h('div', { 'class': 'tg-balance__meter', role: 'img', 'aria-label': F.sgn(bal) }, knob),
      h('div', { 'class': 'tg-balance__scale', 'aria-hidden': 'true' }, h('span', null, '−40 h'), h('span', null, '0'), h('span', null, '+40 h')));
  }
  /* ================= PROGNOSE ================= */
  function forecastCard() {
    var horizon = 'month', delta = 0;
    var body = h('div', { 'class': 'tg-fc' });
    function seg(label, active, fn) {
      return h('button', { type: 'button', 'class': 'tg-seg__btn' + (active ? ' is-active' : ''), 'aria-pressed': active ? 'true' : 'false', onclick: fn }, label);
    }
    function load() {
      TG.ui.clear(body);
      body.appendChild(M.loading());
      api.forecast(horizon, delta).then(function (r) {
        TG.ui.clear(body);
        body.appendChild(h('div', { 'class': 'tg-fc__ctrl' },
          h('div', { 'class': 'tg-seg', role: 'group', 'aria-label': t('fc_horizon') },
            seg(t('fc_month'), horizon === 'month', function () { if (horizon !== 'month') { horizon = 'month'; load(); } }),
            seg(t('fc_year'), horizon === 'year', function () { if (horizon !== 'year') { horizon = 'year'; load(); } }))));
        var tone = r.endBalanceMin < 0 ? 'neg' : 'pos';
        body.appendChild(h('div', { 'class': 'tg-fc__head' },
          h('div', null,
            h('div', { 'class': 'tg-fc__l' }, t('fc_end', { date: F.dayLong(r.to) })),
            h('div', { 'class': 'tg-fc__v tg-fc__v--' + tone }, F.sgn(r.endBalanceMin)),
            h('div', { 'class': 'tg-muted' }, t('fc_change', { time: F.sgn(r.changeMin) }))),
          h('div', { 'class': 'tg-fc__meta' }, t('fc_workdays', { n: r.workDays, time: F.hm(r.targetMin) }))));
        var chips = h('div', { 'class': 'tg-fc__chips' }, h('span', { 'class': 'tg-fc__chips-l' }, t('fc_scenario')));
        (r.scenarios || []).forEach(function (sc) {
          var active = sc.dailyDeltaMin === r.dailyDeltaMin;
          var lbl = sc.dailyDeltaMin === 0 ? t('fc_same') : (sc.dailyDeltaMin > 0 ? '+' : '−') + Math.abs(sc.dailyDeltaMin) + ' ' + t('fc_min_per_day');
          chips.appendChild(h('button', { type: 'button', 'class': 'tg-chip tg-fc__chip' + (active ? ' is-active' : ''), 'aria-pressed': active ? 'true' : 'false',
            onclick: function () { if (delta !== sc.dailyDeltaMin) { delta = sc.dailyDeltaMin; load(); } } },
            h('span', null, lbl), h('b', { 'class': sc.endBalanceMin < 0 ? 'tg-neg' : sc.endBalanceMin > 0 ? 'tg-pos' : '' }, F.sgn(sc.endBalanceMin))));
        });
        body.appendChild(chips);
        body.appendChild(h('p', { 'class': 'tg-hint' }, r.zeroDeltaPerDayMin !== null
          ? t('fc_zero', { time: F.sgn(r.zeroDeltaPerDayMin) })
          : t('fc_zero_none')));
        var pts = (r.points || []).map(function (p) { return { label: core.fmtDayMonth(p.day, TG.i18n.lang()), value: p.balanceMin }; });
        if (pts.length > 14) {
          var step = Math.ceil(pts.length / 14), sampled = [];
          pts.forEach(function (p, i) { if (i === 0 || i === pts.length - 1 || i % step === 0) { sampled.push(p); } });
          pts = sampled;
        }
        body.appendChild(pts.length ? h('div', { 'class': 'tg-chartbox' }, TG.charts.balanceLine(pts, { W: 640, H: 240, label: t('fc_chart') })) : M.empty(t('fc_zero_none'), 'chart'));
        body.appendChild(h('p', { 'class': 'tg-hint' }, t('fc_note')));
      }, function (err) {
        TG.ui.clear(body);
        body.appendChild(M.errBox(err, load));
      });
    }
    load();
    return M.card(t('fc_title'), body);
  }

  views.account = { title: 'nav_account', render: function (ctx) {
    return api.account().then(function (a) {
      var wrap = h('div', { 'class': 'tg-grid' });
      var bal = a.balanceMin || 0;
      ctx.setActions([M.btn(t('print'), 'print', function () { root.print(); }, 'tg-btn--sm')]);
      ctx.setPrint(h('div', { 'class': 'tg-printhead__in' }, h('b', null, t('nav_account'))));
      wrap.appendChild(h('section', { 'class': 'tg-card tg-balance tg-balance--' + (bal < 0 ? 'neg' : 'pos') },
        h('div', { 'class': 'tg-balance__l' }, t('balance')), ui.countUp(h('div', { 'class': 'tg-balance__v' }), bal, F.sgn, 1100),
        balanceMeter(bal),
        h('div', { 'class': 'tg-muted' }, t('balance_asof', { date: a.asOf ? F.dayLong(a.asOf) : '–' }) + (a.since ? ' · ' + t('balance_since', { date: F.day(a.carry && a.carry.day > a.since ? a.carry.day : a.since) }) : '')),
        a.carry ? h('div', { 'class': 'tg-muted' }, t('ot_carry_incl', { year: String(a.carry.year), time: F.sgn(a.carry.minutes) })) : null,
        h('p', { 'class': 'tg-hint' }, t('balance_explain'))));
      var sp = a.split && a.split.enabled ? a.split : null;
      if (sp) {
        var accBal = sp.accountBalanceMin || 0, payout = sp.payoutTotalMin || 0;
        wrap.appendChild(M.card(t('split_title'), [
          h('p', { 'class': 'tg-hint' }, t('split_explain', { account: String(sp.accountPct), payout: String(100 - sp.accountPct) })),
          h('div', { 'class': 'tg-kpis' },
            M.kpi(t('split_account'), F.sgn(accBal), t('split_account_sub'), accBal < 0 ? 'warn' : ''),
            M.kpi(t('split_payout'), F.hm(payout), t('split_payout_sub'), ''))]));
      }
      wrap.appendChild(forecastCard());
      var hist = a.history || [];
      var pts = hist.map(function (r) { return { label: core.fmtMonthShort(r.ym, TG.i18n.lang()), value: r.balanceMin }; });
      wrap.appendChild(M.card(t('balance_curve'), hist.length ? h('div', { 'class': 'tg-chartbox' }, TG.charts.balanceLine(pts, { W: 640, H: 260, label: t('balance_curve') })) : M.empty(t('no_history'), 'chart')));
      if (hist.length) {
        var splitHead = sp ? [[t('split_account')], [t('split_payout')]] : [];
        var splitRows = function (r) {
          return sp
            ? [{ node: h('span', { 'class': (r.accountMin || 0) < 0 ? 'tg-neg' : (r.accountMin || 0) > 0 ? 'tg-pos' : '' }, (r.accountMin || 0) ? F.sgn(r.accountMin) : '–') }, { node: (r.payoutMin || 0) > 0 ? F.hm(r.payoutMin) : '–' }]
            : [];
        };
        var rows = hist.slice().reverse().map(function (r) {
          return { cells: [{ node: h('span', null, h('b', null, core.fmtMonth(r.ym, TG.i18n.lang())), r.carryMin != null ? h('div', { 'class': 'tg-muted' }, t('ot_carry_row', { time: F.sgn(r.carryMin) })) : null, r.flexMin != null ? h('div', { 'class': 'tg-muted' }, t('flex_row', { time: F.hm(r.flexMin) })) : null) }, F.hm(r.sollMin), F.hm(r.istMin), r.creditMin ? F.hm(r.creditMin) : '–', { node: h('span', { 'class': r.deltaMin < 0 ? 'tg-neg' : r.deltaMin > 0 ? 'tg-pos' : '' }, F.sgn(r.deltaMin)) }].concat(splitRows(r), [{ node: h('b', null, F.sgn(r.balanceMin)) }]) };
        });
        wrap.appendChild(M.card(t('months'), table([[t('col_month')], [t('col_soll')], [t('col_ist')], [t('col_credit')], [t('col_delta')]].concat(splitHead, [[t('balance')]]), rows), null, 'tg-section--table'));
      }
      return wrap;
    });
  } };

  TG.viewsTime = { timesheetCard: timesheetCard, signoffInfo: signoffInfo, TS_TONE: TS_TONE, entryLine: entryLine, table: table, dayFlag: dayFlag, kindLabel: kindLabel, chartLegend: chartLegend, weekDays: weekDays };
})(typeof self !== 'undefined' ? self : this);
