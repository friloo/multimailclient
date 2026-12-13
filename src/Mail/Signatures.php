<?php
declare(strict_types=1);

namespace App\Mail;

use App\Core\Database;

/**
 * Mehrere Signaturen je Konto – eine davon für neue Nachrichten, eine (gleiche oder andere) für Antworten und
 * Weiterleitungen. „builder“ hält die Felder des Baukastens (JSON), damit eine Tabellen-Signatur später wieder
 * im Formular bearbeitet werden kann. „delimiter“ = Trennzeile „-- “ davor.
 */
final class Signatures
{
    public const MAX_PER_ACCOUNT = 20;

    public static function forAccount(int $accountId): array
    {
        return array_map([self::class, 'toPublic'], Database::get()->all(
            'SELECT * FROM #__signatures WHERE account_id = :a ORDER BY position, id',
            ['a' => $accountId]
        ));
    }

    public static function find(int $id): ?array
    {
        return Database::get()->one('SELECT * FROM #__signatures WHERE id = :id', ['id' => $id]);
    }

    public static function toPublic(array $r): array
    {
        $builder = $r['builder'] !== null && $r['builder'] !== '' ? json_decode((string) $r['builder'], true) : null;
        return [
            'id' => (int) $r['id'],
            'name' => $r['name'],
            'html' => (string) $r['html'],
            'builder' => is_array($builder) ? $builder : null,
            'delimiter' => (bool) $r['delimiter'],
        ];
    }

    /**
     * Signaturliste eines Kontos ersetzen.
     * $items: [{ key, id?, name, html, builder?, delimiter? }] – key verknüpft neue Einträge mit $newKey/$replyKey.
     */
    public static function save(int $accountId, array $items, mixed $newKey, mixed $replyKey): void
    {
        if (count($items) > self::MAX_PER_ACCOUNT) {
            throw new \InvalidArgumentException('Höchstens ' . self::MAX_PER_ACCOUNT . ' Signaturen je Konto.');
        }
        $db = Database::get();
        $existing = [];
        foreach ($db->all('SELECT id FROM #__signatures WHERE account_id = :a', ['a' => $accountId]) as $r) {
            $existing[(int) $r['id']] = true;
        }
        $keep = [];
        $keyToId = [];
        $now = $db->now();
        foreach (array_values($items) as $pos => $it) {
            if (!is_array($it)) {
                continue;
            }
            $name = mb_substr(trim((string) ($it['name'] ?? '')), 0, 100) ?: 'Signatur ' . ($pos + 1);
            $builder = isset($it['builder']) && is_array($it['builder']) ? json_encode(self::cleanBuilder($it['builder']), JSON_UNESCAPED_UNICODE) : null;
            $row = [
                'name' => $name,
                'html' => Drafts::cleanSignature((string) ($it['html'] ?? '')),
                'builder' => $builder,
                'delimiter' => !array_key_exists('delimiter', $it) || filter_var($it['delimiter'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
                'position' => $pos,
                'updated_at' => $now,
            ];
            $id = isset($it['id']) ? (int) $it['id'] : 0;
            if ($id > 0 && isset($existing[$id])) {
                $db->update('signatures', $row, 'id = :id', ['id' => $id]);
            } else {
                $id = $db->insert('signatures', $row + ['account_id' => $accountId, 'created_at' => $now]);
            }
            $keep[$id] = true;
            $keyToId[(string) ($it['key'] ?? $id)] = $id;
            $keyToId[(string) $id] = $id;
        }
        foreach (array_keys($existing) as $id) {
            if (!isset($keep[$id])) {
                $db->delete('signatures', 'id = :id', ['id' => $id]);
            }
        }
        $resolve = static fn ($k) => ($k === null || $k === '' || $k === false) ? null : ($keyToId[(string) $k] ?? null);
        $newId = $resolve($newKey);
        $replyId = $resolve($replyKey);
        // Altes Feld weiter pflegen – für KI-Entwürfe und ältere Stellen, die nur eine Signatur kennen
        $legacy = $newId !== null ? (string) $db->value('SELECT html FROM #__signatures WHERE id = :id', ['id' => $newId]) : '';
        $db->update('accounts', ['sig_new_id' => $newId, 'sig_reply_id' => $replyId, 'signature_html' => $legacy], 'id = :id', ['id' => $accountId]);
    }

    /** Signatur für einen neuen Entwurf: [id, html] je nach Art (neu / Antwort / Weiterleitung). */
    public static function pick(array $account, ?string $mode): array
    {
        $col = $mode !== null ? 'sig_reply_id' : 'sig_new_id';
        $id = isset($account[$col]) ? (int) $account[$col] : 0;
        if ($id > 0 && ($s = self::find($id)) !== null && (int) $s['account_id'] === (int) $account['id']) {
            return [$id, (string) $s['html']];
        }
        if (array_key_exists('sig_new_id', $account)) {
            return [null, '']; // mehrere Signaturen eingerichtet, für diese Art bewusst keine
        }
        return [null, (string) ($account['signature_html'] ?? '')];
    }

    /** Trennzeile „-- “ vor dieser Signatur? (Standard: ja) */
    public static function wantsDelimiter(?int $id): bool
    {
        if (!$id) {
            return true;
        }
        $v = Database::get()->value('SELECT delimiter FROM #__signatures WHERE id = :id', ['id' => $id]);
        return $v === null || $v === false || (int) $v === 1;
    }

    /** Nur bekannte Baukasten-Felder, nur Text. */
    private static function cleanBuilder(array $b): array
    {
        $out = [];
        foreach (['layout', 'greeting', 'name', 'role', 'company', 'phone', 'mobile', 'email', 'website', 'address', 'legal', 'disclaimer', 'color', 'accent', 'logo', 'logo_width', 'logo_link'] as $k) {
            if (isset($b[$k]) && is_scalar($b[$k])) {
                $out[$k] = mb_substr((string) $b[$k], 0, $k === 'logo' ? 500000 : 2000);
            }
        }
        return $out;
    }
}
