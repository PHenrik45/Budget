<?php
declare(strict_types=1);

/*
 * Fælles kode: konfiguration, database, adgangskontrol og budgetmåneder.
 *
 * Måneder håndteres internt som et heltal  k = År * 12 + (Måned - 1),
 * så man kan lægge måneder til og trække fra uden at tænke på årsskift.
 */

const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'Maj', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dec'];

function config(): array
{
    static $cfg = null;
    if ($cfg !== null) return $cfg;
    // config.php kan ligge i samme mappe som siden eller i en af de overliggende mapper
    $dir = dirname(__DIR__);
    for ($i = 0; $i < 4; $i++) {
        if (is_file($dir . '/config.php')) {
            $cfg = require $dir . '/config.php';
            if (!is_array($cfg)) fatal('config.php returnerer ikke et array.');
            return $cfg;
        }
        $parent = dirname($dir);
        if ($parent === $dir) break;
        $dir = $parent;
    }
    fatal('config.php blev ikke fundet. Læg den i samme mappe som index.php (se config.example.php).');
}

function fatal(string $msg, int $code = 500): never
{
    http_response_code($code);
    if (str_contains($_SERVER['SCRIPT_NAME'] ?? '', 'api.php')) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE);
    } else {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>Budget</title><body style="font:16px system-ui;padding:2rem;max-width:40rem">'
            . '<h1 style="font-size:1.3rem">Budget</h1><p>' . h($msg) . '</p></body>';
    }
    exit;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo) return $pdo;
    $c = config()['db'] ?? [];
    $dsn = sprintf('mysql:host=%s;dbname=%s;charset=%s', $c['host'] ?? 'localhost', $c['database'] ?? '', $c['charset'] ?? 'utf8mb4');
    try {
        $pdo = new PDO($dsn, $c['user'] ?? '', $c['password'] ?? '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    } catch (PDOException $e) {
        error_log('Budget DB: ' . $e->getMessage());
        fatal('Kunne ikke forbinde til databasen. Tjek db-indstillingerne i config.php.');
    }
    return $pdo;
}

/** Faktisk tabelnavn (med backticks) ud fra symbolnavnet i config.php. */
function t(string $symbol): string
{
    $name = config()['tables'][$symbol] ?? null;
    if (!$name || !preg_match('/^\w+$/', $name)) fatal("Tabellen '$symbol' mangler eller er ugyldig i config.php.");
    return '`' . $name . '`';
}

/** Om en tabel er sat op i config.php (bruges til valgfrie tabeller som Prep). */
function has_table(string $symbol): bool
{
    $name = config()['tables'][$symbol] ?? null;
    return is_string($name) && preg_match('/^\w+$/', $name) === 1;
}

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function kr(int $v): string
{
    return number_format($v, 0, ',', '.');
}

function budget_nr(): int
{
    static $nr = null;
    if ($nr !== null) return $nr;
    if (isset(config()['budgetnr'])) return $nr = (int)config()['budgetnr'];
    $v = db()->query('SELECT MIN(BudgetNr) FROM ' . t('Def'))->fetchColumn();
    return $nr = $v === null || $v === false ? 1 : (int)$v;
}

// ---------------------------------------------------------------- måneder

function mk(int $year, int $month): int { return $year * 12 + $month - 1; }
function k_year(int $k): int { return intdiv($k, 12); }
function k_month(int $k): int { return $k % 12 + 1; }
function k_col(int $k): string { return MONTHS[$k % 12]; }
function k_label(int $k): string { return MONTHS[$k % 12] . ' ' . substr((string)k_year($k), 2); }

/** Sidste torsdag i en kalendermåned. */
function last_thursday(int $year, int $month): DateTimeImmutable
{
    $d = (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))->modify('last day of this month');
    while ((int)$d->format('N') !== 4) $d = $d->modify('-1 day');
    return $d;
}

/** Den aktuelle budgetmåned. En ny måned starter den sidste torsdag i den foregående kalendermåned. */
function current_k(?DateTimeImmutable $now = null): int
{
    $now ??= new DateTimeImmutable('now', new DateTimeZone('Europe/Copenhagen'));
    $y = (int)$now->format('Y');
    $m = (int)$now->format('n');
    $k = mk($y, $m);
    return $now->format('Y-m-d') >= last_thursday($y, $m)->format('Y-m-d') ? $k + 1 : $k;
}

// ---------------------------------------------------------------- adgang

function client_ip(): string
{
    return (string)($_SERVER['REMOTE_ADDR'] ?? '');
}

/** Kun IP-adresser i IP-tabellen har adgang. Ukendte adresser afvises, og der sendes (højst én gang i døgnet pr. IP) en mail. */
function require_access(): void
{
    // Budgettet må aldrig gemmes af browseren, så en gemt kopi ikke kan vises uden IP-kontrol
    header('Cache-Control: no-store, no-cache, must-revalidate, private');
    header('Pragma: no-cache');
    header('Expires: 0');
    if ((config()['ip_kontrol'] ?? true) === false) return;
    $ip = client_ip();
    if ($ip !== '') {
        $st = db()->prepare('SELECT 1 FROM ' . t('IP') . ' WHERE TRIM(IP) = ? LIMIT 1');
        $st->execute([$ip]);
        if ($st->fetchColumn()) return;
    }
    notify_unknown_ip($ip);
    fatal('Adgang nægtet. Din IP-adresse (' . $ip . ') er ikke godkendt til budgettet.', 403);
}

function notify_unknown_ip(string $ip): void
{
    $m = config()['mail'] ?? [];
    if (empty($m['aktiv']) || empty($m['til'])) return;
    $flag = sys_get_temp_dir() . '/budget_ip_' . md5($ip . date('Y-m-d') . __DIR__);
    if (file_exists($flag)) return;
    @touch($flag);
    $subject = ($m['emne'] ?? 'Budget') . ' – ukendt IP-adresse';
    $body = "Der er forsøgt adgang til budgettet fra en IP-adresse, der ikke er godkendt.\n\n"
        . "IP: $ip\nTidspunkt: " . date('Y-m-d H:i:s') . "\nSide: " . ($_SERVER['REQUEST_URI'] ?? '') . "\n"
        . 'Browser: ' . substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200) . "\n\n"
        . "Tilføj adressen til IP-tabellen, hvis det er dig selv.\n";
    $headers = 'Content-Type: text/plain; charset=utf-8';
    if (!empty($m['fra'])) $headers .= "\r\nFrom: " . $m['fra'];
    @mail($m['til'], '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers);
}

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_name('budget_sid');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/') . '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

// ---------------------------------------------------------------- lås

/** Forhindrer at to samtidige sidevisninger opretter de samme poster to gange. */
function with_lock(callable $fn)
{
    $pdo = db();
    $pdo->query("SELECT GET_LOCK('budget_" . budget_nr() . "', 10)")->fetchColumn();
    try {
        return $fn($pdo);
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('budget_" . budget_nr() . "')")->fetchColumn();
    }
}
