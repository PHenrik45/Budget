<?php
declare(strict_types=1);
require __DIR__ . '/lib/app.php';
require __DIR__ . '/lib/model.php';
require __DIR__ . '/lib/bank.php';
require __DIR__ . '/lib/match.php';
require __DIR__ . '/lib/forbrug.php';
require __DIR__ . '/lib/kreditkort.php';

header('X-Content-Type-Options: nosniff');
require_access();
start_session();

function out(array $data = ['ok' => true]): never
{
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function fail(string $msg, int $code = 400): never
{
    fatal($msg, $code);
}

function amount($v): int
{
    if (is_int($v)) return $v;
    $s = str_replace([' ', "\u{00A0}"], '', trim((string)$v));
    if ($s === '' || $s === '-') return 0;
    if (str_contains($s, ',')) {
        $s = str_replace(['.', ','], ['', '.'], $s);            // 1.234,50
    } elseif (preg_match('/^-?\d{1,3}(\.\d{3})+$/', $s)) {
        $s = str_replace('.', '', $s);                          // 30.000
    }
    if (!is_numeric($s)) fail('Ugyldigt beløb: ' . $v);
    $n = (int)round((float)$s);
    if (abs($n) > 2_000_000_000) fail('Beløbet er for stort');
    return $n;
}

function name($v): string
{
    $s = trim((string)$v);
    if ($s === '') fail('Beskrivelsen mangler');
    return mb_substr($s, 0, 50);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Kun POST', 405);
if (!hash_equals($_SESSION['csrf'], (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) fail('Sessionen er udløbet – genindlæs siden.', 403);
$in = json_decode(file_get_contents('php://input') ?: '{}', true);
if (!is_array($in)) fail('Ugyldigt input');

$pdo = db();
$nr = budget_nr();
$k0 = current_k();
$action = (string)($_GET['action'] ?? '');

/** Tjekker at en Def-række hører til dette budget. */
function own_def(int $id): array
{
    $st = db()->prepare('SELECT * FROM ' . t('Def') . ' WHERE ID = ? AND BudgetNr = ?');
    $st->execute([$id, budget_nr()]);
    return $st->fetch() ?: fail('Posten findes ikke');
}

/**
 * Flytter en budgetrække til lige efter $efter ('top' = øverst) og nummererer Orden om (10, 20, 30 …).
 * En overskrift flyttes sammen med sine poster og lægges efter hele den gruppe, $efter hører til.
 */
function move_def(int $id, $efter): void
{
    $pdo = db();
    $st = $pdo->prepare('SELECT ID, Header, Orden FROM ' . t('Def') . ' WHERE BudgetNr = ? ORDER BY Orden, ID');
    $st->execute([budget_nr()]);
    $rows = $st->fetchAll();
    $ids = array_map(fn($r) => (int)$r['ID'], $rows);
    $isHeader = [];
    foreach ($rows as $r) $isHeader[(int)$r['ID']] = (bool)$r['Header'];

    $from = array_search($id, $ids, true);
    if ($from === false) fail('Posten findes ikke');
    $len = 1;
    if ($isHeader[$id]) {
        while ($from + $len < count($ids) && !$isHeader[$ids[$from + $len]]) $len++;
    }
    $block = array_slice($ids, $from, $len);
    $rest = array_values(array_diff($ids, $block));

    if ($efter === 'top') {
        $pos = 0;
    } else {
        if (in_array($efter, $block, true)) fail('En overskrift kan ikke placeres efter sine egne poster');
        $at = array_search($efter, $rest, true);
        if ($at === false) fail('Placeringen findes ikke');
        $pos = $at + 1;
        if ($isHeader[$id]) {
            // Spring resten af målgruppens poster over, så grupperne ikke blandes
            while ($pos < count($rest) && !$isHeader[$rest[$pos]]) $pos++;
        }
    }
    array_splice($rest, $pos, 0, $block);

    $old = array_combine($ids, array_map(fn($r) => (int)$r['Orden'], $rows));
    $upd = $pdo->prepare('UPDATE ' . t('Def') . ' SET Orden = ? WHERE ID = ? AND BudgetNr = ?');
    foreach ($rest as $i => $rid) {
        $orden = ($i + 1) * 10;
        if ($old[$rid] !== $orden) $upd->execute([$orden, $rid, budget_nr()]);
    }
}

function own_konto(int $id): array
{
    $st = db()->prepare('SELECT * FROM ' . t('KontoDef') . ' WHERE ID = ? AND BudgetNr = ?');
    $st->execute([$id, budget_nr()]);
    return $st->fetch() ?: fail('Kontoen findes ikke');
}

switch ($action) {

    // Tryk på et beløb: skift afstemt
    case 'afstem': {
        $st = $pdo->prepare('SELECT p.ID, p.Afstemt, p.Beloeb, p.Aar, p.Maaned FROM ' . t('Poster') . ' p JOIN ' . t('Def') . ' d ON d.ID = p.PostDefID WHERE p.ID = ? AND d.BudgetNr = ?');
        $st->execute([(int)($in['id'] ?? 0), $nr]);
        $p = $st->fetch() ?: fail('Posten findes ikke');
        $new = $p['Afstemt'] ? 0 : 1;
        $pdo->prepare('UPDATE ' . t('Poster') . ' p JOIN ' . t('Def') . ' d ON d.ID = p.PostDefID SET p.Afstemt = ? WHERE p.ID = ? AND d.BudgetNr = ?')
            ->execute([$new, $p['ID'], $nr]);

        // Månedens 0-poster følger med: når det sidste beløb ≠ 0 er afstemt, afstemmes alle 0-poster,
        // så man kan se, at intet resterer. Fjernes afstemningen af et beløb, fjernes den også fra 0-posterne.
        $maaned = 'FROM ' . t('Poster') . ' p JOIN ' . t('Def') . ' d ON d.ID = p.PostDefID
                   WHERE d.BudgetNr = ? AND d.Aktiv = 1 AND d.Header = 0 AND p.Aar = ? AND p.Maaned = ?';
        $args = [$nr, $p['Aar'], $p['Maaned']];
        if ($new) {
            $st = $pdo->prepare("SELECT COUNT(*) $maaned AND p.Beloeb <> 0 AND p.Afstemt = 0");
            $st->execute($args);
            if ((int)$st->fetchColumn() === 0) {
                $pdo->prepare('UPDATE ' . t('Poster') . ' p JOIN ' . t('Def') . ' d ON d.ID = p.PostDefID SET p.Afstemt = 1
                               WHERE d.BudgetNr = ? AND d.Aktiv = 1 AND d.Header = 0 AND p.Aar = ? AND p.Maaned = ? AND p.Beloeb = 0')->execute($args);
            }
        } elseif ((int)$p['Beloeb'] !== 0) {
            $pdo->prepare('UPDATE ' . t('Poster') . ' p JOIN ' . t('Def') . ' d ON d.ID = p.PostDefID SET p.Afstemt = 0
                           WHERE d.BudgetNr = ? AND d.Aktiv = 1 AND d.Header = 0 AND p.Aar = ? AND p.Maaned = ? AND p.Beloeb = 0')->execute($args);
        }
        out(['ok' => true, 'afstemt' => (bool)$new]);
    }

    // Tryk på beskrivelsen: gem Def og de kommende måneders poster (eller opret ny post)
    case 'post_gem': {
        $id = (int)($in['id'] ?? 0);
        $header = !empty($in['header']) ? 1 : 0;
        $aktiv = !empty($in['aktiv']) ? 1 : 0;
        $navn = name($in['beskrivelse'] ?? '');
        $md = [];
        foreach (MONTHS as $i => $m) $md[$m] = $header ? 0 : amount($in['def'][$i] ?? 0);

        with_lock(function (PDO $pdo) use ($id, $header, $aktiv, $navn, $md, $in, $nr, $k0, &$newId) {
            $pdo->beginTransaction();
            if ($id) {
                $old = own_def($id);
                $sets = implode(', ', array_map(fn($m) => "`$m` = ?", MONTHS));
                $pdo->prepare('UPDATE ' . t('Def') . " SET Beskrivelse = ?, Aktiv = ?, Header = ?, $sets WHERE ID = ? AND BudgetNr = ?")
                    ->execute(array_merge([$navn, $aktiv, $header], array_values($md), [$id, $nr]));
                // Post gjort til overskrift: fjern dens kommende, ikke-afstemte poster. Tidligere måneder bevares.
                if ($header && !$old['Header']) {
                    $pdo->prepare('DELETE p FROM ' . t('Poster') . ' p JOIN ' . t('Def') . ' d ON d.ID = p.PostDefID
                                   WHERE p.PostDefID = ? AND d.BudgetNr = ? AND (p.Aar * 12 + p.Maaned - 1) >= ? AND p.Afstemt = 0')
                        ->execute([$id, $nr, $k0]);
                }
                $newId = $id;
            } else {
                // Ny række lægges sidst og flyttes derefter til den valgte plads
                $st = $pdo->prepare('SELECT COALESCE(MAX(Orden), 0) + 1 FROM ' . t('Def') . ' WHERE BudgetNr = ?');
                $st->execute([$nr]);
                $cols = implode(', ', array_map(fn($m) => "`$m`", MONTHS));
                $pdo->prepare('INSERT INTO ' . t('Def') . " (Beskrivelse, $cols, Aktiv, Header, BudgetNr, Orden) VALUES (" . str_repeat('?, ', 16) . '?)')
                    ->execute(array_merge([$navn], array_values($md), [$aktiv, $header, $nr, (int)$st->fetchColumn()]));
                $newId = (int)$pdo->lastInsertId();
            }
            // Placering: 'top' = øverst, et ID = efter den række, intet = uændret
            $efter = $in['efter'] ?? null;
            if ($efter !== null && $efter !== '') move_def($newId, $efter === 'top' ? 'top' : (int)$efter);
            $pdo->commit();
        });

        if (!$header && $aktiv) {
            ensure_rows($k0);
            // Alle 12 måneders poster (også den aktuelle måned) får beløbene fra standardbudgettet.
            // En afstemt post med beløb beholder sin afstemning. En afstemt 0-post er blot en markering af,
            // at intet resterer; får den et beløb, er den ikke længere afstemt.
            $st = $pdo->prepare('SELECT p.ID, p.Aar, p.Maaned, p.Beloeb, p.Afstemt FROM ' . t('Poster') . ' p JOIN ' . t('Def') . ' d ON d.ID = p.PostDefID
                                 WHERE p.PostDefID = ? AND d.BudgetNr = ? AND (p.Aar * 12 + p.Maaned - 1) BETWEEN ? AND ?');
            $st->execute([$newId, $nr, $k0, $k0 + 11]);
            $upd = $pdo->prepare('UPDATE ' . t('Poster') . ' SET Beloeb = ?, Afstemt = ? WHERE ID = ?');   // ID'er fra forespørgslen ovenfor (eget budget)
            foreach ($st->fetchAll() as $r) {
                $k = mk((int)$r['Aar'], (int)$r['Maaned']);
                $ny = $md[k_col($k)];
                $afstemt = (bool)$r['Afstemt'];
                $nyAfstemt = $afstemt && ($ny === 0 || (int)$r['Beloeb'] !== 0) ? 1 : 0;
                if ($ny !== (int)$r['Beloeb'] || $nyAfstemt !== (int)$afstemt) $upd->execute([$ny, $nyAfstemt, $r['ID']]);
                // Får posten et beløb, der ikke er afstemt, er måneden ikke længere helt afstemt:
                // så skal månedens 0-poster heller ikke stå som afstemte
                if ($ny !== 0 && $nyAfstemt === 0 && $afstemt) {
                    $pdo->prepare('UPDATE ' . t('Poster') . ' p JOIN ' . t('Def') . ' d ON d.ID = p.PostDefID SET p.Afstemt = 0
                                   WHERE d.BudgetNr = ? AND p.Aar = ? AND p.Maaned = ? AND p.Beloeb = 0')
                        ->execute([$nr, $r['Aar'], $r['Maaned']]);
                }
            }
        }
        out(['ok' => true, 'id' => $newId]);
    }

    // Tryk på kontonavnet: navn, månedlig indbetaling, aktiv, startsaldo (eller opret ny konto)
    case 'konto_gem': {
        $id = (int)($in['id'] ?? 0);
        $navn = name($in['beskrivelse'] ?? '');
        $mdInd = amount($in['md'] ?? 0);
        $aktiv = !empty($in['aktiv']) ? 1 : 0;
        if ($id) {
            $old = own_konto($id);
            $pdo->prepare('UPDATE ' . t('KontoDef') . ' SET Beskrivelse = ?, MdIndbetaling = ?, Aktiv = ? WHERE ID = ? AND BudgetNr = ?')->execute([$navn, $mdInd, $aktiv, $id, $nr]);
            $kExpr = '(Aar * 12 + Maaned - 1)';
            if (!empty($in['opdater_fremtid']) && $mdInd !== (int)$old['MdIndbetaling']) {
                $pdo->prepare('UPDATE ' . t('KontoPoster') . ' kp JOIN ' . t('KontoDef') . " kd ON kd.ID = kp.KontoDefID SET kp.FastIndsat = ?
                               WHERE kp.KontoDefID = ? AND kd.BudgetNr = ? AND (kp.Aar * 12 + kp.Maaned - 1) >= ?")->execute([$mdInd, $id, $nr, $k0]);
            }
            if (array_key_exists('startsaldo', $in) && $in['startsaldo'] !== null && $in['startsaldo'] !== '') {
                ensure_rows($k0);
                $pdo->prepare('UPDATE ' . t('KontoPoster') . ' kp JOIN ' . t('KontoDef') . ' kd ON kd.ID = kp.KontoDefID SET kp.SaldoFoer = ?
                               WHERE kp.KontoDefID = ? AND kd.BudgetNr = ? AND kp.Aar = ? AND kp.Maaned = ?')
                    ->execute([amount($in['startsaldo']), $id, $nr, k_year($k0), k_month($k0)]);
            }
            rechain_konto($id, $k0);
        } else {
            $id = with_lock(function (PDO $pdo) use ($navn, $mdInd, $aktiv, $nr) {
                $st = $pdo->prepare('SELECT COALESCE(MAX(Orden), 0) + 1 FROM ' . t('KontoDef') . ' WHERE BudgetNr = ?');
                $st->execute([$nr]);
                $pdo->prepare('INSERT INTO ' . t('KontoDef') . ' (Beskrivelse, MdIndbetaling, Aktiv, BudgetNr, Orden) VALUES (?,?,?,?,?)')
                    ->execute([$navn, $mdInd, $aktiv, $nr, (int)$st->fetchColumn()]);
                return (int)$pdo->lastInsertId();
            });
            ensure_rows($k0);
            $start = amount($in['startsaldo'] ?? 0);
            if ($start !== 0) {
                $pdo->prepare('UPDATE ' . t('KontoPoster') . ' kp JOIN ' . t('KontoDef') . ' kd ON kd.ID = kp.KontoDefID SET kp.SaldoFoer = ?
                               WHERE kp.KontoDefID = ? AND kd.BudgetNr = ? AND kp.Aar = ? AND kp.Maaned = ?')
                    ->execute([$start, $id, $nr, k_year($k0), k_month($k0)]);
                rechain_konto($id, $k0);
            }
        }
        out(['ok' => true, 'id' => $id]);
    }

    // Tryk på Indsat / Forbrug / Opsparing i en måned
    case 'kontopost': {
        $felt = (string)($in['felt'] ?? '');
        if (!in_array($felt, ['Indsat', 'Forbrug', 'FastIndsat'], true)) fail('Ugyldigt felt');
        $st = $pdo->prepare('SELECT kp.*, (kp.Aar * 12 + kp.Maaned - 1) AS k FROM ' . t('KontoPoster') . ' kp JOIN ' . t('KontoDef') . ' kd ON kd.ID = kp.KontoDefID WHERE kp.ID = ? AND kd.BudgetNr = ?');
        $st->execute([(int)($in['id'] ?? 0), $nr]);
        $r = $st->fetch() ?: fail('Kontoposten findes ikke');
        $pdo->prepare('UPDATE ' . t('KontoPoster') . ' kp JOIN ' . t('KontoDef') . " kd ON kd.ID = kp.KontoDefID SET kp.`$felt` = ? WHERE kp.ID = ? AND kd.BudgetNr = ?")
            ->execute([amount($in['beloeb'] ?? 0), $r['ID'], $nr]);
        rechain_konto((int)$r['KontoDefID'], (int)$r['k']);
        out();
    }

    // Løn og aktuel banksaldo for en måned
    case 'saldo': {
        $felt = (string)($in['felt'] ?? '');
        if (!in_array($felt, ['Saldo', 'Loen1', 'Loen2'], true)) fail('Ugyldigt felt');
        $k = (int)($in['k'] ?? $k0);
        if ($k < $k0 - 24 || $k > $k0 + 11) fail('Ugyldig måned');
        $v = amount($in['beloeb'] ?? 0);
        with_lock(function (PDO $pdo) use ($felt, $k, $v, $nr) {
            $st = $pdo->prepare('SELECT ID FROM ' . t('Saldo') . ' WHERE BudgetNr = ? AND Aar = ? AND Maaned = ? ORDER BY ID LIMIT 1');
            $st->execute([$nr, k_year($k), k_month($k)]);
            $id = $st->fetchColumn();
            if ($id) {
                $pdo->prepare('UPDATE ' . t('Saldo') . " SET `$felt` = ? WHERE ID = ? AND BudgetNr = ?")->execute([$v, $id, $nr]);
            } else {
                $row = ['Saldo' => 0, 'Loen1' => 0, 'Loen2' => 0];
                $row[$felt] = $v;
                $pdo->prepare('INSERT INTO ' . t('Saldo') . ' (Maaned, Aar, Saldo, Loen1, Loen2, BudgetNr) VALUES (?,?,?,?,?,?)')
                    ->execute([k_month($k), k_year($k), $row['Saldo'], $row['Loen1'], $row['Loen2'], $nr]);
            }
        });
        out();
    }

    // Aktuel banksaldo: budgetkontoens saldo fra banken i hele kroner
    case 'bank_saldo': {
        $s = eb_budget_saldo();
        if (!$s) fail('Ingen saldo fra banken. Tjek at der er forbindelse, og at en budgetkonto er valgt på Bank-siden.');
        out(['ok' => true] + $s);
    }

    // Bank-siden: kontonavne, rækkefølge og budgetkonto
    case 'bankkonti_gem': {
        try {
            bankkonti_save((array)($in['konti'] ?? []), isset($in['budget']) && $in['budget'] !== '' ? (string)$in['budget'] : null);
            kk_save((array)($in['konti'] ?? []));
        } catch (RuntimeException $e) {
            fail($e->getMessage());
        }
        out();
    }

    // Postdialogen: bankposteringer, regler og faktiske beløb for en budgetdefinition
    case 'match_data': {
        own_def((int)($in['id'] ?? 0));
        out(match_data((int)$in['id'], $k0));
    }

    case 'match_gem': {
        own_def((int)($in['id'] ?? 0));
        $ids = fn($v) => array_values(array_filter(array_map('intval', (array)$v)));
        try {
            match_save((int)$in['id'], $ids($in['valgte'] ?? []), $ids($in['fravalgte'] ?? []), (array)($in['regler'] ?? []), !empty($in['variabel']));
        } catch (RuntimeException $e) {
            fail($e->getMessage());
        }
        out();
    }

    // Forbrug: regler for butik og kategori
    case 'forbrug_regel_gem': {
        if (!forbrug_regler_ok()) fail("Tabellen 'ForbrugRegel' mangler i config.php");
        try {
            $id = forbrug_regel_gem((int)($in['id'] ?? 0), (string)($in['moenster'] ?? ''), (string)($in['butik'] ?? ''), (string)($in['kategori'] ?? ''));
        } catch (RuntimeException $e) {
            fail($e->getMessage());
        }
        out(['ok' => true, 'id' => $id]);
    }

    case 'forbrug_regel_slet': {
        if (!forbrug_regler_ok()) fail("Tabellen 'ForbrugRegel' mangler i config.php");
        try {
            forbrug_regel_slet((int)($in['id'] ?? 0));
        } catch (RuntimeException $e) {
            fail($e->getMessage());
        }
        out();
    }

    // Prep: tilføj eller ret en vare
    case 'prep_gem': {
        if (!has_table('Prep')) fail("Tabellen 'Prep' mangler i config.php");
        $kategori = mb_substr(trim((string)($in['kategori'] ?? '')), 0, 100);
        $vare = mb_substr(trim((string)($in['vare'] ?? '')), 0, 200);
        if ($kategori === '') fail('Vælg eller skriv en kategori');
        if ($vare === '') fail('Varen mangler');
        $antal = (int)($in['antal'] ?? 0);
        if ($antal < 0 || $antal > 1_000_000) fail('Ugyldigt antal');
        $dato = trim((string)($in['udloeb'] ?? ''));
        if ($dato === '') {
            $dato = null;
        } elseif (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $dato, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            fail('Ugyldig udløbsdato');
        }
        $aktiv = !empty($in['aktiv']) ? 1 : 0;
        $id = (int)($in['id'] ?? 0);
        if ($id) {
            $chk = $pdo->prepare('SELECT 1 FROM ' . t('Prep') . ' WHERE ID = ? AND BudgetNr = ?');
            $chk->execute([$id, $nr]);
            if (!$chk->fetchColumn()) fail('Varen findes ikke');
            $pdo->prepare('UPDATE ' . t('Prep') . ' SET Kategori = ?, Vare = ?, Antal = ?, Udloebsdato = ?, Aktiv = ? WHERE ID = ? AND BudgetNr = ?')
                ->execute([$kategori, $vare, $antal, $dato, $aktiv, $id, $nr]);
        } else {
            $pdo->prepare('INSERT INTO ' . t('Prep') . ' (Kategori, Vare, Antal, Udloebsdato, Aktiv, BudgetNr) VALUES (?,?,?,?,?,?)')
                ->execute([$kategori, $vare, $antal, $dato, $aktiv, $nr]);
            $id = (int)$pdo->lastInsertId();
        }
        out(['ok' => true, 'id' => $id]);
    }

    // Prep: slet en vare
    case 'prep_slet': {
        if (!has_table('Prep')) fail("Tabellen 'Prep' mangler i config.php");
        $st = $pdo->prepare('DELETE FROM ' . t('Prep') . ' WHERE ID = ? AND BudgetNr = ?');
        $st->execute([(int)($in['id'] ?? 0), $nr]);
        if (!$st->rowCount()) fail('Varen findes ikke');
        out();
    }

    default:
        fail('Ukendt handling', 404);
}
