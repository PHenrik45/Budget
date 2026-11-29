(() => {
  'use strict';
  const $ = (s, el = document) => el.querySelector(s);
  const $$ = (s, el = document) => [...el.querySelectorAll(s)];
  const PALETTE = ['#2f5bea', '#e0703a', '#1f8a5b', '#b0479a', '#c98a12', '#3a9fbf', '#7a5bd6', '#d14343', '#5d8a2a', '#8a6d4f', '#4f6d8a', '#a83f6b'];

  const fmt = new Intl.NumberFormat('da-DK', { minimumFractionDigits: 0, maximumFractionDigits: 0 });
  const fmt2 = new Intl.NumberFormat('da-DK', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const kr = ore => fmt.format(Math.round(ore / 100)) + ' kr.';
  const n0 = ore => fmt.format(Math.round(ore / 100));
  const kr2 = ore => fmt2.format(ore / 100);
  const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const pad = n => String(n).padStart(2, '0');
  const ym = d => `${d.getFullYear()}-${pad(d.getMonth() + 1)}`;
  const today = () => { const d = new Date(); return `${ym(d)}-${pad(d.getDate())}`; };
  const monthName = m => new Date(+m.slice(0, 4), +m.slice(5) - 1, 1).toLocaleDateString('da-DK', { month: 'long', year: 'numeric' });
  const shortMonth = m => new Date(+m.slice(0, 4), +m.slice(5) - 1, 1).toLocaleDateString('da-DK', { month: 'short' }).replace('.', '');

  let month = sessionGet('month') || ym(new Date());
  let tab = sessionGet('tab') || 'overview';
  let state = null;

  function sessionGet(k) { try { return sessionStorage.getItem('budget.' + k); } catch { return null; } }
  function sessionSet(k, v) { try { sessionStorage.setItem('budget.' + k, v); } catch { /* ignore */ } }

  function toast(msg, err = false) {
    const t = $('#toast');
    t.textContent = msg;
    t.className = 'show' + (err ? ' err' : '');
    clearTimeout(toast.t);
    toast.t = setTimeout(() => (t.className = err ? 'err' : ''), 2600);
  }

  async function api(action, body, params = {}) {
    const qs = new URLSearchParams({ action, ...params });
    const opts = body ? { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.CSRF }, body: JSON.stringify(body) } : {};
    const res = await fetch('api.php?' + qs, { credentials: 'same-origin', ...opts });
    if (res.status === 401) { location.reload(); throw new Error('Ikke logget ind'); }
    const data = await res.json().catch(() => ({ error: 'Uventet svar fra serveren' }));
    if (!res.ok || data.error) { toast(data.error || 'Der opstod en fejl', true); throw new Error(data.error); }
    return data;
  }

  // ---------- navigation ----------
  function setTab(t) {
    tab = t; sessionSet('tab', t);
    $$('.tabs button').forEach(b => b.classList.toggle('active', b.dataset.tab === t));
    $$('[data-panel]').forEach(p => (p.hidden = p.dataset.panel !== t));
    $('#monthbar').style.display = t === 'categories' ? 'none' : '';
    render();
  }
  function shiftMonth(delta) {
    const step = tab === 'year' ? 12 : 1;
    const d = new Date(+month.slice(0, 4), +month.slice(5) - 1 + delta * step, 1);
    month = ym(d); sessionSet('month', month);
    load();
  }

  async function load() {
    state = await api('state', null, { month });
    render();
  }

  function render() {
    if (!state) return;
    $('#monthLabel').textContent = tab === 'year' ? month.slice(0, 4) : monthName(month);
    fillCategorySelect();
    if (tab === 'overview') renderOverview();
    if (tab === 'transactions') renderTransactions();
    if (tab === 'year') renderYear();
    if (tab === 'categories') renderCategories();
  }

  const active = () => state.categories.filter(c => !c.archived || c.actual !== 0);
  const ofType = t => active().filter(c => c.type === t);
  const sum = (arr, k) => arr.reduce((a, c) => a + c[k], 0);

  // ---------- overview ----------
  function renderOverview() {
    const inc = ofType('income'), exp = ofType('expense');
    const bi = sum(inc, 'budget'), ai = sum(inc, 'actual'), be = sum(exp, 'budget'), ae = sum(exp, 'actual');
    const remaining = be - ae;
    const isCurrent = month === ym(new Date());
    let pace = '';
    if (isCurrent && be > 0) {
      const d = new Date(), days = new Date(d.getFullYear(), d.getMonth() + 1, 0).getDate();
      const left = days - d.getDate() + 1;
      pace = remaining > 0 ? `${kr(remaining / left)} pr. dag resten af måneden` : 'Budgettet er brugt';
    }
    $('#kpis').innerHTML = [
      kpi('Indtægter', kr(ai), `af ${kr(bi)} budgetteret`),
      kpi('Udgifter', kr(ae), `af ${kr(be)} budgetteret`),
      kpi('Tilbage af udgiftsbudget', `<span class="${remaining < 0 ? 'neg' : ''}">${kr(remaining)}</span>`, pace || (be ? `${Math.round((ae / be) * 100)} % brugt` : '')),
      kpi('Resultat (faktisk)', `<span class="${ai - ae < 0 ? 'neg' : 'pos'}">${kr(ai - ae)}</span>`, `Budgetteret: ${kr(bi - be)}`),
    ].join('');
    $('#expenseTable').innerHTML = catTable(exp, 'expense');
    $('#incomeTable').innerHTML = catTable(inc, 'income');
    renderDonut(exp);
  }
  const kpi = (l, v, s) => `<div class="kpi"><div class="label">${l}</div><div class="value">${v}</div><div class="sub">${s}</div></div>`;

  function catTable(cats, type) {
    if (!cats.length) return '<tr><td class="muted">Ingen kategorier</td></tr>';
    const rows = cats.map(c => {
      const pct = c.budget > 0 ? (c.actual / c.budget) * 100 : (c.actual > 0 ? 100 : 0);
      const diff = type === 'expense' ? c.budget - c.actual : c.actual - c.budget;
      const cls = type === 'expense' ? (pct > 100 ? 'over' : pct > 85 ? 'warn' : '') : '';
      return `<tr>
        <td><div class="catname">${esc(c.name)}</div><div class="bar ${cls}"><span style="width:${Math.min(100, Math.max(0, pct))}%"></span></div></td>
        <td class="num"><span class="budget-edit ${c.overridden ? 'overridden' : ''}" data-cat="${c.id}" title="${c.overridden ? 'Ændret for denne måned (standard: ' + kr(c.default_amount) + ')' : 'Standardbudget – klik for at ændre for denne måned'}">${n0(c.budget)}</span></td>
        <td class="num">${n0(c.actual)}</td>
        <td class="num ${diff < 0 ? 'neg' : ''}">${n0(diff)}</td>
      </tr>`;
    }).join('');
    const b = sum(cats, 'budget'), a = sum(cats, 'actual'), d = type === 'expense' ? b - a : a - b;
    return `<thead><tr><th>Kategori</th><th class="num">Budget</th><th class="num">Faktisk</th><th class="num">${type === 'expense' ? 'Tilbage' : 'Afvigelse'}</th></tr></thead>
      <tbody>${rows}</tbody>
      <tfoot><tr><td>I alt</td><td class="num">${n0(b)}</td><td class="num">${n0(a)}</td><td class="num ${d < 0 ? 'neg' : ''}">${n0(d)}</td></tr></tfoot>`;
  }

  function editBudget(span) {
    const cat = state.categories.find(c => c.id === +span.dataset.cat);
    const input = document.createElement('input');
    input.className = 'inline';
    input.value = kr2(cat.budget);
    input.inputMode = 'decimal';
    input.title = 'Tom = brug standardbudget. Enter for at gemme, Esc for at annullere';
    span.replaceWith(input);
    input.focus(); input.select();
    let done = false;
    const finish = async save => {
      if (done) return; done = true;
      if (save) {
        const raw = input.value.trim();
        try { await api('budget_set', { category_id: cat.id, month, amount: raw === '' ? null : raw }); toast(raw === '' ? 'Standardbudget gendannet' : 'Budget opdateret'); } catch { /* toast shown */ }
      }
      load();
    };
    input.addEventListener('keydown', e => { if (e.key === 'Enter') finish(true); if (e.key === 'Escape') finish(false); });
    input.addEventListener('blur', () => finish(true));
  }

  function renderDonut(exp) {
    const items = exp.filter(c => c.actual > 0).sort((a, b) => b.actual - a.actual);
    const total = sum(items, 'actual');
    if (!total) { $('#donut').innerHTML = '<p class="muted small">Ingen udgifter registreret endnu.</p>'; return; }
    const R = 60, r = 38, cx = 70, cy = 70;
    let a0 = -Math.PI / 2, paths = '';
    const colorOf = c => PALETTE[state.categories.filter(x => x.type === 'expense').findIndex(x => x.id === c.id) % PALETTE.length];
    items.forEach(c => {
      const frac = c.actual / total, a1 = a0 + frac * Math.PI * 2;
      if (frac >= 0.9999) {
        paths += `<circle cx="${cx}" cy="${cy}" r="${(R + r) / 2}" fill="none" stroke="${colorOf(c)}" stroke-width="${R - r}"><title>${esc(c.name)}</title></circle>`;
      } else {
        const large = a1 - a0 > Math.PI ? 1 : 0;
        const p = (rad, a) => `${cx + rad * Math.cos(a)} ${cy + rad * Math.sin(a)}`;
        paths += `<path d="M${p(R, a0)} A${R} ${R} 0 ${large} 1 ${p(R, a1)} L${p(r, a1)} A${r} ${r} 0 ${large} 0 ${p(r, a0)} Z" fill="${colorOf(c)}" stroke="var(--surface)" stroke-width="1.5"><title>${esc(c.name)}: ${kr(c.actual)}</title></path>`;
      }
      a0 = a1;
    });
    $('#donut').innerHTML = `<svg width="140" height="140" viewBox="0 0 140 140" role="img" aria-label="Fordeling af udgifter">${paths}
        <text x="70" y="67" text-anchor="middle" font-size="10" fill="var(--muted)">I alt</text>
        <text x="70" y="82" text-anchor="middle" font-size="13" font-weight="700" fill="var(--text)">${esc(fmt.format(Math.round(total / 100)))}</text></svg>
      <ul class="legend">${items.map(c => `<li><i style="background:${colorOf(c)}"></i>${esc(c.name)}<span class="num">${Math.round((c.actual / total) * 100)} %</span></li>`).join('')}</ul>`;
  }

  // ---------- transactions ----------
  function fillCategorySelect() {
    const sel = $('#txForm [name=category_id]');
    const cur = sel.value;
    const opts = t => state.categories.filter(c => c.type === t && !c.archived).map(c => `<option value="${c.id}">${esc(c.name)}</option>`).join('');
    sel.innerHTML = `<option value="">Vælg…</option><optgroup label="Udgifter">${opts('expense')}</optgroup><optgroup label="Indtægter">${opts('income')}</optgroup>`;
    sel.value = cur;
  }

  function renderTransactions() {
    const form = $('#txForm');
    if (!form.date.value || !form.date.value.startsWith(month)) {
      form.date.value = month === ym(new Date()) ? today() : month + '-01';
    }
    const q = $('#txSearch').value.trim().toLowerCase();
    const catById = Object.fromEntries(state.categories.map(c => [c.id, c]));
    const list = state.transactions.filter(t => !q || (t.note + ' ' + (catById[t.category_id]?.name || '')).toLowerCase().includes(q));
    if (!list.length) { $('#txTable').innerHTML = `<tr><td class="muted">${q ? 'Ingen posteringer matcher søgningen.' : 'Ingen posteringer i denne måned endnu.'}</td></tr>`; return; }
    $('#txTable').innerHTML = `<thead><tr><th>Dato</th><th>Kategori</th><th class="hide-sm">Note</th><th class="num">Beløb</th><th></th></tr></thead><tbody>` +
      list.map(t => {
        const c = catById[t.category_id];
        const sign = c?.type === 'income' ? 'pos' : '';
        return `<tr>
          <td class="num" style="text-align:left">${t.date.slice(8)}.${t.date.slice(5, 7)}</td>
          <td>${esc(c?.name || '?')} ${c?.type === 'income' ? '<span class="tag">Indtægt</span>' : ''}</td>
          <td class="hide-sm muted">${esc(t.note)}</td>
          <td class="num ${sign}">${kr2(t.amount)}</td>
          <td class="num"><button class="btn ghost sm" data-edit="${t.id}">Ret</button> <button class="btn ghost sm danger" data-del="${t.id}" aria-label="Slet">✕</button></td>
        </tr>`;
      }).join('') + '</tbody>';
  }

  function resetTxForm() {
    const f = $('#txForm');
    f.reset(); f.id.value = '';
    $('#txFormTitle').textContent = 'Ny postering';
    $('#txCancel').hidden = true;
    f.date.value = month === ym(new Date()) ? today() : month + '-01';
  }

  // ---------- year ----------
  async function renderYear() {
    const year = month.slice(0, 4);
    $('#yearTitle').textContent = `Året ${year}: budget mod faktisk`;
    $('#exportLink').href = `api.php?action=export&year=${year}`;
    const data = await api('year', null, { year });
    const ms = data.months;
    const max = Math.max(1, ...ms.flatMap(m => [m.budget_expense, m.actual_expense, m.budget_income, m.actual_income]));
    const W = 760, H = 220, P = { l: 8, r: 8, t: 10, b: 24 }, gw = (W - P.l - P.r) / 12, bw = gw * 0.3;
    const y = v => P.t + (H - P.t - P.b) * (1 - v / max);
    let bars = '';
    ms.forEach((m, i) => {
      const x = P.l + i * gw + gw * 0.18;
      bars += `<rect x="${x}" y="${y(m.actual_income)}" width="${bw}" height="${y(0) - y(m.actual_income)}" fill="var(--good)" rx="2"><title>${shortMonth(m.month)} indtægter: ${kr(m.actual_income)}</title></rect>`;
      bars += `<rect x="${x + bw + 2}" y="${y(m.actual_expense)}" width="${bw}" height="${y(0) - y(m.actual_expense)}" fill="${m.actual_expense > m.budget_expense ? 'var(--bad)' : 'var(--primary)'}" rx="2"><title>${shortMonth(m.month)} udgifter: ${kr(m.actual_expense)} (budget ${kr(m.budget_expense)})</title></rect>`;
      bars += `<line x1="${x + bw + 2 - 3}" x2="${x + 2 * bw + 5}" y1="${y(m.budget_expense)}" y2="${y(m.budget_expense)}" stroke="var(--text)" stroke-width="2"/>`;
      bars += `<text x="${P.l + i * gw + gw / 2}" y="${H - 6}" text-anchor="middle" font-size="11" fill="var(--muted)">${shortMonth(m.month)}</text>`;
    });
    $('#yearChart').innerHTML = `<div class="chart-legend"><span><i style="background:var(--good)"></i>Indtægter</span><span><i style="background:var(--primary)"></i>Udgifter</span><span><i style="background:var(--bad)"></i>Udgifter over budget</span><span><i style="background:var(--text);height:2px"></i>Udgiftsbudget</span></div>
      <svg viewBox="0 0 ${W} ${H}" role="img" aria-label="Indtægter og udgifter pr. måned"><line x1="${P.l}" x2="${W - P.r}" y1="${y(0)}" y2="${y(0)}" stroke="var(--border)"/>${bars}</svg>`;
    const t = k => ms.reduce((a, m) => a + m[k], 0);
    let acc = 0;
    $('#yearTable').innerHTML = `<thead><tr><th>Måned</th><th class="num">Indtægter</th><th class="num hide-sm">Budget</th><th class="num">Udgifter</th><th class="num hide-sm">Budget</th><th class="num">Resultat</th><th class="num">Akkumuleret</th></tr></thead><tbody>` +
      ms.map(m => {
        const res = m.actual_income - m.actual_expense; acc += res;
        return `<tr><td style="text-transform:capitalize">${monthName(m.month)}</td><td class="num">${n0(m.actual_income)}</td><td class="num hide-sm muted">${n0(m.budget_income)}</td>
          <td class="num ${m.actual_expense > m.budget_expense ? 'neg' : ''}">${n0(m.actual_expense)}</td><td class="num hide-sm muted">${n0(m.budget_expense)}</td>
          <td class="num ${res < 0 ? 'neg' : ''}">${n0(res)}</td><td class="num ${acc < 0 ? 'neg' : ''}">${n0(acc)}</td></tr>`;
      }).join('') +
      `</tbody><tfoot><tr><td>I alt</td><td class="num">${n0(t('actual_income'))}</td><td class="num hide-sm">${n0(t('budget_income'))}</td><td class="num">${n0(t('actual_expense'))}</td><td class="num hide-sm">${n0(t('budget_expense'))}</td><td class="num">${n0(t('actual_income') - t('actual_expense'))}</td><td></td></tr></tfoot>`;
  }

  // ---------- categories ----------
  function renderCategories() {
    const rows = state.categories.map(c => `<tr data-id="${c.id}">
      <td><input name="name" value="${esc(c.name)}" maxlength="60"></td>
      <td><select name="type"><option value="expense"${c.type === 'expense' ? ' selected' : ''}>Udgift</option><option value="income"${c.type === 'income' ? ' selected' : ''}>Indtægt</option></select></td>
      <td><input name="default_amount" class="inline" value="${kr2(c.default_amount)}" inputmode="decimal"></td>
      <td><label style="flex-direction:row;align-items:center;gap:.3rem"><input type="checkbox" name="archived" style="width:auto"${c.archived ? ' checked' : ''}>Arkiveret</label></td>
      <td class="num"><button class="btn sm" data-catsave>Gem</button> <button class="btn ghost sm danger" data-catdel aria-label="Slet">✕</button></td>
    </tr>`).join('');
    $('#catTable').innerHTML = `<thead><tr><th>Navn</th><th>Type</th><th>Standardbudget</th><th></th><th></th></tr></thead><tbody>${rows}</tbody>`;
  }

  // ---------- events ----------
  $$('.tabs button').forEach(b => b.addEventListener('click', () => setTab(b.dataset.tab)));
  $('#prevMonth').addEventListener('click', () => shiftMonth(-1));
  $('#nextMonth').addEventListener('click', () => shiftMonth(1));
  $('#thisMonth').addEventListener('click', () => { month = ym(new Date()); sessionSet('month', month); load(); });

  document.addEventListener('click', e => {
    const span = e.target.closest('.budget-edit');
    if (span) editBudget(span);
  });

  $('#txForm').addEventListener('submit', async e => {
    e.preventDefault();
    const f = e.target;
    const body = { id: f.id.value || null, date: f.date.value, category_id: +f.category_id.value, amount: f.amount.value, note: f.note.value };
    try {
      await api('tx_save', body);
      toast(body.id ? 'Postering opdateret' : 'Postering gemt');
      const keepDate = f.date.value, keepCat = f.category_id.value;
      resetTxForm();
      if (!body.id) { f.date.value = keepDate; f.category_id.value = keepCat; }
      if (!keepDate.startsWith(month)) { month = keepDate.slice(0, 7); sessionSet('month', month); }
      await load();
      f.amount.focus();
    } catch { /* toast shown */ }
  });
  $('#txCancel').addEventListener('click', resetTxForm);
  $('#txSearch').addEventListener('input', renderTransactions);
  $('#txTable').addEventListener('click', async e => {
    const ed = e.target.closest('[data-edit]'), del = e.target.closest('[data-del]');
    if (ed) {
      const t = state.transactions.find(x => x.id === +ed.dataset.edit), f = $('#txForm');
      f.id.value = t.id; f.date.value = t.date; f.category_id.value = t.category_id; f.amount.value = kr2(t.amount); f.note.value = t.note;
      $('#txFormTitle').textContent = 'Ret postering';
      $('#txCancel').hidden = false;
      f.scrollIntoView({ behavior: 'smooth', block: 'center' });
      f.amount.focus();
    }
    if (del && confirm('Slet denne postering?')) {
      try { await api('tx_delete', { id: +del.dataset.del }); toast('Postering slettet'); load(); } catch { /* */ }
    }
  });

  $('#catTable').addEventListener('click', async e => {
    const tr = e.target.closest('tr[data-id]');
    if (!tr) return;
    const id = +tr.dataset.id;
    if (e.target.closest('[data-catsave]')) {
      const q = n => tr.querySelector(`[name=${n}]`);
      try {
        await api('cat_save', { id, name: q('name').value, type: q('type').value, default_amount: q('default_amount').value, archived: q('archived').checked });
        toast('Kategori gemt'); load();
      } catch { /* */ }
    }
    if (e.target.closest('[data-catdel]') && confirm('Slet kategorien?')) {
      try { await api('cat_delete', { id }); toast('Kategori slettet'); load(); } catch { /* */ }
    }
  });
  $('#catForm').addEventListener('submit', async e => {
    e.preventDefault();
    const f = e.target;
    try {
      await api('cat_save', { name: f.name.value, type: f.type.value, default_amount: f.default_amount.value || 0 });
      toast('Kategori tilføjet'); f.reset(); load();
    } catch { /* */ }
  });
  $('#pwForm').addEventListener('submit', async e => {
    e.preventDefault();
    const f = e.target;
    try { await api('password', { old: f.old.value, new: f.new.value }); toast('Adgangskode ændret'); f.reset(); } catch { /* */ }
  });

  setTab(tab);
  load();
})();
