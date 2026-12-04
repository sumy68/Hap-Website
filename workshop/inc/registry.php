<?php
/**
 * Anmeldeliste als CSV (Semikolon, UTF-8 mit BOM für Excel) in _data/.
 * Alle Schreibzugriffe laufen unter einer exklusiven Sperre.
 */
declare(strict_types=1);

final class WsRegistry
{
    public const COLUMNS = [
        'nr', 'angemeldet_am', 'vorname', 'nachname', 'strasse', 'plz_ort',
        'telefon', 'email', 'tarif', 'betrag', 'bezahlt_am', 'anwesend',
        'storniert', 'bescheinigung_gesendet', 'nachforderung_gesendet', 'mail_status',
        // Zahlung und Rechnung
        'zahlungsart', 'rechnung_nr', 'rechnung_datum', 'zahlungsziel', 'rechnung_gesendet',
        'paypal_order_id', 'transaktion_id', 'erinnerung_gesendet',
    ];

    private const BOM = "\xEF\xBB\xBF";

    private string $dir;

    public function __construct(string $dir)
    {
        $this->dir = rtrim($dir, '/');
    }

    public function ensureDir(): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0755, true)) {
            throw new RuntimeException('Datenordner kann nicht angelegt werden.');
        }
        $htaccess = $this->dir . '/.htaccess';
        if (!is_file($htaccess)) {
            @file_put_contents($htaccess, "Require all denied\n");
        }
    }

    public function dir(): string
    {
        return $this->dir;
    }

    /**
     * Führt $fn unter exklusiver Sperre aus und gibt dessen Ergebnis zurück.
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public function locked(callable $fn)
    {
        $this->ensureDir();
        $handle = fopen($this->dir . '/.lock', 'c');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new RuntimeException('Sperre für die Anmeldeliste nicht verfügbar.');
        }
        try {
            return $fn();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @return list<array<string,string>> */
    public function all(): array
    {
        $file = $this->csvPath();
        if (!is_file($file)) {
            return [];
        }
        $handle = fopen($file, 'r');
        if ($handle === false) {
            throw new RuntimeException('Anmeldeliste nicht lesbar.');
        }
        $rows = [];
        $header = null;
        while (($cells = fgetcsv($handle, 0, ';', '"', '')) !== false) {
            if ($header === null) {
                $cells[0] = preg_replace('/^' . self::BOM . '/', '', (string) $cells[0]);
                $header = $cells;
                continue;
            }
            if ($cells === [null]) {
                continue;
            }
            $row = [];
            foreach (self::COLUMNS as $i => $col) {
                $pos = array_search($col, $header, true);
                $raw = $pos === false ? '' : (string) ($cells[$pos] ?? '');
                $row[$col] = self::unescapeCell($raw);
            }
            $rows[] = $row;
        }
        fclose($handle);
        return $rows;
    }

    /** Anzahl Plätze, die belegt sind (ohne Stornierungen). */
    public function activeCount(): int
    {
        return count(array_filter($this->all(), static fn(array $r): bool => $r['storniert'] !== '1'));
    }

    /** Vergibt die nächste fortlaufende Nummer (nie doppelt, auch nach Stornos). Nur unter Sperre aufrufen. */
    public function nextNumber(): int
    {
        $counterFile = $this->dir . '/counter.txt';
        $last = is_file($counterFile) ? (int) trim((string) file_get_contents($counterFile)) : 0;
        // Sicherheitsnetz, falls counter.txt verloren geht
        foreach ($this->all() as $row) {
            if (preg_match('/(\d+)$/', $row['nr'], $m)) {
                $last = max($last, (int) $m[1]);
            }
        }
        $next = $last + 1;
        if (file_put_contents($counterFile, (string) $next, LOCK_EX) === false) {
            throw new RuntimeException('Zähler kann nicht gespeichert werden.');
        }
        return $next;
    }

    /**
     * Nächste Rechnungsnummer im eigenen Nummernkreis (z. B. RE-WS-2026-001), ohne sie zu verbrauchen.
     * Erst commitInvoiceNumber() nach erfolgreichem append()/update() schreibt den Zähler:
     * schlägt das Speichern fehl, entsteht keine Lücke. Nur unter Sperre aufrufen.
     */
    public function nextInvoiceNumber(string $prefix): string
    {
        $last = $this->lastInvoiceNumber($prefix);
        return $prefix . str_pad((string) ($last + 1), 3, '0', STR_PAD_LEFT);
    }

    /** Merkt die vergebene Rechnungsnummer im Zähler (Sicherheitsnetz). Nur unter Sperre aufrufen. */
    public function commitInvoiceNumber(string $invoiceNr): void
    {
        if (preg_match('/(\d+)$/', $invoiceNr, $m)) {
            @file_put_contents($this->dir . '/rechnung-counter.txt', (string) (int) $m[1], LOCK_EX);
        }
    }

    private function lastInvoiceNumber(string $prefix): int
    {
        $counterFile = $this->dir . '/rechnung-counter.txt';
        $last = is_file($counterFile) ? (int) trim((string) file_get_contents($counterFile)) : 0;
        foreach ($this->all() as $row) {
            if (str_starts_with($row['rechnung_nr'], $prefix) && preg_match('/(\d+)$/', $row['rechnung_nr'], $m)) {
                $last = max($last, (int) $m[1]);
            }
        }
        return $last;
    }

    /** Nur unter Sperre aufrufen. */
    public function append(array $row): void
    {
        $rows = $this->all();
        $rows[] = self::normalize($row);
        $this->writeAll($rows);
    }

    /**
     * Ersetzt Zeilen anhand der Nummer. $changes: nr => [spalte => wert]. Nur unter Sperre aufrufen.
     * @param array<string, array<string,string>> $changes
     */
    public function update(array $changes): void
    {
        $rows = array_map(
            static fn(array $r): array => isset($changes[$r['nr']])
                ? self::normalize(array_merge($r, array_intersect_key($changes[$r['nr']], array_flip(self::COLUMNS))))
                : $r,
            $this->all()
        );
        $this->writeAll($rows);
    }

    public function find(string $nr): ?array
    {
        foreach ($this->all() as $row) {
            if ($row['nr'] === $nr) {
                return $row;
            }
        }
        return null;
    }

    public function csvPath(): string
    {
        return $this->dir . '/anmeldungen.csv';
    }

    /** @param list<array<string,string>> $rows */
    private function writeAll(array $rows): void
    {
        $tmp = $this->csvPath() . '.tmp';
        $handle = fopen($tmp, 'w');
        if ($handle === false) {
            throw new RuntimeException('Anmeldeliste nicht schreibbar.');
        }
        fwrite($handle, self::BOM);
        fputcsv($handle, self::COLUMNS, ';', '"', '');
        foreach ($rows as $row) {
            $line = array_map(static fn(string $col): string => self::escapeCell((string) ($row[$col] ?? '')), self::COLUMNS);
            fputcsv($handle, $line, ';', '"', '');
        }
        fclose($handle);
        if (!rename($tmp, $this->csvPath())) {
            throw new RuntimeException('Anmeldeliste konnte nicht ersetzt werden.');
        }
    }

    private static function normalize(array $row): array
    {
        $out = [];
        foreach (self::COLUMNS as $col) {
            $out[$col] = (string) ($row[$col] ?? '');
        }
        return $out;
    }

    /** Schutz vor Formel-Injection beim Öffnen in Excel. */
    private static function escapeCell(string $value): string
    {
        // Nur reine Zahlen/Telefonnummern dürfen mit + oder - beginnen
        if ($value !== '' && preg_match('/^[=+\-@\t\r]/', $value) && !preg_match('/^[+\-]?\d[\d\s().\/\-]*$/', $value)) {
            return "'" . $value;
        }
        return $value;
    }

    private static function unescapeCell(string $value): string
    {
        if (preg_match("/^'[=@\t\r+\-]/", $value)) {
            return substr($value, 1);
        }
        return $value;
    }
}
