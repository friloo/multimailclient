<?php
declare(strict_types=1);

namespace App\Update;

/**
 * HTTP-Client für den Update-Proxy: nur HTTPS (auch bei Weiterleitungen),
 * begrenzte Weiterleitungen, maßvolle Timeouts, ZIP-Download direkt in eine Datei.
 * Sendet KEINE Zugangsdaten und keine Rechnernamen.
 */
class HttpClient
{
    private const USER_AGENT = 'MultiMailClient-Updater';
    private const MAX_REDIRECTS = 3;

    public function getJson(string $url, int $timeout = 20): array
    {
        [$status, $body] = $this->request($url, $timeout, null);
        $data = json_decode($body, true);
        if ($status === 503 && is_array($data)) {
            $code = (string) ($data['error'] ?? $data['code'] ?? '');
            $retry = isset($data['retry_after']) ? (int) $data['retry_after'] : null;
            $msg = match ($code) {
                'mirror_pending' => 'Der neue Stand wird gerade bereitgestellt. Bitte in einigen Minuten erneut versuchen.',
                'not_released' => 'Es liegt noch keine freigegebene Fassung vor. Bitte später erneut versuchen.',
                default => 'Der Update-Server ist vorübergehend nicht verfügbar. Bitte später erneut versuchen.',
            };
            throw new UpdateException($msg . ($retry ? " (in etwa {$retry} Sekunden)" : ''), $retry);
        }
        if ($status < 200 || $status >= 300) {
            throw new UpdateException("Der Update-Server antwortet mit Fehler {$status}.");
        }
        if (!is_array($data)) {
            throw new UpdateException('Der Update-Server hat keine gültige Antwort geliefert.');
        }
        return $data;
    }

    public function getText(string $url, int $timeout = 20): string
    {
        [$status, $body] = $this->request($url, $timeout, null);
        if ($status < 200 || $status >= 300) {
            throw new UpdateException("Der Update-Server antwortet mit Fehler {$status}.");
        }
        return $body;
    }

    /** Lädt in eine Datei. Liefert die Antwort-Kopfzeilen (kleingeschrieben). */
    public function download(string $url, string $targetFile, int $timeout = 180): array
    {
        $fh = @fopen($targetFile, 'wb');
        if ($fh === false) {
            throw new UpdateException("Datei nicht schreibbar: {$targetFile} – bitte Schreibrechte für storage/ prüfen.");
        }
        try {
            [$status, , $headers] = $this->request($url, $timeout, $fh);
        } finally {
            fclose($fh);
        }
        if ($status === 503) {
            $body = (string) @file_get_contents($targetFile, false, null, 0, 4096);
            $data = json_decode($body, true);
            $retry = is_array($data) && isset($data['retry_after']) ? (int) $data['retry_after'] : null;
            throw new UpdateException('Der Stand wird gerade bereitgestellt. Bitte später erneut versuchen.', $retry);
        }
        if ($status < 200 || $status >= 300) {
            throw new UpdateException("Download fehlgeschlagen: Der Update-Server antwortet mit Fehler {$status}.");
        }
        return $headers;
    }

    /** @return array{0:int, 1:string, 2:array} Status, Body (leer bei Datei), Kopfzeilen */
    protected function request(string $url, int $timeout, $sink): array
    {
        if (!str_starts_with(strtolower($url), 'https://')) {
            throw new UpdateException('Aus Sicherheitsgründen sind nur HTTPS-Verbindungen zum Update-Server erlaubt.');
        }
        if (!function_exists('curl_init')) {
            throw new UpdateException('Die PHP-Erweiterung „curl“ fehlt auf diesem Server – bitte beim Hoster aktivieren.');
        }
        $headers = [];
        $ch = curl_init($url);
        $opts = [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => self::MAX_REDIRECTS,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => self::USER_AGENT,
            CURLOPT_HTTPHEADER => ['Accept: application/json, application/zip, text/markdown, */*'],
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ];
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $opts[CURLOPT_PROTOCOLS_STR] = 'https';
            $opts[CURLOPT_REDIR_PROTOCOLS_STR] = 'https';
        } else {
            $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
            $opts[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTPS;
        }
        if ($sink !== null) {
            $opts[CURLOPT_FILE] = $sink;
        } else {
            $opts[CURLOPT_RETURNTRANSFER] = true;
        }
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        $errno = curl_errno($ch);
        curl_close($ch);

        if ($body === false || $errno !== 0) {
            $host = (string) parse_url($url, PHP_URL_HOST);
            throw new UpdateException("Der Update-Server ({$host}) ist nicht erreichbar: {$err}");
        }
        return [$status, $sink === null ? (string) $body : '', $headers];
    }
}
