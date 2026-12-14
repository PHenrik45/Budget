<?php
declare(strict_types=1);

// Filen må kun includes, aldrig kaldes direkte
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

/*
 * Forbrugsanalyse: udgifter på en bankkonto lagt sammen pr. butik over en valgt periode.
 * Bruger posteringerne gemt i BankPostering (se lib/match.php), så banken ikke kaldes.
 */

const FORBRUG_PERIODER = [7 => '1 uge', 14 => '2 uger', 30 => '1 måned', 91 => '3 måneder', 182 => '6 måneder', 365 => '1 år'];

/**
 * Butikkens navn ud fra posteringen: modparten, hvis banken sender den, ellers teksten renset for
 * kortbetalingspræfikser, datoer, klokkeslæt og numre, så alle køb i samme butik lægges sammen.
 */
function butik_navn(string $tekst, string $modpart): string
{
    $s = trim($modpart) !== '' ? $modpart : $tekst;
    $s = mb_strtoupper(trim($s));
    // Jyske Bank: posteringer starter ofte med "DK 12345" (fem cifre, forskellige fra gang til gang)
    $dkKode = '/^DK\s*\d{5}\b\s*/u';
    $s = preg_replace($dkKode, '', $s);
    // Typiske præfikser på kortbetalinger og overførsler
    $s = preg_replace('/^(DANKORT-NOTA|DANKORT|VISA\/DANKORT|VISA DANKORT|VISA-KØB|VISA|MASTERCARD|MC\/MAESTRO|MC|MAESTRO|NOTA|KØB|KORTKØB|MOBILEPAY:?|MOBILEPAY)\s+/u', '', $s);
    $s = preg_replace($dkKode, '', $s);   // også hvis koden står efter et kortpræfiks
    $s = preg_replace('/^\d+\s*X\s+/u', '', $s);                                    // "2 X NETFLIX"
    $s = preg_replace('/[*#]+\s*\d+/u', ' ', $s);                                   // kortnumre som *1234
    $s = preg_replace('/(?<![\w-])\d{1,2}[.\/-]\d{1,2}([.\/-]\d{2,4})?(?![\w-])/u', ' ', $s);   // datoer
    $s = preg_replace('/(?<![\w-])\d{1,2}:\d{2}(?![\w-])/u', ' ', $s);              // klokkeslæt
    $s = trim(preg_replace('/\s+/u', ' ', $s));
    // Tal til sidst er typisk butiks- eller terminalnumre ("NETTO 1234"); tal inde i navnet bevares ("REMA 1000 AARHUS").
    // Kendte butiksnavne med tal beskyttes, så "REMA 1000 4421" bliver "REMA 1000".
    $kendte = ['REMA 1000', 'Q8', '7-ELEVEN', 'BILKA ONE'];
    foreach ($kendte as $i => $navn) $s = str_replace($navn, "\u{1}$i\u{1}", $s);
    $s = preg_replace('/(\s+\d+)+$/u', '', $s);
    foreach ($kendte as $i => $navn) $s = str_replace("\u{1}$i\u{1}", $navn, $s);
    $s = trim(preg_replace('/[*#]+/u', ' ', $s), " -.,/");
    $s = preg_replace('/\s+/u', ' ', $s);
    return $s !== '' ? mb_substr($s, 0, 60) : '(uden tekst)';
}

const FORBRUG_UKATEGORISERET = 'Ukategoriseret';

// ---------------------------------------------------------------- regler (tabellen ForbrugRegel)
// En regel: søgetekst (posteringens tekst eller modpart skal indeholde den), butiksnavn og kategori.
// Har flere regler match, vinder den længste søgetekst (den mest præcise).

function forbrug_regler_ok(): bool
{
    return has_table('ForbrugRegel');
}

function forbrug_regler(): array
{
    if (!forbrug_regler_ok()) return [];
    $st = db()->prepare('SELECT * FROM ' . t('ForbrugRegel') . ' WHERE BudgetNr = ? ORDER BY Kategori, Butik, Moenster');
    $st->execute([budget_nr()]);
    return $st->fetchAll();
}

/** Kendte kategorier (til forslag i kategorifeltet). */
function forbrug_kategorier(): array
{
    if (!forbrug_regler_ok()) return [];
    $st = db()->prepare('SELECT DISTINCT Kategori FROM ' . t('ForbrugRegel') . " WHERE BudgetNr = ? AND Kategori <> '' ORDER BY Kategori");
    $st->execute([budget_nr()]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Butik og kategori for en postering: første (længste) regel, hvis søgetekst findes i teksten eller modparten,
 * ellers det automatisk rensede navn og kategorien "Ukategoriseret".
 */
function forbrug_klassificer(string $tekst, string $modpart, array $regler): array
{
    $hay = mb_strtoupper($tekst . ' ' . $modpart);
    foreach ($regler as $r) {
        $m = mb_strtoupper(trim((string)$r['Moenster']));
        if ($m !== '' && str_contains($hay, $m)) {
            $butik = trim((string)$r['Butik']) !== '' ? trim((string)$r['Butik']) : trim((string)$r['Moenster']);
            $kat = trim((string)$r['Kategori']) !== '' ? trim((string)$r['Kategori']) : FORBRUG_UKATEGORISERET;
            return ['butik' => $butik, 'kategori' => $kat, 'regel' => (int)$r['ID']];
        }
    }
    return ['butik' => butik_navn($tekst, $modpart), 'kategori' => FORBRUG_UKATEGORISERET, 'regel' => null];
}

function forbrug_regel_gem(int $id, string $moenster, string $butik, string $kategori): int
{
    $moenster = mb_substr(trim($moenster), 0, 100);
    if ($moenster === '') throw new RuntimeException('Søgeteksten mangler');
    $butik = mb_substr(trim($butik), 0, 60);
    $kategori = mb_substr(trim($kategori), 0, 60);
    $pdo = db();
    if ($id) {
        $chk = $pdo->prepare('SELECT 1 FROM ' . t('ForbrugRegel') . ' WHERE ID = ? AND BudgetNr = ?');
        $chk->execute([$id, budget_nr()]);
        if (!$chk->fetchColumn()) throw new RuntimeException('Reglen findes ikke');
        $st = $pdo->prepare('UPDATE ' . t('ForbrugRegel') . ' SET Moenster = ?, Butik = ?, Kategori = ? WHERE ID = ? AND BudgetNr = ?');
        $st->execute([$moenster, $butik, $kategori, $id, budget_nr()]);
        return $id;
    }
    $pdo->prepare('INSERT INTO ' . t('ForbrugRegel') . ' (BudgetNr, Moenster, Butik, Kategori) VALUES (?,?,?,?)')
        ->execute([budget_nr(), $moenster, $butik, $kategori]);
    return (int)$pdo->lastInsertId();
}

function forbrug_regel_slet(int $id): void
{
    $st = db()->prepare('DELETE FROM ' . t('ForbrugRegel') . ' WHERE ID = ? AND BudgetNr = ?');
    $st->execute([$id, budget_nr()]);
    if (!$st->rowCount()) throw new RuntimeException('Reglen findes ikke');
}

// ---------------------------------------------------------------- analyse

/**
 * Udgifter for en konto i de seneste $dage dage, lagt sammen pr. butik og pr. kategori.
 * Returnerer ['butikker' => [...], 'kategorier' => [...], 'total', 'antal', 'fra', 'til', 'foerste' (ældste gemte dato)].
 */
function forbrug_data(string $konto, int $dage): array
{
    // Kun dette budgets egne bankkonti
    if (!isset(bankkonti_meta()[$konto])) return ['butikker' => [], 'kategorier' => [], 'total' => 0.0, 'antal' => 0, 'fra' => '', 'til' => '', 'foerste' => null];
    $tz = new DateTimeZone('Europe/Copenhagen');
    $til = new DateTimeImmutable('today', $tz);
    $fra = $til->modify('-' . ($dage - 1) . ' days');
    $st = db()->prepare('SELECT Dato, Beloeb, Tekst, Modpart FROM ' . t('BankPostering') . '
        WHERE Kontonummer = ? AND Dato BETWEEN ? AND ? AND Beloeb < 0 AND Reserveret = 0 ORDER BY Dato DESC, ID DESC');
    $st->execute([$konto, $fra->format('Y-m-d'), $til->format('Y-m-d')]);
    $regler = forbrug_regler();
    usort($regler, fn($a, $b) => mb_strlen((string)$b['Moenster']) <=> mb_strlen((string)$a['Moenster']));
    $butikker = $kategorier = [];
    $total = 0.0;
    $antal = 0;
    foreach ($st->fetchAll() as $r) {
        $k = forbrug_klassificer((string)$r['Tekst'], (string)$r['Modpart'], $regler);
        $navn = $k['butik'];
        $b = -(float)$r['Beloeb'];
        $butikker[$navn] ??= ['navn' => $navn, 'kategori' => $k['kategori'], 'regel' => $k['regel'], 'sum' => 0.0, 'antal' => 0, 'poster' => []];
        $butikker[$navn]['sum'] += $b;
        $butikker[$navn]['antal']++;
        $butikker[$navn]['poster'][] = ['dato' => $r['Dato'], 'beloeb' => $b, 'tekst' => (string)$r['Tekst']];
        $kategorier[$k['kategori']] ??= ['navn' => $k['kategori'], 'sum' => 0.0, 'antal' => 0, 'butikker' => []];
        $kategorier[$k['kategori']]['sum'] += $b;
        $kategorier[$k['kategori']]['antal']++;
        $kategorier[$k['kategori']]['butikker'][$navn] = ($kategorier[$k['kategori']]['butikker'][$navn] ?? 0) + $b;
        $total += $b;
        $antal++;
    }
    usort($butikker, fn($a, $b) => $b['sum'] <=> $a['sum']);
    foreach ($kategorier as &$kat) arsort($kat['butikker']);
    unset($kat);
    usort($kategorier, fn($a, $b) => $b['sum'] <=> $a['sum']);
    $st = db()->prepare('SELECT MIN(Dato) FROM ' . t('BankPostering') . ' WHERE Kontonummer = ?');
    $st->execute([$konto]);
    return ['butikker' => $butikker, 'kategorier' => $kategorier, 'total' => $total, 'antal' => $antal,
        'fra' => $fra->format('Y-m-d'), 'til' => $til->format('Y-m-d'), 'foerste' => $st->fetchColumn() ?: null];
}
