<?php
/**
 * Zahlungsseite für PayPal-Anmeldungen (signierter Link: ?id=WS-2026-…&t=…).
 * Zeigt Betrag und Anmeldedaten und bindet die PayPal-Buttons ein (JS SDK).
 * Der Betrag wird nur angezeigt – berechnet und geprüft wird er auf dem Server.
 */
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/page.php';
require __DIR__ . '/inc/paypal.php';

header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');

$cfg = ws_config();
$nr = (string) ($_GET['id'] ?? '');
$token = (string) ($_GET['t'] ?? '');
$row = ws_valid_pay_link($cfg, $nr, $token) ? ws_registry()->find($nr) : null;
$contact = '<p>Fragen? Schreib uns an <a class="ws-contact" href="mailto:info@happiness-ev.com">info@happiness-ev.com</a>.</p>';

if ($row === null) {
    ws_render_page('Link ungültig', '<h1 class="ws-title">Zahlungslink ungültig</h1>'
        . '<div class="pillar ws-box"><p>Dieser Link ist leider ungültig. Bitte nutze den Link aus deiner Anmeldebestätigung.</p>' . $contact . '</div>', 404);
}
if ($row['storniert'] === '1') {
    ws_render_page('Storniert', '<h1 class="ws-title">Anmeldung storniert</h1>'
        . '<div class="pillar ws-box"><p>Diese Anmeldung ist storniert, es ist keine Zahlung offen.</p>' . $contact . '</div>');
}
if (ws_is_paid($row)) {
    ws_render_page('Bereits bezahlt', '<h1 class="ws-title">Zahlung bereits eingegangen</h1>'
        . '<div class="pillar ws-box"><p>Vielen Dank, deine Zahlung ist bei uns verbucht und dein Platz ist fest reserviert. Die Rechnung hast du per E-Mail bekommen.</p>' . $contact . '</div>');
}
if (ws_is_transfer($row)) {
    ws_render_page('Überweisung', '<h1 class="ws-title">Zahlung per Überweisung</h1>'
        . '<div class="pillar ws-box"><p>Für diese Anmeldung hast du „Überweisung“ gewählt. Bankverbindung, Betrag und Zahlungsziel stehen auf deiner Rechnung '
        . h($row['rechnung_nr']) . '.</p>' . $contact . '</div>');
}

$now = ws_now();
if ($now->format('Y-m-d') > (string) $cfg['event']['date']) {
    ws_render_page('Zahlung beendet', '<h1 class="ws-title">Zahlung nicht mehr möglich</h1>'
        . '<div class="pillar ws-box"><p>Der Workshop hat bereits stattgefunden.</p>' . $contact . '</div>');
}
if (!ws_paypal_enabled($cfg)) {
    ws_log('bezahlen.php: PayPal nicht konfiguriert, Anmeldung ' . $nr);
    ws_render_page('PayPal nicht verfügbar', '<h1 class="ws-title">PayPal gerade nicht verfügbar</h1>'
        . '<div class="pillar ws-box"><p>Die Zahlung per PayPal ist im Moment leider nicht möglich. Bitte versuche es später erneut oder melde dich bei uns, dann schicken wir dir eine Rechnung zur Überweisung.</p>' . $contact . '</div>', 503);
}

$amount = ws_paypal_amount_due($cfg, $now);
$isEarly = ws_is_early($cfg, $now);
$event = $cfg['event'];
$mode = ws_paypal_mode($cfg);
$settings = ws_paypal_settings($cfg);

$scripts = [];
if ($mode !== 'mock') {
    $scripts[] = 'https://www.paypal.com/sdk/js?' . http_build_query([
        'client-id'  => $settings['client_id'],
        'currency'   => 'EUR',
        'intent'     => 'capture',
        'locale'     => 'de_DE',
        'components' => 'buttons',
    ], '', '&', PHP_QUERY_RFC3986);
}
$scripts[] = 'bezahlen.js?v=1';

$priceNote = $isEarly
    ? '<strong>Frühbucherpreis bei Zahlung bis ' . h(ws_date_de((string) $cfg['early_bird_until'])) . '</strong> – danach <span class="nowrap">' . h(ws_money((float) $cfg['price_regular'])) . '</span>'
    : 'Regulärer Preis';
$mockButton = $mode === 'mock'
    ? '<button class="btn btn--primary" type="button" data-ws-mock-pay>Test-Zahlung ausführen (Dry-Run, kein echtes Geld)</button>'
    : '';

ws_render_page('Bezahlen – Workshop ' . ws_date_de($event['date']), '
<section class="ws-intro">
  <h1 class="ws-title">
    <span class="ws-title__sub">Workshop „' . h($event['title']) . '“</span>
    Jetzt bezahlen
  </h1>
  <p class="ws-lead">Danke, ' . h($row['vorname']) . '! Deine Anmeldung ist gespeichert. Bezahle jetzt mit PayPal – die Rechnung kommt direkt danach per E-Mail.</p>
</section>

<section class="ws-block" aria-labelledby="ws-pay-title">
  <div class="pillar ws-price">
    <div class="ws-price__main">
      <h2 id="ws-pay-title" class="ws-price__label">Zu zahlen</h2>
      <p class="ws-price__amount"><span class="nowrap">' . h(ws_money($amount)) . '</span></p>
      <p class="ws-price__note">' . $priceNote . '</p>
    </div>
  </div>
</section>

<section class="ws-block" aria-labelledby="ws-pay-data">
  <h2 id="ws-pay-data" class="sr-only">Deine Anmeldung</h2>
  <dl class="ws-facts-grid">
    <div class="pillar ws-fact"><dt>Anmeldenummer</dt><dd><span class="nowrap">' . h($row['nr']) . '</span></dd></div>
    <div class="pillar ws-fact"><dt>Name</dt><dd>' . h($row['vorname'] . ' ' . $row['nachname']) . '</dd></div>
    <div class="pillar ws-fact"><dt>E-Mail</dt><dd>' . h($row['email']) . '</dd></div>
    <div class="pillar ws-fact"><dt>Termin</dt><dd><span class="nowrap">' . h(ws_date_de($event['date'])) . '</span><br /><small class="nowrap">' . h($event['time_from'] . '–' . $event['time_to'] . ' Uhr') . '</small></dd></div>
  </dl>
</section>

<section class="ws-block">
  <div class="pillar ws-box ws-paybox"
       data-ws-pay
       data-id="' . h($row['nr']) . '"
       data-t="' . h($token) . '"
       data-mode="' . h($mode) . '">
    <div data-ws-paypal-buttons>' . $mockButton . '</div>
    <p class="ws-pay-msg" data-ws-pay-msg role="status" aria-live="polite" hidden></p>
    <noscript><p>Für die Zahlung mit PayPal wird JavaScript benötigt.</p></noscript>
  </div>
  <p class="ws-text ws-center">Du kannst die Seite auch später über den Link in deiner Anmeldebestätigung wieder aufrufen.</p>
</section>', 200, $scripts);
