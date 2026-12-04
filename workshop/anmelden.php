<?php
/**
 * Workshop-Anmeldung: prüfen, Nummer vergeben, in CSV eintragen,
 * Rechnung/Buchungsbestätigung erzeugen, Mails senden, Uploads verwerfen.
 */
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/validate.php';
require __DIR__ . '/inc/page.php';
require __DIR__ . '/inc/pdf.php';
require __DIR__ . '/inc/mailer.php';
require __DIR__ . '/inc/mail_templates.php';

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
if ($result['errors']) {
    ws_render_errors($result['errors']);
}

$now = ws_now();

try {
    // Platz prüfen und Nummer vergeben in einem Schritt (keine Doppelvergabe)
    $row = $registry->locked(static function () use ($registry, $cfg, $now, $result): ?array {
        $state = ws_state($cfg, $registry->activeCount(), $now);
        if ($state !== 'open') {
            return ['__state' => $state];
        }
        $tariff = ws_tariff($cfg, $now);
        $number = $registry->nextNumber();
        $row = array_merge($result['data'], [
            'nr'            => $cfg['invoice_prefix'] . str_pad((string) $number, 3, '0', STR_PAD_LEFT),
            'angemeldet_am' => $now->format('Y-m-d H:i:s'),
            'tarif'         => $tariff['key'],
            'betrag'        => number_format($tariff['amount'], 2, '.', ''),
            'bezahlt_am'    => '',
            'anwesend'      => '0',
            'storniert'     => '0',
            'bescheinigung_gesendet' => '',
            'nachforderung_gesendet' => '',
            'mail_status'   => 'offen',
        ]);
        $registry->append($row);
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

// PDF erzeugen
$invoiceName = ws_invoice_title($cfg) . '-' . $row['nr'] . '.pdf';
try {
    $invoicePdf = ws_invoice_pdf($cfg, $row);
} catch (Throwable $e) {
    ws_log('PDF-Fehler ' . $row['nr'] . ': ' . $e->getMessage());
    $invoicePdf = null;
}
$invoiceAttachment = $invoicePdf === null ? [] : [['data' => $invoicePdf, 'name' => $invoiceName, 'mime' => 'application/pdf']];

// 1) Bestätigung an Teilnehmer
$participantMail = ws_mail_participant($cfg, $row);
$participantResult = $invoicePdf === null
    ? ['ok' => false, 'error' => 'PDF fehlt']
    : ws_send_mail($cfg, $participantMail + [
        'to' => $row['email'],
        'to_name' => $row['vorname'] . ' ' . $row['nachname'],
        'reply_to' => $cfg['org']['email'],
        'reply_to_name' => $cfg['org']['name'],
        'attachments' => $invoiceAttachment,
    ]);
$participantStatus = $participantResult['ok'] ? 'ok' : 'fehler';

// 2) Meldung an den Verein mit allen Dokumenten
$docAttachments = array_map(
    static fn(array $u): array => ['path' => $u['path'], 'name' => $row['nr'] . '_' . $u['name'], 'mime' => $u['mime']],
    array_values($result['uploads'])
);
$clubMail = ws_mail_club($cfg, $row, $participantStatus);
$clubResult = ws_send_mail($cfg, $clubMail + [
    'to' => $cfg['notify_email'],
    'reply_to' => $row['email'],
    'reply_to_name' => $row['vorname'] . ' ' . $row['nachname'],
    'attachments' => array_merge($invoiceAttachment, $docAttachments),
]);

// Uploads nicht dauerhaft speichern
ws_cleanup_uploads($result['uploads']);

$mailStatus = ($participantResult['ok'] ? 'teilnehmer-ok' : 'teilnehmer-fehler') . ',' . ($clubResult['ok'] ? 'verein-ok' : 'verein-fehler');
try {
    $registry->locked(static fn() => $registry->update([$row['nr'] => ['mail_status' => $mailStatus]]));
} catch (Throwable $e) {
    ws_log('Mailstatus nicht gespeichert ' . $row['nr'] . ': ' . $e->getMessage());
}
if (!$clubResult['ok']) {
    ws_log('ACHTUNG: Vereinsmail für ' . $row['nr'] . ' nicht versendet – Dokumente gingen verloren, Teilnehmer bitte kontaktieren.');
}

header('Location: danke/' . ($participantResult['ok'] ? '' : '?hinweis=mail'), true, 303);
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
