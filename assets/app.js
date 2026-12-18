(() => {
  'use strict';
  const $ = (s, el = document) => el.querySelector(s);
  const main = $('#main');
  let data = JSON.parse($('#data').textContent);
  const csrf = () => main.dataset.csrf;
  const fmt = n => new Intl.NumberFormat('da-DK').format(n);

  // Lange beskeder (long = true) bliver stående længere, så de kan nå at blive læst
  function toast(msg, err = false, long = false) {
    const t = $('#toast');
    t.textContent = msg;
    t.className = 'show' + (err ? ' err' : '');
    clearTimeout(toast.t);
    toast.t = setTimeout(() => (t.className = ''), err || long ? 5000 : 1800);
  }

  // Det fælles adgangssystem sender en ikke-tilmeldt enhed videre til tilmeldingen (eller viser en 403-side).
  // Ved fetch ses det som et omdirigeret svar eller et svar, der ikke er JSON.
  const TILMELD = '/Web/admin/tilmeld.php';
  function adgangTjek(res) {
    const json = (res.headers.get('Content-Type') || '').includes('application/json');
    // Siden genindlæses, så adgangssystemet selv sender videre til tilmeldingen med siden (ikke api.php) som returadresse
    if (res.redirected && !json) { location.reload(); return false; }
    if (!json && res.status === 403) { location.reload(); return false; }   // ingen adgang: vis adgangssystemets side
    return true;
  }

  async function api(action, body) {
    const res = await fetch('api.php?action=' + encodeURIComponent(action), {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf() },
      body: JSON.stringify(body),
    });
    if (!adgangTjek(res)) throw new Error('Du skal tilmelde enheden igen');
    if (!(res.headers.get('Content-Type') || '').includes('application/json')) {
      if (res.status < 500) location.href = TILMELD;   // fx adgangssystemets side i stedet for JSON
      throw new Error('Uventet svar fra serveren');
    }
    const out = await res.json().catch(() => ({ error: 'Uventet svar fra serveren' }));
    if (!res.ok || out.error) throw new Error(out.error || 'Der opstod en fejl');
    return out;
  }

  // Henter siden igen og udskifter indholdet, så scroll-positionen bevares
  async function refresh() {
    const scrollers = [...main.querySelectorAll('.scroll')].map(s => s.scrollLeft);
    // Søgefelter og filtre (data-persist) beholder deres værdi, når indholdet hentes igen
    const kept = Object.fromEntries([...main.querySelectorAll('[data-persist]')].map(e => [e.dataset.persist, e.type === 'checkbox' ? e.checked : e.value]));
    const res = await fetch(location.href, { credentials: 'same-origin', cache: 'no-store' });
    if (res.redirected && !new URL(res.url).pathname.endsWith(location.pathname)) { location.href = res.url; return; }
    if (!res.ok) { location.reload(); return; }
    const html = await res.text();
    const doc = new DOMParser().parseFromString(html, 'text/html');
    const fresh = doc.getElementById('main');
    if (!fresh) { location.reload(); return; }
    main.innerHTML = fresh.innerHTML;
    main.dataset.csrf = fresh.dataset.csrf;
    data = JSON.parse($('#data').textContent);
    main.querySelectorAll('.scroll').forEach((s, i) => (s.scrollLeft = scrollers[i] || 0));
    main.querySelectorAll('[data-persist]').forEach(e => {
      if (!(e.dataset.persist in kept)) return;
      if (e.type === 'checkbox') e.checked = kept[e.dataset.persist]; else e.value = kept[e.dataset.persist];
    });
    applyPrepFilter();
  }

  async function run(action, body, okMsg) {
    try {
      await api(action, body);
      await refresh();
      if (okMsg) toast(okMsg);
      return true;
    } catch (e) {
      toast(e.message, true);
      return false;
    }
  }

  // Viser en <dialog> og venter på Gem/Annullér. onSubmit returnerer true for at lukke.
  function openDialog(dlg, onSubmit) {
    const form = dlg.querySelector('form');
    const err = dlg.querySelector('.err');
    err.hidden = true;
    form.onsubmit = async ev => {
      if (ev.submitter && ev.submitter.value === 'cancel') return;
      ev.preventDefault();
      const btn = form.querySelector('.btn.primary');
      btn.disabled = true;
      try {
        // onSubmit kan returnere false for at holde dialogen åben (fx hvis sletning fortrydes)
        if (await onSubmit(form, ev.submitter ? ev.submitter.value : 'ok') !== false) dlg.close();
      } catch (e) {
        err.textContent = e.message;
        err.hidden = false;
      } finally {
        btn.disabled = false;
      }
    };
    dlg.showModal();
    const first = form.querySelector('input:not([type=checkbox])');
    if (first) { first.focus(); first.select(); }
  }

  // okMsg kan være en tekst eller en funktion af serverens svar
  async function save(action, body, okMsg = 'Gemt') {
    const res = await api(action, body);
    await refresh();
    const msg = typeof okMsg === 'function' ? okMsg(res) : okMsg;
    toast(msg, false, msg.length > 40);
  }

  // ---------------------------------------------------------------- enkelt beløb
  // opts.bankSaldo: vis knappen "Hent fra banken" (budgetkontoens saldo i hele kroner)
  // opts.tillaeg: vis feltet "Eller læg til", der lægger et beløb (fx "250" eller "250+120-30") til det, der står
  function editAmount(title, value, onSave, opts = {}) {
    const dlg = $('#dlgAmount');
    dlg.querySelector('[data-title]').textContent = title;
    const input = dlg.querySelector('[name=beloeb]');
    input.value = value ?? 0;
    const tBox = dlg.querySelector('.tillaeg');
    const tInput = dlg.querySelector('[name=tillaeg]');
    const tInfo = dlg.querySelector('[data-tillaeg-info]');
    const grund = value ?? 0;
    tBox.hidden = !opts.tillaeg;
    tInput.value = '';
    tInfo.textContent = '';
    tInput.oninput = () => {
      const n = parseSum(tInput.value);
      if (tInput.value.trim() === '') { input.value = grund; tInfo.textContent = ''; return; }
      if (n === null) { tInfo.textContent = 'Kan ikke læses som et beløb'; return; }
      input.value = grund + n;
      tInfo.textContent = `${fmtKr(grund)} ${n < 0 ? '−' : '+'} ${fmtKr(Math.abs(n))} = ${fmtKr(grund + n)}`;
    };
    // Rettes beløbet direkte, gælder tillægget ikke længere
    input.oninput = () => { if (tInput.value) { tInput.value = ''; tInfo.textContent = ''; } };
    const box = dlg.querySelector('.bank-hent');
    const info = dlg.querySelector('[data-hent-info]');
    box.hidden = !opts.bankSaldo;
    info.textContent = '';
    dlg.querySelector('[data-hent-saldo]').onclick = async () => {
      info.textContent = 'Henter…';
      try {
        const r = await api('bank_saldo', {});
        input.value = r.saldo;
        const t = r.hentet ? new Date(r.hentet).toLocaleString('da-DK', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }) : '';
        info.textContent = `${r.navn || 'Saldo'} fra budgetkontoen${t ? ', hentet ' + t : ''}. Tryk Gem for at bruge den.`;
      } catch (e) {
        info.textContent = e.message;
      }
    };
    openDialog(dlg, form => onSave(form.beloeb.value));
  }

  // "250", "1.250,50", "250+120-30" → tal (hele kroner), eller null hvis teksten ikke kan læses
  function parseSum(txt) {
    const s = txt.replace(/\s|kr\.?/gi, '').replace(/−/g, '-');
    if (!/^[-+]?[\d.,]+([-+][\d.,]+)*$/.test(s)) return null;
    let sum = 0;
    for (const m of s.matchAll(/([-+]?)([\d.,]+)/g)) {
      const v = parseFloat(m[2].replace(/\.(?=\d{3}(\D|$))/g, '').replace(',', '.'));
      if (isNaN(v)) return null;
      sum += m[1] === '-' ? -v : v;
    }
    return Math.round(sum);
  }
  const fmtKr = n => n.toLocaleString('da-DK');

  const cellValue = el => {
    const t = el.textContent.trim().replace(/\./g, '');
    return t === '' || t === '–' ? 0 : parseInt(t, 10);
  };

  // ---------------------------------------------------------------- budgetpost

  // Finder fx "hver 3. måned fra januar med 1.551" i 12 månedsbeløb.
  // Returnerer f = 0 (ingen frekvens), hvis beløbene ikke følger et fast mønster.
  function detectFrequency(def) {
    const nz = def.map((v, i) => [v, i]).filter(([v]) => v !== 0);
    if (!nz.length) return { f: 0, start: 0, v: 0 };
    const v = nz[0][0];
    if (nz.every(([x]) => x === v)) {
      for (const f of [1, 2, 3, 6, 12]) {
        const start = nz[0][1];
        if (nz.length === 12 / f && start < f && nz.every(([, i]) => (i - start) % f === 0)) return { f, start, v };
      }
    }
    return { f: 0, start: nz[0][1], v };
  }

  function openPost(id) {
    const dlg = $('#dlgPost');
    const form = dlg.querySelector('form');
    const isNew = !id;
    const d = isNew
      ? { id: 0, navn: '', header: false, aktiv: true, def: Array(12).fill(0) }
      : data.defs.find(x => x.id === id);
    if (!d) return;
    dlg.querySelector('[data-title]').textContent = isNew ? 'Opret ny post' : (d.header ? 'Ret overskrift' : 'Ret post');
    form.beskrivelse.value = d.navn;
    form.aktiv.checked = d.aktiv;
    dlg.querySelectorAll('.only-new').forEach(e => (e.hidden = !isNew));
    form.type.value = d.header ? 'header' : 'post';

    // Placering: "Øverst" eller efter en anden række. En overskrift flyttes med sine poster,
    // så den og dens poster kan ikke vælges som placering.
    const defs = data.defs;
    const pos = defs.findIndex(x => x.id === d.id);
    let blockEnd = pos + 1;
    if (!isNew && d.header) while (blockEnd < defs.length && !defs[blockEnd].header) blockEnd++;
    const blockIds = isNew ? [] : defs.slice(pos, blockEnd).map(x => x.id);
    form.efter.innerHTML = '<option value="top">Øverst</option>' + defs.filter(x => !blockIds.includes(x.id))
      .map(x => `<option value="${x.id}">Efter ${x.header ? '▸ ' : '\u2003'}${esc(x.navn)}</option>`).join('');
    const defaultEfter = isNew
      ? (defs.length ? String(defs[defs.length - 1].id) : 'top')
      : (pos > 0 ? String(defs[pos - 1].id) : 'top');
    form.efter.value = defaultEfter;
    const typeSkift = dlg.querySelector('.type-skift');
    const setType = () => {
      dlg.querySelectorAll('.only-post').forEach(e => (e.hidden = form.type.value === 'header'));
      // Advarsel når en eksisterende række skifter type
      const til = form.type.value === 'header';
      typeSkift.hidden = isNew || til === d.header;
      typeSkift.textContent = til
        ? 'Rækken bliver en overskrift. Dens beløb fjernes fra budgettet fra ' + data.months[0].label + ' og frem; tidligere måneder bevares. Posterne under den bliver en ny gruppe.'
        : 'Overskriften bliver en almindelig post. Angiv beløbene nedenfor. Posterne, der stod under den, kommer med i gruppen ovenover.';
    };
    form.type.onchange = setType;
    setType();

    const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'Maj', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dec'];
    const defBox = dlg.querySelector('[data-def]');
    defBox.innerHTML = MONTHS.map((m, i) =>
      `<label>${m}<input data-i="${i}" inputmode="decimal" value="${d.def[i]}" autocomplete="off"></label>`).join('');
    const inputs = [...defBox.querySelectorAll('input')];

    // Genkend frekvensen ud fra standardbeløbene
    const det = detectFrequency(d.def);
    form.frekvens.value = String(det.f);
    form.start.value = String(det.start);
    form.frekbeloeb.value = det.v;

    const parse = s => {
      s = String(s).trim().replace(/\s/g, '');
      if (s.includes(',')) s = s.replace(/\./g, '').replace(',', '.');
      else if (/^-?\d{1,3}(\.\d{3})+$/.test(s)) s = s.replace(/\./g, '');
      const n = Math.round(parseFloat(s));
      return Number.isFinite(n) ? n : 0;
    };
    // Med frekvens udfyldes månederne automatisk og kan ikke rettes enkeltvis
    const apply = () => {
      const f = +form.frekvens.value;
      dlg.querySelectorAll('.only-frek').forEach(e => (e.hidden = f === 0));
      inputs.forEach(inp => (inp.readOnly = f !== 0));
      if (f === 0) return;
      const start = +form.start.value, v = parse(form.frekbeloeb.value);
      inputs.forEach((inp, i) => (inp.value = ((i - start) % f + f) % f === 0 ? v : 0));
    };
    form.frekvens.onchange = () => {
      // Skift fra "Ingen": foreslå startmåned og beløb ud fra første måned med et beløb
      if (+form.frekvens.value !== 0 && parse(form.frekbeloeb.value) === 0) {
        const first = inputs.findIndex(i => parse(i.value) !== 0);
        if (first >= 0) { form.start.value = String(first); form.frekbeloeb.value = parse(inputs[first].value); }
      }
      apply();
    };
    form.start.onchange = apply;
    form.frekbeloeb.oninput = apply;
    apply();

    // Bankposteringer på budgetkontoen (kun for eksisterende poster, ikke overskrifter)
    const match = setupMatch(dlg, form, d, isNew, inputs);

    openDialog(dlg, async f => {
      const header = f.type.value === 'header';
      const body = {
        id: d.id, beskrivelse: f.beskrivelse.value, aktiv: f.aktiv.checked, header,
        def: inputs.map(i => i.value),
      };
      if (isNew || f.efter.value !== defaultEfter) body.efter = f.efter.value === 'top' ? 'top' : +f.efter.value;
      if (match.loaded() && !header) await api('match_gem', match.payload());
      await save('post_gem', body, isNew ? 'Posten er oprettet' : 'Posten er gemt');
    });
  }

  // ---------------------------------------------------------------- bankposteringer i postdialogen
  function setupMatch(dlg, form, d, isNew, defInputs) {
    const box = dlg.querySelector('[data-match]');
    const state = { data: null, valgt: new Set(), start: new Set(), regler: [] };
    box.hidden = true;
    form.matchsog.value = '';
    form.matchalle.checked = false;
    form.nyregel.value = '';
    const api_ = { loaded: () => !!state.data, payload: () => ({
      id: d.id,
      valgte: [...state.valgt],
      fravalgte: [...state.start].filter(id => !state.valgt.has(id)),
      regler: state.regler,
      variabel: form.variabel.checked,
    }) };
    if (isNew || d.header || !data.bank || !data.bank.match) return api_;

    const fmt2 = new Intl.NumberFormat('da-DK', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const kr0 = new Intl.NumberFormat('da-DK', { maximumFractionDigits: 0 });
    const lbl = k => ['Jan', 'Feb', 'Mar', 'Apr', 'Maj', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dec'][k % 12] + ' ' + String(Math.floor(k / 12)).slice(2);
    const lower = p => (p.tekst + ' ' + p.modpart).toLowerCase();
    const matcherRegel = p => state.regler.some(r => r.trim() && lower(p).includes(r.trim().toLowerCase()));

    // Forventede beløb pr. måned (fra standardbeløbene i dialogen) – bruges til forslag
    const forventet = () => new Set(defInputs.map(i => Math.round(+String(i.value).replace(/\./g, '').replace(',', '.') || 0)).filter(v => v !== 0));

    function renderRegler() {
      box.querySelector('[data-match-regler]').innerHTML = state.regler.length
        ? state.regler.map((r, i) => `<span class="chip">${esc(r)}<button type="button" data-regel-slet="${i}" aria-label="Fjern">×</button></span>`).join('')
        : '<span class="hint">(ingen)</span>';
    }

    function renderListe() {
      const q = form.matchsog.value.trim().toLowerCase();
      const alle = form.matchalle.checked;
      const fv = forventet();
      const liste = state.data.poster.filter(p => {
        if (state.valgt.has(p.id)) return true;
        if (p.anden && !alle) return false;
        if (p.def === 0 && !q) return false;                   // tidligere fravalgt: kun ved søgning
        if (q) return lower(p).includes(q) || String(Math.round(-p.beloeb)).includes(q);
        return matcherRegel(p) || fv.has(Math.round(-p.beloeb)); // forslag: regel eller forventet beløb
      }).slice(0, 200);
      box.querySelector('[data-match-liste]').innerHTML = liste.length ? `<table class="match-tabel"><tbody>${liste.map(p => `
        <tr class="${state.valgt.has(p.id) ? 'valgt' : ''}">
          <td><input type="checkbox" data-mp="${p.id}" ${state.valgt.has(p.id) ? 'checked' : ''} aria-label="Hører til posten"></td>
          <td>${esc(p.dato.split('-').reverse().join('.'))}</td>
          <td class="tekst">${esc(p.tekst)}${p.modpart && p.modpart !== p.tekst ? `<br><span class="hint">${esc(p.modpart)}</span>` : ''}${p.anden ? `<br><span class="hint">Hører til: ${esc(p.anden)}</span>` : ''}</td>
          <td class="num ${p.beloeb < 0 ? '' : 'pos'}">${fmt2.format(p.beloeb)}</td>
          <td class="hint">${lbl(p.k)}</td>
        </tr>`).join('')}</tbody></table>`
        : `<p class="hint">${q ? 'Ingen posteringer matcher søgningen.' : 'Ingen forslag. Søg efter teksten på betalingen for at finde den.'}</p>`;
    }

    function renderHist() {
      const m = state.data.maaneder;
      const k0 = data.k0;
      const row = (fra, navn) => `<tr><th>${navn}</th>${m.filter(x => x.k >= fra && x.k < fra + 12).map(x => `<td class="num" title="${lbl(x.k)}">${x.betalt === null ? '' : kr0.format(x.betalt)}</td>`).join('')}</tr>`;
      const hoved = `<tr><th></th>${m.filter(x => x.k >= k0 - 12 && x.k < k0).map(x => `<th class="num">${lbl(x.k).split(' ')[0]}</th>`).join('')}</tr>`;
      box.querySelector('[data-match-hist]').innerHTML = `<table class="match-hist-tabel"><thead>${hoved}</thead><tbody>${row(k0 - 12, 'Sidste år')}${row(k0, 'I år')}</tbody></table>`;
    }

    box.hidden = false;
    box.querySelector('[data-match-info]').textContent = 'Henter posteringer…';
    box.querySelector('[data-match-liste]').innerHTML = '';
    box.querySelector('[data-match-hist]').innerHTML = '';
    api('match_data', { id: d.id }).then(r => {
      if (!r.aktiv) { box.querySelector('[data-match-info]').textContent = r.grund; return; }
      state.data = r;
      r.poster.filter(p => p.def === d.id).forEach(p => { state.valgt.add(p.id); state.start.add(p.id); });
      state.regler = [...r.regler];
      form.variabel.checked = r.variabel;
      box.querySelector('[data-match-info]').textContent = r.poster.length
        ? `Konto ${r.konto} · gemte posteringer fra ${r.aeldste.split('-').reverse().join('.')}. Vælg de posteringer, der hører til posten. Faktisk betalt pr. måned (hele kroner):`
        : 'Der er endnu ingen gemte posteringer for budgetkontoen. Åbn Bank-siden og tryk Opdater.';
      renderHist(); renderRegler(); renderListe();
    }).catch(e => { box.querySelector('[data-match-info]').textContent = e.message; });

    box.oninput = ev => { if (ev.target.name === 'matchsog' || ev.target.name === 'matchalle') renderListe(); };
    // Enter i søge- og regelfeltet må ikke gemme hele dialogen
    box.onkeydown = ev => {
      if (ev.key !== 'Enter' || !['matchsog', 'nyregel'].includes(ev.target.name)) return;
      ev.preventDefault();
      if (ev.target.name === 'nyregel') box.querySelector('[data-regel-tilfoej]').click();
    };
    box.onchange = ev => {
      const id = ev.target.dataset && ev.target.dataset.mp;
      if (!id) return;
      const p = state.data.poster.find(x => x.id === +id);
      if (ev.target.checked) {
        state.valgt.add(p.id);
        // Foreslå en genkendelsesregel ud fra modparten eller teksten, hvis ingen regel dækker posteringen
        const forslag = (p.modpart || p.tekst).trim();
        if (forslag && !matcherRegel(p)) { state.regler.push(forslag); renderRegler(); }
      } else {
        state.valgt.delete(p.id);
      }
      ev.target.closest('tr').classList.toggle('valgt', ev.target.checked);
    };
    box.onclick = ev => {
      const slet = ev.target.closest('[data-regel-slet]');
      if (slet) { state.regler.splice(+slet.dataset.regelSlet, 1); renderRegler(); renderListe(); }
      if (ev.target.closest('[data-regel-tilfoej]')) {
        const v = form.nyregel.value.trim();
        if (v && !state.regler.includes(v)) { state.regler.push(v); renderRegler(); renderListe(); }
        form.nyregel.value = '';
      }
    };
    return api_;
  }

  // ---------------------------------------------------------------- konto
  function openKonto(id) {
    const dlg = $('#dlgKonto');
    const form = dlg.querySelector('form');
    const isNew = !id;
    const k = isNew ? { id: 0, navn: '', md: 0, aktiv: true, start: 0 } : data.konti.find(x => x.id === id);
    if (!k) return;
    dlg.querySelector('[data-title]').textContent = isNew ? 'Opret ny konto' : 'Ret konto';
    form.beskrivelse.value = k.navn;
    form.md.value = k.md;
    form.startsaldo.value = k.start;
    form.aktiv.checked = k.aktiv;
    form.opdater_fremtid.checked = true;
    dlg.querySelectorAll('.only-edit').forEach(e => (e.hidden = isNew));
    openDialog(dlg, async f => {
      const body = { id: k.id, beskrivelse: f.beskrivelse.value, md: f.md.value, aktiv: f.aktiv.checked, opdater_fremtid: f.opdater_fremtid.checked };
      if (isNew || String(f.startsaldo.value) !== String(k.start)) body.startsaldo = f.startsaldo.value;
      await save('konto_gem', body, isNew ? 'Kontoen er oprettet' : 'Kontoen er gemt');
    });
  }

  // ---------------------------------------------------------------- prep (varer)
  function prepData() {
    const el = $('#prepdata');
    return el ? JSON.parse(el.textContent) : { varer: [], kategorier: [] };
  }

  // Sortering: kolonne og retning huskes i adresselinjen (?sort=dato&retning=op)
  const SORT_COLS = ['vare', 'kat', 'antal', 'dato', 'status'];
  const STATUS_ORDER = { udloebet: 0, snart: 1, ok: 2, ingen: 3 };
  const urlNow = new URL(location.href);
  const prepSort = {
    col: SORT_COLS.includes(urlNow.searchParams.get('sort')) ? urlNow.searchParams.get('sort') : 'dato',
    dir: urlNow.searchParams.get('retning') === 'ned' ? -1 : 1,
  };
  const collator = new Intl.Collator('da', { sensitivity: 'base', numeric: true });

  function compareRows(a, b) {
    const A = a.dataset, B = b.dataset;
    const byDate = () => {
      // Varer uden udløbsdato står altid sidst
      if (!A.dato || !B.dato) return (!A.dato) - (!B.dato);
      return prepSort.dir * (A.dato < B.dato ? -1 : A.dato > B.dato ? 1 : 0);
    };
    let r = 0;
    switch (prepSort.col) {
      case 'vare': r = prepSort.dir * collator.compare(A.vare, B.vare); break;
      case 'kat': r = prepSort.dir * collator.compare(A.kat, B.kat); break;
      case 'antal': r = prepSort.dir * (+A.antal - +B.antal); break;
      case 'status': r = prepSort.dir * (STATUS_ORDER[A.status] - STATUS_ORDER[B.status]); break;
      case 'dato': return byDate() || collator.compare(A.vare, B.vare);
    }
    // Ved ens værdier: tidligste udløbsdato først, derefter varenavn
    return r || byDate() || collator.compare(A.vare, B.vare);
  }

  // Søgning, kategori, status og "vis inaktive" filtrerer rækkerne; sorteringen bestemmer rækkefølgen
  function applyPrepFilter() {
    const table = main.querySelector('table.prep');
    if (!table) return;
    const q = (main.querySelector('[data-persist="prep-sog"]').value || '').trim().toLowerCase();
    const kat = main.querySelector('[data-persist="prep-kat"]').value;
    const status = main.querySelector('[data-persist="prep-status"]').value;
    const alle = main.querySelector('[data-persist="prep-alle"]').checked;
    const body = table.tBodies[0];
    const rows = [...body.querySelectorAll('tr.prep-row')].sort(compareRows);
    const empty = body.querySelector('tr.prep-empty');
    let shown = 0;
    rows.forEach(tr => {
      const ok = (alle || tr.dataset.aktiv === '1') && (!kat || tr.dataset.kat === kat)
        && (!status || tr.dataset.status === status) && (!q || tr.dataset.sog.includes(q));
      tr.hidden = !ok;
      if (ok) shown++;
      body.insertBefore(tr, empty);
    });
    empty.hidden = shown > 0;
    table.querySelectorAll('th[data-sort-col]').forEach(th => {
      const on = th.dataset.sortCol === prepSort.col;
      th.setAttribute('aria-sort', on ? (prepSort.dir > 0 ? 'ascending' : 'descending') : 'none');
      th.querySelector('.sort').dataset.arrow = on ? (prepSort.dir > 0 ? '▲' : '▼') : '';
    });
  }

  document.addEventListener('click', ev => {
    const sortBtn = ev.target.closest('.sort[data-sort]');
    if (sortBtn) {
      const col = sortBtn.dataset.sort;
      prepSort.dir = prepSort.col === col ? -prepSort.dir : 1;
      prepSort.col = col;
      const u = new URL(location.href);
      u.searchParams.set('sort', col);
      u.searchParams.set('retning', prepSort.dir > 0 ? 'op' : 'ned');
      history.replaceState(null, '', u);
      applyPrepFilter();
    } else if (ev.target.closest('[data-prep-nulstil]')) {
      main.querySelectorAll('[data-persist^="prep-"]').forEach(e => { if (e.type === 'checkbox') e.checked = false; else e.value = ''; });
      applyPrepFilter();
    }
  });

  function openPrep(id) {
    const dlg = $('#dlgPrep');
    const form = dlg.querySelector('form');
    const { varer, kategorier } = prepData();
    const isNew = !id;
    const filterKat = main.querySelector('[data-persist="prep-kat"]')?.value || '';
    const v = isNew ? { id: 0, kategori: filterKat || kategorier[0] || '', vare: '', antal: 1, udloeb: '', aktiv: true } : varer.find(x => x.id === id);
    if (!v) return;
    dlg.querySelector('[data-title]').textContent = isNew ? 'Tilføj vare' : 'Ret vare';
    form.kategori.innerHTML = kategorier.map(k => `<option>${esc(k)}</option>`).join('') + '<option value="__ny">+ Ny kategori…</option>';
    form.kategori.value = kategorier.includes(v.kategori) ? v.kategori : '__ny';
    form.nykategori.value = kategorier.includes(v.kategori) ? '' : v.kategori;
    const nyBox = dlg.querySelector('.ny-kat');
    const setKat = () => { nyBox.hidden = form.kategori.value !== '__ny'; form.nykategori.required = !nyBox.hidden; };
    form.kategori.onchange = () => { setKat(); if (!nyBox.hidden) form.nykategori.focus(); };
    setKat();
    form.vare.value = v.vare;
    form.antal.value = v.antal;
    form.udloeb.value = v.udloeb || '';
    form.aktiv.checked = v.aktiv;
    dlg.querySelectorAll('.only-edit').forEach(e => (e.hidden = isNew));
    openDialog(dlg, async (f, knap) => {
      if (knap === 'slet') {
        if (!confirm(`Slet "${v.vare}"?`)) return false;
        await save('prep_slet', { id: v.id }, 'Varen er slettet');
        return;
      }
      const kategori = f.kategori.value === '__ny' ? f.nykategori.value.trim() : f.kategori.value;
      await save('prep_gem', { id: v.id, kategori, vare: f.vare.value, antal: f.antal.value, udloeb: f.udloeb.value, aktiv: f.aktiv.checked },
        isNew ? 'Varen er tilføjet' : 'Varen er gemt');
    });
    form.vare.focus();
    form.vare.select();
  }

  const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

  // ---------------------------------------------------------------- klik
  document.addEventListener('click', async ev => {
    const el = ev.target.closest('[data-post], [data-def], [data-konto], [data-saldo], [data-kp], [data-ny-post], [data-ny-konto], [data-prep], [data-ny-prep]');
    if (!el || !main.contains(el) && !el.closest('.toolbar')) return;

    if (el.dataset.post) {
      if (el.classList.contains('busy')) return;
      el.classList.add('busy');
      el.classList.toggle('afstemt');          // vis med det samme
      const ok = await run('afstem', { id: +el.dataset.post });
      if (!ok) el.classList.toggle('afstemt');
      el.classList.remove('busy');
    } else if (el.dataset.def) {
      openPost(+el.dataset.def);
    } else if (el.dataset.konto) {
      openKonto(+el.dataset.konto);
    } else if (el.dataset.saldo) {
      editAmount(el.dataset.label, cellValue(el), v => save('saldo', { felt: el.dataset.saldo, k: +el.dataset.k, beloeb: v }),
        { bankSaldo: el.dataset.saldo === 'Saldo' && data.bank && data.bank.saldo });
    } else if (el.dataset.kp) {
      editAmount(el.dataset.label, cellValue(el), v => save('kontopost', { id: +el.dataset.kp, felt: el.dataset.felt, beloeb: v }),
        { tillaeg: el.dataset.felt === 'Indsat' || el.dataset.felt === 'Forbrug' });
    } else if ('nyPost' in el.dataset) {
      openPost(0);
    } else if ('nyKonto' in el.dataset) {
      openKonto(0);
    } else if (el.dataset.prep) {
      openPrep(+el.dataset.prep);
    } else if ('nyPrep' in el.dataset) {
      openPrep(0);
    }
  });

  document.addEventListener('input', ev => { if (ev.target.matches('[data-prep-filter]')) applyPrepFilter(); });
  applyPrepFilter();

  document.addEventListener('change', ev => {
    if (ev.target.matches('[data-inaktive]')) {
      const u = new URL(location.href);
      if (ev.target.checked) u.searchParams.set('inaktive', '1'); else u.searchParams.delete('inaktive');
      location.href = u;
    }
  });

  // Adgangssystemets vælger: for en administrator har formularen både listen og et tomt felt "Andet nr." med samme
  // navn (adgang_nummer). Sendes begge, vinder det tomme felt, og skiftet sker ikke. Et tomt felt slås derfor fra,
  // lige før listen sender formularen (lytteren kører i capture-fasen, før listens egen onchange).
  document.addEventListener('change', ev => {
    const sel = ev.target.closest('.adgang-vaelger select');
    if (!sel) return;
    sel.form.querySelectorAll('input[name=adgang_nummer]').forEach(i => { if (i.value === '') i.disabled = true; });
  }, true);

  // Valgt budgetmåned (?md=) gælder kun, til siden hentes igen: ved genindlæsning vises den aktuelle måned
  try {
    const nav = performance.getEntriesByType('navigation')[0];
    const url = new URL(location.href);
    if (nav && nav.type === 'reload' && url.searchParams.has('md')) {
      url.searchParams.delete('md');
      location.replace(url.toString());
    }
  } catch (e) { /* ældre browser: behold måneden */ }

  // Projektmenuen (☰) lukkes ved klik udenfor og med Esc
  document.addEventListener('click', ev => {
    document.querySelectorAll('details.projektmenu[open]').forEach(d => { if (!d.contains(ev.target)) d.open = false; });
  });
  document.addEventListener('keydown', ev => {
    if (ev.key === 'Escape') document.querySelectorAll('details.projektmenu[open]').forEach(d => { d.open = false; d.querySelector('summary').focus(); });
  });

  // Luk dialog ved klik udenfor
  document.querySelectorAll('dialog').forEach(d => d.addEventListener('click', e => { if (e.target === d) d.close(); }));

  // Hent nye tal når man vender tilbage til fanen. Svarer serveren ikke OK (fx udløbet login),
  // genindlæses siden, så adgangssystemet vises i stedet for de gamle tal.
  document.addEventListener('visibilitychange', () => { if (!document.hidden && !document.querySelector('dialog[open]')) refresh().catch(() => location.reload()); });
  // Vises siden fra browserens tilbage/frem-hukommelse, hentes den forfra fra serveren
  window.addEventListener('pageshow', e => { if (e.persisted) location.reload(); });
  // ---------------------------------------------------------------- bank: filtrering af posteringer
  const isoDag = d => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
  const krFmt = new Intl.NumberFormat('da-DK', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

  function periode(v) {
    const nu = new Date();
    if (v === 'alle') return ['0000-00-00', '9999-12-31'];
    if (v === 'denne') return [isoDag(new Date(nu.getFullYear(), nu.getMonth(), 1)), '9999-12-31'];
    if (v === 'forrige') return [isoDag(new Date(nu.getFullYear(), nu.getMonth() - 1, 1)), isoDag(new Date(nu.getFullYear(), nu.getMonth(), 0))];
    const dage = +v || 30;
    return [isoDag(new Date(nu.getFullYear(), nu.getMonth(), nu.getDate() - dage)), '9999-12-31'];
  }

  function applyBankFilter(box) {
    const val = k => box.querySelector(`[data-bf="${k}"]`);
    const q = val('sog').value.trim().toLowerCase();
    const [fra, til] = periode(val('periode').value);
    const retning = val('retning').value;
    const res = val('reserveret').checked;
    let n = 0, ind = 0, ud = 0;
    box.querySelectorAll('tr.bank-row').forEach(tr => {
      const b = +tr.dataset.beloeb, d = tr.dataset.dato;
      const ok = d >= fra && d <= til && (!q || tr.dataset.sog.includes(q))
        && (!retning || (retning === 'ind' ? b > 0 : b < 0)) && (res || tr.dataset.res !== '1');
      tr.hidden = !ok;
      if (ok) { n++; if (b > 0) ind += b; else ud += b; }
    });
    box.querySelector('tr.bank-empty').hidden = n > 0;
    box.querySelectorAll('tr.bank-detail').forEach(d => d.remove());   // åbne detaljer lukkes ved ny filtrering
    box.querySelector('.bank-sum').textContent = n
      ? `${n} ${n === 1 ? 'postering' : 'posteringer'} · Ind: ${krFmt.format(ind)} · Ud: ${krFmt.format(ud)} · Netto: ${krFmt.format(ind + ud)}`
      : '';
  }

  document.querySelectorAll('.bank-poster-box').forEach(applyBankFilter);
  // Beskeder fra bank.php (?ok=… / ?fejl=…) vises én gang og fjernes fra adressen
  {
    const u = new URL(location.href);
    if (u.searchParams.has('ok') || u.searchParams.has('fejl')) {
      u.searchParams.delete('ok'); u.searchParams.delete('fejl');
      history.replaceState(null, '', u);
    }
  }
  document.addEventListener('input', ev => {
    const box = ev.target.closest('.bank-poster-box');
    if (box && ev.target.matches('[data-bf]')) applyBankFilter(box);
  });
  // Tryk på en postering: vis/skjul alle felter, banken sendte for den
  document.addEventListener('click', ev => {
    const tr = ev.target.closest('tr.bank-row');
    if (!tr) return;
    const next = tr.nextElementSibling;
    if (next && next.classList.contains('bank-detail')) { next.remove(); tr.classList.remove('aaben'); return; }
    const d = document.createElement('tr');
    d.className = 'bank-detail';
    const cols = tr.cells.length - 1;
    d.innerHTML = `<td class="sticky"></td><td class="cell" colspan="${cols}"><pre></pre></td>`;
    d.querySelector('pre').textContent = tr.dataset.raw || 'Alle felter gemmes først ved næste hentning – tryk på "Opdater".';
    tr.after(d);
    tr.classList.add('aaben');
  });

  document.addEventListener('click', ev => {
    const btn = ev.target.closest('[data-bf-nulstil]');
    if (!btn) return;
    const box = btn.closest('.bank-poster-box');
    box.querySelector('[data-bf="sog"]').value = '';
    box.querySelector('[data-bf="periode"]').value = '30';
    box.querySelector('[data-bf="retning"]').value = '';
    box.querySelector('[data-bf="reserveret"]').checked = true;
    applyBankFilter(box);
  });
  // Knappens tekst følger om posteringerne er åbne
  document.addEventListener('toggle', ev => {
    const t = ev.target;
    if (t.matches?.('.bank-poster-box')) t.querySelector('summary').textContent = t.open ? 'Skjul posteringer' : 'Vis posteringer';
    if (t.matches?.('.bank-raw')) t.querySelector('summary').textContent = t.open ? 'Skjul detaljer' : 'Vis detaljer';
  }, true);

  // ---------------------------------------------------------------- forbrug
  // Søg butik, vis/skjul købene for en butik, skift konto
  document.addEventListener('input', ev => {
    if (!ev.target.matches('[data-fb-sog]')) return;
    const q = ev.target.value.trim().toLowerCase();
    let n = 0;
    document.querySelectorAll('tr.fb-row').forEach(tr => {
      const ok = !q || tr.dataset.sog.includes(q);
      tr.hidden = !ok;
      if (ok) n++;
      const d = document.querySelector(`tr.fb-detail[data-for="${tr.dataset.i}"]`);
      if (d && !ok) d.hidden = true;
    });
    const empty = document.querySelector('tr.fb-empty');
    if (empty) empty.hidden = n > 0;
  });
  document.addEventListener('click', ev => {
    const tr = ev.target.closest('tr.fb-row');
    if (!tr || ev.target.closest('button')) return;
    const d = document.querySelector(`tr.fb-detail[data-for="${tr.dataset.i}"]`);
    if (d) { d.hidden = !d.hidden; tr.classList.toggle('aaben', !d.hidden); }
  });

  // ---------------------------------------------------------------- combobox: tekstfelt med liste af forslag
  // input.comboKilde() giver forslagene som [{v, info}]. Pilen viser alle; når man skriver, filtreres listen.
  function comboLuk(input) {
    const ul = input.closest('.combo').querySelector('.combo-liste');
    ul.hidden = true; ul.innerHTML = '';
    input.setAttribute('aria-expanded', 'false');
  }
  function comboVis(input, alle) {
    const ul = input.closest('.combo').querySelector('.combo-liste');
    const q = input.value.trim().toLowerCase();
    let opts = input.comboKilde ? input.comboKilde() : [];
    if (!alle && q) opts = opts.filter(o => o.v.toLowerCase().includes(q) && o.v.toLowerCase() !== q);
    if (!opts.length) return comboLuk(input);
    const e = t => String(t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    ul.innerHTML = opts.map(o => `<li role="option" data-v="${e(o.v)}"${o.v === input.value ? ' class="valgt"' : ''}><span>${e(o.v)}</span>${o.info ? `<small>${e(o.info)}</small>` : ''}</li>`).join('');
    ul.hidden = false;
    input.setAttribute('aria-expanded', 'true');
  }
  function comboVaelg(input, v) {
    input.value = v;
    comboLuk(input);
    input.comboStille = true;
    input.dispatchEvent(new Event('input', { bubbles: true }));
    input.comboStille = false;
    input.focus();
  }
  document.addEventListener('click', ev => {
    const knap = ev.target.closest('.combo-knap');
    if (knap) {
      const input = knap.closest('.combo').querySelector('input');
      const ul = knap.closest('.combo').querySelector('.combo-liste');
      ul.hidden ? comboVis(input, true) : comboLuk(input);
      input.focus();
      return;
    }
    const li = ev.target.closest('.combo-liste li');
    if (li) { ev.preventDefault(); return comboVaelg(li.closest('.combo').querySelector('input'), li.dataset.v); }
    // Klik udenfor lukker åbne lister
    document.querySelectorAll('.combo-liste:not([hidden])').forEach(ul => { if (!ul.closest('.combo').contains(ev.target)) comboLuk(ul.closest('.combo').querySelector('input')); });
  });
  // Klik i listen må ikke flytte fokus væk fra feltet
  document.addEventListener('mousedown', ev => { if (ev.target.closest('.combo-liste, .combo-knap')) ev.preventDefault(); });
  document.addEventListener('input', ev => {
    const input = ev.target.closest('.combo input');
    if (input && !input.comboStille) comboVis(input, false);
  });
  document.addEventListener('focusout', ev => {
    const input = ev.target.closest('.combo input');
    if (input) setTimeout(() => { if (document.activeElement !== input) comboLuk(input); }, 150);
  });
  document.addEventListener('keydown', ev => {
    const input = ev.target.closest('.combo input');
    if (!input) return;
    const ul = input.closest('.combo').querySelector('.combo-liste');
    const items = [...ul.querySelectorAll('li')];
    const akt = ul.querySelector('li.aktiv');
    const flyt = d => {
      if (ul.hidden) return comboVis(input, true);
      const i = items.indexOf(akt);
      const n = items[(i + d + items.length + (i < 0 && d < 0 ? 1 : 0)) % items.length];
      if (akt) akt.classList.remove('aktiv');
      if (n) { n.classList.add('aktiv'); n.scrollIntoView({ block: 'nearest' }); }
    };
    if (ev.key === 'ArrowDown') { ev.preventDefault(); flyt(1); }
    else if (ev.key === 'ArrowUp') { ev.preventDefault(); flyt(-1); }
    else if (ev.key === 'Enter' && !ul.hidden && akt) { ev.preventDefault(); comboVaelg(input, akt.dataset.v); }
    else if (ev.key === 'Escape' && !ul.hidden) { ev.preventDefault(); ev.stopPropagation(); comboLuk(input); input.comboEsc = true; setTimeout(() => { input.comboEsc = false; }); }
  }, true);
  // Escape i en åben liste lukker kun listen, ikke dialogen
  document.addEventListener('cancel', ev => {
    const input = ev.target.querySelector && [...ev.target.querySelectorAll('.combo input')].find(i => i.comboEsc);
    if (input) ev.preventDefault();
  }, true);

  // ---------------------------------------------------------------- forslag til regler
  // Samme rensning som butik_navn() i lib/forbrug.php: kortpræfikser, "DK 12345", datoer, klokkeslæt og numre væk
  function rensTekst(t) {
    let s = String(t || '').toUpperCase().trim();
    const dk = /^DK\s*\d{5}\b\s*/u;
    s = s.replace(dk, '');
    s = s.replace(/^(DANKORT-NOTA|DANKORT|VISA\/DANKORT|VISA DANKORT|VISA-KØB|VISA|MASTERCARD|MC\/MAESTRO|MC|MAESTRO|NOTA|KØB|KORTKØB|MOBILEPAY:?|MOBILEPAY)\s+/u, '');
    s = s.replace(dk, '').replace(/^\d+\s*X\s+/u, '').replace(/[*#]+\s*\d+/gu, ' ');
    s = s.replace(/(^|[^\w-])\d{1,2}[.\/-]\d{1,2}([.\/-]\d{2,4})?(?![\w-])/gu, '$1 ').replace(/(^|[^\w-])\d{1,2}:\d{2}(?![\w-])/gu, '$1 ');
    s = s.replace(/\s+/g, ' ').trim();
    const kendte = ['REMA 1000', 'Q8', '7-ELEVEN', 'BILKA ONE'];
    kendte.forEach((n, i) => { s = s.split(n).join(`\u0001${i}\u0001`); });
    s = s.replace(/(\s+\d+)+$/u, '');
    kendte.forEach((n, i) => { s = s.split(`\u0001${i}\u0001`).join(n); });
    return s.replace(/[*#]+/g, ' ').replace(/^[\s\-.,/]+|[\s\-.,/]+$/g, '').replace(/\s+/g, ' ');
  }
  // "NETTO VIBY J" → "Netto Viby J", "7-ELEVEN" → "7-Eleven"
  const paentNavn = s => s.toLowerCase().replace(/(^|[\s\-/&.])(\p{L})/gu, (m, f, l) => f + l.toUpperCase());
  const unikke = arr => { const set = new Set(); return arr.filter(o => { const k = o.v.trim().toLowerCase(); if (!k || set.has(k)) return false; set.add(k); return true; }); };

  // Søgetekster: første ord, to ord, tre ord og hele navnet – fra butiksnavnet og fra posteringernes tekster.
  // For hver vises, hvor mange af butikkens køb og hvor mange butikslinjer på siden den rammer.
  function moensterForslag(navn, tekster, antalKoeb) {
    const kilder = [navn, ...tekster.map(rensTekst)];
    const kand = [], enkelt = [];
    kilder.forEach(k => {
      const ord = String(k || '').toUpperCase().split(' ').filter(Boolean);
      for (let n = 1; n <= Math.min(3, ord.length); n++) kand.push(ord.slice(0, n).join(' '));
      kand.push(ord.join(' '));
      // De andre ord alene til sidst (fx "SPOTIFY" fra "PAYPAL SPOTIFY")
      ord.slice(1).forEach(o => { if (/\p{L}{4,}/u.test(o)) enkelt.push(o); });
    });
    kand.push(...enkelt);
    const linjer = [...document.querySelectorAll('tr.fb-row td.sticky')].map(td => td.textContent.trim().toUpperCase());
    return unikke(kand.filter(k => k.replace(/[^\p{L}\d]/gu, '').length >= 3).map(v => {
      const koeb = tekster.length ? tekster.filter(t => String(t).toUpperCase().includes(v)).length : 0;
      const rammer = linjer.filter(l => l.includes(v)).length;
      const dele = [];
      if (tekster.length) dele.push(koeb === tekster.length ? 'alle tekster' : `${koeb} af ${tekster.length} tekster`);
      if (rammer) dele.push(`${rammer} ${rammer === 1 ? 'butikslinje' : 'butikslinjer'}`);
      return { v, info: dele.join(' · '), koeb };
    })).filter(o => !tekster.length || o.koeb > 0).sort((a, b) => b.koeb - a.koeb).slice(0, 12);   // kun tekster, reglen faktisk rammer
  }

  // Regler for butik og kategori: "+ Regel" (fra en butik eller "Ny regel") og "Ret regel"
  function openRegel(regel, forslag, tr) {
    const dlg = $('#dlgRegel');
    if (!dlg) return;
    const form = dlg.querySelector('form');
    const isNew = !regel;
    const regler = JSON.parse(($('#fbRegler') || { textContent: '[]' }).textContent);
    const kategorier = [...document.querySelectorAll('#fbKatListe option')].map(o => o.value);
    // Butikslinjen reglen kommer fra (eller som den samler i dag) giver posteringernes tekster
    tr = tr || [...document.querySelectorAll('tr.fb-row')].find(r => regel && r.querySelector('td.sticky').textContent.trim() === regel.butik);
    let tekster = [];
    try { tekster = tr ? JSON.parse(tr.dataset.tekster || '[]') : []; } catch (e) { tekster = []; }
    const navn = (forslag || (regel ? regel.moenster : '') || '').toUpperCase();
    const mForslag = moensterForslag(navn, tekster);
    dlg.querySelector('[data-title]').textContent = isNew ? 'Ny regel' : 'Ret regel';
    dlg.querySelectorAll('.only-edit').forEach(e => (e.hidden = isNew));
    if (isNew) {
      // Første ord (fx "NETTO" fra "NETTO VIBY"), så alle filialer samles – andre muligheder ligger i listen
      const ord = navn.split(' ');
      const m = ord[0] && ord[0].length >= 3 ? ord[0] : ord.slice(0, 2).join(' ');
      form.moenster.value = m;
      form.butik.value = m ? paentNavn(m) : '';
      const eks = regler.find(r => r.butik.toLowerCase() === form.butik.value.toLowerCase() && r.kategori);
      form.kategori.value = eks ? eks.kategori : '';
    } else {
      form.moenster.value = regel.moenster;
      form.butik.value = regel.butik;
      form.kategori.value = regel.kategori;
    }

    form.moenster.comboKilde = () => mForslag;
    form.butik.comboKilde = () => {
      const m = form.moenster.value.trim();
      const egne = [m, ...mForslag.map(o => o.v), navn].filter(Boolean).map(v => ({ v: paentNavn(v), info: '' }));
      if (navn) egne.push({ v: navn, info: 'som banken skriver det' });
      const f = (m.split(' ')[0] || '').toLowerCase();
      const butikker = [...new Set(regler.map(r => r.butik).filter(Boolean))];
      const beslaegtede = butikker.filter(b => f && (b.toLowerCase().includes(f) || f.includes(b.toLowerCase().split(' ')[0])));
      return unikke([
        ...beslaegtede.map(v => ({ v, info: 'findes allerede' })),
        ...egne,
        ...butikker.sort((a, b) => a.localeCompare(b, 'da')).map(v => ({ v, info: 'findes allerede' })),
      ]).slice(0, 25);
    };
    form.kategori.comboKilde = () => {
      const b = form.butik.value.trim().toLowerCase();
      const brugt = regler.filter(r => r.butik.toLowerCase() === b && r.kategori).map(r => r.kategori);
      const antal = k => regler.filter(r => r.kategori === k).length;
      return unikke([
        ...brugt.map(v => ({ v, info: `bruges for ${form.butik.value.trim()}` })),
        ...kategorier.map(v => ({ v, info: `${antal(v)} ${antal(v) === 1 ? 'regel' : 'regler'}` })),
      ]);
    };

    const preview = dlg.querySelector('[data-regel-preview]');
    const opdater = () => {
      const q = form.moenster.value.trim().toLowerCase();
      if (!q) { preview.textContent = ''; return; }
      const rows = [...document.querySelectorAll('tr.fb-row')].filter(r => r.querySelector('td.sticky').textContent.toLowerCase().includes(q));
      preview.textContent = rows.length
        ? `Samler ${rows.length} ${rows.length === 1 ? 'linje' : 'linjer'} på siden: ${rows.slice(0, 6).map(r => r.querySelector('td.sticky').textContent.trim()).join(', ')}${rows.length > 6 ? ' …' : ''}`
        : 'Ingen butikslinjer på siden indeholder teksten (der kan stadig være posteringer i andre perioder).';
    };
    // Vælges en ny søgetekst, følger butiksnavnet med, så længe man ikke selv har rettet det
    let butikAuto = isNew;
    form.butik.oninput = () => { if (!form.butik.comboStille) butikAuto = false; };
    form.moenster.oninput = () => {
      opdater();
      if (butikAuto && form.moenster.comboStille) form.butik.value = paentNavn(form.moenster.value.trim());
    };
    opdater();
    dlg.querySelectorAll('.combo input').forEach(comboLuk);
    openDialog(dlg, async (f, knap) => {
      if (knap === 'slet') {
        if (!confirm('Slet reglen?')) return false;
        await api('forbrug_regel_slet', { id: regel.id });
      } else {
        await api('forbrug_regel_gem', { id: regel ? regel.id : 0, moenster: f.moenster.value, butik: f.butik.value, kategori: f.kategori.value });
      }
      location.reload();
    });
  }
  document.addEventListener('click', ev => {
    const ny = ev.target.closest('[data-regel-ny]');
    const ret = ev.target.closest('[data-regel-ret]');
    if (!ny && !ret) return;
    if (ny) return openRegel(null, ny.dataset.regelNy, ny.closest('tr.fb-row'));
    const regler = JSON.parse(($('#fbRegler') || { textContent: '[]' }).textContent);
    openRegel(regler.find(r => r.id === +ret.dataset.regelRet));
  });
  document.addEventListener('change', ev => { if (ev.target.matches('select[data-autosubmit]')) ev.target.form.submit(); });

  // Bank-siden: gem kontoindstillinger (navn, rækkefølge, budgetkonto) og genindlæs
  document.addEventListener('submit', async ev => {
    const f = ev.target.closest('form[data-bankkonti]');
    if (!f) return;
    ev.preventDefault();
    const konti = {};
    f.querySelectorAll('tr[data-nr]').forEach(tr => {
      konti[tr.dataset.nr] = { navn: tr.querySelector('[name=navn]').value, orden: +tr.querySelector('[name=orden]').value || 0 };
      const kk = tr.querySelector('[name=kreditkort]');
      if (kk) Object.assign(konti[tr.dataset.nr], {
        kreditkort: kk.checked ? 1 : 0, skaering: +tr.querySelector('[name=skaering]').value || 20,
        traek: +tr.querySelector('[name=traek]').value || 1, traektekst: tr.querySelector('[name=traektekst]').value,
      });
    });
    const budget = f.querySelector('[name=budget]:checked');
    try {
      await api('bankkonti_gem', { konti, budget: budget ? budget.value : '' });
      location.reload();
    } catch (e) {
      toast(e.message, true);
    }
  });

  // Formularer med data-bekraeft spørger, før de sendes (fx "Afbryd forbindelsen til banken?")
  document.addEventListener('submit', ev => {
    const f = ev.target.closest('form[data-bekraeft]');
    if (f && !confirm(f.dataset.bekraeft)) ev.preventDefault();
  });
  void fmt;
})();
