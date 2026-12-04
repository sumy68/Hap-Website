<?php
/**
 * Mailversand: SMTP (All-Inkl) mit Fallback auf mail(), oder Dry-Run (mail_mode = log).
 */
declare(strict_types=1);

use PHPMailer\PHPMailer\Exception as MailException;
use PHPMailer\PHPMailer\PHPMailer;

require_once WS_ROOT . '/lib/phpmailer/Exception.php';
require_once WS_ROOT . '/lib/phpmailer/PHPMailer.php';
require_once WS_ROOT . '/lib/phpmailer/SMTP.php';

/**
 * @param array{
 *   to:string, to_name?:string, subject:string, html:string, text:string,
 *   reply_to?:string, reply_to_name?:string,
 *   attachments?: list<array{data?:string, path?:string, name:string, mime?:string}>
 * } $msg
 * @return array{ok:bool, error:string}
 */
function ws_send_mail(array $cfg, array $msg): array
{
    $mode = (string) ($cfg['mail_mode'] ?? 'smtp');

    try {
        $mail = ws_build_mail($cfg, $msg);
    } catch (MailException $e) {
        ws_log('Mail-Aufbau fehlgeschlagen: ' . $e->getMessage());
        return ['ok' => false, 'error' => $e->getMessage()];
    }

    if ($mode === 'log') {
        return ws_mail_dry_run($cfg, $mail, $msg);
    }

    if ($mode === 'smtp' && ($cfg['smtp']['username'] ?? '') !== '') {
        try {
            ws_use_smtp($mail, $cfg['smtp']);
            $mail->send();
            return ['ok' => true, 'error' => ''];
        } catch (MailException $e) {
            ws_log('SMTP fehlgeschlagen (' . $msg['to'] . '): ' . $mail->ErrorInfo . ' – Fallback mail()');
        }
    }

    try {
        $mail->isMail();
        $mail->send();
        return ['ok' => true, 'error' => ''];
    } catch (MailException $e) {
        ws_log('mail() fehlgeschlagen (' . $msg['to'] . '): ' . $mail->ErrorInfo);
        return ['ok' => false, 'error' => $mail->ErrorInfo];
    }
}

function ws_build_mail(array $cfg, array $msg): PHPMailer
{
    $mail = new PHPMailer(true);
    $mail->CharSet = PHPMailer::CHARSET_UTF8;
    $mail->Encoding = PHPMailer::ENCODING_BASE64;
    $mail->setFrom((string) $cfg['mail_from'], (string) $cfg['mail_from_name']);
    $mail->addAddress($msg['to'], $msg['to_name'] ?? '');
    if (!empty($msg['reply_to'])) {
        $mail->addReplyTo($msg['reply_to'], $msg['reply_to_name'] ?? '');
    }
    $mail->Subject = $msg['subject'];
    $mail->isHTML(true);
    $mail->Body = $msg['html'];
    $mail->AltBody = $msg['text'];

    foreach ($msg['attachments'] ?? [] as $att) {
        $mime = $att['mime'] ?? '';
        if (isset($att['data'])) {
            $mail->addStringAttachment($att['data'], $att['name'], PHPMailer::ENCODING_BASE64, $mime);
        } elseif (isset($att['path'])) {
            $mail->addAttachment($att['path'], $att['name'], PHPMailer::ENCODING_BASE64, $mime);
        }
    }
    return $mail;
}

function ws_use_smtp(PHPMailer $mail, array $smtp): void
{
    $mail->isSMTP();
    $mail->Host = (string) $smtp['host'];
    $mail->Port = (int) $smtp['port'];
    $mail->SMTPAuth = true;
    $mail->Username = (string) $smtp['username'];
    $mail->Password = (string) $smtp['password'];
    $mail->SMTPSecure = ($smtp['secure'] ?? 'ssl') === 'tls' ? PHPMailer::ENCRYPTION_STARTTLS : PHPMailer::ENCRYPTION_SMTPS;
    $mail->Timeout = 20;
}

/** Dry-Run: Mail vollständig aufbauen und als .eml ablegen statt senden. */
function ws_mail_dry_run(array $cfg, PHPMailer $mail, array $msg): array
{
    try {
        $mail->preSend();
        $dir = rtrim((string) $cfg['data_dir'], '/') . '/mail-log';
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $slug = preg_replace('/[^a-z0-9]+/i', '-', $msg['to']);
        $file = sprintf('%s/%s_%s_%s.eml', $dir, date('Ymd-His'), substr(bin2hex(random_bytes(3)), 0, 6), $slug);
        file_put_contents($file, $mail->getSentMIMEMessage());
        ws_log('Dry-Run: Mail an ' . $msg['to'] . ' -> ' . basename($file));
        return ['ok' => true, 'error' => ''];
    } catch (Throwable $e) {
        ws_log('Dry-Run fehlgeschlagen: ' . $e->getMessage());
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}
