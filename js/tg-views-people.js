/* TimeGuardian – Ansichten Abwesenheiten, Korrekturen, Team. */
(function (root) {
  'use strict';
  var TG = root.TG = root.TG || {};
  var core = TG.core, ui = TG.ui, api = TG.api, h = ui.h, M = TG.main, F = M.F, VT = function () { return TG.viewsTime; };
  var t = function (k, p) { return TG.i18n.t(k, p); };
  var views = TG.views = TG.views || {};
  var KINDS = ['vacation', 'sick', 'flex', 'trip'];
  var STATUS_TONE = { pending: 'warn', approved: 'ok', rejected: 'bad' };
  var STATES = ['BW', 'BY', 'BE', 'BB', 'HB', 'HH', 'HE', 'MV', 'NI', 'NW', 'RP', 'SL', 'SN', 'ST', 'SH', 'TH'];

  function listOf(raw, key) { return TG.model.list(raw, key); }
  function rangeText(a) { return a.fromDay === a.toDay ? F.day(a.fromDay) : F.day(a.fromDay) + ' – ' + F.day(a.toDay); }
  // Gleitzeit in Stunden (was vom Zeitkonto abgeht), alles andere in Tagen
  function amountText(a) { return a.kind !== 'flex' || a.flexMin == null ? t('days_n', { n: a.days }) : a.flexMin ? F.hm(a.flexMin) : t('flex_none'); }
  function noteDialog(title, label, okLabel, danger) {
    var inp = h('textarea', { rows: '2', maxlength: '300', 'class': 'tg-input' });
    return ui.modal(title, ui.field(label, inp), [{ label: t('cancel'), value: null }, { label: okLabel, primary: !danger, danger: !!danger, value: function () { return inp.value.trim(); } }]);
  }

  /* ================= ABWESENHEITEN ================= */
  views.absences = { title: 'nav_absences', render: function (ctx) {
    var me = ctx.me, today = F.today();
    var year = ctx.params.y && /^\d{4}$/.test(ctx.params.y) ? ctx.params.y : today.slice(0, 4);
    var reqs = [api.absences('mine', core.addDays(today, -90), core.addDays(today, 400)), api.vacation(year).catch(function () { return null; })];
    if (me.isChef) { reqs.push(api.absences('pending')); reqs.push(api.absences('team', today, core.addDays(today, 60))); }
    return Promise.all(reqs).then(function (res) {
      var mine = listOf(res[0], 'absences'), vac = res[1] && res[1].vacation, pending = me.isChef ? listOf(res[2], 'absences') : [], team = me.isChef ? listOf(res[3], 'absences') : [];
      var wrap = h('div', { 'class': 'tg-grid' });
      if (vac) { wrap.appendChild(vacationCard(vac, function (y) { ctx.go('absences', { y: String(y) }); })); }

      if (me.isChef) {
        var pl = h('ul', { 'class': 'tg-reqs' });
        pending.forEach(function (a) {
          pl.appendChild(h('li', { 'class': 'tg-req' },
            h('div', { 'class': 'tg-req__main' }, h('b', null, a.name || a.uid), M.pill(VT().kindLabel(a.kind), 'info'), h('span', null, rangeText(a) + ' · ' + amountText(a)), (a.replaces || []).map(function (o) { return h('div', { 'class': 'tg-hint' }, t('sick_replaces', { kind: VT().kindLabel(o.kind), range: rangeText(o) })); }), a.note ? h('div', { 'class': 'tg-muted' }, a.note) : null),
            h('div', { 'class': 'tg-req__act' }, M.btn(t('approve'), 'check', function () { decide(a, 'approve'); }, 'tg-btn--sm tg-btn--primary'), M.btn(t('reject'), 'close', function () { noteDialog(t('reject_t'), t('reject_note'), t('reject'), true).then(function (n) { if (n !== null) { decide(a, 'reject', n); } }); }, 'tg-btn--sm'))));
        });
        wrap.appendChild(M.card(t('abs_pending'), pending.length ? pl : M.empty(t('abs_none_pending'), 'check')));
      }
      function decide(a, d, note) { api.decideAbsence(a.id, d, note).then(function () { ui.toast(d === 'approve' ? t('approved') : t('rejected'), 'ok'); ctx.reloadMe().then(function () { ctx.reload(); }); }, function (e) { ui.toast(M.valMsg(e), 'err'); }); }

      // Antrag
      var kind = ui.select(KINDS.map(function (k) { return [k, t('kind_' + k)]; }), 'vacation', { 'class': 'tg-input' });
      var from = h('input', { type: 'date', value: today, min: core.addDays(today, -90), max: core.addDays(today, 365), 'class': 'tg-input' });
      var to = h('input', { type: 'date', value: today, min: core.addDays(today, -90), max: core.addDays(today, 365), 'class': 'tg-input' });
      var note = h('input', { type: 'text', maxlength: '255', 'class': 'tg-input', autocomplete: 'off' });
      var err = h('div', { 'class': 'tg-formerr', role: 'alert', hidden: '' });
      from.addEventListener('change', function () { if (to.value < from.value) { to.value = from.value; } });
      // Gleitzeit: ganze Tage oder nur Stunden an einem Tag, mit Vorschau des Abzugs
      var part = ui.select([['day', t('flex_whole')], ['hours', t('flex_hours')]], 'day', { 'class': 'tg-input' });
      var hours = h('input', { type: 'text', inputmode: 'text', maxlength: '6', placeholder: t('flex_ph'), 'class': 'tg-input', autocomplete: 'off' });
      var toField = ui.field(t('abs_to'), to), hoursField = ui.field(t('flex_amount'), hours), info = h('p', { 'class': 'tg-hint', 'aria-live': 'polite' });
      var sickInfo = h('p', { 'class': 'tg-hint' }, t('sick_info'));
      var flexRow = h('div', { 'class': 'tg-row3' }, ui.field(t('flex_part'), part), hoursField), seq = 0;
      function partial() { return kind.value === 'flex' && part.value === 'hours'; }
      function showFlex() {
        var isFlex = kind.value === 'flex', my = ++seq;
        flexRow.hidden = info.hidden = !isFlex; sickInfo.hidden = kind.value !== 'sick'; toField.hidden = partial(); hoursField.hidden = !partial();
        if (!isFlex || !from.value) { return; }
        api.flexCost(from.value, partial() ? from.value : to.value || from.value).then(function (r) {
          if (my !== seq) { return; }
          info.textContent = !r.flexMin ? t('f_abs_free') : r.netMin != null ? t('flex_info_past', { soll: F.hm(r.flexMin), net: F.hm(r.netMin), time: F.hm(Math.max(0, r.flexMin - r.netMin)) }) : partial() ? t('flex_info_hours', { time: F.hm(r.flexMin) }) : t('flex_info_day', { time: F.hm(r.flexMin) });
        }, function () { if (my === seq) { info.textContent = ''; } });
      }
      [kind, part, from, to].forEach(function (el) { el.addEventListener('change', showFlex); });
      showFlex();
      var submit = h('button', { type: 'submit', 'class': 'tg-btn tg-btn--primary' }, ui.icon('plus', 18), t('abs_send'));
      var form = h('form', { 'class': 'tg-form tg-form--wide', onsubmit: function (e) {
        e.preventDefault(); err.setAttribute('hidden', '');
        var min = partial() ? core.parseHours(hours.value) : null;
        if (partial() && !(min > 0)) { err.textContent = t('f_abs_minutes'); err.removeAttribute('hidden'); hours.focus(); return; }
        submit.disabled = true;
        api.addAbsence({ kind: kind.value, fromDay: from.value, toDay: partial() ? from.value : to.value, minutes: min || undefined, note: note.value.trim() || undefined }).then(function (r) {
          var w = r && r.absence && r.absence.vacationWarning;
          if (w && w.exceeds) { ui.toast(t('vac_exceeds', { days: String(w.days), left: String(w.left), year: String(w.year) }), 'warn', 9000); } else { ui.toast(t('abs_sent'), 'ok'); }
          ctx.reload();
        }, function (er) {
          submit.disabled = false;
          var m = er && er.data && er.data.fields ? er.data.fields.map(function (f) { return t('f_abs_' + f); }).join(' ') : er && er.code === 'overlap' ? t('abs_overlap') : M.valMsg(er);
          err.textContent = m; err.removeAttribute('hidden');
        });
      } }, h('div', { 'class': 'tg-row3' }, ui.field(t('abs_kind'), kind), ui.field(t('abs_from'), from), toField), flexRow, info, sickInfo, ui.field(t('f_note_l'), note), err, h('div', null, submit));
      wrap.appendChild(M.card(t('abs_request'), form));

      // Liste
      var rows = mine.map(function (a) {
        var del = (a.status !== 'rejected') ? h('button', { type: 'button', 'class': 'tg-iconbtn tg-iconbtn--danger', title: t('abs_cancel'), 'aria-label': t('abs_cancel'), onclick: function () {
          ui.confirm(t('abs_cancel_t'), t('abs_cancel_p', { range: rangeText(a) }) + (a.kind === 'sick' && a.status === 'approved' ? ' ' + t('sick_cancel') : ''), t('abs_cancel'), t('cancel'), true).then(function (ok) { if (ok) { api.deleteAbsence(a.id).then(function () { ui.toast(t('deleted'), 'ok'); ctx.reload(); }, function (e) { ui.toast(M.valMsg(e), 'err'); }); } });
        } }, ui.icon('trash', 18)) : null;
        return { cells: [{ node: M.pill(VT().kindLabel(a.kind), 'info') }, rangeText(a), amountText(a), { node: M.pill(t('status_' + a.status), STATUS_TONE[a.status]) }, a.note || '–', { node: del }] };
      });
      wrap.appendChild(M.card(t('abs_mine'), mine.length ? VT().table([[t('abs_kind')], [t('abs_range')], [t('flex_part')], [t('col_status')], [t('f_note_l')], ['']], rows) : M.empty(t('abs_none'), 'sun'), null, 'tg-section--table'));

      if (me.isChef) {
        var trows = team.map(function (a) { return { cells: [{ node: h('b', null, a.name || a.uid) }, { node: M.pill(VT().kindLabel(a.kind), 'info') }, rangeText(a), amountText(a), { node: M.pill(t('status_' + a.status), STATUS_TONE[a.status]) }] }; });
        wrap.appendChild(M.card(t('abs_team'), team.length ? VT().table([[t('col_person')], [t('abs_kind')], [t('abs_range')], [t('flex_part')], [t('col_status')]], trows) : M.empty(t('abs_none_team'), 'users'), null, 'tg-section--table'));
      }
      return wrap;
    });
  } };

  /* Urlaubskonto eines Jahres (eigene Sicht und Personendialog im Team) */
  function vacationCard(v, onYear, title) {
    var entSub = [];
    if (v.basis === 'person') { entSub.push(t('vac_personal')); }
    else if (v.workdays != null && v.workdays !== 5) { entSub.push(t('vac_default_scaled', { days: String(v.defaultDays), wd: String(v.workdays) })); }
    if (v.months < 12) { entSub.push(t('vac_prorata', { m: String(v.months) })); }
    var kpis = h('div', { 'class': 'tg-kpis tg-kpis--sm' },
      M.kpi(t('vac_entitlement'), t('vac_d', { n: v.entitlement }), entSub.length ? entSub.join(' · ') : null),
      M.kpi(t('vac_carry'), t('vac_d', { n: v.carry }), v.carry ? (v.carryExpired ? t('vac_carry_expired', { n: v.carryExpired }) : t('vac_carry_until', { date: v.carryExpires ? F.day(v.carryExpires) : '–' })) : null),
      M.kpi(t('vac_taken'), t('vac_d', { n: v.taken }), t('vac_planned_n', { n: v.planned })),
      M.kpi(t('vac_pending'), t('vac_d', { n: v.pending })),
      M.kpi(t('vac_remaining'), t('vac_d', { n: v.remaining }), v.pending ? t('vac_after_pending', { n: v.remainingAfterPending }) : null, v.remainingAfterPending < 0 ? 'bad' : (v.remaining <= 3 ? 'warn' : '')));
    var nav = onYear ? M.periodNav(String(v.year), function () { onYear(v.year - 1); }, function () { onYear(v.year + 1); }, null) : null;
    var notes = [];
    if (v.carryAtRisk) { notes.push(h('div', { 'class': 'tg-banner tg-banner--warn' }, ui.icon('warn', 18), h('span', null, t('vac_at_risk', { n: v.carryAtRisk, date: v.carryExpires ? F.day(v.carryExpires) : '–' })))); }
    notes.push(h('p', { 'class': 'tg-hint' }, t('vac_hint', { days: String(v.defaultDays), expiry: v.expiry ? v.expiry.split('-').reverse().join('.') + '.' : t('vac_never') })));
    var plan = onYear && v.year >= +F.today().slice(0, 4) ? h('a', { 'class': 'tg-btn tg-btn--sm', href: '#/bridge?y=' + v.year }, ui.icon('bridge', 18), t('br_open')) : null;
    return M.card(title || t('vac_title'), [nav, kpis].concat(notes), plan, 'tg-vac');
  }

  /* ================= KORREKTUREN ================= */
  function diffRow(cur, prop) {
    function seg(o) { return (o.startHM || '–') + '–' + (o.endHM || '–') + ' · ' + t('pause_short') + ' ' + (o.pauseMin != null ? o.pauseMin : 0) + ' min'; }
    return h('span', { 'class': 'tg-diff' }, h('span', { 'class': 'tg-diff__old' }, seg(cur)), h('span', { 'class': 'tg-diff__arrow', 'aria-label': t('becomes') }, '→'), h('span', { 'class': 'tg-diff__new' }, seg(prop)));
  }
  function auditSummary(a) {
    var keys = {}, out = [];
    [a.before, a.after].forEach(function (o) { if (o && typeof o === 'object') { Object.keys(o).forEach(function (k) { keys[k] = 1; }); } });
    Object.keys(keys).forEach(function (k) {
      var b = a.before ? a.before[k] : undefined, n = a.after ? a.after[k] : undefined;
      if (JSON.stringify(b) === JSON.stringify(n)) { return; }
      if (/^(id|uid|createdAt|updatedAt|start|end)$/.test(k) && k !== 'start' && k !== 'end') { return; }
      out.push(k + ': ' + fmtVal(b) + ' → ' + fmtVal(n));
    });
    return out;
  }
  function fmtVal(v) { return v === undefined || v === null ? '∅' : (typeof v === 'object' ? JSON.stringify(v) : String(v)); }

  views.corrections = { title: 'nav_corrections', render: function (ctx) {
    var me = ctx.me, today = F.today(), from = core.addDays(today, -60);
    var reqs = [api.corrections('mine'), api.entries(from, today), api.audit(me.uid, from, today)];
    if (me.isChef) { reqs.push(api.corrections('pending')); }
    return Promise.all(reqs.map(function (p, i) { return i === 2 ? p.catch(function () { return { audit: [] }; }) : p; })).then(function (res) {
      var mine = listOf(res[0], 'corrections'), entries = listOf(res[1], 'entries'), audit = listOf(res[2], 'audit'), pending = me.isChef ? listOf(res[3], 'corrections') : [];
      var wrap = h('div', { 'class': 'tg-grid' });
      function decide(c, d, note) { api.decideCorrection(c.id, d, note).then(function () { ui.toast(d === 'approve' ? t('approved') : t('rejected'), 'ok'); ctx.reloadMe().then(function () { ctx.reload(); }); }, function (e) { ui.toast(M.valMsg(e), 'err'); }); }

      if (me.isChef) {
        var pl = h('ul', { 'class': 'tg-reqs' });
        pending.forEach(function (c) {
          pl.appendChild(h('li', { 'class': 'tg-req' }, h('div', { 'class': 'tg-req__main' }, h('b', null, c.name || c.uid), h('span', { 'class': 'tg-muted' }, F.day(c.day)), h('div', null, diffRow(c.current, c.proposed)), h('div', { 'class': 'tg-reason' }, c.reason)),
            h('div', { 'class': 'tg-req__act' }, M.btn(t('approve'), 'check', function () { decide(c, 'approve'); }, 'tg-btn--sm tg-btn--primary'), M.btn(t('reject'), 'close', function () { noteDialog(t('reject_t'), t('reject_note'), t('reject'), true).then(function (n) { if (n !== null) { decide(c, 'reject', n); } }); }, 'tg-btn--sm'))));
        });
        wrap.appendChild(M.card(t('corr_pending'), pending.length ? pl : M.empty(t('corr_none_pending'), 'check')));
      }

      var done = entries.filter(function (e) { return !e.running; }).slice().reverse();
      var erows = done.slice(0, 30).map(function (e) {
        return { cells: [{ node: h('b', null, F.day(e.day)) }, e.startHM + '–' + e.endHM, F.hm(e.netMin), { node: e.project ? M.pill(e.project) : '–' }, { node: M.btn(t('corr_ask'), 'edit', function () { M.correctionDialog(e).then(function (r) { if (r) { ui.toast(t('corr_sent'), 'ok'); ctx.reload(); } }); }, 'tg-btn--sm') }] };
      });
      wrap.appendChild(M.card(t('corr_pick'), done.length ? [h('p', { 'class': 'tg-hint' }, t('corr_hint')), VT().table([[t('col_day')], [t('col_time')], [t('col_net')], [t('f_project_l')], ['']], erows)] : M.empty(t('no_entries'), 'clock'), null, 'tg-section--table'));

      var mrows = mine.map(function (c) { return { cells: [{ node: h('b', null, F.day(c.day)) }, { node: diffRow(c.current, c.proposed) }, c.reason, { node: M.pill(t('status_' + c.status), STATUS_TONE[c.status]) }] }; });
      wrap.appendChild(M.card(t('corr_mine'), mine.length ? VT().table([[t('col_day')], [t('corr_change')], [t('corr_reason')], [t('col_status')]], mrows) : M.empty(t('corr_none'), 'edit'), null, 'tg-section--table'));

      var al = h('ul', { 'class': 'tg-audit' });
      audit.slice(0, 40).forEach(function (a) {
        var sum = auditSummary(a);
        al.appendChild(h('li', { 'class': 'tg-audit__i' }, h('div', { 'class': 'tg-audit__h' }, h('b', null, t('audit_' + String(a.kind).replace(/\./g, '_')) === ('audit_' + String(a.kind).replace(/\./g, '_')) ? a.kind : t('audit_' + String(a.kind).replace(/\./g, '_'))), h('span', { 'class': 'tg-muted' }, core.fmtDateTime(a.at, TG.i18n.lang(), me.timezone) + ' · ' + a.actor)),
          sum.length ? h('div', { 'class': 'tg-audit__d' }, sum.slice(0, 5).map(function (x) { return h('div', null, x); })) : null));
      });
      wrap.appendChild(M.card(t('audit_t'), audit.length ? [h('p', { 'class': 'tg-hint' }, t('audit_hint')), al] : M.empty(t('audit_none'), 'info')));
      return wrap;
    });
  } };

  /* ================= TEAM ================= */
  function personDialog(p, week, ctx) {
    var body = h('div', { 'class': 'tg-persondlg' }, M.loading());
    var from = week.from, to = week.to;
    var m = ui.modal(p.name, body, [{ label: t('close'), value: null }]), changed = false;
    m.then(function () { if (changed) { ctx.reload(); } }); // Salden in der Teamliste auffrischen
    api.teamPerson(p.uid, from, to).then(function (r) {
      var names = F.dayNames(), today = F.today();
      var days = (r.days || []).map(function (d, i) { return { date: d.day, label: names[i] || '', net: d.netMin, flag: VT().dayFlag(d), absent: !!((d.absence && !d.absence.minutes) || d.holiday), today: d.day === today, weekend: i >= 5 }; });
      var blocks = (r.days || []).map(function (d, i) { return { label: names[i] || '', startMin: d.firstHM ? core.parseClock(d.firstHM) : null, endMin: d.lastHM ? core.parseClock(d.lastHM) : null, flag: VT().dayFlag(d), today: d.day === today, weekend: i >= 5 }; });
      var balKpi = M.kpi(t('balance'), F.sgn((r.account && r.account.balanceMin) || 0));
      var kids = [h('div', { 'class': 'tg-kpis tg-kpis--sm' }, M.kpi(t('col_net'), F.hm(p.netMin)), balKpi, M.kpi(t('state'), t('state_' + ((r.user && r.user.state && r.user.state.state) || 'none'))))];
      if (days.length) { kids.push(h('div', { 'class': 'tg-chartbox' }, TG.charts.bars(days, { W: 560, H: 220, dayTarget: 480, dayLimit: 600, showValues: true, label: p.name }))); }
      if (blocks.some(function (b) { return b.startMin !== null; })) { kids.push(h('div', { 'class': 'tg-chartbox' }, TG.charts.dayBlocks(blocks, { W: 560, H: 240, label: p.name }))); }
      // Person einstellen: Soll, Arbeitstage, Stempeln ohne Kiosk, Urlaubsanspruch, Eintritt/Austritt, Bundesland
      var cf = r.conf || {};
      var wh = h('input', { type: 'number', min: '0', max: '60', step: '0.5', 'class': 'tg-input', placeholder: '40', inputmode: 'decimal', value: cf.weeklyMin != null ? String(Math.round(cf.weeklyMin / 6) / 10) : '' });
      var mask = cf.daysMask != null ? cf.daysMask : 31;
      var boxes = F.dayNames().map(function (d, i) { return h('label', { 'class': 'tg-chk' }, h('input', { type: 'checkbox', checked: !!(mask & (1 << i)), 'data-bit': String(i) }), h('span', null, d)); });
      var remoteCb = h('input', { type: 'checkbox', checked: !!cf.remoteOk, name: 'remoteOk' });
      var defVac = (r.vacation && r.vacation.defaultFullYear != null) ? r.vacation.defaultFullYear : ((r.vacation && r.vacation.defaultDays) || 30);
      var vacIn = h('input', { type: 'number', min: '0', max: '60', step: '1', 'class': 'tg-input', inputmode: 'numeric', name: 'vacDays', value: cf.vacDays != null ? String(cf.vacDays) : '', placeholder: String(defVac) });
      var entryIn = h('input', { type: 'date', 'class': 'tg-input', name: 'entryDay', value: cf.entryDay || '' });
      var exitIn = h('input', { type: 'date', 'class': 'tg-input', name: 'exitDay', value: cf.exitDay || '' });
      var stateSel = ui.select([['', t('person_state_company')]].concat(STATES.map(function (k) { return [k, k]; })), cf.state || '', { 'class': 'tg-input', name: 'state' });
      var payIn = h('input', { type: 'text', maxlength: '20', 'class': 'tg-input tg-input--mono', name: 'payrollNo', autocomplete: 'off', value: cf.payrollNo || '', placeholder: p.uid });
      var saveErr = h('div', { 'class': 'tg-formerr', role: 'alert', hidden: '' });
      var vacBox = h('div');
      function showVac(v) { ui.mount(vacBox, v ? [vacationCard(v, null, t('vac_title_y', { year: v.year })), carryForm(v)] : []); }
      function carryForm(v) {
        var cin = h('input', { type: 'number', min: '0', max: '60', step: '1', 'class': 'tg-input', inputmode: 'numeric', name: 'carry', value: v.carryManual ? String(v.carry) : '', placeholder: String(v.carry) });
        var cerr = h('div', { 'class': 'tg-formerr', role: 'alert', hidden: '' });
        return h('div', { 'class': 'tg-row2 tg-carry' }, ui.field(t('vac_carry_set', { year: v.year }), cin, t('vac_carry_set_h')), h('div', { 'class': 'tg-field' }, h('label', null, '\u00a0'),
          M.btn(t('vac_carry_save'), 'check', function () {
            cerr.setAttribute('hidden', '');
            api.setCarry(p.uid, v.year, cin.value === '' ? null : parseInt(cin.value, 10)).then(function (rr) { ui.toast(t('saved'), 'ok'); showVac(rr.vacation); }, function (e) { cerr.textContent = M.valMsg(e); cerr.removeAttribute('hidden'); });
          }, 'tg-btn--sm'), cerr));
      }
      // Überstunden-Übertrag: Startsaldo des Zeitkontos am 1. Januar (laufendes oder nächstes Jahr; ab Oktober ist das nächste vorgewählt)
      function overtimeForm(list) {
        var y0 = parseInt(today.slice(0, 4), 10), set = {}, years = [y0, y0 + 1];
        function take(l) { set = {}; (l || []).forEach(function (x) { set[x.year] = x.minutes; }); }
        function txt(y) { return set[y] == null ? '' : F.sgn(set[y]).replace(' h', ''); }
        take(list);
        var sel = ui.select(years.map(function (y) { return [String(y), String(y)]; }), String(today.slice(5, 7) >= '10' ? y0 + 1 : y0), { 'class': 'tg-input', name: 'otYear' });
        var inp = h('input', { type: 'text', maxlength: '9', autocomplete: 'off', 'class': 'tg-input', name: 'otCarry', placeholder: t('ot_carry_ph') });
        var err = h('div', { 'class': 'tg-formerr', role: 'alert', hidden: '' });
        function fill() { inp.value = txt(sel.value); err.setAttribute('hidden', ''); }
        function fail(msg) { err.textContent = msg; err.removeAttribute('hidden'); }
        sel.addEventListener('change', fill); fill();
        return h('div', { 'class': 'tg-targetform' }, h('h3', null, t('ot_carry_t')), h('p', { 'class': 'tg-hint' }, t('ot_carry_p')),
          h('div', { 'class': 'tg-row2' }, ui.field(t('ot_carry_year'), sel), ui.field(t('ot_carry_in'), inp, t('ot_carry_h'))), err,
          M.btn(t('ot_carry_save'), 'check', function () {
            var raw = inp.value.trim(), min = raw === '' ? null : core.parseHours(raw), y = parseInt(sel.value, 10);
            if (raw !== '' && min === null) { fail(t('ot_carry_bad')); return; }
            err.setAttribute('hidden', '');
            api.setOvertimeCarry(p.uid, y, min).then(function (rr) {
              take(rr.overtimeCarry); fill(); changed = true; ui.toast(t('saved'), 'ok');
              var k = M.kpi(t('balance'), F.sgn(rr.account.balanceMin || 0)); balKpi.parentNode.replaceChild(k, balKpi); balKpi = k;
            }, function (e) { fail(M.valMsg(e)); });
          }, 'tg-btn--sm'));
      }
      kids.push(h('div', { 'class': 'tg-targetform' }, h('h3', null, t('target_t')),
        h('div', { 'class': 'tg-row2' }, ui.field(t('target_week'), wh), h('div', { 'class': 'tg-field' }, h('label', null, t('target_days')), h('div', { 'class': 'tg-chks' }, boxes))),
        h('label', { 'class': 'tg-switch' }, remoteCb, h('span', null, t('person_remote'))), h('div', { 'class': 'tg-hint' }, t('person_remote_h')),
        h('div', { 'class': 'tg-row2' }, ui.field(t('person_vac'), vacIn, t('person_vac_h', { n: String(defVac) })), ui.field(t('person_state'), stateSel)),
        h('div', { 'class': 'tg-row2' }, ui.field(t('person_entry'), entryIn), ui.field(t('person_exit'), exitIn)),
        ui.field(t('person_payroll'), payIn, t('person_payroll_h')), saveErr,
        M.btn(t('save'), 'check', function () {
          if (!wh.value) { saveErr.textContent = t('target_need'); saveErr.removeAttribute('hidden'); return; }
          saveErr.setAttribute('hidden', '');
          var mk = 0; boxes.forEach(function (b, i) { if (b.querySelector('input').checked) { mk |= (1 << i); } });
          api.setTarget(p.uid, { weeklyMin: Math.round(parseFloat(wh.value) * 60) || 0, daysMask: mk, remoteOk: remoteCb.checked, vacDays: vacIn.value === '' ? null : parseInt(vacIn.value, 10),
            entryDay: entryIn.value || null, exitDay: exitIn.value || null, state: stateSel.value || null, payrollNo: payIn.value.trim() }).then(function () {
            ui.toast(t('saved'), 'ok');
            return api.vacation(null, p.uid).then(function (vv) { showVac(vv.vacation); });
          }, function (e) { saveErr.textContent = M.valMsg(e); saveErr.removeAttribute('hidden'); });
        }, 'tg-btn--sm tg-btn--primary')));
      showVac(r.vacation);
      kids.push(overtimeForm(r.overtimeCarry), vacBox, h('h3', null, t('violations')), M.violationList(r.violations || []));
      ui.mount(body, kids);
    }, function (err) { ui.mount(body, M.errBox(err)); });
  }

  /* Monatsabschluss im Team: Stundenzettel je Person (PDF, freigeben, wieder öffnen), ZIP, Stunden pro Projekt */
  function teamMonthCard(ctx) {
    var ym = ctx.params.m && /^\d{4}-\d{2}$/.test(ctx.params.m) ? ctx.params.m : core.addMonths(core.ymOf(F.today()), -1);
    var body = h('div', null, M.loading()), projBox = h('div');
    function load() {
      ui.mount(body, M.loading());
      Promise.all([api.teamTimesheets(ym), api.teamProjects(ym).catch(function () { return null; })]).then(function (res) {
        var list = res[0].people || [], pr = res[1];
        var rows = list.map(function (p) {
          var so = p.signoff || { state: 'open' }, acts = [h('a', { 'class': 'tg-btn tg-btn--sm', href: api.timesheetPdfUrl(ym, p.uid), download: '', title: t('ts_pdf') }, ui.icon('download', 16), 'PDF')];
          if (p.canDecide && so.state !== 'approved' && so.ended) {
            acts.push(M.btn(t('ts_approve'), 'check', function () {
              var warn = so.state !== 'confirmed' ? t('ts_approve_unconfirmed') + ' ' : '';
              ui.confirm(t('ts_approve_t'), warn + t('ts_approve_p', { name: p.name, month: core.fmtMonth(ym, TG.i18n.lang()) }), t('ts_approve'), t('cancel')).then(function (ok) {
                if (ok) { api.approveMonth(p.uid, ym).then(function () { ui.toast(t('ts_approved'), 'ok'); load(); }, function (e) { ui.toast(M.valMsg(e), 'err'); }); }
              });
            }, 'tg-btn--sm tg-btn--primary'));
          }
          if (p.canDecide && so.state !== 'open') {
            acts.push(M.btn(t('ts_reopen'), 'refresh', function () {
              noteDialog(t('ts_reopen_t'), t('ts_reopen_reason'), t('ts_reopen'), true).then(function (n) {
                if (n === null) { return; }
                api.reopenMonth(p.uid, ym, n).then(function () { ui.toast(t('ts_reopened'), 'ok'); load(); }, function (e) { ui.toast(M.valMsg(e), 'err'); });
              });
            }, 'tg-btn--sm'));
          }
          return { cells: [{ node: h('b', null, p.name) }, { node: M.pill(t('ts_state_' + so.state), VT().TS_TONE[so.state]) }, { node: h('span', { 'class': 'tg-muted' }, VT().signoffInfo(so).join(' · ') || '–') }, { node: h('span', { 'class': 'tg-btnrow' }, acts) }] };
        });
        var done = list.filter(function (p) { return p.signoff && p.signoff.state === 'approved'; }).length;
        ui.mount(body, [h('p', { 'class': 'tg-hint' }, t('ts_team_hint', { done: done, n: list.length })),
          list.length ? VT().table([[t('col_person')], [t('col_status')], [t('ts_col_info')], ['']], rows, 'tg-table--ts') : M.empty(t('team_none'), 'users')]);
        if (pr) {
          var prow = (pr.rows || []).map(function (x) { return { cells: [{ node: h('b', null, x.project ? (x.projectName && x.projectName !== x.project ? x.project + ' · ' + x.projectName : x.project) : t('no_project')) }, x.name, F.hm(x.netMin)] }; });
          ui.mount(projBox, M.card(t('proj_team_t', { month: core.fmtMonth(ym, TG.i18n.lang()) }), [
            (pr.totals || []).length ? h('div', { 'class': 'tg-chartbox' }, TG.charts.hBars(pr.totals.map(function (x) { return { name: x.project ? (x.projectName || x.project) : t('no_project'), value: x.netMin }; }), { W: 560 })) : M.empty(t('proj_none_month'), 'folder'),
            prow.length ? VT().table([[t('f_project_l')], [t('col_person')], [t('col_net')]], prow) : null,
            h('div', { 'class': 'tg-btnrow' }, h('a', { 'class': 'tg-btn tg-btn--sm', href: api.teamExportUrl(ym, 'projects'), download: '' }, ui.icon('download', 16), t('csv_projects')))], null, 'tg-section--table'));
        }
      }, function (err) { ui.mount(body, M.errBox(err, load)); });
    }
    load();
    var nav = M.periodNav(core.fmtMonth(ym, TG.i18n.lang()), function () { ctx.go('team', { m: core.addMonths(ym, -1) }); }, function () { ctx.go('team', { m: core.addMonths(ym, 1) }); }, null);
    return h('div', { 'class': 'tg-grid tg-grid--sub' }, M.card(t('ts_team_t'), [nav, body], h('a', { 'class': 'tg-btn tg-btn--sm tg-btn--primary', href: api.teamZipUrl(ym), download: '' }, ui.icon('download', 16), t('ts_zip')), 'tg-section--table tg-ts-team'), projBox);
  }

  /* ================= LIVE-ANWESENHEIT + APPELL (0.3) ================= */
  var PR_ICON = { in: 'home', pause: 'pause', remote: 'pin', absent: 'sun', done: 'check', out: 'circle' };
  function boardBar(b) {
    var segs = core.boardSegments(b.counts, b.total);
    return h('div', { 'class': 'tg-board__bar', role: 'img', 'aria-label': segs.map(function (x) { return t('pr_st_' + x.key) + ' ' + x.n; }).join(', ') },
      segs.map(function (x) { return h('i', { 'class': 'tg-board__seg tg-pr--' + x.key, style: 'width:' + x.pct + '%', title: t('pr_st_' + x.key) + ': ' + x.n }); }));
  }
  function boardLegend(b) {
    return h('ul', { 'class': 'tg-board__legend' }, core.BOARD_ORDER.map(function (k) {
      return h('li', { 'class': 'tg-pr--' + k + ((b.counts[k] || 0) ? '' : ' is-zero') }, h('i', { 'aria-hidden': 'true' }), h('b', null, String(b.counts[k] || 0)), h('span', null, t('pr_st_' + k)));
    }));
  }
  function personChip(r, onClick) {
    var sub = r.status === 'absent' ? (r.absence ? t('kind_' + r.absence) : t('pr_st_absent')) : r.since && r.status !== 'out' ? t('pr_since', { time: F.clock(r.since) }) : t('pr_st_' + r.status);
    if (r.status === 'remote' && r.location) { sub += ' · ' + t('loc_' + r.location); }
    var tag = onClick ? 'button' : 'div';
    return h(tag, { type: onClick ? 'button' : null, 'class': 'tg-chipp tg-pr--' + r.status, onclick: onClick || null },
      h('span', { 'class': 'tg-chipp__av' }, r.initials, h('i', { 'class': 'tg-chipp__dot', 'aria-hidden': 'true' })),
      h('span', { 'class': 'tg-chipp__n' }, r.name), h('span', { 'class': 'tg-chipp__s' }, sub));
  }
  function liveBoardCard(ctx, people, open, fallback) {
    var body = h('div', { 'class': 'tg-board' }, h('div', { 'class': 'tg-skel' }, h('i'), h('i')));
    var rcBtn = M.btn(t('pr_rollcall'), 'siren', function () { if (last) { rollCall(last); } }, 'tg-btn--sm tg-btn--danger-o');
    rcBtn.disabled = true;
    var last = null;
    var byUid = {}; people.forEach(function (p) { byUid[p.uid] = p; });
    function draw(b) {
      last = b; rcBtn.disabled = false;
      var groups = core.BOARD_ORDER.filter(function (k) { return b.counts[k]; });
      ui.mount(body, [h('div', { 'class': 'tg-board__top' }, h('div', { 'class': 'tg-board__big' }, h('b', null, String(b.onSite)), h('span', null, t('pr_onsite_l', { n: b.total }))), boardLegend(b)), boardBar(b),
        groups.length ? h('div', { 'class': 'tg-board__grid' }, b.people.map(function (r, i) {
          var el = personChip(r, byUid[r.uid] ? function () { open(byUid[r.uid]); } : null); el.style.setProperty('--i', String(i)); return el;
        })) : M.empty(t('pr_empty'), 'users')]);
    }
    function load() { api.presence().then(function (b) { if (ctx.isCurrent()) { draw(b); } }, function () { if (!last) { ui.mount(body, fallback); } }); }
    load(); ctx.every(30000, load);
    return M.card(t('pr_title'), body, rcBtn, 'tg-board-card');
  }
  /* Appell / Evakuierung: Vollbild-Liste der Personen vor Ort zum Abhaken, druckbar */
  function rollCall(b) {
    var checked = {}, doc = root.document;
    var list = b.people.filter(function (p) { return p.onSite; });
    var countEl = h('div', { 'class': 'tg-rc__count' }), missEl = h('div', { 'class': 'tg-rc__miss' });
    var ring = TG.charts.ring({ size: 120, rings: [{ r: 50, width: 10, frac: 0, cls: 'tg-lv-ok' }] });
    var ul = h('ul', { 'class': 'tg-rc__list' });
    function upd() {
      var x = core.rollCallSummary(list, checked);
      countEl.textContent = t('pr_rc_count', { safe: x.safe, total: x.total });
      missEl.textContent = x.total ? (x.done ? t('pr_rc_all') : t('pr_rc_missing', { n: x.missing })) : t('pr_rc_none');
      missEl.className = 'tg-rc__miss' + (x.done ? ' is-done' : '');
      TG.charts.updateRing(ring, [x.total ? x.safe / x.total : 0], [x.done ? 'ok' : 'warn']);
    }
    list.forEach(function (p) {
      var li = h('li', null, h('button', { type: 'button', 'class': 'tg-rc__p', 'aria-pressed': 'false', onclick: function (e) {
        checked[p.key] = !checked[p.key]; var btn = e.currentTarget; btn.setAttribute('aria-pressed', String(!!checked[p.key])); btn.classList.toggle('is-safe', !!checked[p.key]); ui.vibrate(15); upd();
      } }, h('span', { 'class': 'tg-rc__box', 'aria-hidden': 'true' }, ui.icon('check', 22)), h('span', { 'class': 'tg-rc__n' }, p.name), h('span', { 'class': 'tg-rc__s' }, p.status === 'pause' ? t('pr_st_pause') : t('pr_since', { time: F.clock(p.since) }))));
      ul.appendChild(li);
    });
    var close = function () { if (back.parentNode) { back.parentNode.removeChild(back); } doc.removeEventListener('keydown', onKey); doc.documentElement.classList.remove('tg-rc-open'); };
    var onKey = function (e) { if (e.key === 'Escape') { close(); } };
    var back = h('div', { 'class': 'tg-rc', role: 'dialog', 'aria-modal': 'true', 'aria-label': t('pr_rc_t') },
      h('div', { 'class': 'tg-rc__in' },
        h('header', { 'class': 'tg-rc__head' }, h('span', { 'class': 'tg-rc__ic' }, ui.icon('siren', 26)), h('div', null, h('h2', null, t('pr_rc_t')), h('p', null, t('pr_rc_p') + ' ' + t('pr_rc_asof', { time: F.clock(b.asOf) })))),
        h('div', { 'class': 'tg-rc__stat' }, h('div', { 'class': 'tg-rc__ring' }, ring), h('div', null, countEl, missEl)),
        list.length ? ul : M.empty(t('pr_rc_none'), 'users'),
        h('div', { 'class': 'tg-rc__act' },
          M.btn(t('pr_rc_print'), 'print', function () { root.print(); }),
          M.btn(t('pr_rc_reset'), 'refresh', function () { checked = {}; Array.prototype.forEach.call(ul.querySelectorAll('.tg-rc__p'), function (x) { x.classList.remove('is-safe'); x.setAttribute('aria-pressed', 'false'); }); upd(); }),
          M.btn(t('close'), 'close', close, 'tg-btn--primary'))));
    doc.body.appendChild(back); doc.documentElement.classList.add('tg-rc-open'); doc.addEventListener('keydown', onKey); upd();
    var first = back.querySelector('button'); if (first) { first.focus(); }
  }

  views.team = { title: 'nav_team', chef: true, render: function (ctx) {
    var date = ctx.params.d && core.parseDay(ctx.params.d) !== null ? ctx.params.d : F.today();
    return api.teamOverview(date).then(function (ov) {
      var wrap = h('div', { 'class': 'tg-grid' });
      var ym = core.ymOf(ov.week.from);
      var label = t('week_label', { kw: ov.week.kw, year: ov.week.year }), sub = F.day(ov.week.from) + ' – ' + F.day(ov.week.to);
      ctx.setActions([M.btn(t('print'), 'print', function () { root.print(); }, 'tg-btn--sm'),
        h('a', { 'class': 'tg-btn tg-btn--sm', href: api.teamExportUrl(ym, 'detail'), download: '' }, ui.icon('download', 16), t('csv_team')),
        h('a', { 'class': 'tg-btn tg-btn--sm', href: api.teamExportUrl(ym, 'payroll'), download: '' }, ui.icon('download', 16), t('csv_payroll')),
        h('a', { 'class': 'tg-btn tg-btn--sm', href: api.teamExportUrl(ym, 'datev'), download: '', title: t('csv_datev_h') }, ui.icon('euro', 16), t('csv_datev'))]);
      ctx.setPrint(h('div', { 'class': 'tg-printhead__in' }, h('b', null, t('nav_team') + ' · ' + label), h('span', null, ' · ' + sub)));
      wrap.appendChild(M.periodNav(label, function () { ctx.go('team', { d: core.addDays(ov.week.from, -7) }); }, function () { ctx.go('team', { d: core.addDays(ov.week.from, 7) }); }, function () { ctx.go('team'); }, sub));
      var people = ov.people || [], bad = (ov.violations || []).filter(function (v) { return v.level === 'verstoss'; }).length;
      var pend = ov.pending || { absences: 0, corrections: 0 };
      wrap.appendChild(h('div', { 'class': 'tg-kpis' }, M.kpi(t('present_now'), String((ov.presentNow || []).length), t('of_n', { n: people.length })),
        M.kpi(t('violations'), String(bad), t('hints_n', { n: (ov.violations || []).length - bad }), bad ? 'bad' : ''),
        M.kpi(t('nav_absences'), String(pend.absences), t('pending_open'), pend.absences ? 'warn' : ''), M.kpi(t('nav_corrections'), String(pend.corrections), t('pending_open'), pend.corrections ? 'warn' : '')));

      // Anwesenheit jetzt
      var pres = h('ul', { 'class': 'tg-people' });
      people.forEach(function (p) {
        pres.appendChild(h('li', null, h('button', { type: 'button', 'class': 'tg-person tg-person--' + p.state, onclick: function () { personDialog(p, ov.week, ctx); } },
          h('span', { 'class': 'tg-avatar' }, core.initials(p.name)), h('span', { 'class': 'tg-person__n' }, p.name),
          h('span', { 'class': 'tg-person__s' }, p.state === 'working' ? t('present_since', { time: F.clock(p.since) }) : t('state_' + p.state)),
          h('span', { 'class': 'tg-person__v' }, t('vac_left_short', { n: p.vacationLeft != null ? p.vacationLeft : '–' }) + (p.remoteOk ? ' · ' + t('remote_short') : '')))));
      });
      wrap.appendChild(liveBoardCard(ctx, people, function (p) { personDialog(p, ov.week, ctx); }, people.length ? pres : M.empty(t('team_none'), 'users')));

      // Heatmap
      var vmap = {};
      (ov.violations || []).forEach(function (v) { var k = v.uid + '|' + v.day; if (v.level === 'verstoss' || !vmap[k]) { vmap[k] = v.level === 'verstoss' ? 'bad' : (vmap[k] || 'hint'); } });
      var hrows = people.map(function (p) { return { name: p.name, days: (p.days || []).map(function (d) { return d.netMin; }), flags: (p.days || []).map(function (d) { return vmap[p.uid + '|' + d.day] || ''; }) }; });
      if (people.length) {
        wrap.appendChild(M.card(t('team_heat'), [h('div', { 'class': 'tg-chartbox tg-chartbox--scroll' }, TG.charts.heatmap(hrows, F.dayNames(), { dayTarget: 480 })),
          h('ul', { 'class': 'tg-legend' }, [1, 2, 3, 4, 5].map(function (l) { return h('li', null, h('i', { 'class': 'tg-swatch tg-heat--' + l }), t('heat_' + l)); }).concat([h('li', null, h('i', { 'class': 'tg-swatch tg-swatch--bad' }), t('legend_bad'))]))]));
        wrap.appendChild(M.card(t('team_net'), h('div', { 'class': 'tg-chartbox' }, TG.charts.hBars(people.map(function (p) { return { name: p.name, value: p.netMin, flag: p.violations && p.violations.verstoss ? 'bad' : p.netMin > 2880 ? 'hint' : '' }; }), { W: 560, target: 2400, limit: 2880, targetLabel: '40 h', limitLabel: '48 h' }))));
      }
      wrap.appendChild(M.card(t('violations_week'), M.violationList(ov.violations, true)));
      wrap.appendChild(teamMonthCard(ctx));
      var top = ov.topOvertime || [];
      wrap.appendChild(M.card(t('top_overtime'), top.length ? h('ol', { 'class': 'tg-rank' }, top.map(function (o) { return h('li', null, h('span', null, o.name), h('b', { 'class': o.balanceMin < 0 ? 'tg-neg' : 'tg-pos' }, F.sgn(o.balanceMin))); })) : M.empty(t('none'), 'info')));
      return wrap;
    });
  } };
})(typeof self !== 'undefined' ? self : this);
