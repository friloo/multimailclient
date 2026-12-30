<?php
declare(strict_types=1);

namespace App\Http;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Passkeys;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Totp;
use App\Core\View;

final class AuthController
{
    public function form(Request $req): Response
    {
        if (Auth::user() !== null) {
            return Response::redirect($req->url('/'));
        }
        return $this->render($req, Session::get('totp_pending') ? 'totp' : 'login');
    }

    public function login(Request $req): Response
    {
        if (!Session::verifyCsrf((string) $req->input('_csrf', ''))) {
            return $this->render($req, 'login', 'Die Seite war zu lange geöffnet. Bitte erneut versuchen.');
        }
        $ip = $req->ip();
        if (RateLimiter::tooManyAttempts($ip)) {
            return $this->render($req, 'login', 'Zu viele fehlgeschlagene Versuche. Bitte in 15 Minuten erneut versuchen.', 429);
        }
        $username = trim((string) $req->input('username', ''));
        $password = (string) $req->input('password', '');
        $user = Database::get()->one('SELECT * FROM #__users WHERE username = :u', ['u' => $username]);
        // Konstante Laufzeit auch bei unbekanntem Benutzer
        $hash = $user['password_hash'] ?? '$2y$10$BcMG81gK8Vr8CWRijGlXL.YFkvLlr.4v2GL5unMr.8uXaXrdPv.0.';
        $ok = password_verify($password, $hash) && $user !== null;
        RateLimiter::hit($ip, $ok);
        if (!$ok) {
            Audit::log('auth.failed', ['username' => mb_substr($username, 0, 100)], 'anonym', $ip);
            return $this->render($req, 'login', 'Benutzername oder Passwort ist falsch.', 401, mb_substr($username, 0, 100));
        }
        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            Database::get()->update('users', ['password_hash' => password_hash($password, PASSWORD_DEFAULT)], 'id = :id', ['id' => (int) $user['id']]);
        }
        if ((int) $user['totp_enabled'] === 1) {
            Session::regenerate();
            Session::set('totp_pending', (int) $user['id']);
            Session::set('totp_started', time());
            return $this->render($req, 'totp');
        }
        Auth::login($user);
        Audit::log('auth.login', [], $user['username'], $ip);
        return Response::redirect($req->url('/'));
    }

    public function totp(Request $req): Response
    {
        $pending = (int) Session::get('totp_pending', 0);
        if (!$pending || time() - (int) Session::get('totp_started', 0) > 300) {
            Session::forget('totp_pending');
            return $this->render($req, 'login', 'Die Anmeldung ist abgelaufen. Bitte erneut anmelden.');
        }
        if (!Session::verifyCsrf((string) $req->input('_csrf', ''))) {
            return $this->render($req, 'totp', 'Die Seite war zu lange geöffnet. Bitte erneut versuchen.');
        }
        if (RateLimiter::tooManyAttempts($req->ip())) {
            return $this->render($req, 'totp', 'Zu viele fehlgeschlagene Versuche. Bitte in 15 Minuten erneut versuchen.', 429);
        }
        $user = Database::get()->one('SELECT * FROM #__users WHERE id = :id', ['id' => $pending]);
        $secret = $user ? Crypto::fromConfig()->decrypt((string) $user['totp_secret']) : '';
        $ok = $user !== null && Totp::verify($secret, (string) $req->input('code', ''));
        RateLimiter::hit($req->ip(), $ok);
        if (!$ok) {
            return $this->render($req, 'totp', 'Der Code ist ungültig.', 401);
        }
        Auth::login($user);
        Audit::log('auth.login', ['totp' => true], $user['username'], $req->ip());
        return Response::redirect($req->url('/'));
    }

    /** Optionen für die Passkey-Anmeldung (öffentlich, mit CSRF-Token der Anmeldeseite). */
    public function passkeyOptions(Request $req): Response
    {
        if (RateLimiter::tooManyAttempts($req->ip())) {
            return Response::error(tr('Zu viele fehlgeschlagene Versuche. Bitte in 15 Minuten erneut versuchen.'), 429);
        }
        return Response::json(Passkeys::loginOptions($req));
    }

    /** Anmeldung mit Passkey. Passkeys bestätigen Besitz und Person (PIN/Biometrie) – daher ohne zusätzlichen Code. */
    public function passkeyLogin(Request $req): Response
    {
        $ip = $req->ip();
        if (RateLimiter::tooManyAttempts($ip)) {
            return Response::error(tr('Zu viele fehlgeschlagene Versuche. Bitte in 15 Minuten erneut versuchen.'), 429);
        }
        try {
            $user = Passkeys::login($req, $req->all());
        } catch (\InvalidArgumentException $e) {
            RateLimiter::hit($ip, false);
            Audit::log('auth.failed', ['passkey' => true], 'anonym', $ip);
            return Response::error(tr($e->getMessage()), 401);
        }
        RateLimiter::hit($ip, true);
        Auth::login($user);
        Audit::log('auth.login', ['passkey' => $user['_passkey']], $user['username'], $ip);
        return Response::json(['ok' => true, 'redirect' => $req->url('/')]);
    }

    public function logout(Request $req): Response
    {
        Audit::log('auth.logout');
        Auth::logout();
        return $req->wantsJson() ? Response::json(['ok' => true]) : Response::redirect($req->url('/login'));
    }

    private function render(Request $req, string $mode, ?string $error = null, int $status = 200, string $username = ''): Response
    {
        return Response::html(View::render('login', [
            'base' => $req->basePath,
            'csrf' => Session::csrfToken(),
            'mode' => $mode,
            'error' => $error,
            'username' => $username,
            'title' => 'Anmelden',
        ], 'layout-login'), $status);
    }
}
