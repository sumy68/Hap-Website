<?php
/**
 * PayPal-Attrappe für Tests ohne Sandbox-Zugang (paypal.mode = mock, nur mit mail_mode = log).
 * Simuliert Token, Order anlegen/abrufen/capturen und die Webhook-Signaturprüfung.
 *
 * Steuerung über _data/paypal-mock/capture-override.json, z. B.
 *   {"status": "PENDING"}  oder  {"value": "1.00"}  oder  {"issue": "INSTRUMENT_DECLINED"}
 * Webhook-Signatur "invalid" ergibt FAILURE.
 */
declare(strict_types=1);

/** @return array{status:int, body:?array, raw:string} */
function ws_paypal_mock(array $cfg, string $method, string $path, ?string $jsonBody, array $headers): array
{
    $dir = rtrim((string) $cfg['data_dir'], '/') . '/paypal-mock';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $reply = static function (int $status, array $body): array {
        return ['status' => $status, 'body' => $body, 'raw' => json_encode($body)];
    };

    if ($path === '/v1/oauth2/token') {
        return $reply(200, ['access_token' => 'MOCK-TOKEN', 'expires_in' => 3600]);
    }

    if ($method === 'POST' && $path === '/v2/checkout/orders') {
        $order = json_decode((string) $jsonBody, true);
        $id = 'MOCK' . strtoupper(bin2hex(random_bytes(6)));
        file_put_contents($dir . '/' . $id . '.json', json_encode(['id' => $id, 'status' => 'CREATED', 'request' => $order]));
        return $reply(201, ['id' => $id, 'status' => 'CREATED']);
    }

    if (preg_match('#^/v2/checkout/orders/([A-Z0-9\-]+)(/capture)?$#', $path, $m)) {
        $file = $dir . '/' . $m[1] . '.json';
        if (!is_file($file)) {
            return $reply(404, ['name' => 'RESOURCE_NOT_FOUND', 'details' => [['issue' => 'INVALID_RESOURCE_ID']]]);
        }
        $stored = json_decode((string) file_get_contents($file), true);
        if (($m[2] ?? '') === '') {
            return $reply(200, $stored['response'] ?? ['id' => $m[1], 'status' => $stored['status']]);
        }
        if ($stored['status'] === 'COMPLETED') {
            return $reply(422, ['name' => 'UNPROCESSABLE_ENTITY', 'details' => [['issue' => 'ORDER_ALREADY_CAPTURED']]]);
        }
        $override = is_file($dir . '/capture-override.json')
            ? (json_decode((string) file_get_contents($dir . '/capture-override.json'), true) ?: [])
            : [];
        if (isset($override['issue'])) {
            return $reply(422, ['name' => 'UNPROCESSABLE_ENTITY', 'details' => [['issue' => $override['issue']]]]);
        }
        $unit = $stored['request']['purchase_units'][0];
        $capture = [
            'id'        => 'MOCKCAP' . strtoupper(bin2hex(random_bytes(5))),
            'status'    => $override['status'] ?? 'COMPLETED',
            'amount'    => ['currency_code' => $override['currency'] ?? 'EUR', 'value' => $override['value'] ?? $unit['amount']['value']],
            'custom_id' => $override['custom_id'] ?? $unit['custom_id'],
        ];
        $response = [
            'id' => $m[1],
            'status' => 'COMPLETED',
            'purchase_units' => [[
                'reference_id' => $unit['reference_id'],
                'custom_id' => $unit['custom_id'],
                'payments' => ['captures' => [$capture]],
            ]],
        ];
        $stored['status'] = 'COMPLETED';
        $stored['response'] = $response;
        file_put_contents($file, json_encode($stored));
        return $reply(201, $response);
    }

    if ($method === 'POST' && $path === '/v1/notifications/verify-webhook-signature') {
        $data = json_decode((string) $jsonBody, true);
        $ok = is_array($data) && is_array($data['webhook_event'] ?? null) && ($data['transmission_sig'] ?? '') !== 'invalid';
        return $reply(200, ['verification_status' => $ok ? 'SUCCESS' : 'FAILURE']);
    }

    return $reply(404, ['name' => 'NOT_FOUND']);
}
