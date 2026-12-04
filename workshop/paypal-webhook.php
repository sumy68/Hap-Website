<?php
/**
 * PayPal-Webhook für PAYMENT.CAPTURE.COMPLETED (URL in der PayPal-App eintragen).
 * Prüft die Signatur über verify-webhook-signature und bucht die Zahlung wie capture-order.php,
 * falls der Browser nach der Zahlung geschlossen wurde. Idempotent über die Transaktions-ID.
 * Antwort 200 = verarbeitet/ignoriert, 400 = Signatur ungültig, 500 = bitte erneut senden.
 */
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/paypal.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    ws_json(['status' => 'method not allowed'], 405);
}

$cfg = ws_config();
if (!ws_paypal_enabled($cfg)) {
    ws_json(['status' => 'paypal not configured'], 503);
}

$raw = (string) file_get_contents('php://input', false, null, 0, 131072);
$headers = [];
foreach ($_SERVER as $key => $value) {
    if (str_starts_with($key, 'HTTP_PAYPAL_')) {
        $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = (string) $value;
    }
}

try {
    if (!ws_paypal_verify_webhook($cfg, $headers, $raw)) {
        ws_log('Webhook: Signatur ungültig (' . ($headers['paypal-transmission-id'] ?? 'ohne ID') . ')');
        ws_json(['status' => 'invalid signature'], 400);
    }

    $event = json_decode($raw, true);
    $type = (string) ($event['event_type'] ?? '');
    if ($type !== 'PAYMENT.CAPTURE.COMPLETED') {
        ws_json(['status' => 'ignored', 'event_type' => $type]);
    }

    $registry = ws_registry();
    $eventId = (string) ($event['id'] ?? '');
    if ($eventId !== '' && ws_webhook_seen($registry, $eventId)) {
        ws_json(['status' => 'duplicate event']);
    }

    $capture = ws_paypal_capture_from_event($event);
    if ($capture === null) {
        ws_log('Webhook ' . $eventId . ': ohne Capture-Daten');
        ws_json(['status' => 'ignored']);
    }

    $row = $registry->find($capture['custom_id']);
    if ($row !== null && $row['transaktion_id'] === $capture['id']) {
        ws_webhook_remember($registry, $eventId);
        ws_json(['status' => 'already processed']);
    }

    $error = ws_paypal_check_capture($registry, $capture);
    if ($error !== '' && ws_paypal_order_info($registry, $capture['order_id']) === null) {
        // nicht endgültig ablehnen: PayPal sendet erneut (bis zu 3 Tage)
        ws_log('Webhook ' . $eventId . ': ' . $error . ' – Antwort 500, PayPal wiederholt');
        ws_json(['status' => 'retry'], 500);
    }
    if ($error !== '') {
        ws_paypal_alert($cfg, 'PayPal-Webhook: Zahlung nicht gebucht', 'Prüfung fehlgeschlagen: ' . $error
            . "\n\nAnmeldenummer (custom_id): " . $capture['custom_id'] . "\nOrder: " . $capture['order_id']
            . "\nTransaktions-ID: " . $capture['id'] . "\nBetrag: " . $capture['value'] . ' ' . $capture['currency']);
        ws_webhook_remember($registry, $eventId);
        ws_json(['status' => 'rejected']);
    }

    $outcome = ws_paypal_finalize($cfg, $registry, $capture, 'webhook');
    ws_webhook_remember($registry, $eventId);
    ws_json(['status' => $outcome['result']]);
} catch (Throwable $e) {
    ws_log('Webhook-Fehler: ' . $e->getMessage());
    ws_json(['status' => 'error'], 500);
}

// ---------------------------------------------------------------------------

function ws_webhook_file(WsRegistry $registry): string
{
    return $registry->dir() . '/paypal-events.json';
}

function ws_webhook_seen(WsRegistry $registry, string $eventId): bool
{
    $file = ws_webhook_file($registry);
    $seen = $registry->locked(static fn(): array => is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : []);
    return isset($seen[$eventId]);
}

function ws_webhook_remember(WsRegistry $registry, string $eventId): void
{
    if ($eventId === '') {
        return;
    }
    $registry->locked(static function () use ($registry, $eventId): void {
        $file = ws_webhook_file($registry);
        $seen = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $seen[$eventId] = date('c');
        ws_write_json_atomic($file, $seen);
    });
}
