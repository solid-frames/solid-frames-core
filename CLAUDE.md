# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Überblick

WordPress MU-Plugins (`sf_core_security.php`, `sf_core_mcp_policy.php`, `sf_core_entries.php` und `sf_core_cache.php`) mit globalen Sicherheits-Standards für alle Solid-Frames-Seiten, dazu `deploy-core.sh` zum Ausrollen auf mehrere Installationen eines Servers. Es gibt keinen Build-Schritt und keine Abhängigkeiten. Texte, Kommentare und die README sind auf Deutsch (Texte bewusst ohne `__()`); neue Texte und Kommentare ebenfalls auf Deutsch halten.

Die README enthält die vollständige Funktionstabelle und das Changelog. Bei Änderungen am Plugin die Versionsnummer im Plugin-Header, das Badge und die Changelog-Tabelle der README mitpflegen.

## Befehle

Entspricht der CI (`.github/workflows/ci.yml`):

```bash
php -l *.php                                # Syntax (alle MU-Plugins)
php tests/access-jwt-test.php               # Access-Token-Prüfung (ohne WordPress, Exit 0 = grün)
php tests/mcp-policy-test.php               # MCP-Richtlinie (ohne WordPress, startet die übrigen Konfigurationen selbst)
php tests/entries-test.php                  # Einträge-Abilities (ohne WordPress, startet die übrigen Konfigurationen selbst)
SF_TEST_MODE=aus php tests/access-jwt-test.php   # Variante ohne gesetzte Konstanten (auch 'boese-team' möglich)
phpcs                                       # WordPress-Extra, Konfiguration in .phpcs.xml.dist
shellcheck -S warning deploy-core.sh tests/*.sh tools/*.sh
bash tests/deploy-core-test.sh              # als normaler Benutzer
sudo bash tests/deploy-core-test.sh         # als root, zusätzlich Schreiben als Site-Besitzer
```

Es gibt keinen Einzeltest-Runner: Die Testdateien sind jeweils ein eigenständiges Skript. PHPCS ist nicht im Repo installiert (die CI holt WPCS per Composer, Versionen siehe `ci.yml`).

## Architektur

- **`sf_core_security.php`**: eine einzige Datei ohne Klassen, nur Hooks, in drei nummerierten Abschnitten (Workflow, Sicherheit/Hardening, Kommentare). Projektweise Konfiguration läuft über Konstanten in der `wp-config.php` (`SF_ALLOW_APP_PASSWORDS`, `SF_APP_PASSWORD_USERS`, `SF_AGENT_USERS`, `SF_ACCESS_TEAM_DOMAIN`, `SF_ACCESS_AUD`) und den Filter `sf_app_password_routes`. Ohne die Konstanten bleibt das jeweilige Verhalten aus.
- **MCP-Absicherung** (`/wp-json/mcp/`) greift über mehrere zusammenspielende `rest_pre_dispatch`-Filter und mehrere Hooks: Application Passwords nur auf MCP-Routen (`sf_route_matches()`), Prüfung des Cloudflare-Access-JWT (`sf_access_jwt_check()` mit RS256, JWKS-Abruf und Cache, eigene JWK→PEM-Konvertierung, fail closed), Agent-Benutzer, die sich nur per Application Password anmelden dürfen (`sf_is_agent_user()`, `authenticate`/`determine_current_user`). Änderungen an einem Teil müssen mit den anderen zusammen gedacht werden. Agent-Konten dürfen keine unterscheidbaren Login-Meldungen oder Laufzeiten erzeugen.
- **`sf_core_mcp_policy.php`** (SOL-210/SOL-211): Richtlinie pro MCP-Benutzer über `SF_MCP_POLICY` und globale Sperre `SF_MCP_DENY`, ein `rest_pre_dispatch`-Filter mit Priorität 6 (nach Access-Token 4 und Application Password 5). Lädt alphabetisch vor der Sicherheitsdatei und nutzt `sf_route_matches()` deshalb nur zur Anfragezeit. Begriffe stehen in `GLOSSARY.md`. `deploy-core.sh` rollt alle MU-Plugins gemeinsam aus.
- **`sf_core_entries.php`** (SOL-224, Core 1.6.0, Korrektur 1.6.1 SOL-226): fünf Abilities `sf/list-entries`, `sf/get-entry`, `sf/create-entry`, `sf/update-entry`, `sf/delete-entry` für die Inhaltstypen aus `SF_ENTRY_TYPES`, inklusive ACF-Feldern (über Feldschlüssel, unformatiert) und Textfeldern von The SEO Framework. Rechte kommen allein aus der WordPress-Rolle, keine eigene Rechte-Konstante und keine Oberfläche (`docs/adr/0001-rechte-ueber-wordpress-rollen.md`). Löschen nur in den Papierkorb. `tests/entries-test.php` ruft wie WordPress erst die `permission_callback`, dann die `execute_callback`.
- **`sf_core_cache.php`** (SOL-196): leert gesammelt auf `shutdown` erst Varnish, dann Cloudflare; Zone und Token kommen aus `SF_CF_ZONE_ID`/`SF_CF_API_TOKEN` in der `wp-config.php`. Details in der README, Abschnitt Cache.
- **`tests/mcp-policy-test.php`** testet nur durch den Filter (Anfrage rein, durchgelassen oder 403 plus Logzeile raus) mit nachgebauter Registry. Konstanten lassen sich nur einmal setzen, deshalb startet der Hauptlauf weitere Konfigurationen als eigene Prozesse (`SF_TEST_MODE`).
- **`tests/access-jwt-test.php`** lädt das Plugin ohne WordPress mit nachgebauten WP-Funktionen und erzeugt ein eigenes RSA-Schlüsselpaar. Braucht das Plugin eine neue WP-Funktion in diesem Pfad, muss sie dort nachgebaut werden.
- **`deploy-core.sh`** läuft als root auf dem Server, findet Installationen über `SITE_GLOB` (Standard `/home/*/htdocs/*/wp-config.php`), lädt die Datei per vollständigem 40-stelligen Commit-Hash von GitHub, zeigt Versionssprünge (Diff nur bei gleicher/unbekannter Version oder `SHOW_DIFF=1`) und schreibt mit `--apply` per `runuser` als Besitzer der Installation. Sicherheitsrelevant: Symlink-Prüfungen, root-eigene Installationen werden übersprungen (Exit 2), alle Ausgaben aus fremden Dateien laufen durch `clean()`/`say()`. Neue Ausgaben mit Pfaden oder Dateiinhalt daher immer über `say`/`clean`. `tests/deploy-core-test.sh` ersetzt `curl` durch Dateien aus dem Checkout.

## Konventionen

- PHP ≥ 7.4 und WordPress ≥ 5.5 müssen unterstützt bleiben (`testVersion 7.4-` in PHPCS).
- PHPCS-Ausnahmen in `.phpcs.xml.dist` nur mit Begründung, `tests/` ist ausgenommen.
- CI-Actions sind per Commit-SHA gepinnt, nicht per Tag.
- `sf_core_images.php` wurde bewusst entfernt (AVIF/WebP liefern nginx und Cloudflare); nicht wieder einführen.
- Ausgerollt wird nur ein Commit mit grüner CI.
- Agent-Konten: Redakteur plus `manage_options` und `edit_theme_options`, nie Administrator (ADR 0002, `tools/mcp-agent-setup.sh`).
- Entscheidungen stehen in `docs/adr/`. Keine Verwaltungsoberfläche in WordPress und keine zusätzlichen Rechte-Konstanten, wo eine WordPress-Rolle reicht (ADR 0001).

## Agent skills

### Issue tracker

Issues leben in Linear (Ticketschlüssel `SOL-xxx`), nicht in GitHub Issues. See `docs/agents/issue-tracker.md`.

### Triage labels

Standard-Vokabular (`needs-triage`, `needs-info`, `ready-for-agent`, `ready-for-human`, `wontfix`). See `docs/agents/triage-labels.md`.

### Domain docs

Single-context. See `docs/agents/domain.md`.
