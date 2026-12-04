<?php
/**
 * Mail-Inhalte: Anmeldebestätigung, Rechnung (Überweisung / bezahlt per PayPal),
 * Zahlungserinnerung, Nachforderung, Meldung an den Verein, Bescheinigung.
 */
declare(strict_types=1);

/** Rahmen für HTML-Mails (Tabellenlayout, Inline-Styles) */
function ws_mail_layout(string $inner): string
{
    $bar = '';
    foreach (['#cd382a', '#aa416c', '#077a81', '#628741'] as $c) {
        $bar .= '<td style="height:4px;background:' . $c . ';font-size:0;line-height:0;">&nbsp;</td>';
    }
    return '<!doctype html><html lang="de"><head><meta charset="utf-8"></head>'
        . '<body style="margin:0;padding:0;background:#f5f5f7;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f5f5f7;padding:24px 0;"><tr><td align="center">'
        . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:14px;overflow:hidden;font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;color:#18181e;font-size:15px;line-height:1.6;">'
        . '<tr>' . $bar . '</tr>'
        . '<tr><td colspan="4" style="padding:28px 30px 30px;">' . $inner . '</td></tr>'
        . '</table></td></tr></table></body></html>';
}

/** @param list<array{0:string,1:string}> $rows */
function ws_mail_table(array $rows): string
{
    $html = '<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;border-collapse:collapse;margin:8px 0 18px;">';
    foreach ($rows as [$label, $value]) {
        $html .= '<tr><td style="padding:6px 12px 6px 0;color:#69697a;vertical-align:top;white-space:nowrap;">' . h($label) . '</td>'
            . '<td style="padding:6px 0;vertical-align:top;">' . $value . '</td></tr>';
    }
    return $html . '</table>';
}

function ws_nowrap(string $value): string
{
    return '<span style="white-space:nowrap;">' . h($value) . '</span>';
}

function ws_mail_p(string $html, string $style = ''): string
{
    return '<p style="margin:0 0 14px;' . $style . '">' . $html . '</p>';
}

/** Hervorgehobener Hinweis (Rand in Logo-Farbe) */
function ws_mail_notice(string $text): string
{
    return '<p style="margin:0 0 16px;padding:12px 14px;border-left:4px solid #aa416c;background:#faf3f6;font-weight:700;">' . h($text) . '</p>';
}

function ws_mail_button(string $url, string $label): string
{
    return '<p style="margin:0 0 18px;"><a href="' . h($url) . '" style="display:inline-block;background:#077a81;color:#ffffff;text-decoration:none;font-weight:700;padding:12px 22px;border-radius:999px;">'
        . h($label) . '</a></p>';
}

/** Bankverbindung, Verwendungszweck = Rechnungsnummer */
function ws_mail_bank_html(array $cfg, string $amount, string $reference): string
{
    $bank = $cfg['bank'];
    return ws_mail_table([
        ['Betrag', '<strong>' . ws_nowrap($amount) . '</strong>'],
        ['Kontoinhaber', h($bank['holder'])],
        ['IBAN', ws_nowrap($bank['iban'])],
        ['BIC', ws_nowrap($bank['bic'])],
        ['Bank', h($bank['name'])],
        ['Verwendungszweck', '<strong>' . h($reference) . '</strong>'],
    ]);
}

function ws_mail_bank_text(array $cfg, string $amount, string $reference): string
{
    $bank = $cfg['bank'];
    return "Betrag: {$amount}\nKontoinhaber: {$bank['holder']}\nIBAN: {$bank['iban']}\nBIC: {$bank['bic']}\nBank: {$bank['name']}\nVerwendungszweck: {$reference}\n\n";
}

function ws_mail_footer_html(array $cfg): string
{
    return '<p style="margin:0;color:#69697a;font-size:13px;">HappINess e. V., Münzbergstr. 8, ' . ws_nowrap('85049 Ingolstadt') . '<br>'
        . 'Telefon ' . ws_nowrap($cfg['org']['phone']) . ' · Mobil ' . ws_nowrap($cfg['org']['mobile']) . ' · ' . ws_nowrap($cfg['org']['email']) . '</p>';
}

function ws_mail_footer_text(array $cfg): string
{
    return "HappINess e. V., Münzbergstr. 8, 85049 Ingolstadt\nTelefon {$cfg['org']['phone']} · Mobil {$cfg['org']['mobile']} · {$cfg['org']['email']}\n";
}

function ws_mail_storno_html(array $cfg): string
{
    return '<p style="margin:0 0 6px;font-weight:700;">Stornobedingungen</p>'
        . '<p style="margin:0 0 14px;color:#4a4a55;font-size:14px;">Bis einschließlich 15.12.2026 kostenfrei, 16.–23.12.2026: 50 %, ab 24.12.2026: 100 % der Teilnahmegebühr. '
        . 'Stornierung bitte per E-Mail an <a href="mailto:' . h($cfg['cancel_email']) . '" style="color:#077a81;">' . h($cfg['cancel_email']) . '</a>.</p>';
}

function ws_mail_storno_text(array $cfg): string
{
    return "Stornobedingungen: bis einschließlich 15.12.2026 kostenfrei, 16.–23.12.2026: 50 %, ab 24.12.2026: 100 % der Teilnahmegebühr. "
        . "Stornierung bitte per E-Mail an {$cfg['cancel_email']}.\n\n";
}

function ws_mail_closing_html(array $cfg, string $greeting = 'Wir freuen uns auf dich!'): string
{
    return '<p style="margin:0 0 4px;">' . h($greeting) . '</p><p style="margin:0 0 18px;">Dein Team von HappINess e. V.</p>' . ws_mail_footer_html($cfg);
}

function ws_mail_closing_text(array $cfg, string $greeting = 'Wir freuen uns auf dich!'): string
{
    return "{$greeting}\nDein Team von HappINess e. V.\n\n" . ws_mail_footer_text($cfg);
}

function ws_event_term(array $cfg): string
{
    $e = $cfg['event'];
    return ws_date_de($e['date']) . ', ' . $e['time_from'] . '–' . $e['time_to'] . ' Uhr';
}

/**
 * Überweisung: Anmeldebestätigung mit Rechnung im Anhang, Zahlungsziel und Bankverbindung.
 * @return array{subject:string, html:string, text:string}
 */
function ws_mail_invoice_transfer(array $cfg, array $row): array
{
    $e = $cfg['event'];
    $amount = ws_money((float) $row['betrag']);
    $due = ws_date_de($row['zahlungsziel']);
    $early = ws_invoice_is_early($cfg, $row);
    $notice = $early ? ws_early_bird_notice($cfg) : '';

    $html = ws_mail_p('Hallo ' . h($row['vorname']) . ',')
        . ws_mail_p('vielen Dank für deine Anmeldung zum Workshop <strong>„' . h($e['title']) . '“</strong> mit ' . h($e['speaker']) . '. '
            . 'Deine Rechnung findest du im Anhang.')
        . ws_mail_table([
            ['Rechnungsnummer', '<strong>' . h($row['rechnung_nr']) . '</strong>'],
            ['Anmeldenummer', h($row['nr'])],
            ['Termin', ws_nowrap(ws_date_de($e['date'])) . ', ' . ws_nowrap($e['time_from'] . '–' . $e['time_to'] . ' Uhr')],
            ['Ort', h($e['venue'])],
            ['Betrag', '<strong>' . ws_nowrap($amount) . '</strong> (' . h($early ? 'Frühbucherpreis' : 'regulärer Preis') . ')'],
            ['Zahlungsziel', '<strong>' . ws_nowrap($due) . '</strong>'],
        ])
        . ($early ? ws_mail_notice($notice) : '')
        . ws_mail_p('<strong>Bitte überweise ' . ws_nowrap($amount) . ' bis spätestens ' . ws_nowrap($due) . ':</strong>', 'margin-bottom:4px;')
        . ws_mail_bank_html($cfg, $amount, $row['rechnung_nr'])
        . ws_mail_p('Dein Platz ist nach Zahlungseingang fest reserviert. Getränke sind inklusive, Essen bitte selbst mitbringen.')
        . ws_mail_storno_html($cfg)
        . ws_mail_closing_html($cfg);

    $text = "Hallo {$row['vorname']},\n\n"
        . "vielen Dank für deine Anmeldung zum Workshop „{$e['title']}“ mit {$e['speaker']}. Deine Rechnung findest du im Anhang.\n\n"
        . "Rechnungsnummer: {$row['rechnung_nr']}\nAnmeldenummer: {$row['nr']}\nTermin: " . ws_event_term($cfg) . "\nOrt: {$e['venue']}\n"
        . "Betrag: {$amount}\nZahlungsziel: {$due}\n\n"
        . ($early ? "WICHTIG: {$notice}\n\n" : '')
        . "Bitte überweise {$amount} bis spätestens {$due}:\n"
        . ws_mail_bank_text($cfg, $amount, $row['rechnung_nr'])
        . "Dein Platz ist nach Zahlungseingang fest reserviert. Getränke sind inklusive, Essen bitte selbst mitbringen.\n\n"
        . ws_mail_storno_text($cfg)
        . ws_mail_closing_text($cfg);

    return [
        'subject' => 'Anmeldebestätigung und Rechnung ' . $row['rechnung_nr'] . ' – Workshop ' . ws_date_de($e['date']),
        'html'    => ws_mail_layout($html),
        'text'    => $text,
    ];
}

/**
 * PayPal: Anmeldebestätigung ohne Rechnung, mit Betrag und Link zum Bezahlen.
 * @return array{subject:string, html:string, text:string}
 */
function ws_mail_paypal_confirmation(array $cfg, array $row, string $payUrl, float $amountNow): array
{
    $e = $cfg['event'];
    $amount = ws_money($amountNow);
    $early = ws_is_early($cfg, ws_now());

    $html = ws_mail_p('Hallo ' . h($row['vorname']) . ',')
        . ws_mail_p('vielen Dank für deine Anmeldung zum Workshop <strong>„' . h($e['title']) . '“</strong> mit ' . h($e['speaker']) . '. '
            . 'Du hast <strong>PayPal</strong> als Zahlungsart gewählt.')
        . ws_mail_table([
            ['Anmeldenummer', '<strong>' . h($row['nr']) . '</strong>'],
            ['Termin', ws_nowrap(ws_date_de($e['date'])) . ', ' . ws_nowrap($e['time_from'] . '–' . $e['time_to'] . ' Uhr')],
            ['Ort', h($e['venue'])],
            ['Betrag', '<strong>' . ws_nowrap($amount) . '</strong>'],
        ])
        . ($early ? ws_mail_notice(ws_paypal_price_notice($cfg)) : '')
        . ws_mail_p('Falls du die Zahlung noch nicht abgeschlossen hast, kannst du hier jederzeit bezahlen:', 'margin-bottom:10px;')
        . ws_mail_button($payUrl, 'Jetzt mit PayPal bezahlen')
        . ws_mail_p('Direkt nach der Zahlung bekommst du deine Rechnung per E-Mail. Dein Platz ist nach Zahlungseingang fest reserviert. '
            . 'Getränke sind inklusive, Essen bitte selbst mitbringen.')
        . ws_mail_storno_html($cfg)
        . ws_mail_closing_html($cfg);

    $text = "Hallo {$row['vorname']},\n\n"
        . "vielen Dank für deine Anmeldung zum Workshop „{$e['title']}“ mit {$e['speaker']}. Du hast PayPal als Zahlungsart gewählt.\n\n"
        . "Anmeldenummer: {$row['nr']}\nTermin: " . ws_event_term($cfg) . "\nOrt: {$e['venue']}\nBetrag: {$amount}\n\n"
        . ($early ? ws_paypal_price_notice($cfg) . "\n\n" : '')
        . "Falls du die Zahlung noch nicht abgeschlossen hast, kannst du hier jederzeit bezahlen:\n{$payUrl}\n\n"
        . "Direkt nach der Zahlung bekommst du deine Rechnung per E-Mail. Dein Platz ist nach Zahlungseingang fest reserviert. "
        . "Getränke sind inklusive, Essen bitte selbst mitbringen.\n\n"
        . ws_mail_storno_text($cfg)
        . ws_mail_closing_text($cfg);

    return [
        'subject' => 'Anmeldebestätigung Workshop ' . ws_date_de($e['date']) . ' – ' . $row['nr'],
        'html'    => ws_mail_layout($html),
        'text'    => $text,
    ];
}

/**
 * PayPal bezahlt: Rechnung mit Vermerk "bezahlt" im Anhang.
 * @return array{subject:string, html:string, text:string}
 */
function ws_mail_invoice_paid(array $cfg, array $row): array
{
    $e = $cfg['event'];
    $amount = ws_money((float) $row['betrag']);
    $paidOn = ws_date_de($row['bezahlt_am']);

    $html = ws_mail_p('Hallo ' . h($row['vorname']) . ',')
        . ws_mail_p('vielen Dank, deine Zahlung ist bei uns eingegangen. Dein Platz für den Workshop <strong>„' . h($e['title']) . '“</strong> ist fest reserviert. '
            . 'Deine Rechnung findest du im Anhang.')
        . ws_mail_table([
            ['Rechnungsnummer', '<strong>' . h($row['rechnung_nr']) . '</strong>'],
            ['Anmeldenummer', h($row['nr'])],
            ['Betrag', '<strong>' . ws_nowrap($amount) . '</strong>'],
            ['Bezahlt', ws_nowrap($paidOn) . ' per PayPal'],
            ['Transaktions-ID', ws_nowrap($row['transaktion_id'])],
            ['Termin', ws_nowrap(ws_date_de($e['date'])) . ', ' . ws_nowrap($e['time_from'] . '–' . $e['time_to'] . ' Uhr')],
            ['Ort', h($e['venue'])],
        ])
        . ws_mail_p('Getränke sind inklusive, Essen bitte selbst mitbringen.')
        . ws_mail_storno_html($cfg)
        . ws_mail_closing_html($cfg);

    $text = "Hallo {$row['vorname']},\n\n"
        . "vielen Dank, deine Zahlung ist bei uns eingegangen. Dein Platz für den Workshop „{$e['title']}“ ist fest reserviert. Deine Rechnung findest du im Anhang.\n\n"
        . "Rechnungsnummer: {$row['rechnung_nr']}\nAnmeldenummer: {$row['nr']}\nBetrag: {$amount}\nBezahlt: {$paidOn} per PayPal\n"
        . "Transaktions-ID: {$row['transaktion_id']}\nTermin: " . ws_event_term($cfg) . "\nOrt: {$e['venue']}\n\n"
        . "Getränke sind inklusive, Essen bitte selbst mitbringen.\n\n"
        . ws_mail_storno_text($cfg)
        . ws_mail_closing_text($cfg);

    return [
        'subject' => 'Zahlung erhalten – Rechnung ' . $row['rechnung_nr'] . ' – Workshop ' . ws_date_de($e['date']),
        'html'    => ws_mail_layout($html),
        'text'    => $text,
    ];
}

/**
 * Zahlungserinnerung für eine überfällige Überweisungs-Rechnung.
 * Frühbucher-Rechnung nach dem Stichtag: regulärer Preis (Rechnungsbetrag + Differenz).
 * @return array{subject:string, html:string, text:string}
 */
function ws_mail_reminder(array $cfg, array $row, DateTimeImmutable $now): array
{
    $open = ws_amount_open($cfg, $row, $now);
    $openText = ws_money($open);
    $invoiceAmount = ws_money((float) $row['betrag']);
    $reference = $row['rechnung_nr'] !== '' ? $row['rechnung_nr'] : $row['nr'];
    $raised = $open > (float) $row['betrag'] + 0.004;

    $intro = 'für deine Anmeldung zum Workshop „' . $cfg['event']['title'] . '“ am ' . ws_date_de($cfg['event']['date'])
        . ' konnten wir bis zum Zahlungsziel (' . ws_date_de($row['zahlungsziel']) . ') noch keine Zahlung zur Rechnung ' . $reference . ' verbuchen.';
    $explain = $raised
        ? 'Da der Frühbucher-Stichtag (' . ws_date_de((string) $cfg['early_bird_until']) . ') vorbei ist, gilt jetzt der reguläre Preis: '
            . $invoiceAmount . ' + ' . ws_money(ws_surcharge_amount($cfg)) . ' = ' . $openText . '.'
        : '';
    $ask = 'Bitte überweise ' . $openText . ' umgehend, damit dein Platz reserviert bleibt.';

    $html = ws_mail_p('Hallo ' . h($row['vorname']) . ',')
        . ws_mail_p(h($intro))
        . ($explain !== '' ? ws_mail_notice($explain) : '')
        . ws_mail_p('<strong>' . h($ask) . '</strong>', 'margin-bottom:4px;')
        . ws_mail_bank_html($cfg, $openText, $reference)
        . ws_mail_p('Hast du inzwischen schon bezahlt? Dann betrachte diese Mail bitte als gegenstandslos. Bei Fragen melde dich gern bei uns.')
        . ws_mail_closing_html($cfg, 'Herzliche Grüße');

    $text = "Hallo {$row['vorname']},\n\n{$intro}\n\n" . ($explain !== '' ? "{$explain}\n\n" : '') . "{$ask}\n"
        . ws_mail_bank_text($cfg, $openText, $reference)
        . "Hast du inzwischen schon bezahlt? Dann betrachte diese Mail bitte als gegenstandslos. Bei Fragen melde dich gern bei uns.\n\n"
        . ws_mail_closing_text($cfg, 'Herzliche Grüße');

    return [
        'subject' => 'Zahlungserinnerung – Rechnung ' . $reference . ' – Workshop ' . ws_date_de($cfg['event']['date']),
        'html'    => ws_mail_layout($html),
        'text'    => $text,
    ];
}

/**
 * Nachforderung: Überweisung auf eine Frühbucher-Rechnung kam erst nach dem Stichtag.
 * @return array{subject:string, html:string, text:string}
 */
function ws_mail_surcharge(array $cfg, array $row): array
{
    $diff = ws_money(ws_surcharge_amount($cfg));
    $until = ws_date_de((string) $cfg['early_bird_until']);
    $reference = $row['rechnung_nr'] !== '' ? $row['rechnung_nr'] : $row['nr'];

    $explain = 'vielen Dank für deine Zahlung zur Rechnung ' . $reference . '. Sie ist am ' . ws_date_de($row['bezahlt_am'])
        . ' und damit nach dem Frühbucher-Stichtag (' . $until . ') bei uns eingegangen. Es gilt deshalb der reguläre Preis von '
        . ws_money((float) $cfg['price_regular']) . ' – die Differenz von ' . $diff . ' fordern wir hiermit nach.';
    $ask = 'Bitte überweise noch ' . $diff . ' innerhalb von 7 Tagen.';

    $html = ws_mail_p('Hallo ' . h($row['vorname']) . ',')
        . ws_mail_p(h($explain))
        . ws_mail_p('<strong>' . h($ask) . '</strong>', 'margin-bottom:4px;')
        . ws_mail_bank_html($cfg, $diff, $reference)
        . ws_mail_p('Hast du den regulären Preis bereits vollständig bezahlt? Dann melde dich bitte kurz bei uns.')
        . ws_mail_closing_html($cfg, 'Herzliche Grüße');

    $text = "Hallo {$row['vorname']},\n\n{$explain}\n\n{$ask}\n"
        . ws_mail_bank_text($cfg, $diff, $reference)
        . "Hast du den regulären Preis bereits vollständig bezahlt? Dann melde dich bitte kurz bei uns.\n\n"
        . ws_mail_closing_text($cfg, 'Herzliche Grüße');

    return [
        'subject' => 'Nachforderung ' . $diff . ' – Rechnung ' . $reference . ' – Workshop ' . ws_date_de($cfg['event']['date']),
        'html'    => ws_mail_layout($html),
        'text'    => $text,
    ];
}

/**
 * Meldung an den Verein: alle Daten, Zahlungsart, die drei Dokumente im Anhang.
 * @return array{subject:string, html:string, text:string}
 */
function ws_mail_club(array $cfg, array $row, string $participantMailStatus): array
{
    $isPaypal = $row['zahlungsart'] === WS_PAY_PAYPAL;
    $fields = [
        ['Anmeldenummer', $row['nr']],
        ['Angemeldet am', date('d.m.Y H:i', strtotime($row['angemeldet_am']))],
        ['Vorname', $row['vorname']],
        ['Nachname', $row['nachname']],
        ['Straße', $row['strasse']],
        ['PLZ / Ort', $row['plz_ort']],
        ['Telefon', $row['telefon']],
        ['E-Mail', $row['email']],
        ['Zahlungsart', $isPaypal ? 'PayPal (sofort bezahlen)' : 'Überweisung'],
        ['Betrag', ws_money((float) $row['betrag']) . ($isPaypal ? ' (bei Zahlung bis ' . ws_date_de((string) $cfg['early_bird_until']) . ', danach ' . ws_money((float) $cfg['price_regular']) . ')' : '')],
        ['Rechnungsnummer', $isPaypal ? 'wird bei Zahlung vergeben' : $row['rechnung_nr']],
        ['Zahlungsziel', $isPaypal ? '–' : ws_date_de($row['zahlungsziel'])],
        [$isPaypal ? 'Anmeldebestätigung an Teilnehmer' : 'Rechnung an Teilnehmer', $participantMailStatus === 'ok' ? 'versendet' : 'FEHLER – bitte manuell nachsenden'],
    ];
    $hint = $isPaypal
        ? 'Die Rechnung kommt automatisch (mit Kopie an euch), sobald die PayPal-Zahlung eingegangen ist.'
        : 'Die Rechnung ging mit separater Kopie an euch.';

    $html = '<p style="margin:0 0 14px;"><strong>Neue Anmeldung zum Workshop „' . h($cfg['event']['title']) . '“</strong></p>'
        . ws_mail_table(array_map(static fn(array $f): array => [$f[0], h($f[1])], $fields))
        . '<p style="margin:0;color:#69697a;font-size:13px;">' . h($hint) . ' Im Anhang: die drei hochgeladenen Dokumente. '
        . 'Die Dokumente werden auf dem Server nicht gespeichert – bitte diese Mail aufbewahren.</p>';

    $text = "Neue Anmeldung zum Workshop „{$cfg['event']['title']}“\n\n"
        . implode("\n", array_map(static fn(array $f): string => $f[0] . ': ' . $f[1], $fields))
        . "\n\n{$hint} Im Anhang: die drei hochgeladenen Dokumente. Die Dokumente werden auf dem Server nicht gespeichert.\n";

    return [
        'subject' => 'Workshop-Anmeldung ' . $row['nr'] . ' (' . ($isPaypal ? 'PayPal' : 'Überweisung') . ') – ' . $row['vorname'] . ' ' . $row['nachname'],
        'html'    => ws_mail_layout($html),
        'text'    => $text,
    ];
}

/** @return array{subject:string, html:string, text:string} */
function ws_mail_certificate(array $cfg, array $row): array
{
    $e = $cfg['event'];
    $html = '<p style="margin:0 0 14px;">Hallo ' . h($row['vorname']) . ',</p>'
        . '<p style="margin:0 0 14px;">vielen Dank, dass du am Workshop <strong>„' . h($e['title']) . '“</strong> mit ' . h($e['speaker']) . ' am ' . ws_nowrap(ws_date_de($e['date'])) . ' teilgenommen hast. '
        . 'Im Anhang findest du deine Teilnahmebescheinigung (Katılım Belgesi).</p>'
        . '<p style="margin:0 0 4px;">Herzliche Grüße</p>'
        . '<p style="margin:0;">Dein Team von HappINess e. V.</p>';
    $text = "Hallo {$row['vorname']},\n\nvielen Dank, dass du am Workshop „{$e['title']}“ mit {$e['speaker']} am " . ws_date_de($e['date'])
        . " teilgenommen hast. Im Anhang findest du deine Teilnahmebescheinigung (Katılım Belgesi).\n\nHerzliche Grüße\nDein Team von HappINess e. V.\n";
    return [
        'subject' => 'Deine Teilnahmebescheinigung – Workshop ' . ws_date_de($e['date']),
        'html' => ws_mail_layout($html),
        'text' => $text,
    ];
}
