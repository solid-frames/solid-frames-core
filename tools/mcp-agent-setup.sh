#!/usr/bin/env bash
# Richtet den MCP-Zugang einer CloudPanel-WordPress-Seite fuer das Cloudflare-Portal ein (SOL-141/191).
#
# Aufruf (als root):
#   ./mcp-agent-setup.sh <domain>                         Stand anzeigen, aendert nichts
#   ./mcp-agent-setup.sh <domain> --apply                 einrichten (Konstanten, Adapter, Benutzer;
#                                                         SF_AGENT_USERS sperrt den Login der Agenten)
#   ./mcp-agent-setup.sh <domain> --apply --passwords     zusaetzlich je ein neues Anwendungspasswort
#                                                         erzeugen und den fertigen Basic-Wert ausgeben
#   ./mcp-agent-setup.sh <domain> --apply --restrict      zusaetzlich SF_APP_PASSWORD_USERS setzen
#                                                         (erst nach Rollout von Core 1.2.0 und wenn keine
#                                                         alten Container mehr sf.admin nutzen!)
#
# Benutzer und E-Mail-Adressen (pro Seite eindeutig) per Umgebung aenderbar:
#   AGENTS="sf.agent michael.agent"
#   EMAIL_sf_agent="sf.agent@solid-frames.de"  EMAIL_michael_agent="michael.agent@solid-frames.de"
# Passwoerter nur fuer einen Benutzer erzeugen (AGENTS bleibt unveraendert, sonst wuerde
# SF_AGENT_USERS in der wp-config verkleinert):
#   PASSWORDS_FOR="michael.agent" ./mcp-agent-setup.sh <domain> --apply --passwords
#
# Access-Token-Pruefung (Core 1.4.0): AUD-Tag der Access-Anwendung "MCP-Zugang <domain> (nur Portal)"
#   ACCESS_AUD="<aud>" ./mcp-agent-setup.sh <domain> --apply
#   setzt SF_ACCESS_TEAM_DOMAIN (Standard solid-frames.cloudflareaccess.com) und SF_ACCESS_AUD.
#
# Bricks-Rechte der Agenten (Capabilities am Benutzer, wie Bricks sie im Profil speichert):
#   Builder access = Edit content, Upload SVG = Disabled, Execute code = Disabled.
#   Stufe aenderbar: BRICKS_LEVEL=bricks_full_access|bricks_edit_content|bricks_no_access
#   Rueckgaengig: wp user remove-cap <user> <cap>.
#
# Rolle und Zusatzrechte der Agenten (SOL-227, docs/adr/0002-rechte-der-agent-konten.md):
#   Redakteur plus manage_options (Bricks-Einstellungen, Polylang-Laeufe) und edit_theme_options
#   (Menues). Kein Administrator: keine Plugins, Themes, Benutzer, Updates.
#   Zusatzrechte aenderbar: EXTRA_CAPS="manage_options edit_theme_options" (leer = keine).
#   Ist ein Agent noch Administrator, wird er auf Redakteur gesetzt.
set -euo pipefail

DOMAIN="${1:-}"; shift || true
APPLY=0; PASSWORDS=0; RESTRICT=0
for arg in "$@"; do
  case "$arg" in
    --apply) APPLY=1 ;;
    --passwords) PASSWORDS=1 ;;
    --restrict) RESTRICT=1 ;;
    *) echo "Unbekannte Option: $arg"; exit 1 ;;
  esac
done
[ -n "$DOMAIN" ] || { echo "Aufruf: $0 <domain> [--apply] [--passwords] [--restrict]"; exit 1; }
if [ "$PASSWORDS" = 1 ] || [ "$RESTRICT" = 1 ]; then
  [ "$APPLY" = 1 ] || { echo "--passwords und --restrict nur zusammen mit --apply"; exit 1; }
fi

AGENTS="${AGENTS:-sf.agent michael.agent}"
PASSWORDS_FOR="${PASSWORDS_FOR:-$AGENTS}"
for u in $PASSWORDS_FOR; do
  case " $AGENTS " in *" $u "*) ;; *) echo "Fehler: PASSWORDS_FOR enthaelt $u, das nicht in AGENTS steht"; exit 1 ;; esac
done
BRICKS_LEVEL="${BRICKS_LEVEL:-bricks_edit_content}"
EXTRA_CAPS="${EXTRA_CAPS-manage_options edit_theme_options}"
for c in $EXTRA_CAPS; do
  case "$c" in
    manage_options|edit_theme_options) ;;
    *) echo "Fehler: EXTRA_CAPS erlaubt nur manage_options und edit_theme_options"; exit 1 ;;
  esac
done
case "$BRICKS_LEVEL" in
  bricks_full_access|bricks_edit_content|bricks_no_access) ;;
  *) echo "Fehler: BRICKS_LEVEL muss bricks_full_access, bricks_edit_content oder bricks_no_access sein"; exit 1 ;;
esac
EMAIL_sf_agent="${EMAIL_sf_agent:-sf.agent@solid-frames.de}"
EMAIL_michael_agent="${EMAIL_michael_agent:-michael.agent@solid-frames.de}"

# WordPress-Verzeichnis und Site-Benutzer finden (CloudPanel: /home/<user>/htdocs/<domain>)
if [ -z "${SITE_DIR:-}" ]; then
  shopt -s nullglob
  matches=( /home/*/htdocs/"$DOMAIN"/wp-config.php )
  [ "${#matches[@]}" -eq 1 ] || { echo "Fehler: wp-config.php fuer $DOMAIN nicht eindeutig gefunden (${#matches[@]} Treffer)"; exit 1; }
  SITE_DIR="$(dirname "${matches[0]}")"
fi
SITE_USER="$(stat -c %U "$SITE_DIR/wp-config.php")"
WP_BIN="${WP_BIN:-wp}"

# --url mit https: sonst glaubt WordPress in der CLI, es laeuft ohne HTTPS, und meldet
# Anwendungspasswoerter faelschlich als nicht verfuegbar.
wpc() {
  if [ "$(id -un)" = "$SITE_USER" ]; then
    $WP_BIN --path="$SITE_DIR" --url="https://$DOMAIN" "$@"
  else
    sudo -u "$SITE_USER" -H $WP_BIN --path="$SITE_DIR" --url="https://$DOMAIN" "$@"
  fi
}

const_value() { wpc config get "$1" --type=constant 2>/dev/null || echo "(nicht gesetzt)"; }

mcp_route() {
  wpc eval 'echo isset( rest_get_server()->get_routes()["/mcp/mcp-adapter-default-server"] ) ? "vorhanden" : "fehlt";' 2>/dev/null || echo "unbekannt"
}

# Bricks-Capabilities, die direkt am Benutzer stehen (ohne Rollen)
bricks_caps() {
  wpc eval "\$c = get_user_meta( get_user_by( 'login', '$1' )->ID, \$GLOBALS['wpdb']->prefix . 'capabilities', true ); \$o = []; foreach ( (array) \$c as \$k => \$v ) { if ( \$v && 0 === strpos( \$k, 'bricks_' ) ) { \$o[] = \$k; } } echo \$o ? implode( ' ', \$o ) : 'keine';" 2>/dev/null || echo "unbekannt"
}

status() {
  echo "== $DOMAIN ($SITE_DIR, Benutzer $SITE_USER)"
  echo "   WordPress:               $(wpc core version)"
  echo "   Core-Plugin:             $(grep -m1 'Version:' "$SITE_DIR/wp-content/mu-plugins/sf_core_security.php" 2>/dev/null | sed 's/.*Version: *//' || echo fehlt)"
  echo "   MCP Adapter:             $(wpc plugin get mcp-adapter --field=status 2>/dev/null || echo 'nicht installiert') $(wpc plugin get mcp-adapter --field=version 2>/dev/null || true)"
  echo "   MCP-Route:               $(mcp_route)"
  echo "   SF_ALLOW_APP_PASSWORDS:  $(const_value SF_ALLOW_APP_PASSWORDS)"
  echo "   SF_APP_PASSWORD_USERS:   $(const_value SF_APP_PASSWORD_USERS)"
  echo "   SF_AGENT_USERS:          $(const_value SF_AGENT_USERS)"
  echo "   SF_ACCESS_TEAM_DOMAIN:   $(const_value SF_ACCESS_TEAM_DOMAIN)"
  echo "   SF_ACCESS_AUD:           $(const_value SF_ACCESS_AUD)"
  for u in $AGENTS; do
    if wpc user get "$u" --field=ID >/dev/null 2>&1; then
      roles="$(wpc user get "$u" --field=roles)"
      uf="$(wpc eval "echo user_can( get_user_by( 'login', '$u' ), 'unfiltered_html' ) ? 'ja' : 'nein';")"
      ap="$(wpc eval "echo wp_is_application_passwords_available_for_user( get_user_by( 'login', '$u' ) ) ? 'ja' : 'nein';")"
      echo "   Benutzer $u: vorhanden, Rolle $roles, unfiltered_html: $uf, Anwendungspasswoerter: $ap"
      echo "      Bricks-Rechte:        $(bricks_caps "$u")"
      echo "      Zusatzrechte:         $(wpc eval "\$u = get_user_by( 'login', '$u' ); \$o = []; foreach ( [ 'manage_options', 'edit_theme_options' ] as \$c ) { if ( ! empty( \$u->caps[ \$c ] ) ) { \$o[] = \$c; } } echo \$o ? implode( ' ', \$o ) : 'keine';" 2>/dev/null || echo unbekannt)"
    else
      echo "   Benutzer $u: fehlt"
    fi
  done
}

status
[ "$APPLY" = 1 ] || { echo; echo "Nur Anzeige. Mit --apply einrichten."; exit 0; }

echo; echo "== Einrichten"

# 1. wp-config.php sichern, Konstante setzen, Syntax pruefen
# Sicherung ausserhalb des Webverzeichnisses (enthaelt Datenbankzugang und Schluessel), nur fuer root lesbar
BACKUP_DIR="${BACKUP_DIR:-/root/wp-config-backups/$DOMAIN}"
mkdir -p "$BACKUP_DIR"; chmod 700 "$(dirname "$BACKUP_DIR")" "$BACKUP_DIR"
backup="$BACKUP_DIR/wp-config.php.bak-$(date +%Y%m%d-%H%M%S)"
cp -p "$SITE_DIR/wp-config.php" "$backup"; chmod 600 "$backup"
echo "   Sicherung: $backup"
wpc config set SF_ALLOW_APP_PASSWORDS true --raw --type=constant
# Agent-Benutzer nur per Application Password (wirkt ab Core 1.3.0, vorher harmlos)
wpc config set SF_AGENT_USERS "$(echo "$AGENTS" | tr ' ' ',')" --type=constant
if [ -n "${ACCESS_AUD:-}" ]; then
  [[ "$ACCESS_AUD" =~ ^[0-9a-f]{64}$ ]] || { echo "Fehler: ACCESS_AUD ist kein AUD-Tag (64 Hex-Zeichen)"; exit 1; }
  wpc config set SF_ACCESS_TEAM_DOMAIN "${ACCESS_TEAM_DOMAIN:-solid-frames.cloudflareaccess.com}" --type=constant
  wpc config set SF_ACCESS_AUD "$ACCESS_AUD" --type=constant
fi
if [ "$RESTRICT" = 1 ]; then
  wpc config set SF_APP_PASSWORD_USERS "$(echo "$AGENTS" | tr ' ' ',')" --type=constant
fi
php -l "$SITE_DIR/wp-config.php" >/dev/null || { echo "Fehler: wp-config.php kaputt, stelle Sicherung wieder her"; cp -p "$backup" "$SITE_DIR/wp-config.php"; exit 1; }

# 2. MCP Adapter installieren/aktivieren
if ! wpc plugin is-installed mcp-adapter; then
  wpc plugin install mcp-adapter || echo "   Warnung: Installation fehlgeschlagen, in Bricks > AI > Set up MCP server nachholen"
fi
wpc plugin is-active mcp-adapter || wpc plugin activate mcp-adapter || true

# 3. Agent-Benutzer anlegen (Redakteur) und unfiltered_html fuer sie sperren
for u in $AGENTS; do
  var="EMAIL_${u//./_}"; email="${!var:-}"
  [ -n "$email" ] || { echo "Fehler: keine E-Mail fuer $u ($var)"; exit 1; }
  if ! wpc user get "$u" --field=ID >/dev/null 2>&1; then
    wpc user create "$u" "$email" --role=editor --display_name="$u" --porcelain >/dev/null
    echo "   Benutzer $u angelegt (Redakteur, zufaelliges Login-Passwort, wird nicht gebraucht)"
  fi
  if wpc user get "$u" --field=roles | grep -qw administrator; then
    wpc user set-role "$u" editor >/dev/null
    echo "   Benutzer $u: Administrator -> Redakteur"
  fi
  wpc eval "get_user_by( 'login', '$u' )->add_cap( 'unfiltered_html', false );"
  for c in $EXTRA_CAPS; do
    wpc eval "get_user_by( 'login', '$u' )->add_cap( '$c' );"
  done
  [ -z "$EXTRA_CAPS" ] || echo "   Zusatzrechte $u: $EXTRA_CAPS"
done

# 3b. Bricks-Rechte der Agenten: genau eine Builder-Stufe, SVG-Upload und Code-Ausfuehrung ausdruecklich aus.
#     Ausdruecklich "aus" (…_off) statt leer, damit eine Rollen-Einstellung sie nicht freischaltet.
for u in $AGENTS; do
  wpc eval "\$user = get_user_by( 'login', '$u' );
    \$custom = array_keys( (array) get_option( 'bricks_capabilities_permissions', [] ) );
    foreach ( array_merge( [ 'bricks_full_access', 'bricks_edit_content', 'bricks_no_access' ], \$custom ) as \$cap ) { \$user->remove_cap( \$cap ); }
    \$user->add_cap( '$BRICKS_LEVEL' );
    \$user->remove_cap( 'bricks_upload_svg' );  \$user->add_cap( 'bricks_upload_svg_off' );
    \$user->remove_cap( 'bricks_execute_code' ); \$user->add_cap( 'bricks_execute_code_off' );"
  echo "   Bricks-Rechte $u: $BRICKS_LEVEL, SVG aus, Code aus"
done

# 4. Optional: Anwendungspasswoerter erzeugen und Basic-Wert ausgeben
if [ "$PASSWORDS" = 1 ]; then
  echo
  echo "== Anwendungspasswoerter (werden nur jetzt angezeigt, direkt ins Portal kopieren)"
  for u in $PASSWORDS_FOR; do
    pw="$(wpc user application-password create "$u" "MCP-Portal $(date +%F)" --porcelain)"
    echo "   $u  Authorization: Basic $(printf '%s:%s' "$u" "$pw" | base64 -w0)"
    unset pw
  done
  echo "   Danach: Terminal schliessen bzw. Verlauf leeren (clear && printf '\\e[3J')."
fi

echo; status
echo; echo "Noch von Hand: Bricks > AI > Abilities pruefen."
