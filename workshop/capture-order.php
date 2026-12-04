<?php
/**
 * Schließt eine PayPal-Order ab (Capture) und prüft Status COMPLETED, Betrag, Währung
 * und Anmeldenummer (custom_id). Danach: Zahlung buchen, Rechnungsnummer vergeben,
 * Rechnung mit Vermerk "bezahlt" mailen. Antwort: {"ok": true, "redirect": "danke/?bezahlt=1"}
 */
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/paypal.php';

['cfg' => $cfg, 'registry' => $registry, 'row' => $row, 'input' => $input] = ws_paypal_endpoint_request();

const WS_THANKS_PAID = 'danke/?bezahlt=1';
$generic = 'Die Zahlung konnte nicht automatisch bestätigt werden. Wir prüfen das und melden uns bei dir. Bitte nicht erneut bezahlen.';

$orderId = (string) ($input['orderID'] ?? '');
$info = ws_paypal_valid_order_id($orderId) ? ws_paypal_order_info($registry, $orderId) : null;
if ($info === null || $info['nr'] !== $row['nr']) {
    ws_json(['ok' => false, 'message' => 'Unbekannte Zahlung. Bitte starte die Zahlung erneut.'], 400);
}

// Order vor dem Stichtag angelegt, aber erst danach freigegeben: nicht zum alten Preis abbuchen
$dueNow = ws_paypal_amount_string(ws_paypal_amount_due($cfg, ws_now()));
if ($info['amount'] !== $dueNow) {
    ws_log('capture-order ' . $row['nr'] . ': Order über ' . $info['amount'] . ' EUR, jetzt fällig ' . $dueNow . ' EUR – neu starten');
    ws_json(['ok' => false, 'restart' => true, 'message' => 'Der Preis hat sich inzwischen geändert (' . ws_money((float) $dueNow) . '). Bitte lade die Seite neu und bezahle erneut – abgebucht wurde nichts.']);
}

try {
    $res = ws_paypal_capture_order($cfg, $orderId);
} catch (Throwable $e) {
    ws_log('capture-order ' . $row['nr'] . ' / ' . $orderId . ': ' . $e->getMessage());
    ws_json(['ok' => false, 'message' => $generic], 502);
}

if (!in_array($res['status'], [200, 201], true)) {
    $issue = ws_paypal_issue($res);
    ws_log('capture-order ' . $row['nr'] . ' / ' . $orderId . ': HTTP ' . $res['status'] . ' ' . $issue);
    if ($issue === 'INSTRUMENT_DECLINED') {
        ws_json(['ok' => false, 'restart' => true, 'message' => 'PayPal hat die Zahlungsquelle abgelehnt. Bitte wähle eine andere.']);
    }
    ws_json(['ok' => false, 'message' => 'Die Zahlung wurde nicht abgeschlossen. Bitte versuche es erneut.'], 402);
}

$capture = $res['body'] !== null ? ws_paypal_capture_from_order($res['body']) : null;
if ($capture === null) {
    ws_log('capture-order ' . $row['nr'] . ': Antwort ohne Capture – ' . substr($res['raw'], 0, 300));
    ws_json(['ok' => false, 'message' => $generic], 502);
}
$capture['order_id'] = $capture['order_id'] !== '' ? $capture['order_id'] : $orderId;

if ($capture['status'] === 'PENDING') {
    ws_log('capture-order ' . $row['nr'] . ': Zahlung PENDING ' . $capture['id'] . ' – Webhook bucht nach Freigabe');
    ws_json(['ok' => false, 'pending' => true, 'message' => 'Deine Zahlung wird von PayPal noch geprüft. Sobald sie bestätigt ist, bekommst du die Rechnung per E-Mail.']);
}

$error = ws_paypal_check_capture($registry, $capture, $row['nr']);
if ($error !== '') {
    ws_paypal_alert($cfg, 'PayPal-Zahlung ' . $row['nr'] . ' nicht gebucht', 'Prüfung fehlgeschlagen: ' . $error
        . "\n\nOrder: " . $orderId . "\nTransaktions-ID: " . $capture['id'] . "\nBetrag: " . $capture['value'] . ' ' . $capture['currency']);
    ws_json(['ok' => false, 'message' => $generic], 422);
}

try {
    $outcome = ws_paypal_finalize($cfg, $registry, $capture, 'browser');
} catch (Throwable $e) {
    // Geld ist bei PayPal eingegangen: der Webhook bucht nach, der Verein bekommt einen Hinweis
    ws_log('capture-order ' . $row['nr'] . ': Buchung fehlgeschlagen nach Capture ' . $capture['id'] . ' – ' . $e->getMessage());
    ws_json(['ok' => false, 'message' => 'Deine Zahlung ist eingegangen, die Bestätigung dauert aber noch einen Moment. Die Rechnung kommt per E-Mail. Bitte nicht erneut bezahlen.'], 502);
}
if (in_array($outcome['result'], ['ok', 'duplicate'], true)) {
    ws_json(['ok' => true, 'redirect' => WS_THANKS_PAID]);
}
ws_json(['ok' => false, 'message' => $generic], 409);
