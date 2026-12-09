# Issue tracker: Linear

Issues für dieses Repo leben in Linear (Ticketschlüssel `SOL-xxx`), nicht in GitHub Issues. Zugriff über das Linear-MCP, nicht über `gh issue`.

## Konventionen

- Lesen: `list_issues` (Suche über `query`), `get_issue`, `list_comments` für die Diskussion.
- Anlegen und ändern: `save_issue` (ohne `id` neu, mit `id` ändern), Kommentare mit `save_comment`. `team` ist beim Anlegen Pflicht.
- Vor dem Anlegen mit `list_issues` nach Duplikaten suchen.
- Labels und Status gehören dem Linear-Team und unterscheiden sich je Team: vor dem Setzen `list_issue_labels` bzw. `list_issue_statuses` aufrufen. Zum Ergänzen einzelner Labels `addLabels`/`removeLabels` statt `labels` verwenden, sonst wird die ganze Labelmenge ersetzt.
- Commits, Changelog und README verweisen auf das Ticket (z. B. `SOL-141`).
- PRs gehören nicht in die Triage-Queue.

## Wenn ein Skill sagt „Issue veröffentlichen“

Ein Linear-Issue per `save_issue` anlegen.

## Wenn ein Skill sagt „Ticket abrufen“

`get_issue` mit dem Schlüssel (z. B. `SOL-141`) und `list_comments` aufrufen.
