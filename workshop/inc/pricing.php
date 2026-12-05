<?php
/**
 * Preise, Zahlungsziele, Anmeldestatus und signierte Zahlungslinks.
 *
 * Der Preis richtet sich allein nach dem Anmeldedatum (Europe/Berlin), für Überweisung und PayPal:
 *   Anmeldung bis einschließlich Frühbucher-Stichtag: Frühbucherpreis, danach regulärer Preis.
 * Überweisung: Rechnung sofort, zahlbar in X Tagen ab Rechnungsdatum, spätestens zum letzten Zahltag.
 * PayPal: Betrag aus der Anmeldung, Rechnung erst nach der Zahlung.
 */
declare(strict_types=1);

const WS_PAY_TRANSFER = 'ueberweisung';
const WS_PAY_PAYPAL = 'paypal';

function ws_is_early(array $cfg, DateTimeImmutable $at): bool
{
    return $at->format('Y-m-d') <= (string) $cfg['early_bird_until'];
}

/** @return array{key:string,label:string,amount:float} */
function ws_tariff(array $cfg, DateTimeImmutable $at): array
{
    if (ws_is_early($cfg, $at)) {
        return [
            'key'    => 'frueh',
            'label'  => 'Frühbucherpreis',
            'amount' => (float) $cfg['price_early'],
        ];
    }
    return [
        'key'    => 'regulaer',
        'label'  => 'Regulärer Preis',
        'amount' => (float) $cfg['price_regular'],
    ];
}

/**
 * Zahlungsziel einer Überweisungs-Rechnung (YYYY-MM-DD):
 * Rechnungsdatum + payment_days, höchstens bis zum letzten Zahltag (payment_latest).
 */
function ws_transfer_due_date(array $cfg, DateTimeImmutable $invoiceDate): string
{
    $days = max(1, (int) ($cfg['payment_days'] ?? 14));
    $due = $invoiceDate->modify('+' . $days . ' days')->format('Y-m-d');
    $latest = (string) ($cfg['payment_latest'] ?? '');
    return ($latest !== '' && $due > $latest) ? $latest : $due;
}

/** Betrag einer PayPal-Zahlung: steht seit der Anmeldung fest (Anmeldedatum entscheidet). */
function ws_paypal_amount_due(array $row): float
{
    return round((float) $row['betrag'], 2);
}

/** @return 'open'|'full'|'closed' */
function ws_state(array $cfg, int $activeCount, DateTimeImmutable $now): string
{
    if ($now->format('Y-m-d') >= (string) $cfg['registration_close']) {
        return 'closed';
    }
    $limit = (int) ($cfg['max_participants'] ?? 0);
    if ($limit > 0 && $activeCount >= $limit) {
        return 'full';
    }
    return 'open';
}

function ws_is_paid(array $row): bool
{
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($row['bezahlt_am'] ?? '')) === 1;
}

function ws_is_transfer(array $row): bool
{
    // Anmeldungen aus dem alten Ablauf (ohne Zahlungsart) hatten ebenfalls Überweisungsdaten
    return ($row['zahlungsart'] ?? '') !== WS_PAY_PAYPAL;
}

/** Überfällig: Überweisungs-Rechnung, Zahlungsziel vorbei, nicht bezahlt, nicht storniert. */
function ws_is_overdue(array $row, DateTimeImmutable $now): bool
{
    $due = (string) ($row['zahlungsziel'] ?? '');
    return ws_is_transfer($row)
        && $row['storniert'] !== '1'
        && !ws_is_paid($row)
        && preg_match('/^\d{4}-\d{2}-\d{2}$/', $due) === 1
        && $now->format('Y-m-d') > $due;
}

/** Geheimnis für signierte Links (link_secret aus der Config). */
function ws_link_secret(array $cfg): string
{
    $secret = (string) ($cfg['link_secret'] ?? '');
    if ($secret === '' || str_starts_with($secret, 'TODO')) {
        ws_log('WARNUNG: link_secret fehlt in config.php – Ersatzwert aktiv.');
        $secret = hash('sha256', __FILE__ . (string) ($cfg['admin_password'] ?? ''));
    }
    return $secret;
}

/** Signatur für Zahlungslinks, damit Anmeldenummern nicht durchprobiert werden können. */
function ws_pay_token(array $cfg, string $nr): string
{
    return substr(hash_hmac('sha256', $nr, ws_link_secret($cfg)), 0, 20);
}

function ws_valid_pay_link(array $cfg, string $nr, string $token): bool
{
    return preg_match('/^[A-Z0-9\-]{4,30}$/', $nr) === 1 && hash_equals(ws_pay_token($cfg, $nr), $token);
}

/** Absoluter Link auf workshop/bezahlen.php (für Mails und Weiterleitung). */
function ws_pay_link(array $cfg, string $nr): string
{
    return ws_workshop_url() . '/bezahlen.php?' . http_build_query(
        ['id' => $nr, 't' => ws_pay_token($cfg, $nr)], '', '&', PHP_QUERY_RFC3986
    );
}

/** Hinweis zum Frühbucherrabatt (Website, Mails) */
function ws_early_bird_notice(array $cfg): string
{
    return '10 % Frühbucherrabatt bei Anmeldung bis ' . ws_date_de((string) $cfg['early_bird_until']);
}

/** Relativer Link auf die Danke-Seite (gleiche Signatur wie der Zahlungslink, keine E-Mail in der URL). */
function ws_thanks_link(array $cfg, string $nr): string
{
    return 'danke.php?' . http_build_query(['id' => $nr, 't' => ws_pay_token($cfg, $nr)], '', '&', PHP_QUERY_RFC3986);
}

/** E-Mail teilweise maskiert, z. B. s***@gmail.com */
function ws_mask_email(string $email): string
{
    $at = strrpos($email, '@');
    if ($at === false || $at === 0) {
        return '***';
    }
    return mb_substr($email, 0, 1) . '***' . substr($email, $at);
}
