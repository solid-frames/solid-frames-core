#!/usr/bin/env bash
#
# deploy-core-test.sh - SOLID FRAMES
# Version: 1.0 - Stand 2026-11-03 (Einfuehrung, CI)
#
# Prueft deploy-core.sh gegen nachgebaute WordPress-Installationen in einem
# Wegwerf-Verzeichnis (SITE_GLOB). Der Download von GitHub wird durch die
# Dateien aus diesem Checkout ersetzt (Ersatz-curl), es gibt also kein Netz.
# Geprueft wird: Vorschau aendert nichts, --apply legt die MU-Plugins an bzw.
# ersetzt alte, ein zweiter Lauf meldet "aktuell", ohne Installation Abbruch.
# Braucht kein root (Besitzer der Testdateien ist der aktuelle Benutzer).
#
# Aufruf:  tests/deploy-core-test.sh
set -euo pipefail

REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
T="$(mktemp -d)"
trap 'rm -rf "$T"' EXIT
mkdir -p "$T/bin" "$T/home/a/htdocs/a.test" "$T/home/b/htdocs/b.test/wp-content/mu-plugins"

# Ersatz-curl: "curl -fsSL -o ZIEL URL" -> Datei gleichen Namens aus dem Checkout
cat > "$T/bin/curl" <<EOF
#!/usr/bin/env bash
out=""; url=""
while [ \$# -gt 0 ]; do
  case "\$1" in -o) out="\$2"; shift ;; -*) ;; *) url="\$1" ;; esac; shift
done
echo "\$url" >> "$T/urls"
cp "$REPO/\$(basename "\$url")" "\$out"
EOF
chmod +x "$T/bin/curl"

echo "<?php // wp-config" > "$T/home/a/htdocs/a.test/wp-config.php"
echo "<?php // wp-config" > "$T/home/b/htdocs/b.test/wp-config.php"
printf '<?php\n/**\n * Version: 0.9\n */\n' > "$T/home/b/htdocs/b.test/wp-content/mu-plugins/sf_core_security.php"

pass=0; fail=0
check() {
    local name="$1"; shift
    if "$@"; then pass=$((pass + 1)); else fail=$((fail + 1)); echo "FAIL: $name"; fi
}
not() { ! "$@"; }
run() { PATH="$T/bin:$PATH" SITE_GLOB="$T/home/*/htdocs/*/wp-config.php" bash "$REPO/deploy-core.sh" "$@" > "$T/out" 2>&1; }
has() { grep -qF -- "$1" "$T/out"; }
MU_A="$T/home/a/htdocs/a.test/wp-content/mu-plugins"
MU_B="$T/home/b/htdocs/b.test/wp-content/mu-plugins"

# --- 1. Vorschau: nichts schreiben
run
check "Vorschau: Exit 0"                       test $? = 0
check "Vorschau: a.test neu"                   has "a.test/sf_core_security.php (neu)"
check "Vorschau: b.test alte Version erkannt"  has "(vorhanden:  * Version: 0.9)"
check "Vorschau: Diff angezeigt"               has "+ * Version:"
check "Vorschau: nichts angelegt"              test ! -e "$MU_A"
check "Vorschau: alte Datei unveraendert"      grep -q 'Version: 0.9' "$MU_B/sf_core_security.php"
check "Download von main"                      grep -q '/solid-frames-core/main/sf_core_security.php$' "$T/urls"

# --- 2. --apply: ausrollen
run main --apply
for f in sf_core_security.php sf_core_images.php; do
    check "apply: a.test $f wie im Repo"       cmp -s "$REPO/$f" "$MU_A/$f"
    check "apply: b.test $f wie im Repo"       cmp -s "$REPO/$f" "$MU_B/$f"
    check "apply: $f Rechte 644"               test "$(stat -c %a "$MU_A/$f")" = 644
done
check "apply: meldet ausgerollt"               has "ausgerollt (Besitzer:"

# --- 3. zweiter Lauf: alles aktuell
run main --apply
check "2. Lauf: aktuell"                       test "$(grep -c '(aktuell)' "$T/out")" = 4
check "2. Lauf: nichts ausgerollt"             not has "ausgerollt"

# --- 4. anderer Branch/Tag landet in der URL
: > "$T/urls"
run v1.2.3
check "Ref in der URL"                         grep -q '/solid-frames-core/v1.2.3/sf_core_images.php$' "$T/urls"

# --- 5. keine Installation gefunden
if PATH="$T/bin:$PATH" SITE_GLOB="$T/nichts/*/wp-config.php" bash "$REPO/deploy-core.sh" > "$T/out" 2>&1; then
    fail=$((fail + 1)); echo "FAIL: ohne Installation muss Exit != 0 kommen"
else
    pass=$((pass + 1))
fi
check "ohne Installation: Meldung"             has "keine Installation gefunden"

echo
echo "$pass bestanden, $fail fehlgeschlagen"
[ "$fail" -eq 0 ]
