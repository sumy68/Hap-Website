<?php
/**
 * Status für die Workshop-Seite (JSON): offen / ausgebucht / geschlossen, aktueller Preis,
 * PayPal verfügbar, Flyer vorhanden.
 * Gibt bewusst keine Teilnehmerzahlen heraus.
 */
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/paypal_config.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

try {
    $cfg = ws_config();
    $now = ws_now();
    $state = ws_state($cfg, ws_registry()->activeCount(), $now);
    $tariff = ws_tariff($cfg, $now);
    echo json_encode([
        'state'        => $state,
        'tariff'       => $tariff['key'],
        'price'        => $tariff['amount'],
        'price_regular'=> (float) $cfg['price_regular'],
        'early_until'  => $cfg['early_bird_until'],
        'paypal'       => ws_paypal_enabled($cfg),
        'flyer'        => is_file(__DIR__ . '/../assets/workshop/flyer.jpg'),
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    ws_log('status.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['state' => 'unknown']);
}
