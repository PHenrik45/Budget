# Budgetstyring

En lille budgetside i PHP + SQLite til at planlægge og følge op på husholdningens budget.

## Funktioner
- **Oversigt** pr. måned: indtægter, udgifter, hvor meget der er tilbage af budgettet (og pr. dag resten af måneden), budget mod faktisk pr. kategori med statusbjælker, og fordeling af udgifter.
- **Posteringer**: tilføj, ret, slet og søg. Beløb kan skrives på dansk (`1.234,50`).
- **År**: graf og tabel med indtægter/udgifter mod budget for hver måned, akkumuleret resultat, CSV-eksport (åbner i Excel).
- **Kategorier**: indtægts- og udgiftskategorier med et standardbudget pr. måned. Budgettet for en enkelt måned kan ændres direkte i oversigten (klik på beløbet; ryd feltet for at gå tilbage til standard).
- Beskyttet med adgangskode, som oprettes første gang siden åbnes.

## Drift
- Kræver PHP 8.1+ med `pdo_sqlite`.
- Data ligger i `data/budget.sqlite`, som oprettes automatisk. Mappen er spærret for webadgang via `.htaccess`, og databasen er ikke med i git, så den overskrives ikke ved deploy.
- Deploy sker automatisk via FTP til Nordicway ved push til `main` (se `.github/workflows/deploy.yml`).
- Tag jævnligt en kopi af `data/budget.sqlite` som backup.

## Lokal kørsel
```
php -S 127.0.0.1:8000
```
