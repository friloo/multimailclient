<?php
declare(strict_types=1);

namespace App\Core;

/** Persistente App-Einstellungen (Schlüssel/Wert, JSON-kodiert). */
final class Settings
{
    private static array $cache = [];
    private static bool $loaded = false;

    public static function defaults(): array
    {
        return [
            'update_channel' => 'stable',
            'images_default' => 'block',        // block | allow
            'mark_read_on_open' => true,
            'sync_interval' => 120,              // Sekunden, Abgleich im Browser
            'theme' => 'auto',                   // auto | light | dark
            'language' => 'de',                  // de | en (Oberfläche)
            'density' => 'comfortable',
            'ui_style' => 'modern',              // modern | classic
            'sender_icons' => true,             // Favicon der Absender-Domain als Bild
            'undo_send_seconds' => 10,          // Senden rückgängig: Wartezeit in Sekunden (0 = aus)
            'page_size' => 50,
            'ai_unsubscribe_mailto' => false,    // KI darf Abmelde-Mails ohne Rückfrage senden (Standard: nein – erst Freigabe)
            'privacy_url' => '',
            'cron_last_run' => null,
            'mail_cache_mb' => 300,
            'search_fulltext' => true,
            'spam_learning' => true,            // lernender Spamfilter
            'timezone' => 'Europe/Berlin',
            'link_threshold_mb' => 10,          // Anhänge ab dieser Größe als Download-Link senden (0 = nie automatisch)
            'link_days' => 14,                  // so lange gelten Download-Links
            'calendar_hidden_accounts' => [],
            'sidebar_collapsed' => [],          // eingeklappte Bereiche der Seitenleiste (Konto-IDs, „d:domain“, „searches“)   // Postfächer, deren Termine im Kalender ausgeblendet sind
            'anthropic_api_key' => '',           // verschlüsselt (Crypto)
            'ai_model' => 'claude-opus-5-5',
        ];
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        self::load();
        if (array_key_exists($key, self::$cache)) {
            return self::$cache[$key];
        }
        return $default ?? (self::defaults()[$key] ?? null);
    }

    public static function all(): array
    {
        self::load();
        return array_merge(self::defaults(), self::$cache);
    }

    public static function set(string $key, mixed $value): void
    {
        $db = Database::get();
        $json = json_encode($value, JSON_UNESCAPED_UNICODE);
        if ($db->driver() === 'mysql') {
            $db->query('INSERT INTO #__settings (`key`, `value`) VALUES (:k, :v) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)', ['k' => $key, 'v' => $json]);
        } else {
            $db->query('INSERT OR REPLACE INTO #__settings ("key", "value") VALUES (:k, :v)', ['k' => $key, 'v' => $json]);
        }
        self::$cache[$key] = $value;
    }

    public static function reset(): void
    {
        self::$cache = [];
        self::$loaded = false;
    }

    private static function load(): void
    {
        if (self::$loaded) {
            return;
        }
        self::$loaded = true;
        try {
            foreach (Database::get()->all('SELECT `key`, `value` FROM #__settings') as $row) {
                self::$cache[$row['key']] = json_decode((string) $row['value'], true);
            }
        } catch (\Throwable $e) {
            Log::warning('Einstellungen nicht lesbar: ' . $e->getMessage());
        }
    }
}
