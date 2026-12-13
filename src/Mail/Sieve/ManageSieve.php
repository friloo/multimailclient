<?php
declare(strict_types=1);

namespace App\Mail\Sieve;

/**
 * Minimaler ManageSieve-Client (RFC 5804): anmelden, Skripte auflisten, lesen, speichern, aktivieren.
 * Port 4190, STARTTLS wenn angeboten (Pflicht, sofern das Konto nicht ausdrücklich unverschlüsselt ist).
 */
final class ManageSieve
{
    /** @var resource|null */
    private $stream = null;
    private array $caps = [];

    public function __construct(
        private string $host,
        private int $port = 4190,
        private bool $requireTls = true,
        private bool $verifyCert = true,
        private int $timeout = 15,
    ) {
    }

    public function __destruct()
    {
        if (is_resource($this->stream)) {
            try {
                $this->write("LOGOUT\r\n");
            } catch (\Throwable) {
            }
            @fclose($this->stream);
        }
    }

    public function connect(): void
    {
        $ctx = stream_context_create(['ssl' => [
            'verify_peer' => $this->verifyCert,
            'verify_peer_name' => $this->verifyCert,
            'allow_self_signed' => !$this->verifyCert,
            'SNI_enabled' => true,
            'peer_name' => $this->host,
        ]]);
        $errno = 0;
        $errstr = '';
        $s = @stream_socket_client('tcp://' . $this->host . ':' . $this->port, $errno, $errstr, $this->timeout, STREAM_CLIENT_CONNECT, $ctx);
        if ($s === false) {
            throw new SieveException("Der Server {$this->host} bietet keine Abwesenheitsnotiz über ManageSieve an (Port {$this->port} nicht erreichbar: " . ($errstr ?: 'Verbindung fehlgeschlagen') . ').');
        }
        stream_set_timeout($s, $this->timeout);
        $this->stream = $s;
        $this->caps = $this->readCapabilities();
        if (isset($this->caps['STARTTLS'])) {
            $this->write("STARTTLS\r\n");
            $this->expectOk();
            if (@stream_socket_enable_crypto($this->stream, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                throw new SieveException('STARTTLS für ManageSieve fehlgeschlagen – Zertifikat ungültig?');
            }
            $this->caps = $this->readCapabilities(); // nach STARTTLS sendet der Server sie erneut
        } elseif ($this->requireTls) {
            throw new SieveException('Der ManageSieve-Dienst bietet keine Verschlüsselung an – das Passwort wird nicht unverschlüsselt gesendet.');
        }
    }

    public function login(string $user, string $pass): void
    {
        $sasl = strtoupper((string) ($this->caps['SASL'] ?? ''));
        if ($sasl !== '' && !in_array('PLAIN', preg_split('/\s+/', $sasl), true)) {
            throw new SieveException('Der ManageSieve-Dienst unterstützt keine Anmeldung per Passwort (SASL PLAIN).');
        }
        $this->write('AUTHENTICATE "PLAIN" ' . self::quote(base64_encode("\0" . $user . "\0" . $pass)) . "\r\n");
        $this->expectOk('Anmeldung bei ManageSieve fehlgeschlagen');
    }

    /** Erweiterungen laut Server, z. B. ["vacation", "include", "date"]. */
    public function extensions(): array
    {
        return array_values(array_filter(preg_split('/\s+/', strtolower((string) ($this->caps['SIEVE'] ?? '')))));
    }

    /** @return array<int, array{name: string, active: bool}> */
    public function listScripts(): array
    {
        $this->write("LISTSCRIPTS\r\n");
        $out = [];
        foreach ($this->readUntilStatus() as $line) {
            if (preg_match('/^"((?:[^"\\\\]|\\\\.)*)"(\s+ACTIVE)?/i', $line, $m)) {
                $out[] = ['name' => stripcslashes($m[1]), 'active' => !empty($m[2])];
            }
        }
        return $out;
    }

    public function getScript(string $name): ?string
    {
        $this->write('GETSCRIPT ' . self::quote($name) . "\r\n");
        $first = $this->readLine();
        if (preg_match('/^\{(\d+)\}$/', rtrim($first), $m)) {
            $data = $this->readBytes((int) $m[1]);
            $this->readLine(); // CRLF nach dem Literal
            $this->expectOk();
            return $data;
        }
        if (stripos($first, 'NO') === 0) {
            return null;
        }
        throw new SieveException('Unerwartete Antwort: ' . trim($first));
    }

    public function putScript(string $name, string $script): void
    {
        $this->write('PUTSCRIPT ' . self::quote($name) . ' {' . strlen($script) . "+}\r\n" . $script . "\r\n");
        $this->expectOk('Skript wurde vom Server abgelehnt');
    }

    /** Aktiviert ein Skript; '' deaktiviert alle. */
    public function setActive(string $name): void
    {
        $this->write('SETACTIVE ' . self::quote($name) . "\r\n");
        $this->expectOk('Aktivieren fehlgeschlagen');
    }

    public function deleteScript(string $name): void
    {
        $this->write('DELETESCRIPT ' . self::quote($name) . "\r\n");
        $this->expectOk('Löschen fehlgeschlagen');
    }

    // ---- intern

    private function readCapabilities(): array
    {
        $caps = [];
        foreach ($this->readUntilStatus() as $line) {
            if (preg_match('/^"([^"]+)"(?:\s+"((?:[^"\\\\]|\\\\.)*)")?/', $line, $m)) {
                $caps[strtoupper($m[1])] = $m[2] ?? '';
            }
        }
        return $caps;
    }

    /** Liest Zeilen bis OK/NO/BYE. Bei NO/BYE: Ausnahme. */
    private function readUntilStatus(string $context = ''): array
    {
        $lines = [];
        for ($i = 0; $i < 10000; $i++) {
            $line = rtrim($this->readLine(), "\r\n");
            if (preg_match('/^(OK|NO|BYE)\b(.*)$/i', $line, $m)) {
                if (strtoupper($m[1]) !== 'OK') {
                    throw new SieveException(($context !== '' ? $context . ': ' : '') . self::humanReason($m[2]));
                }
                return $lines;
            }
            // Literal in einer Antwortzeile (selten, z. B. lange Fehlermeldungen)
            if (preg_match('/\{(\d+)\}$/', $line, $lm)) {
                $line .= $this->readBytes((int) $lm[1]);
            }
            $lines[] = $line;
        }
        throw new SieveException('ManageSieve-Antwort zu lang.');
    }

    private function expectOk(string $context = ''): void
    {
        $this->readUntilStatus($context);
    }

    private static function humanReason(string $rest): string
    {
        $rest = trim($rest);
        if (preg_match('/"((?:[^"\\\\]|\\\\.)*)"/', $rest, $m)) {
            return stripcslashes($m[1]);
        }
        if (preg_match('/\{(\d+)\}\s*(.*)$/s', $rest, $m)) {
            return trim($m[2]);
        }
        return $rest !== '' ? $rest : 'abgelehnt';
    }

    private function readLine(): string
    {
        $line = fgets($this->stream, 65536);
        if ($line === false) {
            throw new SieveException('Verbindung zum ManageSieve-Dienst unterbrochen.');
        }
        return $line;
    }

    private function readBytes(int $n): string
    {
        $buf = '';
        while (strlen($buf) < $n) {
            $chunk = fread($this->stream, $n - strlen($buf));
            if ($chunk === false || $chunk === '') {
                throw new SieveException('Verbindung zum ManageSieve-Dienst unterbrochen.');
            }
            $buf .= $chunk;
        }
        return $buf;
    }

    private function write(string $data): void
    {
        if (@fwrite($this->stream, $data) === false) {
            throw new SieveException('Senden an den ManageSieve-Dienst fehlgeschlagen.');
        }
    }

    public static function quote(string $s): string
    {
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $s) . '"';
    }
}
