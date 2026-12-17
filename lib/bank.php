<?php
declare(strict_types=1);

// Filen må kun includes, aldrig kaldes direkte
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; }

/*
 * Bankdata via Enable Banking (PSD2 kontoinformation).
 *
 * Opsætning i config.php:
 *   'enablebanking' => [
 *       'app_id'   => '<Application ID fra Enable Bankings kontrolpanel>',
 *       'key_file' => 'Cert/<Application ID>.pem',   // relativ til sidens mappe eller fuld sti
 *       'bank'     => 'Jyske Bank',                  // valgfri, standard Jyske Bank
 *       'country'  => 'DK',                          // valgfri, standard DK
 *   ],
 *
 * Forbindelsen (session-ID og konti) gemmes i data/bank.json, og hentede data gemmes i data/bank_cache.json
 * og hentes automatisk igen én gang om dagen efter kl. 7. Mappen data/ er spærret for webadgang og ligger ikke i git.
 */

const EB_API = 'https://api.enablebanking.com';
const EB_REFRESH_HOUR = 7;             // bankdata hentes automatisk én gang om dagen, første gang efter kl. 7
const EB_TX_DAYS = 90;                 // posteringer så langt tilbage
const EB_HISTORY_DAYS = 395;           // første hentning efter ny forbindelse: ca. 13 måneder, hvis banken tillader det

function eb_config(): ?array
{
    $c = config()['enablebanking'] ?? null;
    if (!is_array($c) || empty($c['app_id']) || empty($c['key_file'])) return null;
    $file = (string)$c['key_file'];
    if ($file[0] !== '/') $file = dirname(__DIR__) . '/' . $file;
    return [
        'app_id' => (string)$c['app_id'],
        'key_file' => $file,
        'bank' => (string)($c['bank'] ?? 'Jyske Bank'),
        'country' => (string)($c['country'] ?? 'DK'),
        'api' => rtrim((string)($c['api_url'] ?? EB_API), '/'),
    ];
}

/**
 * Filen til et budgets bankdata: bank.json → data/bank_<BudgetNr>.json (forbindelse, gemte data og ventende
 * godkendelse ligger pr. budget, så brugere med hvert sit budget har hver sin bankforbindelse).
 */
function eb_data_file(string $name): string
{
    $dir = dirname(__DIR__) . '/data';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    // Mappen skal altid være spærret for webadgang, også hvis den er slettet og oprettet igen
    if (!is_file($dir . '/.htaccess')) @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
    eb_migrer_faelles($dir);
    return $dir . '/' . preg_replace('/\.json$/', '', $name) . '_' . budget_nr() . '.json';
}

/**
 * Før brugerstyringen lå der én fælles forbindelse (data/bank.json). Den hørte til det budget, siden dengang viste
 * (det laveste BudgetNr i Def), og flyttes én gang over til det budgets egne filer.
 */
function eb_migrer_faelles(string $dir): void
{
    static $tjekket = false;
    if ($tjekket || !is_file($dir . '/bank.json')) return;
    $tjekket = true;
    $nr = db()->query('SELECT MIN(BudgetNr) FROM ' . t('Def'))->fetchColumn();
    if ($nr === null || $nr === false) return;
    foreach (['bank', 'bank_cache'] as $n) {
        $fra = "$dir/$n.json";
        $til = "$dir/{$n}_" . (int)$nr . '.json';
        if (is_file($fra) && !is_file($til)) @rename($fra, $til);
        elseif (is_file($fra)) @unlink($fra);
    }
    @unlink($dir . '/bank_pending.json');
}

function eb_load(string $name): array
{
    $f = eb_data_file($name);
    if (!is_file($f)) return [];
    $d = json_decode((string)file_get_contents($f), true);
    return is_array($d) ? $d : [];
}

function eb_save(string $name, array $data): void
{
    $f = eb_data_file($name);
    if (file_put_contents($f, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX) === false) {
        throw new RuntimeException('Kunne ikke gemme ' . $name . ' i mappen data/. Tjek at mappen findes og er skrivbar.');
    }
    @chmod($f, 0600);
}

function b64url(string $s): string
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

/** JWT signeret med applikationens private nøgle (RS256), gyldig i en time. */
function eb_jwt(array $c): string
{
    if (!function_exists('openssl_sign')) throw new RuntimeException('PHP-udvidelsen openssl mangler på serveren.');
    if (!is_readable($c['key_file'])) throw new RuntimeException('Den private nøgle kan ikke læses: ' . basename($c['key_file']));
    $key = openssl_pkey_get_private((string)file_get_contents($c['key_file']));
    if (!$key) throw new RuntimeException('Den private nøgle er ugyldig.');
    $iat = time();
    $head = b64url(json_encode(['typ' => 'JWT', 'alg' => 'RS256', 'kid' => $c['app_id']]));
    $body = b64url(json_encode(['iss' => 'enablebanking.com', 'aud' => 'api.enablebanking.com', 'iat' => $iat, 'exp' => $iat + 3600]));
    if (!openssl_sign("$head.$body", $sig, $key, OPENSSL_ALGO_SHA256)) throw new RuntimeException('Kunne ikke signere adgangstoken.');
    return "$head.$body." . b64url($sig);
}

/** Kald til Enable Banking. Brugerens IP og browser sendes med, så banken ved, at brugeren selv er til stede. */
function eb_request(string $method, string $path, ?array $body = null, array $query = []): array
{
    // Afviser banken et kontokald med brugerens IP/browser, prøves det én gang uden. Lykkes det, sendes de
    // ikke med resten af denne sidevisning (nogle banker afviser fx IPv6-adresser).
    global $EB_UDEN_PSU;
    if (empty($EB_UDEN_PSU) || !str_starts_with($path, '/accounts/')) {
        try {
            return eb_request_raw($method, $path, $body, $query, true);
        } catch (RuntimeException $e) {
            if ($e->getCode() !== 400 || !str_starts_with($path, '/accounts/')) throw $e;
            try {
                $r = eb_request_raw($method, $path, $body, $query, false);
            } catch (RuntimeException) {
                throw $e;
            }
            $EB_UDEN_PSU = true;
            error_log('Budget bank: kald lykkedes først uden PSU-headere (' . client_ip() . ')');
            return $r;
        }
    }
    return eb_request_raw($method, $path, $body, $query, false);
}

function eb_request_raw(string $method, string $path, ?array $body, array $query, bool $psu): array
{
    $c = eb_config() ?? throw new RuntimeException('Enable Banking er ikke sat op i config.php.');
    $url = $c['api'] . $path . ($query ? '?' . http_build_query($query) : '');
    $headers = [
        'Authorization: Bearer ' . eb_jwt($c),
        'Accept: application/json',
    ];
    if ($psu && client_ip() !== '') {
        $headers[] = 'Psu-Ip-Address: ' . client_ip();
        $headers[] = 'Psu-User-Agent: ' . substr((string)($_SERVER['HTTP_USER_AGENT'] ?? 'Budget'), 0, 250);
    }
    $payload = $body === null ? null : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($payload !== null) $headers[] = 'Content-Type: application/json';

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 40,
        ]);
        if ($payload !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($raw === false) throw new RuntimeException('Ingen forbindelse til Enable Banking: ' . $err);
    } else {
        $ctx = stream_context_create(['http' => [
            'method' => $method, 'header' => implode("\r\n", $headers), 'content' => $payload ?? '',
            'ignore_errors' => true, 'timeout' => 40,
        ]]);
        $raw = @file_get_contents($url, false, $ctx);
        if ($raw === false) throw new RuntimeException('Ingen forbindelse til Enable Banking.');
        preg_match('#HTTP/\S+\s+(\d+)#', $http_response_header[0] ?? '', $m);
        $status = (int)($m[1] ?? 0);
    }
    $data = json_decode((string)$raw, true);
    if ($status < 200 || $status >= 300) {
        $msg = is_array($data) ? ($data['message'] ?? $data['error'] ?? '') : '';
        if (is_array($msg)) $msg = json_encode($msg, JSON_UNESCAPED_UNICODE);
        // Enable Banking sender ofte en fejlkode og bankens egen forklaring med – vis dem, så årsagen kan ses
        if (is_array($data)) {
            $ekstra = [];
            foreach (['error', 'code', 'detail', 'details'] as $f) {
                $v = $data[$f] ?? null;
                if ($v === null || $v === '' || $v === $msg || ($f === 'code' && (int)$v === $status)) continue;
                $ekstra[] = $f . ': ' . (is_scalar($v) ? (string)$v : json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
            if ($ekstra) $msg .= ' [' . mb_substr(implode('; ', $ekstra), 0, 400) . ']';
        } elseif (trim((string)$raw) !== '') {
            $msg = mb_substr(trim(strip_tags((string)$raw)), 0, 200);
        }
        throw new RuntimeException('Enable Banking svarede ' . $status . ($msg !== '' ? ': ' . $msg : ''), $status);
    }
    return is_array($data) ? $data : [];
}

/** Starter godkendelse hos banken. Returnerer adressen, brugeren skal sendes videre til. */
function eb_start(string $redirectUrl): string
{
    $c = eb_config() ?? throw new RuntimeException('Enable Banking er ikke sat op i config.php.');
    // Brug bankens længste tilladte samtykke, dog højst 180 dage
    $days = 180;
    try {
        foreach (eb_request('GET', '/aspsps', null, ['country' => $c['country'], 'psu_type' => 'personal'])['aspsps'] ?? [] as $a) {
            if (strcasecmp((string)$a['name'], $c['bank']) === 0 && !empty($a['maximum_consent_validity'])) {
                $days = max(1, min($days, intdiv((int)$a['maximum_consent_validity'], 86400)));
            }
        }
    } catch (RuntimeException) {
        $days = 90;
    }
    // Sikkerhedskoden (state) gemmes på serveren og ikke i sessionen: browseren sender ikke
    // sessionscookien (SameSite=Strict), når brugeren sendes tilbage fra bankens side.
    $state = bin2hex(random_bytes(16));
    eb_save('bank_pending.json', ['state' => $state, 'udloeber' => time() + 1800]);
    $res = eb_request('POST', '/auth', [
        'access' => ['valid_until' => gmdate('Y-m-d\TH:i:s\Z', time() + $days * 86400)],
        'aspsp' => ['name' => $c['bank'], 'country' => $c['country']],
        'state' => $state,
        'redirect_url' => $redirectUrl,
        'psu_type' => 'personal',
        'language' => 'da',
    ]);
    if (empty($res['url'])) throw new RuntimeException('Enable Banking returnerede ingen adresse til banken.');
    return (string)$res['url'];
}

/** Tjekker sikkerhedskoden fra bankens svar mod den gemte. Koden kan kun bruges én gang og gælder i 30 minutter. */
function eb_check_state(string $state): bool
{
    $p = eb_load('bank_pending.json');
    $ok = !empty($p['state']) && (int)($p['udloeber'] ?? 0) >= time() && hash_equals((string)$p['state'], $state);
    if ($ok) eb_save('bank_pending.json', []);
    return $ok;
}

/** Afslutter godkendelsen med koden fra banken og gemmer forbindelsen. */
function eb_finish(string $code): array
{
    $res = eb_request('POST', '/sessions', ['code' => $code]);
    if (empty($res['session_id'])) throw new RuntimeException('Enable Banking returnerede ingen session.');
    $konti = [];
    foreach ($res['accounts'] ?? [] as $a) {
        $konti[] = [
            'uid' => (string)$a['uid'],
            'navn' => (string)($a['name'] ?? $a['product'] ?? $a['details'] ?? 'Konto'),
            'nummer' => eb_account_number($a),
            'valuta' => (string)($a['currency'] ?? 'DKK'),
            'raa' => $a,   // alle felter, banken sendte ved forbindelsen (vises under "Vis detaljer")
        ];
    }
    $state = [
        'session_id' => (string)$res['session_id'],
        'gyldig_til' => (string)($res['access']['valid_until'] ?? ''),
        'bank' => (string)($res['aspsp']['name'] ?? ''),
        'konti' => $konti,
        'oprettet' => date('c'),
    ];
    eb_save('bank.json', $state);
    eb_save('bank_cache.json', []);
    return $state;
}

function eb_account_number(array $a): string
{
    if (!empty($a['account_id']['iban'])) return (string)$a['account_id']['iban'];
    foreach ($a['all_account_ids'] ?? [] as $id) if (!empty($id['identification'])) return (string)$id['identification'];
    return (string)($a['account_id']['other']['identification'] ?? '');
}

/** Afbryder forbindelsen hos Enable Banking og glemmer den lokalt. */
function eb_disconnect(): void
{
    $s = eb_load('bank.json');
    if (!empty($s['session_id'])) {
        try { eb_request('DELETE', '/sessions/' . rawurlencode($s['session_id'])); } catch (RuntimeException) { /* allerede udløbet */ }
    }
    eb_save('bank.json', []);
    eb_save('bank_cache.json', []);
}

/** Beløb fra API'et ("123.45") som kroner med fortegn ud fra CRDT/DBIT. */
function eb_amount(array $amount, ?string $indicator = null): float
{
    $v = (float)($amount['amount'] ?? 0);
    if ($indicator === 'DBIT' && $v > 0) $v = -$v;
    return $v;
}

/** Seneste tidspunkt kl. 7 (dansk tid), der er passeret: i dag kl. 7, eller i går kl. 7 hvis klokken er under 7. */
function eb_refresh_point(): int
{
    $tz = new DateTimeZone('Europe/Copenhagen');
    $nu = new DateTimeImmutable('now', $tz);
    $punkt = $nu->setTime(EB_REFRESH_HOUR, 0);
    if ($nu < $punkt) $punkt = $punkt->modify('-1 day');
    return $punkt->getTimestamp();
}

/** Om de gemte bankdata er fra efter seneste kl. 7 (eller et forsøg er gjort siden da). */
function eb_cache_fresh(array $cache): bool
{
    $senest = max(strtotime((string)($cache['hentet'] ?? '')) ?: 0, strtotime((string)($cache['forsoegt'] ?? '')) ?: 0);
    return $senest >= eb_refresh_point();
}

/**
 * Henter saldi og posteringer for alle tilknyttede konti. Uden $force bruges de gemte data, hvis de er hentet
 * efter seneste kl. 7, så banken kun kaldes automatisk én gang om dagen. "Opdater" henter altid.
 * Returnerer ['hentet' => tidspunkt, 'konti' => [...], 'fejl' => tekst|null]
 */
function eb_overview(bool $force = false): array
{
    $s = eb_load('bank.json');
    if (empty($s['session_id'])) return ['konti' => [], 'hentet' => null, 'fejl' => null];
    $cache = eb_load('bank_cache.json');
    if (!$force && !empty($cache) && eb_cache_fresh($cache)) return $cache;

    // Hver konto hentes for sig: fejler én konto (eller kun dens saldo/posteringer), vises de andre stadig,
    // og den fejlende konto beholder sine seneste gemte tal.
    $tidligere = [];
    foreach ($cache['konti'] ?? [] as $ck) $tidligere[$ck['uid'] ?? ''] = $ck;
    $out = ['hentet' => date('c'), 'konti' => [], 'fejl' => null];
    $fejl = [];
    $udloebet = false;
    $friskeData = false;
    $gemS = false;
    $tomme = 0;      // konti, hvor intet kunne hentes
    $sprunget = 0;   // konti, der ikke blev forsøgt, fordi banken afviser alt
    foreach ($s['konti'] as $i => $k) {
        $navn = $k['navn'] ?? 'Konto';
        $gammel = $tidligere[$k['uid']] ?? [];
        // Har banken afvist alt for de første to konti, spares kaldene for resten (de beholder deres gemte tal)
        if ($tomme >= 2 && !$friskeData) {
            $out['konti'][] = $k + ['raa_saldi' => $gammel['raa_saldi'] ?? null, 'saldi' => $gammel['saldi'] ?? [], 'poster' => $gammel['poster'] ?? []];
            $sprunget++;
            continue;
        }
        $saldoOk = false;
        $noter = function (string $hvad, RuntimeException $e) use (&$fejl, &$udloebet, $navn) {
            $fejl[] = "$navn ($hvad): " . $e->getMessage();
            if (in_array($e->getCode(), [401, 403], true)) $udloebet = true;
        };
        // Kontodetaljer hentes én gang pr. forbindelse (vises under "Vis detaljer")
        if (!array_key_exists('detaljer', $k)) {
            try {
                $k['detaljer'] = eb_request('GET', '/accounts/' . rawurlencode($k['uid']) . '/details');
            } catch (RuntimeException $e) {
                $k['detaljer'] = ['fejl' => $e->getMessage()];
            }
            $s['konti'][$i] = $k;
            $gemS = true;
        }
        // Saldo
        $saldi = $gammel['saldi'] ?? [];
        try {
            $balances = eb_request('GET', '/accounts/' . rawurlencode($k['uid']) . '/balances')['balances'] ?? [];
            $k['raa_saldi'] = $balances;
            $saldi = [];
            foreach ($balances as $b) {
                $saldi[] = ['type' => (string)($b['balance_type'] ?? ''), 'navn' => (string)($b['name'] ?? ''),
                    'beloeb' => eb_amount($b['balance_amount'] ?? []), 'dato' => (string)($b['reference_date'] ?? $b['last_change_date_time'] ?? '')];
            }
            $friskeData = true;
            $saldoOk = true;
        } catch (RuntimeException $e) {
            $noter('saldo', $e);
            $k['raa_saldi'] = $gammel['raa_saldi'] ?? null;
        }
        // Posteringer: første hentning efter en ny forbindelse forsøger op til 13 måneders historik.
        // Afviser banken det, prøves kortere perioder, til den accepterer.
        $poster = $gammel['poster'] ?? [];
        // Fejlede selv saldoen, er det banken, der er nede – så forsøges kun ét kald.
        $trappe = !$saldoOk ? [EB_TX_DAYS] : (empty($s['historik']) ? [EB_HISTORY_DAYS, 182, EB_TX_DAYS, 30] : [EB_TX_DAYS, 30]);
        $sidsteFejl = null;
        foreach ($trappe as $dage) {
            try {
                $poster = eb_fetch_transactions($k['uid'], $dage);
                $poster = eb_sorter_poster($poster);
                $k['dage_hentet'] = $dage;
                $sidsteFejl = null;
                $friskeData = true;
                break;
            } catch (RuntimeException $e) {
                $sidsteFejl = $e;
                if (in_array($e->getCode(), [401, 403], true)) break;   // samtykket er væk – ingen grund til at prøve kortere
            }
        }
        if ($sidsteFejl) $noter('posteringer', $sidsteFejl);
        if (!$saldoOk && $sidsteFejl) $tomme++;
        $out['konti'][] = $k + ['saldi' => $saldi, 'poster' => $poster];
    }
    // Den lange historik markeres først som hentet, når der faktisk er kommet data
    if (empty($s['historik']) && $friskeData) {
        $s['historik'] = true;
        $gemS = true;
    }
    if ($gemS) eb_save('bank.json', $s);
    if ($fejl && !$friskeData) {
        // Intet lykkedes for nogen konto: spørg Enable Banking, om forbindelsen stadig er godkendt hos banken
        $fejl = [eb_samlet_fejl($s, $fejl, $udloebet)];
    }
    if ($fejl) {
        $out['fejl'] = implode(' · ', $fejl);
        $out['udloebet'] = $udloebet;
        $out['delvis'] = $friskeData;   // nogle konti blev hentet, andre fejlede
        // Forsøget huskes, så en fejl ikke giver nye kald ved hver sidevisning (næste automatiske forsøg: kl. 7)
        $out['forsoegt'] = date('c');
        if (!$friskeData) $out['hentet'] = $cache['hentet'] ?? null;   // intet nyt hentet: behold tidspunktet for de gamle tal
    }
    // Posteringerne gemmes varigt og kobles til budgetposter (kræver bank-tabellerne)
    if ($friskeData && function_exists('bank_store')) {
        try {
            bank_store($out['konti']);
        } catch (Throwable $e) {
            error_log('Budget bank_store: ' . $e->getMessage());
        }
    }
    global $EB_UDEN_PSU;
    if (!empty($EB_UDEN_PSU)) $out['uden_psu'] = client_ip();
    eb_save('bank_cache.json', $out);
    return $out;
}

/**
 * Én samlet besked, når alle kald fejlede. Slår forbindelsens status op hos Enable Banking for at skelne
 * mellem et samtykke, banken har opsagt/udløbet, og en midlertidig fejl hos banken.
 */
function eb_samlet_fejl(array $s, array $fejl, bool &$udloebet): string
{
    $beskeder = array_values(array_unique(array_map(fn($f) => preg_replace('/^.*?\): /', '', $f), $fejl)));
    $grund = implode(' / ', $beskeder);
    try {
        $sess = eb_request('GET', '/sessions/' . rawurlencode($s['session_id']));
    } catch (RuntimeException $e) {
        if (in_array($e->getCode(), [401, 403, 404], true)) $udloebet = true;
        return "Banken afviste alle kald ($grund), og forbindelsens status kunne ikke slås op ({$e->getMessage()}).";
    }
    $status = strtoupper((string)($sess['status'] ?? ''));
    $gyldig = (string)($sess['access']['valid_until'] ?? $s['valid_until'] ?? '');
    $til = $gyldig !== '' && strtotime($gyldig) ? ' (gyldig til ' . date('d-m-Y', strtotime($gyldig)) . ')' : '';
    if ($status !== '' && $status !== 'AUTHORIZED') {
        $udloebet = true;
        return "Forbindelsen til banken er ikke længere gyldig – status hos Enable Banking: $status$til. Banken svarede: $grund.";
    }
    if ($gyldig !== '' && strtotime($gyldig) && strtotime($gyldig) < time()) {
        $udloebet = true;
        return "Samtykket udløb " . date('d-m-Y', strtotime($gyldig)) . ". Banken svarede: $grund.";
    }
    return "Banken afviste alle kald ($grund), selvom forbindelsen stadig er godkendt$til. "
        . 'Det er typisk en midlertidig fejl hos banken – prøv igen senere. Fortsætter det, så tryk på "Forny forbindelse" og godkend med MitID igen.';
}

/**
 * Forbindelsens tilstand ud fra de gemte filer (kalder ikke banken). Bruges til statuslinjen og mærket i menuen.
 * Returnerer null uden opsætning/forbindelse, ellers ['niveau' => gron|gul|roed, 'kort' => ..., 'tekst' => ...]
 */
function eb_status(): ?array
{
    if (!eb_config()) return null;
    $s = eb_load('bank.json');
    if (empty($s['session_id'])) return null;
    $c = eb_load('bank_cache.json');
    $tid = fn(?string $t) => $t && strtotime($t) ? date('d.m.Y H:i', strtotime($t)) : null;
    $hentet = $tid($c['hentet'] ?? null);
    $forsoegt = $tid($c['forsoegt'] ?? null);
    $sidst = $hentet ? "Seneste vellykkede hentning: $hentet." : 'Der er endnu ikke hentet data.';
    $gyldig = strtotime((string)($s['gyldig_til'] ?? '')) ?: null;
    $dage = $gyldig ? (int)floor(($gyldig - time()) / 86400) : null;

    if (!empty($c['udloebet']) || ($gyldig && $gyldig < time())) {
        return ['niveau' => 'roed', 'kort' => 'Forbindelsen skal fornyes',
            'tekst' => 'Forbindelsen til banken er ikke længere gyldig. Tryk på "Forny forbindelse" og godkend med MitID. ' . $sidst];
    }
    if (!empty($c['fejl'])) {
        $delvis = !empty($c['delvis']);
        $naeste = 'Siden prøver igen automatisk efter kl. ' . EB_REFRESH_HOUR . ', eller når du trykker på "Opdater".';
        if ($delvis) {
            return ['niveau' => 'gul', 'kort' => 'Nogle konti kunne ikke hentes',
                'tekst' => "Nogle konti kunne ikke hentes ved seneste hentning ($hentet). De viser deres senest hentede tal. $naeste"];
        }
        return ['niveau' => 'gul', 'kort' => 'Banken svarer ikke',
            'tekst' => 'Banken svarer ikke lige nu' . ($forsoegt ? " (seneste forsøg $forsoegt)" : '') . ', men forbindelsen er godkendt – typisk et nedbrud hos banken. '
                . "$sidst Tallene herunder er de senest hentede. $naeste"];
    }
    if ($dage !== null && $dage <= 14) {
        return ['niveau' => 'gul', 'kort' => "Samtykket udløber om $dage dage",
            'tekst' => "Forbindelsen virker, men samtykket udløber om $dage dage. Tryk på \"Forny forbindelse\" og godkend med MitID. $sidst"];
    }
    return ['niveau' => 'gron', 'kort' => 'Forbindelsen virker',
        'tekst' => 'Forbindelsen til banken virker. ' . $sidst];
}

/** Henter alle posteringer for en konto de seneste $dage dage (alle sider). */
function eb_fetch_transactions(string $uid, int $dage): array
{
    $poster = [];
    $query = ['date_from' => date('Y-m-d', strtotime('-' . $dage . ' days'))];
    for ($side = 0; $side < 50; $side++) {
        $r = eb_request('GET', '/accounts/' . rawurlencode($uid) . '/transactions', null, $query);
        foreach ($r['transactions'] ?? [] as $t) $poster[] = eb_transaction($t);
        if (empty($r['continuation_key'])) break;
        $query['continuation_key'] = $r['continuation_key'];
    }
    return $poster;
}

/** Henter bankdata, hvis dagens automatiske hentning (efter kl. 7) ikke er sket endnu (bruges af Forside og Budget). */
function eb_sync_if_stale(): void
{
    if (!eb_config() || empty(eb_load('bank.json')['session_id'])) return;
    try {
        eb_overview();
    } catch (Throwable $e) {
        error_log('Budget bank sync: ' . $e->getMessage());
    }
}

/** Budgetkontoens saldo fra bankens data i hele kroner (til "Aktuel banksaldo"), eller null. */
function eb_budget_saldo(): ?array
{
    if (!function_exists('budgetkonto_nr') || !($nr = budgetkonto_nr())) return null;
    $ov = eb_overview();
    foreach ($ov['konti'] ?? [] as $k) {
        if ($k['nummer'] !== $nr) continue;
        $b = eb_main_balance($k['saldi']);
        if (!$b) return null;
        return ['saldo' => (int)round($b['beloeb']), 'navn' => $b['navn'], 'hentet' => $ov['hentet'] ?? null];
    }
    return null;
}

/**
 * Nyeste først. Inden for samme dato lægges posteringerne i den rækkefølge, saldoen efter hver postering
 * viser: saldoen før en postering (saldo minus beløb) er saldoen efter den, der kom lige før. Banken sender
 * ikke altid posteringer fra samme dag i den rækkefølge, de er bogført. Posteringer uden saldo (fx
 * reserverede) står øverst på deres dato. Kan rækkefølgen ikke udledes, bevares bankens rækkefølge.
 */
function eb_sorter_poster(array $poster): array
{
    $poster = array_values($poster);
    $idx = array_keys($poster);
    usort($idx, fn($a, $b) => strcmp((string)$poster[$b]['dato'], (string)$poster[$a]['dato']) ?: $a <=> $b);
    $grupper = [];
    foreach ($idx as $i) $grupper[(string)$poster[$i]['dato']][] = $i;
    $ud = [];
    foreach ($grupper as $g) {
        $uden = $med = [];
        foreach ($g as $i) {
            if (isset($poster[$i]['saldo']) && $poster[$i]['saldo'] !== null) $med[] = $i; else $uden[] = $i;
        }
        foreach ($uden as $i) $ud[] = $poster[$i];
        if (count($med) < 2) { foreach ($med as $i) $ud[] = $poster[$i]; continue; }
        $efter = $foer = [];
        foreach ($med as $i) {
            $efter[$i] = (int)round((float)$poster[$i]['saldo'] * 100);
            $foer[$i] = $efter[$i] - (int)round((float)$poster[$i]['beloeb'] * 100);
        }
        $rest = $med;
        // Den nyeste: dens saldo efter er ikke nogen anden postings saldo før
        $nyeste = function () use (&$rest, $efter, $foer) {
            foreach ($rest as $i) {
                $fundet = false;
                foreach ($rest as $j) if ($j !== $i && $foer[$j] === $efter[$i]) { $fundet = true; break; }
                if (!$fundet) return $i;
            }
            return $rest[0];
        };
        $kaede = [];
        $cur = null;
        while ($rest) {
            $naeste = null;
            if ($cur !== null) {
                foreach ($rest as $j) if ($efter[$j] === $foer[$cur]) { $naeste = $j; break; }
            }
            $cur = $naeste ?? $nyeste();
            $kaede[] = $cur;
            $rest = array_values(array_filter($rest, fn($j) => $j !== $cur));
        }
        foreach ($kaede as $i) $ud[] = $poster[$i];
    }
    return $ud;
}

function eb_transaction(array $t): array
{
    $ind = $t['credit_debit_indicator'] ?? null;
    // Modpart: modtageren ved en udbetaling, afsenderen ved en indbetaling
    $modpart = $ind === 'DBIT' ? ($t['creditor']['name'] ?? '') : ($t['debtor']['name'] ?? '');
    $tekst = trim(implode(' ', array_filter(array_map('strval', $t['remittance_information'] ?? []))));
    if ($tekst === '') $tekst = (string)($modpart ?: ($t['note'] ?? $t['bank_transaction_code']['description'] ?? ''));
    return [
        'dato' => (string)($t['booking_date'] ?? $t['value_date'] ?? $t['transaction_date'] ?? ''),
        'tekst' => $tekst,
        'modpart' => (string)$modpart,
        'type' => (string)($t['bank_transaction_code']['description'] ?? ''),
        'beloeb' => eb_amount($t['transaction_amount'] ?? [], $ind),
        'saldo' => isset($t['balance_after_transaction']['amount']) ? (float)$t['balance_after_transaction']['amount'] : null,
        'status' => (string)($t['status'] ?? ''),
        'raa' => $t,   // alle felter, banken sendte (vises ved tryk på posteringen)
    ];
}

/** Den mest relevante saldo for en konto: bogført eller disponibel, i den rækkefølge. */
function eb_main_balance(array $saldi): ?array
{
    foreach (['CLBD', 'ITBD', 'XPCD', 'CLAV', 'ITAV', 'OPBD', 'OTHR', 'INFO'] as $type) {
        foreach ($saldi as $s) if ($s['type'] === $type) return $s;
    }
    return $saldi[0] ?? null;
}
