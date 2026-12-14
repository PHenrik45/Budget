<?php
declare(strict_types=1);

// Filen må kun includes, aldrig kaldes direkte
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

/*
 * Kreditkort (fx Visa Credit): køb og tilbageførsler samles fra skæringsdag til skæringsdag
 * (fx 21.11.–20.12.; posteringer på selve skæringsdagen hører til perioden, der slutter), og summen trækkes
 * omkring trækdagen i den følgende måned.
 *
 * Indstillingerne ligger i kolonner på BankKonto: Kreditkort, Skaeringsdag, Traekdag, TraekTekst.
 * Posteringerne er de gemte i BankPostering (bogførte) + de reserverede fra seneste hentning.
 *
 * Indbetalingen til kortet (selve trækket) tælles ikke med i summen. Den genkendes som en indbetaling, der
 *   – indeholder en af søgeteksterne (TraekTekst, adskilt af ;), eller
 *   – nævner kontonummeret på en af dine andre konti, eller
 *   – har præcis (±1 kr.) beløbet for en afsluttet periode og ligger tæt på dens trækdag.
 */

const KK_HISTORIK = 4;   // antal tidligere perioder, der vises

function kk_ok(): bool
{
    static $ok = null;
    if ($ok !== null) return $ok;
    if (!bank_tables_ok()) return $ok = false;
    try {
        $cols = array_column(db()->query('SHOW COLUMNS FROM ' . t('BankKonto'))->fetchAll(), 'Field');
    } catch (Throwable) {
        return $ok = false;
    }
    return $ok = !array_diff(['Kreditkort', 'Skaeringsdag', 'Traekdag', 'TraekTekst'], $cols);
}

/** Datoen med dagnummer $dag i samme måned som $d (begrænset til månedens sidste dag). */
function kk_dag(DateTimeImmutable $d, int $dag): DateTimeImmutable
{
    $d = $d->modify('first day of this month');
    return $d->setDate((int)$d->format('Y'), (int)$d->format('n'), max(1, min($dag, (int)$d->format('t'))));
}

/** Slutdatoen for den periode, en dato hører til. */
function kk_slut(DateTimeImmutable $d, int $skaering): DateTimeImmutable
{
    $s = kk_dag($d, $skaering);
    return $d->format('Y-m-d') <= $s->format('Y-m-d') ? $s : kk_dag($d->modify('first day of next month'), $skaering);
}

/** Første trækdag efter periodens slutdato. */
function kk_traek(DateTimeImmutable $slut, int $traekdag): DateTimeImmutable
{
    $t = kk_dag($slut, $traekdag);
    return $t > $slut ? $t : kk_dag($slut->modify('first day of next month'), $traekdag);
}

/** Danske bankdage er lukket: weekender, nytårsdag, påske, Kr. himmelfart + fredagen efter, 2. pinsedag, grundlovsdag, 24.–26. og 31. dec. */
function kk_lukkedag(DateTimeImmutable $d): ?string
{
    if ((int)$d->format('N') >= 6) return (int)$d->format('N') === 6 ? 'lørdag' : 'søndag';
    $md = $d->format('m-d');
    $faste = ['01-01' => 'nytårsdag', '06-05' => 'grundlovsdag', '12-24' => 'juleaften', '12-25' => 'juledag', '12-26' => '2. juledag', '12-31' => 'nytårsaften'];
    if (isset($faste[$md])) return $faste[$md];
    // Påskedag (gregoriansk, Meeus/Jones/Butcher)
    $y = (int)$d->format('Y');
    $a = $y % 19; $b = intdiv($y, 100); $c = $y % 100; $dd = intdiv($b, 4); $e = $b % 4; $f = intdiv($b + 8, 25);
    $g = intdiv($b - $f + 1, 3); $h = (19 * $a + $b - $dd - $g + 15) % 30; $i = intdiv($c, 4); $k = $c % 4;
    $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7; $m = intdiv($a + 11 * $h + 22 * $l, 451);
    $paaske = new DateTimeImmutable(sprintf('%04d-%02d-%02d', $y, intdiv($h + $l - 7 * $m + 114, 31), (($h + $l - 7 * $m + 114) % 31) + 1), $d->getTimezone());
    $dage = (int)$paaske->diff($d->setTime(0, 0))->format('%r%a');
    $bevaegelige = [-3 => 'skærtorsdag', -2 => 'langfredag', 1 => '2. påskedag', 39 => 'Kr. himmelfartsdag', 40 => 'banklukkedag', 50 => '2. pinsedag'];
    return $bevaegelige[$dage] ?? null;
}

/** Første bankdag på eller efter datoen (trækket flyttes til næste bankdag, hvis trækdagen er lukket). */
function kk_bankdag(DateTimeImmutable $d): DateTimeImmutable
{
    for ($i = 0; $i < 10 && kk_lukkedag($d) !== null; $i++) $d = $d->modify('+1 day');
    return $d;
}

function kk_cifre(string $s): string
{
    return preg_replace('/\D+/', '', $s);
}

/** Kreditkortenes indstillinger (kontonummer => række). */
function kk_konti(): array
{
    if (!kk_ok()) return [];
    $st = db()->prepare('SELECT * FROM ' . t('BankKonto') . ' WHERE BudgetNr = ? AND Kreditkort <> 0 ORDER BY Orden');
    $st->execute([budget_nr()]);
    $out = [];
    foreach ($st->fetchAll() as $r) $out[(string)$r['Kontonummer']] = $r;
    return $out;
}

/**
 * Perioder for et kreditkort: de kommende træk og de seneste afsluttede.
 * $reserverede: de reserverede posteringer fra seneste hentning (format som eb_transaction()).
 * $egneKonti: kontonumre på dine andre konti (bruges til at genkende indbetalingen).
 */
function kk_data(array $indst, array $reserverede, array $egneKonti, ?DateTimeImmutable $idag = null): array
{
    $tz = new DateTimeZone('Europe/Copenhagen');
    $idag ??= new DateTimeImmutable('today', $tz);
    $sk = max(1, min(31, (int)$indst['Skaeringsdag']));
    $td = max(1, min(31, (int)$indst['Traekdag']));
    $nr = (string)$indst['Kontonummer'];

    // Perioderne: fra KK_HISTORIK perioder tilbage til og med de to næste træk
    $aaben = kk_slut($idag, $sk);
    $slutter = [];
    $s = $aaben;
    for ($i = 0; $i < KK_HISTORIK + 1; $i++) {
        array_unshift($slutter, $s);
        $s = kk_dag($s->modify('first day of last month'), $sk);
    }
    $s = $aaben;
    while (true) {   // læg perioder til, til to træk ligger i dag eller senere
        $kommende = array_filter($slutter, fn($e) => kk_traek($e, $td) >= $idag);
        if (count($kommende) >= 2) break;
        $s = kk_dag($s->modify('first day of next month'), $sk);
        $slutter[] = $s;
    }
    $perioder = [];
    $forrige = kk_dag($slutter[0]->modify('first day of last month'), $sk);
    foreach ($slutter as $e) {
        $perioder[$e->format('Y-m-d')] = [
            'start' => $forrige->modify('+1 day')->format('Y-m-d'), 'slut' => $e->format('Y-m-d'),
            'traek' => kk_traek($e, $td)->format('Y-m-d'),
            'bankdag' => kk_bankdag(kk_traek($e, $td))->format('Y-m-d'),
            'lukket_grund' => kk_lukkedag(kk_traek($e, $td)),
            'sum' => 0.0, 'reserveret' => 0.0, 'poster' => [], 'trukket' => null, 'betalinger' => [],
        ];
        $forrige = $e;
    }
    $fra = reset($perioder)['start'];

    // Bogførte posteringer fra databasen
    $st = db()->prepare('SELECT ID, Dato, Beloeb, Tekst, Modpart FROM ' . t('BankPostering') . ' WHERE Kontonummer = ? AND Dato >= ? ORDER BY Dato, ID');
    $st->execute([$nr, $fra]);
    $poster = array_map(fn($r) => ['dato' => $r['Dato'], 'beloeb' => (float)$r['Beloeb'], 'tekst' => (string)$r['Tekst'],
        'modpart' => (string)$r['Modpart'], 'reserveret' => false], $st->fetchAll());
    foreach ($reserverede as $t) {
        $raa = $t['raa'] ?? [];
        $dato = $t['dato'] ?: (string)($raa['transaction_date'] ?? $raa['value_date'] ?? '') ?: $idag->format('Y-m-d');
        $poster[] = ['dato' => $dato, 'beloeb' => (float)$t['beloeb'], 'tekst' => (string)$t['tekst'], 'modpart' => (string)$t['modpart'], 'reserveret' => true];
    }

    // Genkendelse af indbetalingen (trækket) på tekst eller egne kontonumre
    $soeg = array_values(array_filter(array_map(fn($x) => mb_strtolower(trim($x)), explode(';', (string)$indst['TraekTekst']))));
    $egne = array_values(array_filter(array_map(fn($x) => substr(kk_cifre((string)$x), -8), $egneKonti), fn($x) => strlen($x) >= 6));
    $erBetaling = function (array $p) use ($soeg, $egne): bool {
        if ($p['beloeb'] <= 0 || $p['reserveret']) return false;
        $txt = mb_strtolower($p['tekst'] . ' ' . $p['modpart']);
        foreach ($soeg as $q) if (str_contains($txt, $q)) return true;
        $cifre = kk_cifre($txt);
        foreach ($egne as $q) if (str_contains($cifre, $q)) return true;
        return false;
    };
    $periodeFor = fn(string $dato) => kk_slut(new DateTimeImmutable($dato, $tz), $sk)->format('Y-m-d');
    // Den periode, hvis trækdag ligger tættest på datoen (højst 15 dage væk)
    $traekFor = function (string $dato) use (&$perioder): ?string {
        $bedst = null;
        $afst = 16;
        foreach ($perioder as $key => $p) {
            $d = abs((strtotime($dato) - strtotime($p['bankdag'])) / 86400);
            if ($d < $afst) { $afst = $d; $bedst = $key; }
        }
        return $bedst;
    };

    $betalinger = [];
    $koeb = [];
    foreach ($poster as $p) ($erBetaling($p) ? $betalinger[] = $p : $koeb[] = $p);
    $summer = function () use (&$perioder, &$koeb, $periodeFor) {
        foreach ($perioder as &$per) { $per['sum'] = 0.0; $per['reserveret'] = 0.0; $per['poster'] = []; }
        unset($per);
        foreach ($koeb as $p) {
            $key = $periodeFor($p['dato']);
            if (!isset($perioder[$key])) continue;
            $perioder[$key]['poster'][] = $p;
            $perioder[$key][$p['reserveret'] ? 'reserveret' : 'sum'] -= $p['beloeb'];
        }
    };
    $summer();
    // Indbetalinger med præcis beløbet for en afsluttet periode tæt på dens trækdag (ældste først)
    foreach ($koeb as $i => $p) {
        if ($p['beloeb'] <= 0 || $p['reserveret'] || !($key = $traekFor($p['dato']))) continue;
        $per = $perioder[$key];
        if ($per['slut'] < $p['dato'] && $per['sum'] > 0 && abs($per['sum'] - $p['beloeb']) < 1) {
            $betalinger[] = $p;
            unset($koeb[$i]);
            $summer();   // så den næste periodes sum er uden denne indbetaling
        }
    }
    foreach ($betalinger as $b) {
        if (!($key = $traekFor($b['dato']))) continue;
        $perioder[$key]['trukket'] = ($perioder[$key]['trukket'] ?? 0) + $b['beloeb'];
        $perioder[$key]['betalinger'][] = $b;
    }

    $iso = $idag->format('Y-m-d');
    $kommende = $tidligere = [];
    foreach ($perioder as $per) {
        usort($per['poster'], fn($a, $b) => strcmp($b['dato'], $a['dato']));
        if ($per['start'] > $iso) $per['status'] = 'fremtid';
        elseif ($per['slut'] >= $iso) $per['status'] = 'aaben';
        elseif ($per['trukket'] !== null) $per['status'] = 'trukket';
        elseif ($per['bankdag'] >= $idag->modify('-5 days')->format('Y-m-d')) $per['status'] = 'lukket';
        else $per['status'] = 'ukendt';
        if (in_array($per['status'], ['fremtid', 'aaben', 'lukket'], true)) $kommende[] = $per;
        elseif ($per['poster'] || $per['betalinger']) $tidligere[] = $per;   // tomme gamle perioder vises ikke
    }
    return ['kommende' => $kommende, 'tidligere' => array_reverse(array_slice($tidligere, -KK_HISTORIK))];
}

/** Gemmer kreditkortindstillingerne fra Kontoindstillinger. */
function kk_save(array $konti): void
{
    if (!kk_ok()) return;
    $up = db()->prepare('UPDATE ' . t('BankKonto') . ' SET Kreditkort = ?, Skaeringsdag = ?, Traekdag = ?, TraekTekst = ? WHERE BudgetNr = ? AND Kontonummer = ?');
    foreach ($konti as $kontonr => $v) {
        $up->execute([!empty($v['kreditkort']) ? 1 : 0, max(1, min(31, (int)($v['skaering'] ?? 20) ?: 20)), max(1, min(31, (int)($v['traek'] ?? 1) ?: 1)),
            mb_substr(trim((string)($v['traektekst'] ?? '')), 0, 100), budget_nr(), mb_substr((string)$kontonr, 0, 64)]);
    }
}

/** Dato som "4. jan 2027". */
function kk_dato_lang(string $d): string
{
    static $md = ['', 'jan', 'feb', 'mar', 'apr', 'maj', 'jun', 'jul', 'aug', 'sep', 'okt', 'nov', 'dec'];
    return (int)substr($d, 8, 2) . '. ' . $md[(int)substr($d, 5, 2)] . ' ' . substr($d, 0, 4);
}

/**
 * Alle kreditkort med deres perioder, ud fra de gemte data (kalder ikke banken). Bruges på Forsiden.
 * Returnerer [['nummer', 'navn', 'data' => kk_data()], ...]
 */
function kk_oversigt(): array
{
    $kort = kk_konti();
    if (!$kort) return [];
    $meta = bankkonti_meta();
    $cache = function_exists('eb_load') ? eb_load('bank_cache.json') : [];
    $bankNavn = $reserverede = [];
    foreach ($cache['konti'] ?? [] as $k) {
        $nr = (string)($k['nummer'] ?? '');
        $bankNavn[$nr] = (string)($k['navn'] ?? '');
        $reserverede[$nr] = array_values(array_filter($k['poster'] ?? [], fn($t) => ($t['status'] ?? '') === 'PDNG'));
    }
    $out = [];
    foreach ($kort as $nr => $indst) {
        $egne = array_values(array_filter(array_map('strval', array_keys($meta)), fn($n) => $n !== (string)$nr));
        $out[] = [
            'nummer' => (string)$nr,
            'navn' => $indst['Navn'] !== '' ? $indst['Navn'] : (($bankNavn[$nr] ?? '') ?: 'Kreditkort ' . $nr),
            'data' => kk_data($indst, $reserverede[$nr] ?? [], $egne),
        ];
    }
    return $out;
}
