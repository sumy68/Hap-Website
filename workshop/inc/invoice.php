<?php
/**
 * Rechnung erzeugen und versenden: an Teilnehmende, Kopie an den Verein.
 * kind = transfer: Rechnung mit Zahlungsziel und Bankverbindung (Überweisung)
 * kind = paid:     Rechnung mit Vermerk "bezahlt" (PayPal)
 */
declare(strict_types=1);

require_once __DIR__ . '/pdf.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/mail_templates.php';

function ws_invoice_filename(array $row): string
{
    return 'Rechnung-' . ($row['rechnung_nr'] !== '' ? $row['rechnung_nr'] : $row['nr']) . '.pdf';
}

/**
 * @param 'transfer'|'paid' $kind
 * @return bool Mail an Teilnehmer versendet
 */
function ws_send_invoice(array $cfg, WsRegistry $registry, array $row, string $kind): bool
{
    try {
        $pdf = ws_invoice_pdf($cfg, $row);
    } catch (Throwable $e) {
        ws_log('PDF-Fehler ' . $row['rechnung_nr'] . ': ' . $e->getMessage());
        ws_invoice_mark($registry, $row['nr'], false, 'pdf-fehler');
        return false;
    }
    $attachment = [['data' => $pdf, 'name' => ws_invoice_filename($row), 'mime' => 'application/pdf']];
    $mail = $kind === 'paid' ? ws_mail_invoice_paid($cfg, $row) : ws_mail_invoice_transfer($cfg, $row);

    $participant = ws_send_mail($cfg, $mail + [
        'to'            => $row['email'],
        'to_name'       => $row['vorname'] . ' ' . $row['nachname'],
        'reply_to'      => $cfg['org']['email'],
        'reply_to_name' => $cfg['org']['name'],
        'attachments'   => $attachment,
    ]);

    $copy = ws_send_mail($cfg, [
        'to'            => $cfg['notify_email'],
        'subject'       => 'Kopie: ' . $mail['subject'] . ($participant['ok'] ? '' : ' – NICHT ZUGESTELLT, bitte manuell senden'),
        'html'          => $mail['html'],
        'text'          => $mail['text'],
        'reply_to'      => $row['email'],
        'reply_to_name' => $row['vorname'] . ' ' . $row['nachname'],
        'attachments'   => $attachment,
    ]);
    if (!$copy['ok']) {
        ws_log('Rechnungskopie an den Verein nicht versendet: ' . $row['rechnung_nr']);
    }

    ws_invoice_mark($registry, $row['nr'], $participant['ok'], $participant['ok'] ? '' : 'mail-fehler');
    return $participant['ok'];
}

function ws_invoice_mark(WsRegistry $registry, string $nr, bool $ok, string $error): void
{
    try {
        $registry->locked(static fn() => $registry->update([
            $nr => ['rechnung_gesendet' => $ok ? ws_now()->format('Y-m-d H:i') : $error],
        ]));
    } catch (Throwable $e) {
        ws_log('Versandstatus Rechnung nicht gespeichert ' . $nr . ': ' . $e->getMessage());
    }
}
