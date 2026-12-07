# Verymooi Monitor

WordPress-plugin die het Verymooi-dashboard (verymooi.nl) de status van een website geeft: versies, updates,
Site Health, fouten, SEO van binnenuit, bezoekers, en een eenmalige inloglink voor wp-admin.

## Installeren

1. Download [`theas-monitor.zip`](https://github.com/matthijsvis/theas-monitor/releases/latest/download/theas-monitor.zip)
   en upload hem in wp-admin → Plugins → Nieuwe plugin.
2. Activeer de plugin en kopieer bij *Instellingen → Verymooi Monitor* de koppelcode.
3. Plak de koppelcode in het dashboard bij de website (*Monitor koppelen*).

## Website afschermen

Bij *Instellingen → Verymooi Monitor* kun je de hele website achter één wachtwoord zetten. Bezoekers zien dan een eigen
pagina met een wachtwoordveld; ingelogde gebruikers, wp-admin en robots.txt blijven werken. Aan- en uitzetten zet ook
*Zoekmachines ontmoedigen* aan en uit. De plugin Password Protected is daarmee niet meer nodig.

Snelheid en SEO meten werkt ook achter het wachtwoord: het dashboard zet een meetpas in het adres
(`?theas_pass=<verloopt>.<handtekening>`, HMAC met het monitorgeheim, hooguit een uur geldig, alleen GET). Daarmee
komen Google PageSpeed en de SEO-controle langs de wachtwoordpagina. Omdat de site dan *Zoekmachines ontmoedigen* aan
heeft, telt Google de pagina in de SEO-score als niet indexeerbaar.

## Inlogscherm

Het inlogscherm van WordPress (`wp-login.php`, ook *Wachtwoord vergeten* en *Nieuw wachtwoord*) krijgt dezelfde look als
dat van verymooi.nl en als de wachtwoordpagina: links het icoon, de naam en het adres van de website met het formulier,
rechts een stippenveld met het icoon in het midden. Het icoon is het Site-pictogram (*Instellingen → Algemeen*);
zonder pictogram staat er de eerste letter van de naam. Licht of donker volgt het systeem van de bezoeker. Uitzetten
kan met `add_filter( 'theas_monitor_login_style', '__return_false' );`.

## Meldingen en vragen

- **Op de website** zien ingelogde gebruikers rechtsonder een balk (verslepen kan; de plek wordt onthouden). Bovenin
  staat dat je op de voorkant van de live website zit (lokaal: *Lokaal*), daaronder de knoppen *Pagina bewerken* (de
  editor van wat je bekijkt) en *Iets melden*. Met *Iets melden* zet je fouten, wensen en vragen op een lijst (*Toevoegen*, ook over meerdere pagina's) en stuur je ze samen
  (*Versturen*), elk met desgewenst een gekozen element op de pagina en een schermafbeelding (kiezen, plakken of erin
  slepen; de knop legt uit hoe je er een maakt op je eigen systeem en in je browser).
  Op een telefoon (smaller dan 600 pixels) is de balk eerst een klein rond knopje; tik erop om hem open te klappen, en
  op × of ergens op de pagina om hem weer dicht te doen.
- **In wp-admin** staat op het dashboard de widget *Vraag aan Verymooi*.
- Het Verymooi-dashboard haalt alles elk kwartier op (ondertekend) en toont het bij de website. Vragen gaan direct
  per mail naar de beheerder, fouten en wensen elke nacht om 0:00 in één mail.
- Uitzetten per website bij *Instellingen → Verymooi Monitor*.

## Bezoekers

De plugin telt bezoekers voor het Verymooi-dashboard, zonder cookies en zonder persoonsgegevens. Elke pagina stuurt na
het laden één signaal (ook als de pagina uit een cache komt). Een bezoeker is een anonieme code uit IP-adres en browser,
met een geheim dat elke dag wisselt: dezelfde bezoeker telt één keer per dag, elke pagina als paginaweergave. Robots,
ingelogde gebruikers en de wachtwoordpagina tellen niet mee. Na een dag blijven alleen de totalen over. Het dashboard
toont per website de bezoekers per maand en een tijdlijn, en op de startpagina het totaal van de afgelopen maand.
Uitzetten bij *Instellingen → Verymooi Monitor* (of met het filter `theas_monitor_count`).

## Tijdelijk wachtwoord

Bij *Gebruikers → bewerken* (en bij een nieuwe gebruiker) staat het vinkje *Deze gebruiker heeft een tijdelijk
wachtwoord*. Alleen de eigenaar van Verymooi ziet en wijzigt dat vinkje. Een gebruiker met het vinkje gaat na het
inloggen meteen naar zijn profiel om een eigen wachtwoord in te stellen, en ziet in wp-admin (ook in de editor) een
melding die niet weg te klikken is. Zodra hij zelf een nieuw wachtwoord heeft ingesteld (profiel of *Wachtwoord
vergeten*), gaat het vinkje vanzelf uit. Verandert iemand anders zijn wachtwoord, dan blijft het staan.

## Site bewerken

Bij een blokthema toont een klik op *Site bewerken* (adminbalk) of *Weergave → Editor* eerst een waarschuwing: bewerk
daar alleen de header en de footer, en we raden af er verder veel te wijzigen. Daarna kun je toch doorgaan, of op de
website meteen naar *Pagina bewerken*. In de site-editor zelf staat dezelfde waarschuwing bovenaan. Links die
rechtstreeks naar de header, de footer of de patronen gaan, krijgen geen waarschuwing.

## Beheermenu

Het linkermenu van wp-admin toont standaard het Dashboard, Berichten, Media, Pagina's, de eigen berichttypes (ook
Producten), Formulieren en WooCommerce; de rest (instellingen, plugins, …) staat ingeklapt onder *Overig*. Bij
*Instellingen → Verymooi Monitor → Beheermenu* zet je per onderdeel aan of het direct zichtbaar is. Alleen wat afwijkt
van de standaard wordt bewaard, dus nieuwe onderdelen (van een plugin die later komt) volgen de standaard;
*Standaard herstellen* zet alles terug. Op Starfulness regelt het thema het menu zelf.

## Updates

Nieuwe versies verschijnen vanzelf bij Plugins en Dashboard → Updates (via de header `Update URI` en
`updater.php`); bijwerken is één klik, of zet automatisch bijwerken aan. Met *Check voor updates* bij de plugin op de
pagina Plugins kijk je meteen of er een nieuwe versie is.

Vanaf 1.14.0 kan het dashboard de plugins en thema's van de website ook zelf bijwerken: per stuk of alles tegelijk,
op de websitepagina bij *Plugins en thema's* (`updates.php`, route `POST /update`).

## Beveiliging

- Alleen bereikbaar met een ondertekend verzoek: HMAC-SHA256 over methode, route, tijd, nonce en body, met een
  venster van 5 minuten en elke nonce maar één keer.
- Het geheim staat alleen in de database van de website en van het dashboard; de code bevat geen geheimen.
- De inloglink is 60 seconden geldig, werkt één keer en staat alleen gehasht opgeslagen.
- Bijwerken (`POST /update`) installeert alleen updates die WordPress zelf al aanbiedt, voor de plugins en thema's
  die het dashboard noemt; nooit een ander pakket of een andere versie.

## Een nieuwe versie uitbrengen

Vanuit deze repo: `bin/release.sh 1.2.0 "Wat er veranderd is"`. Dat zet de versie in
`theas-monitor.php`, maakt een commit en een tag en pusht; de workflow `.github/workflows/release.yml` maakt de
zip en publiceert de release.

Vereist WordPress 6.0+ en PHP 7.4+. Licentie: GPL-2.0-or-later.
