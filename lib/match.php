<?php
declare(strict_types=1);

// Filen må kun includes, aldrig kaldes direkte
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

/*
 * Kobling mellem bankposteringer og budgetposter.
 *
 * Tabeller (symbolnavne i config.php):
 *   BankKonto      – dit navn, rækkefølge og hvilken konto der er budgetkontoen (nøgle: kontonummer)
 *   BankPostering  – bankposteringer gemt varigt (banken giver kun ca. 90 dage ad gangen)
 *   PostMatch      – genkendelsesregler: tekst, der genkender en budgetdefinitions posteringer
 *   PosteringDef   – hvilken budgetpost og budgetmåned en postering hører til (PostDefID 0 = fravalgt)
 *   DefIndstilling – VariabeltBeloeb: grøn, så snart der er betalt noget i måneden
 *
 * Fortegn: en udbetaling på −1.190 i banken svarer til en budgetpost på 1.190, og en indbetaling på
 * +6.684 svarer til en budgetpost på −6.684. Der sammenlignes altid i hele kroner (afrundet).
 */

function bank_tables_ok(): bool
{
    foreach (['BankKonto', 'BankPostering', 'PostMatch', 'PosteringDef', 'DefIndstilling'] as $t) if (!has_table($t)) return false;
    return true;
}

/** Budgetmåneden for en dato (samme regel som resten af siden: ny måned fra den sidste torsdag, eller onsdagen før, hvis torsdagen er månedens sidste dag). */
function k_for_date(string $date): int
{
    return current_k(new DateTimeImmutable($date, new DateTimeZone('Europe/Copenhagen')));
}

// ---------------------------------------------------------------- bankkonti

/** Dine indstillinger pr. bankkonto, nøgle = kontonummer. */
function bankkonti_meta(): array
{
    if (!bank_tables_ok()) return [];
    $st = db()->prepare('SELECT * FROM ' . t('BankKonto') . ' WHERE BudgetNr = ?');
    $st->execute([budget_nr()]);
    $out = [];
    foreach ($st->fetchAll() as $r) $out[$r['Kontonummer']] = $r;
    return $out;
}

/** Kontonummeret på budgetkontoen, eller null hvis ingen er valgt. */
function budgetkonto_nr(): ?string
{
    foreach (bankkonti_meta() as $nr => $r) if ($r['Budgetkonto']) return (string)$nr;
    return null;
}

/** Sorterer konti fra banken efter din rækkefølge og giver dem dit navn ('visnavn'). */
function bankkonti_sorter(array $konti): array
{
    $meta = bankkonti_meta();
    foreach ($konti as $i => &$k) {
        $m = $meta[$k['nummer']] ?? null;
        $k['visnavn'] = $m && $m['Navn'] !== '' ? $m['Navn'] : $k['navn'];
        $k['orden'] = $m ? (int)$m['Orden'] : 1000 + $i;
        $k['budgetkonto'] = $m ? (bool)$m['Budgetkonto'] : false;
    }
    unset($k);
    usort($konti, fn($a, $b) => $a['orden'] <=> $b['orden']);
    return $konti;
}

// ---------------------------------------------------------------- lagring af posteringer

/** Gemmer hentede posteringer (ikke reserverede) og opretter manglende kontorækker. Kører derefter reglerne. */
function bank_store(array $konti): void
{
    if (!bank_tables_ok()) return;
    $pdo = db();
    $nr = budget_nr();
    $insKonto = $pdo->prepare('INSERT IGNORE INTO ' . t('BankKonto') . ' (BudgetNr, Kontonummer, Navn, Orden, Budgetkonto) VALUES (?,?,?,?,0)');
    $up = $pdo->prepare('INSERT INTO ' . t('BankPostering') . ' (Kontonummer, Reference, Dato, Beloeb, Tekst, Modpart, Type, Reserveret, Raa, Hentet)
        VALUES (?,?,?,?,?,?,?,0,?,NOW())
        ON DUPLICATE KEY UPDATE Dato = VALUES(Dato), Beloeb = VALUES(Beloeb), Tekst = VALUES(Tekst), Modpart = VALUES(Modpart),
            Type = VALUES(Type), Raa = VALUES(Raa), Hentet = VALUES(Hentet)');
    foreach (array_values($konti) as $i => $k) {
        if (($k['nummer'] ?? '') === '') continue;
        $insKonto->execute([$nr, $k['nummer'], '', ($i + 1) * 10]);
        $seen = [];
        foreach ($k['poster'] ?? [] as $t) {
            if ($t['status'] === 'PDNG' || $t['dato'] === '') continue;   // reserverede får ny reference, når de bogføres
            $raa = $t['raa'] ?? [];
            $ref = (string)($raa['entry_reference'] ?? '');
            if ($ref === '') {
                // Ingen arkiv-ID fra banken: nøgle ud fra indhold (+ løbenummer for helt ens posteringer samme dag)
                $base = $t['dato'] . '|' . number_format($t['beloeb'], 2, '.', '') . '|' . $t['tekst'] . '|' . $t['modpart'];
                $seen[$base] = ($seen[$base] ?? 0) + 1;
                $ref = 'h' . substr(sha1($base . '|' . $seen[$base]), 0, 40);
            }
            $up->execute([$k['nummer'], substr($ref, 0, 100), $t['dato'], round($t['beloeb'], 2),
                mb_substr($t['tekst'], 0, 255), mb_substr($t['modpart'], 0, 140), mb_substr($t['type'] ?? '', 0, 100),
                json_encode($raa, JSON_UNESCAPED_UNICODE)]);
        }
    }
    match_apply_rules();
}

// ---------------------------------------------------------------- regler og kobling

function match_tekst(array $p): string
{
    return mb_strtolower(trim(($p['Tekst'] ?? '') . ' ' . ($p['Modpart'] ?? '')));
}

/** Kobler budgetkontoens ukoblede posteringer til budgetposter via genkendelsesreglerne. */
function match_apply_rules(): int
{
    if (!bank_tables_ok() || !($konto = budgetkonto_nr())) return 0;
    $pdo = db();
    $st = $pdo->prepare('SELECT m.PostDefID, m.Moenster FROM ' . t('PostMatch') . ' m JOIN ' . t('Def') . ' d ON d.ID = m.PostDefID
        WHERE d.BudgetNr = ? AND d.Aktiv = 1 AND d.Header = 0 ORDER BY d.Orden, m.ID');
    $st->execute([budget_nr()]);
    $regler = array_filter($st->fetchAll(), fn($r) => trim($r['Moenster']) !== '');
    if (!$regler) return 0;
    $st = $pdo->prepare('SELECT bp.* FROM ' . t('BankPostering') . ' bp LEFT JOIN ' . t('PosteringDef') . ' pd ON pd.BankPosteringID = bp.ID
        WHERE bp.Kontonummer = ? AND pd.ID IS NULL');
    $st->execute([$konto]);
    $ins = $pdo->prepare('INSERT IGNORE INTO ' . t('PosteringDef') . ' (BankPosteringID, PostDefID, Maaned, Aar, Manuel) VALUES (?,?,?,?,0)');
    $n = 0;
    foreach ($st->fetchAll() as $p) {
        $tekst = match_tekst($p);
        foreach ($regler as $r) {
            if (str_contains($tekst, mb_strtolower(trim($r['Moenster'])))) {
                $k = k_for_date($p['Dato']);
                $ins->execute([$p['ID'], $r['PostDefID'], k_month($k), k_year($k)]);
                $n++;
                break;
            }
        }
    }
    return $n;
}

/** Variabelt beløb pr. budgetdefinition: [PostDefID => true]. */
function match_variabel(): array
{
    if (!bank_tables_ok()) return [];
    $out = [];
    $st = db()->prepare('SELECT di.PostDefID FROM ' . t('DefIndstilling') . ' di JOIN ' . t('Def') . ' d ON d.ID = di.PostDefID WHERE di.VariabeltBeloeb = 1 AND d.BudgetNr = ?');
    $st->execute([budget_nr()]);
    foreach ($st->fetchAll() as $r) $out[(int)$r['PostDefID']] = true;
    return $out;
}

/** Betalt pr. budgetpost og måned: [PostDefID][k] => ['betalt' => hele kroner (budgettets fortegn), 'antal' => n]. */
function match_status(int $kFrom, int $kTo): array
{
    if (!bank_tables_ok()) return [];
    $st = db()->prepare('SELECT pd.PostDefID, (pd.Aar * 12 + pd.Maaned - 1) AS k, SUM(bp.Beloeb) AS s, COUNT(*) AS n
        FROM ' . t('PosteringDef') . ' pd JOIN ' . t('BankPostering') . ' bp ON bp.ID = pd.BankPosteringID JOIN ' . t('Def') . ' d ON d.ID = pd.PostDefID
        WHERE d.BudgetNr = ? AND (pd.Aar * 12 + pd.Maaned - 1) BETWEEN ? AND ? GROUP BY pd.PostDefID, k');
    $st->execute([budget_nr(), $kFrom, $kTo]);
    $out = [];
    foreach ($st->fetchAll() as $r) $out[(int)$r['PostDefID']][(int)$r['k']] = ['betalt' => (int)round(-(float)$r['s']), 'antal' => (int)$r['n']];
    return $out;
}

/** Lille grøn eller gul firkant i et beløbsfelt, hvis der er genkendt en betaling. */
function match_flag(?array $status, int $forventet, bool $variabel): string
{
    if (!$status) return '';
    $ok = $variabel || $status['betalt'] === $forventet;
    $tekst = 'Betalt ' . kr($status['betalt']) . ($status['antal'] > 1 ? ' (' . $status['antal'] . ' posteringer)' : '')
        . ($ok ? '' : ' – forventet ' . kr($forventet));
    return '<span class="mflag ' . ($ok ? 'gron' : 'gul') . '" title="' . h($tekst) . '"></span>';
}

// ---------------------------------------------------------------- dialogen for en budgetdefinition

/** Data til dialogen: budgetkontoens posteringer, valgte, regler, variabelt beløb og faktiske beløb pr. måned. */
function match_data(int $defId, int $k0): array
{
    if (!bank_tables_ok()) return ['aktiv' => false, 'grund' => 'Bank-tabellerne er ikke sat op i config.php.'];
    $konto = budgetkonto_nr();
    if (!$konto) return ['aktiv' => false, 'grund' => 'Vælg en budgetkonto under Kontoindstillinger på Bank-siden.'];
    $pdo = db();
    $nr = budget_nr();
    $st = $pdo->prepare('SELECT bp.ID, bp.Dato, bp.Beloeb, bp.Tekst, bp.Modpart, bp.Type, pd.PostDefID, pd.Manuel, d.Beskrivelse AS AndenPost, d.BudgetNr AS DefBudget
        FROM ' . t('BankPostering') . ' bp
        JOIN ' . t('BankKonto') . ' bk ON bk.Kontonummer = bp.Kontonummer AND bk.BudgetNr = ?
        LEFT JOIN ' . t('PosteringDef') . ' pd ON pd.BankPosteringID = bp.ID
        LEFT JOIN ' . t('Def') . ' d ON d.ID = pd.PostDefID
        WHERE bp.Kontonummer = ? ORDER BY bp.Dato DESC, bp.ID DESC LIMIT 2000');
    $st->execute([$nr, $konto]);
    $rows = $st->fetchAll();
    // En postering, der er koblet til et andet budgets post (fælles bankkonto), vises uden den posts navn
    foreach ($rows as &$r) {
        if ($r['PostDefID'] !== null && (int)$r['PostDefID'] > 0 && (int)$r['DefBudget'] !== $nr) {
            $r['PostDefID'] = -1;
            $r['AndenPost'] = 'et andet budget';
        }
    }
    unset($r);
    $poster = array_map(fn($r) => [
        'id' => (int)$r['ID'], 'dato' => $r['Dato'], 'beloeb' => (float)$r['Beloeb'], 'tekst' => $r['Tekst'], 'modpart' => $r['Modpart'],
        'type' => $r['Type'], 'def' => $r['PostDefID'] === null ? null : (int)$r['PostDefID'], 'manuel' => (bool)$r['Manuel'],
        'anden' => $r['PostDefID'] !== null && (int)$r['PostDefID'] !== $defId && (int)$r['PostDefID'] > 0 ? (string)$r['AndenPost'] : '',
        'k' => k_for_date($r['Dato']),
    ], $rows);

    $st = $pdo->prepare('SELECT Moenster FROM ' . t('PostMatch') . ' WHERE PostDefID = ? ORDER BY ID');
    $st->execute([$defId]);
    $regler = $st->fetchAll(PDO::FETCH_COLUMN);

    $st = $pdo->prepare('SELECT VariabeltBeloeb FROM ' . t('DefIndstilling') . ' WHERE PostDefID = ?');
    $st->execute([$defId]);
    $variabel = (bool)$st->fetchColumn();

    // Faktisk betalt pr. måned: sidste år (de 12 måneder før den aktuelle) og de kommende 12
    $status = match_status($k0 - 12, $k0 + 11)[$defId] ?? [];
    $maaneder = [];
    for ($k = $k0 - 12; $k <= $k0 + 11; $k++) $maaneder[] = ['k' => $k, 'label' => k_label($k), 'betalt' => $status[$k]['betalt'] ?? null];
    $aeldste = $poster ? end($poster)['dato'] : null;

    return ['aktiv' => true, 'konto' => $konto, 'poster' => $poster, 'regler' => $regler, 'variabel' => $variabel,
        'maaneder' => $maaneder, 'aeldste' => $aeldste];
}

/**
 * Gemmer valget fra dialogen.
 * $valgte: postering-ID'er, der hører til posten. $fravalgte: ID'er, der tidligere hørte til posten, men nu er fravalgt.
 * $regler: den fulde liste af genkendelsesregler for posten.
 */
function match_save(int $defId, array $valgte, array $fravalgte, array $regler, bool $variabel): void
{
    if (!bank_tables_ok()) throw new RuntimeException('Bank-tabellerne er ikke sat op i config.php.');
    $pdo = db();
    $nr = budget_nr();
    // Kun posteringer på dette budgets egne bankkonti, og ikke posteringer, et andet budget har koblet til sine poster
    $hent = $pdo->prepare('SELECT bp.ID, bp.Dato, d.BudgetNr AS DefBudget FROM ' . t('BankPostering') . ' bp
        JOIN ' . t('BankKonto') . ' bk ON bk.Kontonummer = bp.Kontonummer AND bk.BudgetNr = ?
        LEFT JOIN ' . t('PosteringDef') . ' pd ON pd.BankPosteringID = bp.ID AND pd.PostDefID > 0
        LEFT JOIN ' . t('Def') . ' d ON d.ID = pd.PostDefID
        WHERE bp.ID = ?');
    $up = $pdo->prepare('INSERT INTO ' . t('PosteringDef') . ' (BankPosteringID, PostDefID, Maaned, Aar, Manuel) VALUES (?,?,?,?,1)
        ON DUPLICATE KEY UPDATE PostDefID = VALUES(PostDefID), Maaned = VALUES(Maaned), Aar = VALUES(Aar), Manuel = 1');
    $pdo->beginTransaction();
    try {
        foreach ([[$valgte, $defId], [$fravalgte, 0]] as [$ids, $til]) {
            foreach ($ids as $id) {
                $hent->execute([$nr, (int)$id]);
                $p = $hent->fetch();
                if (!$p || ($p['DefBudget'] !== null && (int)$p['DefBudget'] !== $nr)) continue;
                $k = k_for_date($p['Dato']);
                $up->execute([$p['ID'], $til, k_month($k), k_year($k)]);
            }
        }
        $pdo->prepare('DELETE FROM ' . t('PostMatch') . ' WHERE PostDefID = ?')->execute([$defId]);
        $ins = $pdo->prepare('INSERT INTO ' . t('PostMatch') . ' (PostDefID, Moenster) VALUES (?,?)');
        foreach (array_unique(array_filter(array_map(fn($r) => mb_substr(trim((string)$r), 0, 255), $regler))) as $r) $ins->execute([$defId, $r]);
        $pdo->prepare('INSERT INTO ' . t('DefIndstilling') . ' (PostDefID, VariabeltBeloeb) VALUES (?,?) ON DUPLICATE KEY UPDATE VariabeltBeloeb = VALUES(VariabeltBeloeb)')
            ->execute([$defId, $variabel ? 1 : 0]);
        // Automatiske koblinger til posten, der ikke længere passer til en regel, fjernes, så reglerne kan køre forfra
        $pdo->prepare('DELETE pd FROM ' . t('PosteringDef') . ' pd JOIN ' . t('Def') . ' d ON d.ID = pd.PostDefID
                       WHERE pd.PostDefID = ? AND d.BudgetNr = ? AND pd.Manuel = 0')->execute([$defId, $nr]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    match_apply_rules();
}

/** Gemmer kontoindstillinger fra Bank-siden: [kontonummer => ['navn', 'orden']] og hvilken der er budgetkonto. */
function bankkonti_save(array $konti, ?string $budget): void
{
    if (!bank_tables_ok()) throw new RuntimeException('Bank-tabellerne er ikke sat op i config.php.');
    $pdo = db();
    $nr = budget_nr();
    $up = $pdo->prepare('INSERT INTO ' . t('BankKonto') . ' (BudgetNr, Kontonummer, Navn, Orden, Budgetkonto) VALUES (?,?,?,?,?)
        ON DUPLICATE KEY UPDATE Navn = VALUES(Navn), Orden = VALUES(Orden), Budgetkonto = VALUES(Budgetkonto)');
    foreach ($konti as $kontonr => $v) {
        $up->execute([$nr, mb_substr((string)$kontonr, 0, 64), mb_substr(trim((string)($v['navn'] ?? '')), 0, 50), (int)($v['orden'] ?? 0),
            (string)$kontonr === (string)$budget ? 1 : 0]);
    }
    match_apply_rules();
}
