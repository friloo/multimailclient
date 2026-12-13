<?php
declare(strict_types=1);

namespace App\Update;

use App\Core\Config;
use App\Core\Log;
use App\Core\Settings;

/** Erzeugt den Updater für den aktiven oder einen übergebenen Kanal. */
final class UpdaterFactory
{
    public const DEFAULT_CHANNEL = 'stable';

    /** @return array<string,string> */
    public static function channels(): array
    {
        $shipped = is_file(MMC_ROOT . '/config/channels.php') ? (array) require MMC_ROOT . '/config/channels.php' : [];
        $local = (array) Config::get('update.channels', []);
        $all = array_merge($shipped, $local);
        return array_filter($all, static fn ($url) => is_string($url) && str_starts_with($url, 'https://'));
    }

    public static function activeChannel(): string
    {
        try {
            $ch = (string) Settings::get('update_channel', self::DEFAULT_CHANNEL);
        } catch (\Throwable $e) {
            Log::warning('Kanal nicht lesbar, nutze stable: ' . $e->getMessage());
            $ch = self::DEFAULT_CHANNEL;
        }
        return array_key_exists($ch, self::channels()) ? $ch : self::DEFAULT_CHANNEL;
    }

    public static function setChannel(string $channel): void
    {
        if (!array_key_exists($channel, self::channels())) {
            throw new \InvalidArgumentException("Unbekannter Update-Kanal: {$channel}");
        }
        Settings::set('update_channel', $channel);
    }

    public static function make(?string $channel = null, ?HttpClient $http = null): Updater
    {
        $channel ??= self::activeChannel();
        $channels = self::channels();
        if (!array_key_exists($channel, $channels)) {
            throw new \InvalidArgumentException("Unbekannter Update-Kanal: {$channel}");
        }
        return new Updater(
            $channel,
            $channels[$channel],
            $http ?? new HttpClient(),
            MMC_ROOT,
            new Version(),
            new Progress(),
            new Maintenance(),
            ProtectedPaths::fromConfig(),
        );
    }
}
