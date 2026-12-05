# Web-hap

- Hosting: All-Inkl-Webspace, Upload per FTP, Domain happiness-ev.com. DNS bei All-Inkl – MX-Einträge dort nicht ändern.
- GitHub: Repo und Vorschau unter https://sumy68.github.io/Hap-Website/ (noindex nur auf `*.github.io`, gesetzt in `main.js`).

## Upload-Paket

`.deploy/build.sh` erzeugt `deploy/` und `happiness-website.zip` im Repo-Root (nicht versioniert). Das Paket enthält zusätzlich `.deploy/.htaccess` und `.deploy/404.html`.

## Offene Punkte Datenschutz

Betrifft `datenschutz/index.html`. Der sichtbare Text trifft zu diesen Punkten bewusst keine Aussage.

### ALL-INKL.COM (Hosting)

- Auftragsverarbeitungsvertrag abschließen bzw. prüfen und ggf. im Text nennen.

### Formspree (Kontaktformular Startseite)

- Postanschrift der Formspree, Inc. ergänzen; die Privacy Policy nennt keine.
- Auftragsverarbeitungsvertrag prüfen und ggf. im Text nennen.
- Rechtsgrundlage der USA-Übermittlung klären (Data Privacy Framework oder Standardvertragsklauseln) und nennen.
- Speicherdauer bei Formspree ergänzen.

### Forminit, vormals Getform (Mitgliedsantrag)

- Auftragsverarbeitungsvertrag prüfen und ggf. im Text nennen.
- Mögliche Übermittlung ins Vereinigte Königreich klären: Der Anbieter sitzt in London, speichert laut eigenen Angaben aber auf Servern in EU-Regionen (AWS). Prüfen, ob trotzdem Zugriffe oder Übermittlungen aus dem Vereinigten Königreich stattfinden, und ggf. die Rechtsgrundlage nennen.
- Speicherdauer bei Forminit ergänzen.

### PayPal (Workshop-Zahlung)

- Anschrift (22-24 Boulevard Royal, L-2449 Luxemburg) und Garantie für die USA-Übermittlung (Data Privacy Framework bzw. Standardvertragsklauseln) gegen die aktuelle PayPal-Datenschutzerklärung prüfen; die Seite war beim Ergänzen am 05.12.2026 nicht automatisch abrufbar.

## Workshop 25.12.2026 (`/workshop/`)

- Seite `workshop/index.html`, Anmeldung `workshop/anmelden.php` (PHP, All-Inkl), Danke-Seite `workshop/danke.php?id=…&t=…` (signiert, zeigt die E-Mail maskiert aus der Anmeldung; `workshop/danke/` ist nur noch allgemeiner Rückfall).
- Zugangsdaten stehen in `workshop/config.php` (nicht im Repo, Vorlage: `workshop/config.example.php`). Die Datei separat per WebFTP hochladen.
- Anmeldeliste, Zähler, PayPal-Order-Protokoll liegen in `_data/` (per `.htaccess` gesperrt, nicht im Repo). Hochgeladene Dokumente werden nur per Mail verschickt und nicht gespeichert.
- Nummern: interne Anmeldenummer `WS-2026-001 …`, Rechnungen in eigenem Nummernkreis `RE-WS-2026-001 …` (`_data/rechnung-counter.txt`).

### Zahlungsablauf

- **Preis:** Das Anmeldedatum entscheidet (Europe/Berlin), für Überweisung und PayPal: Anmeldung bis einschließlich 13.12.: 139,50 €, ab 14.12.: 155,00 €. Keine Nachforderung.
- **Überweisung (Vorlage A „Rechnung“):** Rechnung sofort bei der Anmeldung (Mail „Ihre Rechnung zum Workshop am 25.12.“ an Teilnehmer, Kopie an den Verein). Rechnungsdatum = Anmeldetag, zahlbar in 14 Tagen ohne Abzug, spätestens 23.12. (`payment_days`, `payment_latest`). Verwendungszweck = Rechnungsnummer.
- **PayPal:** Anmeldebestätigung ohne Rechnung (mit Zahlungslink), dann direkt `workshop/bezahlen.php?id=…&t=…` (signiert mit `link_secret`). `create-order.php` nimmt den Betrag aus der Anmeldung (nie aus dem Browser), `capture-order.php` prüft COMPLETED, Betrag, EUR und Anmeldenummer und bucht die Zahlung: bezahlt am, Transaktions-ID, Rechnungsnummer, Rechnung (Vorlage B „Rechnung – bezahlt“, Rechnungsdatum = Zahlungsdatum, „Betrag dankend erhalten am … per PayPal“) mit Mail „Zahlung erhalten – Ihre Rechnung“ an Teilnehmer + Kopie Verein.
- **Webhook** `workshop/paypal-webhook.php` (Event `PAYMENT.CAPTURE.COMPLETED`, Signatur über verify-webhook-signature): bucht dasselbe, falls der Browser nach der Zahlung geschlossen wurde. Idempotent über Transaktions-ID und Event-ID. Unstimmigkeiten (falscher Betrag, doppelte Zahlung) gehen als Hinweis-Mail an `notify_email`.
- Ist PayPal in der Config nicht vollständig (`paypal.client_id`, `paypal.secret`), wird die Option im Formular ausgeblendet und serverseitig abgelehnt.
- Alter Zahlungslink `zahlen.php` leitet auf `bezahlen.php` weiter.

### Verwaltung

`workshop/admin.php` (Passwort aus der Config): Zahlungsart, Rechnungsnummer, Zahlungsziel, bezahlt am, Rechnung versendet. Überfällige Überweisungen rot, „Erinnerung senden“ (mit Bestätigung, je Person einmal). Bescheinigungen drucken und mailen.

### Testen

- Automatisch (Dry-Run, PayPal gemockt, keine echten Mails): `php tests/workshop/run.php`. Deckt Anmeldung am 13.12. vs. 14.12., Zahlungsziel-Grenze 23.12., PayPal-Zahlung nach dem 13.12. bei Frühbucher-Anmeldung, Danke-Seite, Abbruch, Doppel-Webhook, falschen Betrag, PENDING und Admin-Erinnerung ab.
- Muster-PDFs der beiden Rechnungsvorlagen liegen lokal in `_vorschau/` (nicht im Repo, nicht im Paket).
- Manuell lokal: in einer Kopie `mail_mode => 'log'` (Mails als .eml in `_data/mail-log/`), `paypal.mode => 'mock'` (Test-Button statt PayPal, nur mit `mail_mode log`) und `today_override` setzen, dann `php -d opcache.enable=0 -S 127.0.0.1:8765`.
- Mit PayPal-Sandbox: `paypal.mode => 'sandbox'` und Sandbox-App-Daten eintragen, mit einem Sandbox-Käuferkonto bezahlen.
- Der Startseiten-Hinweis hat `data-show-until="2026-12-25"` und verschwindet ab 26.12.2026 automatisch (`main.js`). Im Menü steht der Workshop unter „Veranstaltungen“.
- Bibliotheken lokal eingebunden: tFPDF 1.34 (FPDF mit Unicode, DejaVu-Schrift) und PHPMailer 7.4.1 in `workshop/lib/`. PHP ab 8.1, curl.

## Veranstaltungen (`/veranstaltungen/`)

Der Menüpunkt „Veranstaltungen“ ist fest. Die Seite liest `veranstaltungen.json` im Seiten-Root und zeigt die Termine sortiert nach Datum. Termine nach `anzeigen_bis` blendet sie automatisch aus (Datum Europe/Berlin). Gibt es keine Termine, erscheint „Aktuell sind keine Veranstaltungen geplant.“ mit Hinweis auf Instagram.

Neue Veranstaltung eintragen: in `veranstaltungen.json` einen weiteren Block in die Liste einfügen (Komma zwischen den Blöcken nicht vergessen):

```json
{
  "titel": "Titel der Veranstaltung",
  "untertitel": "Workshop mit …",
  "datum": "2027-03-14",
  "uhrzeit": "10:00–14:00 Uhr",
  "ort": "HappINess e. V., Münzbergstr. 8, 85049 Ingolstadt",
  "referent": "Name",
  "preis_text": "25 € · Mitglieder 15 €",
  "link": "/neue-seite/",
  "bild": "",
  "anzeigen_bis": "2027-03-14"
}
```

- `datum` und `anzeigen_bis` immer als `JJJJ-MM-TT`. Fehlt `anzeigen_bis`, gilt `datum`.
- `link`: Pfad ab Seiten-Root (z. B. `/workshop/`) oder volle URL. Ohne `link` hat die Karte keinen Button.
- `bild` (optional): Pfad ab Seiten-Root, z. B. `/assets/veranstaltungen/workshop-ingolstadt.jpg` (SEO-sprechender Dateiname). Leer lassen für keine Abbildung.
- Leere Felder (`""`) werden nicht angezeigt.
- Die statische Karte im `<noscript>`-Block und das JSON-LD in `veranstaltungen/index.html` zeigen den Workshop 25.12.2026; bei einem neuen Haupttermin dort mit anpassen.
- `.deploy/build.sh` prüft, ob die Datei gültiges JSON ist. Danach `veranstaltungen.json` per FTP hochladen.
