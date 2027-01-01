<?php
declare(strict_types=1);

namespace App\Mail;

use App\Core\Database;
use App\Mail\Mime\AddressParser;

/** vCard (3.0/4.0, auch 2.1) für das Adressbuch: Namen und E-Mail-Adressen lesen und schreiben. */
final class Vcard
{
    public const MAX_BYTES = 5 * 1024 * 1024;
    private const MAX_CARDS = 20000;

    /** @return array<int, array{name: string, emails: string[]}> */
    public static function parse(string $data): array
    {
        if (str_starts_with($data, "\xEF\xBB\xBF")) {
            $data = substr($data, 3);
        }
        $data = str_replace(["\r\n", "\r"], "\n", $data);
        // Gefaltete Zeilen (RFC 6350 3.2) und Quoted-Printable-Fortsetzungen (vCard 2.1) zusammenfügen
        $data = preg_replace("/\n[ \t]/", '', $data) ?? $data;
        $data = preg_replace("/=\n/", '', $data) ?? $data;
        $cards = [];
        $cur = null;
        foreach (explode("\n", $data) as $line) {
            if ($line === '') {
                continue;
            }
            $upper = strtoupper(trim($line));
            if ($upper === 'BEGIN:VCARD') {
                $cur = ['fn' => '', 'n' => '', 'org' => '', 'emails' => []];
                continue;
            }
            if ($upper === 'END:VCARD') {
                if ($cur !== null) {
                    $name = $cur['fn'] !== '' ? $cur['fn'] : ($cur['n'] !== '' ? $cur['n'] : $cur['org']);
                    if ($cur['emails']) {
                        $cards[] = ['name' => mb_substr($name, 0, 255), 'emails' => array_values(array_unique($cur['emails']))];
                    }
                    if (count($cards) >= self::MAX_CARDS) {
                        break;
                    }
                }
                $cur = null;
                continue;
            }
            if ($cur === null) {
                continue;
            }
            $colon = self::valueColon($line);
            if ($colon === null) {
                continue;
            }
            $head = substr($line, 0, $colon);
            $value = substr($line, $colon + 1);
            $parts = explode(';', $head);
            $prop = strtoupper((string) preg_replace('/^[^.]*\./', '', $parts[0])); // „item1.EMAIL“ (Apple)
            $params = strtoupper(implode(';', array_slice($parts, 1)));
            if (str_contains($params, 'QUOTED-PRINTABLE')) {
                $value = quoted_printable_decode($value);
            }
            if (preg_match('/CHARSET=([A-Z0-9_\-]+)/', $params, $m) && $m[1] !== 'UTF-8') {
                $conv = @mb_convert_encoding($value, 'UTF-8', $m[1]);
                if (is_string($conv)) {
                    $value = $conv;
                }
            }
            if (!mb_check_encoding($value, 'UTF-8')) {
                $value = mb_convert_encoding($value, 'UTF-8', 'ISO-8859-1');
            }
            switch ($prop) {
                case 'FN':
                    $cur['fn'] = trim(self::unescape($value));
                    break;
                case 'N':
                    $n = array_map([self::class, 'unescape'], self::splitUnescaped($value));
                    // Familienname;Vorname;Weitere;Präfix;Suffix
                    $cur['n'] = trim(implode(' ', array_filter([$n[3] ?? '', $n[1] ?? '', $n[2] ?? '', $n[0] ?? '', $n[4] ?? ''], static fn ($x) => trim($x) !== '')));
                    break;
                case 'ORG':
                    $cur['org'] = trim(self::unescape(self::splitUnescaped($value)[0] ?? ''));
                    break;
                case 'EMAIL':
                    $email = strtolower(trim(preg_replace('/^mailto:/i', '', self::unescape($value)) ?? ''));
                    if (AddressParser::isValidEmail($email)) {
                        $cur['emails'][] = $email;
                    }
                    break;
            }
        }
        return $cards;
    }

    /** @return array{created: int, updated: int, unchanged: int} */
    public static function import(string $data): array
    {
        if (strlen($data) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('Die Datei ist zu groß (höchstens 5 MB).');
        }
        if (stripos($data, 'BEGIN:VCARD') === false) {
            throw new \InvalidArgumentException('Das ist keine vCard-Datei (.vcf).');
        }
        $cards = self::parse($data);
        $db = Database::get();
        $out = ['created' => 0, 'updated' => 0, 'unchanged' => 0];
        $db->transaction(static function () use ($db, $cards, &$out) {
            $now = $db->now();
            foreach ($cards as $c) {
                foreach ($c['emails'] as $email) {
                    $row = $db->one('SELECT id, name, name_locked, hidden FROM #__contacts WHERE email = :e', ['e' => $email]);
                    if ($row === null) {
                        $db->insert('contacts', [
                            'email' => $email, 'name' => $c['name'], 'name_locked' => $c['name'] !== '' ? 1 : 0, 'sent_count' => 0,
                            'received_count' => 0, 'last_seen' => null, 'created_at' => $now, 'updated_at' => $now,
                        ]);
                        $out['created']++;
                    } elseif ($c['name'] !== '' && ($row['name'] !== $c['name'] || (int) $row['hidden'] === 1)) {
                        $db->update('contacts', ['name' => $c['name'], 'name_locked' => 1, 'hidden' => 0, 'updated_at' => $now], 'id = :id', ['id' => (int) $row['id']]);
                        $out['updated']++;
                    } elseif ((int) $row['hidden'] === 1) {
                        $db->update('contacts', ['hidden' => 0, 'updated_at' => $now], 'id = :id', ['id' => (int) $row['id']]);
                        $out['updated']++;
                    } else {
                        $out['unchanged']++;
                    }
                }
            }
        });
        return $out;
    }

    /** Alle sichtbaren Kontakte als vCard 3.0. */
    public static function export(): string
    {
        $rows = Database::get()->all('SELECT email, name FROM #__contacts WHERE hidden = 0');
        // Namen sind verschlüsselt gespeichert – sortiert wird nach dem Lesen
        usort($rows, static fn ($a, $b) => [mb_strtolower((string) $a['name']), $a['email']] <=> [mb_strtolower((string) $b['name']), $b['email']]);
        $out = '';
        foreach ($rows as $r) {
            $name = trim((string) $r['name']);
            $display = $name !== '' ? $name : (string) $r['email'];
            $parts = preg_split('/\s+/', $name) ?: [];
            $last = count($parts) > 1 ? (string) array_pop($parts) : $name;
            $first = implode(' ', $parts);
            $out .= "BEGIN:VCARD\r\nVERSION:3.0\r\n"
                . self::fold('FN:' . self::escape($display))
                . self::fold('N:' . self::escape($last) . ';' . self::escape($first) . ';;;')
                . self::fold('EMAIL;TYPE=INTERNET:' . self::escape((string) $r['email']))
                . "END:VCARD\r\n";
        }
        return $out;
    }

    private static function valueColon(string $line): ?int
    {
        // Doppelpunkt außerhalb von Anführungszeichen in Parametern (z. B. TYPE="a:b")
        $q = false;
        $len = strlen($line);
        for ($i = 0; $i < $len; $i++) {
            if ($line[$i] === '"') {
                $q = !$q;
            } elseif ($line[$i] === ':' && !$q) {
                return $i;
            }
        }
        return null;
    }

    /** @return string[] */
    private static function splitUnescaped(string $v): array
    {
        return preg_split('/(?<!\\\\);/', $v) ?: [$v];
    }

    private static function unescape(string $v): string
    {
        return strtr($v, ['\\n' => "\n", '\\N' => "\n", '\\,' => ',', '\\;' => ';', '\\:' => ':', '\\\\' => '\\']);
    }

    private static function escape(string $v): string
    {
        return strtr($v, ['\\' => '\\\\', "\n" => '\\n', ',' => '\\,', ';' => '\\;']);
    }

    private static function fold(string $line): string
    {
        $out = '';
        while (strlen($line) > 75) {
            $cut = 75;
            while ($cut > 1 && (ord($line[$cut]) & 0xC0) === 0x80) {
                $cut--; // keine UTF-8-Zeichen zerschneiden
            }
            $out .= substr($line, 0, $cut) . "\r\n ";
            $line = substr($line, $cut);
        }
        return $out . $line . "\r\n";
    }
}
