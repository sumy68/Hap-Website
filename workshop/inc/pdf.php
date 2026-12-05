<?php
/**
 * Rechnungen (Vorlage A Überweisung, Vorlage B PayPal bezahlt) und Teilnahmebescheinigung als PDF (tFPDF + DejaVu, Unicode).
 */
declare(strict_types=1);

require_once WS_ROOT . '/lib/tfpdf/tfpdf.php';
require_once WS_ROOT . '/lib/tfpdf/font/unifont/ttfonts.php';

/** Farben aus dem Logo */
const WS_COLORS = [
    'red'   => [205, 56, 42],
    'berry' => [170, 65, 108],
    'teal'  => [7, 122, 129],
    'green' => [98, 135, 65],
    'ink'   => [24, 24, 30],
    'muted' => [105, 105, 115],
    'line'  => [215, 215, 222],
];

final class WsPdf extends tFPDF
{
    public string $footerText = '';

    public function __construct()
    {
        parent::__construct('P', 'mm', 'A4');
        $this->AddFont('DejaVu', '', 'DejaVuSans.ttf', true);
        $this->AddFont('DejaVu', 'B', 'DejaVuSans-Bold.ttf', true);
        $this->AddFont('DejaVuLight', '', 'DejaVuSans-ExtraLight.ttf', true);
        $this->SetAutoPageBreak(true, 28);
        $this->SetMargins(22, 20, 22);
        $this->SetCreator('HappINess e. V.');
    }

    public function color(string $name, string $what = 'text'): void
    {
        [$r, $g, $b] = WS_COLORS[$name];
        match ($what) {
            'fill' => $this->SetFillColor($r, $g, $b),
            'draw' => $this->SetDrawColor($r, $g, $b),
            default => $this->SetTextColor($r, $g, $b),
        };
    }

    /** Vier Farbstreifen in Logo-Farben */
    public function colorBar(float $x, float $y, float $w, float $h): void
    {
        $part = $w / 4;
        foreach (['red', 'berry', 'teal', 'green'] as $i => $c) {
            $this->color($c, 'fill');
            $this->Rect($x + $i * $part, $y, $part, $h, 'F');
        }
    }

    public function Footer(): void
    {
        if ($this->footerText === '') {
            return;
        }
        $lines = substr_count($this->footerText, "\n") + 1;
        $this->SetY(-(10 + $lines * 3.8));
        $this->color('line', 'draw');
        $this->Line(22, $this->GetY(), 188, $this->GetY());
        $this->Ln(2);
        $this->SetFont('DejaVu', '', 7.5);
        $this->color('muted');
        $this->MultiCell(0, 3.8, $this->footerText, 0, 'C');
    }
}

function ws_pdf_logo(): string
{
    // Logo mit rein weißem Hintergrund (Original-JPG hat leichten Grauschleier)
    $print = WS_ROOT . '/lib/logo-druck.jpg';
    return is_file($print) ? $print : WS_ROOT . '/../assets/logo.jpg';
}

/** Geschützte Leerzeichen: Telefonnummern, IBAN, PLZ + Ort und Beträge brechen im PDF nie um. */
function ws_pdf_nb(string $value): string
{
    return str_replace(' ', "\u{00A0}", $value);
}

/** Fußzeile: Vereinsdaten, Kontakt, Register/Steuernummer, Bankverbindung */
function ws_org_footer(array $cfg, bool $withBank = true): string
{
    $org = $cfg['org'];
    $bank = $cfg['bank'] ?? [];
    $parts = [
        $org['name'] . ' · ' . $org['street'] . ' · ' . ws_pdf_nb($org['city']),
        'Telefon ' . ws_pdf_nb($org['phone']) . ' · Mobil ' . ws_pdf_nb((string) ($org['mobile'] ?? '')) . ' · ' . $org['email'] . ' · ' . $org['web'],
    ];
    $legal = array_filter([
        (string) ($org['register'] ?? ''),
        ws_tax_number($cfg) !== '' ? 'Steuernummer ' . ws_pdf_nb(ws_tax_number($cfg)) : '',
    ]);
    if ($legal) {
        $parts[] = implode(' · ', $legal);
    }
    if ($withBank && ($bank['iban'] ?? '') !== '') {
        $parts[] = 'Bankverbindung: ' . $bank['name'] . ' · IBAN ' . ws_pdf_nb($bank['iban']) . ' · BIC ' . $bank['bic'];
    }
    return implode("\n", $parts);
}

/** Steuernummer aus der Config (leer/TODO = nicht gesetzt) */
function ws_tax_number(array $cfg): string
{
    $v = trim((string) ($cfg['org']['tax_number'] ?? ''));
    return str_starts_with($v, 'TODO') ? '' : $v;
}

function ws_tax_note(array $cfg): string
{
    $v = trim((string) ($cfg['org']['tax_note'] ?? ''));
    return str_starts_with($v, 'TODO') ? '' : $v;
}

/** Rechnung lautet auf "bezahlt" (Vorlage B): PayPal-Zahlung mit Transaktions-ID */
function ws_invoice_is_paid_template(array $row): bool
{
    return $row['zahlungsart'] === WS_PAY_PAYPAL && ws_is_paid($row) && $row['transaktion_id'] !== '';
}

/** Dokumenttitel: "Rechnung" (Überweisung) bzw. "Rechnung – bezahlt" (PayPal) */
function ws_invoice_title(array $row): string
{
    return ws_invoice_is_paid_template($row) ? 'Rechnung – bezahlt' : 'Rechnung';
}

/** Positionstext, z. B. Teilnahme Workshop „…“ mit …, 25.12.2026, 11–17 Uhr, Ingolstadt */
function ws_invoice_position(array $cfg): string
{
    $e = $cfg['event'];
    $short = static fn(string $t): string => preg_replace('/:00$/', '', $t);
    $city = (string) ($e['city'] ?? preg_replace('/^\d{5}\s*/', '', (string) $cfg['org']['city']));
    return 'Teilnahme Workshop „' . $e['title'] . '“ mit ' . $e['speaker'] . ', ' . ws_date_de($e['date']) . ', '
        . $short($e['time_from']) . '–' . $short($e['time_to']) . ' Uhr, ' . $city;
}

/**
 * Rechnung als PDF, zwei Vorlagen mit gleichem Grundlayout:
 * A (Überweisung): Rechnungsdatum = Anmeldetag, "Zahlbar bis … ohne Abzug", Bankverbindung, Verwendungszweck = Rechnungsnummer.
 * B (PayPal):      Rechnungsdatum = Zahlungstag, "Betrag dankend erhalten am … per PayPal", Transaktions-ID, keine Zahlungsaufforderung.
 * @return string PDF-Binärdaten
 */
function ws_invoice_pdf(array $cfg, array $row): string
{
    $event = $cfg['event'];
    $org = $cfg['org'];
    $paid = ws_invoice_is_paid_template($row);
    $invoiceNr = $row['rechnung_nr'] !== '' ? $row['rechnung_nr'] : $row['nr'];
    $invoiceDate = ws_date_de($row['rechnung_datum'] !== '' ? $row['rechnung_datum'] : ($paid ? $row['bezahlt_am'] : $row['angemeldet_am']));
    $title = ws_invoice_title($row);

    $pdf = new WsPdf();
    $pdf->SetTitle($title . ' ' . $invoiceNr);
    $pdf->SetAuthor($org['name']);
    $pdf->footerText = ws_org_footer($cfg);
    $pdf->AddPage();

    $pdf->colorBar(0, 0, 210, 1.6);
    ws_pdf_letterhead($pdf, $cfg, $row);

    // Rechnungsdaten rechts
    $meta = [
        ['Rechnungsnummer', $invoiceNr],
        ['Rechnungsdatum', $invoiceDate],
        ['Anmeldenummer', $row['nr']],
        ['Leistungsdatum', ws_date_de($event['date'])],
    ];
    if (ws_tax_number($cfg) !== '') {
        $meta[] = ['Steuernummer', ws_pdf_nb(ws_tax_number($cfg))];
    }
    $y = 78;
    foreach ($meta as [$label, $value]) {
        $pdf->SetXY(122, $y);
        $pdf->SetFont('DejaVu', '', 8.5);
        $pdf->color('muted');
        $pdf->Cell(30, 5, $label, 0, 0);
        $pdf->SetFont('DejaVu', $label === 'Rechnungsnummer' ? 'B' : '', 8.5);
        $pdf->color('ink');
        $pdf->Cell(36, 5, $value, 0, 0, 'R');
        $y += 5.2;
    }

    // Titel
    $pdf->SetXY(22, 80);
    $pdf->SetFont('DejaVu', 'B', 17);
    $pdf->color('ink');
    $pdf->Cell(95, 9, $title, 0, 1);
    $pdf->SetY(max($pdf->GetY(), $y) + 5);
    $pdf->SetFont('DejaVu', '', 10);
    $pdf->MultiCell(0, 5.2, 'Guten Tag ' . trim($row['vorname'] . ' ' . $row['nachname']) . ',' . "\n"
        . ($paid
            ? 'vielen Dank für Ihre Anmeldung und Ihre Zahlung. Wir berechnen Ihnen folgende Leistung:'
            : 'vielen Dank für Ihre Anmeldung. Wir berechnen Ihnen folgende Leistung:'), 0, 'L');
    $pdf->Ln(4);

    ws_pdf_items($pdf, $cfg, $row);

    $pdf->Ln(5);
    if ($paid) {
        ws_pdf_paid_note($pdf, $row);
    } else {
        ws_pdf_transfer_block($pdf, $cfg, $row, $invoiceNr);
    }

    $pdf->Ln(4);
    $pdf->SetFont('DejaVu', 'B', 8.5);
    $pdf->color('ink');
    $pdf->Cell(0, 4.8, 'Stornobedingungen', 0, 1);
    $pdf->SetFont('DejaVu', '', 8.5);
    $pdf->color('muted');
    $pdf->MultiCell(0, 4.4,
        'Bis einschließlich 15.12.2026 kostenfrei, vom 16.12. bis 23.12.2026 50 %, ab 24.12.2026 100 % der Teilnahmegebühr. '
        . 'Stornierung schriftlich per E-Mail an ' . $cfg['cancel_email'] . '. Es gelten die Bedingungen der Teilnahmevereinbarung.',
        0, 'L');

    return $pdf->Output('S');
}

/** Briefkopf: Logo und Absender rechts, Empfänger im Adressfeld links */
function ws_pdf_letterhead(WsPdf $pdf, array $cfg, array $row): void
{
    $org = $cfg['org'];
    $pdf->Image(ws_pdf_logo(), 154, 12, 34);

    $sender = [
        [$org['name'], 'B'],
        [$org['street'], ''],
        [ws_pdf_nb($org['city']), ''],
        ['Telefon ' . ws_pdf_nb($org['phone']), ''],
    ];
    if (($org['mobile'] ?? '') !== '') {
        $sender[] = ['Mobil ' . ws_pdf_nb($org['mobile']), ''];
    }
    $sender[] = [$org['email'], ''];
    $sender[] = [$org['web'], ''];
    $y = 42;
    foreach ($sender as [$line, $style]) {
        $pdf->SetXY(122, $y);
        $pdf->SetFont('DejaVu', $style, 8.5);
        $pdf->color($style === 'B' ? 'ink' : 'muted');
        $pdf->Cell(66, 4.3, $line, 0, 0, 'R');
        $y += 4.3;
    }

    // Adressfeld (Fensterumschlag DIN 5008: links 20 mm, oben 45 mm)
    $pdf->SetXY(22, 47);
    $pdf->SetFont('DejaVu', '', 7);
    $pdf->color('muted');
    $pdf->Cell(90, 4, $org['name'] . ' · ' . $org['street'] . ' · ' . ws_pdf_nb($org['city']), 0, 1);
    $pdf->color('line', 'draw');
    $pdf->Line(22, 51.2, 100, 51.2);
    $pdf->SetXY(22, 54);
    $pdf->SetFont('DejaVu', '', 10.5);
    $pdf->color('ink');
    $pdf->MultiCell(90, 5.2, trim($row['vorname'] . ' ' . $row['nachname']) . "\n" . $row['strasse'] . "\n" . ws_pdf_nb($row['plz_ort']), 0, 'L');
}

/** Positionstabelle mit Einzelpreis und Gesamtbetrag */
function ws_pdf_items(WsPdf $pdf, array $cfg, array $row): void
{
    $amount = (float) $row['betrag'];
    $pdf->color('line', 'draw');
    $pdf->SetFont('DejaVu', 'B', 8.5);
    $pdf->color('muted');
    $pdf->Cell(10, 7, 'Pos.', 'B', 0);
    $pdf->Cell(96, 7, 'Leistung', 'B', 0);
    $pdf->Cell(14, 7, 'Menge', 'B', 0, 'C');
    $pdf->Cell(23, 7, 'Einzelpreis', 'B', 0, 'R');
    $pdf->Cell(23, 7, 'Gesamt', 'B', 1, 'R');

    $pdf->Ln(2.5);
    $startY = $pdf->GetY();
    $pdf->SetFont('DejaVu', '', 9.5);
    $pdf->color('ink');
    $pdf->Cell(10, 5.2, '1', 0, 0);
    $pdf->MultiCell(94, 5.2, ws_invoice_position($cfg), 0, 'L');
    $pdf->SetX(32);
    $pdf->SetFont('DejaVu', '', 8.5);
    $pdf->color('muted');
    $pdf->MultiCell(94, 4.6, $row['tarif'] === 'frueh'
        ? 'Frühbucherpreis (10 % Rabatt bei Anmeldung bis ' . ws_date_de((string) $cfg['early_bird_until']) . ')'
        : 'Regulärer Preis', 0, 'L');
    $endY = $pdf->GetY();
    $pdf->SetXY(128, $startY);
    $pdf->SetFont('DejaVu', '', 9.5);
    $pdf->color('ink');
    $pdf->Cell(14, 5.2, '1', 0, 0, 'C');
    $pdf->Cell(23, 5.2, ws_money($amount), 0, 0, 'R');
    $pdf->Cell(23, 5.2, ws_money($amount), 0, 0, 'R');
    $pdf->SetY($endY + 3);
    $pdf->color('line', 'draw');
    $pdf->Line(22, $pdf->GetY(), 188, $pdf->GetY());
    $pdf->Ln(2.5);

    $pdf->SetFont('DejaVu', 'B', 11);
    $pdf->color('ink');
    $pdf->Cell(143, 7, 'Gesamtbetrag', 0, 0);
    $pdf->Cell(23, 7, ws_money($amount), 0, 1, 'R');

    $taxNote = ws_tax_note($cfg);
    if ($taxNote !== '') {
        $pdf->Ln(1);
        $pdf->SetFont('DejaVu', '', 8.5);
        $pdf->color('muted');
        $pdf->MultiCell(0, 4.4, $taxNote, 0, 'L');
    }
}

/** Vorlage B: Vermerk "Betrag dankend erhalten" mit Transaktions-ID */
function ws_pdf_paid_note(WsPdf $pdf, array $row): void
{
    $boxY = $pdf->GetY();
    $height = 17;
    $pdf->SetFillColor(243, 247, 239);
    $pdf->Rect(22, $boxY, 166, $height, 'F');
    $pdf->color('green', 'fill');
    $pdf->Rect(22, $boxY, 1.4, $height, 'F');
    $pdf->SetXY(28, $boxY + 3);
    $pdf->SetFont('DejaVu', 'B', 11);
    $pdf->color('ink');
    $pdf->Cell(0, 5.5, 'Betrag dankend erhalten am ' . ws_date_de($row['bezahlt_am']) . ' per PayPal', 0, 1);
    $pdf->SetX(28);
    $pdf->SetFont('DejaVu', '', 9);
    $pdf->color('muted');
    $pdf->Cell(0, 5, 'Transaktions-ID: ' . $row['transaktion_id'] . ' · Die Rechnung ist vollständig beglichen.', 0, 1);
    $pdf->SetY($boxY + $height);
}

/** Vorlage A: Zahlungsziel und gut sichtbarer Überweisungsblock */
function ws_pdf_transfer_block(WsPdf $pdf, array $cfg, array $row, string $invoiceNr): void
{
    $bank = $cfg['bank'];
    $pdf->SetFont('DejaVu', 'B', 10.5);
    $pdf->color('ink');
    $pdf->Cell(0, 6, $row['zahlungsziel'] !== ''
        ? 'Zahlbar bis ' . ws_date_de($row['zahlungsziel']) . ' ohne Abzug.'
        : 'Zahlbar sofort ohne Abzug.', 0, 1);
    $pdf->Ln(2);

    $lines = [
        ['Kontoinhaber', $bank['holder']],
        ['IBAN', ws_pdf_nb($bank['iban'])],
        ['BIC', $bank['bic']],
        ['Bank', $bank['name']],
        ['Betrag', ws_money((float) $row['betrag'])],
        ['Verwendungszweck', $invoiceNr],
    ];
    $boxY = $pdf->GetY();
    $height = 10 + count($lines) * 5.3 + 3;
    $pdf->SetFillColor(240, 247, 247);
    $pdf->Rect(22, $boxY, 166, $height, 'F');
    $pdf->color('teal', 'fill');
    $pdf->Rect(22, $boxY, 1.4, $height, 'F');
    $pdf->SetXY(28, $boxY + 3);
    $pdf->SetFont('DejaVu', 'B', 10.5);
    $pdf->color('ink');
    $pdf->Cell(0, 6, 'Bitte überweisen Sie den Betrag an:', 0, 1);
    $pdf->Ln(1);
    foreach ($lines as [$label, $value]) {
        $strong = in_array($label, ['IBAN', 'Verwendungszweck', 'Betrag'], true);
        $pdf->SetX(28);
        $pdf->SetFont('DejaVu', '', 9.5);
        $pdf->color('muted');
        $pdf->Cell(38, 5.3, $label, 0, 0);
        $pdf->SetFont('DejaVu', $strong ? 'B' : '', 9.5);
        $pdf->color('ink');
        $pdf->Cell(0, 5.3, $value, 0, 1);
    }
    $pdf->SetY($boxY + $height + 2);
    $pdf->SetFont('DejaVu', '', 8.5);
    $pdf->color('muted');
    $pdf->MultiCell(0, 4.4, 'Bitte geben Sie als Verwendungszweck nur die Rechnungsnummer an. Ihr Platz ist nach Zahlungseingang fest reserviert.', 0, 'L');
}

/**
 * Teilnahmebescheinigungen, eine A4-Seite pro Person.
 * @param list<array<string,string>> $rows
 */
function ws_certificates_pdf(array $cfg, array $rows): string
{
    $event = $cfg['event'];
    $org = $cfg['org'];

    $pdf = new WsPdf();
    $pdf->SetAutoPageBreak(false);
    $pdf->SetTitle('Katılım Belgesi / Teilnahmebescheinigung');
    $pdf->SetAuthor($org['name']);

    foreach ($rows as $row) {
        $pdf->AddPage();
        $name = trim($row['vorname'] . ' ' . $row['nachname']);

        // Rahmen
        $pdf->color('line', 'draw');
        $pdf->SetLineWidth(0.3);
        $pdf->Rect(12, 12, 186, 273);
        $pdf->colorBar(12, 12, 186, 2.5);

        $pdf->Image(ws_pdf_logo(), 82, 26, 46);

        $pdf->SetY(68);
        $pdf->SetFont('DejaVu', 'B', 26);
        $pdf->color('ink');
        $pdf->Cell(0, 12, 'Katılım Belgesi', 0, 1, 'C');
        $pdf->SetFont('DejaVuLight', '', 17);
        $pdf->color('muted');
        $pdf->Cell(0, 9, 'Teilnahmebescheinigung', 0, 1, 'C');

        $pdf->Ln(14);
        $pdf->SetFont('DejaVu', '', 11);
        $pdf->Cell(0, 6, 'Hiermit bestätigen wir, dass', 0, 1, 'C');
        $pdf->Ln(5);
        $pdf->SetFont('DejaVu', 'B', 22);
        $pdf->color('ink');
        $size = 22;
        while ($pdf->GetStringWidth($name) > 160 && $size > 12) {
            $size--;
            $pdf->SetFontSize($size);
        }
        $pdf->Cell(0, 11, $name, 0, 1, 'C');
        $pdf->color('berry', 'draw');
        $pdf->SetLineWidth(0.6);
        $pdf->Line(75, $pdf->GetY() + 2, 135, $pdf->GetY() + 2);
        $pdf->SetLineWidth(0.3);

        $pdf->Ln(9);
        $pdf->SetFont('DejaVu', '', 11);
        $pdf->color('muted');
        $pdf->Cell(0, 6, 'am Workshop', 0, 1, 'C');
        $pdf->Ln(2);
        $pdf->SetFont('DejaVu', 'B', 16);
        $pdf->color('teal');
        $pdf->Cell(0, 9, '„' . $event['title'] . '“', 0, 1, 'C');
        $pdf->SetFont('DejaVu', '', 11);
        $pdf->color('muted');
        $pdf->Cell(0, 6, 'mit ' . $event['speaker'] . ' (' . $event['speaker_role'] . ')', 0, 1, 'C');
        $pdf->Cell(0, 6, 'teilgenommen hat.', 0, 1, 'C');

        // Eckdaten
        $pdf->Ln(10);
        $details = [
            ['Datum', ws_date_de($event['date'])],
            ['Uhrzeit', $event['time_from'] . '–' . $event['time_to'] . ' Uhr (' . $event['hours'] . ' Stunden)'],
            ['Ort', $event['venue']],
        ];
        foreach ($details as [$label, $value]) {
            $pdf->SetX(40);
            $pdf->SetFont('DejaVu', 'B', 9.5);
            $pdf->color('ink');
            $pdf->Cell(26, 6, $label, 0, 0);
            $pdf->SetFont('DejaVu', '', 9.5);
            $pdf->color('muted');
            $pdf->Cell(104, 6, $value, 0, 1);
        }

        $pdf->Ln(4);
        $pdf->SetX(40);
        $pdf->SetFont('DejaVu', 'B', 9.5);
        $pdf->color('ink');
        $pdf->Cell(26, 6, 'Inhalte', 0, 0);
        $pdf->SetFont('DejaVu', '', 9.5);
        $pdf->color('muted');
        $pdf->MultiCell(104, 5.5, implode("\n", $event['topics']), 0, 'L');

        // Ort, Datum + Unterschriften
        $pdf->SetY(236);
        $pdf->SetFont('DejaVu', '', 10);
        $pdf->color('ink');
        $pdf->Cell(0, 6, 'Ingolstadt, ' . ws_date_de($event['date']), 0, 1, 'C');

        $lineY = 262;
        $pdf->color('muted', 'draw');
        $pdf->Line(30, $lineY, 95, $lineY);
        $pdf->Line(115, $lineY, 180, $lineY);
        $pdf->SetFont('DejaVu', '', 9);
        $pdf->color('muted');
        $pdf->SetXY(30, $lineY + 1.5);
        $pdf->Cell(65, 5, $event['speaker'] . ', Referent', 0, 0, 'C');
        $pdf->SetXY(115, $lineY + 1.5);
        $pdf->Cell(65, 5, $org['name'], 0, 0, 'C');
    }

    return $pdf->Output('S');
}
