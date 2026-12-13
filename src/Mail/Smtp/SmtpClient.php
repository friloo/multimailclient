<?php
declare(strict_types=1);

namespace App\Mail\Smtp;

/** Schlanker SMTP-Client (RFC 5321) mit SSL/STARTTLS und AUTH PLAIN/LOGIN. */
final class SmtpClient
{
    /** @var resource|null */
    private $stream = null;
    private array $ext = [];

    public function __construct(
        private string $host,
        private int $port = 465,
        private string $security = 'ssl',
        private string $user = '',
        private string $pass = '',
        private bool $verifyCert = true,
        private int $timeout = 30,
        private string $heloName = 'localhost',
    ) {
    }

    /** Sendet eine fertige Nachricht. $recipients = reine Adressen (To, Cc, Bcc). */
    public function send(string $from, array $recipients, string $data): void
    {
        if (!$recipients) {
            throw new SmtpException('Keine Empfänger angegeben.');
        }
        $this->connect();
        try {
            $this->expect($this->cmd('MAIL FROM:<' . self::addr($from) . '>'), [250], 'Absender abgelehnt');
            foreach ($recipients as $rcpt) {
                $this->expect($this->cmd('RCPT TO:<' . self::addr($rcpt) . '>'), [250, 251], "Empfänger {$rcpt} abgelehnt");
            }
            $this->expect($this->cmd('DATA'), [354], 'DATA abgelehnt');
            $data = preg_replace("/\r?\n/", "\r\n", $data) ?? $data;
            $data = preg_replace('/^\./m', '..', $data) ?? $data; // Dot-Stuffing
            $this->write($data . (str_ends_with($data, "\r\n") ? '' : "\r\n") . ".\r\n");
            $this->expect($this->read(), [250], 'Nachricht vom Server abgelehnt');
            $this->cmd('QUIT');
        } finally {
            $this->close();
        }
    }

    /** Nur Verbindung + Anmeldung prüfen. */
    public function test(): void
    {
        $this->connect();
        try {
            $this->cmd('QUIT');
        } finally {
            $this->close();
        }
    }

    private function connect(): void
    {
        $ctx = stream_context_create(['ssl' => [
            'verify_peer' => $this->verifyCert,
            'verify_peer_name' => $this->verifyCert,
            'allow_self_signed' => !$this->verifyCert,
            'SNI_enabled' => true,
            'peer_name' => $this->host,
        ]]);
        $remote = ($this->security === 'ssl' ? 'ssl://' : 'tcp://') . $this->host . ':' . $this->port;
        $errno = 0;
        $errstr = '';
        $s = @stream_socket_client($remote, $errno, $errstr, $this->timeout, STREAM_CLIENT_CONNECT, $ctx);
        if ($s === false) {
            throw new SmtpException("SMTP-Server {$this->host}:{$this->port} nicht erreichbar: " . ($errstr ?: 'Verbindung fehlgeschlagen'));
        }
        stream_set_timeout($s, $this->timeout);
        $this->stream = $s;
        $this->expect($this->read(), [220], 'Unerwartete Begrüßung');
        $this->ehlo();

        if ($this->security === 'starttls') {
            $this->expect($this->cmd('STARTTLS'), [220], 'STARTTLS abgelehnt');
            if (@stream_socket_enable_crypto($this->stream, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                throw new SmtpException('STARTTLS fehlgeschlagen – Zertifikat ungültig oder TLS nicht unterstützt.');
            }
            $this->ehlo();
        }

        if ($this->user !== '') {
            $this->auth();
        }
    }

    private function ehlo(): void
    {
        [$code, $lines] = $this->cmd('EHLO ' . $this->heloName);
        if ($code !== 250) {
            $this->expect($this->cmd('HELO ' . $this->heloName), [250], 'HELO abgelehnt');
            $this->ext = [];
            return;
        }
        $this->ext = [];
        foreach ($lines as $l) {
            $parts = explode(' ', strtoupper(trim($l)), 2);
            $this->ext[$parts[0]] = $parts[1] ?? '';
        }
    }

    private function auth(): void
    {
        $mechs = explode(' ', $this->ext['AUTH'] ?? 'PLAIN LOGIN');
        if (in_array('PLAIN', $mechs, true)) {
            $res = $this->cmd('AUTH PLAIN ' . base64_encode("\0" . $this->user . "\0" . $this->pass));
            $this->expect($res, [235], 'Anmeldung am SMTP-Server fehlgeschlagen');
            return;
        }
        $this->expect($this->cmd('AUTH LOGIN'), [334], 'AUTH LOGIN abgelehnt');
        $this->expect($this->cmd(base64_encode($this->user)), [334], 'Anmeldung am SMTP-Server fehlgeschlagen');
        $this->expect($this->cmd(base64_encode($this->pass)), [235], 'Anmeldung am SMTP-Server fehlgeschlagen');
    }

    /** @return array{0:int, 1:string[]} */
    private function cmd(string $line): array
    {
        $this->write($line . "\r\n");
        return $this->read();
    }

    /** @return array{0:int, 1:string[]} */
    private function read(): array
    {
        $lines = [];
        $code = 0;
        while (true) {
            $line = fgets($this->stream, 8192);
            if ($line === false) {
                $meta = stream_get_meta_data($this->stream);
                throw new SmtpException(!empty($meta['timed_out']) ? 'Zeitüberschreitung beim SMTP-Server.' : 'Verbindung zum SMTP-Server unterbrochen.');
            }
            $code = (int) substr($line, 0, 3);
            $lines[] = trim(substr($line, 4));
            if (strlen($line) < 4 || $line[3] !== '-') {
                break;
            }
        }
        return [$code, $lines];
    }

    private function expect(array $res, array $codes, string $msg): void
    {
        if (!in_array($res[0], $codes, true)) {
            throw new SmtpException($msg . ': ' . $res[0] . ' ' . implode(' ', $res[1]));
        }
    }

    private function write(string $data): void
    {
        $len = strlen($data);
        $done = 0;
        while ($done < $len) {
            $w = @fwrite($this->stream, substr($data, $done, 65536));
            if ($w === false || $w === 0) {
                throw new SmtpException('Senden an den SMTP-Server fehlgeschlagen.');
            }
            $done += $w;
        }
    }

    private function close(): void
    {
        if ($this->stream) {
            @fclose($this->stream);
            $this->stream = null;
        }
    }

    private static function addr(string $a): string
    {
        $a = trim($a);
        if (preg_match('/[\r\n<>]/', $a)) {
            throw new SmtpException('Ungültige Adresse.');
        }
        return $a;
    }
}
