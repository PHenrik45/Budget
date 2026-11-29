<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

start_session();
header('X-Content-Type-Options: nosniff');

function out($data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function fail(string $msg, int $code = 400): never
{
    out(['error' => $msg], $code);
}

function valid_month(string $m): bool
{
    return (bool)preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m);
}

function valid_date(string $d): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return false;
    [$y, $m, $dd] = array_map('intval', explode('-', $d));
    return checkdate($m, $dd, $y);
}

function to_ore($v): int
{
    if (is_string($v)) {
        $v = str_replace(' ', '', trim($v));
        if (str_contains($v, ',')) {
            $v = str_replace(['.', ','], ['', '.'], $v);          // 1.234,50 -> 1234.50
        } elseif (preg_match('/^-?\d{1,3}(\.\d{3})+$/', $v)) {
            $v = str_replace('.', '', $v);                         // 30.000 -> 30000
        }
    }
    if (!is_numeric($v)) fail('Ugyldigt beløb');
    $o = (int)round(((float)$v) * 100);
    if (abs($o) > 100_000_000_000) fail('Beløbet er for stort');
    return $o;
}

function category_exists(int $id): bool
{
    $st = db()->prepare('SELECT 1 FROM categories WHERE id = ?');
    $st->execute([$id]);
    return (bool)$st->fetchColumn();
}

$action = $_GET['action'] ?? '';

if (!is_logged_in()) fail('Ikke logget ind', 401);

$method = $_SERVER['REQUEST_METHOD'];
$in = [];
if ($method === 'POST') {
    if (!hash_equals($_SESSION['csrf'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) fail('Ugyldig sikkerhedsnøgle – genindlæs siden', 403);
    $in = json_decode(file_get_contents('php://input') ?: '{}', true);
    if (!is_array($in)) fail('Ugyldigt input');
}

$pdo = db();

/** Effective budget per category for a month (override or default). */
function month_budgets(string $month): array
{
    $st = db()->prepare(
        'SELECT c.id, COALESCE(b.amount, c.default_amount) AS amount, b.amount IS NOT NULL AS overridden
         FROM categories c LEFT JOIN budgets b ON b.category_id = c.id AND b.month = ?'
    );
    $st->execute([$month]);
    $res = [];
    foreach ($st as $r) $res[(int)$r['id']] = ['amount' => (int)$r['amount'], 'overridden' => (bool)$r['overridden']];
    return $res;
}

switch ($action) {
    case 'state': {
        $month = (string)($_GET['month'] ?? date('Y-m'));
        if (!valid_month($month)) fail('Ugyldig måned');
        $cats = $pdo->query('SELECT id, name, type, default_amount, sort, archived FROM categories ORDER BY type DESC, sort, name')->fetchAll();
        $budgets = month_budgets($month);
        $st = $pdo->prepare('SELECT category_id, SUM(amount) AS s FROM transactions WHERE substr(date,1,7) = ? GROUP BY category_id');
        $st->execute([$month]);
        $actual = [];
        foreach ($st as $r) $actual[(int)$r['category_id']] = (int)$r['s'];
        foreach ($cats as &$c) {
            $id = (int)$c['id'];
            $c['id'] = $id;
            $c['default_amount'] = (int)$c['default_amount'];
            $c['archived'] = (bool)$c['archived'];
            $c['budget'] = $budgets[$id]['amount'] ?? 0;
            $c['overridden'] = $budgets[$id]['overridden'] ?? false;
            $c['actual'] = $actual[$id] ?? 0;
        }
        unset($c);
        $st = $pdo->prepare('SELECT id, date, category_id, amount, note FROM transactions WHERE substr(date,1,7) = ? ORDER BY date DESC, id DESC');
        $st->execute([$month]);
        $tx = array_map(fn($t) => ['id' => (int)$t['id'], 'date' => $t['date'], 'category_id' => (int)$t['category_id'], 'amount' => (int)$t['amount'], 'note' => $t['note']], $st->fetchAll());
        out(['month' => $month, 'categories' => $cats, 'transactions' => $tx]);
    }

    case 'year': {
        $year = (int)($_GET['year'] ?? date('Y'));
        if ($year < 1900 || $year > 3000) fail('Ugyldigt år');
        $types = [];
        foreach ($pdo->query('SELECT id, type FROM categories') as $r) $types[(int)$r['id']] = $r['type'];
        $st = $pdo->prepare('SELECT substr(date,6,2) AS m, category_id, SUM(amount) AS s FROM transactions WHERE substr(date,1,4) = ? GROUP BY m, category_id');
        $st->execute([(string)$year]);
        $act = [];
        foreach ($st as $r) {
            $t = $types[(int)$r['category_id']] ?? 'expense';
            $act[(int)$r['m']][$t] = ($act[(int)$r['m']][$t] ?? 0) + (int)$r['s'];
        }
        $months = [];
        for ($m = 1; $m <= 12; $m++) {
            $key = sprintf('%04d-%02d', $year, $m);
            $b = ['income' => 0, 'expense' => 0];
            foreach (month_budgets($key) as $id => $row) {
                $b[$types[$id] ?? 'expense'] += $row['amount'];
            }
            $months[] = [
                'month' => $key,
                'budget_income' => $b['income'],
                'budget_expense' => $b['expense'],
                'actual_income' => $act[$m]['income'] ?? 0,
                'actual_expense' => $act[$m]['expense'] ?? 0,
            ];
        }
        out(['year' => $year, 'months' => $months]);
    }

    case 'export': {
        $year = (int)($_GET['year'] ?? date('Y'));
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="budget-posteringer-' . $year . '.csv"');
        $f = fopen('php://output', 'w');
        fwrite($f, "\xEF\xBB\xBF");
        fputcsv($f, ['Dato', 'Kategori', 'Type', 'Beløb', 'Note'], ';');
        $st = $pdo->prepare('SELECT t.date, c.name, c.type, t.amount, t.note FROM transactions t JOIN categories c ON c.id = t.category_id WHERE substr(t.date,1,4) = ? ORDER BY t.date, t.id');
        $st->execute([(string)$year]);
        foreach ($st as $r) {
            fputcsv($f, [$r['date'], $r['name'], $r['type'] === 'income' ? 'Indtægt' : 'Udgift', number_format($r['amount'] / 100, 2, ',', ''), $r['note']], ';');
        }
        exit;
    }

    case 'tx_save': {
        $date = (string)($in['date'] ?? '');
        $cat = (int)($in['category_id'] ?? 0);
        $amount = to_ore($in['amount'] ?? '');
        $note = mb_substr(trim((string)($in['note'] ?? '')), 0, 200);
        if (!valid_date($date)) fail('Ugyldig dato');
        if (!category_exists($cat)) fail('Vælg en kategori');
        if ($amount === 0) fail('Beløbet må ikke være 0');
        $id = (int)($in['id'] ?? 0);
        if ($id) {
            $pdo->prepare('UPDATE transactions SET date=?, category_id=?, amount=?, note=? WHERE id=?')->execute([$date, $cat, $amount, $note, $id]);
        } else {
            $pdo->prepare('INSERT INTO transactions (date, category_id, amount, note) VALUES (?,?,?,?)')->execute([$date, $cat, $amount, $note]);
            $id = (int)$pdo->lastInsertId();
        }
        out(['ok' => true, 'id' => $id]);
    }

    case 'tx_delete': {
        $pdo->prepare('DELETE FROM transactions WHERE id = ?')->execute([(int)($in['id'] ?? 0)]);
        out(['ok' => true]);
    }

    case 'budget_set': {
        $cat = (int)($in['category_id'] ?? 0);
        $month = (string)($in['month'] ?? '');
        if (!category_exists($cat)) fail('Ukendt kategori');
        if (!valid_month($month)) fail('Ugyldig måned');
        if (($in['amount'] ?? null) === null || $in['amount'] === '') {
            $pdo->prepare('DELETE FROM budgets WHERE category_id = ? AND month = ?')->execute([$cat, $month]);
        } else {
            $amount = to_ore($in['amount']);
            if ($amount < 0) fail('Budget kan ikke være negativt');
            $pdo->prepare('INSERT INTO budgets (category_id, month, amount) VALUES (?,?,?) ON CONFLICT(category_id, month) DO UPDATE SET amount = excluded.amount')
                ->execute([$cat, $month, $amount]);
        }
        out(['ok' => true]);
    }

    case 'cat_save': {
        $name = mb_substr(trim((string)($in['name'] ?? '')), 0, 60);
        $type = (string)($in['type'] ?? '');
        if ($name === '') fail('Navn mangler');
        if (!in_array($type, ['income', 'expense'], true)) fail('Ugyldig type');
        $def = to_ore($in['default_amount'] ?? 0);
        if ($def < 0) fail('Budget kan ikke være negativt');
        $archived = !empty($in['archived']) ? 1 : 0;
        $id = (int)($in['id'] ?? 0);
        if ($id) {
            if (!category_exists($id)) fail('Ukendt kategori');
            $pdo->prepare('UPDATE categories SET name=?, type=?, default_amount=?, archived=? WHERE id=?')->execute([$name, $type, $def, $archived, $id]);
        } else {
            $sort = (int)$pdo->query('SELECT COALESCE(MAX(sort),0)+1 FROM categories')->fetchColumn();
            $pdo->prepare('INSERT INTO categories (name, type, default_amount, sort, archived) VALUES (?,?,?,?,?)')->execute([$name, $type, $def, $sort, $archived]);
            $id = (int)$pdo->lastInsertId();
        }
        out(['ok' => true, 'id' => $id]);
    }

    case 'cat_delete': {
        $id = (int)($in['id'] ?? 0);
        $st = $pdo->prepare('SELECT COUNT(*) FROM transactions WHERE category_id = ?');
        $st->execute([$id]);
        if ((int)$st->fetchColumn() > 0) fail('Kategorien har posteringer. Arkivér den i stedet, eller slet posteringerne først.');
        $pdo->prepare('DELETE FROM categories WHERE id = ?')->execute([$id]);
        out(['ok' => true]);
    }

    case 'password': {
        $old = (string)($in['old'] ?? '');
        $new = (string)($in['new'] ?? '');
        if (!password_verify($old, (string)setting('password_hash'))) fail('Nuværende adgangskode er forkert');
        if (mb_strlen($new) < 8) fail('Ny adgangskode skal være mindst 8 tegn');
        set_setting('password_hash', password_hash($new, PASSWORD_DEFAULT));
        out(['ok' => true]);
    }

    default:
        fail('Ukendt handling', 404);
}
