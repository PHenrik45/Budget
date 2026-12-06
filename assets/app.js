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

  async function api(action, body) {
    const res = await fetch('api.php?action=' + encodeURIComponent(action), {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf() },
      body: JSON.stringify(body),
    });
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
  function editAmount(title, value, onSave) {
    const dlg = $('#dlgAmount');
    dlg.querySelector('[data-title]').textContent = title;
    dlg.querySelector('[name=beloeb]').value = value ?? 0;
    openDialog(dlg, form => onSave(form.beloeb.value));
  }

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

    openDialog(dlg, async f => {
      const header = f.type.value === 'header';
      const body = {
        id: d.id, beskrivelse: f.beskrivelse.value, aktiv: f.aktiv.checked, header,
        def: inputs.map(i => i.value),
      };
      if (isNew || f.efter.value !== defaultEfter) body.efter = f.efter.value === 'top' ? 'top' : +f.efter.value;
      await save('post_gem', body, isNew ? 'Posten er oprettet' : 'Posten er gemt');
    });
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
      editAmount(el.dataset.label, cellValue(el), v => save('saldo', { felt: el.dataset.saldo, k: +el.dataset.k, beloeb: v }));
    } else if (el.dataset.kp) {
      editAmount(el.dataset.label, cellValue(el), v => save('kontopost', { id: +el.dataset.kp, felt: el.dataset.felt, beloeb: v }));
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

  // Luk dialog ved klik udenfor
  document.querySelectorAll('dialog').forEach(d => d.addEventListener('click', e => { if (e.target === d) d.close(); }));

  // Hent nye tal når man vender tilbage til fanen. Svarer serveren ikke OK (fx en ukendt IP),
  // genindlæses siden, så adgangskontrollen vises i stedet for de gamle tal.
  document.addEventListener('visibilitychange', () => { if (!document.hidden && !document.querySelector('dialog[open]')) refresh().catch(() => location.reload()); });
  // Vises siden fra browserens tilbage/frem-hukommelse, hentes den forfra fra serveren
  window.addEventListener('pageshow', e => { if (e.persisted) location.reload(); });
  // ---------------------------------------------------------------- bank: filtrering af posteringer
  const isoDag = d => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
  const krFmt = new Intl.NumberFormat('da-DK', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

  function periode(v) {
    const nu = new Date();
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

  // Formularer med data-bekraeft spørger, før de sendes (fx "Afbryd forbindelsen til banken?")
  document.addEventListener('submit', ev => {
    const f = ev.target.closest('form[data-bekraeft]');
    if (f && !confirm(f.dataset.bekraeft)) ev.preventDefault();
  });
  void fmt;
})();
