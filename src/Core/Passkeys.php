<?php
declare(strict_types=1);

namespace App\Core;

use InvalidArgumentException;

/** Passkeys des Benutzers verwalten und prüfen. Die Challenge liegt fünf Minuten in der Sitzung. */
final class Passkeys
{
    public const MAX_PER_USER = 20;
    private const TTL = 300;

    public static function rpId(Request $req): string
    {
        $host = strtolower($req->host());
        // Port abtrennen (auch bei IPv6 in eckigen Klammern)
        if (preg_match('/^\[([^\]]+)\](?::\d+)?$/', $host, $m)) {
            return $m[1];
        }
        return preg_replace('/:\d+$/', '', $host) ?? $host;
    }

    public static function origin(Request $req): string
    {
        return ($req->isHttps() ? 'https' : 'http') . '://' . strtolower($req->host());
    }

    /** @return list<array<string, mixed>> */
    public static function list(int $userId): array
    {
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'created_at' => $r['created_at'],
            'last_used_at' => $r['last_used_at'],
        ], Database::get()->all('SELECT id, name, created_at, last_used_at FROM #__passkeys WHERE user_id = :u ORDER BY id', ['u' => $userId]));
    }

    public static function count(int $userId): int
    {
        return (int) Database::get()->value('SELECT COUNT(*) FROM #__passkeys WHERE user_id = :u', ['u' => $userId]);
    }

    private static function challenge(string $purpose): string
    {
        $c = random_bytes(32);
        Session::set('webauthn', ['c' => WebAuthn::b64u($c), 'p' => $purpose, 't' => time()]);
        return $c;
    }

    private static function takeChallenge(string $purpose): string
    {
        $s = Session::get('webauthn');
        Session::forget('webauthn');
        if (!is_array($s) || ($s['p'] ?? '') !== $purpose || time() - (int) ($s['t'] ?? 0) > self::TTL) {
            throw new InvalidArgumentException('Die Anfrage ist abgelaufen. Bitte erneut versuchen.');
        }
        return WebAuthn::fromB64u((string) $s['c']);
    }

    /** Optionen für navigator.credentials.create() (Binärwerte base64url-kodiert). */
    public static function registrationOptions(Request $req, array $user): array
    {
        if (self::count((int) $user['id']) >= self::MAX_PER_USER) {
            throw new InvalidArgumentException('Es sind bereits ' . self::MAX_PER_USER . ' Passkeys eingerichtet.');
        }
        $exclude = Database::get()->all('SELECT credential_id FROM #__passkeys WHERE user_id = :u', ['u' => (int) $user['id']]);
        return [
            'challenge' => WebAuthn::b64u(self::challenge('register')),
            'rp' => ['name' => 'MultiMailClient', 'id' => self::rpId($req)],
            'user' => [
                'id' => WebAuthn::b64u('mmc-user-' . (int) $user['id']),
                'name' => (string) $user['username'],
                'displayName' => (string) $user['username'],
            ],
            'pubKeyCredParams' => array_map(static fn (int $a): array => ['type' => 'public-key', 'alg' => $a], WebAuthn::ALGS),
            'timeout' => 120000,
            'attestation' => 'none',
            'authenticatorSelection' => ['residentKey' => 'required', 'requireResidentKey' => true, 'userVerification' => 'required'],
            'excludeCredentials' => array_map(static fn (array $r): array => ['type' => 'public-key', 'id' => $r['credential_id']], $exclude),
        ];
    }

    public static function register(Request $req, array $user, array $in): array
    {
        $challenge = self::takeChallenge('register');
        $r = WebAuthn::verifyRegistration(
            WebAuthn::fromB64u((string) ($in['clientDataJSON'] ?? '')),
            WebAuthn::fromB64u((string) ($in['attestationObject'] ?? '')),
            $challenge,
            self::origin($req),
            self::rpId($req)
        );
        if (!$r['uv']) {
            throw new InvalidArgumentException('Der Passkey hat Sie nicht bestätigt (PIN, Fingerabdruck oder Gesicht).');
        }
        if (Database::get()->value('SELECT id FROM #__passkeys WHERE credential_id = :c', ['c' => $r['credential_id']])) {
            throw new InvalidArgumentException('Dieser Passkey ist schon eingerichtet.');
        }
        $name = trim(mb_substr((string) ($in['name'] ?? ''), 0, 100));
        $id = Database::get()->insert('passkeys', [
            'user_id' => (int) $user['id'],
            'credential_id' => $r['credential_id'],
            'public_key' => $r['public_key'],
            'alg' => $r['alg'],
            'sign_count' => $r['sign_count'],
            'name' => $name !== '' ? $name : 'Passkey',
            'created_at' => Database::get()->now(),
        ]);
        Audit::log('auth.passkey_added', ['id' => (int) $id, 'name' => $name]);
        return ['id' => (int) $id];
    }

    /** Optionen für navigator.credentials.get(): auffindbare Passkeys, daher ohne Liste. */
    public static function loginOptions(Request $req): array
    {
        return [
            'challenge' => WebAuthn::b64u(self::challenge('login')),
            'rpId' => self::rpId($req),
            'timeout' => 120000,
            'userVerification' => 'required',
            'allowCredentials' => [],
        ];
    }

    /** @return array<string, mixed> Benutzerzeile */
    public static function login(Request $req, array $in): array
    {
        $challenge = self::takeChallenge('login');
        $credId = (string) ($in['id'] ?? '');
        $row = $credId !== '' ? Database::get()->one('SELECT * FROM #__passkeys WHERE credential_id = :c', ['c' => $credId]) : null;
        if (!$row) {
            throw new InvalidArgumentException('Dieser Passkey ist hier nicht (mehr) eingerichtet.');
        }
        $userHandle = (string) ($in['userHandle'] ?? '');
        if ($userHandle !== '' && !hash_equals('mmc-user-' . (int) $row['user_id'], WebAuthn::fromB64u($userHandle))) {
            throw new InvalidArgumentException('Dieser Passkey gehört zu einem anderen Benutzer.');
        }
        $count = WebAuthn::verifyAssertion(
            WebAuthn::fromB64u((string) ($in['clientDataJSON'] ?? '')),
            WebAuthn::fromB64u((string) ($in['authenticatorData'] ?? '')),
            WebAuthn::fromB64u((string) ($in['signature'] ?? '')),
            $challenge,
            self::origin($req),
            self::rpId($req),
            (string) $row['public_key'],
            (int) $row['alg'],
            (int) $row['sign_count']
        );
        $user = Database::get()->one('SELECT * FROM #__users WHERE id = :id', ['id' => (int) $row['user_id']]);
        if (!$user) {
            throw new InvalidArgumentException('Dieser Passkey ist hier nicht (mehr) eingerichtet.');
        }
        Database::get()->update('passkeys', ['sign_count' => $count, 'last_used_at' => Database::get()->now()], 'id = :id', ['id' => (int) $row['id']]);
        $user['_passkey'] = (string) $row['name'];
        return $user;
    }

    public static function rename(int $userId, int $id, string $name): void
    {
        $name = trim(mb_substr($name, 0, 100));
        if ($name === '') {
            throw new InvalidArgumentException('Bitte einen Namen angeben.');
        }
        Database::get()->update('passkeys', ['name' => $name], 'id = :id AND user_id = :u', ['id' => $id, 'u' => $userId]);
    }

    public static function delete(int $userId, int $id): void
    {
        $n = Database::get()->delete('passkeys', 'id = :id AND user_id = :u', ['id' => $id, 'u' => $userId]);
        if ($n) {
            Audit::log('auth.passkey_removed', ['id' => $id]);
        }
    }
}
