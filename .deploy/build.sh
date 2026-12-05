#!/usr/bin/env bash
# Baut das Upload-Paket für den All-Inkl-Webspace: deploy/ und happiness-website.zip
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
OUT="$ROOT/deploy"
ZIP="$ROOT/happiness-website.zip"

# Auf keiner Seite sichtbar referenzierte Dateien (Originale, ausgeblendete Team-Fotos)
UNUSED_ASSETS='^assets/(about/handabdruecke\.png|about/hero-event\.(jpg|webp)|about/hero-(gruppe-original\.png|rot-original\.jpg)|about/mission\.jpg|events/cay-poster\.jpg|spenden/spende-1-rot-original\.jpg|spenden/spenden-header\.png|team/.*)$'
REPO_ONLY='^(\.deploy/|_vorschau/|\.gitignore$|README\.md$|CNAME$|tests/|workshop/config(\.example)?\.php$)'

cd "$ROOT"
rm -rf "$OUT" "$ZIP"
mkdir -p "$OUT"

git ls-files --cached --exclude-standard \
  | grep -Ev "$REPO_ONLY" \
  | grep -Ev "$UNUSED_ASSETS" \
  | while IFS= read -r file; do
      [ -f "$file" ] || continue
      mkdir -p "$OUT/$(dirname "$file")"
      cp "$file" "$OUT/$file"
    done

cp "$ROOT/.deploy/.htaccess" "$ROOT/.deploy/404.html" "$OUT/"

# Workshop: _data/ nur leer mit Sperre, Zugangsdaten nie ins Paket
mkdir -p "$OUT/_data"
printf 'Require all denied\n' > "$OUT/_data/.htaccess"
rm -f "$OUT/workshop/config.php"
for required in workshop/index.html workshop/anmelden.php workshop/admin.php workshop/status.php workshop/.htaccess _data/.htaccess \
  workshop/danke.php workshop/bezahlen.php workshop/bezahlen.js workshop/create-order.php workshop/capture-order.php workshop/paypal-webhook.php \
  workshop/inc/paypal.php workshop/inc/paypal_config.php workshop/inc/invoice.php \
  veranstaltungen/index.html veranstaltungen/veranstaltungen.js veranstaltungen.json; do
  [ -f "$OUT/$required" ] || { echo "Fehlt im Paket: $required" >&2; exit 1; }
done
if find "$OUT" -name 'config.php' | grep -q .; then
  echo "Abbruch: config.php darf nicht ins Paket" >&2; exit 1
fi

# Veranstaltungen: JSON muss gültig sein, sonst bleibt die Seite leer
python3 -c 'import json,sys; d=json.load(open(sys.argv[1], encoding="utf-8")); assert isinstance(d, list)' "$OUT/veranstaltungen.json" \
  || { echo "Abbruch: veranstaltungen.json ist kein gültiges JSON (Liste)" >&2; exit 1; }

find "$OUT" -type d -exec chmod 755 {} +
find "$OUT" -type f -exec chmod 644 {} +

(cd "$OUT" && zip -qrX "$ZIP" .)
echo "Paket: $OUT ($(find "$OUT" -type f | wc -l | tr -d ' ') Dateien, $(du -sh "$OUT" | cut -f1))"
echo "ZIP:   $ZIP ($(du -h "$ZIP" | cut -f1))"
