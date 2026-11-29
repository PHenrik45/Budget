<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

start_session();
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');

$error = '';
$hash = setting('password_hash');
$setup = $hash === null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        $error = 'Sessionen er udløbet – prøv igen.';
    } elseif (($_POST['do'] ?? '') === 'logout') {
        $_SESSION = [];
        session_destroy();
        header('Location: ./');
        exit;
    } elseif ($setup) {
        $pw = (string)($_POST['password'] ?? '');
        if (mb_strlen($pw) < 8) {
            $error = 'Adgangskoden skal være mindst 8 tegn.';
        } elseif ($pw !== (string)($_POST['password2'] ?? '')) {
            $error = 'De to adgangskoder er ikke ens.';
        } else {
            set_setting('password_hash', password_hash($pw, PASSWORD_DEFAULT));
            session_regenerate_id(true);
            $_SESSION['auth'] = true;
            header('Location: ./');
            exit;
        }
    } else {
        if (password_verify((string)($_POST['password'] ?? ''), $hash)) {
            session_regenerate_id(true);
            $_SESSION['auth'] = true;
            header('Location: ./');
            exit;
        }
        sleep(1);
        $error = 'Forkert adgangskode.';
    }
}
$v = (string)@filemtime(__DIR__ . '/assets/app.js') . (string)@filemtime(__DIR__ . '/assets/style.css');
?>
<!doctype html>
<html lang="da">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Budgetstyring</title>
<link rel="stylesheet" href="assets/style.css?v=<?= h($v) ?>">
</head>
<body>
<?php if (!is_logged_in()): ?>
<main class="login">
  <form method="post" class="card login-card">
    <h1>Budgetstyring</h1>
    <?php if ($setup): ?>
      <p class="muted">Første gang: opret en adgangskode, der beskytter dit budget.</p>
    <?php endif; ?>
    <?php if ($error): ?><p class="alert"><?= h($error) ?></p><?php endif; ?>
    <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
    <label>Adgangskode
      <input type="password" name="password" required autofocus autocomplete="<?= $setup ? 'new-password' : 'current-password' ?>">
    </label>
    <?php if ($setup): ?>
    <label>Gentag adgangskode
      <input type="password" name="password2" required autocomplete="new-password">
    </label>
    <?php endif; ?>
    <button class="btn primary" type="submit"><?= $setup ? 'Opret og log ind' : 'Log ind' ?></button>
  </form>
</main>
<?php else: ?>
<header class="topbar">
  <div class="brand">Budgetstyring</div>
  <nav class="tabs" role="tablist">
    <button data-tab="overview" class="active">Oversigt</button>
    <button data-tab="transactions">Posteringer</button>
    <button data-tab="year">År</button>
    <button data-tab="categories">Kategorier</button>
  </nav>
  <form method="post" class="logout">
    <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
    <input type="hidden" name="do" value="logout">
    <button class="btn ghost" type="submit">Log ud</button>
  </form>
</header>

<main class="wrap">
  <div class="monthbar" id="monthbar">
    <button class="btn ghost icon" id="prevMonth" aria-label="Forrige måned">‹</button>
    <h2 id="monthLabel"></h2>
    <button class="btn ghost icon" id="nextMonth" aria-label="Næste måned">›</button>
    <button class="btn ghost" id="thisMonth">I dag</button>
  </div>

  <section data-panel="overview">
    <div class="kpis" id="kpis"></div>
    <div class="grid2">
      <div class="card">
        <div class="card-head"><h3>Udgifter <span class="muted small unit">(kr.)</span></h3><span class="muted small">Klik på et budget for at ændre det for denne måned</span></div>
        <table class="tbl" id="expenseTable"></table>
      </div>
      <div class="card">
        <div class="card-head"><h3>Indtægter <span class="muted small unit">(kr.)</span></h3></div>
        <table class="tbl" id="incomeTable"></table>
        <div class="card-head" style="margin-top:1.5rem"><h3>Fordeling af udgifter</h3></div>
        <div id="donut"></div>
      </div>
    </div>
  </section>

  <section data-panel="transactions" hidden>
    <div class="card">
      <h3 id="txFormTitle">Ny postering</h3>
      <form id="txForm" class="txform">
        <input type="hidden" name="id">
        <label>Dato<input type="date" name="date" required></label>
        <label>Kategori<select name="category_id" required></select></label>
        <label>Beløb (kr.)<input type="text" name="amount" inputmode="decimal" placeholder="0,00" required></label>
        <label class="grow">Note<input type="text" name="note" maxlength="200" placeholder="Valgfri"></label>
        <div class="actions">
          <button class="btn primary" type="submit">Gem</button>
          <button class="btn ghost" type="button" id="txCancel" hidden>Annullér</button>
        </div>
      </form>
    </div>
    <div class="card">
      <div class="card-head">
        <h3>Posteringer i måneden</h3>
        <input type="search" id="txSearch" placeholder="Søg…">
      </div>
      <table class="tbl" id="txTable"></table>
    </div>
  </section>

  <section data-panel="year" hidden>
    <div class="card">
      <div class="card-head">
        <h3><span id="yearTitle"></span> <span class="muted small unit">(kr.)</span></h3>
        <a class="btn ghost" id="exportLink" href="#">Eksportér posteringer (CSV)</a>
      </div>
      <div id="yearChart"></div>
      <div class="scroll"><table class="tbl" id="yearTable"></table></div>
    </div>
  </section>

  <section data-panel="categories" hidden>
    <div class="card">
      <h3>Kategorier og standardbudget pr. måned</h3>
      <p class="muted small">Standardbudgettet bruges for alle måneder, medmindre du har ændret budgettet for en bestemt måned under Oversigt.</p>
      <table class="tbl" id="catTable"></table>
      <form id="catForm" class="txform">
        <label class="grow">Ny kategori<input type="text" name="name" maxlength="60" required></label>
        <label>Type<select name="type"><option value="expense">Udgift</option><option value="income">Indtægt</option></select></label>
        <label>Standardbudget (kr.)<input type="text" name="default_amount" inputmode="decimal" value="0"></label>
        <div class="actions"><button class="btn primary" type="submit">Tilføj</button></div>
      </form>
    </div>
    <div class="card">
      <h3>Skift adgangskode</h3>
      <form id="pwForm" class="txform">
        <label>Nuværende<input type="password" name="old" required autocomplete="current-password"></label>
        <label>Ny (min. 8 tegn)<input type="password" name="new" required minlength="8" autocomplete="new-password"></label>
        <div class="actions"><button class="btn" type="submit">Skift</button></div>
      </form>
    </div>
  </section>
</main>
<div id="toast" role="status" aria-live="polite"></div>
<script>window.CSRF = <?= json_encode($_SESSION['csrf']) ?>;</script>
<script src="assets/app.js?v=<?= h($v) ?>"></script>
<?php endif; ?>
</body>
</html>
