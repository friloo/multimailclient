<?php
/**
 * 1.12.1: Zertifikate anderer nur noch geprüft übernehmen.
 * - #__smime_certs.source: own | manual | ca | confirmed | legacy (vor 1.12.1 ohne Prüfung übernommen)
 * - #__smime_cert_candidates: gesehene Zertifikate, die erst nach Bestätigung zum Verschlüsseln dienen
 * Idempotent: kann bei einem Abbruch gefahrlos erneut laufen.
 */
declare(strict_types=1);

use App\Core\Database;

return static function (Database $db): void {
    $cols = static fn (string $t) => array_column($db->all(
        'SELECT COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t',
        ['t' => $db->prefix() . $t]
    ), 'c');
    $have = $cols('smime_certs');
    if (!in_array('source', $have, true)) {
        $db->exec("ALTER TABLE #__smime_certs ADD COLUMN source VARCHAR(10) NOT NULL DEFAULT 'legacy'");
    }
    if (!in_array('issuer', $have, true)) {
        $db->exec("ALTER TABLE #__smime_certs ADD COLUMN issuer VARCHAR(500) NOT NULL DEFAULT ''");
    }
    if (!in_array('changed_at', $have, true)) {
        $db->exec('ALTER TABLE #__smime_certs ADD COLUMN changed_at DATETIME NULL');
    }
    // Eigene Zertifikate sind bekannt – alles andere aus 1.12.0 bleibt „legacy“ und wird zur Prüfung angezeigt
    $db->exec("UPDATE #__smime_certs c SET source = 'own' WHERE source = 'legacy' AND EXISTS (SELECT 1 FROM #__smime_identities i WHERE i.cert_pem = c.cert_pem)");
    $db->exec("CREATE TABLE IF NOT EXISTS #__smime_cert_candidates (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(320) NOT NULL,
        cert_pem TEXT NOT NULL,
        fingerprint CHAR(64) NOT NULL,
        subject VARCHAR(500) NOT NULL DEFAULT '',
        issuer VARCHAR(500) NOT NULL DEFAULT '',
        not_after DATETIME NULL,
        ca_trusted TINYINT(1) NOT NULL DEFAULT 0,
        seen_at DATETIME NOT NULL,
        UNIQUE KEY uq_smime_cand (email, fingerprint)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
