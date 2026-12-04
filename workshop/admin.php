<?php
/**
 * Workshop-Verwaltung (nicht verlinkt, noindex): Anmeldungen, Zahlungsart, Rechnungen,
 * bezahlt am / anwesend, Zahlungserinnerungen, Nachforderungen, Teilnahmebescheinigungen.
 */
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/invoice.php';
require __DIR__ . '/inc/paypal_config.php';

const WS_LOGIN_MAX_FAILS = 5;
const WS_LOGIN_LOCK_SECONDS = 900;

header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

session_name('ws_admin');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => dirname($_SERVER['SCRIPT_NAME'] ?? '/workshop/admin.php') ?: '/',
    'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_start();

$cfg = ws_config();
$registry = ws_registry();
$password = (string) ($cfg['admin_password'] ?? '');

if ($password === '') {
    ws_admin_shell('Gesperrt', '<p>Der Admin-Bereich ist gesperrt. Bitte in <code>workshop/config.php</code> ein <code>admin_password</code> eintragen.</p>');
}

$action = (string) ($_POST['action'] ?? $_GET['action'] ?? '');

// ---------- Login / Logout ----------
if ($action === 'logout') {
    $_SESSION = [];
    session_destroy();
    header('Location: admin.php', true, 303);
    exit;
}

if (empty($_SESSION['ws_admin'])) {
    $error = '';
    if ($action === 'login') {
        $error = ws_admin_try_login($registry, $password, (string) ($_POST['password'] ?? ''));
        if ($error === '') {
            session_regenerate_id(true);
            $_SESSION['ws_admin'] = true;
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            header('Location: admin.php', true, 303);
            exit;
        }
    }
    ws_admin_shell('Anmeldung', ws_admin_login_form($error));
}

$csrf = (string) ($_SESSION['csrf'] ?? '');

// Schreibende Aktionen und Downloads nur mit gültigem Token
if ($action !== '' && !hash_equals($csrf, (string) ($_POST['csrf'] ?? $_GET['csrf'] ?? ''))) {
    http_response_code(400);
    ws_admin_shell('Fehler', '<p>Sitzung abgelaufen. <a href="admin.php">Neu laden</a></p>');
}

$flash = '';
switch ($action) {
    case 'save':
        $flash = ws_admin_save($registry, $_POST);
        break;
    case 'print':
        ws_admin_print($cfg, $registry);
        break;
    case 'cert':
        ws_admin_single_cert($cfg, $registry, (string) ($_GET['nr'] ?? ''));
        break;
    case 'invoice':
        ws_admin_invoice($cfg, $registry, (string) ($_GET['nr'] ?? ''));
        break;
    case 'csv':
        ws_admin_csv($registry);
        break;
    case 'send':
        if (($_POST['confirm'] ?? '') !== 'ja') {
            $flash = 'Versand abgebrochen: Bestätigung fehlt.';
            break;
        }
        $flash = ws_admin_send_certificates($cfg, $registry);
        break;
    case 'surcharge':
        if (($_POST['confirm'] ?? '') !== 'ja') {
            $flash = 'Versand abgebrochen: Bestätigung fehlt.';
            break;
        }
        $flash = ws_admin_send_surcharges($cfg, $registry);
        break;
    case 'reminder':
        if (($_POST['confirm'] ?? '') !== 'ja') {
            $flash = 'Versand abgebrochen: Bestätigung fehlt.';
            break;
        }
        $flash = ws_admin_send_reminders($cfg, $registry);
        break;
}

ws_admin_shell('Workshop-Anmeldungen', ws_admin_overview($cfg, $registry->all(), $csrf, $flash));

// ===========================================================================

function ws_admin_try_login(WsRegistry $registry, string $password, string $given): string
{
    $file = $registry->dir() . '/admin-login.json';
    $key = hash('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    return $registry->locked(static function () use ($file, $key, $password, $given): string {
        $data = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $entry = $data[$key] ?? ['fails' => 0, 'until' => 0];
        if ($entry['until'] > time()) {
            return 'Zu viele Fehlversuche. Bitte in 15 Minuten erneut versuchen.';
        }
        if (hash_equals($password, $given)) {
            unset($data[$key]);
            file_put_contents($file, json_encode($data), LOCK_EX);
            return '';
        }
        sleep(1);
        $fails = $entry['fails'] + 1;
        $data[$key] = [
            'fails' => $fails >= WS_LOGIN_MAX_FAILS ? 0 : $fails,
            'until' => $fails >= WS_LOGIN_MAX_FAILS ? time() + WS_LOGIN_LOCK_SECONDS : 0,
        ];
        file_put_contents($file, json_encode($data), LOCK_EX);
        return 'Passwort falsch.';
    });
}

function ws_admin_save(WsRegistry $registry, array $post): string
{
    $flags = ['anwesend', 'storniert'];
    $invalid = [];
    $registry->locked(static function () use ($registry, $post, $flags, &$invalid): void {
        $changes = [];
        foreach ($registry->all() as $row) {
            $nr = $row['nr'];
            if (!in_array($nr, (array) ($post['rows'] ?? []), true)) {
                continue; // nur Zeilen ändern, die im Formular standen
            }
            $change = [];
            foreach ($flags as $flag) {
                $change[$flag] = isset($post[$flag][$nr]) ? '1' : '0';
            }
            $date = trim((string) ($post['bezahlt_am'][$nr] ?? ''));
            if ($row['transaktion_id'] !== '') {
                // per PayPal gebucht: Zahlungsdatum kommt von PayPal und bleibt unverändert
            } elseif ($date === '' || ws_valid_date($date)) {
                $change['bezahlt_am'] = $date;
            } else {
                $invalid[] = $nr;
            }
            // "keine Nachforderung" setzen bzw. zurücknehmen (bereits versendete bleiben unangetastet)
            $sent = $row['nachforderung_gesendet'];
            if (isset($post['keine_nachforderung'][$nr]) && $sent === '') {
                $change['nachforderung_gesendet'] = 'entfällt';
            } elseif (!isset($post['keine_nachforderung'][$nr]) && $sent === 'entfällt') {
                $change['nachforderung_gesendet'] = '';
            }
            $changes[$nr] = $change;
        }
        $registry->update($changes);
    });
    return $invalid ? 'Gespeichert. Ungültiges Datum ignoriert bei: ' . implode(', ', $invalid) . '.' : 'Gespeichert.';
}

function ws_valid_date(string $date): bool
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return $d !== false && $d->format('Y-m-d') === $date;
}

/** Offene Nachforderungen: Überweisung auf Frühbucher-Rechnung erst nach dem Stichtag, noch nicht angeschrieben. */
function ws_admin_surcharge_due(array $cfg, array $rows): array
{
    $now = ws_now();
    return array_values(array_filter(
        $rows,
        static fn(array $r): bool => ws_needs_surcharge($cfg, $r, $now) && $r['nachforderung_gesendet'] === ''
    ));
}

function ws_admin_send_surcharges(array $cfg, WsRegistry $registry): string
{
    @set_time_limit(300);
    $sent = 0;
    $failed = [];
    foreach (ws_admin_surcharge_due($cfg, $registry->all()) as $row) {
        // Unter Sperre erneut prüfen und reservieren -> jede Mail nur einmal
        $claimed = $registry->locked(static function () use ($registry, $row): bool {
            $current = $registry->find($row['nr']);
            if ($current === null || $current['nachforderung_gesendet'] !== '') {
                return false;
            }
            $registry->update([$row['nr'] => ['nachforderung_gesendet' => 'wird-gesendet']]);
            return true;
        });
        if (!$claimed) {
            continue;
        }
        $result = ws_send_mail($cfg, ws_mail_surcharge($cfg, $row) + [
            'to' => $row['email'],
            'to_name' => $row['vorname'] . ' ' . $row['nachname'],
            'reply_to' => $cfg['org']['email'],
            'reply_to_name' => $cfg['org']['name'],
        ]);
        $registry->locked(static fn() => $registry->update([
            $row['nr'] => ['nachforderung_gesendet' => $result['ok'] ? date('Y-m-d H:i') : ''],
        ]));
        if ($result['ok']) {
            $sent++;
        } else {
            $failed[] = $row['vorname'] . ' ' . $row['nachname'];
        }
    }
    if ($sent === 0 && !$failed) {
        return 'Keine offenen Nachforderungen.';
    }
    return $sent . ' Nachforderung(en) versendet.' . ($failed ? ' Fehlgeschlagen: ' . implode(', ', $failed) . ' (erneut versuchbar).' : '');
}

/** Überfällige Rechnungen ohne bisherige Erinnerung */
function ws_admin_reminder_due(array $rows): array
{
    $now = ws_now();
    return array_values(array_filter(
        $rows,
        static fn(array $r): bool => ws_is_overdue($r, $now) && $r['erinnerung_gesendet'] === ''
    ));
}

function ws_admin_send_reminders(array $cfg, WsRegistry $registry): string
{
    @set_time_limit(300);
    $now = ws_now();
    $sent = 0;
    $failed = [];
    foreach (ws_admin_reminder_due($registry->all()) as $row) {
        // Unter Sperre erneut prüfen und reservieren -> jede Erinnerung nur einmal
        $claimed = $registry->locked(static function () use ($registry, $row, $now): bool {
            $current = $registry->find($row['nr']);
            if ($current === null || $current['erinnerung_gesendet'] !== '' || !ws_is_overdue($current, $now)) {
                return false;
            }
            $registry->update([$row['nr'] => ['erinnerung_gesendet' => 'wird-gesendet']]);
            return true;
        });
        if (!$claimed) {
            continue;
        }
        $mail = ws_mail_reminder($cfg, $row, $now);
        $result = ws_send_mail($cfg, $mail + [
            'to' => $row['email'],
            'to_name' => $row['vorname'] . ' ' . $row['nachname'],
            'reply_to' => $cfg['org']['email'],
            'reply_to_name' => $cfg['org']['name'],
        ]);
        $registry->locked(static fn() => $registry->update([
            $row['nr'] => ['erinnerung_gesendet' => $result['ok'] ? $now->format('Y-m-d H:i') : ''],
        ]));
        if ($result['ok']) {
            $sent++;
        } else {
            $failed[] = $row['vorname'] . ' ' . $row['nachname'];
        }
    }
    if ($sent === 0 && !$failed) {
        return 'Keine überfälligen Rechnungen ohne Erinnerung.';
    }
    return $sent . ' Zahlungserinnerung(en) versendet.' . ($failed ? ' Fehlgeschlagen: ' . implode(', ', $failed) . ' (erneut versuchbar).' : '');
}

/** @return list<array<string,string>> */
function ws_admin_paid(array $rows): array
{
    return array_values(array_filter($rows, static fn(array $r): bool => ws_is_paid($r) && $r['storniert'] !== '1'));
}

function ws_admin_pdf_out(string $pdf, string $filename): never
{
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($pdf));
    echo $pdf;
    exit;
}

function ws_admin_print(array $cfg, WsRegistry $registry): void
{
    $rows = ws_admin_paid($registry->all());
    if (!$rows) {
        ws_admin_shell('Keine Bescheinigungen', '<p>Bei niemandem ist ein Zahlungsdatum („bezahlt am“) eingetragen.</p><p><a href="admin.php">Zurück</a></p>');
    }
    ws_admin_pdf_out(ws_certificates_pdf($cfg, $rows), 'Teilnahmebescheinigungen.pdf');
}

function ws_admin_single_cert(array $cfg, WsRegistry $registry, string $nr): void
{
    $row = $registry->find($nr);
    if ($row === null) {
        ws_admin_shell('Nicht gefunden', '<p>Anmeldung nicht gefunden.</p><p><a href="admin.php">Zurück</a></p>');
    }
    ws_admin_pdf_out(ws_certificates_pdf($cfg, [$row]), 'Teilnahmebescheinigung-' . $row['nr'] . '.pdf');
}

function ws_admin_invoice(array $cfg, WsRegistry $registry, string $nr): void
{
    $row = $registry->find($nr);
    if ($row === null) {
        ws_admin_shell('Nicht gefunden', '<p>Anmeldung nicht gefunden.</p><p><a href="admin.php">Zurück</a></p>');
    }
    if ($row['rechnung_nr'] === '' && $row['zahlungsart'] !== '') {
        ws_admin_shell('Keine Rechnung', '<p>Für diese Anmeldung gibt es noch keine Rechnung (PayPal: Rechnung entsteht bei Zahlung).</p><p><a href="admin.php">Zurück</a></p>');
    }
    ws_admin_pdf_out(ws_invoice_pdf($cfg, $row), ws_invoice_filename($row));
}

function ws_admin_csv(WsRegistry $registry): never
{
    $file = $registry->csvPath();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="workshop-anmeldungen.csv"');
    if (is_file($file)) {
        readfile($file);
    }
    exit;
}

function ws_admin_send_certificates(array $cfg, WsRegistry $registry): string
{
    @set_time_limit(300);
    $sent = 0;
    $failed = [];
    $due = array_filter(
        $registry->all(),
        static fn(array $r): bool => ws_is_paid($r) && $r['anwesend'] === '1' && $r['storniert'] !== '1' && $r['bescheinigung_gesendet'] === ''
    );

    foreach ($due as $row) {
        // Unter Sperre erneut prüfen und als "in Arbeit" markieren -> jede Mail nur einmal
        $claimed = $registry->locked(static function () use ($registry, $row): bool {
            $current = $registry->find($row['nr']);
            if ($current === null || $current['bescheinigung_gesendet'] !== '') {
                return false;
            }
            $registry->update([$row['nr'] => ['bescheinigung_gesendet' => 'wird-gesendet']]);
            return true;
        });
        if (!$claimed) {
            continue;
        }

        $mail = ws_mail_certificate($cfg, $row);
        $result = ws_send_mail($cfg, $mail + [
            'to' => $row['email'],
            'to_name' => $row['vorname'] . ' ' . $row['nachname'],
            'reply_to' => $cfg['org']['email'],
            'reply_to_name' => $cfg['org']['name'],
            'attachments' => [[
                'data' => ws_certificates_pdf($cfg, [$row]),
                'name' => 'Teilnahmebescheinigung-' . preg_replace('/[^A-Za-z0-9\-]+/', '-', ws_ascii($row['vorname'] . '-' . $row['nachname'])) . '.pdf',
                'mime' => 'application/pdf',
            ]],
        ]);

        $registry->locked(static fn() => $registry->update([
            $row['nr'] => ['bescheinigung_gesendet' => $result['ok'] ? date('Y-m-d H:i') : ''],
        ]));
        if ($result['ok']) {
            $sent++;
        } else {
            $failed[] = $row['vorname'] . ' ' . $row['nachname'];
        }
    }

    $msg = $sent . ' Bescheinigung(en) versendet.';
    if ($failed) {
        $msg .= ' Fehlgeschlagen: ' . implode(', ', $failed) . ' (erneut versuchbar).';
    }
    if ($sent === 0 && !$failed) {
        $msg = 'Keine offenen Bescheinigungen: Es gibt niemanden mit „bezahlt am“ und „anwesend“, der noch keine Mail bekommen hat.';
    }
    return $msg;
}

function ws_ascii(string $value): string
{
    $map = ['İ' => 'I', 'ı' => 'i', 'Ş' => 'S', 'ş' => 's', 'Ğ' => 'G', 'ğ' => 'g', 'Ç' => 'C', 'ç' => 'c',
        'Ö' => 'Oe', 'ö' => 'oe', 'Ü' => 'Ue', 'ü' => 'ue', 'Ä' => 'Ae', 'ä' => 'ae', 'ß' => 'ss'];
    return strtr($value, $map);
}

// ---------- Ausgabe ----------

function ws_admin_login_form(string $error): string
{
    $err = $error !== '' ? '<p class="ws-admin__error">' . h($error) . '</p>' : '';
    return <<<HTML
<form method="post" class="ws-admin__login">
  {$err}
  <input type="hidden" name="action" value="login">
  <label for="pw">Passwort</label>
  <input id="pw" type="password" name="password" required autocomplete="current-password" autofocus>
  <button class="btn btn--primary" type="submit">Anmelden</button>
</form>
HTML;
}

function ws_admin_overview(array $cfg, array $rows, string $csrf, string $flash): string
{
    $t = h($csrf);
    $now = ws_now();
    $active = array_filter($rows, static fn(array $r): bool => $r['storniert'] !== '1');
    $paid = ws_admin_paid($rows);
    $limit = (int) $cfg['max_participants'];
    $state = ws_state($cfg, count($active), $now);
    $stateLabel = ['open' => 'offen', 'full' => 'ausgebucht', 'closed' => 'geschlossen'][$state];
    $sum = array_sum(array_map(static fn(array $r): float => (float) $r['betrag'], $paid));
    $surchargeDue = ws_admin_surcharge_due($cfg, $rows);
    $reminderDue = ws_admin_reminder_due($rows);
    $overdue = array_filter($rows, static fn(array $r): bool => ws_is_overdue($r, $now));
    $diff = h(ws_money(ws_surcharge_amount($cfg)));
    $paypal = function_exists('ws_paypal_enabled') && ws_paypal_enabled($cfg) ? 'PayPal aktiv (' . h(ws_paypal_mode($cfg)) . ')' : 'PayPal nicht konfiguriert';

    $flashHtml = $flash !== '' ? '<p class="ws-admin__flash">' . h($flash) . '</p>' : '';
    $body = $flashHtml
        . '<p class="ws-admin__stats">' . count($active) . ' Anmeldungen' . ($limit > 0 ? ' von ' . $limit . ' Plätzen' : ' (kein Platzlimit)')
        . ' · ' . count($paid) . ' bezahlt (' . h(ws_money($sum)) . ') · Anmeldung ' . $stateLabel
        . ' · Frühbucher-Stichtag ' . h(ws_date_de((string) $cfg['early_bird_until'])) . ' · ' . $paypal
        . ($overdue ? ' · <strong class="ws-admin__overdue-text">' . count($overdue) . ' überfällig</strong>' : '')
        . ($surchargeDue ? ' · <strong>' . count($surchargeDue) . ' offene Nachforderung(en)</strong>' : '') . '</p>';

    $tr = '';
    foreach ($rows as $r) {
        $tr .= ws_admin_row($cfg, $r, $t, $now, $diff);
    }
    if ($tr === '') {
        $tr = '<tr><td colspan="15">Noch keine Anmeldungen.</td></tr>';
    }

    $reminderCount = count($reminderDue);
    return $body . <<<HTML
<form method="post">
  <input type="hidden" name="csrf" value="{$t}">
  <input type="hidden" name="action" value="save">
  <div class="ws-admin__scroll">
    <table class="ws-admin__table">
      <thead><tr><th>Nr.</th><th>Name / Adresse</th><th>Kontakt</th><th>Datum</th><th>Zahlungsart</th><th>Betrag</th><th>Rechnungsnr.</th><th>Zahlungsziel</th><th>bezahlt am</th><th>Rechnung versendet</th><th>Hinweis</th><th>anwesend</th><th>storniert</th><th>Bescheinigung gesendet</th><th>PDFs</th></tr></thead>
      <tbody>{$tr}</tbody>
    </table>
  </div>
  <div class="btn-row"><button class="btn btn--primary" type="submit">Änderungen speichern</button></div>
</form>

<div class="ws-admin__actions">
  <form method="post" onsubmit="return confirm('Zahlungserinnerung jetzt an {$reminderCount} Person(en) mit überfälliger Rechnung senden?\\n\\nJede Person bekommt höchstens eine Erinnerung. Bitte vorher die Änderungen speichern.');">
    <input type="hidden" name="csrf" value="{$t}">
    <input type="hidden" name="action" value="reminder">
    <input type="hidden" name="confirm" value="ja">
    <button class="btn" type="submit">Zahlungserinnerung senden ({$reminderCount})</button>
  </form>
  <form method="post" onsubmit="return confirm('Nachforderung ({$diff}) jetzt an alle senden, deren Überweisung auf eine Frühbucher-Rechnung erst nach dem Stichtag eingegangen ist und die noch keine Nachforderung bekommen haben?\\n\\nBitte vorher die Änderungen speichern.');">
    <input type="hidden" name="csrf" value="{$t}">
    <input type="hidden" name="action" value="surcharge">
    <input type="hidden" name="confirm" value="ja">
    <button class="btn" type="submit">Nachforderung senden</button>
  </form>
  <a class="btn" href="?action=print&amp;csrf={$t}" target="_blank" rel="noopener">Bescheinigungen drucken</a>
  <form method="post" onsubmit="return confirm('Bescheinigungen jetzt an alle senden, die „bezahlt“ und „anwesend“ markiert sind und noch keine bekommen haben?\\n\\nBitte vorher die Änderungen speichern.');">
    <input type="hidden" name="csrf" value="{$t}">
    <input type="hidden" name="action" value="send">
    <input type="hidden" name="confirm" value="ja">
    <button class="btn" type="submit">Bescheinigungen per Mail senden</button>
  </form>
  <a class="btn btn--ghost" href="?action=csv&amp;csrf={$t}">Liste als CSV</a>
  <a class="btn btn--ghost" href="?action=logout&amp;csrf={$t}">Abmelden</a>
</div>
<p class="ws-admin__hint">Überweisung: Die Rechnung geht direkt bei der Anmeldung raus. „bezahlt am“ = Datum des Zahlungseingangs, bitte eintragen und speichern. Rot = überfällig (Zahlungsziel vorbei, nicht bezahlt); „Zahlungserinnerung senden“ schreibt jede überfällige Person genau einmal an (Frühbucher-Rechnungen nach dem Stichtag mit dem regulären Preis). Geht eine Überweisung auf eine Frühbucher-Rechnung erst nach dem Stichtag ein, erscheint „Nachforderung“; „Nachforderung senden“ schreibt jede markierte Person genau einmal an, „entfällt“ anhaken, wenn bereits der volle Preis bezahlt wurde.<br>PayPal: Rechnungsnummer, „bezahlt am“ und Rechnung entstehen automatisch bei der Zahlung (Transaktions-ID im Tooltip). „PayPal offen“ = angemeldet, aber noch nicht bezahlt.<br>Bescheinigungen gehen nur an Personen mit Zahlungsdatum und „anwesend“, jede Mail genau einmal. Stornierte zählen nicht zum Platzlimit.</p>
HTML;
}

function ws_admin_row(array $cfg, array $r, string $t, DateTimeImmutable $now, string $diff): string
{
    $nr = h($r['nr']);
    $isPaypal = $r['zahlungsart'] === WS_PAY_PAYPAL;
    $check = static fn(string $flag): string => '<input type="checkbox" name="' . $flag . '[' . $nr . ']" value="1"' . ($r[$flag] === '1' ? ' checked' : '') . ' aria-label="' . $flag . '">';
    $overdue = ws_is_overdue($r, $now);

    $payType = match ($r['zahlungsart']) {
        WS_PAY_PAYPAL => 'PayPal',
        WS_PAY_TRANSFER => 'Überweisung',
        default => '<small>alt (Überweisung/PayPal)</small>',
    };
    $paidInput = $isPaypal && $r['transaktion_id'] !== ''
        ? '<span class="ws-admin__nowrap" title="Transaktions-ID ' . h($r['transaktion_id']) . '">' . h(ws_date_de($r['bezahlt_am'])) . '</span><small>PayPal</small>'
            . '<input type="hidden" name="bezahlt_am[' . $nr . ']" value="' . h($r['bezahlt_am']) . '">'
        : '<input type="date" name="bezahlt_am[' . $nr . ']" value="' . h($r['bezahlt_am']) . '" aria-label="bezahlt am">';
    $sentInvoice = match (true) {
        $r['rechnung_gesendet'] === '' => '–',
        str_contains($r['rechnung_gesendet'], 'fehler') => '<span class="ws-admin__warn">Fehler</span><small>PDF-Link nutzen und manuell senden</small>',
        default => h($r['rechnung_gesendet']),
    };

    $hints = [];
    if ($overdue) {
        $hints[] = '<span class="ws-admin__warn">überfällig</span>'
            . ($r['erinnerung_gesendet'] === '' ? '<small>keine Erinnerung</small>' : '');
    }
    if ($r['erinnerung_gesendet'] !== '' && $r['erinnerung_gesendet'] !== 'wird-gesendet') {
        $hints[] = '<small>Erinnerung ' . h($r['erinnerung_gesendet']) . '</small>';
    }
    if (ws_needs_surcharge($cfg, $r, $now)) {
        $state = $r['nachforderung_gesendet'];
        $hints[] = '<span class="ws-admin__warn">Nachforderung ' . $diff . '</span>'
            . ($state === '' ? '<small>offen</small>' : ($state === 'entfällt' ? '' : '<small>gesendet ' . h($state) . '</small>'))
            . ($state === '' || $state === 'entfällt'
                ? '<label class="ws-admin__mini"><input type="checkbox" name="keine_nachforderung[' . $nr . ']" value="1"' . ($state === 'entfällt' ? ' checked' : '') . '> entfällt</label>'
                : '');
    } elseif ($isPaypal && !ws_is_paid($r) && $r['storniert'] !== '1') {
        $hints[] = '<small>PayPal offen</small>';
    }
    if (str_contains($r['mail_status'], 'fehler')) {
        $hints[] = '<span class="ws-admin__warn" title="' . h($r['mail_status']) . '">Mail-Fehler</span>';
    }

    $hasInvoice = $r['rechnung_nr'] !== '' || $r['zahlungsart'] === '';
    $pdfs = ($hasInvoice
        ? '<a href="?action=invoice&amp;nr=' . urlencode($r['nr']) . '&amp;csrf=' . $t . '" target="_blank" rel="noopener">Rechnung</a> · '
        : '')
        . '<a href="?action=cert&amp;nr=' . urlencode($r['nr']) . '&amp;csrf=' . $t . '" target="_blank" rel="noopener">Bescheinigung</a>';

    $classes = array_filter([$r['storniert'] === '1' ? 'is-cancelled' : '', $overdue ? 'is-overdue' : '']);
    return '<tr' . ($classes ? ' class="' . implode(' ', $classes) . '"' : '') . '>'
        . '<td class="ws-admin__nowrap"><input type="hidden" name="rows[]" value="' . $nr . '">' . $nr . '</td>'
        . '<td>' . h($r['vorname'] . ' ' . $r['nachname']) . '<br><small>' . h($r['strasse'] . ', ' . $r['plz_ort']) . '</small></td>'
        . '<td><a href="mailto:' . h($r['email']) . '">' . h($r['email']) . '</a><br><small class="ws-admin__nowrap">' . h($r['telefon']) . '</small></td>'
        . '<td class="ws-admin__nowrap">' . h(date('d.m.Y', strtotime($r['angemeldet_am']))) . '</td>'
        . '<td class="ws-admin__nowrap">' . $payType . '</td>'
        . '<td class="ws-admin__nowrap">' . h(ws_money((float) $r['betrag'])) . '</td>'
        . '<td class="ws-admin__nowrap">' . ($r['rechnung_nr'] !== '' ? h($r['rechnung_nr']) : '–') . '</td>'
        . '<td class="ws-admin__nowrap">' . ($r['zahlungsziel'] !== '' ? h(ws_date_de($r['zahlungsziel'])) : '–') . '</td>'
        . '<td>' . $paidInput . '</td>'
        . '<td class="ws-admin__nowrap">' . $sentInvoice . '</td>'
        . '<td>' . implode('', $hints) . '</td>'
        . '<td class="c">' . $check('anwesend') . '</td>'
        . '<td class="c">' . $check('storniert') . '</td>'
        . '<td class="ws-admin__nowrap">' . ($r['bescheinigung_gesendet'] === '' ? '–' : h($r['bescheinigung_gesendet'])) . '</td>'
        . '<td class="ws-admin__nowrap">' . $pdfs . '</td>'
        . '</tr>';
}

function ws_admin_shell(string $title, string $body): never
{
    $v = WS_ASSET_VERSION;
    $t = h($title);
    header('Content-Type: text/html; charset=utf-8');
    echo <<<HTML
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title>{$t} – Workshop-Verwaltung</title>
  <link rel="stylesheet" href="../style.css?v={$v}">
</head>
<body class="ws-admin">
  <main class="container">
    <h1>{$t}</h1>
    {$body}
  </main>
</body>
</html>
HTML;
    exit;
}
