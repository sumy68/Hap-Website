<?php
/**
 * Einfache Seite im Website-Layout (Header/Footer kommen über main.js).
 * Für Rückmeldungen von anmelden.php (Fehler, ausgebucht) und die Zahlungsseite.
 */
declare(strict_types=1);

/** @param list<string> $scripts zusätzliche Skript-URLs (werden escaped) */
function ws_render_page(string $title, string $bodyHtml, int $status = 200, array $scripts = []): never
{
    $extra = implode("\n    ", array_map(static fn(string $src): string => '<script src="' . h($src) . '" defer></script>', $scripts));
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store');
    $assetVersion = WS_ASSET_VERSION;
    $safeTitle = h($title);
    echo <<<HTML
<!doctype html>
<html lang="de">
  <head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta name="robots" content="noindex, nofollow" />
    <title>{$safeTitle} – HappINess e. V.</title>
    <link rel="stylesheet" href="../style.css?v={$assetVersion}" />
  </head>
  <body>
    <div id="site-header"></div>
    <main class="section ws-page">
      <div class="container ws-narrow">
        {$bodyHtml}
      </div>
    </main>
    <div id="site-footer"></div>
    <script src="../main.js?v={$assetVersion}"></script>
    {$extra}
  </body>
</html>
HTML;
    exit;
}

/** @param list<string> $errors */
function ws_render_errors(array $errors): never
{
    $items = implode('', array_map(static fn(string $e): string => '<li>' . h($e) . '</li>', $errors));
    ws_render_page('Anmeldung unvollständig', <<<HTML
<h1 class="ws-title">Bitte prüfe deine Angaben</h1>
<div class="pillar ws-box ws-box--alert">
  <ul class="ws-errors">{$items}</ul>
  <p class="ws-note">Die hochgeladenen Dateien musst du aus Sicherheitsgründen erneut auswählen.</p>
  <div class="btn-row"><a class="btn btn--primary" href="./#anmeldung" onclick="if (history.length > 1) { history.back(); return false; }">Zurück zum Formular</a></div>
</div>
HTML, 422);
}

function ws_render_closed(string $state): never
{
    $headline = $state === 'full' ? 'Ausgebucht' : 'Anmeldung geschlossen';
    $text = $state === 'full'
        ? 'Leider sind alle Plätze für den Workshop vergeben. Deine Anmeldung wurde nicht gespeichert.'
        : 'Die Online-Anmeldung für den Workshop ist geschlossen. Deine Anmeldung wurde nicht gespeichert.';
    ws_render_page($headline, <<<HTML
<h1 class="ws-title">{$headline}</h1>
<div class="pillar ws-box">
  <p>{$text}</p>
  <p>Fragen? Schreib uns an <a class="ws-contact" href="mailto:info@happiness-ev.com">info@happiness-ev.com</a>.</p>
  <div class="btn-row"><a class="btn btn--primary" href="./">Zur Workshop-Seite</a></div>
</div>
HTML, 409);
}
