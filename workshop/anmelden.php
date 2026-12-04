<?php
/**
 * Workshop-Anmeldung: prüfen, Nummer vergeben, in CSV eintragen, Mails senden, Uploads verwerfen.
 * Überweisung: Rechnung sofort (eigener Nummernkreis RE-WS-…), mit Zahlungsziel.
 * PayPal: Anmeldebestätigung ohne Rechnung, dann weiter zu bezahlen.php.
 */
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/validate.php';
require __DIR__ . '/inc/page.php';
require __DIR__ . '/inc/invoice.php';
require __DIR__ . '/inc/paypal.php';

const WS_RATE_LIMIT = 5;          // Anmeldungen …
const WS_RATE_WINDOW = 3600;      // … pro Stunde und IP

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: ./', true, 303);
    exit;
}

// Upload größer als post_max_size: PHP liefert dann leere Arrays
if (empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    ws_render_errors(['Die Dateien sind zusammen zu groß. Bitte lade kleinere Dateien hoch (max. 10 MB pro Datei).']);
}

// Honeypot: Bots füllen das versteckte Feld aus -> stillschweigend verwerfen
if (trim((string) ($_POST['website'] ?? '')) !== '') {
    header('Location: danke/', true, 303);
    exit;
}

$cfg = ws_config();
$registry = ws_registry();

if (!ws_rate_limit_ok($registry)) {
    ws_render_errors(['Zu viele Anmeldungen in kurzer Zeit. Bitte versuche es später erneut.']);
}

$result = ws_validate_registration($_POST, $_FILES);
$payment = (string) ($_POST['zahlungsart'] ?? '');
if (!in_array($payment, [WS_PAY_PAYPAL, WS_PAY_TRANSFER], true)) {
    $result['errors'][] = 'Bitte wähle eine Zahlungsart.';
} elseif ($payment === WS_PAY_PAYPAL && !ws_paypal_enabled($cfg)) {
    $result['errors'][] = 'Die Zahlung per PayPal ist gerade nicht möglich. Bitte wähle „Überweisung“.';
}
if ($result['errors']) {
    ws_cleanup_uploads($result['uploads']);
    ws_render_errors($result['errors']);
}

$now = ws_now();

try {
    // Platz prüfen, Anmeldenummer und (bei Überweisung) Rechnungsnummer vergeben – in einem Schritt
    $row = $registry->locked(static function () use ($registry, $cfg, $now, $result, $payment): array {
        $state = ws_state($cfg, $registry->activeCount(), $now);
        if ($state !== 'open') {
            return ['__state' => $state];
        }
        $tariff = ws_tariff($cfg, $now);
        $isTransfer = $payment === WS_PAY_TRANSFER;
        $row = array_merge($result['data'], [
            'nr'             => ws_registration_prefix($cfg) . str_pad((string) $registry->nextNumber(), 3, '0', STR_PAD_LEFT),
            'angemeldet_am'  => $now->format('Y-m-d H:i:s'),
            'tarif'          => $tariff['key'],
            'betrag'         => number_format($tariff['amount'], 2, '.', ''),
            'bezahlt_am'     => '',
            'anwesend'       => '0',
            'storniert'      => '0',
            'bescheinigung_gesendet' => '',
            'nachforderung_gesendet' => '',
            'mail_status'    => 'offen',
            'zahlungsart'    => $payment,
            'rechnung_nr'    => $isTransfer ? $registry->nextInvoiceNumber(ws_invoice_number_prefix($cfg)) : '',
            'rechnung_datum' => $isTransfer ? $now->format('Y-m-d') : '',
            'zahlungsziel'   => $isTransfer ? ws_transfer_due_date($cfg, $now) : '',
            'rechnung_gesendet' => $isTransfer ? 'wird-gesendet' : '',
            'paypal_order_id' => '',
            'transaktion_id' => '',
            'erinnerung_gesendet' => '',
        ]);
        $registry->append($row);
        if ($row['rechnung_nr'] !== '') {
            $registry->commitInvoiceNumber($row['rechnung_nr']);
        }
        return $row;
    });
} catch (Throwable $e) {
    ws_log('Anmeldung konnte nicht gespeichert werden: ' . $e->getMessage());
    ws_cleanup_uploads($result['uploads']);
    ws_render_errors(['Deine Anmeldung konnte wegen eines technischen Fehlers nicht gespeichert werden. Bitte versuche es später erneut oder schreib uns an info@happiness-ev.com.']);
}

if (isset($row['__state'])) {
    ws_cleanup_uploads($result['uploads']);
    ws_render_closed($row['__state']);
}

// 1) Teilnehmer: Rechnung (Überweisung) bzw. Anmeldebestätigung mit Zahlungslink (PayPal)
$payUrl = ws_pay_link($cfg, $row['nr']);
if ($payment === WS_PAY_TRANSFER) {
    $participantOk = ws_send_invoice($cfg, $registry, $row, 'transfer');
} else {
    $confirmation = ws_send_mail($cfg, ws_mail_paypal_confirmation($cfg, $row, $payUrl, ws_paypal_amount_due($cfg, $now)) + [
        'to'            => $row['email'],
        'to_name'       => $row['vorname'] . ' ' . $row['nachname'],
        'reply_to'      => $cfg['org']['email'],
        'reply_to_name' => $cfg['org']['name'],
    ]);
    $participantOk = $confirmation['ok'];
}

// 2) Meldung an den Verein mit allen Dokumenten
$docAttachments = array_map(
    static fn(array $u): array => ['path' => $u['path'], 'name' => $row['nr'] . '_' . $u['name'], 'mime' => $u['mime']],
    array_values($result['uploads'])
);
$clubResult = ws_send_mail($cfg, ws_mail_club($cfg, $row, $participantOk ? 'ok' : 'fehler') + [
    'to'            => $cfg['notify_email'],
    'reply_to'      => $row['email'],
    'reply_to_name' => $row['vorname'] . ' ' . $row['nachname'],
    'attachments'   => $docAttachments,
]);

// Uploads nicht dauerhaft speichern
ws_cleanup_uploads($result['uploads']);

$mailStatus = ($participantOk ? 'teilnehmer-ok' : 'teilnehmer-fehler') . ',' . ($clubResult['ok'] ? 'verein-ok' : 'verein-fehler');
try {
    $registry->locked(static fn() => $registry->update([$row['nr'] => ['mail_status' => $mailStatus]]));
} catch (Throwable $e) {
    ws_log('Mailstatus nicht gespeichert ' . $row['nr'] . ': ' . $e->getMessage());
}
if (!$clubResult['ok']) {
    ws_log('ACHTUNG: Vereinsmail für ' . $row['nr'] . ' nicht versendet – Dokumente gingen verloren, Teilnehmer bitte kontaktieren.');
}

if ($payment === WS_PAY_PAYPAL) {
    header('Location: ' . $payUrl, true, 303);
    exit;
}
header('Location: danke/' . ($participantOk ? '' : '?hinweis=mail'), true, 303);
exit;

// ---------------------------------------------------------------------------

/** @param array<string, array{path:string}> $uploads */
function ws_cleanup_uploads(array $uploads): void
{
    foreach ($uploads as $u) {
        if (is_file($u['path'])) {
            @unlink($u['path']);
        }
    }
}

/** Einfaches Rate-Limit pro IP (nur Hash gespeichert, Einträge laufen nach 1 Stunde ab). */
function ws_rate_limit_ok(WsRegistry $registry): bool
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    if ($ip === '') {
        return true;
    }
    try {
        return $registry->locked(static function () use ($registry, $ip): bool {
            $file = $registry->dir() . '/ratelimit.json';
            $now = time();
            $data = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
            $key = hash('sha256', $ip . '|' . date('Y-m-d'));
            $fresh = array_map(
                static fn(array $times): array => array_values(array_filter($times, static fn(int $t): bool => $t > $now - WS_RATE_WINDOW)),
                $data
            );
            $fresh = array_filter($fresh);
            $hits = $fresh[$key] ?? [];
            if (count($hits) >= WS_RATE_LIMIT) {
                return false;
            }
            $fresh[$key] = array_merge($hits, [$now]);
            file_put_contents($file, json_encode($fresh), LOCK_EX);
            return true;
        });
    } catch (Throwable $e) {
        ws_log('Rate-Limit nicht prüfbar: ' . $e->getMessage());
        return true;
    }
}
