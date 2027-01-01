<?php
declare(strict_types=1);

namespace App\Http;

use App\Support\Backup;
use App\Support\KeyBackup;
use App\Ai\Claude;
use App\Ai\Providers;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\LoginSessions;
use App\Core\Passkeys;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Settings;
use App\Core\Totp;
use App\Mail\SearchIndex;
use App\Mail\SpamFilter;
use App\Support\MorningMail;
use App\Mail\Accounts;
use App\Mail\Contacts;
use App\Mail\Signatures;
use App\Mail\Snippets;
use App\Mail\AutoReply;
use App\Mail\Sieve\SieveException;
use App\Mail\Sieve\Vacation;
use App\Mail\Rules;
use App\Mcp\Tokens;

final class SettingsController
{
    public function accounts(Request $req): Response
    {
        return Response::json(['items' => array_map(static fn ($a) => Accounts::toPublic($a), Accounts::all())]);
    }

    public function createAccount(Request $req): Response
    {
        $id = Accounts::create($req->all());
        Audit::log('account.created', ['id' => $id, 'email' => (string) $req->input('email')]);
        return Response::json(['ok' => true, 'id' => $id] + AppController::countsData());
    }

    public function updateAccount(Request $req): Response
    {
        $id = (int) $req->param('id');
        Accounts::update($id, $req->all());
        Audit::log('account.updated', ['id' => $id]);
        return Response::json(['ok' => true] + AppController::countsData());
    }

    public function deleteAccount(Request $req): Response
    {
        $id = (int) $req->param('id');
        $a = Accounts::findOrFail($id);
        Accounts::delete($id);
        Audit::log('account.deleted', ['id' => $id, 'email' => $a['email']]);
        return Response::json(['ok' => true] + AppController::countsData());
    }

    public function orderAccounts(Request $req): Response
    {
        $i = 0;
        foreach ((array) $req->input('ids', []) as $id) {
            Database::get()->update('accounts', ['sort_order' => ++$i], 'id = :id', ['id' => (int) $id]);
        }
        return Response::json(['ok' => true] + AppController::countsData());
    }

    /** Serverdaten zu einer Adresse ermitteln (übermittelt nur die Domain). */
    public function discoverAccount(Request $req): Response
    {
        Session::release();
        @set_time_limit(45);
        try {
            return Response::json((new \App\Mail\Autoconfig())->discover((string) $req->input('email', '')));
        } catch (\InvalidArgumentException $e) {
            return Response::error($e->getMessage(), 422);
        }
    }

    /** Verbindungstest. Bei bestehendem Konto ohne neues Passwort wird das gespeicherte genutzt. */
    public function testAccount(Request $req): Response
    {
        Session::release();
        @set_time_limit(60);
        $in = $req->all();
        if (!empty($in['id'])) {
            $a = Accounts::findOrFail((int) $in['id']);
            if (($in['imap_pass'] ?? '') === '') {
                $in['imap_pass'] = Accounts::imapPassword($a);
            }
            if (($in['smtp_pass'] ?? '') === '') {
                $in['smtp_pass'] = Accounts::smtpPassword($a);
            }
        }
        foreach (['imap_host', 'imap_port', 'imap_security', 'smtp_host', 'smtp_port', 'smtp_security'] as $k) {
            if (!isset($in[$k]) || $in[$k] === '') {
                return Response::error('Bitte alle Serverangaben ausfüllen.', 422);
            }
        }
        $in += ['imap_user' => '', 'email' => '', 'imap_pass' => ''];
        return Response::json(Accounts::test($in));
    }

    // ---------------------------------------------------------------- Filterregeln

    public function rules(Request $req): Response
    {
        return Response::json([
            'items' => Rules::all(),
            'fields' => Rules::FIELDS,
            'ops' => Rules::OPS,
            'field_ops' => Rules::FIELD_OPS,
            'forwards' => Rules::recentForwards(),
        ]);
    }

    public function saveRule(Request $req): Response
    {
        $id = $req->param('id') !== null ? (int) $req->param('id') : null;
        $id = Rules::save($id, $req->all());
        Audit::log('rule.saved', ['id' => $id]);
        return Response::json(['ok' => true, 'id' => $id, 'items' => Rules::all()]);
    }

    /** Weiterleitungsadresse einer Regel freigeben – nur mit dem eigenen Passwort. */
    public function approveForward(Request $req): Response
    {
        $user = Auth::user();
        $row = Database::get()->one('SELECT * FROM #__users WHERE id = :id', ['id' => (int) $user['id']]);
        if (!password_verify((string) $req->input('password', ''), (string) $row['password_hash'])) {
            return Response::error('Das Passwort ist falsch.', 422);
        }
        $res = Rules::approveForward((int) $req->param('id'));
        Audit::log('rule.forward_approved', $res);
        return Response::json(['ok' => true, 'items' => Rules::all()]);
    }

    public function deleteRule(Request $req): Response
    {
        Rules::delete((int) $req->param('id'));
        Audit::log('rule.deleted', ['id' => (int) $req->param('id')]);
        return Response::json(['ok' => true, 'items' => Rules::all()]);
    }

    public function orderRules(Request $req): Response
    {
        Rules::order(array_map('intval', (array) $req->input('ids', [])));
        return Response::json(['ok' => true, 'items' => Rules::all()]);
    }

    /** Regeln einmalig auf die vorhandenen Posteingänge anwenden. */
    /** Testlauf einer Regel gegen den vorhandenen Posteingang – ändert nichts. */
    public function previewRule(Request $req): Response
    {
        Session::release();
        return Response::json(['ok' => true] + Rules::preview($req->all()));
    }

    public function applyRules(Request $req): Response
    {
        Session::release();
        @set_time_limit(300);
        $acc = $req->input('account_id');
        $stats = Rules::applyToInbox($acc !== null && $acc !== '' ? (int) $acc : null);
        Audit::log('rule.applied', $stats);
        return Response::json(['ok' => true] + $stats + ['items' => Rules::all()] + AppController::countsData());
    }

    /** Signaturen eines Kontos – fürs Schreibfenster (Auswahl, Kontowechsel). */
    public function signatures(Request $req): Response
    {
        $a = Accounts::findOrFail((int) $req->param('id'));
        return Response::json(['items' => Signatures::forAccount((int) $a['id']), 'sig_new_id' => $a['sig_new_id'] !== null ? (int) $a['sig_new_id'] : null, 'sig_reply_id' => $a['sig_reply_id'] !== null ? (int) $a['sig_reply_id'] : null]);
    }

    // ---- Automatische Antwort (verschickt von MultiMailClient)
    public function autoReply(Request $req): Response
    {
        $a = Accounts::findOrFail((int) $req->param('id'));
        return Response::json(AutoReply::toPublic(AutoReply::config((int) $a['id'])));
    }

    public function saveAutoReply(Request $req): Response
    {
        $a = Accounts::findOrFail((int) $req->param('id'));
        return Response::json(AutoReply::save($a, $req->all(), (string) Auth::user()['username']));
    }

    // ---- Abwesenheitsnotiz (Sieve auf dem Mailserver)
    public function vacation(Request $req): Response
    {
        $a = Accounts::findOrFail((int) $req->param('id'));
        Session::release();
        try {
            return Response::json(Vacation::get($a));
        } catch (SieveException $e) {
            return Response::json(['available' => false, 'reason' => $e->getMessage()]);
        }
    }

    public function saveVacation(Request $req): Response
    {
        $a = Accounts::findOrFail((int) $req->param('id'));
        $actor = (string) Auth::user()['username'];
        Session::release();
        try {
            $res = filter_var($req->input('enabled', false), FILTER_VALIDATE_BOOLEAN)
                ? Vacation::enable($a, $req->all(), $actor)
                : Vacation::disable($a, $actor);
            return Response::json($res);
        } catch (SieveException $e) {
            return Response::error($e->getMessage(), 422);
        }
    }

    // ---- Adressbuch
    public function contacts(Request $req): Response
    {
        Contacts::backfill();
        $limit = max(1, min(500, (int) ($req->query['limit'] ?? 100)));
        return Response::json(Contacts::list((string) ($req->query['q'] ?? ''), $limit, max(0, (int) ($req->query['offset'] ?? 0))));
    }

    public function saveContact(Request $req): Response
    {
        $id = $req->param('id') !== null ? (int) $req->param('id') : null;
        return Response::json(['item' => Contacts::save($req->all(), $id)]);
    }

    public function hideContact(Request $req): Response
    {
        Contacts::hide((int) $req->param('id'));
        return Response::json(['ok' => true]);
    }

    public function importContacts(Request $req): Response
    {
        $res = \App\Mail\Vcard::import((string) $req->input('vcf', ''));
        \App\Core\Audit::log('contacts.import', $res);
        return Response::json($res);
    }

    public function exportContacts(Request $req): Response
    {
        return new Response(\App\Mail\Vcard::export(), 200, [
            'Content-Type' => 'text/vcard; charset=utf-8',
            'Content-Disposition' => Response::disposition('attachment', 'adressbuch-' . date('Y-m-d') . '.vcf'),
            'Cache-Control' => 'no-store',
        ]);
    }

    // ---- Postfach-Umzug
    public function moves(Request $req): Response
    {
        return Response::json(['items' => array_map([\App\Mail\MailboxMove::class, 'toPublic'], \App\Mail\MailboxMove::all())]);
    }

    public function startMove(Request $req): Response
    {
        return Response::json(['item' => \App\Mail\MailboxMove::start((int) $req->input('source', 0), (int) $req->input('target', 0))]);
    }

    public function moveAction(Request $req): Response
    {
        $id = (int) $req->param('id');
        $action = (string) $req->param('action');
        if ($action === 'remove') {
            \App\Mail\MailboxMove::remove($id);
            return Response::json(['ok' => true]);
        }
        return Response::json(['item' => $action === 'cancel' ? \App\Mail\MailboxMove::cancel($id) : \App\Mail\MailboxMove::resume($id)]);
    }

    // ---- Textbausteine
    public function snippets(Request $req): Response
    {
        return Response::json(['items' => Snippets::all()]);
    }

    public function saveSnippet(Request $req): Response
    {
        $id = $req->param('id') !== null ? (int) $req->param('id') : null;
        return Response::json(['item' => Snippets::save($req->all(), $id), 'items' => Snippets::all()]);
    }

    public function deleteSnippet(Request $req): Response
    {
        Snippets::delete((int) $req->param('id'));
        return Response::json(['ok' => true, 'items' => Snippets::all()]);
    }

    public function settings(Request $req): Response
    {
        return Response::json(['settings' => AppController::publicSettings()]);
    }

    /** Erlaubte Einstellungen mit Prüfregel (auch für das Einlesen einer Sicherung). */
    public static function settingRules(): array
    {
        return [
            'images_default' => static fn ($v) => in_array($v, ['block', 'allow'], true) ? $v : 'block',
            'mark_read_on_open' => static fn ($v) => filter_var($v, FILTER_VALIDATE_BOOLEAN),
            'sync_interval' => static fn ($v) => max(30, min(3600, (int) $v)),
            'theme' => static fn ($v) => in_array($v, ['auto', 'light', 'dark'], true) ? $v : 'auto',
            'language' => static fn ($v) => $v === 'en' ? 'en' : 'de',
            'density' => static fn ($v) => $v === 'compact' ? 'compact' : 'comfortable',
            'ui_style' => static fn ($v) => $v === 'classic' ? 'classic' : 'modern',
            'sender_icons' => static fn ($v) => filter_var($v, FILTER_VALIDATE_BOOLEAN),
            'undo_send_seconds' => static fn ($v) => max(0, min(30, (int) $v)),
            'link_threshold_mb' => static fn ($v) => max(0, min(25, (int) $v)),
            'link_days' => static fn ($v) => max(1, min(90, (int) $v)),
            'page_size' => static fn ($v) => max(10, min(200, (int) $v)),
            'ai_unsubscribe_mailto' => static fn ($v) => filter_var($v, FILTER_VALIDATE_BOOLEAN),
            'privacy_url' => static fn ($v) => preg_match('#^https?://#i', (string) $v) ? mb_substr((string) $v, 0, 500) : '',
            'timezone' => static fn ($v) => in_array($v, \DateTimeZone::listIdentifiers(), true) ? $v : 'Europe/Berlin',
            'mail_cache_mb' => static fn ($v) => max(20, min(10000, (int) $v)),
            'search_fulltext' => static fn ($v) => filter_var($v, FILTER_VALIDATE_BOOLEAN),
            'spam_learning' => static fn ($v) => filter_var($v, FILTER_VALIDATE_BOOLEAN),
            'calendar_reminder_default' => static fn ($v) => (int) $v < 0 ? -1 : min((int) $v, 7 * 1440),
            'calendar_reminder_mail' => static fn ($v) => filter_var($v, FILTER_VALIDATE_BOOLEAN),
            'push_mail' => static fn ($v) => in_array($v, ['off', 'all', 'known'], true) ? $v : 'all',
            'morning_mail' => static fn ($v) => filter_var($v, FILTER_VALIDATE_BOOLEAN),
            'morning_mail_time' => static fn ($v) => is_string($v) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) ? $v : '07:00',
            'morning_mail_weekend' => static fn ($v) => filter_var($v, FILTER_VALIDATE_BOOLEAN),
            'morning_mail_ai' => static fn ($v) => filter_var($v, FILTER_VALIDATE_BOOLEAN),
            'health_alerts' => static fn ($v) => filter_var($v, FILTER_VALIDATE_BOOLEAN),
            'sidebar_collapsed' => static fn ($v) => self::collapsedKeys($v),
        ];
    }

    /** Eingeklappte Bereiche der Seitenleiste: höchstens 200 kurze Schlüssel. */
    public static function collapsedKeys(mixed $v): array
    {
        $out = [];
        foreach (is_array($v) ? $v : [] as $k) {
            if ((is_string($k) || is_int($k)) && preg_match('/^[\w:.@-]{1,200}$/u', (string) $k)) {
                $out[(string) $k] = true;
            }
        }
        return array_slice(array_map('strval', array_keys($out)), 0, 200);
    }

    public function saveSettings(Request $req): Response
    {
        $in = $req->all();
        $map = self::settingRules();
        $wasFulltext = SearchIndex::enabled();
        foreach ($map as $k => $fn) {
            if (array_key_exists($k, $in)) {
                Settings::set($k, $fn($in[$k]));
            }
        }
        if ($wasFulltext && !SearchIndex::enabled()) {
            // Ausgeschaltet: gespeicherte Texte nicht liegen lassen
            SearchIndex::clear();
        }
        // KI-Anbieter: Schlüssel nur verschlüsselt speichern, nie zurückgeben. Jeder Anbieter hat eigene Werte.
        // „anthropic_api_key“ ohne Anbieterangabe bleibt für ältere Oberflächen gültig.
        $prov = array_key_exists('ai_target', $in) ? (string) $in['ai_target'] : (array_key_exists('anthropic_api_key', $in) ? 'anthropic' : Providers::current());
        if (!Providers::exists($prov)) {
            return Response::error('Unbekannter KI-Anbieter.', 422);
        }
        $keyIn = array_key_exists('ai_api_key', $in) ? $in['ai_api_key'] : ($in['anthropic_api_key'] ?? null);
        if ($keyIn !== null) {
            $key = trim((string) $keyIn);
            if ($key === '') {
                Settings::set(Providers::keySetting($prov), '');
                Audit::log('ai.key_removed', ['provider' => $prov]);
            } else {
                if (strlen($key) > 500 || preg_match('/\s/', $key)) {
                    return Response::error('Der API-Schlüssel sieht ungültig aus.', 422);
                }
                Settings::set(Providers::keySetting($prov), Crypto::fromConfig()->encrypt($key));
                Audit::log('ai.key_saved', ['provider' => $prov]);
            }
        }
        if (array_key_exists('ai_model', $in)) {
            $m = trim((string) $in['ai_model']);
            if ($m !== '' && !Providers::validModel($prov, $m)) {
                return Response::error('Ungültiger Modellname.', 422);
            }
            Settings::set(Providers::modelSetting($prov), $m === '' && $prov === 'anthropic' ? Claude::DEFAULT_MODEL : $m);
        }
        if (array_key_exists('ai_base_url', $in) && Providers::LIST[$prov]['editable']) {
            $raw = trim((string) $in['ai_base_url']);
            $url = $raw === '' ? '' : Providers::cleanBaseUrl($raw);
            if ($url === null) {
                return Response::error('Die Server-Adresse muss mit http:// oder https:// beginnen, z. B. https://ki.example.de/v1', 422);
            }
            Settings::set('ai_base_' . $prov, $url);
        }
        if (array_key_exists('ai_provider', $in)) {
            $p = (string) $in['ai_provider'];
            if (!Providers::exists($p)) {
                return Response::error('Unbekannter KI-Anbieter.', 422);
            }
            if ($p !== Providers::current()) {
                Settings::set('ai_provider', $p);
                Audit::log('ai.provider', ['provider' => $p]);
            }
        }
        return Response::json(['ok' => true, 'settings' => AppController::publicSettings()]);
    }

    public function searchIndex(Request $req): Response
    {
        return Response::json(SearchIndex::stats());
    }

    public function morningMail(Request $req): Response
    {
        return Response::json(MorningMail::config());
    }

    public function saveMorningMail(Request $req): Response
    {
        $cfg = MorningMail::save($req->all());
        Audit::log('morning_mail.settings', ['enabled' => $cfg['enabled'], 'time' => $cfg['time']]);
        return Response::json($cfg);
    }

    /** Probe: sofort verschicken (zählt nicht als heutige Morgen-Mail). */
    public function testMorningMail(Request $req): Response
    {
        Session::release();
        @set_time_limit(130);
        return Response::json(MorningMail::send());
    }

    public function spamStats(Request $req): Response
    {
        return Response::json(SpamFilter::stats());
    }

    public function spamReset(Request $req): Response
    {
        SpamFilter::reset();
        Audit::log('spam.reset');
        return Response::json(SpamFilter::stats());
    }

    /** Index leeren – der Hintergrundlauf baut ihn neu auf. */
    public function rebuildSearchIndex(Request $req): Response
    {
        SearchIndex::clear();
        Audit::log('search.index_cleared');
        return Response::json(SearchIndex::stats());
    }

    public function tokens(Request $req): Response
    {
        return Response::json([
            'items' => Tokens::list(),
            'scopes' => Tokens::SCOPES,
            'endpoint' => $req->baseUrl() . '/mcp',
        ]);
    }

    public function createToken(Request $req): Response
    {
        $res = Tokens::create((string) $req->input('name', ''), (array) $req->input('scopes', []));
        Audit::log('mcp.token.created', ['id' => $res['id'], 'name' => (string) $req->input('name'), 'scopes' => (array) $req->input('scopes', [])]);
        return Response::json([
            'ok' => true,
            'id' => $res['id'],
            'token' => $res['token'],
            'endpoint' => $req->baseUrl() . '/mcp',
            'endpoint_with_token' => $req->baseUrl() . '/mcp/t/' . $res['token'],
        ]);
    }

    public function revokeToken(Request $req): Response
    {
        Tokens::revoke((int) $req->param('id'));
        Audit::log('mcp.token.revoked', ['id' => (int) $req->param('id')]);
        return Response::json(['ok' => true]);
    }

    public function changePassword(Request $req): Response
    {
        $user = Auth::user();
        $row = Database::get()->one('SELECT * FROM #__users WHERE id = :id', ['id' => (int) $user['id']]);
        if (!password_verify((string) $req->input('current', ''), (string) $row['password_hash'])) {
            return Response::error('Das aktuelle Passwort ist falsch.', 422);
        }
        $new = (string) $req->input('new', '');
        if (mb_strlen($new) < 10) {
            return Response::error('Das neue Passwort muss mindestens 10 Zeichen lang sein.', 422);
        }
        $stamp = gmdate('c') . '-' . bin2hex(random_bytes(4));
        Database::get()->update('users', ['password_hash' => password_hash($new, PASSWORD_DEFAULT), 'password_changed_at' => $stamp], 'id = :id', ['id' => (int) $user['id']]);
        Session::set('pw_stamp', $stamp);
        Session::regenerate();
        Audit::log('auth.password_changed');
        return Response::json(['ok' => true]);
    }

    public function totpSetup(Request $req): Response
    {
        $user = Auth::user();
        $secret = Totp::generateSecret();
        Session::set('totp_setup', $secret);
        return Response::json(['secret' => $secret, 'uri' => Totp::uri($secret, (string) $user['username'])]);
    }

    public function totpEnable(Request $req): Response
    {
        $secret = (string) Session::get('totp_setup', '');
        if ($secret === '' || !Totp::verify($secret, (string) $req->input('code', ''))) {
            return Response::error('Der Code ist ungültig. Bitte Uhrzeit des Smartphones prüfen.', 422);
        }
        $user = Auth::user();
        Database::get()->update('users', ['totp_secret' => Crypto::fromConfig()->encrypt($secret), 'totp_enabled' => 1], 'id = :id', ['id' => (int) $user['id']]);
        Session::forget('totp_setup');
        Audit::log('auth.totp_enabled');
        return Response::json(['ok' => true]);
    }

    public function totpDisable(Request $req): Response
    {
        $user = Auth::user();
        $row = Database::get()->one('SELECT * FROM #__users WHERE id = :id', ['id' => (int) $user['id']]);
        if (!password_verify((string) $req->input('password', ''), (string) $row['password_hash'])) {
            return Response::error('Das Passwort ist falsch.', 422);
        }
        Database::get()->update('users', ['totp_secret' => null, 'totp_enabled' => 0], 'id = :id', ['id' => (int) $user['id']]);
        Audit::log('auth.totp_disabled');
        return Response::json(['ok' => true]);
    }

    public function passkeys(Request $req): Response
    {
        return Response::json(['items' => Passkeys::list((int) Auth::user()['id'])]);
    }

    /** Neuen Passkey vorbereiten – nur mit dem aktuellen Passwort. */
    public function passkeyOptions(Request $req): Response
    {
        $user = Auth::user();
        $row = Database::get()->one('SELECT * FROM #__users WHERE id = :id', ['id' => (int) $user['id']]);
        if (!password_verify((string) $req->input('password', ''), (string) $row['password_hash'])) {
            return Response::error('Das Passwort ist falsch.', 422);
        }
        return Response::json(Passkeys::registrationOptions($req, $row));
    }

    public function passkeyAdd(Request $req): Response
    {
        return Response::json(Passkeys::register($req, Auth::user(), $req->all()));
    }

    public function passkeyRename(Request $req): Response
    {
        Passkeys::rename((int) Auth::user()['id'], (int) $req->param('id'), (string) $req->input('name', ''));
        return Response::json(['ok' => true]);
    }

    public function passkeyDelete(Request $req): Response
    {
        $user = Auth::user();
        $row = Database::get()->one('SELECT * FROM #__users WHERE id = :id', ['id' => (int) $user['id']]);
        if (!password_verify((string) $req->input('password', ''), (string) $row['password_hash'])) {
            return Response::error('Das Passwort ist falsch.', 422);
        }
        Passkeys::delete((int) $user['id'], (int) $req->param('id'));
        return Response::json(['ok' => true]);
    }

    /** Angemeldete Geräte des Benutzers. */
    public function sessions(Request $req): Response
    {
        return Response::json(['items' => LoginSessions::list((int) Auth::user()['id'])]);
    }

    public function sessionRevoke(Request $req): Response
    {
        $ok = LoginSessions::revoke((int) Auth::user()['id'], (int) $req->param('id'));
        if ($ok) {
            Audit::log('auth.session_revoked', ['id' => (int) $req->param('id')]);
        }
        return Response::json(['ok' => $ok]);
    }

    public function sessionRevokeOthers(Request $req): Response
    {
        $n = LoginSessions::revokeOthers((int) Auth::user()['id']);
        Audit::log('auth.sessions_revoked', ['count' => $n]);
        return Response::json(['ok' => true, 'count' => $n]);
    }

    /** Systemzustand (nur Admins): Webcron, Konten, Versand, Server, Datenbank, Speicher, Fehler. */
    public function health(Request $req): Response
    {
        \App\Core\Session::release();
        return Response::json(['checks' => \App\Support\Health::checks(), 'checked_at' => gmdate('c'), 'alerts' => \App\Support\HealthAlerts::enabled()]);
    }

    public function audit(Request $req): Response
    {
        $rows = Database::get()->all('SELECT * FROM #__audit_log ORDER BY id DESC LIMIT 300');
        foreach ($rows as &$r) {
            $r['details'] = json_decode((string) $r['details'], true);
        }
        return Response::json(['items' => $rows]);
    }

    /** Sicherung der Einrichtung herunterladen (ohne Passwörter, Schlüssel und Mails). */
    public function backup(Request $req): Response
    {
        if (!Auth::isAdmin()) {
            return Response::error('Nur Administratoren dürfen Sicherungen erstellen.', 403);
        }
        $json = json_encode(Backup::export(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        Audit::log('backup.export');
        return new Response((string) $json, 200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Content-Disposition' => Response::disposition('attachment', 'multimailclient-sicherung-' . gmdate('Y-m-d') . '.json'),
        ]);
    }

    /** Sicherung mit privaten S/MIME-Schlüsseln (geschützt durch ein Sicherungspasswort). */
    public function backupWithKeys(Request $req): Response
    {
        if (!Auth::isAdmin()) {
            return Response::error('Nur Administratoren dürfen Sicherungen erstellen.', 403);
        }
        $pw = (string) $req->input('key_password', '');
        try {
            $data = Backup::export($pw);
        } catch (\InvalidArgumentException $e) {
            return Response::error($e->getMessage(), 422);
        }
        Audit::log('backup.export', ['smime_keys' => count($data['smime_identities'] ?? [])]);
        return Response::json(['ok' => true, 'backup' => $data, 'filename' => 'multimailclient-sicherung-' . gmdate('Y-m-d') . '.json']);
    }

    /** Schlüssel für gespeicherte Inhalte: Kennungen und Anzahl nicht lesbarer Einträge. */
    public function keys(Request $req): Response
    {
        if (!Auth::isAdmin()) {
            return Response::error('Nur Administratoren dürfen die Schlüssel verwalten.', 403);
        }
        $last = Settings::get('key_backup');
        return Response::json(['ids' => KeyBackup::ids(), 'unreadable' => KeyBackup::unreadable(), 'backed_up' => KeyBackup::backedUp() ? ($last['at'] ?? null) : null]);
    }

    /** Schlüssel sichern – nur mit dem Anmeldepasswort; die Datei schützt ein eigenes Sicherungspasswort. */
    public function keysExport(Request $req): Response
    {
        if (($err = $this->adminWithPassword($req)) !== null) {
            return $err;
        }
        try {
            $file = KeyBackup::export((string) $req->input('key_password', ''));
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            return Response::error($e->getMessage(), 422);
        }
        Audit::log('keys.export', ['keys' => count($file['key_ids'])]);
        Settings::set('key_backup', ['at' => gmdate('c'), 'ids' => $file['key_ids']]);
        return Response::json(['ok' => true, 'file' => $file, 'filename' => 'multimailclient-schluessel-' . strtolower(str_replace('-', '', $file['key_ids'][0])) . '.json']);
    }

    /** Schlüssel aus einer Sicherung eintragen (zusätzlich, nichts wird ersetzt). */
    public function keysImport(Request $req): Response
    {
        if (($err = $this->adminWithPassword($req)) !== null) {
            return $err;
        }
        $data = $req->all()['data'] ?? null;
        if (!is_array($data)) {
            return Response::error('Die Datei konnte nicht gelesen werden.', 422);
        }
        try {
            $r = KeyBackup::import($data, (string) $req->input('key_password', ''));
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            return Response::error($e->getMessage(), 422);
        }
        Audit::log('keys.import', ['added' => $r['added']]);
        return Response::json(['ok' => true] + $r + ['ids' => KeyBackup::ids()]);
    }

    private function adminWithPassword(Request $req): ?Response
    {
        if (!Auth::isAdmin()) {
            return Response::error('Nur Administratoren dürfen die Schlüssel verwalten.', 403);
        }
        $row = Database::get()->one('SELECT password_hash FROM #__users WHERE id = :id', ['id' => (int) Auth::user()['id']]);
        if (!password_verify((string) $req->input('password', ''), (string) ($row['password_hash'] ?? ''))) {
            return Response::error('Das Passwort ist falsch.', 422);
        }
        return null;
    }

    /** Sicherung einlesen: { data: {...} } */
    public function restoreBackup(Request $req): Response
    {
        if (!Auth::isAdmin()) {
            return Response::error('Nur Administratoren dürfen Sicherungen einlesen.', 403);
        }
        $data = $req->all()['data'] ?? null;
        if (!is_array($data)) {
            return Response::error('Die Datei konnte nicht gelesen werden.', 422);
        }
        $pw = (string) ($req->all()['key_password'] ?? '');
        $result = Backup::import($data, $pw !== '' ? $pw : null);
        Audit::log('backup.import', $result);
        return Response::json(['ok' => true, 'result' => $result]);
    }
}
