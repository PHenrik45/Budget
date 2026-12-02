(() => {
  'use strict';
  // Trends: én lille graf pr. kurve (balance, saldi og hver konto), hver med sin egen y-akse,
  // så små konti ikke bliver flade streger ved siden af store.
  const el = document.getElementById('trenddata');
  const box = document.getElementById('charts');
  if (!el || !box) return;
  const data = JSON.parse(el.textContent);
  const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'Maj', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dec'];
  const nf = new Intl.NumberFormat('da-DK', { maximumFractionDigits: 0 });
  const kr = v => nf.format(Math.round(v));
  const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const label = k => MONTHS[k % 12] + ' ' + String(Math.floor(k / 12)).slice(2);
  const k0 = data.k0, kFirst = data.months[0].k, kLastData = data.months[data.months.length - 1].k;

  // Indstillinger huskes i adresselinjen, så de overlever en genindlæsning
  const url = new URL(location.href);
  let frem = [12, 24, 36, 60].includes(+url.searchParams.get('frem')) ? +url.searchParams.get('frem') : 12;
  let basis = url.searchParams.get('basis') === 'begge' ? 'begge' : 'frem';
  const basisSel = document.querySelector('[data-basis]');
  basisSel.value = basis;

  function saveState() {
    const u = new URL(location.href);
    u.searchParams.set('frem', frem);
    u.searchParams.set('basis', basis);
    history.replaceState(null, '', u);
    document.querySelectorAll('a[data-keep]').forEach(a => {
      const t = new URL(a.href);
      t.searchParams.set('frem', frem); t.searchParams.set('basis', basis);
      a.href = t;
    });
  }

  // Lineær tendens (mindste kvadraters metode) over de valgte måneder
  function slope(points) {
    if (points.length < 2) return null;
    const n = points.length;
    const mx = points.reduce((a, p) => a + p[0], 0) / n, my = points.reduce((a, p) => a + p[1], 0) / n;
    let num = 0, den = 0;
    for (const [x, y] of points) { num += (x - mx) * (y - my); den += (x - mx) ** 2; }
    return den ? num / den : null;
  }

  function series(s) {
    const pts = data.months.map((m, i) => [m.k, s.v[i]]).filter(p => p[1] !== null);
    const kEnd = k0 + frem - 1;
    const basisPts = pts.filter(([k]) => k <= k0 + 11 && (basis === 'begge' ? k >= k0 - 12 : k >= k0));
    const a = slope(basisPts);
    const trend = [];
    let note = '';
    if (frem > 12) {
      const last = pts.filter(([k]) => k <= kLastData).pop();
      if (a === null || !last) {
        note = basis === 'frem' ? 'Ingen tal i de kommende 12 måneder at fremskrive ud fra' : 'For få tal til at fremskrive';
      } else {
        trend.push(last);
        for (let k = last[0] + 1; k <= kEnd; k++) trend.push([k, last[1] + a * (k - last[0])]);
      }
    }
    return { pts, trend, a, note, kEnd };
  }

  function niceTicks(min, max, count = 4) {
    if (min === max) { min -= 1; max += 1; }
    const raw = (max - min) / count, mag = 10 ** Math.floor(Math.log10(raw));
    const step = [1, 2, 2.5, 5, 10].map(f => f * mag).find(st => st >= raw);
    const lo = Math.floor(min / step) * step, hi = Math.ceil(max / step) * step;
    const ticks = [];
    for (let t = lo; t <= hi + step / 2; t += step) ticks.push(Math.round(t));
    return ticks;
  }

  // Tegner grafen i kortets faktiske bredde, så tekst og streger har normal størrelse
  function chart(s, card) {
    const { pts, trend, a, note, kEnd } = series(s);
    const all = pts.concat(trend);
    const head = `<header><h2>${esc(s.navn)}</h2><p>${esc(s.note)}</p></header>`;
    if (!all.length) {
      card.innerHTML = head + '<p class="empty">Ingen tal i perioden.</p>';
      return card;
    }
    const W = Math.max(260, card.clientWidth - 6), H = 210;
    const P = { l: 64, r: 14, t: 12, b: 26 };
    const ys = all.map(p => p[1]);
    const ticks = niceTicks(Math.min(...ys), Math.max(...ys));
    const yMin = ticks[0], yMax = ticks[ticks.length - 1];
    const x = k => P.l + (k - kFirst) / Math.max(1, kEnd - kFirst) * (W - P.l - P.r);
    const y = v => P.t + (1 - (v - yMin) / (yMax - yMin || 1)) * (H - P.t - P.b);
    const path = arr => arr.map((p, i) => `${i ? 'L' : 'M'}${x(p[0]).toFixed(1)},${y(p[1]).toFixed(1)}`).join('');
    const step = (kEnd - kFirst) > 40 ? 12 : (kEnd - kFirst) > 20 ? 6 : 3;

    let svg = '';
    for (const t of ticks) {
      svg += `<line class="grid${t === 0 ? ' zero' : ''}" x1="${P.l}" x2="${W - P.r}" y1="${y(t)}" y2="${y(t)}"/>`;
      svg += `<text class="ylab" x="${P.l - 6}" y="${y(t) + 4}">${kr(t)}</text>`;
    }
    for (let k = kFirst; k <= kEnd; k++) {
      if ((k - k0) % step === 0) svg += `<text class="xlab" x="${x(k)}" y="${H - 8}">${label(k)}</text>`;
    }
    svg += `<line class="now" x1="${x(k0)}" x2="${x(k0)}" y1="${P.t}" y2="${H - P.b}"/>`;
    if (trend.length) svg += `<path class="line trend" d="${path(trend)}"/>`;
    // Fuld linje; huller (måneder uden tal) brydes op i flere stykker
    let seg = [];
    const segs = [];
    data.months.forEach((m, i) => { if (s.v[i] === null) { if (seg.length) segs.push(seg); seg = []; } else seg.push([m.k, s.v[i]]); });
    if (seg.length) segs.push(seg);
    for (const sg of segs) svg += sg.length > 1 ? `<path class="line" d="${path(sg)}"/>` : `<circle class="pt" cx="${x(sg[0][0])}" cy="${y(sg[0][1])}" r="3"/>`;
    svg += `<line class="cross" y1="${P.t}" y2="${H - P.b}" visibility="hidden"/><circle class="dot" r="4" visibility="hidden"/>`;
    svg += `<rect class="hit" x="${P.l}" y="${P.t}" width="${W - P.l - P.r}" height="${H - P.t - P.b}"/>`;

    const lastPt = pts.filter(p => p[0] <= k0 + 11).pop();
    const endPt = trend.length ? trend[trend.length - 1] : lastPt;
    const summary = [
      lastPt ? `<span>${label(lastPt[0])}: <b>${kr(lastPt[1])}</b></span>` : '',
      trend.length ? `<span>${label(endPt[0])} (fremskrevet): <b>${kr(endPt[1])}</b></span>` : '',
      a !== null && frem > 12 ? `<span>Tilvækst: <b>${a >= 0 ? '+' : ''}${kr(a)}</b> pr. md.</span>` : '',
      note ? `<span class="muted">${esc(note)}</span>` : '',
    ].filter(Boolean).join('');

    const rows = pts.concat(trend.slice(1)).map(p => `<tr><td>${label(p[0])}${p[0] > kLastData || (trend.length && p[0] > trend[0][0]) ? ' *' : ''}</td><td class="num">${kr(p[1])}</td></tr>`).join('');
    card.innerHTML = head +
      `<div class="plot"><svg viewBox="0 0 ${W} ${H}" width="${W}" height="${H}" role="img" aria-label="${esc(s.navn)} pr. måned">${svg}</svg><div class="tip" hidden></div></div>` +
      `<div class="summary">${summary}</div>` +
      `<details><summary>Vis tal</summary><table class="list"><thead><tr><th>Måned</th><th class="num">Kr.</th></tr></thead><tbody>${rows}</tbody></table>${trend.length ? '<p class="hint">* fremskrevet</p>' : ''}</details>`;

    // Mouseover: lodret streg, prik og værdi for nærmeste måned
    const svgEl = card.querySelector('svg'), tip = card.querySelector('.tip');
    const cross = svgEl.querySelector('.cross'), dot = svgEl.querySelector('.dot');
    const lookup = new Map(pts.map(p => [p[0], [p[1], false]]));
    trend.slice(1).forEach(p => lookup.set(p[0], [p[1], true]));
    const move = ev => {
      const r = svgEl.getBoundingClientRect();
      const px = (ev.clientX - r.left) * (W / r.width);
      const k = Math.round(kFirst + (px - P.l) / (W - P.l - P.r) * (kEnd - kFirst));
      const hit = lookup.get(k);
      if (!hit) { hide(); return; }
      cross.setAttribute('x1', x(k)); cross.setAttribute('x2', x(k)); cross.setAttribute('visibility', 'visible');
      dot.setAttribute('cx', x(k)); dot.setAttribute('cy', y(hit[0])); dot.setAttribute('visibility', 'visible');
      tip.hidden = false;
      tip.innerHTML = `<b>${label(k)}</b><br>${kr(hit[0])} kr.${hit[1] ? '<br><i>fremskrevet</i>' : ''}`;
      const left = x(k) / W * r.width;
      tip.style.left = Math.min(Math.max(left, 50), r.width - 50) + 'px';
      tip.style.top = (y(hit[0]) / H * r.height - 8) + 'px';
    };
    const hide = () => { cross.setAttribute('visibility', 'hidden'); dot.setAttribute('visibility', 'hidden'); tip.hidden = true; };
    const hitEl = svgEl.querySelector('.hit');
    hitEl.addEventListener('pointermove', move);
    hitEl.addEventListener('pointerdown', move);
    hitEl.addEventListener('pointerleave', hide);
    return card;
  }

  function render() {
    document.querySelectorAll('[data-frem]').forEach(b => b.classList.toggle('active', +b.dataset.frem === frem));
    basisSel.disabled = frem <= 12;
    box.innerHTML = '';
    data.serier.forEach(s => {
      const card = document.createElement('section');
      card.className = 'chart-card';
      box.appendChild(card);
      chart(s, card);
    });
    saveState();
  }

  document.querySelectorAll('[data-frem]').forEach(b => b.addEventListener('click', () => { frem = +b.dataset.frem; render(); }));
  basisSel.addEventListener('change', () => { basis = basisSel.value; render(); });
  let rt;
  window.addEventListener('resize', () => { clearTimeout(rt); rt = setTimeout(render, 150); });
  render();
})();
