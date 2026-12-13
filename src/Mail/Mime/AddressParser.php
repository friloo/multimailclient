<?php
declare(strict_types=1);

namespace App\Mail\Mime;

/** Zerlegt Adresslisten ("Name" <a@b>, c@d, Gruppe: …;). */
final class AddressParser
{
    /** @return array<int, array{name: string, email: string}> */
    public static function parse(?string $value): array
    {
        if ($value === null || trim($value) === '') {
            return [];
        }
        $out = [];
        foreach (self::split($value) as $chunk) {
            $chunk = trim($chunk);
            if ($chunk === '') {
                continue;
            }
            // Gruppen-Syntax "Gruppe: a@b, c@d;"
            if (preg_match('/^[^"<]*?:\s*(.*?);?$/s', $chunk, $g) && !str_contains($chunk, '<') && substr_count($chunk, '@') >= 1 && str_contains($chunk, ':')) {
                foreach (self::parse($g[1]) as $a) {
                    $out[] = $a;
                }
                continue;
            }
            // Manche Mailer kodieren den GANZEN Eintrag als Encoded-Word ("=?utf-8?b?…?=" = "Name <a@b>").
            if (!str_contains($chunk, '<') && str_contains($chunk, '=?')) {
                $decoded = HeaderDecoder::decode($chunk);
                if (preg_match('/^(.*)<([^<>]+@[^<>]+)>\s*$/su', $decoded, $m)) {
                    $name = trim(trim($m[1]), '"');
                    $email = trim($m[2]);
                    $out[] = ['name' => $name, 'email' => $email];
                    continue;
                }
            }
            if (preg_match('/^(.*)<([^>]*)>\s*$/s', $chunk, $m)) {
                $name = trim($m[1]);
                $email = trim($m[2]);
            } else {
                $name = '';
                $email = trim(preg_replace('/\(.*?\)/', '', $chunk) ?? $chunk);
            }
            if (strlen($name) >= 2 && $name[0] === '"' && str_ends_with($name, '"')) {
                $name = stripcslashes(substr($name, 1, -1));
            }
            $name = HeaderDecoder::decode($name);
            $email = HeaderDecoder::clean(HeaderDecoder::decode($email));
            $email = trim($email, " \t'\"");
            if (!str_contains($email, '@')) {
                continue; // z. B. "undisclosed-recipients:;"
            }
            $out[] = ['name' => trim($name), 'email' => $email];
        }
        return $out;
    }

    public static function first(?string $value): array
    {
        return self::parse($value)[0] ?? ['name' => '', 'email' => ''];
    }

    public static function isValidEmail(string $email): bool
    {
        return (bool) filter_var($email, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE)
            || (bool) preg_match('/^[^\s@<>()",;:]+@[^\s@<>()",;:]+\.[^\s@<>()",;:]+$/u', $email);
    }

    /** Formatiert für die Anzeige: "Name <mail>" */
    public static function format(array $addr): string
    {
        return $addr['name'] !== '' ? $addr['name'] . ' <' . $addr['email'] . '>' : $addr['email'];
    }

    /** Trennt an Kommas außerhalb von Anführungszeichen und spitzen Klammern. */
    private static function split(string $value): array
    {
        $out = [];
        $buf = '';
        $inQuote = false;
        $inAngle = false;
        $len = strlen($value);
        for ($i = 0; $i < $len; $i++) {
            $c = $value[$i];
            if ($c === '\\' && $inQuote && $i + 1 < $len) {
                $buf .= $c . $value[++$i];
                continue;
            }
            if ($c === '"') {
                $inQuote = !$inQuote;
            } elseif ($c === '<' && !$inQuote) {
                $inAngle = true;
            } elseif ($c === '>' && !$inQuote) {
                $inAngle = false;
            } elseif (($c === ',' || $c === ';') && !$inQuote && !$inAngle) {
                $out[] = $buf;
                $buf = '';
                continue;
            }
            $buf .= $c;
        }
        $out[] = $buf;
        return $out;
    }
}
