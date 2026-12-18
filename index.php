<?php
declare(strict_types=1);
require __DIR__ . '/lib/app.php';
require __DIR__ . '/lib/model.php';
require __DIR__ . '/lib/bank.php';
require __DIR__ . '/lib/match.php';
require __DIR__ . '/lib/forbrug.php';
require __DIR__ . '/lib/kreditkort.php';

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
start_session();

// Administrator uden valgt budget: vis kun vælgeren – der hentes ingen data uden et nummer
if (!har_budget()): ?>
<!doctype html>
<html lang="da">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Budget</title>
<link rel="stylesheet" href="assets/style.css?v=<?= h((string)@filemtime(__DIR__ . '/assets/style.css')) ?>">
</head>
<body>
<?php /* Links til de projekter, brugeren har adgang til (fra det fælles adgangssystem) */ ?>
<?= adgang_menu(null, 'projektmenu') ?>
<header class="topbar"><nav class="menu"><a class="active" href="./">Budget</a></nav><div class="adgang"><span class="adgang-navn">Logget ind som <strong><?= h(bruger()['navn']) ?></strong></span><?= adgang_vaelger() ?></div></header>
<main><p class="hint" style="padding:1rem">Vælg hvilket budget (nummer) du vil se i vælgeren øverst.<?= bruger()['numre'] ? '' : ' Der er endnu ingen brugere med numre i projektet – giv adgang i admin-siden under projektets fane "Adgang".' ?></p></main>
</body>
</html>
<?php exit; endif;

$page = (int)($_GET['P'] ?? 1);
if (!in_array($page, [1, 2, 3, 4, 5, 6, 7], true)) $page = 1;
$tilbage = (int)($_GET['t'] ?? 12);   // Trends: antal måneder tilbage
if (!in_array($tilbage, [12, 24], true)) $tilbage = 12;
$hist = (int)($_GET['h'] ?? 0);
if (!in_array($hist, [0, 4, 8, 12], true)) $hist = 0;
$visInaktive = !empty($_GET['inaktive']);

$kNu = current_k();
ensure_rows($kNu);
// Valgt måned (Forside, Budget, Konti): ?md= er antal måneder fra den aktuelle. Uden parameteren vises den aktuelle måned,
// og app.js fjerner den igen, når siden genindlæses, så man altid starter i den aktuelle måned.
$mdMulig = in_array($page, [1, 2, 3], true);
$md = $mdMulig ? max(-24, min(11, (int)($_GET['md'] ?? 0))) : 0;
$k0 = $kNu + $md;
$kFrom = match ($page) { 1 => $k0, 4 => $k0 - $tilbage, default => $k0 - $hist };
$kTo = $k0 + 11;
$D = load_data($kFrom, $kTo, $k0, $visInaktive);
$months = $D['months'];

// Bankdata: hentes automatisk én gang om dagen (efter kl. 7), og find hvilke budgetposter der er genkendt som betalt
if (in_array($page, [1, 2], true)) eb_sync_if_stale();
$MS = in_array($page, [1, 2], true) ? match_status(min($kFrom, $k0), $kTo) : [];
$MV = $MS ? match_variabel() : [];
$bankSaldoMulig = eb_config() !== null && !empty(eb_load('bank.json')['session_id']) && budgetkonto_nr() !== null;

// ---------------------------------------------------------------- hjælpere til visning

function money(?int $v, bool $blankZero = false): string
{
    if ($v === null) return '–';
    if ($v === 0 && $blankZero) return '';
    return kr($v);
}

function cls_neg(?int $v): string
{
    return $v !== null && $v < 0 ? ' neg' : '';
}

/** Celle med et postbeløb. Tryk = afstem. Grøn/gul firkant = genkendt betaling på budgetkontoen. */
function post_cell(?array $p, int $k, int $k0, int $defId = 0): string
{
    global $MS, $MV;
    $flag = $defId ? match_flag($MS[$defId][$k] ?? null, $p['b'] ?? 0, isset($MV[$defId])) : '';
    if (!$p) return '<td class="num cell' . ($k === $k0 ? ' cur' : '') . '">' . $flag . '</td>';
    $c = 'num cell amt' . ($p['a'] ? ' afstemt' : '') . ($k < $GLOBALS['kNu'] ? ' past' : '') . ($k === $k0 ? ' cur' : '') . cls_neg($p['b']);
    $title = $p['a'] ? 'Afstemt – tryk for at fjerne afstemning' : 'Tryk for at afstemme';
    return '<td class="' . $c . '" data-post="' . $p['id'] . '" title="' . $title . '">' . $flag . money($p['b'], !$p['a']) . '</td>';
}

/** Redigerbart beløb (løn, banksaldo, kontofelter). */
function edit_cell(string $attrs, ?int $v, string $extra = '', string $tag = 'td'): string
{
    return "<$tag class=\"num edit$extra" . cls_neg($v) . "\" $attrs>" . money($v, str_contains($extra, 'soft')) . "</$tag>";
}

$monthsJs = [];
for ($k = $kNu; $k <= $kNu + 11; $k++) $monthsJs[] = ['k' => $k, 'label' => k_label($k), 'col' => k_col($k)];

// Data til redigeringsvinduerne
$defsJs = [];
foreach ($D['defs'] as $d) {
    $id = (int)$d['ID'];
    $defsJs[] = [
        'id' => $id, 'navn' => $d['Beskrivelse'], 'header' => (bool)$d['Header'], 'aktiv' => (bool)$d['Aktiv'],
        'def' => array_map(fn($m) => (int)$d[$m], MONTHS),
    ];
}
$kontiJs = [];
foreach ($D['konti'] as $kd) {
    $id = (int)$kd['ID'];
    $kontiJs[] = [
        'id' => $id, 'navn' => $kd['Beskrivelse'], 'md' => (int)$kd['MdIndbetaling'], 'aktiv' => (bool)$kd['Aktiv'],
        'start' => isset($D['kp'][$id][$k0]) ? (int)$D['kp'][$id][$k0]['SaldoFoer'] : 0,
    ];
}

$titles = [1 => 'Forside', 2 => 'Budget', 3 => 'Konti', 4 => 'Trends', 5 => 'Prep', 6 => 'Bank', 7 => 'Forbrug'];
$v = (string)@filemtime(__DIR__ . '/assets/app.js') . (string)@filemtime(__DIR__ . '/assets/style.css') . (string)@filemtime(__DIR__ . '/assets/trends.js');
$q = fn(array $p) => '?' . http_build_query(array_filter(array_merge(['P' => $page, 'h' => $hist ?: null, 'inaktive' => $visInaktive ? 1 : null], $p), fn($x) => $x !== null));
?>
<!doctype html>
<html lang="da">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Budget – <?= h($titles[$page]) ?></title>
<link rel="stylesheet" href="assets/style.css?v=<?= h($v) ?>">
</head>
<body>
<?php /* Links til de projekter, brugeren har adgang til (fra det fælles adgangssystem) */ ?>
<?= adgang_menu(null, 'projektmenu') ?>
<header class="topbar">
  <nav class="menu">
    <?php
    // Ved Prep i menuen vises antallet af aktive varer, der udløber inden for 2 måneder (inkl. allerede udløbne).
    // Tallet er rødt, hvis mindst én af dem udløber inden for 1 måned, ellers gult.
    $prepAntal = $prepAntal1 = 0;
    if (has_table('Prep')) {
        $idag = new DateTimeImmutable('today', new DateTimeZone('Europe/Copenhagen'));
        $st = db()->prepare('SELECT COUNT(*), COALESCE(SUM(Udloebsdato <= ?), 0) FROM ' . t('Prep') . ' WHERE BudgetNr = ? AND Aktiv <> 0 AND Udloebsdato IS NOT NULL AND Udloebsdato <= ?');
        $st->execute([$idag->modify('+1 month')->format('Y-m-d'), budget_nr(), $idag->modify('+2 months')->format('Y-m-d')]);
        [$prepAntal, $prepAntal1] = array_map('intval', $st->fetch(PDO::FETCH_NUM));
    }
    $prepTitel = $prepAntal ? $prepAntal . ($prepAntal === 1 ? ' vare udløber' : ' varer udløber') . ' inden for 2 måneder'
        . ($prepAntal1 ? ', heraf ' . $prepAntal1 . ' inden for 1 måned' : '') : '';
    // Ved Bank vises en prik, når forbindelsen ikke virker (gul) eller skal fornyes (rød)
    $bankStatus = eb_status();
    $bankPrik = $bankStatus && $bankStatus['niveau'] !== 'gron';
    foreach ($titles as $p => $t):
        $titel = $p === 5 && $prepAntal ? $prepTitel : ($p === 6 && $bankPrik ? $bankStatus['kort'] : ''); ?>
      <a href="?P=<?= $p ?>" class="<?= $p === $page ? 'active' : '' ?>"<?= $titel !== '' ? ' title="' . h($titel) . '"' : '' ?>><?= h($t) ?><?php if ($p === 5 && $prepAntal): ?> <span class="menu-badge<?= $prepAntal1 ? ' roed' : '' ?>"><?= $prepAntal ?></span><?php endif; ?><?php if ($p === 6 && $bankPrik): ?> <span class="menu-prik <?= h($bankStatus['niveau']) ?>"></span><?php endif; ?></a>
    <?php endforeach; ?>
  </nav>
  <?php
    // Periode for en budgetmåned: fra startdagen i måneden før til dagen før startdagen i måneden (se maaned_start)
    $kStart = fn(int $k) => maaned_start(k_year($k - 1), k_month($k - 1));
    $ugedag = fn(DateTimeImmutable $d) => ['mandag', 'tirsdag', 'onsdag', 'torsdag', 'fredag', 'lørdag', 'søndag'][(int)$d->format('N') - 1];
    $kDato = fn(DateTimeImmutable $d) => $d->format('j') . '. ' . ['januar', 'februar', 'marts', 'april', 'maj', 'juni', 'juli', 'august', 'september', 'oktober', 'november', 'december'][(int)$d->format('n') - 1];
    $mdUrl = fn(int $m) => '?' . http_build_query(array_filter(['P' => $page, 'md' => $m ?: null] + array_intersect_key($_GET, array_flip(['h', 'inaktive'])), fn($v) => $v !== null && $v !== ''));
    $naesteStart = $kStart($kNu + 1);
  ?>
  <div class="month-now">
    <?php if ($mdMulig): ?>
      <span class="md-vaelger">Budgetmåned:
        <a class="md-pil" href="<?= h($mdUrl($md - 1)) ?>" aria-label="Forrige måned"<?= $md <= -24 ? ' hidden' : '' ?>>◀</a>
        <strong<?= $md ? ' class="md-anden"' : '' ?>><?= h(k_label($k0)) ?></strong>
        <a class="md-pil" href="<?= h($mdUrl($md + 1)) ?>" aria-label="Næste måned"<?= $md >= 11 ? ' hidden' : '' ?>>▶</a>
        <?php if ($md): ?><a class="md-nu" href="<?= h($mdUrl(0)) ?>">Til <?= h(k_label($kNu)) ?></a><?php endif; ?>
      </span>
      <span class="md-info"><?= h($kDato($kStart($k0))) ?>–<?= h($kDato($kStart($k0 + 1)->modify('-1 day'))) ?> · Næste periode (<?= h(k_label($kNu + 1)) ?>) starter <?= h($ugedag($naesteStart)) ?> <?= h($kDato($naesteStart)) ?></span>
    <?php else: ?>
      Budgetmåned: <strong><?= h(k_label($kNu)) ?></strong>
      <span class="md-info">Næste periode (<?= h(k_label($kNu + 1)) ?>) starter <?= h($ugedag($naesteStart)) ?> <?= h($kDato($naesteStart)) ?></span>
    <?php endif; ?>
  </div>
  <div class="adgang"><span class="adgang-navn">Logget ind som <strong><?= h(bruger()['navn']) ?></strong></span><?= adgang_vaelger() ?></div>
</header>

<main id="main" data-csrf="<?= h($_SESSION['csrf']) ?>">
<script type="application/json" id="data"><?= json_encode(['months' => $monthsJs, 'defs' => $defsJs, 'konti' => $kontiJs, 'k0' => $k0,
    'bank' => ['saldo' => $bankSaldoMulig, 'match' => bank_tables_ok() && eb_config() !== null]], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>

<?php if ($page === 1):
    $s0 = $D['saldo'][$k0] ?? ['Loen1' => 0, 'Loen2' => 0, 'Saldo' => 0];
    $loen = (int)$s0['Loen1'] + (int)$s0['Loen2'];
    $balance = $loen - $D['budgetPrMd'] - $D['kontiPrMd'];
    $a0 = $D['afst'][$k0];
?>
  <div class="forside">
    <section class="card">
      <h2>Overblik</h2>
      <table class="kv">
        <tr><th>Løn 1</th><?= edit_cell('data-saldo="Loen1" data-k="' . $k0 . '" data-label="Løn 1"', (int)$s0['Loen1']) ?></tr>
        <tr><th>Løn 2</th><?= edit_cell('data-saldo="Loen2" data-k="' . $k0 . '" data-label="Løn 2"', (int)$s0['Loen2']) ?></tr>
        <tr><th>Budget</th><td class="num"><?= kr($D['budgetPrMd']) ?></td></tr>
        <tr><th>Konti</th><td class="num"><?= kr($D['kontiPrMd']) ?></td></tr>
        <tr class="sum"><th>Balance</th><td class="num<?= cls_neg($balance) ?>"><?= kr($balance) ?></td></tr>
      </table>
      <p class="hint">Budget er gennemsnittet pr. måned for de næste 12 måneder. Konti er den faste månedlige opsparing.</p>
    </section>

    <section class="card">
      <h2><?= h(k_label($k0)) ?></h2>
      <table class="list">
        <?php
        // Vis overskrifter og poster med beløb i den aktuelle måned
        $rows = [];
        $pendingHeader = null;
        foreach ($D['defs'] as $d) {
            if (!$d['Aktiv']) continue;
            if ($d['Header']) { $pendingHeader = $d; continue; }
            $p = $D['posts'][(int)$d['ID']][$k0] ?? null;
            if (!$p || $p['b'] === 0) continue;
            if ($pendingHeader) { $rows[] = [$pendingHeader, null]; $pendingHeader = null; }
            $rows[] = [$d, $p];
        }
        foreach ($rows as [$d, $p]):
            if ($d['Header']): ?>
              <tr class="header"><td colspan="2" class="desc" data-def="<?= (int)$d['ID'] ?>"><?= h($d['Beskrivelse']) ?></td></tr>
            <?php else: ?>
              <tr><td class="desc" data-def="<?= (int)$d['ID'] ?>"><?= h($d['Beskrivelse']) ?></td><?= post_cell($p, $k0, $k0, (int)$d['ID']) ?></tr>
            <?php endif;
        endforeach; ?>
        <tr class="sum"><td>I alt</td><td class="num"><?= kr($D['sumMonth'][$k0] ?? 0) ?></td></tr>
        <tr class="gap"><td colspan="2"></td></tr>
        <tr class="strong"><td>Saldo efter konti</td><td class="num"><?= money($a0['saldoEfterKonti']) ?></td></tr>
        <tr><td>Aktuel banksaldo</td><?= edit_cell('data-saldo="Saldo" data-k="' . $k0 . '" data-label="Aktuel banksaldo"', $a0['aktuel']) ?></tr>
        <tr><td>Manglende poster</td><td class="num"><?= kr($a0['manglende']) ?></td></tr>
        <tr class="sum"><td>Balance</td><td class="num<?= cls_neg($a0['balance']) ?>"><?= money($a0['balance']) ?></td></tr>
      </table>
    </section>

    <div class="forside-kol">
    <section class="card">
      <h2>Konti</h2>
      <div class="scroll">
      <table class="list konti-oversigt">
        <thead><tr><th>Konto</th><th class="num">Md. betaling</th><th class="num">Indsat</th><th class="num">Forbrug</th><th class="num">Saldo</th></tr></thead>
        <tbody>
        <?php foreach ($D['konti'] as $kd): $r = $D['kp'][(int)$kd['ID']][$k0] ?? null; if (!$r) continue; ?>
          <tr>
            <td class="desc" data-konto="<?= (int)$kd['ID'] ?>"><?= h($kd['Beskrivelse']) ?></td>
            <?= edit_cell('data-kp="' . (int)$r['ID'] . '" data-felt="FastIndsat" data-label="' . h($kd['Beskrivelse']) . ': opsparing ' . h(k_label($k0)) . '"', (int)$r['FastIndsat']) ?>
            <?= edit_cell('data-kp="' . (int)$r['ID'] . '" data-felt="Indsat" data-label="' . h($kd['Beskrivelse']) . ': indsat ' . h(k_label($k0)) . '"', (int)$r['Indsat']) ?>
            <?= edit_cell('data-kp="' . (int)$r['ID'] . '" data-felt="Forbrug" data-label="' . h($kd['Beskrivelse']) . ': forbrug ' . h(k_label($k0)) . '"', (int)$r['Forbrug']) ?>
            <td class="num<?= cls_neg($r['efter']) ?>"><?= kr($r['efter']) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      </div>
    </section>

    <?php
    // Kommende træk på kreditkort (fx Visa Credit) – samme tal som på Bank-siden, ud fra de gemte data
    $kkFor = kk_oversigt();
    $kkKort = ['fremtid' => 'ikke begyndt', 'aaben' => 'åben', 'lukket' => 'fast beløb'];
    if ($kkFor): ?>
    <section class="card">
      <h2>Kommende korttræk</h2>
      <table class="list kk-forside">
        <?php foreach ($kkFor as $kc): ?>
          <?php if (count($kkFor) > 1): ?><tr class="header"><td colspan="3" class="desc"><?= h($kc['navn']) ?></td></tr><?php endif; ?>
          <?php foreach ($kc['data']['kommende'] as $per): $belob = (int)round($per['sum'] + $per['reserveret']); ?>
            <tr title="Køb <?= h(kk_dato_lang($per['start'])) ?> – <?= h(kk_dato_lang($per['slut'])) ?><?= $per['reserveret'] != 0 ? ', heraf reserveret ' . h(kr((int)round($per['reserveret']))) : '' ?>">
              <td class="desc"><a href="?P=6"><?= count($kkFor) > 1 ? '' : h($kc['navn']) . ' ' ?><?= h(kk_dato_lang($per['bankdag'])) ?></a></td>
              <td class="small kk-st"><?= h($kkKort[$per['status']] ?? '') ?></td>
              <td class="num"><?= kr($belob) ?></td>
            </tr>
          <?php endforeach; ?>
        <?php endforeach; ?>
      </table>
      <p class="hint">Åben = perioden løber stadig, og flere køb kan komme til. Beløbet er inkl. reserverede køb. Tryk for detaljer på Bank-siden.</p>
    </section>
    <?php endif; ?>
    </div>
  </div>

<?php elseif ($page === 2 || $page === 3): ?>
  <div class="toolbar">
    <?php if ($page === 2): ?>
      <button class="btn primary" data-ny-post>Opret ny post</button>
    <?php else: ?>
      <button class="btn primary" data-ny-konto>Opret ny konto</button>
    <?php endif; ?>
    <div class="seg" role="group" aria-label="Vis tidligere måneder">
      <span class="seg-label">Tidligere måneder:</span>
      <?php foreach ([0, 4, 8, 12] as $hh): ?>
        <a href="<?= h($q(['h' => $hh ?: null])) ?>" class="<?= $hh === $hist ? 'active' : '' ?>"><?= $hh ?: 'Ingen' ?></a>
      <?php endforeach; ?>
    </div>
    <label class="check"><input type="checkbox" data-inaktive <?= $visInaktive ? 'checked' : '' ?>> Vis inaktive</label>
  </div>
<?php endif; ?>

<?php if ($page === 2): ?>
  <p class="hint">Tryk på et beløb for at afstemme det. Tryk på en beskrivelse for at ændre beløbene.</p>
  <div class="scroll">
  <table class="grid">
    <thead>
      <tr><th class="sticky">Beskrivelse</th><th class="num prmd">pr. md.</th>
        <?php foreach ($months as $k): ?><th class="num<?= $k === $k0 ? ' cur' : ($k < $kNu ? ' past' : '') ?>"><?= h(k_label($k)) ?></th><?php endforeach; ?>
        <th class="num total">Total</th></tr>
    </thead>
    <tbody>
    <?php foreach ($D['defs'] as $d): $id = (int)$d['ID']; ?>
      <?php if ($d['Header']): ?>
        <tr class="header<?= $d['Aktiv'] ? '' : ' inaktiv' ?>"><td class="sticky desc" data-def="<?= $id ?>"><?= h($d['Beskrivelse']) ?></td><td class="prmd"></td><?php foreach ($months as $k): ?><td class="cell<?= $k === $k0 ? ' cur' : '' ?>"></td><?php endforeach; ?><td class="total"></td></tr>
      <?php else: ?>
        <tr class="post<?= $d['Aktiv'] ? '' : ' inaktiv' ?>">
          <td class="sticky desc" data-def="<?= $id ?>"><?= h($d['Beskrivelse']) ?></td>
          <td class="num prmd<?= cls_neg($D['prMd'][$id] ?? 0) ?>"><?= money($D['prMd'][$id] ?? 0) ?></td>
          <?php foreach ($months as $k) echo post_cell($D['posts'][$id][$k] ?? null, $k, $k0, $id); ?>
          <td class="num total<?= cls_neg($D['tot12'][$id] ?? 0) ?>"><?= money($D['tot12'][$id] ?? 0) ?></td>
        </tr>
      <?php endif; ?>
    <?php endforeach; ?>
      <tr class="sum">
        <td class="sticky">I alt</td><td class="num prmd"><?= kr($D['budgetPrMd']) ?></td>
        <?php foreach ($months as $k): ?><td class="num"><?= isset($D['sumMonth'][$k]) ? kr($D['sumMonth'][$k]) : '' ?></td><?php endforeach; ?>
        <td class="num total"><?= kr($D['total']) ?></td>
      </tr>

      <?php $spacer = '<tr class="spacer"><td class="sticky"></td><td colspan="' . (count($months) + 2) . '"></td></tr>'; ?>
      <?= $spacer ?>
      <tr class="section"><td class="sticky">Konti</td><td></td><?php foreach ($months as $k): ?><td class="num"><?= h(k_label($k)) ?></td><?php endforeach; ?><td></td></tr>
      <?php foreach ($D['konti'] as $kd): if (!$kd['Aktiv']) continue; ?>
        <tr><td class="sticky desc" data-konto="<?= (int)$kd['ID'] ?>"><?= h($kd['Beskrivelse']) ?></td><td></td>
          <?php foreach ($months as $k): $r = $D['kp'][(int)$kd['ID']][$k] ?? null; ?>
            <td class="num<?= cls_neg($r['efter'] ?? 0) ?>"><?= $r ? kr($r['efter']) : '' ?></td>
          <?php endforeach; ?><td></td></tr>
      <?php endforeach; ?>

      <?= $spacer ?>
      <tr class="section"><td class="sticky">Afstemning</td><td></td><?php foreach ($months as $k): ?><td class="num"><?= h(k_label($k)) ?></td><?php endforeach; ?><td></td></tr>
      <?php
      $afRow = function (string $label, string $key, string $cls = '') use ($months, $D) { ?>
        <tr class="<?= $cls ?>"><td class="sticky"><?= h($label) ?></td><td></td>
          <?php foreach ($months as $k): $val = $D['afst'][$k][$key]; $tom = $D['afst'][$k]['saldoEfterKonti'] === null && !$val; ?><td class="num<?= cls_neg($val) ?>"><?= $tom ? '' : money($val) ?></td><?php endforeach; ?><td></td></tr>
      <?php };
      $afRow('Saldo før konti', 'saldoFoerKonti');
      $afRow('Konti total', 'kontiTotal');
      $afRow('Saldo efter konti', 'saldoEfterKonti', 'strong');
      ?>
      <?= $spacer ?>
        <tr class="aktuel"><td class="sticky">Aktuel banksaldo</td><td></td>
          <?php foreach ($months as $k): ?><?= edit_cell('data-saldo="Saldo" data-k="' . $k . '" data-label="Aktuel banksaldo ' . h(k_label($k)) . '"', $D['afst'][$k]['aktuel'], ' soft') ?><?php endforeach; ?><td></td></tr>
      <?php $afRow('Manglende poster', 'manglende'); ?>
        <tr class="sum"><td class="sticky">Balance</td><td></td>
          <?php foreach ($months as $k): $val = $D['afst'][$k]['balance']; ?><td class="num<?= cls_neg($val) ?>"><?= $val === null ? '' : kr($val) ?></td><?php endforeach; ?><td></td></tr>
    </tbody>
  </table>
  </div>
<?php endif; ?>

<?php if ($page === 3): ?>
  <p class="hint">Tryk på Indsat eller Forbrug for at ændre beløbet. Tryk på kontoens navn for at ændre navn og månedlig indbetaling (opsparing).</p>
  <?php foreach ($D['konti'] as $kd): $id = (int)$kd['ID']; $first = $D['kp'][$id][$months[0]] ?? null; ?>
    <section class="card konto<?= $kd['Aktiv'] ? '' : ' inaktiv' ?>">
      <div class="scroll">
      <table class="grid fast" style="width: calc(var(--col-navn) + <?= count($months) + 1 ?> * var(--col))">
        <thead><tr>
          <th class="sticky desc konto-navn" data-konto="<?= $id ?>"><?= h($kd['Beskrivelse']) ?></th><th class="num"></th>
          <?php foreach ($months as $k): ?><th class="num<?= $k === $k0 ? ' cur' : ($k < $kNu ? ' past' : '') ?>"><?= h(k_label($k)) ?></th><?php endforeach; ?>
        </tr></thead>
        <tbody>
          <?php foreach ([['Opsparing', 'FastIndsat'], ['Indsat', 'Indsat'], ['Forbrug', 'Forbrug']] as [$label, $felt]): ?>
            <tr><td class="sticky"><?= $label ?></td>
              <?php if ($felt === 'FastIndsat'): ?><td class="num edit-def desc" data-konto="<?= $id ?>"><?= kr((int)$kd['MdIndbetaling']) ?></td><?php else: ?><td></td><?php endif; ?>
              <?php foreach ($months as $k): $r = $D['kp'][$id][$k] ?? null; ?>
                <?php if (!$r): ?><td></td>
                <?php elseif ($felt === 'FastIndsat'): /* opsparingen styres af den månedlige indbetaling og kan ikke rettes her */ ?><td class="num<?= $k < $kNu ? ' past' : '' ?>"><?= kr((int)$r[$felt]) ?></td>
                <?php else: ?><?= edit_cell('data-kp="' . (int)$r['ID'] . '" data-felt="' . $felt . '" data-label="' . h($kd['Beskrivelse']) . ': ' . strtolower($label) . ' ' . h(k_label($k)) . '"', (int)$r[$felt], $k < $kNu ? ' past' : '') ?>
                <?php endif; ?>
              <?php endforeach; ?>
            </tr>
          <?php endforeach; ?>
          <tr class="sum"><td class="sticky">Herefter saldo</td>
            <td class="num<?= cls_neg($first ? (int)$first['SaldoFoer'] : 0) ?>" title="Saldo før <?= h(k_label($months[0])) ?>"><?= $first ? kr((int)$first['SaldoFoer']) : '' ?></td>
            <?php foreach ($months as $k): $r = $D['kp'][$id][$k] ?? null; ?><td class="num<?= cls_neg($r['efter'] ?? 0) ?>"><?= $r ? kr($r['efter']) : '' ?></td><?php endforeach; ?>
          </tr>
        </tbody>
      </table>
      </div>
    </section>
  <?php endforeach; ?>
<?php endif; ?>
<?php if ($page === 4):
    // Kurvedata: én værdi pr. måned (null = ingen data). Fremskrivning ud over 12 måneder sker i trends.js.
    $serier = [
        ['id' => 'sek', 'navn' => 'Saldo efter konti', 'note' => 'Den samlede saldo, der skal stå på kontoen',
         'v' => array_map(fn($k) => $D['afst'][$k]['saldoEfterKonti'], $months)],
    ];
    foreach ($D['konti'] as $kd) {
        if (!$kd['Aktiv']) continue;
        $id = (int)$kd['ID'];
        $serier[] = ['id' => 'k' . $id, 'navn' => $kd['Beskrivelse'], 'note' => 'Konto: saldo efter måneden',
            'v' => array_map(fn($k) => isset($D['kp'][$id][$k]) ? $D['kp'][$id][$k]['efter'] : null, $months)];
    }
    $trend = ['k0' => $k0, 'months' => array_map(fn($k) => ['k' => $k, 'label' => k_label($k)], $months), 'serier' => $serier];
?>
  <div class="toolbar trend-controls">
    <div class="seg" role="group" aria-label="Måneder tilbage">
      <span class="seg-label">Tilbage:</span>
      <?php foreach ([12, 24] as $tt): ?><a href="?P=4&amp;t=<?= $tt ?>" data-keep class="<?= $tt === $tilbage ? 'active' : '' ?>"><?= $tt ?> md</a><?php endforeach; ?>
    </div>
    <div class="seg" role="group" aria-label="Måneder frem">
      <span class="seg-label">Frem:</span>
      <?php foreach ([12, 24, 36, 60] as $ff): ?><button type="button" data-frem="<?= $ff ?>"><?= $ff ?> md</button><?php endforeach; ?>
    </div>
    <label class="check basis">Tilvækst ud over 12 md. baseret på
      <select data-basis>
        <option value="frem">de kommende 12 måneder</option>
        <option value="begge">±12 måneder fra nu</option>
      </select>
    </label>
  </div>
  <p class="hint">Fuld linje: registrerede og budgetterede tal. Stiplet linje: fremskrivning med den gennemsnitlige tilvækst pr. måned (lineær tendens). Den lodrette streg er den aktuelle måned.</p>
  <script type="application/json" id="trenddata"><?= json_encode($trend, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
  <div class="charts" id="charts"></div>
<?php endif; ?>
<?php if ($page === 5): ?>
<?php if (!has_table('Prep')): ?>
  <p class="hint">Tabellen til varer er ikke sat op. Tilføj <code>'Prep' => 'tabelnavn'</code> under <code>'tables'</code> i config.php.</p>
<?php else:
    $st = db()->prepare('SELECT * FROM ' . t('Prep') . ' WHERE BudgetNr = ? ORDER BY Udloebsdato IS NULL, Udloebsdato, Kategori, Vare');
    $st->execute([budget_nr()]);
    $prep = $st->fetchAll();
    $st = db()->prepare('SELECT DISTINCT Kategori FROM ' . t('Prep') . " WHERE BudgetNr = ? AND Kategori <> '' ORDER BY Kategori");
    $st->execute([budget_nr()]);
    $kategorier = $st->fetchAll(PDO::FETCH_COLUMN);
    $idag = new DateTimeImmutable('today', new DateTimeZone('Europe/Copenhagen'));
    $snart = $idag->modify('+2 months');
    $antalUdloebet = $antalSnart = 0;
    $rows = [];
    foreach ($prep as $r) {
        $dato = $r['Udloebsdato'] ? new DateTimeImmutable($r['Udloebsdato']) : null;
        $status = 'ok';
        if ($dato && $dato < $idag) $status = 'udloebet';
        elseif ($dato && $dato <= $snart) $status = 'snart';
        if ($r['Aktiv']) { if ($status === 'udloebet') $antalUdloebet++; if ($status === 'snart') $antalSnart++; }
        $dage = $dato ? (int)$idag->diff($dato)->format('%r%a') : null;
        $rows[] = $r + ['status' => $status, 'dage' => $dage, 'visDato' => $dato ? $dato->format('d.m.Y') : ''];
    }
    $prepJs = array_map(fn($r) => ['id' => (int)$r['ID'], 'kategori' => $r['Kategori'], 'vare' => $r['Vare'], 'antal' => (int)$r['Antal'],
        'udloeb' => (string)$r['Udloebsdato'], 'aktiv' => (bool)$r['Aktiv']], $prep);
?>
  <script type="application/json" id="prepdata"><?= json_encode(['varer' => $prepJs, 'kategorier' => $kategorier], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
  <div class="toolbar">
    <button class="btn primary" data-ny-prep>Tilføj vare</button>
    <input type="search" class="search" placeholder="Søg vare…" data-persist="prep-sog" data-prep-filter aria-label="Søg vare">
    <select data-persist="prep-kat" data-prep-filter aria-label="Kategori">
      <option value="">Alle kategorier</option>
      <?php foreach ($kategorier as $kat): ?><option value="<?= h($kat) ?>"><?= h($kat) ?></option><?php endforeach; ?>
    </select>
    <select data-persist="prep-status" data-prep-filter aria-label="Status">
      <option value="">Alle statusser</option>
      <option value="udloebet">Udløbet</option>
      <option value="snart">Udløber inden 2 måneder</option>
      <option value="ok">OK</option>
      <option value="ingen">Ingen udløbsdato</option>
    </select>
    <label class="check"><input type="checkbox" data-persist="prep-alle" data-prep-filter> Vis inaktive</label>
    <button type="button" class="btn" data-prep-nulstil>Nulstil</button>
  </div>
  <p class="hint">
    <?php if ($antalUdloebet): ?><span class="badge udloebet">⚠ <?= $antalUdloebet ?> udløbet</span><?php endif; ?>
    <?php if ($antalSnart): ?><span class="badge snart">⏳ <?= $antalSnart ?> udløber inden 2 måneder</span><?php endif; ?>
    Tryk på en vare for at rette eller slette den.
  </p>
  <div class="scroll">
  <table class="grid prep">
    <thead><tr>
      <th class="sticky" data-sort-col="vare"><button type="button" class="sort" data-sort="vare">Vare</button></th>
      <th data-sort-col="kat"><button type="button" class="sort" data-sort="kat">Kategori</button></th>
      <th class="num" data-sort-col="antal"><button type="button" class="sort" data-sort="antal">Antal</button></th>
      <th class="num" data-sort-col="dato"><button type="button" class="sort" data-sort="dato">Udløbsdato</button></th>
      <th data-sort-col="status"><button type="button" class="sort" data-sort="status">Status</button></th>
    </tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr class="prep-row <?= h($r['status']) ?><?= $r['Aktiv'] ? '' : ' inaktiv' ?>" data-kat="<?= h($r['Kategori']) ?>" data-sog="<?= h(mb_strtolower($r['Vare'] . ' ' . $r['Kategori'])) ?>" data-aktiv="<?= $r['Aktiv'] ? 1 : 0 ?>" data-vare="<?= h(mb_strtolower($r['Vare'])) ?>" data-antal="<?= (int)$r['Antal'] ?>" data-dato="<?= h((string)$r['Udloebsdato']) ?>" data-status="<?= $r['visDato'] === '' ? 'ingen' : h($r['status']) ?>"<?= $r['Aktiv'] ? '' : ' hidden' ?>>
        <td class="sticky desc" data-prep="<?= (int)$r['ID'] ?>"><?= h($r['Vare']) ?></td>
        <td class="cell"><?= h($r['Kategori']) ?></td>
        <td class="cell num"><?= (int)$r['Antal'] ?></td>
        <td class="cell num"><?= h($r['visDato']) ?></td>
        <td class="cell status"><?php
            if (!$r['Aktiv']) echo 'Inaktiv';
            elseif ($r['status'] === 'udloebet') echo '⚠ Udløbet for ' . abs($r['dage']) . ' dage siden';
            elseif ($r['status'] === 'snart') echo '⏳ Udløber om ' . $r['dage'] . ($r['dage'] === 1 ? ' dag' : ' dage');
            elseif ($r['visDato'] === '') echo 'Ingen udløbsdato';
            else echo 'OK';
        ?></td>
      </tr>
    <?php endforeach; ?>
      <tr class="prep-empty" hidden><td class="sticky"></td><td class="cell" colspan="4">Ingen varer matcher.</td></tr>
    </tbody>
  </table>
  </div>
<?php endif; ?>
<?php endif; ?>

<?php if ($page === 6):
    // Bank: saldo og posteringer via Enable Banking (se lib/bank.php og bank.php)
    $ebc = eb_config();
    $ebState = $ebc ? eb_load('bank.json') : [];
    $okMsg = (string)($_GET['ok'] ?? '');
    $fejlMsg = (string)($_GET['fejl'] ?? '');
    $redirectUrl = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? '') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/') . '/bank.php';
    $kr2 = fn(float $v) => number_format($v, 2, ',', '.');
?>
  <?php if ($okMsg !== ''): ?><p class="bank-msg ok"><?= h($okMsg) ?></p><?php endif; ?>
  <?php if ($fejlMsg !== ''): ?><p class="bank-msg fejl">⚠ <?= h($fejlMsg) ?></p><?php endif; ?>

  <?php if (!$ebc): ?>
    <section class="card bank-info">
      <h2>Bankforbindelse er ikke sat op</h2>
      <p>Tilføj følgende under de andre indstillinger i <code>config.php</code> på serveren:</p>
      <pre>'enablebanking' => [
    'app_id'   => '&lt;Application ID&gt;',
    'key_file' => 'Cert/&lt;Application ID&gt;.pem',
],</pre>
      <p>Redirect-URL i applikationen hos Enable Banking: <code><?= h($redirectUrl) ?></code></p>
    </section>

  <?php elseif (empty($ebState['session_id'])): ?>
    <section class="card bank-info">
      <h2>Forbind til <?= h($ebc['bank']) ?></h2>
      <p>Du sendes videre til banken og godkender med MitID. Bagefter vender du tilbage hertil, og saldo og posteringer vises her.</p>
      <form method="post" action="bank.php"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="do" value="start">
        <button class="btn primary">Forbind til <?= h($ebc['bank']) ?></button></form>
      <p class="small">Kræver at applikationen hos Enable Banking er aktiveret med "Activate by linking accounts", og at redirect-URL'en er <code><?= h($redirectUrl) ?></code>.</p>
    </section>

  <?php else:
    $ov = eb_overview();
    $gyldig = !empty($ebState['gyldig_til']) ? strtotime($ebState['gyldig_til']) : null;
    $dageTilbage = $gyldig ? (int)floor(($gyldig - time()) / 86400) : null;
  ?>
    <div class="toolbar bank-bar">
      <form method="post" action="bank.php"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="do" value="opdater"><button class="btn primary">Opdater</button></form>
      <span class="small">
        <?= h(($ebState['bank'] ?? '') ?: $ebc['bank']) ?>
        <?php if (!empty($ov['hentet'])): ?> · hentet <?= h(date('d.m.Y H:i', strtotime($ov['hentet']))) ?> (hentes automatisk hver morgen efter kl. <?= EB_REFRESH_HOUR ?>)<?php endif; ?>
        <?php if ($gyldig): ?> · samtykke gyldigt til <?= h(date('d.m.Y', $gyldig)) ?><?php if ($dageTilbage !== null && $dageTilbage <= 14): ?> <b class="warn">(<?= max(0, $dageTilbage) ?> dage tilbage)</b><?php endif; ?><?php endif; ?>
      </span>
      <span class="spacer"></span>
      <form method="post" action="bank.php"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="do" value="start"><button class="btn">Forny forbindelse</button></form>
      <form method="post" action="bank.php" data-bekraeft="Afbryd forbindelsen til banken?"><input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>"><input type="hidden" name="do" value="afbryd"><button class="btn danger">Afbryd</button></form>
    </div>
    <?php if ($st = eb_status()): ?>
      <p class="bank-status <?= h($st['niveau']) ?>"><span class="prik"></span><b><?= h($st['kort']) ?></b> <?= h($st['tekst']) ?></p>
    <?php endif; ?>
    <?php if (!empty($ov['fejl'])): ?>
      <details class="bank-msg fejl small"><summary>Teknisk fejlbesked</summary><?= h($ov['fejl']) ?></details>
    <?php endif; ?>
    <?php if (!empty($ov['uden_psu'])): ?><p class="bank-msg">ℹ Banken afviste kaldene, når din IP-adresse (<?= h($ov['uden_psu']) ?>) blev sendt med, men accepterede dem uden.</p><?php endif; ?>

    <?php
    // Dine navne og rækkefølge (tabellen BankKonto), ellers bankens rækkefølge og navne
    $bankTabeller = bank_tables_ok();
    $ov['konti'] = $bankTabeller ? bankkonti_sorter($ov['konti']) : array_map(fn($k) => $k + ['visnavn' => $k['navn'], 'budgetkonto' => false], $ov['konti']);
    ?>
    <?php if ($bankTabeller && $ov['konti']): ?>
      <details class="card bank-indst"<?= budgetkonto_nr() === null ? ' open' : '' ?>>
        <summary><h2>Kontoindstillinger</h2></summary>
        <?php if (budgetkonto_nr() === null): ?><p class="small">Vælg hvilken konto der er budgetkontoen. Den bruges til "Aktuel banksaldo" og til at genkende betalte budgetposter.</p><?php endif; ?>
        <form data-bankkonti>
          <div class="scroll">
          <table class="kv bank-indst-tabel">
            <?php $kkOk = kk_ok(); $kkMeta = $kkOk ? bankkonti_meta() : []; ?>
            <thead><tr><th>Kontonummer</th><th>Bankens navn</th><th>Dit navn</th><th>Rækkefølge</th><th>Budgetkonto</th><?php if ($kkOk): ?><th title="Køb samles fra skæringsdag til skæringsdag og trækkes samlet">Kreditkort</th><th>Skæringsdag</th><th>Trækdag</th><th title="Tekst, som indbetalingen til kortet indeholder. Flere adskilles med ;. Indbetalinger, der nævner en af dine andre konti eller har præcis periodens beløb, genkendes også automatisk.">Søgetekst for indbetaling</th><?php endif; ?></tr></thead>
            <tbody>
            <?php foreach ($ov['konti'] as $i => $k): ?>
              <tr data-nr="<?= h($k['nummer']) ?>">
                <td><?= h($k['nummer']) ?></td>
                <td><?= h($k['navn']) ?></td>
                <td><input name="navn" maxlength="50" value="<?= h($k['visnavn'] !== $k['navn'] ? $k['visnavn'] : '') ?>" placeholder="<?= h($k['navn']) ?>"></td>
                <td><input name="orden" type="number" step="1" value="<?= ($i + 1) * 10 ?>" class="orden"></td>
                <td class="center"><input type="radio" name="budget" value="<?= h($k['nummer']) ?>"<?= $k['budgetkonto'] ? ' checked' : '' ?> aria-label="Budgetkonto"></td>
                <?php if ($kkOk): $km = $kkMeta[$k['nummer']] ?? []; ?>
                <td class="center"><input type="checkbox" name="kreditkort"<?= !empty($km['Kreditkort']) ? ' checked' : '' ?> aria-label="Kreditkort"></td>
                <td><input name="skaering" type="number" min="1" max="31" value="<?= (int)($km['Skaeringsdag'] ?? 20) ?>" class="orden"></td>
                <td><input name="traek" type="number" min="1" max="31" value="<?= (int)($km['Traekdag'] ?? 1) ?>" class="orden"></td>
                <td><input name="traektekst" maxlength="100" value="<?= h($km['TraekTekst'] ?? '') ?>" placeholder="valgfri"></td>
                <?php endif; ?>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
          </div>
          <button class="btn primary">Gem kontoindstillinger</button>
        </form>
      </details>
    <?php endif; ?>

    <?php
    // Kreditkort: hvad trækkes de kommende måneder (lib/kreditkort.php)
    $kkKonti = kk_konti();
    $kkDato = fn(string $d) => (int)substr($d, 8, 2) . '.' . (int)substr($d, 5, 2) . '.';
    $kkMd = ['', 'jan', 'feb', 'mar', 'apr', 'maj', 'jun', 'jul', 'aug', 'sep', 'okt', 'nov', 'dec'];
    $kkLang = fn(string $d) => (int)substr($d, 8, 2) . '. ' . $kkMd[(int)substr($d, 5, 2)] . ' ' . substr($d, 0, 4);
    $kkStatus = ['fremtid' => 'Ikke begyndt endnu', 'aaben' => 'Åben – flere køb kan komme til', 'lukket' => 'Lukket – beløbet ligger fast',
        'trukket' => 'Trukket', 'ukendt' => 'Trækket er ikke fundet'];
    foreach ($ov['konti'] as $k):
        if (!isset($kkKonti[$k['nummer']])) continue;
        $egne = array_values(array_filter(array_column($ov['konti'], 'nummer'), fn($n) => $n !== $k['nummer']));
        $res = array_values(array_filter($k['poster'] ?? [], fn($t) => ($t['status'] ?? '') === 'PDNG'));
        $kk = kk_data($kkKonti[$k['nummer']], $res, $egne);
        $kkRaekke = function (array $per, bool $kommende) use ($kr2, $kkDato, $kkLang, $kkStatus) { ?>
          <details class="kk-periode <?= h($per['status']) ?>">
            <summary>
              <?php $betDato = $per['betalinger'][0]['dato'] ?? null; ?>
              <span class="kk-traek">
                <?php if ($betDato): ?>Trukket <b><?= h($kkLang($betDato)) ?></b>
                <?php else: ?><?= $kommende ? 'Trækkes' : 'Forventet' ?> <b><?= h($kkLang($per['bankdag'])) ?></b><?php if ($per['bankdag'] !== $per['traek']): ?><span class="small" title="Trækdagen <?= h($kkLang($per['traek'])) ?> er ikke en bankdag (<?= h($per['lukket_grund']) ?>), så trækket sker normalt næste bankdag"> (<?= h($kkDato($per['traek'])) ?> er <?= h($per['lukket_grund']) ?>)</span><?php endif; ?><?php endif; ?>
              </span>
              <span class="kk-per small">Køb <?= h($kkDato($per['start'])) ?>–<?= h($kkDato($per['slut'])) ?></span>
              <span class="kk-sum"><b><?= $kr2($per['sum'] + $per['reserveret']) ?></b> kr.</span>
              <span class="kk-info small">
                <?= h($kkStatus[$per['status']]) ?>
                <?php if ($per['reserveret'] != 0): ?> · heraf reserveret <?= $kr2($per['reserveret']) ?><?php endif; ?>
                <?php if ($per['trukket'] !== null): ?> · trukket <?= $kr2($per['trukket']) ?><?php if (abs($per['trukket'] - $per['sum']) >= 1): ?> <b class="warn">(forskel <?= $kr2($per['trukket'] - $per['sum']) ?>)</b><?php endif; ?><?php endif; ?>
                · <?= count($per['poster']) ?> poster
              </span>
            </summary>
            <?php if ($per['poster'] || $per['betalinger']): ?>
            <div class="scroll"><table class="kv kk-poster">
              <?php foreach ($per['poster'] as $p): ?>
                <tr<?= $p['reserveret'] ? ' class="res"' : '' ?>><td><?= h($kkDato($p['dato'])) ?></td><td><?= h($p['tekst']) ?><?= $p['reserveret'] ? ' <span class="small">(reserveret)</span>' : '' ?></td><td class="num<?= $p['beloeb'] < 0 ? '' : ' pos' ?>"><?= $kr2(-$p['beloeb']) ?></td></tr>
              <?php endforeach; ?>
              <?php foreach ($per['betalinger'] as $p): ?>
                <tr class="betaling"><td><?= h($kkDato($p['dato'])) ?></td><td>Indbetaling: <?= h($p['tekst']) ?></td><td class="num"><?= $kr2($p['beloeb']) ?></td></tr>
              <?php endforeach; ?>
            </table></div>
            <?php else: ?><p class="small">Ingen poster endnu.</p><?php endif; ?>
          </details>
        <?php }; ?>
      <section class="card kreditkort">
        <h2><?= h($k['visnavn']) ?> – kommende træk</h2>
        <?php foreach ($kk['kommende'] as $per) $kkRaekke($per, true); ?>
        <?php if ($kk['tidligere']): ?>
          <details class="kk-tidligere"><summary class="small">Tidligere perioder</summary>
            <?php foreach ($kk['tidligere'] as $per) $kkRaekke($per, false); ?>
          </details>
        <?php endif; ?>
        <p class="small">Beløbet er køb minus tilbageførsler i perioden, inkl. reserverede beløb. Tryk på en periode for at se posterne.</p>
      </section>
    <?php endforeach; ?>

    <?php foreach ($ov['konti'] as $k): $main = eb_main_balance($k['saldi']); ?>
      <section class="card bank-konto">
        <div class="bank-head">
          <div><h2><?= h($k['visnavn']) ?><?php if ($k['budgetkonto']): ?> <span class="tag-budget">Budgetkonto</span><?php endif; ?></h2><span class="small"><?= h($k['nummer']) ?><?= $k['visnavn'] !== $k['navn'] ? ' · ' . h($k['navn']) : '' ?></span></div>
          <?php if ($main): ?><div class="bank-saldo"><span class="small"><?= h($main['navn'] ?: 'Saldo') ?></span><b class="<?= $main['beloeb'] < 0 ? 'neg' : '' ?>"><?= $kr2($main['beloeb']) ?> <?= h($k['valuta']) ?></b></div><?php endif; ?>
        </div>
        <?php if (count($k['saldi']) > 1): ?>
          <p class="small bank-saldi"><?php foreach ($k['saldi'] as $sl): ?><span><?= h($sl['navn'] ?: $sl['type']) ?>: <?= $kr2($sl['beloeb']) ?></span><?php endforeach; ?></p>
        <?php endif; ?>
        <?php /* Posteringer vises først, når man åbner dem. Filtrering og summer sker i app.js. */ ?>
        <details class="bank-poster-box">
          <summary class="btn">Vis posteringer</summary>
          <div class="bank-filter" role="search">
            <input type="search" class="search" data-bf="sog" placeholder="Søg tekst…" aria-label="Søg i posteringer">
            <select data-bf="periode" aria-label="Periode">
              <option value="30" selected>Seneste måned (30 dage)</option>
              <option value="denne">Denne måned</option>
              <option value="forrige">Forrige måned</option>
              <option value="90">Seneste <?= EB_TX_DAYS ?> dage</option>
              <option value="alle">Alle hentede</option>
            </select>
            <select data-bf="retning" aria-label="Ind eller ud">
              <option value="">Ind og ud</option>
              <option value="ind">Kun indbetalinger</option>
              <option value="ud">Kun udbetalinger</option>
            </select>
            <label class="check"><input type="checkbox" data-bf="reserveret" checked> Reserverede</label>
            <button type="button" class="btn" data-bf-nulstil>Nulstil</button>
          </div>
          <p class="bank-sum small" aria-live="polite"></p>
          <div class="scroll">
          <table class="grid bank-poster">
            <?php
            // Type-kolonnen vises kun, hvis banken udfylder transaktionstypen for mindst én postering
            $harType = (bool)array_filter($k['poster'], fn($t) => ($t['type'] ?? '') !== '');
            $antalKol = $harType ? 5 : 4;
            ?>
            <thead><tr><th class="sticky">Dato</th><th>Tekst</th><th>Modpart</th><?php if ($harType): ?><th>Type</th><?php endif; ?><th class="num">Beløb</th><th class="num">Saldo</th></tr></thead>
            <tbody>
            <?php foreach (eb_sorter_poster($k['poster']) as $t):
                $raaJson = isset($t['raa']) ? json_encode($t['raa'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '';
            ?>
              <tr class="bank-row<?= $t['status'] === 'PDNG' ? ' reserveret' : '' ?>" data-dato="<?= h($t['dato']) ?>" data-beloeb="<?= h((string)$t['beloeb']) ?>"
                  data-sog="<?= h(mb_strtolower($t['tekst'] . ' ' . $t['modpart'] . ' ' . ($t['type'] ?? ''))) ?>" data-res="<?= $t['status'] === 'PDNG' ? 1 : 0 ?>"
                  data-raw="<?= h($raaJson) ?>" title="Tryk for at se alle oplysninger om posteringen">
                <td class="sticky"><?= $t['dato'] ? h(date('d.m.Y', strtotime($t['dato']))) : '' ?></td>
                <td class="cell tekst"><?= h($t['tekst']) ?><?= $t['status'] === 'PDNG' ? ' <span class="small">(reserveret)</span>' : '' ?></td>
                <td class="cell modpart"><?= h($t['modpart']) ?></td>
                <?php if ($harType): ?><td class="cell type"><?= h($t['type'] ?? '') ?></td><?php endif; ?>
                <td class="cell num<?= $t['beloeb'] < 0 ? ' neg' : '' ?>"><?= $kr2($t['beloeb']) ?></td>
                <td class="cell num"><?= $t['saldo'] !== null ? $kr2($t['saldo']) : '' ?></td>
              </tr>
            <?php endforeach; ?>
              <tr class="bank-empty" hidden><td class="sticky"></td><td class="cell" colspan="<?= $antalKol ?>">Ingen posteringer matcher.</td></tr>
            </tbody>
          </table>
          </div>
        </details>
        <?php
        // Alle rå oplysninger fra banken om kontoen, fx for at se om logiske underkonti er med
        $raa = [
            'Konto ved forbindelsen' => $k['raa'] ?? 'Ikke gemt – tryk "Forny forbindelse" for at hente dem',
            'Kontodetaljer (/details)' => $k['detaljer'] ?? 'Hentes ved næste opdatering',
            'Saldi (/balances)' => $k['raa_saldi'] ?? 'Hentes ved næste opdatering',
        ];
        ?>
        <details class="bank-raw">
          <summary class="btn">Vis detaljer</summary>
          <pre><?= h(json_encode($raa, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre>
        </details>
      </section>
    <?php endforeach; ?>
  <?php endif; ?>
<?php endif; ?>

<?php if ($page === 7):
    // Forbrug: udgifter pr. butik på en konto (fra de gemte bankposteringer)
    $fbKonti = bank_tables_ok() ? bankkonti_meta() : [];
    uasort($fbKonti, fn($a, $b) => (int)$a['Orden'] <=> (int)$b['Orden']);
    $fbKonto = (string)($_GET['konto'] ?? '');
    if (!isset($fbKonti[$fbKonto])) $fbKonto = budgetkonto_nr() ?? (string)(array_key_first($fbKonti) ?? '');
    $fbDage = (int)($_GET['per'] ?? 30);
    if (!isset(FORBRUG_PERIODER[$fbDage])) $fbDage = 30;
    $fbKr = fn(float $v) => number_format($v, 0, ',', '.');
?>
  <?php if (!bank_tables_ok()): ?>
    <p class="hint">Forbrugsanalysen bruger de gemte bankposteringer og kræver bank-tabellerne i config.php (se Bank).</p>
  <?php elseif (!$fbKonti): ?>
    <p class="hint">Der er endnu ingen bankkonti. Forbind til banken på Bank-siden og tryk Opdater.</p>
  <?php else:
    $fb = forbrug_data($fbKonto, $fbDage);
    $fbVis = ($_GET['vis'] ?? '') === 'kategori' ? 'kategori' : 'butik';
    $fbRegelOk = forbrug_regler_ok();
    $fbRegler = $fbRegelOk ? forbrug_regler() : [];
    $maxSum = $fb['butikker'] ? $fb['butikker'][0]['sum'] : 0;
    $maxKat = $fb['kategorier'] ? $fb['kategorier'][0]['sum'] : 0;
    $fbUrl = fn(array $p) => '?' . http_build_query(array_merge(['P' => 7, 'konto' => $fbKonto, 'per' => $fbDage, 'vis' => $fbVis], $p));
  ?>
    <datalist id="fbKatListe"><?php foreach (forbrug_kategorier() as $kat): ?><option value="<?= h($kat) ?>"><?php endforeach; ?></datalist>
    <div class="toolbar">
      <form method="get" class="fb-konto">
        <input type="hidden" name="P" value="7"><input type="hidden" name="per" value="<?= $fbDage ?>"><input type="hidden" name="vis" value="<?= $fbVis ?>">
        <label class="check">Konto
          <select name="konto" data-autosubmit>
            <?php foreach ($fbKonti as $nr => $m): $nr = (string)$nr; ?><option value="<?= h($nr) ?>"<?= $nr === $fbKonto ? ' selected' : '' ?>><?= h($m['Navn'] !== '' ? $m['Navn'] : $nr) ?></option><?php endforeach; ?>
          </select>
        </label>
      </form>
      <div class="seg" role="group" aria-label="Periode">
        <span class="seg-label">Periode:</span>
        <?php foreach (FORBRUG_PERIODER as $d => $navn): ?><a href="<?= h($fbUrl(['per' => $d])) ?>" class="<?= $d === $fbDage ? 'active' : '' ?>"><?= h($navn) ?></a><?php endforeach; ?>
      </div>
      <div class="seg" role="group" aria-label="Vis">
        <span class="seg-label">Vis:</span>
        <a href="<?= h($fbUrl(['vis' => 'butik'])) ?>" class="<?= $fbVis === 'butik' ? 'active' : '' ?>">Butikker</a>
        <a href="<?= h($fbUrl(['vis' => 'kategori'])) ?>" class="<?= $fbVis === 'kategori' ? 'active' : '' ?>">Kategorier</a>
      </div>
      <input type="search" class="search" placeholder="<?= $fbVis === 'kategori' ? 'Søg kategori…' : 'Søg butik eller kategori…' ?>" data-fb-sog aria-label="Søg">
    </div>
    <p class="hint">
      <?= h(date('d.m.Y', strtotime($fb['fra']))) ?>–<?= h(date('d.m.Y', strtotime($fb['til']))) ?>. Kun udgifter (bogførte). Tryk på en <?= $fbVis === 'kategori' ? 'kategori for at se butikkerne' : 'butik for at se købene' ?>.
      <?php if ($fb['foerste'] && $fb['foerste'] > $fb['fra']): ?><b>Der er kun gemt posteringer fra <?= h(date('d.m.Y', strtotime($fb['foerste']))) ?>.</b><?php endif; ?>
    </p>

    <div class="fb-tal">
      <div class="card"><span class="small">Forbrug i alt</span><b><?= $fbKr($fb['total']) ?> kr.</b></div>
      <div class="card"><span class="small">Køb</span><b><?= $fb['antal'] ?></b></div>
      <div class="card"><span class="small">Butikker</span><b><?= count($fb['butikker']) ?></b></div>
      <div class="card"><span class="small">Gns. pr. dag</span><b><?= $fbKr($fb['total'] / $fbDage) ?> kr.</b></div>
    </div>

    <?php if ($fbVis === 'kategori'): ?>
    <div class="scroll">
    <table class="grid fb-tabel">
      <thead><tr><th class="sticky">Kategori</th><th class="num">Køb</th><th class="num">Forbrug</th><th class="num">Andel</th><th class="num">Butikker</th></tr></thead>
      <tbody>
      <?php foreach ($fb['kategorier'] as $i => $kat): $andel = $fb['total'] > 0 ? $kat['sum'] / $fb['total'] * 100 : 0; ?>
        <tr class="fb-row<?= $kat['navn'] === FORBRUG_UKATEGORISERET ? ' ukat' : '' ?>" data-sog="<?= h(mb_strtolower($kat['navn'] . ' ' . implode(' ', array_keys($kat['butikker'])))) ?>" data-i="<?= $i ?>" title="Tryk for at se butikkerne">
          <td class="sticky"><?= h($kat['navn']) ?></td>
          <td class="cell num"><?= $kat['antal'] ?></td>
          <td class="cell num fb-bar" style="--w: <?= $maxKat > 0 ? round($kat['sum'] / $maxKat * 100, 1) : 0 ?>%"><span><?= $fbKr($kat['sum']) ?></span></td>
          <td class="cell num"><?= number_format($andel, 1, ',', '.') ?> %</td>
          <td class="cell num"><?= count($kat['butikker']) ?></td>
        </tr>
        <tr class="fb-detail" data-for="<?= $i ?>" hidden><td class="sticky"></td><td class="cell" colspan="4">
          <div class="fb-koeb-ramme"><table class="fb-koeb"><?php foreach ($kat['butikker'] as $bn => $bs): ?><tr><td><?= h($bn) ?></td><td class="num"><?= $fbKr($bs) ?></td></tr><?php endforeach; ?></table></div>
        </td></tr>
      <?php endforeach; ?>
      <?php if (!$fb['kategorier']): ?><tr><td class="sticky"></td><td class="cell" colspan="4">Ingen udgifter i perioden.</td></tr><?php endif; ?>
      <tr class="fb-empty" hidden><td class="sticky"></td><td class="cell" colspan="4">Ingen kategorier matcher søgningen.</td></tr>
      </tbody>
    </table>
    </div>
    <?php else: ?>
    <div class="scroll">
    <table class="grid fb-tabel">
      <thead><tr><th class="sticky">Butik</th><th>Kategori</th><th class="num">Køb</th><th class="num">Forbrug</th><th class="num">Andel</th><th class="num">Gns. pr. køb</th><?php if ($fbRegelOk): ?><th></th><?php endif; ?></tr></thead>
      <tbody>
      <?php $fbKol = $fbRegelOk ? 6 : 5; foreach ($fb['butikker'] as $i => $b): $andel = $fb['total'] > 0 ? $b['sum'] / $fb['total'] * 100 : 0; ?>
        <tr class="fb-row" data-sog="<?= h(mb_strtolower($b['navn'] . ' ' . $b['kategori'])) ?>" data-i="<?= $i ?>" data-tekster="<?= h(json_encode(array_slice(array_values(array_unique(array_column($b['poster'], 'tekst'))), 0, 12), JSON_UNESCAPED_UNICODE)) ?>" data-antal="<?= $b['antal'] ?>" title="Tryk for at se købene">
          <td class="sticky"><?= h($b['navn']) ?></td>
          <td class="cell fb-kat<?= $b['kategori'] === FORBRUG_UKATEGORISERET ? ' ukat' : '' ?>"><?= h($b['kategori']) ?></td>
          <td class="cell num"><?= $b['antal'] ?></td>
          <td class="cell num fb-bar" style="--w: <?= $maxSum > 0 ? round($b['sum'] / $maxSum * 100, 1) : 0 ?>%"><span><?= $fbKr($b['sum']) ?></span></td>
          <td class="cell num"><?= number_format($andel, 1, ',', '.') ?> %</td>
          <td class="cell num"><?= $fbKr($b['sum'] / $b['antal']) ?></td>
          <?php if ($fbRegelOk): ?>
            <td class="cell"><?php if ($b['regel']): ?><button type="button" class="btn sm" data-regel-ret="<?= (int)$b['regel'] ?>">Ret regel</button><?php else: ?><button type="button" class="btn sm" data-regel-ny="<?= h($b['navn']) ?>">+ Regel</button><?php endif; ?></td>
          <?php endif; ?>
        </tr>
        <tr class="fb-detail" data-for="<?= $i ?>" hidden><td class="sticky"></td><td class="cell" colspan="<?= $fbKol ?>">
          <div class="fb-koeb-ramme"><table class="fb-koeb"><?php foreach ($b['poster'] as $p): ?><tr><td><?= h(date('d.m.Y', strtotime($p['dato']))) ?></td><td><?= h($p['tekst']) ?></td><td class="num"><?= number_format($p['beloeb'], 2, ',', '.') ?></td></tr><?php endforeach; ?></table></div>
        </td></tr>
      <?php endforeach; ?>
      <?php if (!$fb['butikker']): ?><tr><td class="sticky"></td><td class="cell" colspan="<?= $fbKol ?>">Ingen udgifter i perioden.</td></tr><?php endif; ?>
      <tr class="fb-empty" hidden><td class="sticky"></td><td class="cell" colspan="<?= $fbKol ?>">Ingen butikker matcher søgningen.</td></tr>
      </tbody>
    </table>
    </div>
    <?php endif; ?>

    <?php if (!$fbRegelOk): ?>
      <p class="hint">Opret tabellen <code>ForbrugRegel</code> og tilføj den i config.php for at kunne samle butikker og lægge dem i kategorier.</p>
    <?php else: ?>
      <details class="card fb-regler">
        <summary><h2>Regler for butikker og kategorier (<?= count($fbRegler) ?>)</h2></summary>
        <p class="small">En postering, hvis tekst indeholder søgeteksten, tælles under butiksnavnet og kategorien. Store og små bogstaver er ligegyldige. Passer flere regler, bruges den med den længste søgetekst.</p>
        <button type="button" class="btn primary" data-regel-ny="">Ny regel</button>
        <?php if ($fbRegler): ?>
        <table class="kv fb-regel-tabel">
          <thead><tr><th>Søgetekst</th><th>Butik</th><th>Kategori</th></tr></thead>
          <tbody><?php foreach ($fbRegler as $r): ?>
            <tr data-regel-ret="<?= (int)$r['ID'] ?>" title="Tryk for at rette"><td><?= h($r['Moenster']) ?></td><td><?= h($r['Butik']) ?></td><td><?= h($r['Kategori']) ?></td></tr>
          <?php endforeach; ?></tbody>
        </table>
        <?php endif; ?>
      </details>
      <script type="application/json" id="fbRegler"><?= json_encode(array_map(fn($r) => ['id' => (int)$r['ID'], 'moenster' => $r['Moenster'], 'butik' => $r['Butik'], 'kategori' => $r['Kategori']], $fbRegler), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
      <dialog id="dlgRegel">
        <form method="dialog" class="dlg">
          <h3 data-title>Ny regel</h3>
          <label>Søgetekst (posteringens tekst skal indeholde)<span class="combo"><input name="moenster" maxlength="100" required autocomplete="off" placeholder="fx NETTO" role="combobox" aria-autocomplete="list" aria-expanded="false"><button type="button" class="combo-knap" tabindex="-1" aria-label="Vis forslag">▾</button><ul class="combo-liste" role="listbox" hidden></ul></span></label>
          <label>Butik (navnet købene samles under)<span class="combo"><input name="butik" maxlength="60" autocomplete="off" placeholder="fx Netto" role="combobox" aria-autocomplete="list" aria-expanded="false"><button type="button" class="combo-knap" tabindex="-1" aria-label="Vis forslag">▾</button><ul class="combo-liste" role="listbox" hidden></ul></span></label>
          <label>Kategori<span class="combo"><input name="kategori" maxlength="60" autocomplete="off" placeholder="fx Dagligvarer" role="combobox" aria-autocomplete="list" aria-expanded="false"><button type="button" class="combo-knap" tabindex="-1" aria-label="Vis forslag">▾</button><ul class="combo-liste" role="listbox" hidden></ul></span></label>
          <p class="hint" data-regel-preview></p>
          <p class="err" hidden></p>
          <div class="actions"><button value="slet" class="btn danger only-edit" formnovalidate>Slet</button><span class="spacer"></span><button value="cancel" class="btn" formnovalidate>Annullér</button><button value="ok" class="btn primary">Gem</button></div>
        </form>
      </dialog>
    <?php endif; ?>
  <?php endif; ?>
<?php endif; ?>
</main>

<!-- Ret et enkelt beløb -->
<dialog id="dlgAmount">
  <form method="dialog" class="dlg">
    <h3 data-title></h3>
    <label>Beløb (kr.)<input name="beloeb" inputmode="decimal" autocomplete="off" required></label>
    <div class="tillaeg" hidden>
      <label>Eller læg til (kr.)<input name="tillaeg" inputmode="decimal" autocomplete="off" placeholder="fx 250 eller 250+120"></label>
      <span class="hint" data-tillaeg-info></span>
    </div>
    <div class="bank-hent" hidden>
      <button type="button" class="btn" data-hent-saldo>Hent fra banken</button>
      <span class="hint" data-hent-info></span>
    </div>
    <p class="err" hidden></p>
    <div class="actions"><button value="cancel" class="btn" formnovalidate>Annullér</button><button value="ok" class="btn primary">Gem</button></div>
  </form>
</dialog>

<!-- Ret / opret budgetpost -->
<dialog id="dlgPost" class="wide">
  <form method="dialog" class="dlg">
    <h3 data-title>Ret post</h3>
    <div class="row">
      <label class="grow">Beskrivelse<input name="beskrivelse" maxlength="50" required></label>
      <label class="check"><input type="checkbox" name="aktiv"> Aktiv</label>
    </div>
    <div class="row">
      <label>Type<select name="type"><option value="post">Post</option><option value="header">Overskrift</option></select></label>
      <label class="grow">Placering<select name="efter"></select></label>
    </div>
    <p class="hint type-skift" hidden></p>
    <div class="only-post">
      <div class="row">
        <label>Frekvens<select name="frekvens">
          <option value="0">Ingen (beløb pr. måned)</option>
          <option value="1">Hver måned</option>
          <option value="2">Hver 2. måned</option>
          <option value="3">Hver 3. måned</option>
          <option value="6">Hver 6. måned</option>
          <option value="12">Årligt</option>
        </select></label>
        <label class="only-frek">Startmåned<select name="start">
          <?php foreach (MONTHS as $i => $m): ?><option value="<?= $i ?>"><?= $m ?></option><?php endforeach; ?>
        </select></label>
        <label class="only-frek">Beløb (kr.)<input name="frekbeloeb" inputmode="decimal" autocomplete="off"></label>
      </div>
      <div class="months" data-def></div>
      <p class="hint">Beløbene gælder både standardbudgettet og de næste 12 måneder (<?= h(k_label($kNu)) ?>–<?= h(k_label($kNu + 11)) ?>). Afstemte poster beholder deres afstemning.</p>
      <?php /* Bankposteringer: udfyldes af app.js via api.php?action=match_data */ ?>
      <div class="match" data-match hidden>
        <h4>Bankposteringer på budgetkontoen</h4>
        <p class="hint" data-match-info></p>
        <div class="match-hist" data-match-hist></div>
        <label class="check"><input type="checkbox" name="variabel"> Variabelt beløb – vis altid grøn, når der er genkendt en betaling i måneden</label>
        <div class="match-regler">
          <span class="hint">Genkendes på tekst, der indeholder:</span>
          <span data-match-regler></span>
          <input name="nyregel" placeholder="Tilføj tekst…" autocomplete="off"><button type="button" class="btn" data-regel-tilfoej>Tilføj</button>
        </div>
        <div class="match-filter">
          <input type="search" name="matchsog" placeholder="Søg i posteringer…" autocomplete="off">
          <label class="check"><input type="checkbox" name="matchalle"> Vis også posteringer, der hører til andre poster</label>
        </div>
        <div class="match-liste" data-match-liste></div>
      </div>
    </div>
    <p class="err" hidden></p>
    <div class="actions"><button value="cancel" class="btn" formnovalidate>Annullér</button><button value="ok" class="btn primary">Gem</button></div>
  </form>
</dialog>

<!-- Tilføj / ret vare -->
<dialog id="dlgPrep">
  <form method="dialog" class="dlg">
    <h3 data-title>Ret vare</h3>
    <label>Kategori<select name="kategori"></select></label>
    <label class="ny-kat" hidden>Ny kategori<input name="nykategori" maxlength="100" autocomplete="off"></label>
    <label>Vare<input name="vare" maxlength="200" required autocomplete="off"></label>
    <div class="row">
      <label>Antal<input name="antal" type="number" min="0" step="1" inputmode="numeric" required></label>
      <label>Udløbsdato<input name="udloeb" type="date"></label>
    </div>
    <label class="check"><input type="checkbox" name="aktiv"> Aktiv</label>
    <p class="err" hidden></p>
    <div class="actions"><button value="slet" class="btn danger only-edit" formnovalidate>Slet</button><span class="spacer"></span><button value="cancel" class="btn" formnovalidate>Annullér</button><button value="ok" class="btn primary">Gem</button></div>
  </form>
</dialog>

<!-- Ret / opret konto -->
<dialog id="dlgKonto">
  <form method="dialog" class="dlg">
    <h3 data-title>Ret konto</h3>
    <label>Navn<input name="beskrivelse" maxlength="50" required></label>
    <label>Månedlig indbetaling (kr.)<input name="md" inputmode="decimal" autocomplete="off"></label>
    <label class="check only-edit"><input type="checkbox" name="opdater_fremtid" checked> Ret også opsparingen i <?= h(k_label($kNu)) ?> og frem</label>
    <label>Saldo før <?= h(k_label($kNu)) ?> (kr.)<input name="startsaldo" inputmode="decimal" autocomplete="off"></label>
    <label class="check"><input type="checkbox" name="aktiv"> Aktiv</label>
    <p class="err" hidden></p>
    <div class="actions"><button value="cancel" class="btn" formnovalidate>Annullér</button><button value="ok" class="btn primary">Gem</button></div>
  </form>
</dialog>

<div id="toast" role="status" aria-live="polite"></div>
<script src="assets/app.js?v=<?= h($v) ?>"></script>
<?php if ($page === 4): ?><script src="assets/trends.js?v=<?= h($v) ?>"></script><?php endif; ?>
</body>
</html>
