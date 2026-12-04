<?php
/**
 * Preise, Zahlungsziele, Anmeldestatus und signierte Zahlungslinks.
 *
 * Überweisung: Preis nach Anmeldedatum, Rechnung sofort.
 *   Anmeldung bis Frühbucher-Stichtag: Frühbucherpreis, zahlbar bis zum Stichtag.
 *   Danach: regulärer Preis, zahlbar in X Tagen, spätestens zum letzten Zahltag.
 * PayPal: Preis nach Zahlungsdatum (Frühbucherpreis bei Zahlung bis zum Stichtag).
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

/** Tarif zu einem gezahlten Betrag (PayPal). */
function ws_tariff_for_amount(array $cfg, float $amount): string
{
    return abs($amount - (float) $cfg['price_early']) < 0.005 ? 'frueh' : 'regulaer';
}

/**
 * Zahlungsziel für eine Überweisungs-Rechnung (YYYY-MM-DD).
 * Frühbucher: Stichtag. Sonst Rechnungsdatum + X Tage, höchstens bis zum letzten Zahltag.
 */
function ws_transfer_due_date(array $cfg, DateTimeImmutable $invoiceDate): string
{
    if (ws_is_early($cfg, $invoiceDate)) {
        return (string) $cfg['early_bird_until'];
    }
    $days = max(1, (int) ($cfg['payment_days'] ?? 7));
    $due = $invoiceDate->modify('+' . $days . ' days')->format('Y-m-d');
    $latest = (string) ($cfg['payment_latest'] ?? '');
    return ($latest !== '' && $due > $latest) ? $latest : $due;
}

/** Betrag, den PayPal jetzt berechnet: Frühbucherpreis bei Zahlung bis zum Stichtag. */
function ws_paypal_amount_due(array $cfg, DateTimeImmutable $now): float
{
    return ws_tariff($cfg, $now)['amount'];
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

/** Rechnung lautet auf den Frühbucherpreis. */
function ws_invoice_is_early(array $cfg, array $row): bool
{
    return $row['tarif'] === 'frueh' && abs((float) $row['betrag'] - (float) $cfg['price_early']) < 0.005;
}

/**
 * Nachforderung: Überweisung auf eine Frühbucher-Rechnung, die erst nach dem Stichtag eingegangen ist.
 */
function ws_needs_surcharge(array $cfg, array $row, DateTimeImmutable $now): bool
{
    if (!ws_is_transfer($row) || $row['storniert'] === '1' || !ws_invoice_is_early($cfg, $row)) {
        return false;
    }
    return ws_is_paid($row) && $row['bezahlt_am'] > (string) $cfg['early_bird_until'];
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

/** Offener Betrag einer überfälligen Rechnung: Frühbucher-Rechnung nach dem Stichtag = regulärer Preis. */
function ws_amount_open(array $cfg, array $row, DateTimeImmutable $now): float
{
    if (ws_invoice_is_early($cfg, $row) && !ws_is_early($cfg, $now)) {
        return (float) $cfg['price_regular'];
    }
    return (float) $row['betrag'];
}

function ws_surcharge_amount(array $cfg): float
{
    return round((float) $cfg['price_regular'] - (float) $cfg['price_early'], 2);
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

/** Hinweis auf Überweisungs-Rechnungen mit Frühbucherpreis */
function ws_early_bird_notice(array $cfg): string
{
    return 'Bei Zahlungseingang nach dem ' . ws_date_de((string) $cfg['early_bird_until'])
        . ' gilt der reguläre Preis von ' . ws_money((float) $cfg['price_regular']) . '.';
}

/** Hinweis für PayPal-Anmeldungen */
function ws_paypal_price_notice(array $cfg): string
{
    return 'Frühbucherpreis ' . ws_money((float) $cfg['price_early']) . ' bei Zahlung bis '
        . ws_date_de((string) $cfg['early_bird_until']) . ', danach ' . ws_money((float) $cfg['price_regular']) . '.';
}
