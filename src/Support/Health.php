<?php
declare(strict_types=1);

namespace App\Support;

use App\App;
use App\Core\Database;
use App\Core\Paths;
use App\Core\Settings;
use App\Database\Migrator;
use App\Mail\Accounts;

/**
 * Systemzustand für Admins: alles, was man bei „Es kommen keine Mails“ oder „Push geht nicht“
 * zuerst wissen will – auf einen Blick, mit Hinweis, was zu tun ist.
 * Jede Prüfung: ['group', 'label', 'status' => ok|warn|bad|info, 'value', 'hint'].
 */
final class Health
{
    /** @return list<array{group: string, label: string, status: string, value: string, hint: string}> */
    public static function checks(): array
    {
        $out = [];
        $add = static function (string $group, string $label, string $status, string $value, string $hint = '') use (&$out): void {
            $out[] = ['group' => $group, 'label' => $label, 'status' => $status, 'value' => $value, 'hint' => $hint];
        };
        $db = Database::get();

        // ---- Abruf im Hintergrund
        $last = Settings::get('cron_last_run');
        $age = is_string($last) && ($ts = strtotime($last)) !== false ? time() - $ts : null;
        if ($age === null) {
            $add('Abruf', 'Webcron', 'bad', 'noch nie gelaufen', 'Ohne Webcron holt der Server keine Mails, solange keine Seite offen ist – dann gibt es auch keine Push-Meldungen. Einrichten unter Einstellungen → Allgemein → Benachrichtigungen.');
        } else {
            $add('Abruf', 'Webcron', $age <= 20 * 60 ? 'ok' : ($age <= 3 * 3600 ? 'warn' : 'bad'), self::ago($age),
                $age <= 20 * 60 ? '' : 'Der letzte Lauf ist länger her als erwartet. Läuft der Cronjob beim Hoster noch?');
        }

        // ---- Konten
        foreach (Accounts::all() as $a) {
            $name = (string) ($a['name'] !== '' ? $a['name'] : $a['email']);
            if (!(int) $a['enabled']) {
                $add('Konten', $name, 'info', 'ausgeschaltet');
                continue;
            }
            $syncAge = $a['last_sync_at'] ? time() - (int) strtotime($a['last_sync_at'] . ' UTC') : null;
            if ((string) $a['last_error'] !== '') {
                $add('Konten', $name, 'bad', 'Fehler beim Abruf', (string) $a['last_error']);
            } elseif ($syncAge === null) {
                $add('Konten', $name, 'warn', 'noch nicht abgerufen');
            } else {
                $quota = (int) $a['quota_total'] > 0 ? (int) $a['quota_used'] / (int) $a['quota_total'] : 0;
                $add('Konten', $name, $syncAge > 6 * 3600 ? 'warn' : ($quota >= 0.9 ? 'warn' : 'ok'),
                    'zuletzt abgerufen ' . self::ago($syncAge) . ($quota > 0 ? ' · Postfach zu ' . round($quota * 100) . ' % voll' : ''),
                    $quota >= 0.9 ? 'Das Postfach ist fast voll – neue Mails werden bald abgewiesen.' : '');
            }
            $smime = \App\Mail\Smime::identity((int) $a['id']);
            if ($smime !== null && $smime['not_after'] !== null) {
                $days = (int) floor(((int) strtotime($smime['not_after'] . ' UTC') - time()) / 86400);
                if ($days < 30) {
                    $add('Konten', $name . ' – S/MIME-Zertifikat', $days < 0 ? 'bad' : 'warn',
                        $days < 0 ? 'abgelaufen' : 'läuft in ' . $days . ' Tagen ab',
                        'Ein neues Zertifikat lässt sich unter Einstellungen → Sicherheit hochladen. Abgelaufene Zertifikate werden zum Signieren nicht mehr verwendet.');
                }
            }
        }

        // ---- Versand
        $stuck = (int) $db->value("SELECT COUNT(*) FROM #__drafts WHERE status = 'scheduled' AND send_at < :t", ['t' => gmdate('Y-m-d H:i:s', time() - 15 * 60)]);
        $add('Versand', 'Geplante Nachrichten', $stuck > 0 ? 'warn' : 'ok', $stuck > 0 ? $stuck . ' überfällig' : 'nichts überfällig',
            $stuck > 0 ? 'Geplante Nachrichten werden vom Webcron oder bei geöffneter Seite verschickt.' : '');

        // ---- Server
        $add('Server', 'Version', 'info', App::VERSION);
        $add('Server', 'PHP', version_compare(PHP_VERSION, '8.1.0', '>=') ? 'ok' : 'bad', PHP_VERSION);
        $missing = array_values(array_filter(['pdo_mysql', 'mbstring', 'openssl', 'sodium', 'dom', 'curl', 'iconv', 'fileinfo'], static fn ($e) => !extension_loaded($e)));
        $add('Server', 'PHP-Erweiterungen', $missing ? 'warn' : 'ok', $missing ? 'fehlt: ' . implode(', ', $missing) : 'vollständig');
        $mem = self::bytes((string) ini_get('memory_limit'));
        $add('Server', 'Arbeitsspeicher (memory_limit)', $mem !== -1 && $mem < 128 * 1024 * 1024 ? 'warn' : 'ok', $mem === -1 ? 'unbegrenzt' : self::size($mem),
            $mem !== -1 && $mem < 128 * 1024 * 1024 ? 'Für große Anhänge und Postfach-Umzüge sind 256M empfehlenswert.' : '');
        $up = min(self::bytes((string) ini_get('upload_max_filesize')), self::bytes((string) ini_get('post_max_size')));
        $add('Server', 'Größte Hochladung', $up > 0 && $up < 10 * 1024 * 1024 ? 'warn' : 'ok', self::size($up),
            $up > 0 && $up < 10 * 1024 * 1024 ? 'Größere Anhänge scheitern. upload_max_filesize und post_max_size beim Hoster erhöhen.' : '');
        $add('Server', 'Laufzeit je Aufruf (max_execution_time)', 'info', ((int) ini_get('max_execution_time') ?: 0) === 0 ? 'unbegrenzt' : (int) ini_get('max_execution_time') . ' s');

        // ---- Datenbank
        $pending = [];
        try {
            $pending = Migrator::default()->pending();
        } catch (\Throwable) {
        }
        $add('Datenbank', 'Aktualisierungen der Datenbank', $pending ? 'warn' : 'ok', $pending ? count($pending) . ' ausstehend' : 'aktuell',
            $pending ? 'Unter Einstellungen → Aktualisierung „Datenbank aktualisieren“ ausführen.' : '');
        try {
            $size = (int) $db->value(
                'SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE :p',
                ['p' => str_replace('_', '\\_', $db->prefix()) . '%']
            );
            $add('Datenbank', 'Größe', 'info', self::size($size));
            $add('Datenbank', 'Server', 'info', (string) $db->value('SELECT VERSION()'));
        } catch (\Throwable) {
        }

        // ---- Speicher
        $dir = Paths::storage();
        $add('Speicher', 'Ordner storage beschreibbar', is_writable($dir) ? 'ok' : 'bad', is_writable($dir) ? 'ja' : 'nein',
            is_writable($dir) ? '' : 'Ohne Schreibrechte gehen Anhänge, Zwischenspeicher und Protokolle verloren.');
        $free = @disk_free_space($dir);
        if ($free !== false) {
            $add('Speicher', 'Freier Platz', $free < 200 * 1024 * 1024 ? 'warn' : 'ok', self::size((int) $free));
        }

        // ---- Verschlüsselung gespeicherter Inhalte
        if (!\App\Core\Vault::enabled()) {
            $add('Speicher', 'Inhalte verschlüsselt', 'bad', 'nein', 'In config/config.php fehlt ein gültiger app_key.');
        } elseif (VaultMigration::done()) {
            $add('Speicher', 'Inhalte verschlüsselt', 'ok', 'ja', 'Mail-Zwischenspeicher, Anhänge, Entwürfe, Signaturen, Textbausteine, Kontakte, Termine, Serienmails und Protokoll-Details. Der Schlüssel steht in config/config.php – bewahren Sie eine Kopie davon sicher auf.');
        } else {
            $p = VaultMigration::pendingFields();
            $add('Speicher', 'Inhalte verschlüsselt', 'info', 'läuft', 'Ältere Inhalte werden im Hintergrund verschlüsselt' . ($p ? " (noch {$p} Datenbankeinträge)" : '') . '. Das geschieht beim Abruf über den Webcron oder bei geöffneter Seite.');
        }
        if (\App\Core\Vault::enabled()) {
            $add('Speicher', 'Schlüssel gesichert', KeyBackup::backedUp() ? 'ok' : 'warn', KeyBackup::backedUp() ? 'ja' : 'nein',
                KeyBackup::backedUp() ? '' : 'Laden Sie unter Einstellungen → Sicherung eine Schlüsselsicherung herunter. Ohne sie sind die gespeicherten Inhalte nach einem Serverumzug oder einer Neuinstallation verloren.');
            $bad = KeyBackup::unreadable(200);
            $add('Speicher', 'Gespeicherte Inhalte lesbar', $bad === 0 ? 'ok' : 'bad', $bad === 0 ? 'ja' : 'nein',
                $bad === 0 ? '' : "{$bad} gespeicherte Einträge passen zu keinem eingetragenen Schlüssel – etwa nach einer Neuinstallation. Spielen Sie unter Einstellungen → Sicherung die Schlüsselsicherung ein.");
        }

        // ---- Fehlerprotokoll
        [$count, $recent] = self::recentErrors();
        $add('Protokoll', 'Fehler in den letzten 24 Stunden', $count === 0 ? 'ok' : ($count > 20 ? 'bad' : 'warn'), (string) $count,
            $recent ? implode("\n", $recent) : '');
        return $out;
    }

    /** @return array{0: int, 1: list<string>} Anzahl der Fehler der letzten 24 h und die letzten fünf. */
    private static function recentErrors(): array
    {
        $since = gmdate('Y-m-d H:i:s', time() - 86400);
        $lines = [];
        foreach ([gmdate('Y-m', time() - 86400), gmdate('Y-m')] as $month) {
            $file = Paths::storage('logs/app-' . $month . '.log');
            if (!is_file($file)) {
                continue;
            }
            // Nur das Ende der Datei lesen – das Protokoll kann groß werden
            $fh = @fopen($file, 'rb');
            if (!$fh) {
                continue;
            }
            $len = (int) filesize($file);
            fseek($fh, max(0, $len - 512 * 1024));
            $chunk = (string) stream_get_contents($fh);
            fclose($fh);
            foreach (explode("\n", $chunk) as $l) {
                if (str_contains($l, '[ERROR]') && substr($l, 0, 19) >= $since) {
                    $lines[] = $l;
                }
            }
        }
        $lines = array_values(array_unique($lines));
        return [count($lines), array_map(static fn ($l) => mb_substr($l, 0, 300), array_slice($lines, -5))];
    }

    private static function ago(int $s): string
    {
        return match (true) {
            $s < 90 => 'gerade eben',
            $s < 5400 => 'vor ' . round($s / 60) . ' Minuten',
            $s < 172800 => 'vor ' . round($s / 3600) . ' Stunden',
            default => 'vor ' . round($s / 86400) . ' Tagen',
        };
    }

    private static function bytes(string $v): int
    {
        $v = trim($v);
        if ($v === '' || $v === '-1') {
            return -1;
        }
        $n = (int) $v;
        return match (strtolower(substr($v, -1))) {
            'g' => $n * 1024 ** 3,
            'm' => $n * 1024 ** 2,
            'k' => $n * 1024,
            default => $n,
        };
    }

    private static function size(int $b): string
    {
        if ($b < 0) {
            return 'unbegrenzt';
        }
        foreach (['GB' => 1024 ** 3, 'MB' => 1024 ** 2, 'KB' => 1024] as $u => $f) {
            if ($b >= $f) {
                return number_format($b / $f, $b >= 10 * $f ? 0 : 1, ',', '.') . ' ' . $u;
            }
        }
        return $b . ' Bytes';
    }
}
