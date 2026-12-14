<?php
declare(strict_types=1);

namespace App\Mail;

use App\Core\Database;

/** Textbausteine: wiederkehrende Formulierungen, im Schreibfenster per Menü oder „#kürzel“ + Tab einfügen. */
final class Snippets
{
    public const MAX = 200;

    public static function all(): array
    {
        return array_map([self::class, 'toPublic'], Database::get()->all('SELECT * FROM #__snippets ORDER BY kind DESC, position, name'));
    }

    public static function toPublic(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'name' => $r['name'],
            'shortcut' => $r['shortcut'],
            'body_html' => (string) $r['body_html'],
            'kind' => ($r['kind'] ?? 'snippet') === 'template' ? 'template' : 'snippet',
            'subject' => (string) ($r['subject'] ?? ''),
            'to' => (string) ($r['to_list'] ?? ''),
            'cc' => (string) ($r['cc_list'] ?? ''),
        ];
    }

    public static function save(array $in, ?int $id = null): array
    {
        $db = Database::get();
        $name = mb_substr(trim((string) ($in['name'] ?? '')), 0, 100);
        if ($name === '') {
            throw new \InvalidArgumentException('Bitte einen Namen angeben.');
        }
        $shortcut = strtolower(trim((string) ($in['shortcut'] ?? ''), " \t#"));
        if ($shortcut !== '' && !preg_match('/^[\p{L}\p{N}_-]{1,40}$/u', $shortcut)) {
            throw new \InvalidArgumentException('Das Kürzel darf nur Buchstaben, Ziffern, - und _ enthalten (ohne Leerzeichen).');
        }
        if ($shortcut !== '') {
            $dup = $db->value('SELECT id FROM #__snippets WHERE shortcut = :s' . ($id ? ' AND id <> :id' : ''), $id ? ['s' => $shortcut, 'id' => $id] : ['s' => $shortcut]);
            if ($dup) {
                throw new \InvalidArgumentException('Das Kürzel #' . $shortcut . ' ist schon vergeben.');
            }
        }
        $body = (new HtmlSanitizer())->sanitize((string) ($in['body_html'] ?? ''), ['allow_remote' => true])['html'];
        if (strlen($body) > 512 * 1024) {
            throw new \InvalidArgumentException('Der Textbaustein ist zu groß.');
        }
        $kind = ($in['kind'] ?? 'snippet') === 'template' ? 'template' : 'snippet';
        $clean = static fn (string $k): string => mb_substr(trim(preg_replace('/[\r\n]+/', ', ', (string) ($in[$k] ?? '')) ?? ''), 0, 2000);
        $row = [
            'name' => $name, 'shortcut' => $shortcut, 'body_html' => trim($body), 'updated_at' => $db->now(),
            'kind' => $kind,
            'subject' => $kind === 'template' ? mb_substr(trim((string) ($in['subject'] ?? '')), 0, 1000) : '',
            'to_list' => $kind === 'template' ? $clean('to') : '',
            'cc_list' => $kind === 'template' ? $clean('cc') : '',
        ];
        if ($id) {
            if (!$db->one('SELECT id FROM #__snippets WHERE id = :id', ['id' => $id])) {
                throw new \InvalidArgumentException('Textbaustein nicht gefunden.');
            }
            $db->update('snippets', $row, 'id = :id', ['id' => $id]);
        } else {
            if ((int) $db->value('SELECT COUNT(*) FROM #__snippets') >= self::MAX) {
                throw new \InvalidArgumentException('Höchstens ' . self::MAX . ' Textbausteine.');
            }
            $row['position'] = (int) $db->value('SELECT COALESCE(MAX(position), 0) + 1 FROM #__snippets');
            $row['created_at'] = $db->now();
            $id = $db->insert('snippets', $row);
        }
        return self::toPublic($db->one('SELECT * FROM #__snippets WHERE id = :id', ['id' => $id]));
    }

    public static function delete(int $id): void
    {
        Database::get()->delete('snippets', 'id = :id', ['id' => $id]);
    }
}
