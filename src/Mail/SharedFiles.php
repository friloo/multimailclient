<?php
declare(strict_types=1);

namespace App\Mail;

use App\Calendar\Calendar;
use App\Calendar\Ics;
use App\Core\Audit;
use App\Core\Database;
use App\Core\I18n;
use App\Core\Paths;
use App\Core\Settings;
use App\Core\Vault;
use App\Support\Push;

/**
 * Große Anhänge als Download-Link: Die Datei bleibt auf dem eigenen Server, die Mail enthält nur einen
 * Link mit Ablaufdatum. Der Link ist ein zufälliges Token (128 Bit) – wer ihn kennt, kann die Datei laden,
 * bis er abläuft oder in den Einstellungen zurückgezogen wird. Abgelaufene Dateien löscht der Cronjob.
 */
final class SharedFiles
{
    /** Höchstgröße aller Link-Anhänge eines Entwurfs. */
    public const MAX_LINK_TOTAL = 2 * 1024 * 1024 * 1024;

    public static function path(string $storageName): string
    {
        return Paths::storage('shared/' . basename($storageName));
    }

    /** Adresse der Installation für Links in Mails. */
    public static function baseUrl(): string
    {
        $base = rtrim(Push::siteUrl(), '/');
        if ($base === '') {
            // Installation nur über http erreichbar (z. B. im Heimnetz): dann eben diese Adresse
            $base = rtrim((string) Settings::get('site_url_http', ''), '/');
        }
        if (!preg_match('#^https?://#i', $base)) {
            throw new \InvalidArgumentException('Für Download-Links ist die Adresse dieser Installation noch unbekannt. Bitte MultiMailClient einmal über https öffnen oder base_url in config/config.php eintragen.');
        }
        return $base;
    }

    public static function url(string $token): string
    {
        return self::baseUrl() . '/d/' . $token;
    }

    public static function days(): int
    {
        return max(1, min(90, (int) Settings::get('link_days', 14)));
    }

    /** Ab welcher Größe ein Anhang automatisch als Link geht (Bytes, 0 = nie). */
    public static function threshold(): int
    {
        return max(0, min(25, (int) Settings::get('link_threshold_mb', 10))) * 1024 * 1024;
    }

    /**
     * Datei freigeben (kopiert sie in storage/shared). @param list<string> $recipients
     * @return array{id: int, token: string, url: string, filename: string, size: int, expires_at: string}
     */
    public static function create(string $source, string $filename, string $mime, string $subject = '', array $recipients = [], ?int $days = null): array
    {
        if (!is_file($source)) {
            throw new \RuntimeException('Anhang fehlt: ' . $filename);
        }
        $base = self::baseUrl(); // zuerst: ohne bekannte Adresse nichts ablegen
        $db = Database::get();
        $token = bin2hex(random_bytes(16));
        $storage = bin2hex(random_bytes(16)) . '.bin';
        $dest = self::path($storage);
        Paths::ensureDir(dirname($dest));
        if (!@copy($source, $dest)) {
            throw new \RuntimeException('Datei für den Download-Link kann nicht gespeichert werden – Schreibrechte für storage/ prüfen.');
        }
        Vault::encryptFileInPlace($dest); // Quelle war noch unverschlüsselt (Altbestand)
        $size = Vault::plainSize($dest);
        $expires = gmdate('Y-m-d H:i:s', time() + ($days ?? self::days()) * 86400);
        $id = $db->insert('shared_files', [
            'token' => $token,
            'filename' => mb_substr($filename, 0, 255),
            'mime' => mb_substr($mime, 0, 150),
            'size' => $size,
            'storage_name' => $storage,
            'subject' => mb_substr($subject, 0, 255),
            'recipients' => mb_substr(implode(', ', $recipients), 0, 500),
            'expires_at' => $expires,
            'downloads' => 0,
            'created_at' => $db->now(),
        ]);
        return ['id' => $id, 'token' => $token, 'url' => $base . '/d/' . $token, 'filename' => $filename, 'size' => $size, 'expires_at' => $expires];
    }

    /** Gültige Freigabe zum Token oder null (unbekannt/abgelaufen). */
    public static function findValid(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            return null;
        }
        $row = Database::get()->one('SELECT * FROM #__shared_files WHERE token = :t', ['t' => $token]);
        if ($row === null || $row['expires_at'] <= gmdate('Y-m-d H:i:s') || !is_file(self::path($row['storage_name']))) {
            return null;
        }
        return $row;
    }

    public static function countDownload(int $id): void
    {
        $db = Database::get();
        $db->query('UPDATE #__shared_files SET downloads = downloads + 1, last_download_at = :n WHERE id = :id', ['n' => $db->now(), 'id' => $id]);
    }

    /** Aktive Freigaben für die Einstellungen, neueste zuerst. */
    public static function active(): array
    {
        $rows = Database::get()->all('SELECT * FROM #__shared_files WHERE expires_at > :n ORDER BY id DESC LIMIT 200', ['n' => gmdate('Y-m-d H:i:s')]);
        return array_map(static fn ($r) => [
            'id' => (int) $r['id'],
            'filename' => $r['filename'],
            'size' => (int) $r['size'],
            'subject' => $r['subject'],
            'recipients' => $r['recipients'],
            'expires_at' => gmdate('c', (int) strtotime($r['expires_at'] . ' UTC')),
            'created_at' => gmdate('c', (int) strtotime($r['created_at'] . ' UTC')),
            'downloads' => (int) $r['downloads'],
            'last_download_at' => $r['last_download_at'] ? gmdate('c', (int) strtotime($r['last_download_at'] . ' UTC')) : null,
        ], $rows);
    }

    /** Link sofort ungültig machen und Datei löschen. */
    public static function revoke(int $id): void
    {
        $db = Database::get();
        $row = $db->one('SELECT * FROM #__shared_files WHERE id = :id', ['id' => $id]);
        if ($row === null) {
            return;
        }
        @unlink(self::path($row['storage_name']));
        $db->delete('shared_files', 'id = :id', ['id' => $id]);
        Audit::log('shared_file.revoked', ['filename' => $row['filename']]);
    }

    /** Abgelaufene Freigaben samt Dateien löschen (Cronjob). */
    public static function cleanup(): int
    {
        $db = Database::get();
        $n = 0;
        foreach ($db->all('SELECT id, storage_name FROM #__shared_files WHERE expires_at <= :n LIMIT 500', ['n' => gmdate('Y-m-d H:i:s')]) as $r) {
            @unlink(self::path($r['storage_name']));
            $db->delete('shared_files', 'id = :id', ['id' => (int) $r['id']]);
            $n++;
        }
        return $n;
    }

    /** Hinweisblock für die Mail. @param list<array{url: string, filename: string, size: int, expires_at: string}> $shares */
    public static function linkBlockHtml(array $shares): string
    {
        if (!$shares) {
            return '';
        }
        $expires = max(array_column($shares, 'expires_at'));
        $tz = Ics::zone(Calendar::timezone()) ?? new \DateTimeZone('UTC');
        $date = (new \DateTimeImmutable($expires, new \DateTimeZone('UTC')))->setTimezone($tz)->format(I18n::lang() === 'en' ? 'Y-m-d' : 'd.m.Y');
        $esc = static fn (string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $items = '';
        foreach ($shares as $s) {
            $items .= '<li style="margin: 2px 0;"><a href="' . $esc($s['url']) . '">' . $esc($s['filename']) . '</a> <span style="color: #6b7280;">(' . $esc(self::formatSize((int) $s['size'])) . ')</span></li>';
        }
        $title = count($shares) === 1 ? I18n::t('Datei zum Herunterladen') : I18n::t('Dateien zum Herunterladen');
        return '<div style="margin: 16px 0; padding: 10px 14px; border: 1px solid #d1d5db; border-radius: 8px; background: #f9fafb;">'
            . '<div style="font-weight: bold;">📎 ' . $esc($title) . '</div>'
            . '<ul style="margin: 6px 0; padding-left: 20px;">' . $items . '</ul>'
            . '<div style="color: #6b7280; font-size: 12px;">' . $esc(sprintf(I18n::t('Der Link ist bis %s gültig.'), $date)) . '</div></div>';
    }

    public static function formatSize(int $bytes): string
    {
        $en = I18n::lang() === 'en';
        if ($bytes >= 1024 * 1024) {
            $v = number_format($bytes / 1048576, 1, $en ? '.' : ',', '');
            return $v . ' MB';
        }
        return max(1, (int) round($bytes / 1024)) . ' KB';
    }
}
