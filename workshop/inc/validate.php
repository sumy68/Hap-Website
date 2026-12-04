<?php
/**
 * Serverseitige Prüfung des Anmeldeformulars inkl. Uploads.
 */
declare(strict_types=1);

const WS_MAX_UPLOAD_BYTES = 10 * 1024 * 1024;

const WS_ALLOWED_TYPES = [
    'application/pdf' => ['pdf'],
    'image/jpeg'      => ['jpg', 'jpeg'],
    'image/png'       => ['png'],
];

/** Upload-Felder: name => [Beschriftung, Dateiname im Anhang] */
const WS_UPLOADS = [
    'doc_anmeldung'      => ['Anmeldung und Teilnahmevereinbarung', 'Anmeldung-Teilnahmevereinbarung'],
    'doc_verschwiegenheit' => ['Verschwiegenheitserklärung', 'Verschwiegenheitserklaerung'],
    'doc_einwilligung'   => ['Einwilligungserklärung', 'Einwilligungserklaerung'],
];

/** Textfelder: name => [Beschriftung, max. Länge] */
const WS_FIELDS = [
    'vorname'  => ['Vorname', 80],
    'nachname' => ['Nachname', 80],
    'strasse'  => ['Straße und Hausnummer', 120],
    'plz_ort'  => ['PLZ und Ort', 100],
    'telefon'  => ['Telefon', 40],
    'email'    => ['E-Mail', 160],
];

function ws_clean_text(string $value): string
{
    // Steuerzeichen und Zeilenumbrüche entfernen, Leerraum normalisieren
    $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '';
    $value = preg_replace('/\s+/u', ' ', $value) ?? '';
    return trim($value);
}

/**
 * @return array{data: array<string,string>, uploads: array<string, array{path:string,name:string,mime:string}>, errors: list<string>}
 */
function ws_validate_registration(array $post, array $files): array
{
    $errors = [];
    $data = [];

    foreach (WS_FIELDS as $name => [$label, $max]) {
        $raw = $post[$name] ?? '';
        $value = is_string($raw) ? ws_clean_text($raw) : '';
        if ($value === '') {
            $errors[] = "Bitte fülle das Feld „{$label}“ aus.";
        } elseif (mb_strlen($value) > $max) {
            $errors[] = "Das Feld „{$label}“ ist zu lang.";
        } elseif (!mb_check_encoding($value, 'UTF-8')) {
            $errors[] = "Das Feld „{$label}“ enthält ungültige Zeichen.";
        }
        $data[$name] = $value;
    }

    if ($data['email'] !== '' && !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Bitte gib eine gültige E-Mail-Adresse an.';
    }
    if ($data['telefon'] !== '' && !preg_match('/^[0-9+()\/\-\s.]{6,40}$/', $data['telefon'])) {
        $errors[] = 'Bitte gib eine gültige Telefonnummer an (nur Ziffern, Leerzeichen und + / - ( )).';
    }
    if ($data['plz_ort'] !== '' && !preg_match('/\d{4,5}/', $data['plz_ort'])) {
        $errors[] = 'Bitte gib PLZ und Ort an.';
    }
    if (($post['bedingungen'] ?? '') !== '1') {
        $errors[] = 'Bitte bestätige, dass du die Teilnahme- und Stornobedingungen gelesen hast.';
    }

    $uploads = [];
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    foreach (WS_UPLOADS as $field => [$label, $baseName]) {
        $file = $files[$field] ?? null;
        $result = ws_check_upload($file, $label, $finfo);
        if (is_string($result)) {
            $errors[] = $result;
            continue;
        }
        $uploads[$field] = [
            'path' => $result['path'],
            'name' => $baseName . '.' . $result['ext'],
            'mime' => $result['mime'],
        ];
    }

    return ['data' => $data, 'uploads' => $uploads, 'errors' => $errors];
}

/** @return string|array{path:string,mime:string,ext:string} Fehlermeldung oder geprüfte Datei */
function ws_check_upload(mixed $file, string $label, finfo $finfo): string|array
{
    if (!is_array($file) || !isset($file['error']) || is_array($file['error'])) {
        return "Bitte lade „{$label}“ hoch.";
    }
    switch ($file['error']) {
        case UPLOAD_ERR_OK:
            break;
        case UPLOAD_ERR_NO_FILE:
            return "Bitte lade „{$label}“ hoch.";
        case UPLOAD_ERR_INI_SIZE:
        case UPLOAD_ERR_FORM_SIZE:
            return "„{$label}“ ist zu groß (max. 10 MB).";
        default:
            return "„{$label}“ konnte nicht hochgeladen werden. Bitte versuche es erneut.";
    }
    if (!is_uploaded_file($file['tmp_name'])) {
        return "„{$label}“ konnte nicht verarbeitet werden.";
    }
    $size = (int) $file['size'];
    if ($size <= 0 || $size > WS_MAX_UPLOAD_BYTES) {
        return "„{$label}“ ist zu groß (max. 10 MB) oder leer.";
    }
    $mime = (string) $finfo->file($file['tmp_name']);
    if (!isset(WS_ALLOWED_TYPES[$mime])) {
        return "„{$label}“ muss eine PDF-, JPG- oder PNG-Datei sein.";
    }
    $ext = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, array_merge(...array_values(WS_ALLOWED_TYPES)), true)) {
        return "„{$label}“ muss eine Datei mit der Endung .pdf, .jpg, .jpeg oder .png sein.";
    }
    if (!in_array($ext, WS_ALLOWED_TYPES[$mime], true)) {
        $ext = WS_ALLOWED_TYPES[$mime][0];
    }
    return ['path' => $file['tmp_name'], 'mime' => $mime, 'ext' => $ext];
}
