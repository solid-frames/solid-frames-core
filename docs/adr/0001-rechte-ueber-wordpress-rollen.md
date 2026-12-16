# 0001: Rechte über WordPress-Rollen, Konfiguration nur in der wp-config.php

Status: angenommen (2026-12-16)

## Kontext

Über den MCP-Zugang sollen KI-Agenten Einträge eigener Inhaltstypen lesen, anlegen, ändern, veröffentlichen und löschen (Core 1.6.0, `sf_core_entries.php`). Verschiedene MCP-Benutzer sollen dabei Verschiedenes dürfen, z. B. der Agent der Agentur mehr als der Agent eines Kunden.

Im Entwurf waren dafür zusätzliche Stellschrauben geplant: eine Konstante pro Site, welche Aktionen erlaubt sind (`SF_ENTRY_ACTIONS`), ein eigenes SEO-Modul mit eigener Konstante für „riskante“ Felder und eine Verwaltungsoberfläche in WordPress für alle Abilities. Bei der Durchsicht am 2026-12-15 stellte sich das als doppelt heraus: Jede Ability prüft ohnehin WordPress-Rechte, und WordPress-Rollen bilden Lesen, Anlegen, Veröffentlichen und Löschen schon ab.

## Entscheidung

1. **Wer was darf, entscheidet die WordPress-Rolle.** Die Einträge-Abilities prüfen nur die üblichen Rechte (`edit_post`, `create_posts`, `publish_posts`, `delete_post`). Es gibt keine eigene Rechte-Konstante.
2. **Einzige Konstante des Moduls ist `SF_ENTRY_TYPES`**, welche Inhaltstypen überhaupt freigegeben sind. Ohne sie registriert das Modul nichts.
3. **Die MCP-Richtlinie (`SF_MCP_POLICY`, Core 1.5.0) bleibt die Ergänzung für das, was Rollen nicht können:** einzelne Abilities hart sperren (z. B. `bricks/execute-php`) und Abilities trennen, die dasselbe Recht prüfen (z. B. ein Inhaltstyp mit `capability_type => 'post'` und normale Beiträge). Sie wird nur dort gesetzt, wo eine Rolle nicht reicht.
4. **SEO-Felder von The SEO Framework sind Teil von `sf/update-entry`**, kein eigenes Modul. Robots-Einstellungen und Weiterleitung bleiben im Backend, weil ihr Speicherformat nicht dokumentiert ist und sie eine Seite aus der Suche nehmen oder umleiten können.
5. **Keine Verwaltungsoberfläche in WordPress.** Konfiguriert wird nur in der `wp-config.php`. Für die Richtlinie gibt es den lokalen Generator `tools/mcp-policy-generator.html`, der nichts sendet und nichts schreibt.
6. **Löschen nur in den Papierkorb.** Endgültig löschen bleibt einem Menschen im Backend vorbehalten.

## Folgen

- Eine neue Fähigkeit für einen Benutzer heißt: Rolle anpassen (`wp role`, `wp cap`), nicht Code oder Konstanten.
- Eine Oberfläche auf der Site wäre ein zusätzlicher Angriffspunkt, über den jemand die Rechte der Agenten ändern könnte. Ohne sie lassen sich Rechte nur mit Zugriff auf den Server oder als Administrator ändern.
- Wer eine Rolle zu großzügig anlegt, gibt dem Agenten diese Rechte auch über die Abilities anderer Plugins. Die README zeigt deshalb, wie man mit eigenem `capability_type` oder mit der Richtlinie eingrenzt.
- Pflegeaufwand bleibt klein: ein Modul, eine Konstante, Tests ohne WordPress.
