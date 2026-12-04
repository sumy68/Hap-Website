<?php
/**
 * PayPal Checkout (REST API v2) ohne SDK: nur PHP + curl.
 *
 * Ablauf: create-order.php legt die Order an (Betrag rechnet der Server),
 * capture-order.php bzw. paypal-webhook.php schließen sie ab. Der Abschluss
 * (Zahlung buchen, Rechnungsnummer, Rechnung mailen) ist idempotent über die
 * Transaktions-ID, damit Browser und Webhook keine doppelten Rechnungen erzeugen.
 */
declare(strict_types=1);

require_once __DIR__ . '/paypal_config.php';
require_once __DIR__ . '/invoice.php';

const WS_PAYPAL_TIMEOUT = 20;

function ws_paypal_api_base(string $mode): string
{
    return $mode === 'live' ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com';
}

/**
 * HTTP-Aufruf der PayPal-API.
 * @param array<string,string> $headers
 * @return array{status:int, body:?array, raw:string}
 */
function ws_paypal_http(array $cfg, string $method, string $path, ?string $jsonBody = null, array $headers = []): array
{
    $mode = ws_paypal_mode($cfg);
    if ($mode === '') {
        throw new RuntimeException('PayPal ist nicht konfiguriert.');
    }
    if ($mode === 'mock') {
        require_once __DIR__ . '/paypal_mock.php';
        return ws_paypal_mock($cfg, $method, $path, $jsonBody, $headers);
    }

    $s = ws_paypal_settings($cfg);
    $isToken = $path === '/v1/oauth2/token';
    $ch = curl_init(ws_paypal_api_base($mode) . $path);
    $httpHeaders = ['Accept: application/json'];
    if ($isToken) {
        curl_setopt($ch, CURLOPT_USERPWD, $s['client_id'] . ':' . $s['secret']);
        $httpHeaders[] = 'Content-Type: application/x-www-form-urlencoded';
    } else {
        $httpHeaders[] = 'Authorization: Bearer ' . ws_paypal_access_token($cfg);
        $httpHeaders[] = 'Content-Type: application/json';
    }
    foreach ($headers as $name => $value) {
        $httpHeaders[] = $name . ': ' . $value;
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => $httpHeaders,
        CURLOPT_TIMEOUT        => WS_PAYPAL_TIMEOUT,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    if ($jsonBody !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonBody);
    }
    $raw = curl_exec($ch);
    if ($raw === false) {
        $error = curl_error($ch);
        curl_close($ch);
        throw new RuntimeException('PayPal nicht erreichbar: ' . $error);
    }
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $body = json_decode((string) $raw, true);
    return ['status' => $status, 'body' => is_array($body) ? $body : null, 'raw' => (string) $raw];
}

/** OAuth-Token, zwischengespeichert in _data/ bis kurz vor Ablauf. */
function ws_paypal_access_token(array $cfg): string
{
    $s = ws_paypal_settings($cfg);
    $file = rtrim((string) $cfg['data_dir'], '/') . '/paypal-token.json';
    $key = hash('sha256', ws_paypal_mode($cfg) . '|' . $s['client_id']);
    $cached = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    if (is_array($cached) && ($cached['key'] ?? '') === $key && ($cached['expires'] ?? 0) > time() + 60) {
        return (string) $cached['token'];
    }
    $res = ws_paypal_http($cfg, 'POST', '/v1/oauth2/token', 'grant_type=client_credentials');
    $token = (string) ($res['body']['access_token'] ?? '');
    if ($res['status'] !== 200 || $token === '') {
        throw new RuntimeException('PayPal-Anmeldung fehlgeschlagen (HTTP ' . $res['status'] . '). Client-ID/Secret und Modus prüfen.');
    }
    $expires = time() + (int) ($res['body']['expires_in'] ?? 300);
    if (@file_put_contents($file, json_encode(['key' => $key, 'token' => $token, 'expires' => $expires]), LOCK_EX) !== false) {
        @chmod($file, 0600);
    }
    return $token;
}

function ws_paypal_amount_string(float $amount): string
{
    return number_format($amount, 2, '.', '');
}

/** Legt die Order an und merkt sich Betrag und Anmeldenummer. @return string Order-ID */
function ws_paypal_create_order(array $cfg, WsRegistry $registry, array $row, float $amount): string
{
    $nr = $row['nr'];
    $order = [
        'intent' => 'CAPTURE',
        'purchase_units' => [[
            'reference_id' => $nr,
            'custom_id'    => $nr,
            'description'  => mb_substr('Workshop ' . ws_date_de($cfg['event']['date']) . ' „' . $cfg['event']['title'] . '“ – ' . $nr, 0, 127),
            'soft_descriptor' => 'HAPPINESS EV',
            'amount' => ['currency_code' => 'EUR', 'value' => ws_paypal_amount_string($amount)],
        ]],
        'application_context' => [
            'brand_name'          => (string) $cfg['org']['name'],
            'locale'              => 'de-DE',
            'shipping_preference' => 'NO_SHIPPING',
            'user_action'         => 'PAY_NOW',
        ],
    ];
    $res = ws_paypal_http($cfg, 'POST', '/v2/checkout/orders', json_encode($order, JSON_UNESCAPED_UNICODE), [
        'PayPal-Request-Id' => 'ws-create-' . bin2hex(random_bytes(12)),
        'Prefer' => 'return=minimal',
    ]);
    $orderId = (string) ($res['body']['id'] ?? '');
    if (!in_array($res['status'], [200, 201], true) || !ws_paypal_valid_order_id($orderId)) {
        throw new RuntimeException('Order konnte nicht angelegt werden (HTTP ' . $res['status'] . '): ' . substr($res['raw'], 0, 300));
    }
    ws_paypal_remember_order($registry, $orderId, $nr, $amount);
    $registry->locked(static fn() => $registry->update([$nr => ['paypal_order_id' => $orderId]]));
    return $orderId;
}

function ws_paypal_valid_order_id(string $id): bool
{
    return preg_match('/^[A-Z0-9\-]{5,40}$/', $id) === 1;
}

/**
 * Captured die Order (idempotent über PayPal-Request-Id). Bereits captured -> Order nachladen.
 * @return array{status:int, body:?array, raw:string}
 */
function ws_paypal_capture_order(array $cfg, string $orderId): array
{
    $res = ws_paypal_http($cfg, 'POST', '/v2/checkout/orders/' . rawurlencode($orderId) . '/capture', '{}', [
        'PayPal-Request-Id' => 'ws-capture-' . $orderId,
        'Prefer' => 'return=representation',
    ]);
    if ($res['status'] === 422 && ws_paypal_issue($res) === 'ORDER_ALREADY_CAPTURED') {
        return ws_paypal_http($cfg, 'GET', '/v2/checkout/orders/' . rawurlencode($orderId));
    }
    return $res;
}

/** Fehlercode aus einer PayPal-Fehlerantwort, z. B. INSTRUMENT_DECLINED */
function ws_paypal_issue(array $res): string
{
    return (string) ($res['body']['details'][0]['issue'] ?? $res['body']['name'] ?? '');
}

/**
 * Capture-Daten aus einer Order-Antwort.
 * @return ?array{id:string, status:string, value:string, currency:string, custom_id:string, order_id:string}
 */
function ws_paypal_capture_from_order(array $order): ?array
{
    $unit = $order['purchase_units'][0] ?? null;
    $capture = $unit['payments']['captures'][0] ?? null;
    if (!is_array($capture)) {
        return null;
    }
    return [
        'id'        => (string) ($capture['id'] ?? ''),
        'status'    => (string) ($capture['status'] ?? ''),
        'value'     => (string) ($capture['amount']['value'] ?? ''),
        'currency'  => (string) ($capture['amount']['currency_code'] ?? ''),
        'custom_id' => (string) ($capture['custom_id'] ?? $unit['custom_id'] ?? ''),
        'order_id'  => (string) ($order['id'] ?? ''),
    ];
}

/** Capture-Daten aus einem Webhook-Event PAYMENT.CAPTURE.COMPLETED */
function ws_paypal_capture_from_event(array $event): ?array
{
    $r = $event['resource'] ?? null;
    if (!is_array($r)) {
        return null;
    }
    return [
        'id'        => (string) ($r['id'] ?? ''),
        'status'    => (string) ($r['status'] ?? ''),
        'value'     => (string) ($r['amount']['value'] ?? ''),
        'currency'  => (string) ($r['amount']['currency_code'] ?? ''),
        'custom_id' => (string) ($r['custom_id'] ?? ''),
        'order_id'  => (string) ($r['supplementary_data']['related_ids']['order_id'] ?? ''),
    ];
}

// ---------- Order-Protokoll: welche Order gehört zu welcher Anmeldung, mit welchem Betrag ----------

function ws_paypal_orders_file(WsRegistry $registry): string
{
    return $registry->dir() . '/paypal-orders.json';
}

function ws_paypal_remember_order(WsRegistry $registry, string $orderId, string $nr, float $amount): void
{
    $registry->locked(static function () use ($registry, $orderId, $nr, $amount): void {
        $file = ws_paypal_orders_file($registry);
        $orders = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $orders[$orderId] = ['nr' => $nr, 'amount' => ws_paypal_amount_string($amount), 'created' => date('c')];
        ws_write_json_atomic($file, $orders);
    });
}

/** @return ?array{nr:string, amount:string} */
function ws_paypal_order_info(WsRegistry $registry, string $orderId): ?array
{
    $file = ws_paypal_orders_file($registry);
    $orders = $registry->locked(static fn(): array => is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : []);
    $info = $orders[$orderId] ?? null;
    return is_array($info) ? ['nr' => (string) $info['nr'], 'amount' => (string) $info['amount']] : null;
}

/**
 * Prüft eine Zahlung: Status COMPLETED, EUR, Anmeldenummer (custom_id) und Betrag passen zur angelegten Order.
 * @return string Fehlertext, leer = in Ordnung
 */
function ws_paypal_check_capture(WsRegistry $registry, array $capture, ?string $expectedNr = null): string
{
    if ($capture['id'] === '') {
        return 'Transaktions-ID fehlt';
    }
    if ($capture['status'] !== 'COMPLETED') {
        return 'Status ' . ($capture['status'] ?: 'unbekannt') . ' statt COMPLETED';
    }
    if ($capture['currency'] !== 'EUR') {
        return 'Währung ' . $capture['currency'] . ' statt EUR';
    }
    $info = $capture['order_id'] !== '' ? ws_paypal_order_info($registry, $capture['order_id']) : null;
    if ($info === null) {
        return 'Order ' . $capture['order_id'] . ' ist nicht bekannt';
    }
    if ($capture['custom_id'] !== $info['nr'] || ($expectedNr !== null && $expectedNr !== $info['nr'])) {
        return 'Anmeldenummer passt nicht (custom_id ' . $capture['custom_id'] . ', erwartet ' . $info['nr'] . ')';
    }
    if (ws_paypal_amount_string((float) $capture['value']) !== $info['amount'] || !is_numeric($capture['value'])) {
        return 'Betrag ' . $capture['value'] . ' EUR statt ' . $info['amount'] . ' EUR';
    }
    return '';
}

/**
 * Bucht eine geprüfte PayPal-Zahlung: bezahlt_am, Transaktions-ID, Rechnungsnummer,
 * Rechnung mit Vermerk "bezahlt" an Teilnehmer + Kopie an den Verein.
 * Idempotent: dieselbe Transaktions-ID wird nur einmal verarbeitet.
 *
 * @return array{result:'ok'|'duplicate'|'conflict'|'unknown', row:?array}
 */
function ws_paypal_finalize(array $cfg, WsRegistry $registry, array $capture, string $source): array
{
    $now = ws_now();
    $outcome = $registry->locked(static function () use ($cfg, $registry, $capture, $now): array {
        $row = $registry->find($capture['custom_id']);
        if ($row === null) {
            return ['result' => 'unknown', 'row' => null];
        }
        if ($row['transaktion_id'] === $capture['id']) {
            return ['result' => 'duplicate', 'row' => $row];
        }
        if (ws_is_paid($row) || $row['transaktion_id'] !== '' || $row['storniert'] === '1') {
            return ['result' => 'conflict', 'row' => $row];
        }
        $amount = (float) $capture['value'];
        $changes = [
            'zahlungsart'       => WS_PAY_PAYPAL,
            'bezahlt_am'        => $now->format('Y-m-d'),
            'transaktion_id'    => $capture['id'],
            'paypal_order_id'   => $capture['order_id'],
            'betrag'            => ws_paypal_amount_string($amount),
            'tarif'             => ws_tariff_for_amount($cfg, $amount),
            'rechnung_nr'       => $registry->nextInvoiceNumber(ws_invoice_number_prefix($cfg)),
            'rechnung_datum'    => $now->format('Y-m-d'),
            'zahlungsziel'      => '',
            'rechnung_gesendet' => 'wird-gesendet',
        ];
        $registry->update([$row['nr'] => $changes]);
        $registry->commitInvoiceNumber($changes['rechnung_nr']);
        return ['result' => 'ok', 'row' => array_merge($row, $changes)];
    });

    $row = $outcome['row'];
    switch ($outcome['result']) {
        case 'ok':
            ws_log('PayPal-Zahlung gebucht ' . $row['nr'] . ' / ' . $row['rechnung_nr'] . ' / ' . $capture['id'] . ' (' . $source . ')');
            ws_send_invoice($cfg, $registry, $row, 'paid');
            break;
        case 'duplicate':
            ws_log('PayPal-Zahlung bereits gebucht ' . $row['nr'] . ' / ' . $capture['id'] . ' (' . $source . ') – übersprungen');
            break;
        case 'conflict':
            ws_paypal_alert($cfg, 'Zahlung für ' . $row['nr'] . ' nicht automatisch gebucht',
                'Für die Anmeldung ' . $row['nr'] . ' (' . $row['vorname'] . ' ' . $row['nachname'] . ') ist eine PayPal-Zahlung eingegangen, '
                . 'die Anmeldung ist aber bereits bezahlt oder storniert. Bitte prüfen und ggf. in PayPal erstatten.'
                . "\n\nTransaktions-ID: " . $capture['id'] . "\nBetrag: " . $capture['value'] . ' ' . $capture['currency']
                . "\nBisher gebucht: " . ($row['transaktion_id'] ?: '–') . ', bezahlt am ' . ($row['bezahlt_am'] ?: '–')
                . ', storniert: ' . ($row['storniert'] === '1' ? 'ja' : 'nein'));
            break;
        case 'unknown':
            ws_paypal_alert($cfg, 'PayPal-Zahlung ohne passende Anmeldung',
                'Eingegangene PayPal-Zahlung konnte keiner Anmeldung zugeordnet werden.'
                . "\n\nAnmeldenummer (custom_id): " . $capture['custom_id'] . "\nTransaktions-ID: " . $capture['id']
                . "\nBetrag: " . $capture['value'] . ' ' . $capture['currency']);
            break;
    }
    return $outcome;
}

/** Hinweis-Mail an den Verein (Unstimmigkeiten bei Zahlungen) */
function ws_paypal_alert(array $cfg, string $subject, string $text): void
{
    ws_log('PayPal-Hinweis: ' . $subject . ' – ' . str_replace("\n", ' | ', $text));
    require_once __DIR__ . '/mailer.php';
    ws_send_mail($cfg, [
        'to'      => $cfg['notify_email'],
        'subject' => 'Workshop: ' . $subject,
        'html'    => ws_mail_layout('<p style="margin:0 0 14px;"><strong>' . h($subject) . '</strong></p><p style="margin:0;white-space:pre-line;">' . h($text) . '</p>'),
        'text'    => $subject . "\n\n" . $text . "\n",
    ]);
}

/**
 * Prüft die Signatur eines Webhooks über /v1/notifications/verify-webhook-signature.
 * Das Event wird unverändert (Rohdaten) mitgeschickt.
 * @param array<string,string> $headers Header-Namen in Kleinbuchstaben
 */
function ws_paypal_verify_webhook(array $cfg, array $headers, string $rawBody): bool
{
    $webhookId = ws_paypal_settings($cfg)['webhook_id'];
    if ($webhookId === '' && ws_paypal_mode($cfg) !== 'mock') {
        ws_log('Webhook abgelehnt: paypal.webhook_id fehlt in config.php');
        return false;
    }
    $need = ['paypal-auth-algo', 'paypal-cert-url', 'paypal-transmission-id', 'paypal-transmission-sig', 'paypal-transmission-time'];
    foreach ($need as $name) {
        if (($headers[$name] ?? '') === '') {
            return false;
        }
    }
    if (json_decode($rawBody) === null) {
        return false;
    }
    $payload = '{'
        . '"auth_algo":' . json_encode($headers['paypal-auth-algo']) . ','
        . '"cert_url":' . json_encode($headers['paypal-cert-url'], JSON_UNESCAPED_SLASHES) . ','
        . '"transmission_id":' . json_encode($headers['paypal-transmission-id']) . ','
        . '"transmission_sig":' . json_encode($headers['paypal-transmission-sig']) . ','
        . '"transmission_time":' . json_encode($headers['paypal-transmission-time']) . ','
        . '"webhook_id":' . json_encode($webhookId) . ','
        . '"webhook_event":' . $rawBody
        . '}';
    $res = ws_paypal_http($cfg, 'POST', '/v1/notifications/verify-webhook-signature', $payload);
    return $res['status'] === 200 && ($res['body']['verification_status'] ?? '') === 'SUCCESS';
}

/**
 * Gemeinsamer Einstieg für create-order.php und capture-order.php:
 * nur POST mit JSON, signierter Link, offene PayPal-Anmeldung.
 * @return array{cfg:array, registry:WsRegistry, row:array, input:array}
 */
function ws_paypal_endpoint_request(): array
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        ws_json(['message' => 'Nur POST erlaubt.'], 405);
    }
    $raw = (string) file_get_contents('php://input', false, null, 0, 8192);
    $input = json_decode($raw, true);
    if (!is_array($input)) {
        ws_json(['message' => 'Ungültige Anfrage.'], 400);
    }
    $cfg = ws_config();
    if (!ws_paypal_enabled($cfg)) {
        ws_json(['message' => 'PayPal ist gerade nicht verfügbar.'], 503);
    }
    $nr = (string) ($input['id'] ?? '');
    if (!ws_valid_pay_link($cfg, $nr, (string) ($input['t'] ?? ''))) {
        ws_json(['message' => 'Der Zahlungslink ist ungültig.'], 403);
    }
    $registry = ws_registry();
    $row = $registry->find($nr);
    if ($row === null || $row['storniert'] === '1' || ws_is_transfer($row)) {
        ws_json(['message' => 'Für diese Anmeldung ist keine PayPal-Zahlung offen.'], 409);
    }
    return ['cfg' => $cfg, 'registry' => $registry, 'row' => $row, 'input' => $input];
}

/** JSON-Datei atomar ersetzen (tmp + rename), damit parallele Leser nie eine leere Datei sehen. */
function ws_write_json_atomic(string $file, array $data): void
{
    $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT)) === false || !rename($tmp, $file)) {
        @unlink($tmp);
        throw new RuntimeException('Datei nicht schreibbar: ' . basename($file));
    }
}
