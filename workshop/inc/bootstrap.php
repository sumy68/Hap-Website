<?php
/**
 * Gemeinsamer Einstieg: Config laden, Zeitzone, Hilfsfunktionen.
 */
declare(strict_types=1);

date_default_timezone_set('Europe/Berlin');
mb_internal_encoding('UTF-8');

const WS_ROOT = __DIR__ . '/..';
const WS_ASSET_VERSION = '10'; // ?v= von style.css/main.js, mit den HTML-Dateien hochzählen

require_once __DIR__ . '/registry.php';
require_once __DIR__ . '/pricing.php';

function ws_config(): array
{
    static $config = null;
    if ($config !== null) {
        return $config;
    }
    $file = WS_ROOT . '/config.php';
    if (!is_file($file)) {
        ws_fail_hard('Konfiguration fehlt (workshop/config.php).');
    }
    $loaded = require $file;
    if (!is_array($loaded)) {
        ws_fail_hard('Konfiguration ist ungültig.');
    }
    $config = $loaded;
    return $config;
}

function ws_registry(): WsRegistry
{
    static $registry = null;
    if ($registry === null) {
        $registry = new WsRegistry((string) ws_config()['data_dir']);
    }
    return $registry;
}

function ws_now(): DateTimeImmutable
{
    $now = new DateTimeImmutable('now');
    // Nur für Tests: 'today_override' => 'YYYY-MM-DD' simuliert das Datum (Uhrzeit bleibt echt)
    $override = trim((string) (ws_config()['today_override'] ?? ''));
    if ($override !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $override)) {
        return new DateTimeImmutable($override . ' ' . $now->format('H:i:s'));
    }
    return $now;
}

function h(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function ws_money(float $amount): string
{
    return number_format($amount, 2, ',', '.') . "\u{00A0}€";
}

function ws_date_de(string $isoDate): string
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', substr($isoDate, 0, 10));
    return $d ? $d->format('d.m.Y') : $isoDate;
}

function ws_log(string $message): void
{
    $dir = (string) ws_config()['data_dir'];
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL;
    if (is_dir($dir) && is_writable($dir)) {
        @file_put_contents($dir . '/error.log', $line, FILE_APPEND | LOCK_EX);
    }
    error_log('workshop: ' . $message);
}

function ws_fail_hard(string $message): never
{
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    error_log('workshop: ' . $message);
    echo "Die Anmeldung ist gerade nicht erreichbar. Bitte versuche es später erneut oder schreib uns an info@happiness-ev.com.";
    exit;
}

/** Basis-URL der Website (für Links in Mails). */
function ws_site_url(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    $host = $_SERVER['HTTP_HOST'] ?? 'happiness-ev.com';
    if (!preg_match('/^[a-z0-9.\-:]+$/i', $host)) {
        $host = 'happiness-ev.com';
    }
    return ($https ? 'https' : 'http') . '://' . $host;
}

/** Basis-URL des Workshop-Ordners, z. B. https://happiness-ev.com/workshop */
function ws_workshop_url(): string
{
    $dir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/workshop/x.php'))), '/');
    return ws_site_url() . $dir;
}

/** Präfix der internen Anmeldenummer (WS-2026-…) */
function ws_registration_prefix(array $cfg): string
{
    return (string) ($cfg['registration_prefix'] ?? $cfg['invoice_prefix'] ?? 'WS-2026-');
}

/** Präfix der Rechnungsnummern (eigener Nummernkreis, RE-WS-2026-…) */
function ws_invoice_number_prefix(array $cfg): string
{
    return (string) ($cfg['rechnung_prefix'] ?? 'RE-WS-2026-');
}

/** JSON-Antwort für die Zahlungs-Endpunkte */
function ws_json(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
