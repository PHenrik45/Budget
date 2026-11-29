<?php
declare(strict_types=1);

const DB_FILE = __DIR__ . '/../data/budget.sqlite';

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_name('budget_sid');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => dirname($_SERVER['SCRIPT_NAME'] ?? '/') ?: '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo) return $pdo;
    $new = !file_exists(DB_FILE);
    $pdo = new PDO('sqlite:' . DB_FILE, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec(<<<SQL
        CREATE TABLE IF NOT EXISTS settings (
            key TEXT PRIMARY KEY,
            value TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS categories (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            type TEXT NOT NULL CHECK (type IN ('income','expense')),
            default_amount INTEGER NOT NULL DEFAULT 0,
            sort INTEGER NOT NULL DEFAULT 0,
            archived INTEGER NOT NULL DEFAULT 0
        );
        CREATE TABLE IF NOT EXISTS budgets (
            category_id INTEGER NOT NULL REFERENCES categories(id) ON DELETE CASCADE,
            month TEXT NOT NULL,
            amount INTEGER NOT NULL,
            PRIMARY KEY (category_id, month)
        );
        CREATE TABLE IF NOT EXISTS transactions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            date TEXT NOT NULL,
            category_id INTEGER NOT NULL REFERENCES categories(id) ON DELETE CASCADE,
            amount INTEGER NOT NULL,
            note TEXT NOT NULL DEFAULT ''
        );
        CREATE INDEX IF NOT EXISTS idx_tx_date ON transactions(date);
    SQL);
    if ($new) {
        $seed = [
            ['Løn', 'income', 3000000],
            ['Andre indtægter', 'income', 0],
            ['Bolig', 'expense', 1000000],
            ['Forsyning (el, vand, varme)', 'expense', 150000],
            ['Dagligvarer', 'expense', 400000],
            ['Transport', 'expense', 200000],
            ['Forsikringer', 'expense', 100000],
            ['Abonnementer', 'expense', 50000],
            ['Fritid & underholdning', 'expense', 150000],
            ['Opsparing', 'expense', 300000],
            ['Diverse', 'expense', 100000],
        ];
        $st = $pdo->prepare('INSERT INTO categories (name, type, default_amount, sort) VALUES (?,?,?,?)');
        foreach ($seed as $i => $row) {
            $st->execute([$row[0], $row[1], $row[2], $i]);
        }
    }
    return $pdo;
}

function setting(string $key): ?string
{
    $st = db()->prepare('SELECT value FROM settings WHERE key = ?');
    $st->execute([$key]);
    $v = $st->fetchColumn();
    return $v === false ? null : (string)$v;
}

function set_setting(string $key, string $value): void
{
    db()->prepare('INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value')
        ->execute([$key, $value]);
}

function is_logged_in(): bool
{
    return !empty($_SESSION['auth']);
}

function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}
