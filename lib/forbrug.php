<?php
declare(strict_types=1);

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

/**
 * Udgifter pr. butik for en konto i de seneste $dage dage.
 * Returnerer ['butikker' => [...sorteret efter forbrug], 'total', 'antal', 'fra', 'til', 'foerste' (ældste gemte dato)].
 */
function forbrug_data(string $konto, int $dage): array
{
    $tz = new DateTimeZone('Europe/Copenhagen');
    $til = new DateTimeImmutable('today', $tz);
    $fra = $til->modify('-' . ($dage - 1) . ' days');
    $st = db()->prepare('SELECT Dato, Beloeb, Tekst, Modpart FROM ' . t('BankPostering') . '
        WHERE Kontonummer = ? AND Dato BETWEEN ? AND ? AND Beloeb < 0 AND Reserveret = 0 ORDER BY Dato DESC, ID DESC');
    $st->execute([$konto, $fra->format('Y-m-d'), $til->format('Y-m-d')]);
    $butikker = [];
    $total = 0.0;
    $antal = 0;
    foreach ($st->fetchAll() as $r) {
        $navn = butik_navn((string)$r['Tekst'], (string)$r['Modpart']);
        $b = -(float)$r['Beloeb'];
        $butikker[$navn] ??= ['navn' => $navn, 'sum' => 0.0, 'antal' => 0, 'poster' => []];
        $butikker[$navn]['sum'] += $b;
        $butikker[$navn]['antal']++;
        $butikker[$navn]['poster'][] = ['dato' => $r['Dato'], 'beloeb' => $b, 'tekst' => (string)$r['Tekst']];
        $total += $b;
        $antal++;
    }
    usort($butikker, fn($a, $b) => $b['sum'] <=> $a['sum']);
    $st = db()->prepare('SELECT MIN(Dato) FROM ' . t('BankPostering') . ' WHERE Kontonummer = ?');
    $st->execute([$konto]);
    return ['butikker' => $butikker, 'total' => $total, 'antal' => $antal,
        'fra' => $fra->format('Y-m-d'), 'til' => $til->format('Y-m-d'), 'foerste' => $st->fetchColumn() ?: null];
}
