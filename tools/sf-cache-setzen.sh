#!/usr/bin/env bash
# sf-cache-setzen.sh: Cache-Konfiguration (SOL-196) in die wp-config.php einer Seite eintragen.
#
# Als root auf dem Server, eine Domain pro Lauf:
#   bash sf-cache-setzen.sh standpunkt-bamberg.de            # Zone-ID + Token eintragen, prüfen
#   bash sf-cache-setzen.sh --log-aus standpunkt-bamberg.de  # SF_CACHE_LOG nach dem Test entfernen
#   bash sf-cache-setzen.sh --alle                           # alle Seiten ohne Rückfragen, ein Token für alle
#   bash sf-cache-setzen.sh --liste                          # bekannte Domains zeigen
#
# Das Token wird verdeckt abgefragt (nicht in Shell-Verlauf, nicht in der Prozessliste, nicht im Repo).
# Geschrieben wird als Besitzer der Installation, ohne Rückfragen. Keine Sicherung (läuft extern);
# nur bei Syntaxfehler nach dem Schreiben wird die alte wp-config.php zurückgespielt.
set -euo pipefail
umask 077

SITE_BASE="${SITE_BASE:-/home/*/htdocs}"   # nur für Tests anders setzen
TTY="${TTY_DEV:-/dev/tty}"           # nur für Tests anders setzen
exec 3< "$TTY"

# Domain -> Zone-ID (Zone-IDs sind keine Geheimnisse). main.gvmnet.de ist bewusst nicht dabei.
zone_fuer() {
  case "$1" in
    solid-frames.de)            echo 2f2b75c8c039b496bff34c23bed903dd ;;
    standpunkt-bamberg.de)      echo f1274155b679c8f819b236f793b72c40 ;;
    7hills-consulting.de)       echo 087b3f835b8295ad352a9d8caaf35d5d ;;
    7hills-search.de)           echo c981c201177f914723ac196fc8884e27 ;;
    bea-macht-fit.de)           echo 6f1e6ec09660a55c2c408dcc598a8b1a ;;
    krettek-wohnen.de)          echo 1d6edc4d718b8fc703a9ff6f73a24fd8 ;;
    schoenhammer-fotografie.de) echo 33e884c3a038728ecb1c7c34acc67bd7 ;;
    blueprint.gvmnet.de)        echo f9bd5c449d8ec41ba5c7e348ed2019ce ;;
    msidc.de)                   echo 63f5b29c4a1bd9988a357853b423a9f5 ;;
    *) return 1 ;;
  esac
}
DOMAINS="standpunkt-bamberg.de 7hills-consulting.de 7hills-search.de bea-macht-fit.de krettek-wohnen.de schoenhammer-fotografie.de blueprint.gvmnet.de msidc.de solid-frames.de"

fehler() { printf 'FEHLER: %s\n' "$*" >&2; exit 1; }
info()   { printf '%s\n' "$*"; }
# Token prüfen: Format und aktiv bei Cloudflare. Gibt bei Fehler eine Meldung aus und liefert 1.
token_pruefen() {
  local antwort
  [[ "$1" =~ ^[A-Za-z0-9_-]{20,128}$ ]] || { info "Das sieht nicht wie ein Cloudflare-Token aus (nur Buchstaben, Ziffern, _ und -, 20 bis 128 Zeichen)."; return 1; }
  antwort="$(printf 'header = "Authorization: Bearer %s"\n' "$1" \
    | curl -sS --max-time 20 -K - https://api.cloudflare.com/client/v4/user/tokens/verify || true)"
  [[ "$antwort" == *'"status":"active"'* ]] || { info "Cloudflare meldet das Token nicht als aktiv."; return 1; }
}

MODUS=setzen
case "${1:-}" in
  --liste)   printf '%s\n' $DOMAINS; exit 0 ;;
  --log-aus) MODUS=log-aus; shift ;;
  --alle)
    # Alle Seiten nacheinander ohne Rückfragen. solid-frames.de (Pilot) bleibt aus.
    # Ein Token für alle Seiten (einmal abfragen); leere Eingabe = jede Seite fragt selbst.
    read -r -s -p "Token für alle Seiten (nur Zone > Cache Purge), Eingabe bleibt unsichtbar, leer = je Seite eigenes: " T <&3
    echo
    if [[ -n "$T" ]]; then
      info "Prüfe Token bei Cloudflare ..."
      token_pruefen "$T" || fehler "Token abgelehnt, nichts geändert."
      info "         Token ist aktiv."
      export SF_TOKEN_VORGABE="$T"
    fi
    unset T
    for d in $DOMAINS; do
      [[ "$d" == solid-frames.de ]] && continue
      echo; echo "################ $d"
      bash "$0" "$d" || info "-> $d nicht fertig (siehe oben)"
    done
    exit 0 ;;
  -h|--help|"") sed -n '2,12p' "$0"; exit 0 ;;
esac
DOMAIN="${1:-}"
[[ -n "$DOMAIN" ]] || fehler "Domain fehlt (bash $0 --liste)."
[[ $EUID -eq 0 ]] || fehler "Bitte als root ausführen."

ZONE="$(zone_fuer "$DOMAIN")" || fehler "Unbekannte Domain '$DOMAIN' (bash $0 --liste). main.gvmnet.de bekommt bewusst keine Konfiguration."

# --- Installation finden und prüfen --------------------------------------
SITE=""
for d in $SITE_BASE/"$DOMAIN"; do
  [[ -d "$d" ]] && { SITE="$d"; break; }
done
[[ -n "$SITE" ]] || fehler "Keine Installation für $DOMAIN unter $SITE_BASE gefunden."
CFG="$SITE/wp-config.php"
[[ -f "$CFG" ]] || fehler "$CFG fehlt."
[[ ! -L "$SITE" && ! -L "$CFG" ]] || fehler "Symlink im Pfad, breche ab."
OWNER="$(stat -c %U "$CFG")"
[[ "$OWNER" != root ]] || fehler "wp-config.php gehört root, breche ab."
[[ "$(stat -c %U "$SITE")" == "$OWNER" ]] || fehler "Besitzer von Verzeichnis und wp-config.php weichen ab, breche ab."
info "Seite:   $DOMAIN"
info "Pfad:    $SITE (Besitzer: $OWNER)"
info "Zone-ID: $ZONE"

ARB="$(mktemp -d)"
trap 'rm -rf "$ARB"' EXIT
als_besitzer() { runuser -u "$OWNER" -- "$@"; }

als_besitzer cat "$CFG" > "$ARB/alt.php" || fehler "wp-config.php nicht lesbar."

MARK_A='// >>> sf-cache (SOL-196) >>>'
MARK_E='// <<< sf-cache <<<'
HAT_BLOCK=0; grep -qxF "$MARK_A" "$ARB/alt.php" && HAT_BLOCK=1

# Von Hand gesetzte Konstanten außerhalb des Blocks: nicht doppelt definieren.
if awk -v a="$MARK_A" -v e="$MARK_E" '
    $0==a {s=1; next}  $0==e {s=0; next}
    !s && /define[[:space:]]*\([[:space:]]*.SF_(CF_ZONE_ID|CF_API_TOKEN|CACHE_LOG)./ {f=1}
    END {exit f?0:1}' "$ARB/alt.php"; then
  fehler "SF_CF_*/SF_CACHE_LOG stehen schon von Hand in der wp-config.php (außerhalb des Skript-Blocks). Bitte dort entfernen oder so lassen."
fi

# --- neue wp-config.php bauen --------------------------------------------
if [[ "$MODUS" == log-aus ]]; then
  [[ $HAT_BLOCK -eq 1 ]] || fehler "Kein Skript-Block in der wp-config.php, nichts zu entfernen."
  awk -v a="$MARK_A" -v e="$MARK_E" '
    $0==a {s=1} s && /SF_CACHE_LOG/ {next} $0==e {s=0} {print}' "$ARB/alt.php" > "$ARB/neu.php"
  info "Aktion:  SF_CACHE_LOG entfernen"
else
  if [[ $HAT_BLOCK -eq 1 ]]; then
    info "Hinweis: Es gibt schon einen Block, er wird ersetzt."
  fi
  if [[ -n "${SF_TOKEN_VORGABE:-}" ]]; then
    TOKEN="$SF_TOKEN_VORGABE"   # aus --alle, dort schon geprüft
  else
    read -r -s -p "Token für $DOMAIN (nur Zone > Cache Purge), Eingabe bleibt unsichtbar, leer = überspringen: " TOKEN <&3
    echo
    if [[ -z "$TOKEN" ]]; then info "Kein Token eingegeben, $DOMAIN übersprungen."; exit 0; fi
    info "Prüfe Token bei Cloudflare ..."
    token_pruefen "$TOKEN" || fehler "Token abgelehnt, nichts geändert."
  fi

  {
    printf '%s\n' "$MARK_A"
    printf "define( 'SF_CF_ZONE_ID', '%s' );\n" "$ZONE"
    printf "define( 'SF_CF_API_TOKEN', '%s' );\n" "$TOKEN"
    printf "define( 'SF_CACHE_LOG', true ); // nur zum Testen, danach: bash %s --log-aus %s\n" "$(basename "$0")" "$DOMAIN"
    printf '%s\n' "$MARK_E"
  } > "$ARB/block.php"
  unset TOKEN

  awk -v a="$MARK_A" -v e="$MARK_E" -v bf="$ARB/block.php" '
    $0==a {s=1}
    s {if ($0==e) s=0; next}
    !done && /stop editing/ {while ((getline l < bf) > 0) print l; done=1}
    {print}
    END {exit done?0:3}' "$ARB/alt.php" > "$ARB/neu.php" \
    || fehler "Die Zeile \"That's all, stop editing!\" fehlt in der wp-config.php, nichts geändert."
  info "Aktion:  Zone-ID, Token und SF_CACHE_LOG über \"stop editing\" eintragen"
fi

php -l "$ARB/neu.php" > /dev/null || fehler "Die neue wp-config.php hat Syntaxfehler, nichts geändert."

# --- Schreiben als Besitzer (keine Sicherung: läuft extern; bei Syntaxfehler Rückspielen) ---
als_besitzer tee "$CFG" < "$ARB/neu.php" > /dev/null
if ! als_besitzer php -l "$CFG" > /dev/null 2>&1; then
  als_besitzer tee "$CFG" < "$ARB/alt.php" > /dev/null
  fehler "Syntaxprüfung nach dem Schreiben fehlgeschlagen, alte wp-config.php zurückgespielt."
fi
info "wp-config.php geschrieben, Syntax ok."

if [[ "$MODUS" == log-aus ]]; then
  info "Fertig. SF_CACHE_LOG ist entfernt."
  exit 0
fi

# --- Prüfen ----------------------------------------------------------------
echo
info "== wp sf-cache status"
als_besitzer wp --path="$SITE" sf-cache status || info "(status fehlgeschlagen, siehe oben)"
echo
info "== wp sf-cache purge --force"
als_besitzer wp --path="$SITE" sf-cache purge --force || info "(purge fehlgeschlagen, siehe oben)"
echo
info "== Header (erwartet cache-tag: sf-html)"
curl -skI --max-time 20 --resolve "$DOMAIN:443:127.0.0.1" "https://$DOMAIN/" | grep -iE 'cache-tag|x-cache' || info "(keine cache-tag/x-cache-Zeile)"

cat <<EOF

Weiter von Hand:
  1. Eine Seite im Editor und eine in Bricks ändern.
  2. grep sf-cache /home/$OWNER/logs/php/error.log | tail -5     (URLs genannt, kein FEHLER)
  3. Hier "$DOMAIN passt" melden, dann schaltet Claude die Regel ein.
  4. Nach dem Test: bash $(basename "$0") --log-aus $DOMAIN
EOF
