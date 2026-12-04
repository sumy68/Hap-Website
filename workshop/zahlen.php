<?php
/**
 * PayPal-Weiterleitung aus der Bestätigungsmail.
 * Der Betrag wird beim Aufruf berechnet: Frühbucher bis zum Stichtag den
 * Frühbucherpreis, danach (und bei regulärer Anmeldung) den regulären Preis.
 */
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/page.php';
require __DIR__ . '/inc/pdf.php';
require __DIR__ . '/inc/mail_templates.php';

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

$cfg = ws_config();
$nr = (string) ($_GET['nr'] ?? '');
$token = (string) ($_GET['t'] ?? '');

$valid = preg_match('/^[A-Z0-9\-]{4,30}$/', $nr) === 1 && hash_equals(ws_pay_token($cfg, $nr), $token);
$row = $valid ? ws_registry()->find($nr) : null;

if ($row === null) {
    ws_render_page('Link ungültig', <<<HTML
<h1 class="ws-title">Zahlungslink ungültig</h1>
<div class="pillar ws-box">
  <p>Dieser Link ist leider ungültig. Die Bankverbindung für eine Überweisung findest du in deiner Bestätigungsmail.</p>
  <p>Fragen? Schreib uns an <a class="ws-contact" href="mailto:info@happiness-ev.com">info@happiness-ev.com</a>.</p>
</div>
HTML, 404);
}

if ($row['storniert'] === '1') {
    ws_render_page('Storniert', '<h1 class="ws-title">Anmeldung storniert</h1><div class="pillar ws-box"><p>Diese Anmeldung ist storniert, es ist keine Zahlung offen.</p></div>');
}

if (ws_is_paid($row)) {
    ws_render_page('Bereits bezahlt', '<h1 class="ws-title">Zahlung bereits eingegangen</h1><div class="pillar ws-box"><p>Vielen Dank, deine Zahlung ist bei uns verbucht. Dein Platz ist fest reserviert.</p></div>');
}

$amount = ws_amount_due_now($cfg, $row, ws_now());
header('Location: ' . ws_paypal_url($cfg, $amount, ws_paypal_item($cfg, $row['nr'])), true, 302);
exit;
