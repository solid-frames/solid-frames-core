#!/usr/bin/env bash
#
# deploy-core-test.sh - SOLID FRAMES
# Version: 1.8 - Stand 2026-12-19 (Ausgabe in Bloecken, auch sf_core_entries.php)
#
# Prueft deploy-core.sh gegen nachgebaute WordPress-Installationen in einem
# Wegwerf-Verzeichnis (SITE_GLOB). Der Download von GitHub wird durch die
# Dateien aus diesem Checkout ersetzt (Ersatz-curl), es gibt also kein Netz.
# Geprueft wird: Ref ist Pflicht (Commit/Tag), Vorschau aendert nichts, --apply legt
# die MU-Plugins an bzw. ersetzt alte, ein zweiter Lauf meldet "aktuell", ohne
# Installation Abbruch, Symlinks werden uebersprungen, Steuerzeichen aus Dateien der
# Installationen erreichen das Terminal nicht.
# Braucht kein root (Besitzer der Testdateien ist der aktuelle Benutzer). Als root
# zusaetzlich: Schreiben per runuser als Besitzer der Installation (zwei Testbenutzer).
#
# Aufruf:  tests/deploy-core-test.sh
set -euo pipefail

REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
T="$(mktemp -d)"
trap 'rm -rf "$T"' EXIT
mkdir -p "$T/bin" "$T/home/a/htdocs/a.test" "$T/home/b/htdocs/b.test/wp-content/mu-plugins" \
         "$T/home/d/htdocs/d.test/wp-content/mu-plugins"

# Als root gehoeren die Testinstallationen eigenen Testbenutzern, denn root-eigene
# Installationen ueberspringt das Skript (Review 2, Fund D).
ROOT=0; UA=""; UB=""
if [ "$(id -u)" -eq 0 ] && command -v useradd >/dev/null; then
    ROOT=1; UA=sfdeploytesta; UB=sfdeploytestb
    for u in $UA $UB; do id "$u" >/dev/null 2>&1 || useradd -M -s /usr/sbin/nologin "$u"; done
    chmod 755 "$T" "$T/home"
    trap 'rm -rf "$T"; userdel sfdeploytesta 2>/dev/null; userdel sfdeploytestb 2>/dev/null; true' EXIT
fi
own() {  # benutzer pfad: als root uebergeben, sonst nichts tun
    [ "$ROOT" = 1 ] && chown -R "$1": "$2"
    return 0
}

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
echo "<?php // wp-config" > "$T/home/d/htdocs/d.test/wp-config.php"
# Alte Version mit Terminal-Steuerzeichen (ESC) in der Versionszeile
printf '<?php\n/**\n * Version: 0.9\033[2J\n */\n' > "$T/home/b/htdocs/b.test/wp-content/mu-plugins/sf_core_security.php"
# Ohne Versionszeile, mit Unicode-Richtungsumkehr (U+202E) im Inhalt
printf '<?php\n// Hallo \xe2\x80\xaeelif\n' > "$T/home/d/htdocs/d.test/wp-content/mu-plugins/sf_core_security.php"
# Veraltetes Bild-Plugin: wird nicht angefasst, nur gemeldet
echo "<?php // alt" > "$T/home/b/htdocs/b.test/wp-content/mu-plugins/sf_core_images.php"
own "$UA" "$T/home/a"; own "$UB" "$T/home/b"; own "$UA" "$T/home/d"

pass=0; fail=0
check() {
    local name="$1"; shift
    if "$@"; then pass=$((pass + 1)); else fail=$((fail + 1)); echo "FAIL: $name"; fi
}
not() { ! "$@"; }
run() { PATH="$T/bin:$PATH" SITE_GLOB="$T/home/*/htdocs/*/wp-config.php" bash "$REPO/deploy-core.sh" "$@" > "$T/out" 2>&1; }
has() { grep -qF -- "$1" "$T/out"; }
# Zeilen eines Seitenblocks im Aenderungs-Teil: Kopfzeile "  <Pfad>", danach eingerueckte Zeilen.
site_block() { awk -v s="$1" 'BEGIN{on=0} /^=== /{on=0} /^  [^ ]/{on=(substr($0, length($0)-length(s)+1)==s)} on' "$T/out"; }
# Kein grep -q: es beendet sich beim ersten Treffer, awk bekaeme SIGPIPE und pipefail meldet einen Fehler.
site_has() { local b; b="$(site_block "$1")"; grep -qF -- "$2" <<<"$b"; }
MU_A="$T/home/a/htdocs/a.test/wp-content/mu-plugins"
MU_B="$T/home/b/htdocs/b.test/wp-content/mu-plugins"
MU_D="$T/home/d/htdocs/d.test/wp-content/mu-plugins"

C=0123456789abcdef0123456789abcdef01234567   # Commit-Ref fuer die Tests

# --- 0. Ref ist Pflicht, Branches werden abgelehnt
for bad in "" main HEAD "../x" v1.2.3 0123456 "${C:0:39}"; do
    if run $bad; then fail=$((fail + 1)); echo "FAIL: Ref '$bad' muss abgelehnt werden"; else pass=$((pass + 1)); fi
done
check "ohne Ref: Meldung"                      has "vollstaendigen Commit-Hash (40 Hex-Zeichen)"
check "ohne Ref: nichts geladen"               test ! -s "$T/urls"

# --- 1. Vorschau: nichts schreiben
run $C
check "Vorschau: Exit 0"                       test $? = 0
check "Vorschau: a.test neu"                   site_has a.test "+ sf_core_security.php (neu)"
NEW="$(grep -m1 'Version:' "$REPO/sf_core_security.php" | sed 's/.*Version:[[:space:]]*//')"
check "Vorschau: b.test Versionssprung"        site_has b.test "~ sf_core_security.php: 0.9[2J -> $NEW"
check "Vorschau: Versionssprung ohne Diff"     not has "- * Version: 0.9"
check "Vorschau: kein ESC im Terminal"         not grep -q $'\033' "$T/out"
check "Vorschau: ohne Versionszeile unbekannt" site_has d.test "~ sf_core_security.php (vorhanden: unbekannt)"
check "Vorschau: kein U+202E im Terminal"      not grep -q $'\xe2\x80\xae' "$T/out"
check "Vorschau: Umlaute bleiben"              has "Prüfung"
check "Vorschau: Diff bei unbekannter Version" has "+ * Version:"
check "Vorschau: nichts angelegt"              test ! -e "$MU_A"
check "Vorschau: alte Datei unveraendert"      grep -q 'Version: 0.9' "$MU_B/sf_core_security.php"
check "Download vom Commit"                    grep -q "/solid-frames-core/$C/sf_core_security.php$" "$T/urls"
check "Download der MCP-Richtlinie vom Commit" grep -q "/solid-frames-core/$C/sf_core_mcp_policy.php$" "$T/urls"
check "Vorschau: a.test MCP-Richtlinie neu"    site_has a.test "+ sf_core_mcp_policy.php (neu)"
check "Download der Eintraege vom Commit"      grep -q "/solid-frames-core/$C/sf_core_entries.php$" "$T/urls"
check "Vorschau: a.test Eintraege neu"         site_has a.test "+ sf_core_entries.php (neu)"
check "Download des Cache-Plugins vom Commit"  grep -q "/solid-frames-core/$C/sf_core_cache.php$" "$T/urls"
check "Vorschau: a.test Cache-Plugin neu"      site_has a.test "+ sf_core_cache.php (neu)"
check "Bild-Plugin nicht mehr geladen"         not grep -q "sf_core_images.php" "$T/urls"
check "Veraltet: gemeldet"                     has "b.test/sf_core_images.php: VERALTET, bitte von Hand entfernen"
check "Veraltet: Hinweis am Ende"              has "1 veraltete Datei(en) gefunden"
check "Veraltet: a.test nicht gemeldet"        not has "a.test/sf_core_images.php"

# --- 2. --apply: ausrollen
run $C --apply
for f in sf_core_security.php sf_core_mcp_policy.php sf_core_entries.php sf_core_cache.php; do
    check "apply: a.test $f wie im Repo"       cmp -s "$REPO/$f" "$MU_A/$f"
    check "apply: b.test $f wie im Repo"       cmp -s "$REPO/$f" "$MU_B/$f"
    check "apply: d.test $f wie im Repo"       cmp -s "$REPO/$f" "$MU_D/$f"
    check "apply: $f Rechte 644"               test "$(stat -c %a "$MU_A/$f")" = 644
done
check "apply: a.test kein Bild-Plugin"         test ! -e "$MU_A/sf_core_images.php"
check "apply: veraltete Datei bleibt liegen"   grep -q "// alt" "$MU_B/sf_core_images.php"
check "apply: meldet ausgerollt"               has "ausgerollt (Besitzer:"

# --- 3. zweiter Lauf: alles aktuell
run $C --apply
check "2. Lauf: unveraendert (3 Seiten, 12 Dateien)" has "0 Datei(en) geaendert auf 0 Seite(n)"
check "2. Lauf: Zusammenfassung zaehlt Bestand"  has "12 Datei(en) unveraendert auf 3 Seite(n)"
check "2. Lauf: Aenderungsblock leer"          test "$(awk '/^=== AENDERUNGEN/{f=1;next} /^=== /{f=0} f&&NF' "$T/out")" = "  keine"
check "2. Lauf: nichts ausgerollt"             not has "ausgerollt"

# --- 3b. gleiche Version, aber Inhalt von Hand geaendert: Diff wird gezeigt
echo "// von Hand" >> "$MU_A/sf_core_security.php"
run $C
check "Handaenderung: als solche gemeldet"     site_has a.test "~ sf_core_security.php (gleiche Version $NEW, Inhalt weicht ab)"
check "Handaenderung: Diff gezeigt"            has "-// von Hand"
# Gemischte Seite: die geaenderte Datei steht nur im Aenderungsblock, die drei anderen nur bei UNVERAENDERT
unch() { awk '/^=== UNVERAENDERT/{f=1;next} /^=== /{f=0} f' "$T/out"; }
check "Trennung: Bloecke vorhanden"            has "=== AENDERUNGEN"
check "Trennung: Bloecke vorhanden (Bestand)"  has "=== UNVERAENDERT"
check "Trennung: a.test nur eine Aenderung"    test "$(site_block a.test | grep -c '^   [~+] ')" = 1
check "Trennung: Bestand von a.test ohne security" test "$(unch | awk '/a.test$/{f=1;next} /^  [^ ]/{f=0} f' | grep -c 'sf_core_security.php')" = 0
check "Trennung: Bestand von a.test mit 3 Dateien" grep -qF "sf_core_mcp_policy.php, sf_core_entries.php, sf_core_cache.php" <<<"$(unch | awk '/a.test$/{f=1;next} /^  [^ ]/{f=0} f')"
check "Trennung: Zusammenfassung Aenderung"    has "1 Datei(en) geaendert auf 1 Seite(n) (Vorschau, nichts geschrieben)"
# SHOW_DIFF=1 zeigt auch bei Versionssprung den Diff
printf '<?php\n/**\n * Version: 0.3\n */\n' > "$MU_B/sf_core_security.php"; own "$UB" "$MU_B/sf_core_security.php"
SHOW_DIFF=1 run $C
check "SHOW_DIFF: Versionssprung mit Diff"     has "- * Version: 0.3"
run $C
check "ohne SHOW_DIFF: Versionssprung ohne Diff" not has "- * Version: 0.3"
run $C --apply   # wieder alles aktuell

# --- 4. anderer Commit landet in der URL
: > "$T/urls"
C2=fedcba9876543210fedcba9876543210fedcba98
run $C2
check "Ref in der URL"                         grep -q "/solid-frames-core/$C2/sf_core_security.php$" "$T/urls"
check "Ref in der URL (MCP-Richtlinie)"        grep -q "/solid-frames-core/$C2/sf_core_mcp_policy.php$" "$T/urls"
check "Ref in der URL (Cache-Plugin)"          grep -q "/solid-frames-core/$C2/sf_core_cache.php$" "$T/urls"

# --- 5. keine Installation gefunden
if PATH="$T/bin:$PATH" SITE_GLOB="$T/nichts/*/wp-config.php" bash "$REPO/deploy-core.sh" "$C" > "$T/out" 2>&1; then
    fail=$((fail + 1)); echo "FAIL: ohne Installation muss Exit != 0 kommen"
else
    pass=$((pass + 1))
fi
check "ohne Installation: Meldung"             has "keine Installation gefunden"

# --- 6. Symlink-Angriff (Audit Fund 9): Seite c legt mu-plugins als Link auf b's Verzeichnis
mkdir -p "$T/home/c/htdocs/c.test/wp-content"
echo "<?php // wp-config" > "$T/home/c/htdocs/c.test/wp-config.php"
ln -s "$MU_B" "$T/home/c/htdocs/c.test/wp-content/mu-plugins"
own "$UA" "$T/home/c"
printf '<?php\n/**\n * Version: 0.1\n */\n' > "$MU_B/sf_core_security.php"   # b braucht ein Update
own "$UB" "$MU_B/sf_core_security.php"
if run $C --apply; then fail=$((fail + 1)); echo "FAIL: Symlink muss Exit != 0 liefern"; else pass=$((pass + 1)); fi
check "Symlink: c uebersprungen"               has "c.test UEBERSPRUNGEN: $T/home/c/htdocs/c.test/wp-content/mu-plugins ist ein Symlink"
check "Symlink: Hinweis am Ende"               has "1 Installation(en) uebersprungen"
check "Symlink: b trotzdem aktualisiert"       cmp -s "$REPO/sf_core_security.php" "$MU_B/sf_core_security.php"
check "Symlink: b nur einmal geschrieben"      test "$(site_block b.test | grep -c 'sf_core_security.php: 0.1 -> ')" = 1
rm "$T/home/c/htdocs/c.test/wp-content/mu-plugins"

# --- 7. mu-plugins ausserhalb der Installation (Link weiter oben im Pfad)
ln -s "$T/home/b/htdocs/b.test/wp-content" "$T/home/c/htdocs/c.test/wp-content2"
rmdir "$T/home/c/htdocs/c.test/wp-content"
mv "$T/home/c/htdocs/c.test/wp-content2" "$T/home/c/htdocs/c.test/wp-content"
if run $C --apply; then fail=$((fail + 1)); echo "FAIL: wp-content-Link muss Exit != 0 liefern"; else pass=$((pass + 1)); fi
check "wp-content-Link: c uebersprungen"       has "c.test UEBERSPRUNGEN: $T/home/c/htdocs/c.test/wp-content ist ein Symlink"
rm "$T/home/c/htdocs/c.test/wp-content"; rm -r "$T/home/c"

# --- 7b. Sehr grosse Datei: kein Diff, aber ersetzt (Review 2, Fund C)
head -c 3000000 /dev/zero | tr '\0' 'x' > "$MU_B/sf_core_security.php"; own "$UB" "$MU_B/sf_core_security.php"
run $C --apply
check "gross: kein Diff, Hinweis"              has "zu gross fuer den Diff"
check "gross: trotzdem ersetzt"                cmp -s "$REPO/sf_core_security.php" "$MU_B/sf_core_security.php"

# --- 7c. Verzeichnisnamen mit Latin-1-Byte und Symlink (Review 3, Fund H) sowie mit
#         Steuerzeichen: das Skript muss weiterlaufen und darf nichts davon ausgeben
L1="$T/home/a/htdocs/$(printf 'caf\xe9').test"; EV="$T/home/a/htdocs/$(printf 'e\033[2Jvil').test"
mkdir -p "$L1/wp-content" "$EV"
echo "<?php // wp-config" > "$L1/wp-config.php"; echo "<?php // wp-config" > "$EV/wp-config.php"
ln -s "$MU_B" "$L1/wp-content/mu-plugins"
own "$UA" "$T/home/a"
printf '<?php\n/**\n * Version: 0.2\n */\n' > "$MU_B/sf_core_security.php"; own "$UB" "$MU_B/sf_core_security.php"
set +e; run $C --apply; rc=$?; set -e
check "Latin-1: Exit 2 statt Abbruch"          test "$rc" = 2
check "Latin-1: Seite mit ? ausgegeben"        has "caf?.test UEBERSPRUNGEN"
check "Latin-1: Seiten danach aktualisiert"    cmp -s "$REPO/sf_core_security.php" "$MU_B/sf_core_security.php"
check "Steuerzeichen-Pfad: neu ausgerollt"     test -f "$EV/wp-content/mu-plugins/sf_core_security.php"
check "Steuerzeichen-Pfad: kein ESC"           not grep -q $'\033' "$T/out"
check "Steuerzeichen-Pfad: lesbar ausgegeben"  site_has "e[2Jvil.test" "+ sf_core_security.php (neu)"
rm -rf "$L1" "$EV"

# --- 8. Nur als root: Schreiben als Besitzer der Installation per runuser
if [ "$ROOT" = 1 ]; then
    mkdir -p "$T/home/x/htdocs/x.test/wp-content/mu-plugins" "$T/home/y/htdocs/y.test/wp-content/mu-plugins"
    echo "<?php // wp-config" > "$T/home/x/htdocs/x.test/wp-config.php"
    echo "<?php // wp-config" > "$T/home/y/htdocs/y.test/wp-config.php"
    chown -R sfdeploytesta: "$T/home/x"; chown -R sfdeploytestb: "$T/home/y"
    chmod -R go-w "$T/home/x" "$T/home/y"
    PATH="$T/bin:$PATH" SITE_GLOB="$T/home/[xy]/htdocs/*/wp-config.php" bash "$REPO/deploy-core.sh" "$C" --apply > "$T/out" 2>&1 || true
    check "root: x gehoert sfdeploytesta"      test "$(stat -c %U "$T/home/x/htdocs/x.test/wp-content/mu-plugins/sf_core_security.php")" = sfdeploytesta
    check "root: y gehoert sfdeploytestb"      test "$(stat -c %U "$T/home/y/htdocs/y.test/wp-content/mu-plugins/sf_core_security.php")" = sfdeploytestb
    # Kern des Fixes: als Besitzer von x kann man nicht in y's Verzeichnis schreiben
    if runuser -u sfdeploytesta -- install -m 644 "$REPO/sf_core_security.php" "$T/home/y/htdocs/y.test/wp-content/mu-plugins/probe.php" 2>/dev/null; then
        fail=$((fail + 1)); echo "FAIL: x darf nicht in y schreiben"
    else
        pass=$((pass + 1))
    fi
    rm -rf "$T/home/x" "$T/home/y"

    # root-eigene Installation wird uebersprungen (Review 2, Fund D)
    mkdir -p "$T/home/r/htdocs/r.test/wp-content/mu-plugins"
    echo "<?php // wp-config" > "$T/home/r/htdocs/r.test/wp-config.php"
    if PATH="$T/bin:$PATH" SITE_GLOB="$T/home/r/htdocs/*/wp-config.php" bash "$REPO/deploy-core.sh" "$C" --apply > "$T/out" 2>&1; then
        fail=$((fail + 1)); echo "FAIL: root-eigene Installation muss Exit != 0 liefern"
    else
        pass=$((pass + 1))
    fi
    check "root-Besitzer: uebersprungen"       has "r.test UEBERSPRUNGEN: wp-config.php gehoert root"
    check "root-Besitzer: nichts geschrieben"  test ! -e "$T/home/r/htdocs/r.test/wp-content/mu-plugins/sf_core_security.php"
    rm -rf "$T/home/r"
else
    echo "(Besitzer-Test uebersprungen: nicht root)"
fi

echo
echo "$pass bestanden, $fail fehlgeschlagen"
[ "$fail" -eq 0 ]
