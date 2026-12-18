# Budget

Budgetside i PHP + MySQL med menupunkterne **Forside**, **Budget**, **Konti**, **Trends** og **Prep**.

## Opsætning
- Kræver PHP 8.1+ med `pdo_mysql`.
- `config.php` (database og tabelnavne) ligger kun på serveren og er ikke i git. Se `config.example.php`.
  Siden leder efter `config.php` i sin egen mappe og op til tre mapper længere oppe.
- **Adgang** styres af domænets fælles adgangssystem (`public_html/Web/admin/adgang.php`), som kaldes nederst i `lib/app.php`,
  så alle sider og endpoints (`index.php`, `api.php`, `bank.php`) er beskyttet. Brugere tilmelder deres enhed på `/Web/admin/tilmeld.php`.
  Administratoren giver adgang i admin-siden → projektet Budget → fanen **Adgang** → bruger og nummer.
- **Projektmenu:** Øverst på alle sider står en stribe med links til de projekter, brugeren har adgang til (`adgang_menu()` fra adgangssystemet, stylet som `.projektmenu` i `assets/style.css`).
  **Nummeret er budgetnummeret (`BudgetNr`)**: alle data læses og ændres kun for det valgte nummer. Har en bruger flere numre,
  vises en vælger øverst til højre. En administrator uden valgt nummer ser kun vælgeren.
- **Projektmenu:** Menuikonet (☰) yderst til højre i sidehovedet åbner en liste over de projekter, brugeren har adgang til (`adgang_menu()` fra adgangssystemet, via `projektmenu()` i `lib/app.php`).
- Filerne i `lib/` kan kun includes (direkte kald giver 404).
- Deploy sker automatisk via FTP ved push til `main`.

## Sådan virker det
- **Budgetmåned:** En ny måned starter den sidste torsdag i den foregående kalendermåned. Er den torsdag månedens sidste dag, starter den dagen før (onsdag).
  Budget og Konti viser altid den aktuelle måned og de 11 næste.
- **Nye måneder:** Siden opretter selv manglende `Poster` ud fra `Def` og manglende `KontoPoster` ud fra `KontoDef`
  (opsparing = `MdIndbetaling`, saldoen kædes videre fra forrige måned).
- **Afstemning:** Tryk på et beløb for at afstemme det (gråt) eller fjerne afstemningen.
- **Redigering:** Tryk på en posts beskrivelse for at ændre standardbeløbene (`Def`) og de næste 12 måneders beløb.
  Overskrifter er rækker i `Def` med `Header = 1`. Typen (post/overskrift) kan skiftes i dialogen; bliver en post til en overskrift, fjernes dens kommende, ikke-afstemte poster.
  Tryk på en kontos navn for at ændre navn, månedlig indbetaling og saldo. Tryk på Opsparing, Indsat eller Forbrug for at ændre en måned.
  Ved Indsat og Forbrug kan man enten skrive det nye beløb eller et beløb, der lægges til ("Eller læg til", fx `250` eller `250+120-30`).
- **Afstemning af saldo:** Hver måned tilføres budget pr. md. (rundet ned) + den faste opsparing; derfra trækkes månedens poster, og kontoindsat/-forbrug lægges til/trækkes fra.
  Kurven forskydes, så den laveste *Saldo før konti* i de 12 måneder er præcis 500 kr. (kan ændres med `'minimum_saldo'` i `config.php`).
  *Saldo efter konti* er dermed den saldo, der skal stå på kontoen. Balance = aktuel banksaldo − saldo efter konti − manglende poster.

## Trends
Én graf pr. kurve: Saldo efter konti og hver aktiv konto. Hver graf har sin egen y-akse.
- Standard er 12 måneder tilbage og 12 frem (kan vælges: 12/24 tilbage, 12/24/36/60 frem).
- Ud over de 12 budgetterede måneder fremskrives kurven lineært (mindste kvadraters metode) med tilvæksten
  beregnet enten over **de kommende 12 måneder** eller over **±12 måneder fra nu**.

## Prep
Liste over købte varer med udløbsdato (tabellen `Prep`, sættes op med `'Prep' => 'tabelnavn'` i `config.php`).
- Sorteret efter udløbsdato. Udløbne varer og varer, der udløber inden 2 måneder, markeres.
- Menupunktet viser antallet af aktive varer, der udløber inden for 2 måneder (inkl. allerede udløbne). Tallet er rødt, hvis mindst én udløber inden for 1 måned, ellers gult.
- Tilføj, ret og slet varer. Kategori vælges blandt de eksisterende eller oprettes ny.
- Sortering ved tryk på kolonneoverskrifterne (huskes i adresselinjen).
- Filtre: søgning, kategori, status og visning af inaktive varer.

## Bank
Saldo og posteringer fra banken via [Enable Banking](https://enablebanking.com) (gratis til personlig brug af egne,
tilknyttede konti i "restricted" produktion).
- Opsætning: `'enablebanking' => ['app_id' => …, 'key_file' => 'Cert/<app_id>.pem']` i `config.php`.
  Redirect-URL i applikationen: `…/bank.php`. Applikationen skal aktiveres med "Activate by linking accounts".
- Den private nøgle lægges i en spærret mappe (fx `Cert/` med `Require all denied`) eller uden for `public_html`.
- Hvert budget har sin egen forbindelse: `data/bank_<BudgetNr>.json` og hentede data i `data/bank_cache_<BudgetNr>.json` (spærret og ikke i git).
  En tidligere fælles `data/bank.json` flyttes automatisk til budgettet med det laveste BudgetNr.
  Enable Banking-applikationen er fælles; i "restricted" produktion kan kun konti, der er knyttet til applikationen, forbindes.
- Samtykket gælder op til 180 dage; derefter fornyes det med MitID via "Forny forbindelse".
- Posteringer vises pr. konto ved tryk på "Vis posteringer" med seneste måned forvalgt; der kan søges og filtreres på periode, ind/ud og reserverede, og summer vises for det viste.
- **Statuslinje** øverst på Bank-siden: grøn = forbindelsen virker, gul = banken svarer ikke (typisk nedbrud hos banken; de senest hentede tal vises) eller samtykket udløber inden 14 dage, rød = forbindelsen skal fornyes. Ved gul og rød vises en prik ved Bank i menuen. Bygger kun på sidens egne hentninger (kalder ikke banken).
- Listen viser modpart (modtager/afsender) og, hvis banken udfylder den, transaktionstype. Tryk på en postering for at se alle felter, banken sendte.

## Bankkonti og genkendelse af betalinger
Kræver tabellerne `BankKonto`, `BankPostering`, `PostMatch`, `PosteringDef` og `DefIndstilling` (symbolnavne i `config.php`).
Uden dem virker resten af siden som før.
- **Kontoindstillinger** (Bank-siden): eget navn, rækkefølge og hvilken konto der er budgetkontoen.
- **Bankposteringer gemmes varigt** ved hver hentning. Første hentning efter en ny forbindelse forsøger op til 13 måneder.
  Bankdata hentes automatisk én gang om dagen (første sidevisning efter kl. 7); "Opdater" på Bank-siden henter med det samme.
  Et fejlet forsøg gentages heller ikke automatisk før næste morgen.
- **Aktuel banksaldo**: "Hent fra banken" udfylder budgetkontoens saldo i hele kroner.
- **Postdialogen**: vælg budgetkontoens posteringer, der hører til posten, se faktisk betalt sidste år og i år, og redigér
  genkendelsesregler (tekst, som posteringens tekst eller modpart skal indeholde). Regler kobler fremtidige posteringer automatisk.
- **Firkant i beløbsfeltet**: grøn = genkendt betaling med forventet beløb, gul = andet beløb. "Variabelt beløb" giver altid grøn.
  En udbetaling på −1.190 svarer til en budgetpost på 1.190. Der regnes i hele kroner. Posteringen hører til den budgetmåned,
  dens dato falder i (ny måned fra sidste torsdag).

## Kreditkort (fx Visa Credit)
Kræver fire ekstra kolonner i `BankKonto` (uden dem virker resten som før):
```sql
ALTER TABLE BankKonto
  ADD Kreditkort tinyint(1) NOT NULL DEFAULT 0, ADD Skaeringsdag tinyint NOT NULL DEFAULT 20,
  ADD Traekdag tinyint NOT NULL DEFAULT 1, ADD TraekTekst varchar(100) NOT NULL DEFAULT '';
```
- Sæt flueben ved **Kreditkort** i Kontoindstillinger og angiv skæringsdag (fx 20) og trækdag (fx 1).
- Køb og tilbageførsler samles fra skæringsdag til skæringsdag (21.11.–20.12.; posteringer på selve skæringsdagen hører
  til perioden, der slutter). Summen trækkes på trækdagen i måneden efter – eller næste bankdag, hvis trækdagen er en weekend
  eller banklukkedag (nytårsdag, påske, Kr. himmelfart + fredagen efter, 2. pinsedag, grundlovsdag, 24.–26. og 31. dec.).
- Bank-siden viser de to kommende træk med det beløb, der ligger nu (inkl. reserverede beløb, vist for sig), og de seneste perioder
  med det faktisk trukne beløb. Tryk på en periode for at se posterne.
- Forsiden viser de kommende korttræk (dato, status og beløb) i boksen "Kommende korttræk".
- Indbetalingen til kortet tælles ikke med. Den genkendes, hvis teksten indeholder en søgetekst (valgfri, flere adskilt af `;`),
  nævner kontonummeret på en af dine andre konti, eller har præcis beløbet for den foregående periode tæt på trækdagen.

## Forbrug
Udgifter på en bankkonto lagt sammen pr. butik over 1 uge, 2 uger, 1 måned, 3 måneder, 6 måneder eller 1 år.
Bruger de gemte posteringer i `BankPostering` (ingen kald til banken). Kun bogførte udgifter tælles med.
Butikken er modparten, hvis banken sender den, ellers posteringsteksten renset for kortpræfikser, datoer,
klokkeslæt, kortnumre og butiksnumre til sidst (se `butik_navn()` i `lib/forbrug.php`).
- **Regler** (tabellen `ForbrugRegel`): søgetekst, butiksnavn og kategori. Posteringer, hvis tekst indeholder søgeteksten,
  samles under butiksnavnet (fx alle Netto-filialer under "Netto") og kategorien (fx "Dagligvarer"). Den længste søgetekst vinder.
  Kategorifeltet foreslår de kendte kategorier. Visning pr. butik eller pr. kategori.

## Tabeller
Alle tabeller har `ID` som auto-increment primærnøgle.
