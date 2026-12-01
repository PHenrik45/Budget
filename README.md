# Budget

Budgetside i PHP + MySQL med menupunkterne **Forside**, **Budget** og **Konti**.

## Opsætning
- Kræver PHP 8.1+ med `pdo_mysql`.
- `config.php` (database, mail og tabelnavne) ligger kun på serveren og er ikke i git. Se `config.example.php`.
  Siden leder efter `config.php` i sin egen mappe og op til tre mapper længere oppe.
- Kun IP-adresser i IP-tabellen har adgang. Ved besøg fra en ukendt IP sendes en mail (højst én pr. IP pr. døgn), hvis mail er slået til.
- Deploy sker automatisk via FTP ved push til `main`.

## Sådan virker det
- **Budgetmåned:** En ny måned starter den sidste torsdag i den foregående kalendermåned.
  Budget og Konti viser altid den aktuelle måned og de 11 næste.
- **Nye måneder:** Siden opretter selv manglende `Poster` ud fra `Def` og manglende `KontoPoster` ud fra `KontoDef`
  (opsparing = `MdIndbetaling`, saldoen kædes videre fra forrige måned).
- **Afstemning:** Tryk på et beløb for at afstemme det (gråt) eller fjerne afstemningen.
- **Redigering:** Tryk på en posts beskrivelse for at ændre standardbeløbene (`Def`) og de næste 12 måneders beløb.
  Tryk på en kontos navn for at ændre navn, månedlig indbetaling og saldo. Tryk på Opsparing, Indsat eller Forbrug for at ændre en måned.
- **Afstemning af saldo:** Saldo efter konti = startpunkt + (budget pr. md. + fast opsparing) − månedens poster + kontoindsat − kontoforbrug.
  For den aktuelle måned er startpunktet forrige måneds aktuelle banksaldo minus dens manglende poster; kommende måneder bygger videre på den beregnede saldo.
  Balance = aktuel banksaldo − saldo efter konti − manglende poster.

## Tabeller
Nye rækker får `ID = MAX(ID) + 1`, da tabellerne ikke har auto-increment.
