#!/usr/bin/env bash
# Rollt die MU-Plugins sf_core_security.php, sf_core_mcp_policy.php, sf_core_entries.php und sf_core_cache.php auf
# alle gefundenen WordPress-Installationen aus (immer alle gemeinsam). sf_core_cache.php leert
# ohne die Cloudflare-Konstanten in wp-config.php nur Varnish.
# Das fruehere sf_core_images.php wird nicht mehr verteilt; liegt es noch auf einer Seite,
# gibt es einen Hinweis (entfernen von Hand, siehe README).
#
# Aufruf:  ./deploy-core.sh <commit> [--apply]
#   commit   vollstaendiger Commit-Hash (40 Hex-Zeichen). Pflicht: Branches und Tags lassen sich
#            verschieben, ein vollstaendiger Hash nicht (auch kein Praefix-Treffer aus einem Fork).
#            Hash von main: git ls-remote https://github.com/solid-frames/solid-frames-core main
#   --apply  tatsaechlich schreiben; ohne diese Option nur Vorschau
#
# Ausgabe: drei getrennte Bloecke (AENDERUNGEN, UNVERAENDERT, HINWEISE) und eine
# Zusammenfassung. Farben nur im Terminal, nicht bei NO_COLOR=1.
#
# Ausgabe pro Datei: bei bekanntem Versionssprung nur eine Zeile ("1.3.2 -> 1.5.0"). Den
# vollstaendigen Diff gibt es nur, wo er etwas zeigt, was die Versionen nicht erklaeren
# (gleiche oder unbekannte Version bei abweichendem Inhalt, also vermutlich von Hand
# geaendert) oder mit SHOW_DIFF=1 ./deploy-core.sh ...
#
# Die Installationen werden bei jedem Lauf automatisch gefunden (keine Liste noetig):
# /home/<benutzer>/htdocs/<domain>/wp-config.php. Anderes Muster per
# SITE_GLOB='/pfad/*/wp-config.php' ./deploy-core.sh ...
#
# Sicherheit (Audit 2026-12-02):
# - Geschrieben wird als Besitzer der jeweiligen Installation (runuser), nicht als root.
#   Ein Symlink, den eine kompromittierte Seite auf das Verzeichnis einer anderen legt,
#   fuehrt dann zu "Permission denied" statt zu einer fremden Datei.
# - Installationen mit Symlinks im Pfad zu mu-plugins werden uebersprungen.
# - Installationen, deren wp-config.php root gehoert, werden uebersprungen (sonst liefe
#   der Schreibpfad als root, Review 2 Fund D).
# - Gelesen wird ebenfalls als Besitzer, mit Zeitlimit und nur bis 2 MB (Fund C).
# - Ausgaben aus Dateien der Installationen (Diff, Version) werden von Steuerzeichen und
#   Unicode-Richtungszeichen befreit, damit sie das root-Terminal nicht manipulieren
#   oder Text verdreht anzeigen koennen (Fund F).
set -euo pipefail

REF="${1:-}"
APPLY="${2:-}"
SITE_GLOB="${SITE_GLOB:-/home/*/htdocs/*/wp-config.php}"
FILES=( sf_core_security.php sf_core_mcp_policy.php sf_core_entries.php sf_core_cache.php )
OBSOLETE=( sf_core_images.php )   # nicht mehr ausgerollt: AVIF/WebP liefern nginx und Cloudflare

if ! [[ "$REF" =~ ^[0-9a-f]{40}$ ]]; then
  echo "Fehler: vollstaendigen Commit-Hash (40 Hex-Zeichen) angeben, keinen Branch, Tag oder Kurz-Hash."
  echo "Aufruf: $0 <commit> [--apply]"
  echo "Aktueller Stand von main: git ls-remote https://github.com/solid-frames/solid-frames-core main"
  exit 1
fi
BASE_URL="https://raw.githubusercontent.com/solid-frames/solid-frames-core/${REF}"

# Ausgaben aus Dateien und Pfaden der Installationen entschaerfen. Arbeitet auf Bytes
# (LC_ALL=C, ohne -C), bricht deshalb auch bei ungueltigem UTF-8 nie ab (Review 3, Fund H):
# - ASCII-Steuerzeichen ausser Tab und Zeilenumbruch: entfernt
# - gueltige UTF-8-Zeichen bleiben (Umlaute), ausser C1-Steuerzeichen (U+0080-U+009F) und
#   unsichtbaren Richtungs-/Nullbreitenzeichen (U+200B-U+200F, U+202A-U+202E,
#   U+2060-U+2069, U+FEFF): entfernt
# - jedes Byte, das nicht zu gueltigem UTF-8 gehoert (z. B. Latin-1): wird zu "?"
clean() {
  LC_ALL=C perl -pe '
    s/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]//g;
    s/( [\x00-\x7F]
      | [\xC2-\xDF][\x80-\xBF]
      | \xE0[\xA0-\xBF][\x80-\xBF]
      | [\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}
      | \xED[\x80-\x9F][\x80-\xBF]
      | \xF0[\x90-\xBF][\x80-\xBF]{2}
      | [\xF1-\xF3][\x80-\xBF]{3}
      | \xF4[\x80-\x8F][\x80-\xBF]{2}
      ) | [\x80-\xFF]
    /defined $1 ? $1 : "?"/gex;
    s/\xC2[\x80-\x9F]|\xE2\x80[\x8B-\x8F\xAA-\xAE]|\xE2\x81[\xA0-\xA9]|\xEF\xBB\xBF//g;
  ' || true
}

# Eine Zeile ausgeben, die Pfade oder Inhalte der Installationen enthaelt.
say() { printf '%s\n' "$*" | clean; }

# Datei einer Installation lesen: als Besitzer, mit Zeitlimit, nur bis MAX_READ Bytes.
MAX_READ=$((2 * 1024 * 1024))
read_as() {  # owner cmd...
  local owner="$1"; shift
  as_owner "$owner" timeout 20 "$@"
}

# Befehl als Besitzer der Installation ausfuehren. Laeuft das Skript schon als dieser
# Benutzer (Tests, CI), direkt; als root per runuser; sonst Abbruch.
as_owner() {
  local owner="$1"; shift
  if [ "$(id -un)" = "$owner" ]; then
    "$@"
  elif [ "$(id -u)" -eq 0 ]; then
    runuser -u "$owner" -- "$@"
  else
    echo "Fehler: kann nicht als $owner schreiben (weder root noch $owner)"; return 1
  fi
}

shopt -s nullglob
# shellcheck disable=SC2206  # gewollt: SITE_GLOB ist ein Muster und soll hier aufgeloest werden
CONFIGS=( $SITE_GLOB )
[ "${#CONFIGS[@]}" -gt 0 ] || { echo "Fehler: keine Installation gefunden ($SITE_GLOB)"; exit 1; }

# Fuer alle lesbar, damit runuser als Site-Besitzer die Dateien kopieren kann (Inhalt ist oeffentlich).
TMPDIR_SF="$(mktemp -d)"; trap 'rm -rf "$TMPDIR_SF"' EXIT
chmod 755 "$TMPDIR_SF"
# Farben nur im Terminal (nicht in Dateien oder Pipes, nicht bei NO_COLOR).
if [ -t 1 ] && [ -z "${NO_COLOR:-}" ]; then
  C_GRN=$'\033[32m'; C_YEL=$'\033[33m'; C_RED=$'\033[31m'; C_DIM=$'\033[2m'; C_BLD=$'\033[1m'; C_OFF=$'\033[0m'
else
  C_GRN=''; C_YEL=''; C_RED=''; C_DIM=''; C_BLD=''; C_OFF=''
fi

echo "${C_BLD}Dateien in diesem Stand${C_OFF}"
for name in "${FILES[@]}"; do
  curl -fsSL -o "$TMPDIR_SF/$name" "$BASE_URL/$name"
  chmod 644 "$TMPDIR_SF/$name"
  php -l "$TMPDIR_SF/$name" >/dev/null
  printf '  %-26s Version %s\n' "$name" "$(grep -m1 'Version:' "$TMPDIR_SF/$name" | sed 's/.*Version:[[:space:]]*//' | clean)"
done

# Die Ausgabe wird gesammelt und am Ende in drei getrennten Bloecken gezeigt:
# Aenderungen, Unveraendertes, Hinweise. Texte aus den Installationen laufen durch clean.
CHG=""; CUR=""; NOTE=""
n_chg_files=0; n_chg_sites=0; n_cur_files=0; n_cur_sites=0; failed=0
skipped=0; obsolete=0

# Zeile an einen der drei Puffer haengen: add <CHG|CUR|NOTE> <Farbe> <Text>
add() {
  local line
  line="$(printf '%s' "$3" | clean)"
  case "$1" in
    CHG)  CHG+="$2$line$C_OFF"$'\n' ;;
    CUR)  CUR+="$2$line$C_OFF"$'\n' ;;
    NOTE) NOTE+="$2$line$C_OFF"$'\n' ;;
  esac
}

for cfg in "${CONFIGS[@]}"; do
  site="$(dirname "$cfg")"

  # Kein Symlink auf dem Weg zu mu-plugins, und mu-plugins muss in der Installation liegen.
  bad=""
  for p in "$site" "$site/wp-config.php" "$site/wp-content" "$site/wp-content/mu-plugins"; do
    [ -L "$p" ] && bad="$p ist ein Symlink"
  done
  if [ -z "$bad" ] && [ -d "$site/wp-content/mu-plugins" ]; then
    case "$(realpath "$site/wp-content/mu-plugins")/" in
      "$(realpath "$site")/"*) ;;
      *) bad="mu-plugins liegt ausserhalb der Installation" ;;
    esac
  fi
  if [ -n "$bad" ]; then
    add NOTE "$C_RED" "  $site UEBERSPRUNGEN: $bad"
    skipped=$((skipped + 1))
    continue
  fi

  owner="$(stat -c %U "$site/wp-config.php")"
  if [ "$owner" = root ] && [ "$(id -u)" -eq 0 ]; then
    add NOTE "$C_RED" "  $site UEBERSPRUNGEN: wp-config.php gehoert root"
    skipped=$((skipped + 1))
    continue
  fi

  for name in "${OBSOLETE[@]}"; do
    if [ -e "$site/wp-content/mu-plugins/$name" ] || [ -L "$site/wp-content/mu-plugins/$name" ]; then
      add NOTE "$C_YEL" "  $site/$name: VERALTET, bitte von Hand entfernen"
      obsolete=$((obsolete + 1))
    fi
  done

  site_changed=0   # Kopfzeile der Seite im Aenderungsblock schon ausgegeben?
  cur_names=""     # unveraenderte Dateien dieser Seite
  chg() {          # Zeile zu dieser Seite im Aenderungsblock
    if [ "$site_changed" -eq 0 ]; then
      add CHG "$C_BLD" "  $site"
      site_changed=1
      n_chg_sites=$((n_chg_sites + 1))
    fi
    add CHG "$1" "$2"
  }

  for name in "${FILES[@]}"; do
    src="$TMPDIR_SF/$name"
    dest="$site/wp-content/mu-plugins/$name"
    new_ver="$(grep -m1 'Version:' "$src" | sed 's/.*Version:[[:space:]]*//' | clean)"
    diff_out=""

    if [ -L "$dest" ]; then
      line="   ~ $name: Symlink, wird beim Ausrollen ersetzt"; col="$C_YEL"
    elif [ -f "$dest" ]; then
      if read_as "$owner" cmp -s "$dest" "$src"; then
        cur_names+="${cur_names:+, }$name"
        n_cur_files=$((n_cur_files + 1))
        continue
      fi
      col="$C_YEL"
      size="$(stat -c %s "$dest")"
      if [ "$size" -gt "$MAX_READ" ]; then
        line="   ~ $name (vorhanden, $size Bytes: zu gross fuer den Diff, wird ersetzt)"
      else
        old="$(read_as "$owner" grep -m1 'Version:' "$dest" | sed 's/.*Version:[[:space:]]*//' | clean || true)"
        if [ -n "$old" ] && [ "$old" != "$new_ver" ] && [ -z "${SHOW_DIFF:-}" ]; then
          line="   ~ $name: $old -> $new_ver"
        else
          if [ -z "$old" ]; then
            line="   ~ $name (vorhanden: unbekannt)"
          elif [ "$old" = "$new_ver" ]; then
            line="   ~ $name (gleiche Version $old, Inhalt weicht ab)"
          else
            line="   ~ $name: $old -> $new_ver"
          fi
          diff_out="$(read_as "$owner" diff -u "$dest" "$src" | clean | sed 's/^/       /' || true)"
        fi
      fi
    else
      line="   + $name (neu)  Version $new_ver"; col="$C_GRN"
    fi

    chg "$col" "$line"
    n_chg_files=$((n_chg_files + 1))
    if [ -n "$diff_out" ]; then
      add CHG "$C_DIM" "$diff_out"
    fi

    if [ "$APPLY" = "--apply" ]; then
      if as_owner "$owner" mkdir -p "$(dirname "$dest")" && as_owner "$owner" install -m 644 "$src" "$dest"; then
        add CHG "$C_GRN" "       ausgerollt (Besitzer: $owner)"
      else
        add CHG "$C_RED" "       FEHLER beim Schreiben (Besitzer: $owner)"
        failed=$((failed + 1))
      fi
    fi
  done

  if [ -n "$cur_names" ]; then
    add CUR "" "  $site"
    add CUR "$C_DIM" "   = $cur_names"
    n_cur_sites=$((n_cur_sites + 1))
  fi
done

echo
echo "${C_BLD}=== AENDERUNGEN ====================================${C_OFF}"
if [ -n "$CHG" ]; then printf '%s' "$CHG"; else echo "  keine"; fi
echo
echo "${C_BLD}=== UNVERAENDERT ===================================${C_OFF}"
if [ -n "$CUR" ]; then printf '%s' "$CUR"; else echo "  keine"; fi
if [ -n "$NOTE" ]; then
  echo
  echo "${C_BLD}=== HINWEISE =======================================${C_OFF}"
  printf '%s' "$NOTE"
fi

echo
if [ "$APPLY" = "--apply" ]; then mode="geschrieben"; else mode="Vorschau, nichts geschrieben"; fi
echo "Zusammenfassung: $n_chg_files Datei(en) geaendert auf $n_chg_sites Seite(n) ($mode); $n_cur_files Datei(en) unveraendert auf $n_cur_sites Seite(n)."

if [ "$obsolete" -gt 0 ]; then
  echo
  echo "Hinweis: $obsolete veraltete Datei(en) gefunden (VERALTET oben), bitte von Hand entfernen."
fi
if [ "$failed" -gt 0 ]; then
  echo
  echo "Fehler: $failed Datei(en) konnten nicht geschrieben werden."
  exit 1
fi
if [ "$skipped" -gt 0 ]; then
  echo
  echo "Achtung: $skipped Installation(en) uebersprungen, bitte von Hand pruefen."
  exit 2
fi
