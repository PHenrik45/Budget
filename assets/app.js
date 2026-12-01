(() => {
  'use strict';
  const $ = (s, el = document) => el.querySelector(s);
  const main = $('#main');
  let data = JSON.parse($('#data').textContent);
  const csrf = () => main.dataset.csrf;
  const fmt = n => new Intl.NumberFormat('da-DK').format(n);

  function toast(msg, err = false) {
    const t = $('#toast');
    t.textContent = msg;
    t.className = 'show' + (err ? ' err' : '');
    clearTimeout(toast.t);
    toast.t = setTimeout(() => (t.className = ''), err ? 4000 : 1800);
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
    const html = await (await fetch(location.href, { credentials: 'same-origin' })).text();
    const doc = new DOMParser().parseFromString(html, 'text/html');
    const fresh = doc.getElementById('main');
    if (!fresh) { location.reload(); return; }
    main.innerHTML = fresh.innerHTML;
    main.dataset.csrf = fresh.dataset.csrf;
    data = JSON.parse($('#data').textContent);
    main.querySelectorAll('.scroll').forEach((s, i) => (s.scrollLeft = scrollers[i] || 0));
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
        await onSubmit(form);
        dlg.close();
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

  async function save(action, body, okMsg = 'Gemt') {
    await api(action, body);
    await refresh();
    toast(okMsg);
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
  function openPost(id) {
    const dlg = $('#dlgPost');
    const form = dlg.querySelector('form');
    const isNew = !id;
    const d = isNew
      ? { id: 0, navn: '', header: false, aktiv: true, def: Array(12).fill(0), poster: {} }
      : data.defs.find(x => x.id === id);
    if (!d) return;
    dlg.querySelector('[data-title]').textContent = isNew ? 'Opret ny post' : (d.header ? 'Ret overskrift' : 'Ret post');
    form.beskrivelse.value = d.navn;
    form.aktiv.checked = d.aktiv;
    dlg.querySelectorAll('.only-new').forEach(e => (e.hidden = !isNew));
    form.type.value = d.header ? 'header' : 'post';

    if (isNew) {
      form.efter.innerHTML = data.defs.map(x => `<option value="${x.id}">${x.header ? '▸ ' : ' '}${esc(x.navn)}</option>`).join('');
      if (data.defs.length) form.efter.value = data.defs[data.defs.length - 1].id;
    }
    const setType = () => dlg.querySelectorAll('.only-post').forEach(e => (e.hidden = form.type.value === 'header'));
    form.type.onchange = setType;
    setType();

    const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'Maj', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dec'];
    const defBox = dlg.querySelector('[data-def]');
    const postBox = dlg.querySelector('[data-poster]');
    defBox.innerHTML = MONTHS.map((m, i) =>
      `<label>${m}<input data-i="${i}" inputmode="decimal" value="${d.def[i]}" autocomplete="off"></label>`).join('');
    postBox.innerHTML = data.months.map(m => {
      const v = d.poster[m.k] ?? (isNew ? d.def[MONTHS.indexOf(m.col)] : 0);
      return `<label>${m.label}<input data-k="${m.k}" data-col="${m.col}" inputmode="decimal" value="${v ?? 0}" autocomplete="off"></label>`;
    }).join('');

    // Ændres et standardbeløb, følger de kommende måneder med samme gamle beløb med
    defBox.querySelectorAll('input').forEach(inp => {
      inp.dataset.old = inp.value;
      inp.addEventListener('input', () => {
        const col = MONTHS[+inp.dataset.i];
        postBox.querySelectorAll(`input[data-col="${col}"]`).forEach(p => {
          if (p.value === inp.dataset.old) p.value = inp.value;
        });
        inp.dataset.old = inp.value;
      });
    });

    openDialog(dlg, async f => {
      const header = f.type.value === 'header';
      const body = {
        id: d.id, beskrivelse: f.beskrivelse.value, aktiv: f.aktiv.checked, header: isNew ? header : d.header,
        def: [...defBox.querySelectorAll('input')].map(i => i.value),
        poster: Object.fromEntries([...postBox.querySelectorAll('input')].map(i => [i.dataset.k, i.value])),
      };
      if (isNew) body.efter = +f.efter.value || 0;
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

  const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

  // ---------------------------------------------------------------- klik
  document.addEventListener('click', async ev => {
    const el = ev.target.closest('[data-post], [data-def], [data-konto], [data-saldo], [data-kp], [data-ny-post], [data-ny-konto]');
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
    }
  });

  document.addEventListener('change', ev => {
    if (ev.target.matches('[data-inaktive]')) {
      const u = new URL(location.href);
      if (ev.target.checked) u.searchParams.set('inaktive', '1'); else u.searchParams.delete('inaktive');
      location.href = u;
    }
  });

  // Luk dialog ved klik udenfor
  document.querySelectorAll('dialog').forEach(d => d.addEventListener('click', e => { if (e.target === d) d.close(); }));

  // Hent nye tal når man vender tilbage til fanen
  document.addEventListener('visibilitychange', () => { if (!document.hidden && !document.querySelector('dialog[open]')) refresh().catch(() => {}); });
  void fmt;
})();
