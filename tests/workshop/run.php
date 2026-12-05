<?php
/**
 * Integrationstests für den Zahlungsablauf der Workshop-Anmeldung (Dry-Run).
 *
 * Startet eine Kopie von workshop/ mit eigener Test-Config auf einem lokalen PHP-Server:
 * Mails als .eml (mail_mode log), PayPal gemockt (paypal.mode mock), Datum per today_override.
 * Echte Zugangsdaten oder Mails werden nicht benutzt.
 *
 *   php tests/workshop/run.php
 *
 * Wird nicht ins Upload-Paket übernommen (.deploy/build.sh).
 */
declare(strict_types=1);

const PORT = 8879;
const BASE = 'http://127.0.0.1:' . PORT;
const ADMIN_PW = 'test-admin-pw';
const SECRET = 'test-link-secret-0123456789';

$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/ws-test-' . bin2hex(random_bytes(4));
$site = $tmp . '/site';
$data = $tmp . '/data';

$failures = 0;
$passes = 0;

function check(bool $ok, string $label, string $detail = ''): void
{
    global $failures, $passes;
    if ($ok) {
        $passes++;
        echo "  ok   {$label}\n";
    } else {
        $failures++;
        echo "  FAIL {$label}" . ($detail !== '' ? " – {$detail}" : '') . "\n";
    }
}

function section(string $title): void
{
    echo "\n== {$title}\n";
}

// ---------- Aufbau ----------

function copy_dir(string $from, string $to, array $skip = []): void
{
    mkdir($to, 0755, true);
    foreach (scandir($from) as $item) {
        if ($item === '.' || $item === '..' || in_array($item, $skip, true)) {
            continue;
        }
        $src = $from . '/' . $item;
        is_dir($src) ? copy_dir($src, $to . '/' . $item) : copy($src, $to . '/' . $item);
    }
}

copy_dir($root . '/workshop', $site . '/workshop', ['config.php']);
foreach (['style.css', 'main.js'] as $f) {
    copy($root . '/' . $f, $site . '/' . $f);
}
copy_dir($root . '/partials', $site . '/partials');
mkdir($site . '/assets', 0755, true);
copy($root . '/assets/logo.jpg', $site . '/assets/logo.jpg');
mkdir($data, 0755, true);

function write_config(array $overrides): void
{
    global $root, $site, $data;
    $cfg = require $root . '/workshop/config.example.php';
    $cfg = array_replace_recursive($cfg, [
        'mail_mode'      => 'log',
        'admin_password' => ADMIN_PW,
        'link_secret'    => SECRET,
        'notify_email'   => 'verein@example.org',
        'bank'           => ['iban' => 'DE02 1203 0000 0000 2020 51', 'bic' => 'BYLADEM1001', 'name' => 'Testbank'],
        'paypal'         => ['mode' => 'mock', 'client_id' => '', 'secret' => '', 'webhook_id' => 'WH-TEST'],
        'data_dir'       => $data,
    ], $overrides);
    file_put_contents($site . '/workshop/config.php', '<?php return ' . var_export($cfg, true) . ';');
}

function set_day(string $day, array $extra = []): void
{
    write_config(['today_override' => $day] + $extra);
}

set_day('2026-12-10');

$server = proc_open(
    [PHP_BINARY, '-d', 'opcache.enable=0', '-d', 'opcache.enable_cli=0', '-S', '127.0.0.1:' . PORT, '-t', $site],
    [0 => ['file', '/dev/null', 'r'], 1 => ['file', $tmp . '/server.log', 'a'], 2 => ['file', $tmp . '/server.log', 'a']],
    $pipes
);
register_shutdown_function(static function () use ($server, $tmp): void {
    proc_terminate($server);
    exec('rm -rf ' . escapeshellarg($tmp));
});
for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', PORT) === false; $i++) {
    usleep(100000);
}

// ---------- HTTP ----------

/** @return array{status:int, headers:array<string,string>, body:string} */
function http(string $method, string $path, array $opts = []): array
{
    $ch = curl_init(BASE . $path);
    $headers = $opts['headers'] ?? [];
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => 30,
    ]);
    if (isset($opts['json'])) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, is_string($opts['json']) ? $opts['json'] : json_encode($opts['json']));
        $headers[] = 'Content-Type: application/json';
    } elseif (isset($opts['form'])) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $opts['form']);
    }
    if (isset($opts['cookie'])) {
        curl_setopt($ch, CURLOPT_COOKIE, $opts['cookie']);
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $raw = (string) curl_exec($ch);
    $size = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $hdrs = [];
    foreach (explode("\r\n", substr($raw, 0, $size)) as $line) {
        if (str_contains($line, ':')) {
            [$k, $v] = explode(':', $line, 2);
            $hdrs[strtolower(trim($k))] = trim($v);
        }
    }
    return ['status' => $status, 'headers' => $hdrs, 'body' => substr($raw, $size)];
}

function json_of(array $res): array
{
    return json_decode($res['body'], true) ?: [];
}

function register(string $name, string $payment, string $email): array
{
    global $root, $data;
    @unlink($data . '/ratelimit.json'); // Rate-Limit (5/h) gilt nicht für Tests
    $doc = $root . '/assets/workshop/verschwiegenheitserklaerung-workshop-ingolstadt.pdf';
    return http('POST', '/workshop/anmelden.php', ['form' => [
        'vorname' => $name, 'nachname' => 'Test', 'strasse' => 'Teststraße 1', 'plz_ort' => '85049 Ingolstadt',
        'telefon' => '0841 123456', 'email' => $email, 'bedingungen' => '1', 'zahlungsart' => $payment,
        'doc_anmeldung' => new CURLFile($doc, 'application/pdf', 'a.pdf'),
        'doc_verschwiegenheit' => new CURLFile($doc, 'application/pdf', 'b.pdf'),
        'doc_einwilligung' => new CURLFile($doc, 'application/pdf', 'c.pdf'),
    ]]);
}

// ---------- Daten ----------

function rows(): array
{
    global $data;
    $file = $data . '/anmeldungen.csv';
    if (!is_file($file)) {
        return [];
    }
    $h = fopen($file, 'r');
    $header = null;
    $out = [];
    while (($cells = fgetcsv($h, 0, ';', '"', '')) !== false) {
        if ($header === null) {
            $cells[0] = preg_replace('/^\xEF\xBB\xBF/', '', $cells[0]);
            $header = $cells;
            continue;
        }
        $row = array_combine($header, $cells);
        $out[$row['nr']] = $row;
    }
    fclose($h);
    return $out;
}

function row(string $nr): array
{
    return rows()[$nr] ?? [];
}

/** @return list<string> */
function mail_files(): array
{
    global $data;
    $files = glob($data . '/mail-log/*.eml') ?: [];
    sort($files);
    return $files;
}

/** Mails seit dem letzten Aufruf */
function new_mails(): array
{
    static $seen = [];
    $out = [];
    foreach (mail_files() as $f) {
        if (!isset($seen[$f])) {
            $seen[$f] = true;
            $out[] = parse_eml((string) file_get_contents($f));
        }
    }
    return $out;
}

/** @return array{to:string, subject:string, text:string, attachments:array<string,string>} */
function parse_eml(string $raw): array
{
    [$head] = explode("\r\n\r\n", $raw, 2);
    $head = preg_replace("/\r\n[ \t]+/", ' ', $head);
    preg_match('/^To: (.*)$/mi', $head, $to);
    preg_match('/^Subject: (.*)$/mi', $head, $subj);
    $mail = ['to' => $to[1] ?? '', 'subject' => iconv_mime_decode($subj[1] ?? '', 0, 'UTF-8'), 'text' => '', 'attachments' => []];
    preg_match_all('/boundary="([^"]+)"/', $raw, $b);
    $parts = [$raw];
    foreach ($b[1] as $boundary) {
        $next = [];
        foreach ($parts as $p) {
            foreach (explode('--' . $boundary, $p) as $piece) {
                $next[] = $piece;
            }
        }
        $parts = $next;
    }
    foreach ($parts as $part) {
        $split = preg_split("/\r\n\r\n/", ltrim($part, "\r\n"), 2);
        if (count($split) < 2) {
            continue;
        }
        [$ph, $pb] = $split;
        $decoded = stripos($ph, 'base64') !== false ? base64_decode(preg_replace('/\s+/', '', $pb)) : $pb;
        if (preg_match('/filename="?([^";\r\n]+)"?/i', $ph, $fn)) {
            $mail['attachments'][$fn[1]] = $decoded;
        } elseif (stripos($ph, 'text/plain') !== false) {
            $mail['text'] = str_replace("\u{00A0}", ' ', $decoded); // geschützte Leerzeichen (kein Umbruch)
        }
    }
    return $mail;
}

function pdf_text(string $pdf): string
{
    global $tmp;
    $f = $tmp . '/check.pdf';
    file_put_contents($f, $pdf);
    return (string) shell_exec('pdftotext -layout ' . escapeshellarg($f) . ' - 2>/dev/null');
}

function find_mail(array $mails, string $to, string $subjectPart): ?array
{
    foreach ($mails as $m) {
        if (str_contains($m['to'], $to) && str_contains($m['subject'], $subjectPart)) {
            return $m;
        }
    }
    return null;
}

function webhook(array $event, string $sig = 'sig-ok'): array
{
    return http('POST', '/workshop/paypal-webhook.php', [
        'json' => json_encode($event),
        'headers' => [
            'PAYPAL-AUTH-ALGO: SHA256withRSA',
            'PAYPAL-CERT-URL: https://api.paypal.com/v1/notifications/certs/CERT-TEST',
            'PAYPAL-TRANSMISSION-ID: ' . bin2hex(random_bytes(6)),
            'PAYPAL-TRANSMISSION-SIG: ' . $sig,
            'PAYPAL-TRANSMISSION-TIME: 2026-12-14T10:00:00Z',
        ],
    ]);
}

function capture_event(string $eventId, string $captureId, string $nr, string $orderId, string $value): array
{
    return [
        'id' => $eventId,
        'event_type' => 'PAYMENT.CAPTURE.COMPLETED',
        'resource' => [
            'id' => $captureId, 'status' => 'COMPLETED', 'custom_id' => $nr,
            'amount' => ['currency_code' => 'EUR', 'value' => $value],
            'supplementary_data' => ['related_ids' => ['order_id' => $orderId]],
        ],
    ];
}

function pay_params(string $location): array
{
    parse_str((string) parse_url($location, PHP_URL_QUERY), $q);
    return ['id' => $q['id'] ?? '', 't' => $q['t'] ?? ''];
}

function mock_override(?array $override): void
{
    global $data;
    $file = $data . '/paypal-mock/capture-override.json';
    @mkdir(dirname($file), 0755, true);
    $override === null ? @unlink($file) : file_put_contents($file, json_encode($override));
}

function order_amount(string $orderId): string
{
    global $data;
    $orders = json_decode((string) @file_get_contents($data . '/paypal-orders.json'), true) ?: [];
    return (string) ($orders[$orderId]['amount'] ?? '');
}

// =====================================================================
section('Status und Formular');
$status = json_of(http('GET', '/workshop/status.php'));
check(($status['paypal'] ?? null) === true, 'status.php meldet PayPal verfügbar (Mock)');
$res = http('POST', '/workshop/anmelden.php', ['form' => ['vorname' => 'X']]);
check($res['status'] === 422 && str_contains($res['body'], 'Bitte wähle eine Zahlungsart'), 'Zahlungsart ist Pflichtfeld');

// =====================================================================
section('Überweisung: Anmeldung 05.12. (Frühbucher, Vorlage A)');
set_day('2026-12-05');
$res = register('Ayse', 'ueberweisung', 'ayse@example.org');
$loc = $res['headers']['location'] ?? '';
check($res['status'] === 303 && str_starts_with($loc, 'danke.php?id=WS-2026-001&t=') && !str_contains($loc, '@'), 'Weiterleitung auf signierte Danke-Seite, keine E-Mail in der URL', $loc);
$r = row('WS-2026-001');
check(($r['zahlungsart'] ?? '') === 'ueberweisung', 'Zahlungsart gespeichert');
check(($r['rechnung_nr'] ?? '') === 'RE-WS-2026-001' && ($r['rechnung_datum'] ?? '') === '2026-12-05', 'Rechnung RE-WS-2026-001 sofort, Rechnungsdatum = Anmeldetag', $r['rechnung_nr'] ?? '');
check(($r['betrag'] ?? '') === '139.50' && ($r['tarif'] ?? '') === 'frueh' && ($r['zahlungsziel'] ?? '') === '2026-12-19', 'Frühbucher 139,50 €, zahlbar bis 19.12.2026 (+14 Tage)', ($r['zahlungsziel'] ?? ''));
check(str_starts_with($r['rechnung_gesendet'] ?? '', '2026-12-05'), 'Rechnung als versendet markiert', $r['rechnung_gesendet'] ?? '');
$mails = new_mails();
check(count($mails) === 3, '3 Mails: Teilnehmer, Kopie Verein, Anmeldung Verein', (string) count($mails));
$m = find_mail($mails, 'ayse@example.org', 'Ihre Rechnung zum Workshop am 25.12.');
check($m !== null && isset($m['attachments']['Rechnung-RE-WS-2026-001.pdf']), 'Betreff „Ihre Rechnung zum Workshop am 25.12.“, Rechnung als PDF');
check($m !== null && str_contains($m['text'], 'Zahlbar bis: 19.12.2026') && str_contains($m['text'], 'IBAN: DE02 1203 0000 0000 2020 51') && str_contains($m['text'], 'Verwendungszweck: RE-WS-2026-001'), 'Mailtext mit Zahlungsziel und Bankdaten');
$copy = find_mail($mails, 'verein@example.org', 'Kopie: Ihre Rechnung zum Workshop am 25.12.');
check($copy !== null && isset($copy['attachments']['Rechnung-RE-WS-2026-001.pdf']), 'Kopie mit Rechnung an den Verein');
$club = find_mail($mails, 'verein@example.org', 'Workshop-Anmeldung WS-2026-001 (Überweisung)');
check($club !== null && count($club['attachments']) === 3 && str_contains($club['text'], 'Zahlungsart: Überweisung'), 'Vereinsmail mit 3 Dokumenten und Zahlungsart');
$pdf = pdf_text($m['attachments']['Rechnung-RE-WS-2026-001.pdf'] ?? '');
check(str_contains($pdf, 'RE-WS-2026-001') && str_contains($pdf, 'WS-2026-001'), 'PDF: Rechnungs- und Anmeldenummer');
check(preg_match('/Rechnungsdatum\s+05\.12\.2026/', $pdf) === 1 && preg_match('/Leistungsdatum\s+25\.12\.2026/', $pdf) === 1, 'PDF: Rechnungsdatum 05.12., Leistungsdatum 25.12.');
check(str_contains($pdf, 'Zahlbar bis 19.12.2026 ohne Abzug') && str_contains($pdf, 'Bitte überweisen Sie den Betrag an:'), 'PDF: Zahlungsziel und Überweisungsblock');
check(preg_match('/Verwendungszweck\s+RE-WS-2026-001/', $pdf) === 1 && str_contains($pdf, 'DE02 1203 0000 0000 2020 51'), 'PDF: Bankverbindung, Verwendungszweck = Rechnungsnummer');
check(str_contains($pdf, 'Serhat Yabancı') && str_contains($pdf, '11–17 Uhr') && str_contains($pdf, 'İlişkilerde Denge'), 'PDF: Position mit türkischen Sonderzeichen');
check(!str_contains($pdf, 'dankend erhalten') && !str_contains($pdf, 'bezahlt') && !str_contains($pdf, 'Nachforderung') && !str_contains($pdf, 'Bei Zahlungseingang nach'), 'PDF: kein Bezahlt-Vermerk, keine Nachforderung');
$thanks = http('GET', '/workshop/' . $loc);
check($thanks['status'] === 200 && str_contains($thanks['body'], 'Vielen Dank für Ihre Anmeldung!') && str_contains($thanks['body'], 'a***@example.org') && !str_contains($thanks['body'], 'ayse@example.org'), 'Danke-Seite: maskierte E-Mail aus der Anmeldung');
check(str_contains($thanks['body'], 'Spam') && str_contains($thanks['body'], '139,50') && str_contains($thanks['body'], '19.12.2026') && str_contains($thanks['body'], 'RE-WS-2026-001') && str_contains($thanks['body'], '0841&nbsp;95169774'), 'Danke-Seite: Betrag, Zahlungsziel, Verwendungszweck, Kontakt');
check(str_contains($thanks['body'], '<section class="ws-block" lang="tr">') && str_contains($thanks['body'], 'Kaydınız için teşekkür ederiz!')
    && str_contains($thanks['body'], 'Faturanız az önce <strong class="nowrap">a***@example.org</strong> adresine gönderildi. Lütfen e-posta kutunuzu kontrol edin. E-postayı bulamazsanız lütfen spam (istenmeyen) klasörünü de kontrol edin.'),
    'Danke-Seite: türkischer Block mit lang="tr" und maskierter E-Mail');
check(str_contains($thanks['body'], 'Betrag / <span lang="tr">Tutar</span>') && str_contains($thanks['body'], 'Zahlbar bis / <span lang="tr">Son ödeme tarihi</span>')
    && str_contains($thanks['body'], 'Verwendungszweck / <span lang="tr">Havale açıklaması</span>') && str_contains($thanks['body'], 'Fragen? / <span lang="tr">Sorularınız mı var?</span>'),
    'Danke-Seite: zweisprachige Labels und Kontaktzeile');
$bad = http('GET', '/workshop/danke.php?id=WS-2026-001&t=falsch');
check($bad['status'] === 200 && !str_contains($bad['body'], 'a***@') && !str_contains($bad['body'], 'RE-WS-2026-001'), 'Danke-Seite mit falscher Signatur: keine Daten');

// =====================================================================
section('Überweisung: Anmeldung 13.12. vs. 14.12., Zahlungsziel-Grenze 23.12.');
set_day('2026-12-13');
register('Bora', 'ueberweisung', 'bora@example.org');
$r = row('WS-2026-002');
check(($r['betrag'] ?? '') === '139.50' && ($r['tarif'] ?? '') === 'frueh', 'Anmeldung 13.12.: Frühbucherpreis 139,50 €');
check(($r['zahlungsziel'] ?? '') === '2026-12-23', 'Anmeldung 13.12.: Zahlungsziel höchstens 23.12.2026', $r['zahlungsziel'] ?? '');
set_day('2026-12-14');
register('Can', 'ueberweisung', 'can@example.org');
$r = row('WS-2026-003');
check(($r['rechnung_nr'] ?? '') === 'RE-WS-2026-003' && ($r['betrag'] ?? '') === '155.00' && ($r['tarif'] ?? '') === 'regulaer', 'Anmeldung 14.12.: regulärer Preis 155,00 €');
check(($r['zahlungsziel'] ?? '') === '2026-12-23', 'Anmeldung 14.12.: Zahlungsziel 23.12.2026');
$m = find_mail(new_mails(), 'can@example.org', 'Ihre Rechnung');
$pdf = pdf_text($m['attachments']['Rechnung-RE-WS-2026-003.pdf'] ?? '');
check(str_contains($pdf, 'Zahlbar bis 23.12.2026 ohne Abzug') && str_contains($pdf, '155,00') && str_contains($pdf, 'Regulärer Preis'), 'PDF: 155,00 €, zahlbar bis 23.12.');
$due = static function (string $day) use ($tmp): string {
    return trim((string) shell_exec(sprintf('cd %s && php -r %s', escapeshellarg($tmp . '/site/workshop'),
        escapeshellarg('require "inc/bootstrap.php"; echo ws_transfer_due_date(ws_config(), new DateTimeImmutable(' . var_export($day, true) . '));'))));
};
check($due('2026-12-08') === '2026-12-22' && $due('2026-12-09') === '2026-12-23' && $due('2026-12-10') === '2026-12-23' && $due('2026-12-20') === '2026-12-23', 'Zahlungsziel: +14 Tage, nie nach dem 23.12.');

// =====================================================================
section('PayPal: Frühbucher-Anmeldung, Zahlung erst nach dem 13.12. (Vorlage B)');
set_day('2026-12-10');
$res = register('Deniz', 'paypal', 'deniz@example.org');
$loc = $res['headers']['location'] ?? '';
check($res['status'] === 303 && str_contains($loc, '/workshop/bezahlen.php?id=WS-2026-004&t='), 'Weiterleitung auf signierte Zahlungsseite', $loc);
$r = row('WS-2026-004');
check(($r['zahlungsart'] ?? '') === 'paypal' && ($r['rechnung_nr'] ?? 'x') === '' && ($r['bezahlt_am'] ?? 'x') === '' && ($r['betrag'] ?? '') === '139.50', 'Noch keine Rechnungsnummer, Betrag 139,50 € aus der Anmeldung');
$mails = new_mails();
$conf = find_mail($mails, 'deniz@example.org', 'Anmeldebestätigung zum Workshop am 25.12. – WS-2026-004');
check($conf !== null && $conf['attachments'] === [] && str_contains($conf['text'], 'bezahlen.php?id=WS-2026-004'), 'Anmeldebestätigung ohne Rechnung, mit Zahlungslink');
check($conf !== null && str_contains($conf['text'], '139,50') && str_contains($conf['text'], 'Nach der Zahlung erhalten Sie Ihre Rechnung per E-Mail.'), 'Bestätigung nennt Betrag und Rechnungs-Hinweis');
check(find_mail($mails, 'verein@example.org', 'WS-2026-004 (PayPal)') !== null, 'Vereinsmail mit Zahlungsart PayPal');
$p4 = pay_params($loc);
$page = http('GET', '/workshop/bezahlen.php?id=WS-2026-004&t=' . $p4['t']);
check($page['status'] === 200 && str_contains($page['body'], '139,50') && str_contains($page['body'], 'data-mode="mock"'), 'Zahlungsseite zeigt Betrag und Buttons');
$tPage = http('GET', '/workshop/danke.php?id=WS-2026-004&t=' . $p4['t']);
check($tPage['status'] === 303 && str_contains($tPage['headers']['location'] ?? '', 'bezahlen.php?id=WS-2026-004'), 'Danke-Seite vor der Zahlung: zurück zur Zahlungsseite');
check(http('GET', '/workshop/bezahlen.php?id=WS-2026-004&t=falsch')['status'] === 404, 'Falsche Signatur: 404');
check(http('POST', '/workshop/create-order.php', ['json' => ['id' => 'WS-2026-004', 't' => 'falsch']])['status'] === 403, 'create-order mit falscher Signatur: 403');
$order = json_of(http('POST', '/workshop/create-order.php', ['json' => $p4 + ['amount' => '1.00', 'value' => '1.00']]));
check(isset($order['orderID']) && order_amount($order['orderID']) === '139.50', 'Order über 139,50 € (Betrag aus dem Browser ignoriert)');
check(row('WS-2026-004')['bezahlt_am'] === '' && new_mails() === [], 'Abgebrochene Zahlung: nichts gebucht, keine Mail');
$cap = http('POST', '/workshop/capture-order.php', ['json' => $p4 + ['orderID' => 'MOCKUNBEKANNT1']]);
check($cap['status'] === 400 && (json_of($cap)['ok'] ?? true) === false, 'Unbekannte Order wird abgelehnt');
check(str_contains(http('GET', '/workshop/bezahlen.php?id=WS-2026-004&t=' . $p4['t'])['body'], 'data-ws-mock-pay'), 'Nach Abbruch erneut bezahlbar');

// Zahlung erst am 14.12. -> bleibt Frühbucherpreis (Anmeldedatum entscheidet)
set_day('2026-12-14');
$order = json_of(http('POST', '/workshop/create-order.php', ['json' => $p4]));
check(order_amount($order['orderID'] ?? '') === '139.50', 'Zahlung am 14.12.: Order bleibt 139,50 €');
$cap = json_of(http('POST', '/workshop/capture-order.php', ['json' => $p4 + ['orderID' => $order['orderID'] ?? '']]));
check(($cap['ok'] ?? false) === true && ($cap['redirect'] ?? '') === 'danke.php?id=WS-2026-004&t=' . $p4['t'], 'Capture erfolgreich, weiter zur signierten Danke-Seite', $cap['redirect'] ?? '');
$r = row('WS-2026-004');
check($r['bezahlt_am'] === '2026-12-14' && str_starts_with($r['transaktion_id'], 'MOCKCAP') && $r['betrag'] === '139.50' && $r['tarif'] === 'frueh', 'Zahlung gebucht: 139,50 € Frühbucher, bezahlt am 14.12.');
check($r['rechnung_nr'] === 'RE-WS-2026-004' && $r['rechnung_datum'] === '2026-12-14', 'Rechnungsnummer erst jetzt, Rechnungsdatum = Zahlungsdatum', $r['rechnung_nr']);
$mails = new_mails();
$inv = find_mail($mails, 'deniz@example.org', 'Zahlung erhalten – Ihre Rechnung');
check($inv !== null && isset($inv['attachments']['Rechnung-RE-WS-2026-004.pdf']), 'Mail „Zahlung erhalten – Ihre Rechnung“ mit PDF');
check(find_mail($mails, 'verein@example.org', 'Kopie: Zahlung erhalten – Ihre Rechnung') !== null, 'Kopie an den Verein');
$pdf = pdf_text($inv['attachments']['Rechnung-RE-WS-2026-004.pdf'] ?? '');
check(str_contains($pdf, 'Rechnung – bezahlt') && str_contains($pdf, 'Betrag dankend erhalten am 14.12.2026 per PayPal') && str_contains($pdf, $r['transaktion_id']), 'PDF: „Rechnung – bezahlt“, Vermerk mit Transaktions-ID');
check(preg_match('/Rechnungsdatum\s+14\.12\.2026/', $pdf) === 1 && preg_match('/Leistungsdatum\s+25\.12\.2026/', $pdf) === 1, 'PDF: Rechnungsdatum = Zahlungsdatum, Leistungsdatum 25.12.');
check(!str_contains($pdf, 'Zahlbar bis') && !str_contains($pdf, 'Bitte überweisen') && str_contains($pdf, '139,50'), 'PDF: keine Zahlungsaufforderung, Betrag 139,50 €');
$tPage = http('GET', '/workshop/danke.php?id=WS-2026-004&t=' . $p4['t']);
check(str_contains($tPage['body'], 'Ödemeniz alındı!') && str_contains($tPage['body'], 'Faturanız <strong class="nowrap">d***@example.org</strong> adresine gönderildi. Lütfen spam klasörü dahil e-posta kutunuzu kontrol edin.'), 'Danke-Seite PayPal: türkischer Text');
check($tPage['status'] === 200 && str_contains($tPage['body'], 'Zahlung erhalten!') && str_contains($tPage['body'], 'd***@example.org') && !str_contains($tPage['body'], 'deniz@example.org'), 'Danke-Seite nach Zahlung mit maskierter E-Mail');
$again = json_of(http('POST', '/workshop/capture-order.php', ['json' => $p4 + ['orderID' => $order['orderID'] ?? '']]));
check(($again['ok'] ?? false) === true && new_mails() === [] && row('WS-2026-004')['rechnung_nr'] === 'RE-WS-2026-004', 'Zweites Capture: keine doppelte Rechnung');
check(str_contains(http('GET', '/workshop/bezahlen.php?id=WS-2026-004&t=' . $p4['t'])['body'], 'Zahlung bereits eingegangen'), 'Zahlungsseite meldet „bereits bezahlt“');
check(http('POST', '/workshop/create-order.php', ['json' => $p4])['status'] === 409, 'Keine neue Order für bezahlte Anmeldung');

// =====================================================================
section('Webhook: Browser geschlossen, Doppel-Webhook, Signatur');
set_day('2026-12-11');
$p5 = pay_params(register('Elif', 'paypal', 'elif@example.org')['headers']['location'] ?? '');
new_mails();
$order5 = json_of(http('POST', '/workshop/create-order.php', ['json' => $p5]))['orderID'] ?? '';
check(order_amount($order5) === '139.50', 'Order WS-2026-005 über 139,50 €');
$event = capture_event('WH-EVT-1', 'CAPWEBHOOK0001', 'WS-2026-005', $order5, '139.50');
$res = webhook($event, 'invalid');
check($res['status'] === 400 && row('WS-2026-005')['bezahlt_am'] === '', 'Ungültige Signatur: 400, nichts gebucht');
$res = webhook($event);
check($res['status'] === 200 && (json_of($res)['status'] ?? '') === 'ok', 'Webhook bucht Zahlung (Browser geschlossen)', $res['body']);
$r = row('WS-2026-005');
check($r['transaktion_id'] === 'CAPWEBHOOK0001' && $r['rechnung_nr'] === 'RE-WS-2026-005' && $r['tarif'] === 'frueh', 'Rechnung RE-WS-2026-005, Frühbucher');
$mails = new_mails();
check(count($mails) === 2 && find_mail($mails, 'elif@example.org', 'Zahlung erhalten – Ihre Rechnung RE-WS-2026-005') !== null, 'Rechnung + Kopie versendet');
$res = webhook($event);
check((json_of($res)['status'] ?? '') === 'duplicate event' && new_mails() === [], 'Doppel-Webhook (gleiche Event-ID): ignoriert');
$event['id'] = 'WH-EVT-2';
$res = webhook($event);
check((json_of($res)['status'] ?? '') === 'already processed' && new_mails() === [], 'Neuer Webhook, gleiche Transaktion: keine zweite Rechnung');
check(count(array_filter(rows(), static fn(array $x): bool => $x['rechnung_nr'] === 'RE-WS-2026-005')) === 1, 'Rechnungsnummer genau einmal vergeben');
$res = webhook(['id' => 'WH-EVT-3', 'event_type' => 'PAYMENT.CAPTURE.REFUNDED', 'resource' => []]);
check((json_of($res)['status'] ?? '') === 'ignored', 'Andere Event-Typen werden ignoriert');

// =====================================================================
section('Falscher Betrag, PENDING, abgelehnte Zahlungsquelle');
$p6 = pay_params(register('Fatma', 'paypal', 'fatma@example.org')['headers']['location'] ?? '');
new_mails();
$order6 = json_of(http('POST', '/workshop/create-order.php', ['json' => $p6]))['orderID'] ?? '';
$res = webhook(capture_event('WH-EVT-4', 'CAPWRONG0001', 'WS-2026-006', $order6, '1.00'));
check((json_of($res)['status'] ?? '') === 'rejected' && row('WS-2026-006')['bezahlt_am'] === '', 'Webhook mit falschem Betrag: nicht gebucht');
$alert = find_mail(new_mails(), 'verein@example.org', 'Zahlung nicht gebucht');
check($alert !== null && str_contains($alert['text'], 'Betrag 1.00 EUR statt 139.50 EUR'), 'Hinweis-Mail an den Verein');
$res = webhook(capture_event('WH-EVT-5', 'CAPWRONG0002', 'WS-2026-001', $order6, '139.50'));
check((json_of($res)['status'] ?? '') === 'rejected' && row('WS-2026-001')['bezahlt_am'] === '', 'Falsche Anmeldenummer (custom_id): nicht gebucht');
new_mails();
mock_override(['value' => '1.00']);
$cap = http('POST', '/workshop/capture-order.php', ['json' => $p6 + ['orderID' => $order6]]);
check($cap['status'] === 422 && (json_of($cap)['ok'] ?? true) === false && row('WS-2026-006')['bezahlt_am'] === '', 'Capture mit falschem Betrag: abgelehnt');
check(find_mail(new_mails(), 'verein@example.org', 'nicht gebucht') !== null, 'Hinweis-Mail an den Verein (Capture)');
mock_override(['status' => 'PENDING']);
$order6b = json_of(http('POST', '/workshop/create-order.php', ['json' => $p6]))['orderID'] ?? '';
$cap = json_of(http('POST', '/workshop/capture-order.php', ['json' => $p6 + ['orderID' => $order6b]]));
check(($cap['pending'] ?? false) === true && row('WS-2026-006')['bezahlt_am'] === '', 'PENDING: noch nicht gebucht, Hinweis an Nutzer');
mock_override(['issue' => 'INSTRUMENT_DECLINED']);
$order6c = json_of(http('POST', '/workshop/create-order.php', ['json' => $p6]))['orderID'] ?? '';
$cap = json_of(http('POST', '/workshop/capture-order.php', ['json' => $p6 + ['orderID' => $order6c]]));
check(($cap['restart'] ?? false) === true, 'Abgelehnte Zahlungsquelle: Neustart im PayPal-Fenster');
mock_override(null);
new_mails();
$res = webhook(capture_event('WH-EVT-6', 'CAPUNKNOWN01', 'WS-2026-006', 'MOCKGIBTSNICHT', '139.50'));
check($res['status'] === 500 && row('WS-2026-006')['bezahlt_am'] === '', 'Webhook mit unbekannter Order: 500, PayPal wiederholt später');
new_mails();

// =====================================================================
section('Admin: überfällig, Erinnerung, keine Nachforderung');
set_day('2026-12-20');
$login = http('POST', '/workshop/admin.php', ['form' => ['action' => 'login', 'password' => ADMIN_PW]]);
preg_match('/ws_admin=([^;]+)/', $login['headers']['set-cookie'] ?? '', $c);
$cookie = 'ws_admin=' . ($c[1] ?? '');
$admin = http('GET', '/workshop/admin.php', ['cookie' => $cookie]);
preg_match('/name="csrf" value="([^"]+)"/', $admin['body'], $t);
$csrf = $t[1] ?? '';
check($csrf !== '' && str_contains($admin['body'], '<th>Zahlungsart</th>') && str_contains($admin['body'], '<th>Rechnungsnr.</th>'), 'Admin zeigt Spalten');
check(substr_count($admin['body'], 'class="is-overdue"') === 1 && str_contains($admin['body'], 'Erinnerung senden (1)'), 'Eine Rechnung überfällig (RE-WS-2026-001, Ziel 19.12.), Button „Erinnerung senden“');
check(!str_contains($admin['body'], 'Nachforderung'), 'Keine Nachforderung im Admin');
$res = http('POST', '/workshop/admin.php', ['cookie' => $cookie, 'form' => ['csrf' => $csrf, 'action' => 'reminder']]);
check(str_contains($res['body'], 'Versand abgebrochen') && new_mails() === [], 'Erinnerung ohne Bestätigung: kein Versand');
$res = http('POST', '/workshop/admin.php', ['cookie' => $cookie, 'form' => ['csrf' => $csrf, 'action' => 'reminder', 'confirm' => 'ja']]);
$mails = new_mails();
$rem = find_mail($mails, 'ayse@example.org', 'Zahlungserinnerung – Rechnung RE-WS-2026-001');
check(count($mails) === 1 && $rem !== null, 'Erinnerung genau an die überfällige Person');
check($rem !== null && str_contains($rem['text'], 'Bitte überweisen Sie 139,50 €') && !str_contains($rem['text'], '15,50') && str_contains($rem['text'], 'Verwendungszweck: RE-WS-2026-001'), 'Erinnerung über den Rechnungsbetrag, ohne Aufschlag');
http('POST', '/workshop/admin.php', ['cookie' => $cookie, 'form' => ['csrf' => $csrf, 'action' => 'reminder', 'confirm' => 'ja']]);
check(new_mails() === [] && str_starts_with(row('WS-2026-001')['erinnerung_gesendet'], '2026-12-20'), 'Zweiter Klick: keine zweite Erinnerung');

$form = ['csrf' => $csrf, 'action' => 'save', 'rows' => ['WS-2026-001', 'WS-2026-004'],
    'bezahlt_am' => ['WS-2026-001' => '2026-12-20', 'WS-2026-004' => '2026-01-01']];
http('POST', '/workshop/admin.php', ['cookie' => $cookie, 'form' => http_build_query($form)]);
check(row('WS-2026-001')['bezahlt_am'] === '2026-12-20', 'Überweisung: bezahlt am eingetragen');
check(row('WS-2026-004')['bezahlt_am'] === '2026-12-14', 'PayPal-Zahlungsdatum bleibt unverändert');
$admin = http('GET', '/workshop/admin.php', ['cookie' => $cookie]);
check(!str_contains($admin['body'], 'class="is-overdue"') && !str_contains($admin['body'], 'Nachforderung'), 'Späte Zahlung auf Frühbucher-Rechnung: erledigt, keine Nachforderung');
http('POST', '/workshop/admin.php', ['cookie' => $cookie, 'form' => ['csrf' => $csrf, 'action' => 'surcharge', 'confirm' => 'ja']]);
check(new_mails() === [], 'Alte Nachforderungs-Aktion verschickt nichts');
$res = http('GET', '/workshop/admin.php?action=invoice&nr=WS-2026-004&csrf=' . urlencode($csrf), ['cookie' => $cookie]);
check(str_starts_with($res['body'], '%PDF') && str_contains($res['headers']['content-disposition'] ?? '', 'Rechnung-RE-WS-2026-004.pdf'), 'Rechnung im Admin abrufbar');
$res = http('GET', '/workshop/admin.php?action=invoice&nr=WS-2026-006&csrf=' . urlencode($csrf), ['cookie' => $cookie]);
check(str_contains($res['body'], 'noch keine Rechnung'), 'Unbezahlte PayPal-Anmeldung: keine Rechnung');

// =====================================================================
section('PayPal: Anmeldung ab 14.12. = regulärer Preis');
set_day('2026-12-14');
$p7 = pay_params(register('Hakan', 'paypal', 'hakan@example.org')['headers']['location'] ?? '');
new_mails();
check((row('WS-2026-007')['betrag'] ?? '') === '155.00' && (row('WS-2026-007')['tarif'] ?? '') === 'regulaer', 'Anmeldung 14.12. per PayPal: 155,00 €');
$order7 = json_of(http('POST', '/workshop/create-order.php', ['json' => $p7]))['orderID'] ?? '';
check(order_amount($order7) === '155.00', 'Order über 155,00 €');

// =====================================================================
section('Ohne PayPal-Konfiguration');
set_day('2026-12-14', ['paypal' => ['mode' => 'sandbox', 'client_id' => 'TODO', 'secret' => 'TODO']]);
check((json_of(http('GET', '/workshop/status.php'))['paypal'] ?? null) === false, 'status.php: PayPal nicht verfügbar');
$res = register('Gül', 'paypal', 'guel@example.org');
check($res['status'] === 422 && str_contains($res['body'], 'PayPal ist gerade nicht möglich'), 'PayPal-Anmeldung wird abgelehnt');
check(http('POST', '/workshop/create-order.php', ['json' => $p6])['status'] === 503, 'create-order: 503');
check(http('POST', '/workshop/paypal-webhook.php', ['json' => '{}'])['status'] === 503, 'Webhook: 503');
set_day('2026-12-14', ['paypal' => ['mode' => 'mock'], 'mail_mode' => 'smtp']);
check((json_of(http('GET', '/workshop/status.php'))['paypal'] ?? null) === false, 'Mock ist ohne mail_mode log gesperrt');

section('CSV-Schutz');
set_day('2026-12-14');
@unlink($data . '/ratelimit.json');
$csvRes = http('POST', '/workshop/anmelden.php', ['form' => [
    'vorname' => '+1+cmd', 'nachname' => '-2+HYPERLINK("x")', 'strasse' => '=1+1', 'plz_ort' => '85049 Ingolstadt',
    'telefon' => '+49 841 1', 'email' => 'csv@example.org', 'bedingungen' => '1', 'zahlungsart' => 'ueberweisung',
    'doc_anmeldung' => new CURLFile($root . '/assets/workshop/verschwiegenheitserklaerung-workshop-ingolstadt.pdf', 'application/pdf', 'a.pdf'),
    'doc_verschwiegenheit' => new CURLFile($root . '/assets/workshop/verschwiegenheitserklaerung-workshop-ingolstadt.pdf', 'application/pdf', 'b.pdf'),
    'doc_einwilligung' => new CURLFile($root . '/assets/workshop/verschwiegenheitserklaerung-workshop-ingolstadt.pdf', 'application/pdf', 'c.pdf'),
]]);
check($csvRes['status'] === 303, 'Anmeldung mit Formel-Zeichen angenommen');
$csv = (string) file_get_contents($data . '/anmeldungen.csv');
check(str_contains($csv, "'+1+cmd") && str_contains($csv, "'-2+HYPERLINK") && str_contains($csv, "'=1+1") && str_contains($csv, '"+49 841 1"') && !str_contains($csv, "'+49"), 'Formeln in der CSV entschärft, Telefonnummer unverändert');
$csvNr = (string) array_key_last(rows());
$readBack = trim((string) shell_exec(sprintf('cd %s && php -r %s', escapeshellarg($tmp . '/site/workshop'),
    escapeshellarg('require "inc/bootstrap.php"; $r = ws_registry()->find(' . var_export($csvNr, true) . '); echo $r["vorname"] . "|" . $r["telefon"];'))));
check($readBack === '+1+cmd|+49 841 1', 'Beim Einlesen wieder Originalwert', $readBack);

$log = (string) @file_get_contents($tmp . '/server.log');
check(!preg_match('/PHP (Fatal|Warning|Deprecated|Notice)/', $log), 'Keine PHP-Warnungen im Server-Log', substr($log, 0, 500));

echo "\n{$passes} bestanden, {$failures} fehlgeschlagen\n";
exit($failures === 0 ? 0 : 1);
