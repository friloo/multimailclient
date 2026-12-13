<?php
declare(strict_types=1);

namespace App\Support;

/** Zerlegt eine CHANGELOG.md an "## <version>"-Abschnitten. */
final class Changelog
{
    /**
     * @return array<int, array{version: ?string, heading: string, text: string, html: string}>
     *         in Dateireihenfolge (neueste zuerst)
     */
    public static function parse(string $markdown): array
    {
        $sections = [];
        $current = null;
        foreach (preg_split('/\r\n|\r|\n/', $markdown) ?: [] as $line) {
            if (preg_match('/^##\s+(.+?)\s*$/', $line, $m) && !str_starts_with($line, '###')) {
                if ($current !== null) {
                    $sections[] = $current;
                }
                $heading = trim($m[1]);
                $version = preg_match('/\[?v?(\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?)\]?/', $heading, $v) ? $v[1] : null;
                $current = ['version' => $version, 'heading' => $heading, 'lines' => []];
                continue;
            }
            if ($current !== null) {
                $current['lines'][] = $line;
            }
        }
        if ($current !== null) {
            $sections[] = $current;
        }

        return array_map(static function (array $s): array {
            $text = trim(implode("\n", $s['lines']));
            return [
                'version' => $s['version'],
                'heading' => $s['heading'],
                'text' => $text,
                'html' => Markdown::toHtml($text),
            ];
        }, $sections);
    }

    public static function fromFile(string $file): array
    {
        return is_file($file) ? self::parse((string) file_get_contents($file)) : [];
    }
}
