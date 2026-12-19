<?php
declare(strict_types=1);

namespace App\Support;

use App\Core\Crypto;
use App\Core\Database;
use App\Core\Settings;
use App\Http\SettingsController;
use App\Mail\Accounts;
use App\Mail\Contacts;
use App\Mail\Folders;
use App\Mail\Rules;
use App\Mail\Signatures;
use App\Mail\Snippets;

/**
 * Sicherung der Einrichtung als JSON – für den Umzug auf einen anderen Server.
 * Enthält bewusst KEINE Passwörter, API-Schlüssel oder Mails. Konten kommen beim Einlesen deaktiviert an;
 * nach Eingabe des Passworts lädt das Programm die Mails neu vom Mailserver.
 */
final class Backup
{
    public const FORMAT = 'multimailclient-backup';
    public const VERSION = 1;

    /** Diese Einstellungen wandern mit (keine Geheimnisse, keine Sicherheitsfreigaben). */
    private const SETTINGS = ['images_default', 'mark_read_on_open', 'sync_interval', 'theme', 'language', 'density', 'sender_icons',
        'undo_send_seconds', 'link_threshold_mb', 'link_days', 'page_size', 'timezone', 'mail_cache_mb', 'privacy_url', 'search_fulltext', 'spam_learning',
        'calendar_reminder_default', 'calendar_reminder_mail', 'push_mail',
        'morning_mail', 'morning_mail_time', 'morning_mail_weekend', 'morning_mail_ai'];

    private const ACCOUNT_FIELDS = ['name', 'email', 'display_name', 'color', 'imap_host', 'imap_port', 'imap_security', 'imap_user',
        'smtp_host', 'smtp_port', 'smtp_security', 'smtp_user', 'verify_cert', 'save_sent'];

    public static function export(): array
    {
        $settings = [];
        foreach (self::SETTINGS as $k) {
            $settings[$k] = Settings::get($k);
        }
        $accounts = [];
        foreach (Accounts::all() as $a) {
            $row = [];
            foreach (self::ACCOUNT_FIELDS as $f) {
                $row[$f] = $a[$f];
            }
            $row['aliases'] = Accounts::aliases($a);
            $sigs = Signatures::forAccount((int) $a['id']);
            $row['signatures'] = array_map(static fn ($s) => [
                'name' => $s['name'], 'html' => $s['html'], 'builder' => $s['builder'], 'delimiter' => $s['delimiter'],
                'for_new' => (int) $s['id'] === (int) ($a['sig_new_id'] ?? 0),
                'for_reply' => (int) $s['id'] === (int) ($a['sig_reply_id'] ?? 0),
            ], $sigs);
            $accounts[] = $row;
        }
        $emailOf = [];
        foreach (Accounts::all() as $a) {
            $emailOf[(int) $a['id']] = $a['email'];
        }
        $rules = [];
        foreach (Rules::all() as $pub) {
            $move = $pub['actions']['move'] ?? null;
            if (is_string($move) && preg_match('/^folder:(\d+)$/', $move, $m)) {
                $f = Folders::find((int) $m[1]);
                $pub['actions']['move'] = $f !== null ? 'path:' . $f['path'] : null;
            }
            $rules[] = [
                'name' => $pub['name'],
                'account' => $pub['account_id'] !== null ? ($emailOf[$pub['account_id']] ?? null) : null,
                'match_all' => $pub['match_all'],
                'conditions' => $pub['conditions'],
                'actions' => $pub['actions'],
                'enabled' => $pub['enabled'],
            ];
        }
        $contacts = Database::get()->all('SELECT email, name, name_locked, hidden FROM #__contacts WHERE name_locked = 1 OR hidden = 1');
        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'created_at' => gmdate('c'),
            'settings' => $settings,
            'accounts' => $accounts,
            'rules' => $rules,
            'snippets' => array_map(static fn ($s) => ['name' => $s['name'], 'shortcut' => $s['shortcut'], 'body_html' => $s['body_html']]
                + ($s['kind'] === 'template' ? ['kind' => 'template', 'subject' => $s['subject'], 'to' => $s['to'], 'cc' => $s['cc']] : []), Snippets::all()),
            'contacts' => array_map(static fn ($c) => ['email' => $c['email'], 'name' => $c['name'], 'hidden' => (bool) $c['hidden']], $contacts),
        ];
    }

    /** Einlesen: ergänzt, überschreibt nichts Vorhandenes. Liefert eine Zusammenfassung. */
    public static function import(array $data): array
    {
        if (($data['format'] ?? '') !== self::FORMAT || (int) ($data['version'] ?? 0) < 1) {
            throw new \InvalidArgumentException('Das ist keine Sicherungsdatei von MultiMailClient.');
        }
        if ((int) $data['version'] > self::VERSION) {
            throw new \InvalidArgumentException('Die Sicherung stammt aus einer neueren Version – bitte zuerst aktualisieren.');
        }
        $db = Database::get();
        $out = ['settings' => 0, 'accounts' => 0, 'accounts_skipped' => 0, 'signatures' => 0, 'rules' => 0, 'rules_skipped' => 0, 'snippets' => 0, 'contacts' => 0];

        $rules = SettingsController::settingRules();
        foreach (self::SETTINGS as $k) {
            if (isset($rules[$k]) && array_key_exists($k, (array) ($data['settings'] ?? []))) {
                Settings::set($k, $rules[$k]($data['settings'][$k]));
                $out['settings']++;
            }
        }

        $existing = [];
        foreach (Accounts::all() as $a) {
            $existing[strtolower($a['email'])] = (int) $a['id'];
        }
        $crypto = Crypto::fromConfig();
        foreach ((array) ($data['accounts'] ?? []) as $a) {
            if (!is_array($a) || !isset($a['email'])) {
                continue;
            }
            if (isset($existing[strtolower((string) $a['email'])])) {
                $out['accounts_skipped']++;
                continue;
            }
            $in = array_intersect_key($a, array_flip(self::ACCOUNT_FIELDS));
            $in['aliases'] = array_values(array_filter((array) ($a['aliases'] ?? []), 'is_array'));
            $d = Accounts::validate($in, true);
            $d['imap_pass'] = $crypto->encrypt('');
            $d['smtp_pass'] = $crypto->encrypt('');
            $d['enabled'] = 0; // erst nach Eingabe des Passworts
            $d['created_at'] = gmdate('Y-m-d H:i:s');
            $d['sort_order'] = (int) $db->value('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM #__accounts');
            $id = $db->insert('accounts', $d);
            $existing[strtolower((string) $a['email'])] = $id;
            $out['accounts']++;
            $sigs = [];
            $newKey = $replyKey = null;
            foreach (array_values((array) ($a['signatures'] ?? [])) as $i => $s) {
                if (!is_array($s)) {
                    continue;
                }
                $sigs[] = ['key' => 'k' . $i, 'name' => $s['name'] ?? '', 'html' => $s['html'] ?? '', 'builder' => $s['builder'] ?? null, 'delimiter' => $s['delimiter'] ?? true];
                if (!empty($s['for_new'])) {
                    $newKey = 'k' . $i;
                }
                if (!empty($s['for_reply'])) {
                    $replyKey = 'k' . $i;
                }
            }
            if ($sigs) {
                Signatures::save($id, $sigs, $newKey, $replyKey);
                $out['signatures'] += count($sigs);
            }
        }

        $haveRules = [];
        foreach (Rules::all() as $r) {
            $haveRules[mb_strtolower($r['name']) . '|' . ($r['account_id'] ?? '')] = true;
        }
        foreach ((array) ($data['rules'] ?? []) as $r) {
            if (!is_array($r)) {
                continue;
            }
            $accId = isset($r['account']) && $r['account'] !== null ? ($existing[strtolower((string) $r['account'])] ?? null) : null;
            if (isset($r['account']) && $r['account'] !== null && $accId === null) {
                $out['rules_skipped']++;
                continue;
            }
            if (isset($haveRules[mb_strtolower((string) ($r['name'] ?? '')) . '|' . ($accId ?? '')])) {
                $out['rules_skipped']++;
                continue;
            }
            $actions = (array) ($r['actions'] ?? []);
            $move = (string) ($actions['move'] ?? '');
            if (str_starts_with($move, 'path:')) {
                $f = $accId !== null ? $db->one('SELECT id FROM #__folders WHERE account_id = :a AND path = :p', ['a' => $accId, 'p' => substr($move, 5)]) : null;
                if ($f === null) {
                    // Ordner gibt es hier (noch) nicht – Regel lieber auslassen als falsch einsortieren
                    $out['rules_skipped']++;
                    continue;
                }
                $actions['move'] = 'folder:' . $f['id'];
            }
            try {
                Rules::save(null, ['name' => $r['name'] ?? '', 'account_id' => $accId, 'match_all' => $r['match_all'] ?? true, 'conditions' => $r['conditions'] ?? [], 'actions' => $actions, 'enabled' => $r['enabled'] ?? true]);
                $out['rules']++;
            } catch (\InvalidArgumentException) {
                $out['rules_skipped']++;
            }
        }

        $have = [];
        foreach (Snippets::all() as $s) {
            $have[mb_strtolower($s['name'])] = true;
        }
        foreach ((array) ($data['snippets'] ?? []) as $s) {
            if (!is_array($s) || isset($have[mb_strtolower((string) ($s['name'] ?? ''))])) {
                continue;
            }
            try {
                Snippets::save($s);
                $out['snippets']++;
            } catch (\InvalidArgumentException) {
                // z. B. Kürzel schon vergeben – ohne Kürzel übernehmen
                try {
                    Snippets::save(['shortcut' => ''] + $s);
                    $out['snippets']++;
                } catch (\InvalidArgumentException) {
                }
            }
        }

        foreach ((array) ($data['contacts'] ?? []) as $c) {
            if (!is_array($c) || !isset($c['email'])) {
                continue;
            }
            try {
                $saved = Contacts::save(['email' => $c['email'], 'name' => $c['name'] ?? '']);
                if (!empty($c['hidden'])) {
                    Contacts::hide($saved['id']);
                }
                $out['contacts']++;
            } catch (\InvalidArgumentException) {
            }
        }
        return $out;
    }
}
