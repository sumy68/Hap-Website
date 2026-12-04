<?php
/**
 * Alter Zahlungslink (zahlen.php?nr=…&t=…) aus früheren Mails: leitet auf die neue Zahlungsseite weiter.
 */
declare(strict_types=1);

require __DIR__ . '/inc/bootstrap.php';

header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');

$query = http_build_query(['id' => (string) ($_GET['nr'] ?? ''), 't' => (string) ($_GET['t'] ?? '')], '', '&', PHP_QUERY_RFC3986);
header('Location: bezahlen.php?' . $query, true, 302);
exit;
