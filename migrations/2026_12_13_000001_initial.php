<?php
/** Grundschema von MultiMailClient. */
declare(strict_types=1);

use App\Core\Database;

return static function (Database $db): void {
    $opts = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    $db->exec("CREATE TABLE IF NOT EXISTS #__users (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(100) NOT NULL UNIQUE,
        password_hash VARCHAR(255) NOT NULL,
        password_changed_at VARCHAR(64) NOT NULL DEFAULT '',
        is_admin TINYINT(1) NOT NULL DEFAULT 1,
        totp_secret TEXT NULL,
        totp_enabled TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL,
        last_login_at DATETIME NULL
    ) {$opts}");

    $db->exec("CREATE TABLE IF NOT EXISTS #__settings (
        `key` VARCHAR(100) NOT NULL PRIMARY KEY,
        `value` MEDIUMTEXT NULL
    ) {$opts}");

    $db->exec("CREATE TABLE IF NOT EXISTS #__accounts (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL,
        email VARCHAR(255) NOT NULL,
        display_name VARCHAR(255) NOT NULL DEFAULT '',
        color VARCHAR(20) NOT NULL DEFAULT '#3b82f6',
        imap_host VARCHAR(255) NOT NULL,
        imap_port SMALLINT UNSIGNED NOT NULL DEFAULT 993,
        imap_security VARCHAR(10) NOT NULL DEFAULT 'ssl',
        imap_user VARCHAR(255) NOT NULL,
        imap_pass TEXT NOT NULL,
        smtp_host VARCHAR(255) NOT NULL,
        smtp_port SMALLINT UNSIGNED NOT NULL DEFAULT 465,
        smtp_security VARCHAR(10) NOT NULL DEFAULT 'ssl',
        smtp_user VARCHAR(255) NOT NULL DEFAULT '',
        smtp_pass TEXT NULL,
        verify_cert TINYINT(1) NOT NULL DEFAULT 1,
        save_sent TINYINT(1) NOT NULL DEFAULT 1,
        signature_html MEDIUMTEXT NULL,
        sort_order INT NOT NULL DEFAULT 0,
        enabled TINYINT(1) NOT NULL DEFAULT 1,
        last_sync_at DATETIME NULL,
        last_folder_list_at DATETIME NULL,
        last_error TEXT NULL,
        created_at DATETIME NOT NULL
    ) {$opts}");

    $db->exec("CREATE TABLE IF NOT EXISTS #__folders (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        account_id INT UNSIGNED NOT NULL,
        path VARCHAR(500) NOT NULL,
        name VARCHAR(500) NOT NULL,
        delimiter VARCHAR(5) NULL,
        role VARCHAR(20) NULL,
        selectable TINYINT(1) NOT NULL DEFAULT 1,
        sync_enabled TINYINT(1) NOT NULL DEFAULT 1,
        uidvalidity BIGINT UNSIGNED NULL,
        uidnext BIGINT UNSIGNED NULL,
        last_uid BIGINT UNSIGNED NOT NULL DEFAULT 0,
        oldest_uid BIGINT UNSIGNED NULL,
        backfill_done TINYINT(1) NOT NULL DEFAULT 0,
        total INT UNSIGNED NOT NULL DEFAULT 0,
        unread INT UNSIGNED NOT NULL DEFAULT 0,
        last_sync_at DATETIME NULL,
        last_flag_sync_at DATETIME NULL,
        KEY idx_folders_account (account_id),
        UNIQUE KEY uq_folder_path (account_id, path(190))
    ) {$opts}");

    $db->exec("CREATE TABLE IF NOT EXISTS #__messages (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        account_id INT UNSIGNED NOT NULL,
        folder_id INT UNSIGNED NOT NULL,
        uid BIGINT UNSIGNED NOT NULL,
        message_id VARCHAR(500) NULL,
        in_reply_to VARCHAR(500) NULL,
        references_header TEXT NULL,
        subject VARCHAR(1000) NOT NULL DEFAULT '',
        from_name VARCHAR(255) NOT NULL DEFAULT '',
        from_email VARCHAR(255) NOT NULL DEFAULT '',
        to_list TEXT NULL,
        cc_list TEXT NULL,
        reply_to TEXT NULL,
        sent_at DATETIME NULL,
        received_at DATETIME NULL,
        size INT UNSIGNED NOT NULL DEFAULT 0,
        seen TINYINT(1) NOT NULL DEFAULT 0,
        flagged TINYINT(1) NOT NULL DEFAULT 0,
        answered TINYINT(1) NOT NULL DEFAULT 0,
        is_draft TINYINT(1) NOT NULL DEFAULT 0,
        has_attachments TINYINT(1) NOT NULL DEFAULT 0,
        snippet VARCHAR(400) NOT NULL DEFAULT '',
        list_unsubscribe TEXT NULL,
        list_unsubscribe_post VARCHAR(255) NULL,
        list_id VARCHAR(255) NULL,
        is_newsletter TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL,
        UNIQUE KEY uq_message_uid (folder_id, uid),
        KEY idx_messages_account (account_id),
        KEY idx_messages_folder_date (folder_id, received_at),
        KEY idx_messages_date (received_at),
        KEY idx_messages_from (from_email(100)),
        KEY idx_messages_msgid (message_id(100))
    ) {$opts}");

    $db->exec("CREATE TABLE IF NOT EXISTS #__drafts (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        account_id INT UNSIGNED NULL,
        to_list TEXT NULL,
        cc_list TEXT NULL,
        bcc_list TEXT NULL,
        subject VARCHAR(1000) NOT NULL DEFAULT '',
        body_html MEDIUMTEXT NULL,
        ref_message_id BIGINT UNSIGNED NULL,
        ref_mode VARCHAR(20) NULL,
        include_quote TINYINT(1) NOT NULL DEFAULT 1,
        status VARCHAR(30) NOT NULL DEFAULT 'draft',
        source VARCHAR(20) NOT NULL DEFAULT 'user',
        ai_note TEXT NULL,
        token_id INT UNSIGNED NULL,
        error TEXT NULL,
        created_at DATETIME NOT NULL,
        updated_at DATETIME NOT NULL,
        sent_at DATETIME NULL,
        KEY idx_drafts_status (status)
    ) {$opts}");

    $db->exec("CREATE TABLE IF NOT EXISTS #__draft_attachments (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        draft_id INT UNSIGNED NOT NULL,
        filename VARCHAR(255) NOT NULL,
        mime VARCHAR(255) NOT NULL,
        size INT UNSIGNED NOT NULL,
        storage_name VARCHAR(100) NOT NULL,
        created_at DATETIME NOT NULL,
        KEY idx_draft_att (draft_id)
    ) {$opts}");

    $db->exec("CREATE TABLE IF NOT EXISTS #__api_tokens (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL,
        token_hash CHAR(64) NOT NULL UNIQUE,
        token_prefix VARCHAR(16) NOT NULL,
        scopes VARCHAR(255) NOT NULL,
        created_at DATETIME NOT NULL,
        last_used_at DATETIME NULL,
        revoked TINYINT(1) NOT NULL DEFAULT 0
    ) {$opts}");

    $db->exec("CREATE TABLE IF NOT EXISTS #__audit_log (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        created_at DATETIME NOT NULL,
        actor VARCHAR(100) NOT NULL,
        action VARCHAR(100) NOT NULL,
        details MEDIUMTEXT NULL,
        ip VARCHAR(45) NULL,
        KEY idx_audit_created (created_at)
    ) {$opts}");

    $db->exec("CREATE TABLE IF NOT EXISTS #__login_attempts (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        ip VARCHAR(45) NOT NULL,
        success TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL,
        KEY idx_login_ip (ip, created_at)
    ) {$opts}");

    $db->exec("CREATE TABLE IF NOT EXISTS #__sender_prefs (
        email VARCHAR(255) NOT NULL PRIMARY KEY,
        allow_images TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL
    ) {$opts}");

    $db->exec("CREATE TABLE IF NOT EXISTS #__unsubscribes (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        message_id BIGINT UNSIGNED NULL,
        sender VARCHAR(255) NOT NULL,
        list_id VARCHAR(255) NULL,
        method VARCHAR(20) NOT NULL,
        status VARCHAR(20) NOT NULL,
        detail TEXT NULL,
        actor VARCHAR(100) NOT NULL,
        created_at DATETIME NOT NULL
    ) {$opts}");
};
