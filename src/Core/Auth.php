<?php
declare(strict_types=1);

namespace App\Core;

/** Anmeldung des (einzigen) Benutzers. */
final class Auth
{
    private static ?array $user = null;

    public static function user(): ?array
    {
        if (self::$user !== null) {
            return self::$user;
        }
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return null;
        }
        $id = (int) Session::get('user_id', 0);
        if ($id <= 0 || Session::get('totp_pending')) {
            return null;
        }
        $row = Database::get()->one('SELECT id, username, is_admin, totp_enabled FROM #__users WHERE id = :id', ['id' => $id]);
        if (!$row) {
            return null;
        }
        // Passwortwechsel meldet andere Sitzungen ab.
        $stamp = (string) Database::get()->value('SELECT password_changed_at FROM #__users WHERE id = :id', ['id' => $id]);
        if ($stamp !== (string) Session::get('pw_stamp', '')) {
            return null;
        }
        // Auf einem anderen Gerät abgemeldet?
        try {
            if (!LoginSessions::check($id)) {
                Session::forget('user_id');
                return null;
            }
        } catch (\PDOException) {
            // Tabelle fehlt (Update noch nicht eingespielt) – nicht aussperren
        }
        return self::$user = $row;
    }

    public static function setUserForCli(?array $user): void
    {
        self::$user = $user;
    }

    public static function currentUsername(): ?string
    {
        return self::$user['username'] ?? null;
    }

    public static function isAdmin(): bool
    {
        return (bool) (self::user()['is_admin'] ?? false);
    }

    public static function login(array $user): void
    {
        Session::regenerate();
        Session::set('user_id', (int) $user['id']);
        Session::set('pw_stamp', (string) ($user['password_changed_at'] ?? ''));
        Session::set('is_admin', (bool) ($user['is_admin'] ?? false));
        Session::forget('totp_pending');
        Session::forget('_ls');
        self::$user = null;
        Database::get()->update('users', ['last_login_at' => gmdate('Y-m-d H:i:s')], 'id = :id', ['id' => (int) $user['id']]);
    }

    public static function logout(): void
    {
        try {
            LoginSessions::endCurrent();
        } catch (\PDOException) {
        }
        self::$user = null;
        Session::destroy();
    }
}
