#!/usr/bin/env bash
# Rollt die MU-Plugins (sf_core_security.php, sf_core_images.php) auf alle gefundenen WordPress-Installationen aus.
#
# Aufruf:  ./deploy-core.sh [ref] [--apply]
#   ref      Branch, Tag oder Commit (Standard: main)
#   --apply  tatsaechlich schreiben; ohne diese Option nur Vorschau mit Diff
#
# Die Installationen werden bei jedem Lauf automatisch gefunden (keine Liste noetig):
# /home/<benutzer>/htdocs/<domain>/wp-config.php. Anderes Muster per
# SITE_GLOB='/pfad/*/wp-config.php' ./deploy-core.sh ...
set -euo pipefail

REF="${1:-main}"
APPLY="${2:-}"
SITE_GLOB="${SITE_GLOB:-/home/*/htdocs/*/wp-config.php}"
FILES=( sf_core_security.php sf_core_images.php )
BASE_URL="https://raw.githubusercontent.com/solid-frames/solid-frames-core/${REF}"

shopt -s nullglob
# shellcheck disable=SC2206  # gewollt: SITE_GLOB ist ein Muster und soll hier aufgeloest werden
CONFIGS=( $SITE_GLOB )
[ "${#CONFIGS[@]}" -gt 0 ] || { echo "Fehler: keine Installation gefunden ($SITE_GLOB)"; exit 1; }

TMPDIR_SF="$(mktemp -d)"; trap 'rm -rf "$TMPDIR_SF"' EXIT
for name in "${FILES[@]}"; do
  curl -fsSL -o "$TMPDIR_SF/$name" "$BASE_URL/$name"
  php -l "$TMPDIR_SF/$name" >/dev/null
  echo "Ausrollen: $name $(grep -m1 'Version:' "$TMPDIR_SF/$name")"
done

for cfg in "${CONFIGS[@]}"; do
  site="$(dirname "$cfg")"

  for name in "${FILES[@]}"; do
    src="$TMPDIR_SF/$name"
    dest="$site/wp-content/mu-plugins/$name"

    if [ -f "$dest" ]; then
      if cmp -s "$dest" "$src"; then
        echo "== $site/$name (aktuell)"
        continue
      fi
      echo "== $site/$name (vorhanden: $(grep -m1 'Version:' "$dest" || echo 'unbekannt'))"
      diff -u "$dest" "$src" || true
    else
      echo "== $site/$name (neu)"
    fi

    if [ "$APPLY" = "--apply" ]; then
      owner="$(stat -c %U "$site/wp-config.php")"
      mkdir -p "$(dirname "$dest")"
      install -o "$owner" -g "$owner" -m 644 "$src" "$dest"
      echo "   ausgerollt (Besitzer: $owner)"
    fi
  done
done
