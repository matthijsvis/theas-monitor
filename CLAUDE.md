# Verymooi Monitor (WordPress-plugin, slug `theas-monitor`)

Deze map is de werkkopie van de plugin `theas-monitor`: een git-clone van de openbare repo
github.com/matthijsvis/theas-monitor (branch `main`). Alle wijzigingen aan de plugin gebeuren hier.

- `theas-monitor.php`: status-endpoint, SEO, fouten, eenmalig inloggen (en het tijdstip van het laatste ondertekende
  verzoek in de optie `theas_monitor_contact`).
- `settings.php`, `assets/settings.css`: Instellingen → Verymooi Monitor, met tabbladen (Koppeling, Afschermen,
  Beheermenu, Meldingen, Bezoekers); elk tabblad slaat alleen zijn eigen instellingen op.
- `gate.php`, `gate-page.php`, `assets/`: de website afschermen met een wachtwoord (vervangt Password Protected).
- `login.php`, `assets/login.css`: inlogscherm (wp-login.php) in de stijl van verymooi.nl, met de naam en het
  Site-pictogram van de website (zonder pictogram de eerste letter). Niet op verymooi.nl zelf (daar doet het thema
  `theas` het; herkend aan `theas_login_interim()`), uit te zetten met het filter `theas_monitor_login_style`.
  Gedeeld met de wachtwoordpagina: `assets/brand.css` (lettertypen, kleuren, icoontegel) en `assets/dots.js` (stippenveld
  met het icoon in het midden). Houd beide schermen gelijk.
- `feedback.php`, `assets/feedback.js`: balk op de website (Live/Lokaal, *Pagina bewerken*, *Iets melden*); het
  dashboard haalt de meldingen op (`GET /feedback`, `POST /feedback/ack`).
- `widget.php`, `assets/widget.css` (vanaf 1.16.0): widget *Verymooi* op het dashboard van wp-admin (id nog
  `theas_monitor_question`): bezoekers deze maand t.o.v. vorige maand, 30 dagen als balkjes, populairste pagina's, en
  wat het dashboard meestuurt via `POST /dashboard` (optie `theas_monitor_dashboard`: stand, scores, klantomgeving,
  vragen met hun stand, welke onderdelen de klant ziet), plus het formulier voor een nieuwe vraag.
- `site-editor.php`, `assets/site-editor.js`: waarschuwing bij *Site bewerken* (blokthema's): alleen header en footer.
- `visits.php`: bezoekers tellen zonder cookies (script in `wp_footer` → openbare route `POST /hit`; dagcodes in de tabel
  `{prefix}theas_monitor_visits`, totalen per dag in de optie `theas_monitor_visits`; veld `visits` in `/status`). Vanaf
  1.11.0 ook unieke bezoekers per maand/week (de browser stuurt de datum van zijn vorige bezoek mee, uit localStorage)
  en tellen browsers van beheerders/redacteuren (`theas_monitor_own`) en achtergrondtabbladen niet mee. Vanaf 1.15.0
  zet `?niet-tellen=1` een browser ook zonder inloggen op eigen (`?wel-tellen=1` terug), net als bij de affiliate-sites.
- `insights.php`: inzichten per dag zonder cookies (tabel `{prefix}theas_monitor_insights`: pagina's, herkomst, apparaten,
  zoekopdrachten via het bezoekerssignaal; 404's en formulieren op de server; contactklikken); veld `insights` in `/status`.
  Eenmalig inloggen (`/login`) kan vanaf 1.12.0 ook met `email`: dan als die gebruiker, nooit als iemand anders.
- `updates.php`: plugins en thema's bijwerken vanuit het dashboard (`POST /update` met `plugins` en `themes`), met de
  upgraders van WordPress; alleen wat WordPress zelf als update kent, en alleen met directe schrijfrechten.
- `temp-password.php`: vinkje *Tijdelijk wachtwoord* bij een gebruiker (user meta `theas_monitor_temp_password`), alleen
  voor de eigenaar (herkend aan de sha256 van zijn e-mailadres; de repo is openbaar, dus nooit het adres zelf). Na het
  inloggen naar het profiel en een vaste melding tot de gebruiker zelf een nieuw wachtwoord instelt.
- `admin-menu.php`: beheermenu met "Overig" (Dashboard, berichttypes, Formulieren, WooCommerce, dan de rest ingeklapt);
  eigen keuzes per website in de optie `theas_monitor_menu` (alleen wat afwijkt van de standaard).
- `updater.php`: updates via GitHub-releases (`Update URI` + filter `update_plugins_github.com`).
- `.github/workflows/release.yml`: bij een tag `v*` de zip `theas-monitor.zip` bouwen en een release publiceren.
- `bin/release.sh` en `CLAUDE.md` zitten niet in de zip (`export-ignore` in `.gitattributes`).

## Werkwijze

- Begin altijd met `git pull --ff-only`; werk op `main`.
- Commit wijzigingen met een korte Nederlandse boodschap. Pushen naar `main` zonder tag publiceert niets.
- Uitbrengen: `bin/release.sh 1.2.0 "Wat er veranderd is"` (semver; hoger dan de huidige versie). Dat zet de versie
  op beide plekken in `theas-monitor.php`, commit, tagt, pusht en werkt de kopie in het verymooi-project bij.
  **Een release komt binnen 12 uur op alle gekoppelde websites terecht**: vraag de gebruiker altijd eerst om
  bevestiging en controleer vooraf met `php -l` (op deze Mac staat geen PHP: `docker exec -i <site>-wordpress-1 php -l < bestand.php`;
  `bin/release.sh` doet dat zelf).
- Teruggaan naar een oude versie: nooit tags verwijderen of herschrijven; breng een nieuwe, hogere versie uit met
  de oude code (`git checkout v1.1.0 -- theas-monitor.php updater.php`, dan `bin/release.sh`).

## Afspraken

- Geen geheimen in de code: het gedeelde geheim staat alleen in de database van de site en van het dashboard.
- Elke nieuwe REST-route voor het dashboard blijft achter `permission_callback => 'theas_monitor_verify'` (HMAC-handtekening).
  Uitzonderingen: `POST /feedback/new` voor ingelogde gebruikers van de website zelf (REST-nonce, `is_user_logged_in`) en
  `POST /hit` (openbaar; hoogt alleen de bezoekersteller op, geeft niets terug).
- De naam is Verymooi Monitor; slug, map, opties, functies en routes heten nog `theas-monitor`/`theas_monitor`. Niet
  hernoemen: daar hangen updates, koppelingen en het dashboard aan.
- De velden van `theas_monitor_status()` worden gelezen door het dashboard in het verymooi-project
  (`../../Verymooi/verymooi.nl/wp-content/themes/theas/inc/monitor.php`); hernoem of verwijder ze niet
  zonder dat ook daar aan te passen. Alleen toevoegen is veilig.
- `theas_monitor_content()` (laatste inhoudswijziging in `/status`) gebruikt dezelfde voorwaarden als `CONTENT_SQL` in
  `bin/claude-sync.py` van het verymooi-project, dat de lokale kopieën controleert; pas ze samen aan.
- Minimaal WordPress 6.0 en PHP 7.4 (geen syntax van nieuwere PHP-versies).
- Stijl: tabs, WordPress-codeerstijl, Nederlandse commentaren en teksten, net als de bestaande code.
