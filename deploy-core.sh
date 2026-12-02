#!/usr/bin/env bash
# Rollt die MU-Plugins (sf_core_security.php, sf_core_images.php) auf alle gefundenen WordPress-Installationen aus.
#
# Aufruf:  ./deploy-core.sh <commit> [--apply]
#   commit   vollstaendiger Commit-Hash (40 Hex-Zeichen). Pflicht: Branches und Tags lassen sich
#            verschieben, ein vollstaendiger Hash nicht (auch kein Praefix-Treffer aus einem Fork).
#            Hash von main: git ls-remote https://github.com/solid-frames/solid-frames-core main
#   --apply  tatsaechlich schreiben; ohne diese Option nur Vorschau mit Diff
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
FILES=( sf_core_security.php sf_core_images.php )

if ! [[ "$REF" =~ ^[0-9a-f]{40}$ ]]; then
  echo "Fehler: vollstaendigen Commit-Hash (40 Hex-Zeichen) angeben, keinen Branch, Tag oder Kurz-Hash."
  echo "Aufruf: $0 <commit> [--apply]"
  echo "Aktueller Stand von main: git ls-remote https://github.com/solid-frames/solid-frames-core main"
  exit 1
fi
BASE_URL="https://raw.githubusercontent.com/solid-frames/solid-frames-core/${REF}"

# Steuerzeichen (ASCII und C1) sowie unsichtbare Unicode-Richtungs- und Nullbreitenzeichen
# entfernen. Tab und Zeilenumbruch bleiben, Umlaute auch.
clean() {
  LC_ALL=C tr -d '\000-\010\013\014\016-\037\177' |
    perl -CSD -pe 's/[\x{0080}-\x{009F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]//g' 2>/dev/null
}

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
for name in "${FILES[@]}"; do
  curl -fsSL -o "$TMPDIR_SF/$name" "$BASE_URL/$name"
  chmod 644 "$TMPDIR_SF/$name"
  php -l "$TMPDIR_SF/$name" >/dev/null
  echo "Ausrollen: $name $(grep -m1 'Version:' "$TMPDIR_SF/$name" | clean)"
done

skipped=0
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
    echo "== $site UEBERSPRUNGEN: $bad" | clean
    skipped=$((skipped + 1))
    continue
  fi

  owner="$(stat -c %U "$site/wp-config.php")"
  if [ "$owner" = root ] && [ "$(id -u)" -eq 0 ]; then
    echo "== $site UEBERSPRUNGEN: wp-config.php gehoert root" | clean
    skipped=$((skipped + 1))
    continue
  fi

  for name in "${FILES[@]}"; do
    src="$TMPDIR_SF/$name"
    dest="$site/wp-content/mu-plugins/$name"

    if [ -L "$dest" ]; then
      echo "== $site/$name: Symlink, wird beim Ausrollen ersetzt" | clean
    elif [ -f "$dest" ]; then
      if read_as "$owner" cmp -s "$dest" "$src"; then
        echo "== $site/$name (aktuell)"
        continue
      fi
      size="$(stat -c %s "$dest")"
      if [ "$size" -gt "$MAX_READ" ]; then
        echo "== $site/$name (vorhanden, $size Bytes: zu gross fuer den Diff, wird ersetzt)"
      else
        ver="$(read_as "$owner" grep -m1 'Version:' "$dest" | clean || true)"
        echo "== $site/$name (vorhanden: ${ver:-unbekannt})"
        read_as "$owner" diff -u "$dest" "$src" | clean || true
      fi
    else
      echo "== $site/$name (neu)"
    fi

    if [ "$APPLY" = "--apply" ]; then
      as_owner "$owner" mkdir -p "$(dirname "$dest")"
      as_owner "$owner" install -m 644 "$src" "$dest"
      echo "   ausgerollt (Besitzer: $owner)"
    fi
  done
done

if [ "$skipped" -gt 0 ]; then
  echo
  echo "Achtung: $skipped Installation(en) uebersprungen, bitte von Hand pruefen."
  exit 2
fi
