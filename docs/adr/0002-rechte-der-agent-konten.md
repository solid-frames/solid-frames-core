# 0002: Agent-Konten sind Redakteure mit zwei Zusatzrechten, keine Administratoren

Status: angenommen (2026-12-19)

## Kontext

Die Agent-Konten hinter dem MCP-Portal waren unterschiedlich eingerichtet: das Agentur-Konto als Administrator, das zweite Konto als Redakteur. Ein Kunde soll mit seinem Agenten die Seite selbstständig pflegen können, inklusive globaler Bricks-Einstellungen, Menüs und Übersetzungen. Administrator ist dafür zu viel (Plugins, Themes, Benutzer, Updates).

Ein Vergleich der Abilities auf einer Seite mit Bricks, ACF und Polylang (2026-12-19) ergab: Einem Redakteur fehlen 43 Abilities. Die Ursache ist fast immer ein WordPress-Recht, keine Bricks-Stufe:

| Recht | Wofür |
|---|---|
| `manage_options` | Bricks: globale Einstellungen, Variablen, CSS neu erzeugen, Aufräumen, Woo-Setup. Polylang-Übersetzung: seitenweite Läufe. ACF: Strukturen. |
| `edit_theme_options` | Bricks: Menüs |
| `bricks_upload_svg` | SVG-Upload, bewusst gesperrt |

Die Bricks-Stufe „Voller Zugriff“ (`bricks_full_access`) am Benutzer schaltet diese Abilities nicht frei, sie prüfen das WordPress-Recht direkt.

## Entscheidung

1. Agent-Konten haben die Rolle **Redakteur** (`editor`), nie Administrator.
2. Dazu kommen am Benutzer **`manage_options`** und **`edit_theme_options`**.
3. Bricks-Stufe `bricks_edit_content`; **`bricks_upload_svg_off`**, **`bricks_execute_code_off`** und **`unfiltered_html: false`** bleiben gesetzt.
4. `tools/mcp-agent-setup.sh` richtet genau das ein und stuft einen Agenten, der noch Administrator ist, auf Redakteur herunter.
5. Soll ein Agent einzelne Abilities trotz `manage_options` nicht nutzen (z. B. `acf/register-*`), sperrt sie die MCP-Richtlinie (`SF_MCP_DENY` oder `SF_MCP_POLICY`, ADR 0001).

## Folgen

- Agenten können weder Plugins installieren oder aktivieren noch Themes wechseln, Benutzer anlegen, Rollen vergeben oder WordPress aktualisieren.
- `manage_options` öffnet alles, was Plugins an dieses Recht hängen. Das ist vertretbar, weil die Agenten nicht ins Backend kommen (Login gesperrt per `SF_AGENT_USERS`, Application Passwords nur für `/mcp`) und deshalb nur registrierte Abilities nutzen können. Die Rechte sind die zweite Sicherung.
- `core/get-environment-info` bleibt Agenten verschlossen (verlangt mehr als `manage_options`), wird aber nicht gebraucht.
- Kommt ein neues Plugin mit eigenen Abilities dazu, prüft man mit dem Vergleich aus der README, welche Rechte es verlangt.
