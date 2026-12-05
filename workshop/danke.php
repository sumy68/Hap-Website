<?php
/**
 * Danke-Seite nach der Anmeldung (Überweisung) bzw. nach der PayPal-Zahlung.
 * Signierter Link (?id=WS-2026-…&t=…): die E-Mail-Adresse wird serverseitig aus der Anmeldung
 * gelesen und nur maskiert angezeigt, nie als Klartext in der URL übergeben.
 */
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';
require __DIR__ . '/inc/page.php';

header('Referrer-Policy: no-referrer');

$cfg = ws_config();
$nr = (string) ($_GET['id'] ?? '');
$token = (string) ($_GET['t'] ?? '');
$row = ws_valid_pay_link($cfg, $nr, $token) ? ws_registry()->find($nr) : null;

$contacts = '<p class="ws-text">Fragen? / <span lang="tr">Sorularınız mı var?</span></p>'
    . '<p class="ws-contacts">'
    . '<a class="ws-contact" href="mailto:info@happiness-ev.com">info@happiness-ev.com</a>'
    . '<a class="ws-contact" href="tel:+4984195169774">Telefon 0841&nbsp;95169774</a>'
    . '</p>';
$back = '<div class="btn-row"><a class="btn btn--primary" href="./">Zur Workshop-Seite</a></div>';

/**
 * Zweisprachige Danke-Seite: Deutsch oben, Türkisch (lang="tr") darunter, gleich groß, mit Abstand getrennt.
 * @param list<array{0:string,1:string}> $facts Label-Paare (Label bereits zweisprachig) und Wert
 */
function ws_thanks_page(string $pageTitle, string $deTitle, string $deHtml, string $trTitle, string $trHtml, array $facts, string $contacts, string $back): never
{
    $grid = '';
    if ($facts) {
        $grid = '<section class="ws-block" aria-label="Zahlung in Kürze / Ödeme özeti"><dl class="ws-facts-grid">' . implode('', array_map(
            static fn(array $f): string => '<div class="pillar ws-fact"><dt>' . $f[0] . '</dt><dd><span class="nowrap">' . h($f[1]) . '</span></dd></div>',
            $facts
        )) . '</dl></section>';
    }
    ws_render_page($pageTitle,
        '<h1 class="ws-title">' . h($deTitle) . '</h1>'
        . '<div class="pillar ws-box ws-thanks"><p class="ws-lead">' . $deHtml . '</p></div>'
        . '<section class="ws-block" lang="tr">'
        . '<h1 class="ws-title">' . h($trTitle) . '</h1>'
        . '<div class="pillar ws-box ws-thanks"><p class="ws-lead">' . $trHtml . '</p></div>'
        . '</section>'
        . $grid
        . '<section class="ws-block"><div class="pillar ws-box ws-thanks">' . $contacts . $back . '</div></section>');
}

if ($row === null) {
    ws_thanks_page('Anmeldung eingegangen', 'Vielen Dank für Ihre Anmeldung!',
        'Ihre Anmeldung ist bei uns eingegangen. Die Bestätigung kommt per E-Mail – bitte prüfen Sie auch den Spam- bzw. Werbung-Ordner.',
        'Kaydınız için teşekkür ederiz!',
        'Kaydınız bize ulaştı. Onay e-postası yolda – lütfen spam (istenmeyen) klasörünü de kontrol edin.',
        [], $contacts, $back);
}

$email = '<strong class="nowrap">' . h(ws_mask_email($row['email'])) . '</strong>';
$isPaypal = $row['zahlungsart'] === WS_PAY_PAYPAL;
$mailFailed = str_contains($row['rechnung_gesendet'], 'fehler');

if ($isPaypal && !ws_is_paid($row)) {
    // Noch nicht bezahlt: zurück zur Zahlungsseite
    header('Location: ' . ws_pay_link($cfg, $row['nr']), true, 303);
    exit;
}

if ($mailFailed) {
    ws_thanks_page('Anmeldung eingegangen',
        $isPaypal ? 'Zahlung erhalten!' : 'Vielen Dank für Ihre Anmeldung!',
        'Ihre ' . ($isPaypal ? 'Zahlung ist eingegangen und Ihre Anmeldung' : 'Anmeldung') . ' ist gespeichert. '
            . 'Die E-Mail mit Ihrer Rechnung konnte aber gerade nicht an ' . $email . ' verschickt werden. Wir melden uns schnellstmöglich bei Ihnen.',
        $isPaypal ? 'Ödemeniz alındı!' : 'Kaydınız için teşekkür ederiz!',
        ($isPaypal ? 'Ödemeniz alındı ve kaydınız kaydedildi' : 'Kaydınız kaydedildi') . ', ancak faturanızı içeren e-posta şu anda '
            . $email . ' adresine gönderilemedi. En kısa sürede sizinle iletişime geçeceğiz.',
        [], $contacts, $back);
}

if ($isPaypal) {
    ws_thanks_page('Zahlung erhalten', 'Zahlung erhalten!',
        'Ihre Rechnung wurde an ' . $email . ' gesendet. Bitte schauen Sie in Ihr E-Mail-Postfach, auch im Spam-Ordner.',
        'Ödemeniz alındı!',
        'Faturanız ' . $email . ' adresine gönderildi. Lütfen spam klasörü dahil e-posta kutunuzu kontrol edin.',
        [], $contacts, $back);
}

ws_thanks_page('Vielen Dank für Ihre Anmeldung', 'Vielen Dank für Ihre Anmeldung!',
    'Ihre Rechnung wurde soeben an ' . $email . ' gesendet. Bitte schauen Sie in Ihr E-Mail-Postfach. '
        . 'Falls Sie keine E-Mail finden, prüfen Sie bitte auch den Spam- bzw. Werbung-Ordner.',
    'Kaydınız için teşekkür ederiz!',
    'Faturanız az önce ' . $email . ' adresine gönderildi. Lütfen e-posta kutunuzu kontrol edin. '
        . 'E-postayı bulamazsanız lütfen spam (istenmeyen) klasörünü de kontrol edin.',
    [
        ['Betrag / <span lang="tr">Tutar</span>', ws_money((float) $row['betrag'])],
        ['Zahlbar bis / <span lang="tr">Son ödeme tarihi</span>', ws_date_de($row['zahlungsziel'])],
        ['Verwendungszweck / <span lang="tr">Havale açıklaması</span>', $row['rechnung_nr']],
    ],
    $contacts, $back);
