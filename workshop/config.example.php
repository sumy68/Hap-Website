<?php
/**
 * Vorlage für workshop/config.php
 *
 * Kopieren nach config.php und Werte eintragen. config.php ist in .gitignore
 * und wird nie committet (öffentliches Repo). Auf dem Server per WebFTP hochladen.
 */
return [
    // ---------- Workshop ----------
    'event' => [
        'title'          => 'İlişkilerde Denge, Yaşamda Güç',
        'speaker'        => 'Serhat Yabancı',
        'speaker_role'   => 'Yazar, Aile ve Evlilik Danışmanı',
        'date'           => '2026-12-25',
        'time_from'      => '11:00',
        'time_to'        => '17:00',
        'hours'          => 6,
        'venue'          => 'HappINess e. V., Münzbergstr. 8, 85049 Ingolstadt',
        'topics'         => [
            'Beziehungen im Gleichgewicht',
            'Selbstvertrauen und Selbstwert stärken',
            'Gesunde Grenzen setzen',
            'Erfüllteres Beziehungs- und Lebensgefühl',
        ],
    ],

    // ---------- Preise und Anmeldung ----------
    'price_regular'      => 155.00,
    'price_early'        => 139.50,
    'early_bird_until'   => '2026-12-13',   // einschließlich
    'registration_close' => '2026-12-24',   // ab diesem Tag (00:00 Uhr) geschlossen
    'max_participants'   => 0,              // 0 = kein Limit
    'invoice_prefix'     => 'WS-2026-',

    // ---------- Verein ----------
    'org' => [
        'name'     => 'HappINess e. V.',
        'street'   => 'Münzbergstr. 8',
        'city'     => '85049 Ingolstadt',
        'phone'    => '0841 95169774',
        'mobile'   => '+49 178 1126044',
        'email'    => 'info@happiness-ev.com',
        'web'      => 'happiness-ev.com',
        'register' => '',   // z. B. "Amtsgericht …, VR …"
        'tax_number' => '', // leer = Dokument heißt "Buchungsbestätigung"
        'tax_note'   => '', // z. B. Hinweis zur Umsatzsteuerbefreiung, leer = kein Hinweis
    ],

    // ---------- Zahlung ----------
    'bank' => [
        'holder' => 'HappINess e. V.',
        'iban'   => 'DE00 0000 0000 0000 0000 00',
        'bic'    => 'XXXXXXXXXXX',
        'name'   => 'Name der Bank',
    ],
    'paypal_email' => 'info@happiness-ev.com',

    // ---------- E-Mail ----------
    'notify_email' => 'info@happiness-ev.com',     // Empfänger der Anmeldungen
    'cancel_email' => 'verwaltung@happiness-ev.com', // Adresse für Stornierungen
    'mail_from'      => 'info@happiness-ev.com',
    'mail_from_name' => 'HappINess e. V.',
    // smtp = über SMTP (Fallback mail()), mail = nur PHP mail(), log = nichts senden, Mails als .eml in _data/mail-log/
    'mail_mode' => 'smtp',
    'smtp' => [
        'host'     => 'wXXXXXXX.kasserver.com',
        'port'     => 465,
        'secure'   => 'ssl', // ssl (465) oder tls (587)
        'username' => '',
        'password' => '',
    ],

    // ---------- Admin ----------
    'admin_password' => '', // leer = Admin-Bereich gesperrt

    // ---------- Zahlungslink (workshop/zahlen.php) ----------
    'link_secret' => '', // langer Zufallswert, z. B. php -r "echo bin2hex(random_bytes(24));"

    // ---------- Test ----------
    // Nur zum Testen: simuliertes Datum, z. B. '2026-12-14'. Live IMMER leer lassen.
    'today_override' => '',

    // ---------- Pfade ----------
    'data_dir' => __DIR__ . '/../_data',
];
