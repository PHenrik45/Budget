<?php
declare(strict_types=1);

/*
 * Datalag: opretter manglende poster for de næste 12 måneder og beregner
 * alle tal til Forside, Budget og Konti.
 */

/** Opretter manglende Poster, KontoPoster og Saldo-række for de 12 måneder fra $k0. */
function ensure_rows(int $k0): void
{
    with_lock(function (PDO $pdo) use ($k0) {
        $nr = budget_nr();
        $kEnd = $k0 + 11;
        $kExpr = '(Aar * 12 + Maaned - 1)';

        // ---- Poster ud fra Def
        $defs = $pdo->prepare('SELECT * FROM ' . t('Def') . ' WHERE BudgetNr = ? AND Aktiv = 1 AND Header = 0');
        $defs->execute([$nr]);
        $defs = $defs->fetchAll();
        if ($defs) {
            $ids = implode(',', array_map(fn($d) => (int)$d['ID'], $defs));
            $have = [];
            foreach ($pdo->query("SELECT PostDefID, $kExpr AS k FROM " . t('Poster') . " WHERE PostDefID IN ($ids) AND $kExpr BETWEEN $k0 AND $kEnd") as $r) {
                $have[$r['PostDefID'] . ':' . $r['k']] = true;
            }
            $ins = $pdo->prepare('INSERT INTO ' . t('Poster') . ' (ID, PostDefID, Maaned, Aar, Beloeb, Afstemt) VALUES (?,?,?,?,?,0)');
            $id = null;
            foreach ($defs as $d) {
                for ($k = $k0; $k <= $kEnd; $k++) {
                    if (isset($have[$d['ID'] . ':' . $k])) continue;
                    $id ??= next_id('Poster');
                    $ins->execute([$id++, $d['ID'], k_month($k), k_year($k), (int)$d[k_col($k)]]);
                }
            }
        }

        // ---- KontoPoster ud fra KontoDef (saldoen kædes videre fra forrige måned)
        $konti = $pdo->prepare('SELECT * FROM ' . t('KontoDef') . ' WHERE BudgetNr = ? AND Aktiv = 1');
        $konti->execute([$nr]);
        $ins = $pdo->prepare('INSERT INTO ' . t('KontoPoster') . ' (ID, KontoDefID, Maaned, Aar, SaldoFoer, Indsat, Forbrug, FastIndsat) VALUES (?,?,?,?,?,0,0,?)');
        $prevSt = $pdo->prepare("SELECT * FROM " . t('KontoPoster') . " WHERE KontoDefID = ? AND $kExpr < ? ORDER BY Aar DESC, Maaned DESC LIMIT 1");
        $rowsSt = $pdo->prepare("SELECT *, $kExpr AS k FROM " . t('KontoPoster') . " WHERE KontoDefID = ? AND $kExpr BETWEEN ? AND ?");
        $id = null;
        foreach ($konti->fetchAll() as $kd) {
            $rowsSt->execute([$kd['ID'], $k0, $kEnd]);
            $rows = [];
            foreach ($rowsSt->fetchAll() as $r) $rows[(int)$r['k']] = $r;
            if (count($rows) === 12) continue;
            $prevSt->execute([$kd['ID'], $k0]);
            $prev = $prevSt->fetch();
            $saldo = $prev ? konto_saldo_efter($prev) : 0;
            for ($k = $k0; $k <= $kEnd; $k++) {
                if (isset($rows[$k])) {
                    $saldo = konto_saldo_efter($rows[$k]);
                    continue;
                }
                $id ??= next_id('KontoPoster');
                $fast = (int)$kd['MdIndbetaling'];
                $ins->execute([$id++, $kd['ID'], k_month($k), k_year($k), $saldo, $fast]);
                $saldo += $fast;
            }
        }

        // ---- Saldo-række for den aktuelle måned (lønnen kopieres fra seneste måned)
        $st = $pdo->prepare('SELECT 1 FROM ' . t('Saldo') . ' WHERE BudgetNr = ? AND Aar = ? AND Maaned = ?');
        $st->execute([$nr, k_year($k0), k_month($k0)]);
        if (!$st->fetchColumn()) {
            $st = $pdo->prepare("SELECT Loen1, Loen2 FROM " . t('Saldo') . " WHERE BudgetNr = ? AND $kExpr < ? ORDER BY Aar DESC, Maaned DESC LIMIT 1");
            $st->execute([$nr, $k0]);
            $l = $st->fetch() ?: ['Loen1' => 0, 'Loen2' => 0];
            $pdo->prepare('INSERT INTO ' . t('Saldo') . ' (ID, Maaned, Aar, Saldo, Loen1, Loen2, BudgetNr) VALUES (?,?,?,0,?,?,?)')
                ->execute([next_id('Saldo'), k_month($k0), k_year($k0), $l['Loen1'], $l['Loen2'], $nr]);
        }
    });
}

function konto_saldo_efter(array $r): int
{
    return (int)$r['SaldoFoer'] + (int)$r['FastIndsat'] + (int)$r['Indsat'] - (int)$r['Forbrug'];
}

/** Genberegner SaldoFoer for alle kontoposter efter måned $fromK, så kæden hænger sammen. */
function rechain_konto(int $kontoId, int $fromK): void
{
    $pdo = db();
    $kExpr = '(Aar * 12 + Maaned - 1)';
    $st = $pdo->prepare("SELECT *, $kExpr AS k FROM " . t('KontoPoster') . " WHERE KontoDefID = ? AND $kExpr >= ? ORDER BY Aar, Maaned");
    $st->execute([$kontoId, $fromK]);
    $rows = $st->fetchAll();
    if (!$rows) return;
    $upd = $pdo->prepare('UPDATE ' . t('KontoPoster') . ' SET SaldoFoer = ? WHERE ID = ?');
    $saldo = konto_saldo_efter($rows[0]);
    foreach (array_slice($rows, 1) as $r) {
        if ((int)$r['SaldoFoer'] !== $saldo) $upd->execute([$saldo, $r['ID']]);
        $r['SaldoFoer'] = $saldo;
        $saldo = konto_saldo_efter($r);
    }
}

/**
 * Indlæser alt til visning af månederne $kFrom..$kTo og beregner afledte tal.
 * $k0 er den aktuelle budgetmåned; "pr. md." og budgettet beregnes over $k0..$k0+11.
 */
function load_data(int $kFrom, int $kTo, int $k0, bool $visInaktive = false): array
{
    $pdo = db();
    $nr = budget_nr();
    $kExpr = '(Aar * 12 + Maaned - 1)';
    $kLoad = min($kFrom, $k0) - 1;          // én måned før, til afstemningens startpunkt
    $kLoadTo = max($kTo, $k0 + 11);
    $months = range($kFrom, $kTo);

    // ---- budgetposter
    $st = $pdo->prepare('SELECT * FROM ' . t('Def') . ' WHERE BudgetNr = ?' . ($visInaktive ? '' : ' AND Aktiv = 1') . ' ORDER BY Orden, ID');
    $st->execute([$nr]);
    $defs = $st->fetchAll();
    $posts = [];
    $activeIds = array_map(fn($d) => (int)$d['ID'], array_filter($defs, fn($d) => !$d['Header']));
    if ($activeIds) {
        $ids = implode(',', $activeIds);
        foreach ($pdo->query("SELECT ID, PostDefID, Beloeb, Afstemt, $kExpr AS k FROM " . t('Poster') . " WHERE PostDefID IN ($ids) AND $kExpr BETWEEN $kLoad AND $kLoadTo ORDER BY ID") as $r) {
            $posts[(int)$r['PostDefID']][(int)$r['k']] = ['id' => (int)$r['ID'], 'b' => (int)$r['Beloeb'], 'a' => (bool)$r['Afstemt']];
        }
    }
    $defById = [];
    foreach ($defs as $d) $defById[(int)$d['ID']] = $d;

    $sumMonth = $missing = [];
    $total = 0;
    $prMd = $tot12 = [];
    foreach ($defs as $d) {
        if ($d['Header'] || !$d['Aktiv']) continue;
        $id = (int)$d['ID'];
        $t12 = 0;
        for ($k = $k0; $k <= $k0 + 11; $k++) $t12 += $posts[$id][$k]['b'] ?? 0;
        $tot12[$id] = $t12;
        $prMd[$id] = (int)round($t12 / 12);
        $total += $t12;
        foreach ($posts[$id] ?? [] as $k => $p) {
            $sumMonth[$k] = ($sumMonth[$k] ?? 0) + $p['b'];
            if (!$p['a']) $missing[$k] = ($missing[$k] ?? 0) + $p['b'];
        }
    }
    $budgetPrMd = (int)round($total / 12);

    // ---- konti
    $st = $pdo->prepare('SELECT * FROM ' . t('KontoDef') . ' WHERE BudgetNr = ?' . ($visInaktive ? '' : ' AND Aktiv = 1') . ' ORDER BY Orden, ID');
    $st->execute([$nr]);
    $konti = $st->fetchAll();
    $kp = [];
    if ($konti) {
        $ids = implode(',', array_map(fn($k) => (int)$k['ID'], $konti));
        foreach ($pdo->query("SELECT *, $kExpr AS k FROM " . t('KontoPoster') . " WHERE KontoDefID IN ($ids) AND $kExpr BETWEEN $kLoad AND $kLoadTo ORDER BY ID") as $r) {
            $r['efter'] = konto_saldo_efter($r);
            $kp[(int)$r['KontoDefID']][(int)$r['k']] = $r;
        }
    }
    $kontiTotal = $kInd = $kForb = $kFast = [];
    foreach ($konti as $kd) {
        if (!$kd['Aktiv']) continue;
        foreach ($kp[(int)$kd['ID']] ?? [] as $k => $r) {
            $kontiTotal[$k] = ($kontiTotal[$k] ?? 0) + $r['efter'];
            $kInd[$k] = ($kInd[$k] ?? 0) + (int)$r['Indsat'];
            $kForb[$k] = ($kForb[$k] ?? 0) + (int)$r['Forbrug'];
            $kFast[$k] = ($kFast[$k] ?? 0) + (int)$r['FastIndsat'];
        }
    }
    $kontiPrMd = 0;
    foreach ($konti as $kd) if ($kd['Aktiv']) $kontiPrMd += (int)$kd['MdIndbetaling'];

    // ---- saldo / løn
    $st = $pdo->prepare("SELECT *, $kExpr AS k FROM " . t('Saldo') . " WHERE BudgetNr = ? AND $kExpr BETWEEN ? AND ? ORDER BY ID");
    $st->execute([$nr, $kLoad, $kLoadTo]);
    $saldo = [];
    foreach ($st->fetchAll() as $r) $saldo[(int)$r['k']] = $r;

    // ---- afstemning
    // Hver måned tilføres budgettets gennemsnit + den faste opsparing til konti.
    // Saldo efter konti = startpunkt + tilført − månedens poster + kontoindsat − kontoforbrug.
    // For den aktuelle måned (og tidligere) er startpunktet forrige måneds aktuelle banksaldo
    // minus dens manglende poster. Kommende måneder bygger videre på den beregnede saldo.
    // Til tilførslen bruges gennemsnittet rundet ned, som i den gamle side.
    $tilfoertBudget = intdiv($total, 12);
    $sek = $afst = [];
    $prevSek = null;
    for ($k = $kLoad; $k <= $kLoadTo; $k++) {
        $actualPrev = (int)($saldo[$k - 1]['Saldo'] ?? 0);
        if ($k <= $k0 && $actualPrev !== 0) {
            $start = $actualPrev - ($missing[$k - 1] ?? 0);
        } else {
            $start = $prevSek;
        }
        $tilfoert = $tilfoertBudget + ($kFast[$k] ?? $kontiPrMd);
        $value = $start === null ? null
            : $start + $tilfoert - ($sumMonth[$k] ?? 0) + ($kInd[$k] ?? 0) - ($kForb[$k] ?? 0);
        $sek[$k] = $value;
        $prevSek = $value;
        $actual = (int)($saldo[$k]['Saldo'] ?? 0);
        $afst[$k] = [
            'saldoEfterKonti' => $value,
            'kontiTotal' => $kontiTotal[$k] ?? 0,
            'saldoFoerKonti' => $value === null ? null : $value - ($kontiTotal[$k] ?? 0),
            'manglende' => $missing[$k] ?? 0,
            'aktuel' => $actual,
            'balance' => ($actual !== 0 && $value !== null) ? $actual - $value - ($missing[$k] ?? 0) : null,
        ];
    }

    return compact('months', 'k0', 'defs', 'defById', 'posts', 'prMd', 'tot12', 'sumMonth', 'missing', 'total', 'budgetPrMd',
        'konti', 'kp', 'kontiTotal', 'kontiPrMd', 'saldo', 'afst');
}
