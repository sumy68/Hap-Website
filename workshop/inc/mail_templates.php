<?php
/**
 * Mail-Inhalte: Bestätigung an Teilnehmende, Meldung an den Verein, Bescheinigung.
 */
declare(strict_types=1);

function ws_paypal_url(array $cfg, float $amount, string $itemName): string
{
    $query = http_build_query([
        'cmd'           => '_xclick',
        'business'      => $cfg['paypal_email'],
        'currency_code' => 'EUR',
        'amount'        => number_format($amount, 2, '.', ''),
        'item_name'     => $itemName,
    ], '', '&', PHP_QUERY_RFC3986);
    return 'https://www.paypal.com/cgi-bin/webscr?' . $query;
}

function ws_paypal_item(array $cfg, string $nr): string
{
    return 'Workshop ' . ws_date_de($cfg['event']['date']) . ' ' . $nr;
}

/**
 * Link auf workshop/zahlen.php: berechnet den Betrag erst beim Klick
 * (bis zum Stichtag Frühbucherpreis, danach regulärer Preis) und leitet zu PayPal weiter.
 */
function ws_pay_link(array $cfg, string $nr): string
{
    $dir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/workshop/x.php'))), '/');
    return ws_site_url() . $dir . '/zahlen.php?' . http_build_query(['nr' => $nr, 't' => ws_pay_token($cfg, $nr)], '', '&', PHP_QUERY_RFC3986);
}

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

/** Gemeinsamer Zahlungsblock (PayPal-Button + Überweisung) für HTML-Mails */
function ws_mail_payment_html(array $cfg, string $payUrl, string $amount, string $nr): string
{
    $bank = $cfg['bank'];
    return '<p style="margin:0 0 8px;">1. Per PayPal:</p>'
        . '<p style="margin:0 0 18px;"><a href="' . h($payUrl) . '" style="display:inline-block;background:#077a81;color:#ffffff;text-decoration:none;font-weight:700;padding:12px 22px;border-radius:999px;">'
        . ws_nowrap($amount) . ' mit PayPal bezahlen</a></p>'
        . '<p style="margin:0 0 4px;">2. Per Überweisung:</p>'
        . ws_mail_table([
            ['Betrag', '<strong>' . ws_nowrap($amount) . '</strong>'],
            ['Kontoinhaber', h($bank['holder'])],
            ['IBAN', ws_nowrap($bank['iban'])],
            ['BIC', ws_nowrap($bank['bic'])],
            ['Bank', h($bank['name'])],
            ['Verwendungszweck', '<strong>' . h($nr) . '</strong>'],
        ]);
}

function ws_mail_payment_text(array $cfg, string $payUrl, string $amount, string $nr): string
{
    $bank = $cfg['bank'];
    return "1. Per PayPal ({$amount}):\n{$payUrl}\n\n"
        . "2. Per Überweisung:\nBetrag: {$amount}\nKontoinhaber: {$bank['holder']}\nIBAN: {$bank['iban']}\nBIC: {$bank['bic']}\nBank: {$bank['name']}\nVerwendungszweck: {$nr}\n\n";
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

/** @return array{subject:string, html:string, text:string} */
function ws_mail_participant(array $cfg, array $row): array
{
    $e = $cfg['event'];
    $doc = ws_invoice_title($cfg);
    $isEarly = $row['tarif'] === 'frueh';
    $amount = ws_money((float) $row['betrag']);
    $payUrl = ws_pay_link($cfg, $row['nr']);
    $date = ws_date_de($e['date']);
    $terms = $isEarly
        ? 'bitte bis ' . ws_date_de((string) $cfg['early_bird_until'])
        : 'sofort fällig';
    $notice = $isEarly ? ws_early_bird_notice($cfg) : '';

    $subject = 'Buchungsbestätigung Workshop ' . $date . ' – ' . $row['nr'];

    $html = '<p style="margin:0 0 14px;">Hallo ' . h($row['vorname']) . ',</p>'
        . '<p style="margin:0 0 14px;">vielen Dank für deine Anmeldung zum Workshop <strong>„' . h($e['title']) . '“</strong> mit ' . h($e['speaker']) . '. '
        . 'Deine ' . h($doc) . ' findest du im Anhang.</p>'
        . ws_mail_table([
            ['Nummer', '<strong>' . h($row['nr']) . '</strong>'],
            ['Termin', ws_nowrap($date) . ', ' . ws_nowrap($e['time_from'] . '–' . $e['time_to'] . ' Uhr')],
            ['Ort', h($e['venue'])],
            ['Betrag', '<strong>' . ws_nowrap($amount) . '</strong> (' . h($isEarly ? 'Frühbucherpreis' : 'regulärer Preis') . ')'],
        ])
        . ($isEarly
            ? '<p style="margin:0 0 16px;padding:12px 14px;border-left:4px solid #aa416c;background:#faf3f6;font-weight:700;">' . h($notice) . '</p>'
            : '')
        . '<p style="margin:0 0 10px;font-weight:700;">So kannst du bezahlen (' . h($terms) . ')</p>'
        . ws_mail_payment_html($cfg, $payUrl, $amount, $row['nr'])
        . '<p style="margin:0 0 14px;">Dein Platz ist nach Zahlungseingang fest reserviert.</p>'
        . '<p style="margin:0 0 14px;">Getränke sind inklusive, Essen bitte selbst mitbringen.</p>'
        . '<p style="margin:0 0 6px;font-weight:700;">Stornobedingungen</p>'
        . '<p style="margin:0 0 14px;color:#4a4a55;font-size:14px;">Bis einschließlich 15.12.2026 kostenfrei, 16.–23.12.2026: 50 %, ab 24.12.2026: 100 % der Teilnahmegebühr. '
        . 'Stornierung bitte per E-Mail an <a href="mailto:' . h($cfg['cancel_email']) . '" style="color:#077a81;">' . h($cfg['cancel_email']) . '</a>.</p>'
        . '<p style="margin:0 0 4px;">Wir freuen uns auf dich!</p>'
        . '<p style="margin:0 0 18px;">Dein Team von HappINess e. V.</p>'
        . ws_mail_footer_html($cfg);

    $text = "Hallo {$row['vorname']},\n\n"
        . "vielen Dank für deine Anmeldung zum Workshop „{$e['title']}“ mit {$e['speaker']}. Deine {$doc} findest du im Anhang.\n\n"
        . "Nummer: {$row['nr']}\nTermin: {$date}, {$e['time_from']}–{$e['time_to']} Uhr\nOrt: {$e['venue']}\nBetrag: {$amount}\n\n"
        . ($isEarly ? "WICHTIG: {$notice}\n\n" : '')
        . "So kannst du bezahlen ({$terms}):\n\n"
        . ws_mail_payment_text($cfg, $payUrl, $amount, $row['nr'])
        . "Dein Platz ist nach Zahlungseingang fest reserviert.\n\n"
        . "Getränke sind inklusive, Essen bitte selbst mitbringen.\n\n"
        . "Stornobedingungen: bis einschließlich 15.12.2026 kostenfrei, 16.–23.12.2026: 50 %, ab 24.12.2026: 100 % der Teilnahmegebühr. "
        . "Stornierung bitte per E-Mail an {$cfg['cancel_email']}.\n\n"
        . "Wir freuen uns auf dich!\nDein Team von HappINess e. V.\n\n"
        . ws_mail_footer_text($cfg);

    return ['subject' => $subject, 'html' => ws_mail_layout($html), 'text' => $text];
}

/**
 * Nachforderung für Frühbucher ohne Zahlung bis zum Stichtag.
 * Schon (verspätet) bezahlt: nur die Differenz. Noch gar nicht bezahlt: regulärer Gesamtpreis.
 * @return array{subject:string, html:string, text:string}
 */
function ws_mail_surcharge(array $cfg, array $row): array
{
    $diff = ws_surcharge_amount($cfg);
    $paid = ws_is_paid($row);
    $due = $paid ? $diff : (float) $cfg['price_regular'];
    $dueText = ws_money($due);
    $until = ws_date_de((string) $cfg['early_bird_until']);
    $payUrl = ws_paypal_url($cfg, $due, ($paid ? 'Nachforderung ' : '') . ws_paypal_item($cfg, $row['nr']));

    $explain = 'deine Zahlung für den Workshop „' . $cfg['event']['title'] . '“ ist nicht bis ' . $until
        . ' bei uns eingegangen. Damit gilt statt des Frühbucherpreises der reguläre Preis von ' . ws_money((float) $cfg['price_regular'])
        . ' – die Differenz von ' . ws_money($diff) . ' fordern wir hiermit nach.';
    $whatToPay = $paid
        ? 'Bitte überweise noch ' . $dueText . '.'
        : 'Da wir noch keine Zahlung von dir verbuchen konnten, überweise bitte den Gesamtbetrag von ' . $dueText
            . ' (' . ws_money((float) $row['betrag']) . ' + Nachforderung ' . ws_money($diff) . ').';

    $html = '<p style="margin:0 0 14px;">Hallo ' . h($row['vorname']) . ',</p>'
        . '<p style="margin:0 0 14px;">' . h($explain) . '</p>'
        . '<p style="margin:0 0 14px;font-weight:700;">' . h($whatToPay) . ' Zahlung sofort fällig.</p>'
        . ws_mail_payment_html($cfg, $payUrl, $dueText, $row['nr'])
        . '<p style="margin:0 0 14px;">Hast du inzwischen schon bezahlt? Dann melde dich gern kurz bei uns.</p>'
        . '<p style="margin:0 0 4px;">Herzliche Grüße</p>'
        . '<p style="margin:0 0 18px;">Dein Team von HappINess e. V.</p>'
        . ws_mail_footer_html($cfg);

    $text = "Hallo {$row['vorname']},\n\n{$explain}\n\n{$whatToPay} Zahlung sofort fällig.\n\n"
        . ws_mail_payment_text($cfg, $payUrl, $dueText, $row['nr'])
        . "Hast du inzwischen schon bezahlt? Dann melde dich gern kurz bei uns.\n\nHerzliche Grüße\nDein Team von HappINess e. V.\n\n"
        . ws_mail_footer_text($cfg);

    return [
        'subject' => 'Nachforderung ' . ws_money($diff) . ' – Workshop ' . ws_date_de($cfg['event']['date']) . ' – ' . $row['nr'],
        'html' => ws_mail_layout($html),
        'text' => $text,
    ];
}

/** @return array{subject:string, html:string, text:string} */
function ws_mail_club(array $cfg, array $row, string $participantMailStatus): array
{
    $fields = [
        ['Nummer', $row['nr']],
        ['Angemeldet am', date('d.m.Y H:i', strtotime($row['angemeldet_am']))],
        ['Vorname', $row['vorname']],
        ['Nachname', $row['nachname']],
        ['Straße', $row['strasse']],
        ['PLZ / Ort', $row['plz_ort']],
        ['Telefon', $row['telefon']],
        ['E-Mail', $row['email']],
        ['Tarif', $row['tarif'] === 'frueh' ? 'Frühbucher' : 'Regulär'],
        ['Betrag', ws_money((float) $row['betrag'])],
        ['Bestätigung an Teilnehmer', $participantMailStatus === 'ok' ? 'versendet' : 'FEHLER – bitte manuell nachsenden'],
    ];

    $html = '<p style="margin:0 0 14px;"><strong>Neue Anmeldung zum Workshop „' . h($cfg['event']['title']) . '“</strong></p>'
        . ws_mail_table(array_map(static fn(array $f): array => [$f[0], ws_nowrap($f[1])], $fields))
        . '<p style="margin:0;color:#69697a;font-size:13px;">Im Anhang: ' . h(ws_invoice_title($cfg)) . ' und die drei hochgeladenen Dokumente. '
        . 'Die Dokumente werden auf dem Server nicht gespeichert – bitte diese Mail aufbewahren.</p>';

    $text = "Neue Anmeldung zum Workshop „{$cfg['event']['title']}“\n\n"
        . implode("\n", array_map(static fn(array $f): string => $f[0] . ': ' . $f[1], $fields))
        . "\n\nIm Anhang: " . ws_invoice_title($cfg) . " und die drei hochgeladenen Dokumente. Die Dokumente werden auf dem Server nicht gespeichert.\n";

    return [
        'subject' => 'Workshop-Anmeldung ' . $row['nr'] . ' – ' . $row['vorname'] . ' ' . $row['nachname'],
        'html' => ws_mail_layout($html),
        'text' => $text,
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
