<?php
declare(strict_types=1);
require __DIR__ . '/lib/app.php';
require __DIR__ . '/lib/model.php';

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

function own_konto(int $id): array
{
    $st = db()->prepare('SELECT * FROM ' . t('KontoDef') . ' WHERE ID = ? AND BudgetNr = ?');
    $st->execute([$id, budget_nr()]);
    return $st->fetch() ?: fail('Kontoen findes ikke');
}

switch ($action) {

    // Tryk på et beløb: skift afstemt
    case 'afstem': {
        $st = $pdo->prepare('SELECT p.ID, p.Afstemt FROM ' . t('Poster') . ' p JOIN ' . t('Def') . ' d ON d.ID = p.PostDefID WHERE p.ID = ? AND d.BudgetNr = ?');
        $st->execute([(int)($in['id'] ?? 0), $nr]);
        $p = $st->fetch() ?: fail('Posten findes ikke');
        $new = $p['Afstemt'] ? 0 : 1;
        $pdo->prepare('UPDATE ' . t('Poster') . ' SET Afstemt = ? WHERE ID = ?')->execute([$new, $p['ID']]);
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
                own_def($id);
                $sets = implode(', ', array_map(fn($m) => "`$m` = ?", MONTHS));
                $pdo->prepare('UPDATE ' . t('Def') . " SET Beskrivelse = ?, Aktiv = ?, $sets WHERE ID = ?")
                    ->execute(array_merge([$navn, $aktiv], array_values($md), [$id]));
                $newId = $id;
            } else {
                // Indsæt efter den valgte række
                $after = (int)($in['efter'] ?? 0);
                $orden = 0;
                if ($after) {
                    $orden = (int)own_def($after)['Orden'];
                } else {
                    $st = $pdo->prepare('SELECT COALESCE(MAX(Orden), 0) FROM ' . t('Def') . ' WHERE BudgetNr = ?');
                    $st->execute([$nr]);
                    $orden = (int)$st->fetchColumn();
                }
                $pdo->prepare('UPDATE ' . t('Def') . ' SET Orden = Orden + 1 WHERE BudgetNr = ? AND Orden > ?')->execute([$nr, $orden]);
                $newId = next_id('Def');
                $cols = implode(', ', array_map(fn($m) => "`$m`", MONTHS));
                $pdo->prepare('INSERT INTO ' . t('Def') . " (ID, Beskrivelse, $cols, Aktiv, Header, BudgetNr, Orden) VALUES (" . str_repeat('?, ', 17) . '?)')
                    ->execute(array_merge([$newId, $navn], array_values($md), [$aktiv, $header, $nr, $orden + 1]));
            }
            $pdo->commit();
        });

        if (!$header && $aktiv) {
            ensure_rows($k0);
            // Beløb for de kommende måneder
            $upd = $pdo->prepare('UPDATE ' . t('Poster') . ' SET Beloeb = ? WHERE PostDefID = ? AND Aar = ? AND Maaned = ?');
            foreach ((array)($in['poster'] ?? []) as $k => $v) {
                $k = (int)$k;
                if ($k < $k0 - 12 || $k > $k0 + 11) continue;
                $upd->execute([amount($v), $newId, k_year($k), k_month($k)]);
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
            $pdo->prepare('UPDATE ' . t('KontoDef') . ' SET Beskrivelse = ?, MdIndbetaling = ?, Aktiv = ? WHERE ID = ?')->execute([$navn, $mdInd, $aktiv, $id]);
            $kExpr = '(Aar * 12 + Maaned - 1)';
            if (!empty($in['opdater_fremtid']) && $mdInd !== (int)$old['MdIndbetaling']) {
                $pdo->prepare('UPDATE ' . t('KontoPoster') . " SET FastIndsat = ? WHERE KontoDefID = ? AND $kExpr >= ?")->execute([$mdInd, $id, $k0]);
            }
            if (array_key_exists('startsaldo', $in) && $in['startsaldo'] !== null && $in['startsaldo'] !== '') {
                ensure_rows($k0);
                $pdo->prepare('UPDATE ' . t('KontoPoster') . ' SET SaldoFoer = ? WHERE KontoDefID = ? AND Aar = ? AND Maaned = ?')
                    ->execute([amount($in['startsaldo']), $id, k_year($k0), k_month($k0)]);
            }
            rechain_konto($id, $k0);
        } else {
            $id = with_lock(function (PDO $pdo) use ($navn, $mdInd, $aktiv, $nr) {
                $st = $pdo->prepare('SELECT COALESCE(MAX(Orden), 0) + 1 FROM ' . t('KontoDef') . ' WHERE BudgetNr = ?');
                $st->execute([$nr]);
                $id = next_id('KontoDef');
                $pdo->prepare('INSERT INTO ' . t('KontoDef') . ' (ID, Beskrivelse, MdIndbetaling, Aktiv, BudgetNr, Orden) VALUES (?,?,?,?,?,?)')
                    ->execute([$id, $navn, $mdInd, $aktiv, $nr, (int)$st->fetchColumn()]);
                return $id;
            });
            ensure_rows($k0);
            $start = amount($in['startsaldo'] ?? 0);
            if ($start !== 0) {
                $pdo->prepare('UPDATE ' . t('KontoPoster') . ' SET SaldoFoer = ? WHERE KontoDefID = ? AND Aar = ? AND Maaned = ?')
                    ->execute([$start, $id, k_year($k0), k_month($k0)]);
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
        $pdo->prepare('UPDATE ' . t('KontoPoster') . " SET `$felt` = ? WHERE ID = ?")->execute([amount($in['beloeb'] ?? 0), $r['ID']]);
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
                $pdo->prepare('UPDATE ' . t('Saldo') . " SET `$felt` = ? WHERE ID = ?")->execute([$v, $id]);
            } else {
                $row = ['Saldo' => 0, 'Loen1' => 0, 'Loen2' => 0];
                $row[$felt] = $v;
                $pdo->prepare('INSERT INTO ' . t('Saldo') . ' (ID, Maaned, Aar, Saldo, Loen1, Loen2, BudgetNr) VALUES (?,?,?,?,?,?,?)')
                    ->execute([next_id('Saldo'), k_month($k), k_year($k), $row['Saldo'], $row['Loen1'], $row['Loen2'], $nr]);
            }
        });
        out();
    }

    default:
        fail('Ukendt handling', 404);
}
