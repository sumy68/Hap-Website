<?php
/**
 * Legt eine PayPal-Order an. Der Betrag wird hier berechnet (nie aus dem Browser):
 * Der Betrag steht seit der Anmeldung fest (Anmeldedatum entscheidet über den Frühbucherpreis).
 * Antwort: {"orderID": "…"}
 */
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/paypal.php';

['cfg' => $cfg, 'registry' => $registry, 'row' => $row] = ws_paypal_endpoint_request();

if (ws_is_paid($row)) {
    ws_json(['message' => 'Diese Anmeldung ist bereits bezahlt.'], 409);
}
$now = ws_now();
if ($now->format('Y-m-d') > (string) $cfg['event']['date']) {
    ws_json(['message' => 'Der Workshop hat bereits stattgefunden.'], 409);
}

try {
    $orderId = ws_paypal_create_order($cfg, $registry, $row, ws_paypal_amount_due($row));
} catch (Throwable $e) {
    ws_log('create-order ' . $row['nr'] . ': ' . $e->getMessage());
    ws_json(['message' => 'Die Zahlung konnte gerade nicht gestartet werden. Bitte versuche es in ein paar Minuten erneut.'], 502);
}

ws_json(['orderID' => $orderId]);
