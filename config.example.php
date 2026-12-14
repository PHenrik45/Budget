<?php
// Eksempel. Den rigtige config.php ligger kun på serveren og må ikke lægges i git.
// Siden leder efter config.php i sin egen mappe og op til tre mapper længere oppe.
return [
    'db' => [
        'host'     => '127.0.0.1',
        'user'     => 'brugernavn',
        'password' => 'adgangskode',
        'database' => 'databasenavn',
        'charset'  => 'utf8mb4',
    ],

    'mail' => [
        'aktiv' => true,
        'til'   => 'info@example.dk',
        'fra'   => 'budget@example.dk',
        'emne'  => 'Budget',
    ],

    // Synonym (bruges i koden) => faktisk tabelnavn i databasen
    'tables' => [
        'IP'          => 'testIP',
        'Def'         => 'testDef',
        'Poster'      => 'testPoster',
        'Saldo'       => 'testSaldo',
        'KontoDef'    => 'testKontoDef',
        'KontoPoster' => 'testKontoPoster',
        'Prep'        => 'testPrep',
        // Bankdata (valgfrit): kontonavne, gemte posteringer og genkendelse af budgetposter
        'BankKonto'     => 'testBankKonto',
        'BankPostering' => 'testBankPostering',
        'PostMatch'     => 'testPostMatch',
        'PosteringDef'  => 'testPosteringDef',
        'DefIndstilling'=> 'testDefIndstilling',
        'ForbrugRegel'  => 'testForbrugRegel',   // regler for butikker og kategorier på Forbrug-siden
    ],

    // Valgfrit:
    // Budgettet (BudgetNr) bestemmes af det fælles adgangssystem (admin-siden → projektet → fanen Adgang).
    // 'ip_kontrol' => false,  // slå IP-kontrollen fra
    // 'minimum_saldo' => 500, // laveste 'Saldo før konti' i de 12 måneder

    // Bankdata via Enable Banking (menupunktet Bank). Udelad for at slå det fra.
    // Redirect-URL i applikationen hos Enable Banking: https://<domæne>/<sti>/bank.php
    // 'enablebanking' => [
    //     'app_id'   => '<Application ID>',
    //     'key_file' => 'Cert/<Application ID>.pem',   // relativ til sidens mappe eller fuld sti
    //     'bank'     => 'Jyske Bank',                  // valgfri
    //     'country'  => 'DK',                          // valgfri
    // ],
];
