<?php
/**
 * Rechnung / Buchungsbestätigung und Teilnahmebescheinigung als PDF (tFPDF + DejaVu, Unicode).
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
        $this->SetY(-20);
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

function ws_org_footer(array $cfg): string
{
    $org = $cfg['org'];
    $parts = [
        $org['name'] . ' · ' . $org['street'] . ' · ' . $org['city'],
        'Telefon ' . $org['phone'] . ' · ' . $org['email'] . ' · ' . $org['web'],
    ];
    $legal = array_filter([
        (string) ($org['register'] ?? ''),
        ($org['tax_number'] ?? '') !== '' ? 'Steuernummer ' . $org['tax_number'] : '',
    ]);
    if ($legal) {
        $parts[] = implode(' · ', $legal);
    }
    return implode("\n", $parts);
}

/** Dokumenttitel: ohne Steuernummer keine "Rechnung". */
function ws_invoice_title(array $cfg): string
{
    return trim((string) ($cfg['org']['tax_number'] ?? '')) === '' ? 'Buchungsbestätigung' : 'Rechnung';
}

/** @return string PDF-Binärdaten */
function ws_invoice_pdf(array $cfg, array $row): string
{
    $event = $cfg['event'];
    $org = $cfg['org'];
    $bank = $cfg['bank'];
    $title = ws_invoice_title($cfg);
    $amount = (float) $row['betrag'];
    $date = ws_date_de($row['angemeldet_am']);

    $pdf = new WsPdf();
    $pdf->SetTitle($title . ' ' . $row['nr']);
    $pdf->SetAuthor($org['name']);
    $pdf->footerText = ws_org_footer($cfg);
    $pdf->AddPage();

    $pdf->colorBar(0, 0, 210, 2.2);
    $pdf->Image(ws_pdf_logo(), 150, 14, 38);

    // Absenderzeile + Empfänger
    $pdf->SetXY(22, 50);
    $pdf->SetFont('DejaVu', '', 7.5);
    $pdf->color('muted');
    $pdf->Cell(0, 4, $org['name'] . ' · ' . $org['street'] . ' · ' . $org['city'], 0, 1);
    $pdf->Ln(2);
    $pdf->SetFont('DejaVu', '', 10.5);
    $pdf->color('ink');
    $pdf->MultiCell(90, 5.2, $row['vorname'] . ' ' . $row['nachname'] . "\n" . $row['strasse'] . "\n" . $row['plz_ort'], 0, 'L');

    // Metadaten rechts
    $meta = [
        ['Nummer', $row['nr']],
        ['Datum', $date],
        ['Leistungsdatum', ws_date_de($event['date'])],
    ];
    $y = 56;
    foreach ($meta as [$label, $value]) {
        $pdf->SetXY(122, $y);
        $pdf->SetFont('DejaVu', '', 9);
        $pdf->color('muted');
        $pdf->Cell(30, 5, $label, 0, 0);
        $pdf->SetFont('DejaVu', 'B', 9);
        $pdf->color('ink');
        $pdf->Cell(36, 5, $value, 0, 0, 'R');
        $y += 6;
    }

    // Titel
    $pdf->SetXY(22, 100);
    $pdf->SetFont('DejaVu', 'B', 18);
    $pdf->color('ink');
    $pdf->Cell(0, 9, $title, 0, 1);
    $pdf->SetFont('DejaVu', '', 10);
    $pdf->color('muted');
    $intro = $title === 'Rechnung'
        ? 'Vielen Dank für deine Anmeldung. Wir berechnen dir folgende Leistung:'
        : 'Vielen Dank für deine Anmeldung. Hiermit bestätigen wir deine Buchung:';
    $pdf->MultiCell(0, 5.2, $intro, 0, 'L');
    $pdf->Ln(5);

    // Tabelle
    $pdf->color('line', 'draw');
    $pdf->SetFont('DejaVu', 'B', 9);
    $pdf->color('muted');
    $pdf->Cell(12, 7, 'Pos.', 'B', 0);
    $pdf->Cell(118, 7, 'Leistung', 'B', 0);
    $pdf->Cell(36, 7, 'Betrag', 'B', 1, 'R');

    $pdf->Ln(2);
    $startY = $pdf->GetY();
    $pdf->SetFont('DejaVu', '', 10);
    $pdf->color('ink');
    $pdf->Cell(12, 5.5, '1', 0, 0);
    $pdf->SetFont('DejaVu', 'B', 10);
    $pdf->MultiCell(118, 5.5, 'Teilnahme Workshop „' . $event['title'] . '“ am ' . ws_date_de($event['date']), 0, 'L');
    $pdf->SetX(34);
    $pdf->SetFont('DejaVu', '', 9);
    $pdf->color('muted');
    $pdf->MultiCell(118, 4.8,
        $event['time_from'] . '–' . $event['time_to'] . ' Uhr · Referent: ' . $event['speaker'] . "\n"
        . 'Ort: ' . $event['venue'] . "\n"
        . ($row['tarif'] === 'frueh'
            ? 'Frühbucherpreis: 10 % Rabatt bei Anmeldung und Zahlung bis ' . ws_date_de($cfg['early_bird_until'])
            : 'Regulärer Preis'),
        0, 'L');
    $endY = $pdf->GetY();
    $pdf->SetXY(152, $startY);
    $pdf->SetFont('DejaVu', '', 10);
    $pdf->color('ink');
    $pdf->Cell(36, 5.5, ws_money($amount), 0, 0, 'R');
    $pdf->SetY($endY + 3);
    $pdf->Line(22, $pdf->GetY(), 188, $pdf->GetY());
    $pdf->Ln(3);

    $pdf->SetFont('DejaVu', 'B', 11);
    $pdf->Cell(130, 7, 'Gesamtbetrag', 0, 0);
    $pdf->Cell(36, 7, ws_money($amount), 0, 1, 'R');

    $taxNote = trim((string) ($org['tax_note'] ?? ''));
    if ($taxNote !== '') {
        $pdf->SetFont('DejaVu', '', 8.5);
        $pdf->color('muted');
        $pdf->MultiCell(0, 4.5, $taxNote, 0, 'L');
    }

    // Zahlung
    $pdf->Ln(8);
    $pdf->SetFont('DejaVu', 'B', 10.5);
    $pdf->color('ink');
    $pdf->Cell(0, 6, ws_payment_terms($cfg, $row), 0, 1);
    if ($row['tarif'] === 'frueh') {
        // Deutlicher Hinweis: Rabatt nur bei Zahlungseingang bis zum Stichtag
        $pdf->Ln(1);
        $boxY = $pdf->GetY();
        $pdf->color('berry', 'fill');
        $pdf->Rect(22, $boxY, 1.4, 11, 'F');
        $pdf->SetXY(26, $boxY + 0.6);
        $pdf->SetFont('DejaVu', 'B', 9);
        $pdf->color('ink');
        $pdf->MultiCell(162, 4.9, ws_early_bird_notice($cfg), 0, 'L');
        $pdf->SetY(max($pdf->GetY(), $boxY + 11) + 2);
        $pdf->SetFont('DejaVu', '', 9.5);
    }
    $pdf->SetFont('DejaVu', '', 9.5);
    $pdf->Ln(1);
    $lines = [
        ['Kontoinhaber', $bank['holder']],
        ['IBAN', $bank['iban']],
        ['BIC', $bank['bic']],
        ['Bank', $bank['name']],
        ['Verwendungszweck', $row['nr']],
    ];
    foreach ($lines as [$label, $value]) {
        $pdf->color('muted');
        $pdf->Cell(38, 5.4, $label, 0, 0);
        $pdf->color('ink');
        $pdf->Cell(0, 5.4, $value, 0, 1);
    }
    $pdf->Ln(2);
    $pdf->color('muted');
    $pdf->SetFont('DejaVu', '', 9);
    $pdf->MultiCell(0, 4.8,
        'Alternativ per PayPal an ' . $cfg['paypal_email'] . ' (Link in der Bestätigungsmail). '
        . 'Dein Platz ist nach Zahlungseingang fest reserviert.', 0, 'L');

    $pdf->Ln(5);
    $pdf->SetFont('DejaVu', 'B', 9);
    $pdf->color('ink');
    $pdf->Cell(0, 5, 'Stornobedingungen', 0, 1);
    $pdf->SetFont('DejaVu', '', 8.5);
    $pdf->color('muted');
    $pdf->MultiCell(0, 4.5,
        'Bis einschließlich 15.12.2026 kostenfrei, vom 16.12. bis 23.12.2026 50 %, ab 24.12.2026 100 % der Teilnahmegebühr. '
        . 'Stornierung schriftlich per E-Mail an ' . $cfg['cancel_email'] . '. Es gelten die Bedingungen der Teilnahmevereinbarung.',
        0, 'L');

    return $pdf->Output('S');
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
