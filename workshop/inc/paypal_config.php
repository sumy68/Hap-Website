<?php
/**
 * PayPal-Einstellungen aus config.php lesen (ohne Abhängigkeiten, auch für status.php).
 */
declare(strict_types=1);

/** @return array{mode:string, client_id:string, secret:string, webhook_id:string} */
function ws_paypal_settings(array $cfg): array
{
    $p = (array) ($cfg['paypal'] ?? []);
    $clean = static function (string $key) use ($p): string {
        $value = trim((string) ($p[$key] ?? ''));
        return str_starts_with($value, 'TODO') ? '' : $value;
    };
    return [
        'mode'       => strtolower($clean('mode')),
        'client_id'  => $clean('client_id'),
        'secret'     => $clean('secret'),
        'webhook_id' => $clean('webhook_id'),
    ];
}

/**
 * sandbox | live | mock | '' (nicht konfiguriert).
 * mock (Dry-Run ohne PayPal) ist nur zusammen mit mail_mode = log erlaubt, also nie live.
 */
function ws_paypal_mode(array $cfg): string
{
    $s = ws_paypal_settings($cfg);
    if ($s['mode'] === 'mock') {
        return ($cfg['mail_mode'] ?? '') === 'log' ? 'mock' : '';
    }
    if (!in_array($s['mode'], ['sandbox', 'live'], true) || $s['client_id'] === '' || $s['secret'] === '') {
        return '';
    }
    return $s['mode'];
}

function ws_paypal_enabled(array $cfg): bool
{
    return ws_paypal_mode($cfg) !== '';
}
