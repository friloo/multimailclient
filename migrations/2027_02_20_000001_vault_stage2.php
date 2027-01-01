<?php
/**
 * 1.19: Verschlüsselung Stufe 2 – Betreff, Namen, Vorschau, Empfänger, Kontaktnamen und Termintitel werden
 * verschlüsselt gespeichert. Verschlüsselte Werte sind länger: die Spalten werden zu TEXT, Indizes auf
 * Klartext-Spalten entfallen. Der Suchindex bekommt eine Art (kind): 0 = Klartext (alt), 1 = nur Kopfzeilen
 * als Blind-Index, 2 = vollständig als Blind-Index.
 * Idempotent: kann bei einem Abbruch gefahrlos erneut laufen.
 */
declare(strict_types=1);

use App\Core\Database;

return static function (Database $db): void {
    $type = static fn (string $t, string $c): ?string => ($r = $db->one(
        'SELECT DATA_TYPE AS d FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
        ['t' => $db->prefix() . $t, 'c' => $c]
    )) ? strtolower((string) $r['d']) : null;
    $hasIndex = static fn (string $t, string $i): bool => (int) $db->value(
        'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND INDEX_NAME = :i',
        ['t' => $db->prefix() . $t, 'i' => $i]
    ) > 0;

    // Indizes auf künftig verschlüsselten Spalten entfernen (verschlüsselt taugen sie nicht zum Sortieren)
    foreach ([['contacts', 'idx_contacts_name'], ['address_cards', 'idx_cards_sort']] as [$t, $i]) {
        if ($hasIndex($t, $i)) {
            $db->exec("ALTER TABLE #__{$t} DROP INDEX {$i}");
        }
    }

    // „Wartet auf andere“ prüfte die Vorschau auf eine Frage – künftig ein eigenes Merkmal
    if ($type('messages', 'asks') === null) {
        $db->exec('ALTER TABLE #__messages ADD COLUMN asks TINYINT(1) NOT NULL DEFAULT 0');
        $db->exec("UPDATE #__messages SET asks = 1 WHERE snippet NOT LIKE '~mmc1:%' AND INSTR(snippet, '?') > 0
            AND (INSTR(snippet, ' schrieb') = 0 OR INSTR(snippet, '?') < INSTR(snippet, ' schrieb'))
            AND (INSTR(snippet, ' wrote') = 0 OR INSTR(snippet, '?') < INSTR(snippet, ' wrote'))");
    }

    // Verschlüsselt (Base64) wird ein Wert gut ein Drittel länger – die Spalten wachsen mit, Vorgabewerte bleiben.
    $widen = [
        'messages' => ['subject' => ['varchar', "VARCHAR(5500) NOT NULL DEFAULT ''"], 'from_name' => ['varchar', "VARCHAR(1500) NOT NULL DEFAULT ''"],
            'snippet' => ['varchar', "VARCHAR(2300) NOT NULL DEFAULT ''"], 'to_list' => ['mediumtext', 'MEDIUMTEXT NULL'],
            'cc_list' => ['mediumtext', 'MEDIUMTEXT NULL'], 'reply_to' => ['text', 'TEXT NULL']],
        'contacts' => ['name' => ['varchar', "VARCHAR(1500) NOT NULL DEFAULT ''"]],
        'drafts' => ['subject' => ['varchar', "VARCHAR(5500) NOT NULL DEFAULT ''"], 'to_list' => ['mediumtext', 'MEDIUMTEXT NULL'],
            'cc_list' => ['mediumtext', 'MEDIUMTEXT NULL'], 'bcc_list' => ['mediumtext', 'MEDIUMTEXT NULL']],
        'events' => ['summary' => ['varchar', "VARCHAR(3000) NOT NULL DEFAULT ''"], 'location' => ['varchar', "VARCHAR(3000) NOT NULL DEFAULT ''"]],
        'address_cards' => ['fn' => ['varchar', "VARCHAR(1500) NOT NULL DEFAULT ''"], 'sort_key' => ['varchar', "VARCHAR(1500) NOT NULL DEFAULT ''"],
            'org' => ['varchar', "VARCHAR(1500) NOT NULL DEFAULT ''"], 'emails' => ['mediumtext', 'MEDIUMTEXT NULL'], 'phones' => ['mediumtext', 'MEDIUMTEXT NULL']],
        'mailings' => ['subject' => ['varchar', "VARCHAR(5500) NOT NULL DEFAULT ''"]],
    ];
    $len = static fn (string $t, string $c): int => (int) $db->value(
        'SELECT COALESCE(CHARACTER_MAXIMUM_LENGTH, 0) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
        ['t' => $db->prefix() . $t, 'c' => $c]
    );
    foreach ($widen as $t => $cols) {
        $mods = [];
        foreach ($cols as $c => [$want, $def]) {
            $cur = $type($t, $c);
            if ($cur === null) {
                continue;
            }
            $wantLen = preg_match('/\((\d+)\)/', $def, $m) ? (int) $m[1] : 0;
            if ($cur !== $want || ($want === 'varchar' && $len($t, $c) < $wantLen)) {
                $mods[] = "MODIFY {$c} {$def}";
            }
        }
        if ($mods) {
            $db->exec("ALTER TABLE #__{$t} " . implode(', ', $mods));
        }
    }

    if ($type('message_text', 'kind') === null) {
        $db->exec('ALTER TABLE #__message_text ADD COLUMN kind TINYINT UNSIGNED NOT NULL DEFAULT 0, ADD KEY idx_message_text_kind (kind)');
    }

    // Die neuen Felder der vorhandenen Zeilen verschlüsselt der Hintergrundlauf (VaultMigration) nach und nach
    $db->query("DELETE FROM #__settings WHERE `key` = 'vault_fields_done'");
};
