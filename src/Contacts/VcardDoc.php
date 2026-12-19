<?php
declare(strict_types=1);

namespace App\Contacts;

use App\Calendar\Ics;

/**
 * Eine vCard (3.0/4.0) als Liste von Zeilen – zum verlustfreien Bearbeiten: Die Oberfläche ändert nur die Felder,
 * die sie kennt (Name, Firma, E-Mail, Telefon, Adresse, Web, Geburtstag, Notiz, Foto). Alles andere, was ein
 * Telefon mitschickt (Social-Profile, Beziehungen, eigene Felder), bleibt unverändert stehen.
 */
final class VcardDoc
{
    /** Felder, die die Oberfläche selbst schreibt. */
    private const MANAGED = ['FN', 'N', 'NICKNAME', 'ORG', 'TITLE', 'EMAIL', 'TEL', 'ADR', 'URL', 'BDAY', 'NOTE'];

    /** @var list<array{group: string, name: string, params: string, value: string}> */
    public array $lines = [];

    public static function parse(string $data): self
    {
        if (str_starts_with($data, "\xEF\xBB\xBF")) {
            $data = substr($data, 3);
        }
        $data = str_replace(["\r\n", "\r"], "\n", $data);
        $data = preg_replace("/\n[ \t]/", '', $data) ?? $data;
        $doc = new self();
        $depth = 0;
        foreach (explode("\n", $data) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $l = self::parseLine($line);
            if ($l === null) {
                continue;
            }
            if ($l['name'] === 'BEGIN' && strtoupper($l['value']) === 'VCARD') {
                $depth++;
                if ($depth > 1) {
                    break; // nur die erste Karte
                }
                continue;
            }
            if ($l['name'] === 'END' && strtoupper($l['value']) === 'VCARD') {
                break;
            }
            if ($depth === 1) {
                $doc->lines[] = $l;
            }
        }
        if ($depth === 0) {
            throw new \InvalidArgumentException('Das ist keine vCard.');
        }
        return $doc;
    }

    /** @return array{group: string, name: string, params: string, value: string}|null */
    private static function parseLine(string $line): ?array
    {
        // Doppelpunkt außerhalb von Anführungszeichen trennt Kopf und Wert
        $inQuote = false;
        $colon = null;
        $len = strlen($line);
        for ($i = 0; $i < $len; $i++) {
            $c = $line[$i];
            if ($c === '"') {
                $inQuote = !$inQuote;
            } elseif ($c === ':' && !$inQuote) {
                $colon = $i;
                break;
            }
        }
        if ($colon === null) {
            return null;
        }
        $head = substr($line, 0, $colon);
        $semi = strpos($head, ';');
        $nameFull = $semi === false ? $head : substr($head, 0, $semi);
        $params = $semi === false ? '' : substr($head, $semi);
        $group = '';
        if (($dot = strpos($nameFull, '.')) !== false) {
            $group = substr($nameFull, 0, $dot);
            $nameFull = substr($nameFull, $dot + 1);
        }
        if (!preg_match('/^[A-Za-z0-9-]+$/', $nameFull)) {
            return null;
        }
        return ['group' => $group, 'name' => strtoupper($nameFull), 'params' => $params, 'value' => substr($line, $colon + 1)];
    }

    public function get(string $name): ?array
    {
        foreach ($this->lines as $l) {
            if ($l['name'] === $name) {
                return $l;
            }
        }
        return null;
    }

    public function value(string $name): string
    {
        $l = $this->get($name);
        return $l === null ? '' : self::unescape($l['value']);
    }

    public function version(): string
    {
        return trim($this->get('VERSION')['value'] ?? '3.0');
    }

    public function uid(): string
    {
        return trim((string) preg_replace('/^urn:uuid:/i', '', $this->value('UID')));
    }

    /** Typen einer Zeile, klein geschrieben (TYPE=a,b · type=a;type=b · vCard 2.1: ;HOME). @return list<string> */
    public static function types(string $params): array
    {
        $out = [];
        foreach (preg_split('/;/', ltrim($params, ';')) ?: [] as $p) {
            if ($p === '') {
                continue;
            }
            if (stripos($p, 'TYPE=') === 0) {
                foreach (explode(',', trim(substr($p, 5), '"')) as $t) {
                    $out[] = strtolower(trim($t));
                }
            } elseif (!str_contains($p, '=')) {
                $out[] = strtolower(trim($p));
            }
        }
        return $out;
    }

    private function groupLabel(string $group): string
    {
        if ($group === '') {
            return '';
        }
        foreach ($this->lines as $l) {
            if ($l['group'] === $group && $l['name'] === 'X-ABLABEL') {
                $v = self::unescape($l['value']);
                // Apple: _$!<Mobile>!$_
                if (preg_match('/^_\$!<(.+)>!\$_$/', $v, $m)) {
                    return strtolower($m[1]);
                }
                return $v;
            }
        }
        return '';
    }

    /** Strukturierte Felder für die Oberfläche. */
    public function fields(): array
    {
        $n = $this->get('N');
        $nParts = $n ? array_map([self::class, 'unescape'], self::split($n['value'])) : [];
        $org = $this->get('ORG');
        $orgParts = $org ? array_map([self::class, 'unescape'], self::split($org['value'])) : [];
        $out = [
            'fn' => trim($this->value('FN')),
            'family' => trim($nParts[0] ?? ''),
            'given' => trim($nParts[1] ?? ''),
            'middle' => trim($nParts[2] ?? ''),
            'prefix' => trim($nParts[3] ?? ''),
            'suffix' => trim($nParts[4] ?? ''),
            'nickname' => trim($this->value('NICKNAME')),
            'org' => trim($orgParts[0] ?? ''),
            'department' => trim($orgParts[1] ?? ''),
            'title' => trim($this->value('TITLE')),
            'emails' => [],
            'phones' => [],
            'addresses' => [],
            'urls' => [],
            'birthday' => self::normalizeBday($this->get('BDAY')),
            'note' => $this->value('NOTE'),
            'has_photo' => $this->get('PHOTO') !== null,
        ];
        foreach ($this->lines as $l) {
            $types = self::types($l['params']);
            $label = $this->groupLabel($l['group']);
            switch ($l['name']) {
                case 'EMAIL':
                    $v = trim((string) preg_replace('/^mailto:/i', '', self::unescape($l['value'])));
                    if ($v !== '') {
                        $out['emails'][] = ['label' => $label !== '' ? self::labelKey($label) : self::emailLabel($types), 'value' => $v];
                    }
                    break;
                case 'TEL':
                    $v = trim((string) preg_replace('/^tel:/i', '', self::unescape($l['value'])));
                    if ($v !== '') {
                        $out['phones'][] = ['label' => $label !== '' ? self::labelKey($label) : self::phoneLabel($types), 'value' => $v];
                    }
                    break;
                case 'ADR':
                    $p = array_map([self::class, 'unescape'], self::split($l['value']));
                    $a = [
                        'label' => $label !== '' ? self::labelKey($label) : self::emailLabel($types),
                        'street' => trim(($p[2] ?? '') . (($p[1] ?? '') !== '' ? "\n" . $p[1] : '')),
                        'city' => trim($p[3] ?? ''),
                        'region' => trim($p[4] ?? ''),
                        'postal' => trim($p[5] ?? ''),
                        'country' => trim($p[6] ?? ''),
                    ];
                    if (trim(implode('', array_slice($a, 1))) !== '') {
                        $out['addresses'][] = $a;
                    }
                    break;
                case 'URL':
                    $v = trim(self::unescape($l['value']));
                    if ($v !== '') {
                        $out['urls'][] = ['label' => $label !== '' ? self::labelKey($label) : self::emailLabel($types), 'value' => $v];
                    }
                    break;
            }
        }
        if ($out['fn'] === '') {
            $out['fn'] = self::displayName($out);
        }
        return $out;
    }

    /** Angezeigter Name aus den Feldern (FN fehlt oder soll neu gebildet werden). */
    public static function displayName(array $f): string
    {
        $name = trim(implode(' ', array_filter([$f['prefix'] ?? '', $f['given'] ?? '', $f['middle'] ?? '', $f['family'] ?? '', $f['suffix'] ?? ''], static fn ($x) => trim((string) $x) !== '')));
        if ($name !== '') {
            return $name;
        }
        if (trim((string) ($f['org'] ?? '')) !== '') {
            return trim((string) $f['org']);
        }
        return (string) ($f['emails'][0]['value'] ?? ($f['phones'][0]['value'] ?? ''));
    }

    private static function labelKey(string $label): string
    {
        $k = strtolower(trim($label));
        $map = ['mobile' => 'mobile', 'iphone' => 'iphone', 'home' => 'home', 'work' => 'work', 'other' => 'other', 'main' => 'main',
            'homefax' => 'fax', 'workfax' => 'fax', 'otherfax' => 'fax', 'pager' => 'pager', 'homepage' => 'homepage', 'school' => 'other'];
        return $map[$k] ?? trim($label);
    }

    private static function emailLabel(array $types): string
    {
        foreach (['home', 'work'] as $t) {
            if (in_array($t, $types, true)) {
                return $t;
            }
        }
        return 'other';
    }

    private static function phoneLabel(array $types): string
    {
        if (in_array('fax', $types, true)) {
            return 'fax';
        }
        foreach (['iphone' => 'iphone', 'cell' => 'mobile', 'main' => 'main', 'pager' => 'pager', 'home' => 'home', 'work' => 'work'] as $t => $k) {
            if (in_array($t, $types, true)) {
                return $k;
            }
        }
        return 'other';
    }

    /** BDAY → „JJJJ-MM-TT“ oder „--MM-TT“ (ohne Jahr). */
    private static function normalizeBday(?array $l): string
    {
        if ($l === null) {
            return '';
        }
        $v = trim($l['value']);
        $omit = stripos($l['params'], 'X-APPLE-OMIT-YEAR') !== false;
        if (preg_match('/^--(\d{2})-?(\d{2})/', $v, $m)) {
            return '--' . $m[1] . '-' . $m[2];
        }
        if (preg_match('/^(\d{4})-?(\d{2})-?(\d{2})/', $v, $m)) {
            if ($omit || $m[1] === '1604') {
                return '--' . $m[2] . '-' . $m[3];
            }
            return $m[1] . '-' . $m[2] . '-' . $m[3];
        }
        return '';
    }

    /**
     * Felder aus der Oberfläche übernehmen: bekannte Zeilen werden neu geschrieben, alle anderen bleiben.
     * $photo: null = unverändert, [] = entfernen, sonst [mime, bytes].
     */
    public function applyFields(array $f, ?array $photo = null): void
    {
        $managedGroups = [];
        foreach ($this->lines as $l) {
            if ($l['group'] !== '' && in_array($l['name'], self::MANAGED, true)) {
                $managedGroups[$l['group']] = true;
            }
        }
        $kept = [];
        $maxItem = 0;
        foreach ($this->lines as $l) {
            if (in_array($l['name'], self::MANAGED, true) || ($l['group'] !== '' && isset($managedGroups[$l['group']]))
                || $l['name'] === 'REV' || ($photo !== null && $l['name'] === 'PHOTO')) {
                continue;
            }
            if (preg_match('/^item(\d+)$/i', $l['group'], $m)) {
                $maxItem = max($maxItem, (int) $m[1]);
            }
            $kept[] = $l;
        }
        $new = [];
        $add = static function (string $name, string $params, string $value, string $group = '') use (&$new): void {
            $new[] = ['group' => $group, 'name' => $name, 'params' => $params, 'value' => $value];
        };
        $item = $maxItem;
        $custom = static function (string $name, string $params, string $value, string $label) use (&$add, &$item): void {
            $item++;
            $add($name, $params, $value, 'item' . $item);
            $add('X-ABLABEL', '', self::escape($label), 'item' . $item);
        };
        $text = static fn ($k) => trim((string) ($f[$k] ?? ''));
        $fn = $text('fn') !== '' ? $text('fn') : self::displayName($f + ['emails' => [], 'phones' => []]);
        $add('FN', '', self::escape($fn));
        $add('N', '', implode(';', array_map([self::class, 'escape'], [$text('family'), $text('given'), $text('middle'), $text('prefix'), $text('suffix')])));
        if ($text('nickname') !== '') {
            $add('NICKNAME', '', self::escape($text('nickname')));
        }
        if ($text('org') !== '' || $text('department') !== '') {
            $add('ORG', '', self::escape($text('org')) . ($text('department') !== '' ? ';' . self::escape($text('department')) : ''));
        }
        if ($text('title') !== '') {
            $add('TITLE', '', self::escape($text('title')));
        }
        $std = ['home' => ';TYPE=HOME', 'work' => ';TYPE=WORK', 'other' => ''];
        foreach (array_slice((array) ($f['emails'] ?? []), 0, 50) as $i => $e) {
            $v = trim((string) ($e['value'] ?? ''));
            if ($v === '') {
                continue;
            }
            $label = (string) ($e['label'] ?? 'other');
            $pref = $i === 0 ? ';TYPE=pref' : '';
            if (isset($std[$label])) {
                $add('EMAIL', ';TYPE=INTERNET' . $std[$label] . $pref, self::escape($v));
            } else {
                $custom('EMAIL', ';TYPE=INTERNET' . $pref, self::escape($v), $label);
            }
        }
        $phoneStd = ['mobile' => ';TYPE=CELL;TYPE=VOICE', 'iphone' => ';TYPE=IPHONE;TYPE=CELL;TYPE=VOICE', 'home' => ';TYPE=HOME;TYPE=VOICE',
            'work' => ';TYPE=WORK;TYPE=VOICE', 'main' => ';TYPE=MAIN', 'fax' => ';TYPE=FAX', 'pager' => ';TYPE=PAGER', 'other' => ';TYPE=OTHER;TYPE=VOICE'];
        foreach (array_slice((array) ($f['phones'] ?? []), 0, 50) as $i => $p) {
            $v = trim((string) ($p['value'] ?? ''));
            if ($v === '') {
                continue;
            }
            $label = (string) ($p['label'] ?? 'other');
            $pref = $i === 0 ? ';TYPE=pref' : '';
            if (isset($phoneStd[$label])) {
                $add('TEL', $phoneStd[$label] . $pref, self::escape($v));
            } else {
                $custom('TEL', ';TYPE=VOICE' . $pref, self::escape($v), $label);
            }
        }
        foreach (array_slice((array) ($f['addresses'] ?? []), 0, 20) as $a) {
            $street = trim((string) ($a['street'] ?? ''));
            $parts = ['', '', $street, trim((string) ($a['city'] ?? '')), trim((string) ($a['region'] ?? '')), trim((string) ($a['postal'] ?? '')), trim((string) ($a['country'] ?? ''))];
            if (trim(implode('', $parts)) === '') {
                continue;
            }
            $value = implode(';', array_map([self::class, 'escape'], $parts));
            $label = (string) ($a['label'] ?? 'home');
            if (isset($std[$label])) {
                $add('ADR', $std[$label], $value);
            } else {
                $custom('ADR', '', $value, $label);
            }
        }
        foreach (array_slice((array) ($f['urls'] ?? []), 0, 20) as $u) {
            $v = trim((string) ($u['value'] ?? ''));
            if ($v === '') {
                continue;
            }
            $label = (string) ($u['label'] ?? 'other');
            if (isset($std[$label])) {
                $add('URL', $std[$label], self::escape($v));
            } else {
                $custom('URL', '', self::escape($v), $label);
            }
        }
        $bday = trim((string) ($f['birthday'] ?? ''));
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $bday)) {
            $add('BDAY', ';VALUE=date', $bday);
        } elseif (preg_match('/^--(\d{2})-(\d{2})$/', $bday, $m)) {
            // ohne Jahr: so schreibt es Apple in vCard 3.0
            $add('BDAY', ';X-APPLE-OMIT-YEAR=1604;VALUE=date', '1604-' . $m[1] . '-' . $m[2]);
        }
        if (trim((string) ($f['note'] ?? '')) !== '') {
            $add('NOTE', '', self::escape(trim((string) $f['note'])));
        }
        if (is_array($photo) && $photo !== []) {
            [$mime, $bytes] = $photo;
            $type = strtoupper(preg_replace('#^image/#', '', $mime) ?: 'JPEG');
            $add('PHOTO', ';ENCODING=b;TYPE=' . ($type === 'JPG' ? 'JPEG' : $type), base64_encode($bytes));
        }
        $add('REV', '', gmdate('Ymd\THis\Z'));
        // VERSION, UID, PRODID … zuerst, dann die Felder, dann der Rest (z. B. Social-Profile)
        $head = [];
        $rest = [];
        foreach ($kept as $l) {
            if (in_array($l['name'], ['VERSION', 'PRODID', 'UID', 'KIND'], true)) {
                $head[] = $l;
            } else {
                $rest[] = $l;
            }
        }
        $this->lines = array_merge($head, $new, $rest);
    }

    /** Foto als [mime, bytes] oder null. */
    public function photo(): ?array
    {
        $l = $this->get('PHOTO');
        if ($l === null) {
            return null;
        }
        $v = trim($l['value']);
        if (preg_match('#^data:(image/[a-z0-9.+-]+);base64,(.*)$#is', $v, $m)) {
            $bytes = base64_decode($m[2], true);
            return $bytes === false ? null : [strtolower($m[1]), $bytes];
        }
        if (stripos($l['params'], 'ENCODING=B') !== false || stripos($l['params'], 'ENCODING=BASE64') !== false) {
            $bytes = base64_decode(preg_replace('/\s+/', '', $v) ?? '', true);
            if ($bytes === false) {
                return null;
            }
            $types = self::types($l['params']);
            $t = 'jpeg';
            foreach ($types as $x) {
                if (in_array($x, ['jpeg', 'jpg', 'png', 'gif', 'webp'], true)) {
                    $t = $x === 'jpg' ? 'jpeg' : $x;
                }
            }
            return ['image/' . $t, $bytes];
        }
        return null;
    }

    public function ensureUid(): string
    {
        $uid = $this->uid();
        if ($uid === '') {
            $uid = self::newUid();
            $this->lines[] = ['group' => '', 'name' => 'UID', 'params' => '', 'value' => $uid];
        }
        return $uid;
    }

    public static function newUid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return strtoupper(vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4)));
    }

    public static function create(): self
    {
        $d = new self();
        $d->lines = [
            ['group' => '', 'name' => 'VERSION', 'params' => '', 'value' => '3.0'],
            ['group' => '', 'name' => 'PRODID', 'params' => '', 'value' => '-//MultiMailClient//DE'],
            ['group' => '', 'name' => 'UID', 'params' => '', 'value' => self::newUid()],
        ];
        return $d;
    }

    public function serialize(): string
    {
        $out = ['BEGIN:VCARD'];
        $hasVersion = false;
        foreach ($this->lines as $l) {
            if ($l['name'] === 'VERSION') {
                $hasVersion = true;
            }
        }
        if (!$hasVersion) {
            $out[] = 'VERSION:3.0';
        }
        foreach ($this->lines as $l) {
            $name = $l['name'] === 'X-ABLABEL' ? 'X-ABLabel' : $l['name'];
            $out[] = ($l['group'] !== '' ? $l['group'] . '.' : '') . $name . $l['params'] . ':' . $l['value'];
        }
        $out[] = 'END:VCARD';
        return implode("\r\n", array_map([Ics::class, 'fold'], $out)) . "\r\n";
    }

    /** Komponenten an unmaskierten Semikolons trennen (Maskierung bleibt erhalten). @return list<string> */
    public static function split(string $v): array
    {
        $parts = [];
        $cur = '';
        $len = strlen($v);
        for ($i = 0; $i < $len; $i++) {
            $c = $v[$i];
            if ($c === '\\' && $i + 1 < $len) {
                $cur .= $c . $v[++$i];
            } elseif ($c === ';') {
                $parts[] = $cur;
                $cur = '';
            } else {
                $cur .= $c;
            }
        }
        $parts[] = $cur;
        return $parts;
    }

    public static function unescape(string $v): string
    {
        return preg_replace_callback('/\\\\([\\\\;,nN:])/', static fn ($m) => in_array($m[1], ['n', 'N'], true) ? "\n" : $m[1], $v) ?? $v;
    }

    public static function escape(string $v): string
    {
        return str_replace(['\\', ';', ',', "\r\n", "\n", "\r"], ['\\\\', '\\;', '\\,', '\\n', '\\n', '\\n'], $v);
    }
}
