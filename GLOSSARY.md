# Solid Frames Core

Globale Sicherheitsstandards für WordPress-Seiten von Solid Frames, ausgeliefert als MU-Plugin. Der Schwerpunkt liegt auf dem MCP-Zugang, über den KI-Agenten Aktionen auf einer Seite ausführen.

## Language

**Ability**:
Eine in WordPress registrierte, benannte Aktion, z. B. `bricks/create-post`. Der Name besteht aus Namensraum und Aktion, getrennt durch `/`.
_Avoid_: Funktion, Befehl

**Werkzeug**:
Der Name, unter dem das MCP-Portal eine **Ability** anbietet, z. B. `bricks-create-post`. Manche **Abilities** erreicht man nur indirekt über das Werkzeug `execute-ability`.
_Avoid_: Tool (im Text), Ability-Name

**MCP-Benutzer**:
Jeder authentifizierte Benutzer, der eine Anfrage an den MCP-Zugang einer Seite stellt, auch ein Mensch mit Login-Cookie.
_Avoid_: Agent (wenn jeder Benutzer gemeint ist)

**Agent-Benutzer**:
Ein Konto, das nur für den KI-Zugang da ist und sich ausschließlich per Application Password anmelden kann. Jeder **Agent-Benutzer** ist ein **MCP-Benutzer**, aber nicht umgekehrt.
_Avoid_: Bot, KI-Konto

**Richtlinie**:
Die Festlegung, welche **Abilities** welcher **MCP-Benutzer** aufrufen darf, aus je einer **Erlaubnisliste** und einer **Sperrliste** pro Benutzer. Ein **MCP-Benutzer**, der nicht in der **Richtlinie** steht, darf nichts aufrufen.
_Avoid_: Policy, Rechteverwaltung

**Erlaubnisliste**:
Die Muster von **Abilities**, die ein **MCP-Benutzer** laut **Richtlinie** aufrufen darf.
_Avoid_: Whitelist

**Sperrliste**:
Die Muster von **Abilities**, die ein **MCP-Benutzer** trotz **Erlaubnisliste** nicht aufrufen darf. Sie gewinnt immer.
_Avoid_: Blacklist

**Eintrag**:
Ein einzelner Beitrag eines freigegebenen **Eintragstyps**, z. B. eine Fallstudie. Wird über die Abilities `sf/*-entry` gelesen und bearbeitet.
_Avoid_: Post, Datensatz

**Eintragstyp**:
Ein WordPress-Inhaltstyp (Post Type), der in `SF_ENTRY_TYPES` freigegeben ist. Nur **Einträge** dieser Typen erreichen die Einträge-Abilities.
_Avoid_: CPT (im Text), Beitragstyp
