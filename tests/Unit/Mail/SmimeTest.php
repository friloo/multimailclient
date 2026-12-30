<?php
declare(strict_types=1);

namespace Tests\Unit\Mail;

use App\Core\Config;
use App\Core\Crypto as AppCrypto;
use App\Mail\Crypto;
use App\Mail\MessageBuilder;
use App\Mail\Mime\ParsedMessage;
use App\Mail\Smime;
use Tests\TestCase;

/** S/MIME beim Senden: signieren, verschlüsseln und wieder lesbar machen. */
final class SmimeTest extends TestCase
{
    /** @return array{0: string, 1: string} Zertifikat und Schlüssel (selbst ausgestellt) */
    private static function cert(string $email, string $name, ?array $ca = null): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $cfg = tempnam(sys_get_temp_dir(), 'mmccnf');
        file_put_contents($cfg, "[req]\ndistinguished_name=dn\n[dn]\n[ext]\nsubjectAltName=email:{$email}\nkeyUsage=digitalSignature,keyEncipherment\nextendedKeyUsage=emailProtection\n");
        $csr = openssl_csr_new(['commonName' => $name, 'emailAddress' => $email], $key, ['config' => $cfg, 'digest_alg' => 'sha256']);
        $x509 = openssl_csr_sign($csr, $ca[0] ?? null, $ca[1] ?? $key, 365, ['config' => $cfg, 'x509_extensions' => 'ext', 'digest_alg' => 'sha256'], random_int(1, PHP_INT_MAX));
        @unlink($cfg);
        openssl_x509_export($x509, $pem);
        openssl_pkey_export($key, $keyPem);
        return [$pem, $keyPem];
    }

    private function setUpDb(): void
    {
        if (!Smime::available()) {
            $this->markTestSkipped('openssl fehlt');
        }
        Config::set(['app_key' => AppCrypto::generateKey()]);
        $db = $this->sqlite();
        $db->exec("CREATE TABLE t_accounts (id INTEGER PRIMARY KEY, enabled INTEGER, name TEXT, email TEXT, aliases TEXT)");
        $db->exec("INSERT INTO t_accounts VALUES (1, 1, 'Ich', 'ich@example.org', '[]')");
        $db->exec('CREATE TABLE t_smime_identities (id INTEGER PRIMARY KEY, account_id INTEGER UNIQUE, cert_pem TEXT, chain_pem TEXT, key_enc TEXT, emails TEXT, subject TEXT, issuer TEXT, not_after TEXT, sign_default INTEGER, created_at TEXT)');
        $db->exec("CREATE TABLE t_smime_certs (id INTEGER PRIMARY KEY, email TEXT UNIQUE, cert_pem TEXT, fingerprint TEXT, subject TEXT, issuer TEXT DEFAULT '', not_after TEXT, source TEXT DEFAULT 'legacy', changed_at TEXT, updated_at TEXT)");
        $db->exec('CREATE TABLE t_smime_cert_candidates (id INTEGER PRIMARY KEY, email TEXT, cert_pem TEXT, fingerprint TEXT, subject TEXT, issuer TEXT, not_after TEXT, ca_trusted INTEGER, seen_at TEXT, UNIQUE(email, fingerprint))');
    }

    private function importOwn(): string
    {
        [$pem, $key] = self::cert('ich@example.org', 'Ich Selbst');
        openssl_pkcs12_export($pem, $p12, $key, 'geheim');
        $id = Smime::import(1, $p12, 'geheim');
        self::assertSame(['ich@example.org'], $id['emails']);
        return $pem;
    }

    private static function mail(): string
    {
        $b = new MessageBuilder();
        $b->from = ['name' => 'Ich', 'email' => 'ich@example.org'];
        $b->to = [['name' => 'Anna', 'email' => 'anna@example.com']];
        $b->subject = 'Vertrag – vertraulich';
        $b->html = '<p>Hallo Anna, anbei der Vertrag.</p>';
        $b->attachments[] = ['filename' => 'vertrag.txt', 'mime' => 'text/plain', 'data' => "Zeile 1\nZeile 2\n"];
        return $b->build();
    }

    public function testImportRejectsWrongPasswordAndForeignAddress(): void
    {
        $this->setUpDb();
        [$pem, $key] = self::cert('jemand@anders.example', 'Fremd');
        openssl_pkcs12_export($pem, $p12, $key, 'pw');
        try {
            Smime::import(1, $p12, 'falsch');
            self::fail('falsches Passwort angenommen');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('Passwort', $e->getMessage());
        }
        try {
            Smime::import(1, $p12, 'pw');
            self::fail('fremde Adresse angenommen');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('nicht für ich@example.org', $e->getMessage());
        }
        self::assertNull(Smime::identity(1));
    }

    public function testSignedMailVerifiesAndKeepsHeadersReadable(): void
    {
        $this->setUpDb();
        $this->importOwn();
        $raw = Smime::protect(self::mail(), 1, true, false, ['anna@example.com']);
        self::assertMatchesRegularExpression('/^Subject: /m', $raw);
        self::assertStringContainsString('multipart/signed', $raw);
        self::assertStringNotContainsString("\r\r", $raw);
        self::assertSame(0, preg_match("/(?<!\r)\n/", $raw), 'nur CRLF');
        $p = ParsedMessage::fromRaw($raw);
        self::assertSame('Vertrag – vertraulich', $p->subject);
        self::assertStringContainsString('anbei der Vertrag', (string) $p->html);
        $info = Crypto::analyze($raw, $p);
        self::assertNotNull($info);
        self::assertTrue($info['signed']);
        self::assertContains($info['status'], ['valid', 'untrusted'], 'unverändert (selbst ausgestellt → untrusted)');
        self::assertTrue($info['from_match']);
    }

    public function testEncryptNeedsRecipientCertificates(): void
    {
        $this->setUpDb();
        $this->importOwn();
        try {
            Smime::protect(self::mail(), 1, true, true, ['anna@example.com']);
            self::fail('ohne Zertifikat verschlüsselt');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('anna@example.com', $e->getMessage());
        }
    }

    public function testEncryptedMailIsReadableForRecipientAndSender(): void
    {
        $this->setUpDb();
        $this->importOwn();
        [$annaPem, $annaKey] = self::cert('anna@example.com', 'Anna');
        Smime::rememberCert($annaPem);
        self::assertSame([], Smime::missingCerts(['ANNA@example.com']));

        $raw = Smime::protect(self::mail(), 1, true, true, ['anna@example.com']);
        self::assertStringContainsString('application/', $raw);
        self::assertStringContainsString('pkcs7-mime', $raw);
        self::assertStringNotContainsString('anbei der Vertrag', $raw);
        self::assertMatchesRegularExpression('/^To: "Anna" <anna@example.com>/m', $raw);

        // Anna entschlüsselt mit ihrem Schlüssel (wie Thunderbird/Outlook)
        $in = tempnam(sys_get_temp_dir(), 't');
        $out = tempnam(sys_get_temp_dir(), 't');
        file_put_contents($in, $raw);
        self::assertTrue(openssl_pkcs7_decrypt($in, $out, $annaPem, $annaKey));
        self::assertStringContainsString('multipart/signed', (string) file_get_contents($out));
        @unlink($in);
        @unlink($out);

        // Die eigene Kopie („Gesendet“) bleibt hier lesbar – und die Signatur darin gültig
        $plain = Smime::decrypt($raw, 1);
        self::assertNotNull($plain);
        $p = ParsedMessage::fromRaw($plain);
        self::assertSame('Vertrag – vertraulich', $p->subject);
        self::assertStringContainsString('anbei der Vertrag', (string) $p->html);
        self::assertSame('vertrag.txt', $p->attachments[0]->filename ?? $p->attachments[0]['filename'] ?? null);
        $info = Crypto::analyze($plain, $p);
        self::assertContains($info['status'] ?? null, ['valid', 'untrusted']);

        // nicht verschlüsselte Mails bleiben unberührt
        self::assertNull(Smime::decrypt(self::mail(), 1));
    }

    /** Test-Zertifizierungsstelle: [Zertifikat, Schlüssel, Datei] */
    private static function ca(): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $cfg = tempnam(sys_get_temp_dir(), 'mmccnf');
        file_put_contents($cfg, "[req]\ndistinguished_name=dn\n[dn]\n[ca]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=keyCertSign,cRLSign\n");
        $csr = openssl_csr_new(['commonName' => 'Test-CA', 'organizationName' => 'Test-CA'], $key, ['config' => $cfg, 'digest_alg' => 'sha256']);
        $x509 = openssl_csr_sign($csr, null, $key, 365, ['config' => $cfg, 'x509_extensions' => 'ca', 'digest_alg' => 'sha256']);
        @unlink($cfg);
        openssl_x509_export($x509, $pem);
        $file = tempnam(sys_get_temp_dir(), 'mmcca');
        file_put_contents($file, $pem);
        return [$pem, $key, $file];
    }

    /** Signierte Mail „von“ $from mit dem angegebenen Zertifikat. */
    private static function signedMail(string $from, string $pem, string $key): string
    {
        $in = tempnam(sys_get_temp_dir(), 't');
        $out = tempnam(sys_get_temp_dir(), 't');
        file_put_contents($in, "Content-Type: text/plain; charset=UTF-8\r\n\r\nHallo, hier ist meine Signatur.\r\n");
        openssl_pkcs7_sign($in, $out, $pem, $key, ['From' => $from, 'To' => 'ich@example.org', 'Subject' => 'Signiert'], PKCS7_DETACHED);
        $raw = (string) file_get_contents($out);
        @unlink($in);
        @unlink($out);
        return preg_replace("/\r?\n/", "\r\n", $raw);
    }

    private static function analyze(string $raw, ?string $caFile): ?array
    {
        return Crypto::analyze($raw, ParsedMessage::fromRaw($raw), $caFile);
    }

    public function testForgedSelfSignedCertificateIsOnlyProposedNeverUsed(): void
    {
        $this->setUpDb();
        $ca = self::ca();
        // Annas echtes Zertifikat ist bestätigt
        [$realPem] = self::cert('anna@example.com', 'Anna', $ca);
        Smime::rememberCert($realPem, 'confirmed');
        $realFp = openssl_x509_fingerprint($realPem, 'sha256');

        // Angreifer: gefälschter Absender, selbst ausgestelltes Zertifikat für Annas Adresse
        [$evilPem, $evilKey] = self::cert('anna@example.com', 'Anna');
        $info = self::analyze(self::signedMail('Anna <anna@example.com>', $evilPem, $evilKey), $ca[2]);
        self::assertSame('untrusted', $info['status']);
        self::assertSame(openssl_x509_fingerprint($realPem, 'sha256'), openssl_x509_fingerprint((string) Smime::certFor('anna@example.com'), 'sha256'), 'echtes Zertifikat bleibt');
        $state = Smime::certs();
        self::assertCount(1, $state['candidates']);
        self::assertTrue($state['candidates'][0]['replaces']);
        self::assertSame($realFp, strtolower(str_replace(' ', '', $state['certs'][0]['fingerprint'])));

        // Auch ein von einer Stelle ausgestelltes Zertifikat ersetzt ein bestätigtes nicht ungefragt
        [$caPem2, $caKey2] = self::cert('anna@example.com', 'Anna neu', $ca);
        self::assertSame('valid', self::analyze(self::signedMail('anna@example.com', $caPem2, $caKey2), $ca[2])['status']);
        self::assertSame($realFp, openssl_x509_fingerprint((string) Smime::certFor('anna@example.com'), 'sha256'));
        self::assertCount(2, Smime::certs()['candidates']);

        // Bestätigt der Nutzer den Vorschlag, gilt er – die übrigen Vorschläge für die Adresse verschwinden
        $cand = array_values(array_filter(Smime::certs()['candidates'], static fn ($c) => $c['subject'] === 'Anna neu'))[0];
        Smime::confirmCandidate($cand['id']);
        self::assertSame(openssl_x509_fingerprint($caPem2, 'sha256'), openssl_x509_fingerprint((string) Smime::certFor('anna@example.com'), 'sha256'));
        self::assertSame([], Smime::certs()['candidates']);
        @unlink($ca[2]);
    }

    public function testOnlyCaCertificatesMatchingTheSenderAreTakenAutomatically(): void
    {
        $this->setUpDb();
        $ca = self::ca();
        // passende Absenderadresse, bekannte Stelle → übernommen
        [$pem, $key] = self::cert('bernd@example.com', 'Bernd', $ca);
        self::assertSame('valid', self::analyze(self::signedMail('bernd@example.com', $pem, $key), $ca[2])['status']);
        self::assertNotNull(Smime::certFor('bernd@example.com'));
        self::assertSame('ca', Smime::certs()['certs'][0]['source']);

        // Zertifikat passt nicht zur Absenderadresse → weder übernommen noch vorgeschlagen
        [$pem2, $key2] = self::cert('carla@example.com', 'Carla', $ca);
        self::analyze(self::signedMail('dora@example.com', $pem2, $key2), $ca[2]);
        self::assertNull(Smime::certFor('carla@example.com'));
        self::assertNull(Smime::certFor('dora@example.com'));
        self::assertSame([], Smime::certs()['candidates']);

        // Erneuerung von derselben Stelle ersetzt ein automatisch übernommenes Zertifikat – mit Vermerk
        [$pem3, $key3] = self::cert('bernd@example.com', 'Bernd 2027', $ca);
        self::analyze(self::signedMail('bernd@example.com', $pem3, $key3), $ca[2]);
        self::assertSame(openssl_x509_fingerprint($pem3, 'sha256'), openssl_x509_fingerprint((string) Smime::certFor('bernd@example.com'), 'sha256'));
        self::assertNotNull(Smime::certs()['certs'][0]['changed_at']);

        // Selbst ausgestellt ohne bisheriges Zertifikat → nur Vorschlag, Verschlüsseln geht noch nicht
        [$pem4, $key4] = self::cert('emil@example.com', 'Emil');
        self::analyze(self::signedMail('emil@example.com', $pem4, $key4), $ca[2]);
        self::assertSame(['emil@example.com'], Smime::missingCerts(['emil@example.com']));
        self::assertSame(['emil@example.com'], Smime::pendingFor(['emil@example.com']));
        @unlink($ca[2]);
    }
}
