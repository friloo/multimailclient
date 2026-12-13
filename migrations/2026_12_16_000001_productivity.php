<?php
/**
 * Adressbuch, Textbausteine, mehrere Signaturen je Konto, Zurückstellen, geplanter Versand und Verlauf.
 * Idempotent: kann bei einem Abbruch gefahrlos erneut laufen.
 */
declare(strict_types=1);

use App\Core\Database;

return static function (Database $db): void {
    $opts = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $has = static fn (string $table, string $col): bool => (int) $db->value(
        'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
        ['t' => $db->prefix() . $table, 'c' => $col]
    ) > 0;
    $hasIndex = static fn (string $table, string $index): bool => (int) $db->value(
        'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND INDEX_NAME = :i',
        ['t' => $db->prefix() . $table, 'i' => $index]
    ) > 0;

    // ---- Adressbuch
    $db->exec("CREATE TABLE IF NOT EXISTS #__contacts (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(255) NOT NULL,
        name VARCHAR(255) NOT NULL DEFAULT '',
        name_locked TINYINT(1) NOT NULL DEFAULT 0,
        sent_count INT UNSIGNED NOT NULL DEFAULT 0,
        received_count INT UNSIGNED NOT NULL DEFAULT 0,
        last_seen DATETIME NULL,
        hidden TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        UNIQUE KEY uq_contacts_email (email),
        KEY idx_contacts_name (name(50))
    ) {$opts}");

    // ---- Textbausteine
    $db->exec("CREATE TABLE IF NOT EXISTS #__snippets (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL,
        shortcut VARCHAR(40) NOT NULL DEFAULT '',
        body_html MEDIUMTEXT NOT NULL,
        position INT NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL
    ) {$opts}");

    // ---- Mehrere Signaturen je Konto
    $db->exec("CREATE TABLE IF NOT EXISTS #__signatures (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        account_id INT UNSIGNED NOT NULL,
        name VARCHAR(100) NOT NULL,
        html MEDIUMTEXT NOT NULL,
        builder MEDIUMTEXT NULL,
        delimiter TINYINT(1) NOT NULL DEFAULT 1,
        position INT NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        KEY idx_signatures_account (account_id)
    ) {$opts}");
    if (!$has('accounts', 'sig_new_id')) {
        $db->exec('ALTER TABLE #__accounts ADD COLUMN sig_new_id INT UNSIGNED NULL, ADD COLUMN sig_reply_id INT UNSIGNED NULL');
        // Bisherige Signatur wird zur „Standard“-Signatur für neue Nachrichten und Antworten
        foreach ($db->all("SELECT id, signature_html FROM #__accounts WHERE signature_html IS NOT NULL AND signature_html <> ''") as $a) {
            $sid = $db->insert('signatures', [
                'account_id' => (int) $a['id'], 'name' => 'Standard', 'html' => (string) $a['signature_html'],
                'position' => 0, 'created_at' => $db->now(), 'updated_at' => $db->now(),
            ]);
            $db->update('accounts', ['sig_new_id' => $sid, 'sig_reply_id' => $sid], 'id = :id', ['id' => (int) $a['id']]);
        }
    }

    // ---- Zurückstellen und Verlauf
    if (!$has('messages', 'snoozed_until')) {
        $db->exec('ALTER TABLE #__messages ADD COLUMN snoozed_until DATETIME NULL, ADD COLUMN resurfaced_at DATETIME NULL');
    }
    if (!$hasIndex('messages', 'idx_messages_snoozed')) {
        $db->exec('ALTER TABLE #__messages ADD KEY idx_messages_snoozed (snoozed_until)');
    }
    // „Erinnern, falls keine Antwort kommt“ – Zurückstellen, das sich bei einer Antwort selbst erledigt
    if (!$has('messages', 'snooze_no_reply')) {
        $db->exec('ALTER TABLE #__messages ADD COLUMN snooze_no_reply TINYINT(1) NOT NULL DEFAULT 0');
    }
    if (!$has('messages', 'thread_key')) {
        $db->exec('ALTER TABLE #__messages ADD COLUMN thread_key VARCHAR(191) NULL');
    }
    if (!$hasIndex('messages', 'idx_messages_thread')) {
        $db->exec('ALTER TABLE #__messages ADD KEY idx_messages_thread (thread_key)');
    }

    // ---- Geplanter Versand
    if (!$has('drafts', 'followup_at')) {
        $db->exec('ALTER TABLE #__drafts ADD COLUMN followup_at DATETIME NULL, ADD COLUMN sent_message_id VARCHAR(255) NULL');
    }
    if (!$has('drafts', 'send_at')) {
        $db->exec('ALTER TABLE #__drafts ADD COLUMN send_at DATETIME NULL, ADD COLUMN scheduled_by VARCHAR(100) NULL');
    }
    if (!$has('drafts', 'signature_id')) {
        $db->exec('ALTER TABLE #__drafts ADD COLUMN signature_id INT UNSIGNED NULL');
    }
};
