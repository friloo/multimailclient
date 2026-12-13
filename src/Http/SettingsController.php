<?php
declare(strict_types=1);

namespace App\Http;

use App\Ai\Claude;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Settings;
use App\Core\Totp;
use App\Mail\Accounts;
use App\Mail\Rules;
use App\Mcp\Tokens;

final class SettingsController
{
    public function accounts(Request $req): Response
    {
        return Response::json(['items' => array_map([Accounts::class, 'toPublic'], Accounts::all())]);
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
        ]);
    }

    public function saveRule(Request $req): Response
    {
        $id = $req->param('id') !== null ? (int) $req->param('id') : null;
        $id = Rules::save($id, $req->all());
        Audit::log('rule.saved', ['id' => $id]);
        return Response::json(['ok' => true, 'id' => $id, 'items' => Rules::all()]);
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
    public function applyRules(Request $req): Response
    {
        Session::release();
        @set_time_limit(300);
        $acc = $req->input('account_id');
        $stats = Rules::applyToInbox($acc !== null && $acc !== '' ? (int) $acc : null);
        Audit::log('rule.applied', $stats);
        return Response::json(['ok' => true] + $stats + ['items' => Rules::all()] + AppController::countsData());
    }

    public function settings(Request $req): Response
    {
        return Response::json(['settings' => AppController::publicSettings()]);
    }

    public function saveSettings(Request $req): Response
    {
        $in = $req->all();
        $map = [
            'images_default' => static fn ($v) => in_array($v, ['block', 'allow'], true) ? $v : 'block',
            'mark_read_on_open' => static fn ($v) => filter_var($v, FILTER_VALIDATE_BOOLEAN),
            'sync_interval' => static fn ($v) => max(30, min(3600, (int) $v)),
            'theme' => static fn ($v) => in_array($v, ['auto', 'light', 'dark'], true) ? $v : 'auto',
            'density' => static fn ($v) => $v === 'compact' ? 'compact' : 'comfortable',
            'sender_icons' => static fn ($v) => filter_var($v, FILTER_VALIDATE_BOOLEAN),
            'undo_send_seconds' => static fn ($v) => max(0, min(30, (int) $v)),
            'page_size' => static fn ($v) => max(10, min(200, (int) $v)),
            'ai_unsubscribe_mailto' => static fn ($v) => filter_var($v, FILTER_VALIDATE_BOOLEAN),
            'privacy_url' => static fn ($v) => preg_match('#^https?://#i', (string) $v) ? mb_substr((string) $v, 0, 500) : '',
            'timezone' => static fn ($v) => in_array($v, \DateTimeZone::listIdentifiers(), true) ? $v : 'Europe/Berlin',
            'mail_cache_mb' => static fn ($v) => max(20, min(10000, (int) $v)),
        ];
        foreach ($map as $k => $fn) {
            if (array_key_exists($k, $in)) {
                Settings::set($k, $fn($in[$k]));
            }
        }
        // Claude-API-Schlüssel: nur verschlüsselt speichern, nie zurückgeben.
        if (array_key_exists('anthropic_api_key', $in)) {
            $key = trim((string) $in['anthropic_api_key']);
            if ($key === '') {
                Settings::set('anthropic_api_key', '');
                Audit::log('ai.key_removed');
            } else {
                if (strlen($key) > 500 || preg_match('/\s/', $key)) {
                    return Response::error('Der API-Schlüssel sieht ungültig aus.', 422);
                }
                Settings::set('anthropic_api_key', Crypto::fromConfig()->encrypt($key));
                Audit::log('ai.key_saved');
            }
        }
        if (array_key_exists('ai_model', $in)) {
            $m = trim((string) $in['ai_model']);
            if ($m !== '' && !Claude::validModel($m)) {
                return Response::error('Ungültiger Modellname.', 422);
            }
            Settings::set('ai_model', $m === '' ? Claude::DEFAULT_MODEL : $m);
        }
        return Response::json(['ok' => true, 'settings' => AppController::publicSettings()]);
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

    public function audit(Request $req): Response
    {
        $rows = Database::get()->all('SELECT * FROM #__audit_log ORDER BY id DESC LIMIT 300');
        foreach ($rows as &$r) {
            $r['details'] = json_decode((string) $r['details'], true);
        }
        return Response::json(['items' => $rows]);
    }
}
