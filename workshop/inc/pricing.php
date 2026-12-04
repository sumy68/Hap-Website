<?php
/**
 * Preis nach Anmeldedatum und Anmeldestatus (offen / ausgebucht / geschlossen).
 */
declare(strict_types=1);

/** @return array{key:string,label:string,amount:float} */
function ws_tariff(array $cfg, DateTimeImmutable $at): array
{
    $isEarly = $at->format('Y-m-d') <= (string) $cfg['early_bird_until'];
    if ($isEarly) {
        return [
            'key'    => 'frueh',
            'label'  => 'Frühbucherpreis (Anmeldung und Zahlung bis ' . ws_date_de((string) $cfg['early_bird_until']) . ')',
            'amount' => (float) $cfg['price_early'],
        ];
    }
    return [
        'key'    => 'regulaer',
        'label'  => 'Regulärer Preis',
        'amount' => (float) $cfg['price_regular'],
    ];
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

/**
 * Frühbucher, die nicht bis zum Stichtag bezahlt haben: Differenz wird nachgefordert.
 * Vor Ablauf des Stichtags ist noch niemand betroffen (Zahlung kann noch kommen).
 */
function ws_needs_surcharge(array $cfg, array $row, DateTimeImmutable $now): bool
{
    if ($row['tarif'] !== 'frueh' || $row['storniert'] === '1') {
        return false;
    }
    $until = (string) $cfg['early_bird_until'];
    if (ws_is_paid($row)) {
        return $row['bezahlt_am'] > $until;
    }
    return $now->format('Y-m-d') > $until;
}

function ws_surcharge_amount(array $cfg): float
{
    return round((float) $cfg['price_regular'] - (float) $cfg['price_early'], 2);
}

/**
 * Betrag, der beim Aufruf des Zahlungslinks fällig ist:
 * Frühbucher bis zum Stichtag den Frühbucherpreis, danach den regulären Preis.
 */
function ws_amount_due_now(array $cfg, array $row, DateTimeImmutable $now): float
{
    if ($row['tarif'] === 'frueh' && $now->format('Y-m-d') <= (string) $cfg['early_bird_until']) {
        return (float) $cfg['price_early'];
    }
    return (float) $cfg['price_regular'];
}

/** Signierter Zahlungslink, damit Rechnungsnummern nicht durchprobiert werden können. */
function ws_pay_token(array $cfg, string $nr): string
{
    $secret = (string) ($cfg['link_secret'] ?? '');
    if ($secret === '') {
        $secret = hash('sha256', __FILE__ . (string) ($cfg['admin_password'] ?? ''));
    }
    return substr(hash_hmac('sha256', $nr, $secret), 0, 20);
}

/** Hinweis zum Frühbucherpreis (Rechnung, Mail, Seite) */
function ws_early_bird_notice(array $cfg): string
{
    $until = ws_date_de((string) $cfg['early_bird_until']);
    return 'Frühbucherpreis gilt bei Zahlungseingang bis ' . $until . '. Danach gilt der reguläre Preis von '
        . ws_money((float) $cfg['price_regular']) . ', die Differenz von ' . ws_money(ws_surcharge_amount($cfg)) . ' wird nachgefordert.';
}

/** Zahlungsbedingung je Tarif */
function ws_payment_terms(array $cfg, array $row): string
{
    return $row['tarif'] === 'frueh'
        ? 'Zahlungsziel: ' . ws_date_de((string) $cfg['early_bird_until'])
        : 'Zahlung sofort fällig, ohne Abzug';
}
