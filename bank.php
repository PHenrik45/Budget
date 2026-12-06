<?php
declare(strict_types=1);
/*
 * Forbindelse til banken via Enable Banking.
 *  POST do=start       → sender brugeren videre til banken (MitID)
 *  GET  ?code&state    → banken sender brugeren tilbage hertil; forbindelsen gemmes
 *  POST do=afbryd      → afbryder forbindelsen
 *  POST do=opdater     → henter saldi og posteringer på ny
 * Denne adresse (…/bank.php) skal stå som redirect-URL i applikationen hos Enable Banking.
 */
require __DIR__ . '/lib/app.php';
require __DIR__ . '/lib/bank.php';

header('X-Content-Type-Options: nosniff');
require_access();
start_session();

function bank_redirect_url(): string
{
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . ($_SERVER['SCRIPT_NAME'] ?? '/bank.php');
}

function tilbage(string $besked = '', bool $fejl = false): never
{
    $q = ['P' => 6];
    if ($besked !== '') $q[$fejl ? 'fejl' : 'ok'] = $besked;
    header('Location: ./?' . http_build_query($q));
    exit;
}

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) tilbage('Sessionen er udløbet – prøv igen.', true);
        switch ($_POST['do'] ?? '') {
            case 'start':
                header('Location: ' . eb_start(bank_redirect_url()));
                exit;
            case 'afbryd':
                eb_disconnect();
                tilbage('Forbindelsen til banken er afbrudt.');
            case 'opdater':
                $o = eb_overview(true);
                if (!empty($o['fejl'])) tilbage($o['fejl'], true);
                tilbage('Bankdata er opdateret.');
        }
        tilbage('Ukendt handling.', true);
    }

    // Tilbage fra banken
    if (isset($_GET['error'])) {
        tilbage('Banken afbrød godkendelsen: ' . substr((string)($_GET['error_description'] ?? $_GET['error']), 0, 200), true);
    }
    if (isset($_GET['code'])) {
        $state = (string)($_GET['state'] ?? '');
        if (empty($_SESSION['eb_state']) || !hash_equals($_SESSION['eb_state'], $state)) {
            tilbage('Svaret fra banken kunne ikke genkendes. Start forbindelsen igen fra Bank-siden.', true);
        }
        unset($_SESSION['eb_state']);
        $s = eb_finish((string)$_GET['code']);
        $n = count($s['konti']);
        if ($n === 0) {
            tilbage('Forbindelsen lykkedes, men ingen konti blev delt. Tjek at kontoen er tilknyttet applikationen i Enable Bankings kontrolpanel ("Activate by linking accounts").', true);
        }
        tilbage('Forbundet til ' . ($s['bank'] ?: 'banken') . ' med ' . $n . ($n === 1 ? ' konto.' : ' konti.'));
    }
    tilbage();
} catch (RuntimeException $e) {
    error_log('Budget bank: ' . $e->getMessage());
    tilbage($e->getMessage(), true);
}
