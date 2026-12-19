```
   _____ ______   __________  ____  ______
  / ___// ____/  / ____/ __ \/ __ \/ ____/
  \__ \/ /_     / /   / / / / /_/ / __/   
 ___/ / __/    / /___/ /_/ / _, _/ /___   
/____/_/       \____/\____/_/ |_/_____/   
```

# Solid Frames Core

![Version](https://img.shields.io/badge/version-1.6.1-blue)
![Type](https://img.shields.io/badge/type-MU--Plugin-informational)
![PHP](https://img.shields.io/badge/PHP-%3E%3D7.4-777bb4)
![WordPress](https://img.shields.io/badge/WordPress-%3E%3D5.5-21759b)

WordPress MU-Plugin (Must-Use) mit globalen Sicherheits- und Performance-Standards für Solid-Frames-Projekte: `sf_core_security.php` (Sicherheit, Hardening, Kommentare, Workflow) `sf_core_mcp_policy.php` (Berechtigungen pro MCP-Benutzer), `sf_core_entries.php` (Abilities für Einträge freigegebener Inhaltstypen) und `sf_core_cache.php` (Cache-Leerung Varnish + Cloudflare). Die Dateien werden immer gemeinsam ausgerollt.

AVIF/WebP gehört nicht hierher: Das liefern nginx (Snippet `agency_images_delivery-v2.conf` in `sf-server-config`, Auswahl über den `Accept`-Header) und Cloudflare (Cache Rule „Bilder je Format getrennt cachen“, SOL-126) für alle Seiten aus, ohne das HTML zu ändern. Das frühere `sf_core_images.php` (`<picture>`-Wrapper) ist deshalb entfernt, siehe [Bilder](#bilder).

## Inhaltsverzeichnis

- [Installation](#installation)
  - [Ausrollen und Aktualisieren per WP-CLI / Shell](#ausrollen-und-aktualisieren-per-wp-cli--shell)
- [Anforderungen](#anforderungen)
- [Funktionen](#funktionen)
  - [Funktionalität & Workflow](#funktionalität--workflow)
  - [Sicherheit & Hardening](#sicherheit--hardening)
  - [MCP-Richtlinie](#mcp-richtlinie)
  - [Einträge per MCP](#einträge-per-mcp)
  - [Rechte der Agent-Konten](#rechte-der-agent-konten)
  - [Bilder](#bilder)
  - [Kommentare](#kommentare)
- [Cache](#cache)
- [Changelog](#changelog)

## Installation

Die Dateien `sf_core_security.php`, `sf_core_mcp_policy.php` und `sf_core_cache.php` in das Verzeichnis `wp-content/mu-plugins/` der WordPress-Installation kopieren.

```
wp-content/
└── mu-plugins/
    ├── sf_core_cache.php
    ├── sf_core_mcp_policy.php
    └── sf_core_security.php
```

MU-Plugins werden automatisch aktiviert, ein manuelles Aktivieren im Plugin-Bereich ist nicht nötig oder möglich.

### Ausrollen und Aktualisieren per WP-CLI / Shell

`wp plugin install` kann MU-Plugins nicht installieren (es legt Plugins in `wp-content/plugins/` ab, nicht in `mu-plugins/`). Stattdessen wird die Datei direkt von GitHub geladen. Im WordPress-Verzeichnis:

```bash
mkdir -p wp-content/mu-plugins
for f in sf_core_security.php sf_core_mcp_policy.php sf_core_cache.php; do
  curl -fsSL -o "wp-content/mu-plugins/$f" \
    "https://raw.githubusercontent.com/solid-frames/solid-frames-core/main/$f"
done
```

Ein Update funktioniert mit demselben Befehl. Für reproduzierbare Rollouts statt `main` einen Tag oder Commit-Hash in der URL verwenden. Das Repository ist öffentlich, ein Token ist nicht nötig.

#### Mehrere Seiten auf einmal

Für mehrere Installationen auf einem Server liegt das Skript `deploy-core.sh` im Repository. Es findet die Installationen selbst, lädt die drei Dateien in der angegebenen Version, prüft sie mit `php -l`, zeigt pro Datei den Versionssprung (`1.3.2 -> 1.5.0`) und schreibt sie bei `--apply` als Besitzer der Installation. Die Ausgabe ist in getrennte Blöcke gegliedert: `AENDERUNGEN` (pro Seite die Dateien, die sich ändern, mit `+` für neu und `~` für geändert), `UNVERAENDERT` (pro Seite nur die Namen der Dateien, die schon aktuell sind), `HINWEISE` (übersprungene Seiten, veraltete Dateien) und am Ende eine Zusammenfassung. Farben gibt es nur im Terminal und nicht bei `NO_COLOR=1`. Kann eine Datei nicht geschrieben werden, steht `FEHLER` im Block und das Skript endet mit Exit 1. Den vollständigen Diff gibt es nur, wo die Versionen nichts erklären (gleiche oder unbekannte Version bei abweichendem Inhalt, also vermutlich von Hand geändert), oder mit `SHOW_DIFF=1`. Es legt keine Sicherungskopien an.

```bash
git ls-remote https://github.com/solid-frames/solid-frames-core main   # vollständiger Hash von main
./deploy-core.sh <hash>              # Vorschau, ändert nichts
./deploy-core.sh <hash> --apply      # ausrollen
```

Als Version ist der vollständige Commit-Hash (40 Hex-Zeichen) Pflicht. Branches und Tags lassen sich verschieben, ein Kurz-Hash kann mehrdeutig sein, ein vollständiger Hash nicht.

Die Installationen werden bei jedem Lauf automatisch unter `/home/*/htdocs/*/wp-config.php` gefunden, es wird keine Liste gespeichert. Ein anderes Muster lässt sich mit `SITE_GLOB='/pfad/*/wp-config.php'` angeben.

Sicherheit (Audit 2026-12-02):

- Geschrieben wird per `runuser` als Besitzer der jeweiligen Installation, nicht als root. Legt eine kompromittierte Seite einen Symlink auf das Verzeichnis einer anderen, scheitert der Schreibversuch an den Dateirechten.
- Installationen mit einem Symlink im Pfad (`<site>`, `wp-config.php`, `wp-content`, `wp-content/mu-plugins`) oder mit `mu-plugins` außerhalb der Installation werden übersprungen. Das Skript endet dann mit Exit-Code 2 und nennt die Seiten.
- Installationen, deren `wp-config.php` root gehört, werden übersprungen, sonst liefe der Schreibpfad als root.
- Auch gelesen wird als Besitzer der Installation, mit Zeitlimit. Dateien über 2 MB werden ohne Diff ersetzt.
- Alle Ausgaben mit Pfaden oder Inhalten der Installationen (Seitenpfad, Diff, Versionszeile) werden von Steuerzeichen und unsichtbaren Unicode-Richtungszeichen (z. B. U+202E) befreit, damit sie das root-Terminal nicht manipulieren oder Text verdreht anzeigen können. Bytes, die kein gültiges UTF-8 sind, werden als `?` ausgegeben, das Skript läuft weiter.

Installierte Version prüfen:

```bash
grep -m1 'Version:' wp-content/mu-plugins/sf_core_*.php
wp plugin list --status=must-use
```

Es gibt keine automatischen Updates, das Plugin wird nur beim Ausrollen aktualisiert.

## Anforderungen

| Voraussetzung | Version |
| --- | --- |
| WordPress | ≥ 5.5 (wegen `wp_sitemaps_add_provider`) |
| PHP | ≥ 7.4, mit `mbstring`-Extension |

## Funktionen

### Funktionalität & Workflow

| Funktion | Beschreibung |
| --- | --- |
| Upload-Mimetypes | Erlaubt den Upload von `.vcf`-Dateien. |
| Update-Benachrichtigungen | Deaktiviert E-Mail-Benachrichtigungen bei automatischen Core-, Plugin- und Theme-Updates sowie beim Admin-E-Mail-Check. |
| `<head>`-Aufräumen | Entfernt unnötige Links (RSD, WLW-Manifest, Shortlink). |

### Sicherheit & Hardening

| Funktion | Beschreibung |
| --- | --- |
| Generator & XML-RPC | Entfernt den WordPress-Generator-Meta-Tag und deaktiviert XML-RPC (zusätzlich zu Blocks auf Vhost-/CDN-Ebene). |
| `X-Pingback`-Header | Wird aus der Response entfernt. |
| REST-API-Nutzerliste | Blockiert `/wp/v2/users` für nicht angemeldete Nutzer. |
| REST-Index | Sperrt `/wp-json/` und die Namespace-Listen (`/wp-json/<namespace>`) für Gäste, damit Plugins und Routen nicht auslesbar sind. Die Routen selbst (Burst, Bricks, Formulare) bleiben nutzbar. |
| MCP `DELETE` | Anfragen mit `DELETE` auf den Namespace `mcp` werden mit 405 abgewiesen. |
| Fingerprinting | Entfernt den REST-`Link`-Header und -`<link>` im `<head>`, die oEmbed-Discovery-Links, den Shortlink-Header und ersetzt jedes `?ver=` bei Skripten und Styles (Core, Plugins, Theme) durch einen Hash, der sich bei jedem Update ändert (Cache-Busting bleibt, Versionen sind nicht ablesbar). |
| Autor-Enumeration | Leitet Autoren-Archivseiten (`is_author()`) mit Priorität vor Cores `redirect_canonical` auf die Startseite um, entfernt Autor-Daten aus oEmbed-Antworten und deaktiviert den User-Sitemap-Provider. |
| Application Passwords | Standardmäßig deaktiviert. Pro Projekt freischaltbar über `define( 'SF_ALLOW_APP_PASSWORDS', true );` in der `wp-config.php` (z. B. für den Bricks-Builder-MCP). Nur bei Bedarf aktivieren und einen eigenen Benutzer mit minimaler Rolle verwenden. |
| MCP-Zugang | Application Passwords gelten nur für Routen unter `/wp-json/mcp/`. Für alle anderen REST-Routen (z. B. `wp/v2`, `wp-abilities/v1`, `batch/v1`) gibt es mit einem Application Password `403`. Weitere Routen bei Bedarf per Filter `sf_app_password_routes`. Optional begrenzt `define( 'SF_APP_PASSWORD_USERS', 'sf.agent,michael.agent' );` Application Passwords auf die genannten Benutzer. Jede per Application Password ausgeführte Ability landet als `sf-mcp: user=… ability=…` im PHP-Fehlerlog (ohne Eingaben). |
| Access-Token auf `/mcp` | Mit `define( 'SF_ACCESS_TEAM_DOMAIN', 'solid-frames.cloudflareaccess.com' );` und `define( 'SF_ACCESS_AUD', '<AUD-Tag>' );` nimmt WordPress Anfragen auf `/wp-json/mcp/…` nur an, wenn sie das signierte Token von Cloudflare Access tragen (Header `Cf-Access-Jwt-Assertion`). Geprüft werden Signatur (RS256, Schlüssel des Teams, eine Stunde zwischengespeichert), Aussteller, Zielgruppe (AUD-Tag der Access-Anwendung „MCP-Zugang <domain> (nur Portal)“) und Ablaufzeit. Ohne gültiges Token: `403`, Protokollzeile `sf-mcp: access-token abgelehnt grund=…`. Schließt die Umgehung über `POST /` mit Formularfeld `rest_route=/mcp/…`, die Access und die WAF nicht sehen (Test 2026-12-03), und jeden Zugriff am Cloudflare vorbei. Ohne die Konstanten bleibt alles wie bisher. Kann WordPress die Schlüssel nie abrufen, wird abgelehnt (fail closed). |
| Agent-Benutzer | Mit `define( 'SF_AGENT_USERS', 'sf.agent,michael.agent' );` können sich die genannten Benutzer nur per Application Password anmelden: kein Login über `wp-login.php`, kein „Passwort vergessen“, Login-Cookies werden für sie ignoriert. Gedacht für die KI-Benutzer hinter dem MCP-Portal. Agent-Benutzer dürfen immer Application Passwords nutzen, auch wenn sie in `SF_APP_PASSWORD_USERS` fehlen. |
| Login-Fehlermeldungen | Vereinheitlicht über einen `authenticate`-Filter auf eine neutrale Meldung, damit keine Rückschlüsse auf gültige Benutzernamen möglich sind. Andere Meldungen (z. B. Passwort-Richtlinie) bleiben sichtbar. |
| Passwort-Reset-Absicherung | Verrät über `lostpassword_post` nicht, ob ein Benutzername/E-Mail existiert; einheitliche Bestätigungsmeldung unabhängig vom Ergebnis. |
| Passwort-Richtlinie | Erzwingt mindestens 14 Zeichen (NIST 800-63B: Länge statt erzwungener Komplexität) bei Profiländerungen, Passwort-Resets und Änderungen über die REST-API. |

### MCP-Richtlinie

`sf_core_mcp_policy.php` (SOL-210, SOL-211) legt pro MCP-Benutzer fest, welche Abilities er über `/wp-json/mcp/…` aufrufen darf. MCP-Benutzer ist jeder angemeldete Benutzer, der den MCP-Zugang anspricht, auch ein Mensch mit Login-Cookie; Agent-Benutzer (`SF_AGENT_USERS`) sind ein Sonderfall davon. Die Prüfung läuft als `rest_pre_dispatch`-Filter mit Priorität 6, also nach dem Access-Token (4) und der Application-Password-Prüfung (5) und bevor WordPress die Anfrage ausführt. Sie greift nur auf der MCP-Route und nur für angemeldete Benutzer. Ohne die Konstanten bleibt alles wie bisher.

Konfiguration in der `wp-config.php`:

```php
// Richtlinie pro MCP-Benutzer (user_login, Groß-/Kleinschreibung egal).
// 'allow' (Erlaubnisliste) ist Pflicht, 'deny' (Sperrliste) optional.
define( 'SF_MCP_POLICY', [
    'agent.example' => [ 'allow' => [ '*' ], 'deny' => [ 'bricks/delete-*' ] ],
    'kunde.example' => [ 'allow' => [ 'bricks/get-*', 'bricks/create-post' ] ],
] );

// Globale Sperre für alle MCP-Benutzer, als Array oder kommagetrennte Zeichenkette.
// Wirkt auch ohne SF_MCP_POLICY.
define( 'SF_MCP_DENY', 'danger/*, bricks/purge-cache' );
```

| Regel | Verhalten |
| --- | --- |
| Muster | Nur `*` ist Platzhalter und passt auch auf `/` (`bricks/get-*`). Vergleich ohne Beachtung der Groß-/Kleinschreibung. |
| Reihenfolge | Globale Sperre, dann Sperrliste des Benutzers, dann Erlaubnisliste. Verboten gewinnt immer. |
| Benutzer ohne Eintrag | Ist `SF_MCP_POLICY` gesetzt, darf ein Benutzer ohne Eintrag auf `/mcp` nichts, auch nicht `tools/list`. Zwei Einträge, die sich nur in der Schreibweise unterscheiden, gelten als kaputt. |
| Aufrufwege | Geprüft wird der Name der Ability beim direkten Werkzeug (`bricks-create-post`, über die Registry auf `bricks/create-post` zurückgeführt; passen mehrere Abilities, müssen alle erlaubt sein) und der innere `ability_name` von `mcp-adapter-execute-ability`. `mcp-adapter-discover-abilities` und `mcp-adapter-get-ability-info` brauchen keine Erlaubnis (die globale Sperre und die eigene Sperrliste gelten trotzdem). |
| Methoden | Mit Richtlinie sind `initialize`, `ping`, `tools/list` und `notifications/*` frei, `tools/call` wird geprüft, jede andere Methode ist gesperrt. Ohne Richtlinie (nur `SF_MCP_DENY`) bleiben andere Methoden unberührt. |
| Batch | Ein Batch wird vollständig geprüft, ein einziger verbotener Aufruf lehnt die ganze Anfrage ab (keine Teilausführung). |
| Fail closed | Defekter oder leerer Body (`POST`), Nachricht ohne `method`, `tools/call` ohne Namen, `execute-ability` ohne `ability_name`, eine kaputte Konfiguration (Richtlinie kein Array, Eintrag ohne `allow`, Muster kein Text, Sperre weder Array noch Text) oder eine nicht lesbare Registry lehnen die Anfrage ab. `GET`, `HEAD`, `OPTIONS` und `DELETE` tragen keine Aufrufe (`DELETE` weist `sf_core_security.php` mit 405 ab). |
| Fehlende Sicherheitsdatei | Fehlt `sf_route_matches()` (halbes Ausrollen), wird jeder Benutzer mit Eintrag in der Richtlinie abgelehnt. |
| Ablehnung | `403` mit neutraler Meldung („Nicht erlaubt.“), die nichts über Abilities oder Richtlinie verrät. Pro Ablehnung eine Protokollzeile `sf-mcp: policy abgelehnt user=… ability=…`, nur Benutzer und Name, keine Eingaben. Alles außer sichtbarem ASCII wird zu `?`, Namen werden auf 100 Zeichen gekürzt. Bei Ablehnungen ohne Ability steht dort `(body)`, `(parameter)`, `(methode:…)`, `(konfiguration)`, `(nicht-in-richtlinie)`, `(registry)` oder `(routenpruefung)`. |

Beim Zusammenstellen hilft `tools/mcp-policy-generator.html`: lokal im Browser öffnen, die Ausgabe von `mcp-adapter-discover-abilities` einfügen, pro Benutzer Abilities ankreuzen und den fertigen `define()`-Block kopieren. Die Seite sendet und schreibt nichts, eingetragen wird von Hand.

Nicht Teil dieser Version: Filtern der Ability-Liste (`tools/list` bleibt unverändert), Verwaltungsoberfläche, Aufgehen von `SF_AGENT_USERS` in der Richtlinie.

### Einträge per MCP

`sf_core_entries.php` (Core 1.6.0, SOL-224; ab 1.6.1 mit Korrektur von `modified_gmt`, SOL-226) macht Einträge ausgewählter Inhaltstypen für KI-Agenten bearbeitbar. Gedacht ist es für Inhaltstypen, für die es sonst keine Ability gibt: per Code im Theme oder in einem Plugin registriert, nicht für Bricks aktiviert und nicht in ACF angelegt (dann erzeugt auch ACF 6.8 keine Abilities). Beispiel: Fallstudien, Experten oder Fachartikel als eigene Inhaltstypen.

Konfiguration in der `wp-config.php`, ohne die Konstante registriert das Modul nichts:

```php
// Slugs der freigegebenen Inhaltstypen, kommagetrennt.
define( 'SF_ENTRY_TYPES', 'fallstudie,experte' );
```

| Ability | Was sie tut | Nötiges WordPress-Recht |
| --- | --- | --- |
| `sf/list-entries` | Einträge eines Typs auflisten (Suche, Status, Seiten zu höchstens 50), nur bearbeitbare | `edit_posts` des Typs |
| `sf/get-entry` | Einen Eintrag lesen: Titel, Slug, Inhalt, Auszug, Status, `modified_gmt`, Link, ACF-Felder, SEO-Felder | `edit_post` für den Eintrag |
| `sf/create-entry` | Neuen Eintrag anlegen, ohne `status` als Entwurf | `create_posts` des Typs, für `publish`/`private` zusätzlich `publish_posts` |
| `sf/update-entry` | Titel, Inhalt, Auszug, Status, ACF- und SEO-Felder ändern; nur mitgegebene Werte | `edit_post`, für den Wechsel auf `publish`/`private` zusätzlich `publish_posts` |
| `sf/delete-entry` | In den Papierkorb verschieben (wiederherstellbar) | `delete_post` für den Eintrag |

| Regel | Verhalten |
| --- | --- |
| Rechte | Allein über die WordPress-Rolle des Benutzers, keine eigene Rechte-Konstante (Entscheidung: [ADR 0001](docs/adr/0001-rechte-ueber-wordpress-rollen.md)). Wer zusätzlich einzelne Abilities pro MCP-Benutzer sperren will, nutzt die [MCP-Richtlinie](#mcp-richtlinie). |
| Freigegebene Typen | Nur Einträge der Typen aus `SF_ENTRY_TYPES`. Einträge anderer Typen (z. B. Seiten) gelten als „nicht gefunden“, genauso Einträge im Papierkorb. Ein freigegebener, aber nicht registrierter Typ wird abgelehnt. |
| Status | `draft`, `pending`, `publish`, `private`. „Deaktivieren“ heißt: auf `draft` setzen. Geplante Beiträge (`future`) gehen nicht. Bleibt der Status gleich, braucht es kein Recht zum Veröffentlichen. |
| ACF-Felder | Nur Felder der obersten Ebene aus den Feldgruppen, die ACF dem Typ zuordnet (Layout-Felder wie Tab ausgenommen). Gelesen und geschrieben wird unformatiert (z. B. Bild-ID statt Bild-Array), geschrieben über den Feldschlüssel. Unbekannte Feldnamen lehnen den ganzen Aufruf ab. Ohne ACF ist `fields` leer. |
| SEO-Felder | Nur mit aktivem The SEO Framework: `title`, `description`, `og_title`, `og_description`, `twitter_title`, `twitter_description`, `canonical` (Metafelder `_genesis_title` usw., siehe [TSF-Doku](https://kb.theseoframework.com/kb/data-stored-in-your-database/)). Leerer Text setzt das Feld zurück auf automatisch. Canonical nur als `http(s)`-Adresse. Robots (`noindex` usw.) und Weiterleitung bleiben bewusst im Backend. Ohne TSF ist `seo` `null` und `seo` im Aufruf wird abgelehnt. |
| Alles oder nichts | ACF- und SEO-Werte werden geprüft, bevor etwas gespeichert wird. Ein ungültiges Feld lehnt den Aufruf ab, ohne dass Titel oder Inhalt geändert werden. |
| Gleichzeitiges Bearbeiten | `sf/update-entry` mit `expected_modified` (Wert `modified_gmt` aus `sf/get-entry`) lehnt mit Fehler `sf_entry_conflict` ab, wenn der Eintrag inzwischen geändert wurde. |
| Inhalt | Läuft durch `wp_insert_post`/`wp_update_post`: ohne das Recht `unfiltered_html` filtert WordPress HTML wie im Editor. |
| Löschen | Nur Papierkorb. Endgültig löschen und Papierkorb leeren gehen nur im Backend. Ist der Papierkorb abgeschaltet (`EMPTY_TRASH_DAYS` = 0), lehnt `sf/delete-entry` ab, weil WordPress sonst sofort endgültig löschen würde. |
| Protokoll | Jeder Aufruf per Application Password steht wie jede Ability als `sf-mcp: user=… ability=…` im PHP-Fehlerlog (`sf_core_security.php`). |
| Registrierung | Die Abilities hängen sich an `wp_abilities_api_init` (WordPress ≥ 6.9) in der Kategorie `sf-entries` und sind für den MCP-Adapter freigegeben (`meta.mcp.public`). Im MCP-Portal heißen die Werkzeuge `sf-list-entries` usw. oder sie laufen über `mcp-adapter-execute-ability`. |

**Rechte für einen Kunden-Benutzer einrichten.** Inhaltstypen, die per Code mit `capability_type => 'post'` registriert sind, nutzen dieselben Rechte wie normale Beiträge. Eine Rolle mit `edit_posts` darf dann auch Blogbeiträge bearbeiten, und zwar über die Abilities anderer Plugins. Zwei Wege, das einzugrenzen:

1. Ein eigener `capability_type` für den Inhaltstyp im Theme (z. B. `'capability_type' => 'fallstudie', 'map_meta_cap' => true`) und eine Rolle, die nur diese Rechte hat (`edit_fallstudies`, `publish_fallstudies` usw.). Das ist die saubere Lösung, ändert aber das Theme.
2. Ohne Theme-Änderung: die Rolle bekommt die normalen Beitragsrechte, und die [MCP-Richtlinie](#mcp-richtlinie) erlaubt dem Benutzer nur die Einträge-Abilities:

```php
define( 'SF_MCP_POLICY', [
    'kunde.example' => [ 'allow' => [ 'sf/*' ] ],
] );
```

Eine passende Rolle per WP-CLI (Beispiel für Weg 2, darf eigene und fremde Einträge bearbeiten, veröffentlichen und in den Papierkorb legen):

```bash
wp role create sf_redaktion "Redaktion (MCP)" --clone=author
wp cap add sf_redaktion edit_others_posts delete_others_posts edit_private_posts read_private_posts
```

### Rechte der Agent-Konten

Standard seit 2026-12-19 (SOL-227, [ADR 0002](docs/adr/0002-rechte-der-agent-konten.md)): Agent-Konten sind **Redakteure** mit zwei Zusatzrechten am Benutzer, nie Administratoren.

| Recht | Warum |
|---|---|
| Rolle `editor` | Seiten, Beiträge, Medien, Einträge, veröffentlichen |
| `manage_options` | Bricks: globale Einstellungen, Variablen, CSS neu erzeugen, Aufräumen. Polylang-Übersetzung: seitenweite Läufe |
| `edit_theme_options` | Bricks: Menüs |
| `bricks_edit_content` | Bricks-Builder-Stufe (die Abilities oben prüfen WordPress-Rechte, nicht `bricks_full_access`) |
| `bricks_upload_svg_off`, `bricks_execute_code_off`, `unfiltered_html: false` | gesperrt |

Ohne Administrator-Rolle können Agenten keine Plugins installieren oder aktivieren, keine Themes wechseln, keine Benutzer anlegen und WordPress nicht aktualisieren. Einzelne Abilities, die trotz `manage_options` gesperrt bleiben sollen (z. B. `acf/register-*`), sperrt die [MCP-Richtlinie](#mcp-richtlinie).

Eingerichtet wird das mit `tools/mcp-agent-setup.sh <domain> --apply` (stuft einen Agenten, der noch Administrator ist, auf Redakteur herunter). Von Hand:

```bash
wp user set-role sf.agent editor
wp user add-cap sf.agent manage_options
wp user add-cap sf.agent edit_theme_options
```

Welche Abilities einem Konto fehlen und warum, zeigt (nur lesen):

```bash
wp eval --user=sf.agent 'foreach ( wp_get_abilities() as $n => $a ) { $r = $a->check_permissions( null ); if ( is_wp_error( $r ) ) echo $n, "\t", $r->get_error_message(), "\n"; }'
```

Fehler wegen fehlender Eingaben (`Missing required …`) sind dabei kein Rechteproblem.

### Bilder

`sf_core_images.php` gibt es nicht mehr (entfernt 2026-12-02). Es hat `<img>` aus den Uploads in `<picture>` mit `<source>` für `.jpg.avif`/`.jpg.webp` verpackt. Gedacht war das als Ersatz für die Auswahl per `Accept`-Header, weil Cloudflare früher nur eine Fassung pro URL cachte. Seit der Cache Rule mit Vary auf `Accept` (SOL-126) cacht Cloudflare AVIF, WebP und Original getrennt; nginx liefert unter derselben URL das passende Format, auch für CSS-Hintergründe. Der `<picture>`-Wrapper war damit doppelt und hat das HTML verändert (Selektoren wie `.eltern > img` griffen nicht mehr).

`deploy-core.sh` verteilt die Datei nicht mehr. Liegt sie noch in einem `mu-plugins`-Verzeichnis, meldet das Skript sie als `VERALTET`; dann von Hand löschen, z. B. als Site-Benutzer:

```bash
rm wp-content/mu-plugins/sf_core_images.php
```

### Kommentare

| Funktion | Beschreibung |
| --- | --- |
| Global deaktiviert | Kommentare und Trackbacks werden für alle Post-Typen deaktiviert. |
| Admin-UI bereinigt | Entfernt Kommentarverwaltung aus Admin-Menü und Admin-Bar sowie das Dashboard-Widget für aktuelle Kommentare. |
| Direktzugriff | Zugriffe auf `edit-comments.php` werden umgeleitet. |

## Tests

Bei jedem Push und Pull Request prüft GitHub (`.github/workflows/ci.yml`):

- PHP-Syntax des MU-Plugins (PHP 8.3 und 8.5)
- `tests/access-jwt-test.php`: Prüfung des Access-Tokens mit eigenem Schlüsselpaar (gültig, ohne Header, fremde Signatur, falsche Zielgruppe/Aussteller, abgelaufen, `alg=none`, Schlüsselwechsel, Ausfall des Schlüsselabrufs)
- `tests/mcp-policy-test.php`: MCP-Richtlinie ohne WordPress, durch den `rest_pre_dispatch`-Filter (direktes Werkzeug und `execute-ability` mit nachgebauter Registry, Sperrliste vor Erlaubnisliste, Benutzer ohne Eintrag, Batch, defekter Body und fehlende Parameter, freie und unbekannte Methoden, mehrdeutige Werkzeugnamen, globale Sperre allein, kaputte Konfiguration, fehlende Routenprüfung und Registry, Logzeile ohne Steuerzeichen; die Konfigurationen laufen als eigene Prozesse)
- `tests/entries-test.php`: Einträge-Abilities ohne WordPress mit nachgebauten Beiträgen, Rechten, ACF und SEO Framework (Registrierung, Rechte pro Typ und Eintrag, Veröffentlichen nur mit `publish_posts`, nicht freigegebene Typen und Papierkorb, unbekannte ACF- und SEO-Felder, alles oder nichts, Konflikt über `expected_modified`, Canonical nur `http(s)`, Löschen nur in den Papierkorb; die Konfigurationen ohne Konstante, mit kaputter Konstante, ohne Papierkorb und ohne SEO Framework laufen als eigene Prozesse)
- PHPCS mit WordPress-Extra inkl. aller Sicherheitsregeln (`.phpcs.xml.dist`, ohne reine Formatierungsregeln)
- `deploy-core.sh` mit shellcheck und `tests/deploy-core-test.sh` (nachgebaute Installationen, kein Netz), einmal als normaler Benutzer und einmal als root (dann zusätzlich: Schreiben als Site-Besitzer mit zwei Testbenutzern)
- Geheimnis-Scan mit gitleaks (Binary per Prüfsumme geprüft)

Die Actions sind per Commit-SHA eingebunden, nicht per Tag. Lokal: `php tests/access-jwt-test.php`, `php tests/mcp-policy-test.php`, `php tests/entries-test.php`, `bash tests/deploy-core-test.sh` (als root mit Besitzer-Test) und `phpcs`.

Zeigt GitHub beim auszurollenden Commit einen roten Haken, nicht ausrollen.

## Cache

`sf_core_cache.php` leert nach Änderungen erst Varnish, dann Cloudflare (SOL-196). `deploy-core.sh` rollt es mit aus. Die Cloudflare Cache Rule für HTML wird je Zone erst eingeschaltet, wenn dort das Plugin läuft und `wp sf-cache status` passt; ohne Plugin bliebe ein alter Stand bis zu 4 Stunden am Edge.

**Konfiguration** in der `wp-config.php` der Seite (nie ins Repo):

```php
define( 'SF_CF_ZONE_ID', '<Zone-ID>' );
define( 'SF_CF_API_TOKEN', '<Token mit nur "Zone > Cache Purge">' );
// optional: define( 'SF_CACHE_LOG', true ); // auch Erfolge ins error_log
```

Ohne diese Konstanten wird nur Varnish geleert. Varnish-Server und Tag-Präfix liest das Plugin aus `~/.varnish-cache/settings.json`, wie das Plugin „CLP Varnish Cache“.

| Änderung | Varnish | Cloudflare |
| --- | --- | --- |
| Beitrag, Seite, Bricks-Inhalt, Begriff, Kommentar | ganze Site | geänderte URLs sofort, alle HTML-Seiten über Cache-Tag `sf-html` (höchstens 1× pro Minute, sonst per Cron) |
| Menü, Bricks-Template, Bricks-Einstellungen, SEO-Einstellungen | ganze Site | alle HTML-Seiten (`sf-html`) |
| Theme, Plugin, Core, Bricks-Styles, Button „Cache leeren“ | ganze Site | alles |

Das Plugin setzt für Gäste den Header `Cache-Tag: sf-html`, damit Cloudflare nur HTML leeren kann. Fehler stehen mit `[sf-cache]` im PHP-Fehlerprotokoll, der Request läuft immer weiter. Andere Plugins können `do_action( 'sf_cache_purge_site' )` oder `do_action( 'sf_cache_purge_urls', [ $url ] )` aufrufen.

```bash
wp sf-cache status            # Konfiguration und letzte 20 Purges
wp sf-cache purge             # ganze Site
wp sf-cache purge --all       # bei Cloudflare alles
wp sf-cache purge <url>...    # nur diese URLs
```

## Changelog

| Version | Änderungen |
| --- | --- |
| Agent-Rechte | SOL-227: Standard für Agent-Konten (Redakteur + `manage_options` + `edit_theme_options`, ADR 0002), `tools/mcp-agent-setup.sh` neu im Repo und richtet das ein. Keine Änderung an den MU-Plugins. |
| 1.6.1 | SOL-226: `modified_gmt` ist bei neuen Entwürfen nicht mehr `0000-00-00 00:00:00` (WordPress speichert dort keinen GMT-Wert; jetzt Umrechnung aus `post_modified`), damit `expected_modified` direkt nach dem Anlegen passt. `deploy-core.sh` gliedert die Ausgabe in Änderungen, Unverändertes und Hinweise mit Zusammenfassung; Schreibfehler führen zu Exit 1. |
| 1.6.0 | SOL-224: Neues MU-Plugin `sf_core_entries.php` mit fünf Abilities (`sf/list-entries`, `sf/get-entry`, `sf/create-entry`, `sf/update-entry`, `sf/delete-entry`) für die Inhaltstypen aus `SF_ENTRY_TYPES`, inklusive ACF-Feldern und SEO-Feldern von The SEO Framework. Rechte allein über die WordPress-Rolle (ADR 0001), Löschen nur in den Papierkorb. `deploy-core.sh` rollt die Datei mit aus. |
| 1.5.0 | SOL-210/SOL-211: Neues MU-Plugin `sf_core_mcp_policy.php` mit Richtlinie pro MCP-Benutzer (`SF_MCP_POLICY`: Erlaubnis- und Sperrliste mit `*`-Mustern) und globaler Sperre (`SF_MCP_DENY`). Jede Anfrage auf `/mcp` wird vor der Ausführung geprüft, ein verbotener Aufruf lehnt die ganze Anfrage mit 403 ab. `deploy-core.sh` rollt beide Dateien aus. |
| 1.4.0 | SOL-141: Auf `/mcp` prüft WordPress das signierte Token von Cloudflare Access (`SF_ACCESS_TEAM_DOMAIN`, `SF_ACCESS_AUD`). Schließt die Umgehung von Access und WAF per `POST /` mit `rest_route` im Formular. Gemeinsame Routenprüfung `sf_route_matches()`. |
| Cache 0.1.0 | Neue Datei `sf_core_cache.php`: Cache-Leerung Varnish + Cloudflare (SOL-196). `deploy-core.sh` rollt sie mit aus. |
| Images entfernt | `sf_core_images.php` gelöscht, `deploy-core.sh` rollt nur noch `sf_core_security.php` aus und meldet die alte Datei als `VERALTET`. AVIF/WebP kommen über nginx und die Cloudflare Cache Rule (SOL-126). |
| Images 1.0.0 | Neue Datei `sf_core_images.php`: AVIF/WebP per `<picture>` statt Content Negotiation im Accept-Header. |
| 1.3.2 | Review 3: `deploy-core.sh` bricht bei ungültigem UTF-8 in Pfaden nicht mehr still ab (Fund H), alle Pfad-Ausgaben laufen durch den Filter. Agent-Benutzer dürfen immer Application Passwords nutzen, auch ohne Eintrag in `SF_APP_PASSWORD_USERS`. |
| 1.3.1 | Review 2: Login-Maske und „Passwort vergessen“ verraten nicht mehr, welche Namen Agent-Konten sind (gleiche Meldung und Laufzeit wie bei falschem Passwort bzw. unbekanntem Benutzer). `deploy-core.sh`: nur noch vollständiger Commit-Hash, root-eigene Installationen werden übersprungen, Lesen als Besitzer mit Zeitlimit und Größengrenze, Unicode-Richtungszeichen werden aus Ausgaben entfernt. |
| 1.3.0 | Agent-Benutzer (`SF_AGENT_USERS`) können sich nur noch per Application Password anmelden (SOL-141). |
| 1.2.1 | Audit 2026-12-02: `the_content` liefert bei Regex-Fehler den Originalinhalt statt eines leeren (Fund 1). Passwort als Array beim Profil/Reset führt zu Fehlermeldung statt TypeError (Fund 2). Versions-Maskierung mit `wp_hash()` statt `md5` ohne Salt (Fund 5). Entscheidungen zu deutschen Texten und `vcf`-Upload dokumentiert (Funde 4, 6). `deploy-core.sh`: Commit/Tag Pflicht, Schreiben als Site-Besitzer, Symlinks werden übersprungen, Ausgaben ohne Steuerzeichen (Funde 9–11). CI: PHPCS, Actions per SHA, gitleaks per Prüfsumme (Funde 8, 12). |
| 1.2.0 | Application Passwords nur noch für die MCP-Route gültig, optionale Benutzer-Liste `SF_APP_PASSWORD_USERS`, Protokollzeile pro ausgeführter Ability (SOL-141). |
| 1.1.1 | `?ver=` wird für Plugins und Theme ebenfalls durch einen Hash ersetzt, oEmbed-Discovery-Links und Shortlink-Header entfernt (SOL-143). |
| 1.1.0 | REST-Index und Namespace-Listen für Gäste gesperrt, MCP-`DELETE` abgewiesen, REST-`Link`-Header/-Tag entfernt, WP-Version in `?ver=` durch Hash ersetzt (Pentest SOL-141/142/143). |
| 1.0.11 | Deployment-Anleitung (Shell/WP-CLI) in der README ergänzt, Code-Kommentar bereinigt. |
| 1.0.10 | Application Passwords per Konstante `SF_ALLOW_APP_PASSWORDS` projektweise freischaltbar (Standard bleibt deaktiviert). |
| 1.0.9 | Passwort-Richtlinie auf reine Längenprüfung (14 Zeichen) vereinfacht, REST-API-Passwortänderungen abgesichert, SVG-Upload-Freischaltung entfernt (wird von Bricks Builder gesteuert). |
| 1.0.8 | Autor-Enumeration über Hook-Priorität, oEmbed- und Sitemap-Filter geschlossen; Login-Fehler über `authenticate`-Filter vereinheitlicht; Passwort-Reset-Enumeration über `lostpassword_post` geschlossen; Passwort-Längenprüfung korrigiert (`mb_strlen` statt `strlen`). |
| 1.0.7 | Ausgangsstand. |

Aktuelle Version: siehe Header von `sf_core_security.php` (`Version:`-Feld) bzw. das Badge oben.
