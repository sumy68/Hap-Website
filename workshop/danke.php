<?php
/**
 * Danke-Seite nach der Anmeldung (Überweisung) bzw. nach der PayPal-Zahlung.
 * Signierter Link (?id=WS-2026-…&t=…): die E-Mail-Adresse wird serverseitig aus der Anmeldung
 * gelesen und nur maskiert angezeigt, nie als Klartext in der URL übergeben.
 */
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/page.php';

header('Referrer-Policy: no-referrer');

$cfg = ws_config();
$nr = (string) ($_GET['id'] ?? '');
$token = (string) ($_GET['t'] ?? '');
$row = ws_valid_pay_link($cfg, $nr, $token) ? ws_registry()->find($nr) : null;

$contacts = '<p class="ws-contacts">'
    . '<a class="ws-contact" href="mailto:info@happiness-ev.com">info@happiness-ev.com</a>'
    . '<a class="ws-contact" href="tel:+4984195169774">Telefon 0841&nbsp;95169774</a>'
    . '</p>';
$back = '<div class="btn-row"><a class="btn btn--primary" href="./">Zur Workshop-Seite</a></div>';

if ($row === null) {
    ws_render_page('Anmeldung eingegangen', '<h1 class="ws-title">Vielen Dank!</h1>'
        . '<div class="pillar ws-box ws-thanks"><p class="ws-lead">Ihre Anmeldung ist bei uns eingegangen. Die Bestätigung kommt per E-Mail – bitte prüfen Sie auch den Spam- bzw. Werbung-Ordner.</p>'
        . '<p class="ws-text">Bei Problemen erreichen Sie uns unter:</p>' . $contacts . $back . '</div>');
}

$email = '<strong class="nowrap">' . h(ws_mask_email($row['email'])) . '</strong>';
$isPaypal = $row['zahlungsart'] === WS_PAY_PAYPAL;
$mailFailed = str_contains($row['rechnung_gesendet'], 'fehler');

if ($isPaypal && !ws_is_paid($row)) {
    // Noch nicht bezahlt: zurück zur Zahlungsseite
    header('Location: ' . ws_pay_link($cfg, $row['nr']), true, 303);
    exit;
}

if ($mailFailed) {
    ws_render_page('Anmeldung eingegangen', '<h1 class="ws-title">' . ($isPaypal ? 'Zahlung erhalten!' : 'Vielen Dank für Ihre Anmeldung!') . '</h1>'
        . '<div class="pillar ws-box ws-thanks"><p class="ws-lead">Ihre ' . ($isPaypal ? 'Zahlung ist eingegangen und Ihre Anmeldung' : 'Anmeldung') . ' ist gespeichert. '
        . 'Die E-Mail mit Ihrer Rechnung konnte aber gerade nicht an ' . $email . ' verschickt werden. Wir melden uns schnellstmöglich bei Ihnen.</p>'
        . '<p class="ws-text">Bei Fragen erreichen Sie uns unter:</p>' . $contacts . $back . '</div>');
}

if ($isPaypal) {
    ws_render_page('Zahlung erhalten', '<h1 class="ws-title">Zahlung erhalten!</h1>'
        . '<div class="pillar ws-box ws-thanks">'
        . '<p class="ws-lead">Ihre Rechnung wurde an ' . $email . ' gesendet. Bitte schauen Sie in Ihr E-Mail-Postfach, auch im Spam-Ordner.</p>'
        . '<p class="ws-text">Ihr Platz ist fest reserviert. Bei Problemen erreichen Sie uns unter:</p>' . $contacts . $back . '</div>');
}

$facts = [
    ['Betrag', ws_money((float) $row['betrag'])],
    ['Zahlbar bis', ws_date_de($row['zahlungsziel'])],
    ['Verwendungszweck', $row['rechnung_nr']],
];
$grid = '<dl class="ws-facts-grid">' . implode('', array_map(
    static fn(array $f): string => '<div class="pillar ws-fact"><dt>' . h($f[0]) . '</dt><dd><span class="nowrap">' . h($f[1]) . '</span></dd></div>',
    $facts
)) . '</dl>';

ws_render_page('Vielen Dank für Ihre Anmeldung', '<h1 class="ws-title">Vielen Dank für Ihre Anmeldung!</h1>'
    . '<div class="pillar ws-box ws-thanks">'
    . '<p class="ws-lead">Ihre Rechnung wurde soeben an ' . $email . ' gesendet. Bitte schauen Sie in Ihr E-Mail-Postfach. '
    . 'Falls Sie keine E-Mail finden, prüfen Sie bitte auch den Spam- bzw. Werbung-Ordner.</p>'
    . '</div>'
    . '<section class="ws-block" aria-label="Zahlung in Kürze">' . $grid . '</section>'
    . '<section class="ws-block"><div class="pillar ws-box ws-thanks">'
    . '<p class="ws-text">Bitte überweisen Sie den Betrag bis zum Zahlungsziel und geben Sie als Verwendungszweck nur die Rechnungsnummer an. '
    . 'Ihr Platz ist nach Zahlungseingang fest reserviert. Bei Problemen erreichen Sie uns unter:</p>' . $contacts . $back . '</div></section>');
