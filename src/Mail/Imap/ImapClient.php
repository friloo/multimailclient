<?php
declare(strict_types=1);

namespace App\Mail\Imap;

/**
 * Schlanker IMAP4rev1-Client über Sockets (RFC 3501, mit MOVE, UIDPLUS, SPECIAL-USE).
 * Unabhängig von ext-imap, das in neueren PHP-Versionen fehlt.
 */
final class ImapClient
{
    /** @var resource|null */
    private $stream = null;
    private int $tagCounter = 0;
    private array $caps = [];
    private ?string $selected = null;
    private bool $selectedReadOnly = true;
    public array $selectInfo = [];

    public function __construct(
        private string $host,
        private int $port = 993,
        private string $security = 'ssl',
        private bool $verifyCert = true,
        private int $timeout = 30,
    ) {
    }

    public function __destruct()
    {
        if ($this->stream) {
            try {
                $this->logout();
            } catch (\Throwable) {
            }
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
        $remote = ($this->security === 'ssl' ? 'ssl://' : 'tcp://') . $this->host . ':' . $this->port;
        $errno = 0;
        $errstr = '';
        $stream = @stream_socket_client($remote, $errno, $errstr, $this->timeout, STREAM_CLIENT_CONNECT, $ctx);
        if ($stream === false) {
            throw new ImapException("IMAP-Server {$this->host}:{$this->port} nicht erreichbar: " . ($errstr ?: 'Verbindung fehlgeschlagen') . self::tlsHint($errstr));
        }
        stream_set_timeout($stream, $this->timeout);
        $this->stream = $stream;

        $greeting = $this->readLine();
        if (!str_starts_with($greeting, '* OK') && !str_starts_with($greeting, '* PREAUTH')) {
            throw new ImapException('Unerwartete Begrüßung des IMAP-Servers: ' . trim($greeting));
        }
        if (preg_match('/\[CAPABILITY ([^\]]+)\]/i', $greeting, $m)) {
            $this->caps = array_map('strtoupper', explode(' ', $m[1]));
        }

        if ($this->security === 'starttls') {
            $this->command('STARTTLS');
            $ok = @stream_socket_enable_crypto($this->stream, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            if ($ok !== true) {
                throw new ImapException('STARTTLS fehlgeschlagen – Zertifikat ungültig oder TLS nicht unterstützt.');
            }
            $this->caps = [];
        }
    }

    private static function tlsHint(string $err): string
    {
        return stripos($err, 'certificate') !== false || stripos($err, 'SSL') !== false
            ? ' (Zertifikatsprüfung fehlgeschlagen? Ggf. in den Kontoeinstellungen „Zertifikat prüfen“ deaktivieren.)'
            : '';
    }

    public function login(string $user, string $pass): void
    {
        if (!$this->caps) {
            $this->capability();
        }
        if (in_array('LOGINDISABLED', $this->caps, true) || in_array('AUTH=PLAIN', $this->caps, true) && !$this->isSafeQuoted($user . $pass)) {
            $this->authenticatePlain($user, $pass);
        } else {
            try {
                $this->command('LOGIN ' . $this->quote($user) . ' ' . $this->quote($pass), 'login');
            } catch (ImapException $e) {
                throw new ImapException('Anmeldung am IMAP-Server fehlgeschlagen: ' . $e->getMessage());
            }
        }
        $this->caps = [];
        $this->capability();
    }

    private function authenticatePlain(string $user, string $pass): void
    {
        $tag = $this->nextTag();
        $this->write($tag . " AUTHENTICATE PLAIN\r\n");
        $line = $this->readLine();
        if (!str_starts_with($line, '+')) {
            throw new ImapException('Anmeldung am IMAP-Server fehlgeschlagen: ' . trim($line));
        }
        $this->write(base64_encode("\0" . $user . "\0" . $pass) . "\r\n");
        $this->readTagged($tag, 'login');
    }

    public function capability(): array
    {
        $res = $this->command('CAPABILITY');
        foreach ($res['untagged'] as $line) {
            if (preg_match('/^\* CAPABILITY (.+)$/i', rtrim($line), $m)) {
                $this->caps = array_map('strtoupper', explode(' ', $m[1]));
            }
        }
        return $this->caps;
    }

    public function hasCapability(string $cap): bool
    {
        return in_array(strtoupper($cap), $this->caps, true);
    }

    /** @return array<int, array{path: string, delimiter: ?string, flags: string[]}> */
    public function listFolders(): array
    {
        $cmd = $this->hasCapability('SPECIAL-USE') ? 'LIST "" "*" RETURN (SPECIAL-USE)' : 'LIST "" "*"';
        try {
            $res = $this->command($cmd);
        } catch (ImapException) {
            $res = $this->command('LIST "" "*"');
        }
        $out = [];
        foreach ($res['untagged'] as $line) {
            $t = ImapParser::parse($line);
            if (count($t) < 5 || strtoupper((string) $t[1]) !== 'LIST') {
                continue;
            }
            $flags = is_array($t[2]) ? array_map(static fn ($f) => strtolower((string) $f), $t[2]) : [];
            $out[] = ['path' => (string) $t[4], 'delimiter' => $t[3], 'flags' => $flags];
        }
        return $out;
    }

    /** @return array{messages:int, unseen:int, uidnext:int, uidvalidity:int} */
    public function status(string $path): array
    {
        $res = $this->command('STATUS ' . $this->quote($path) . ' (MESSAGES UNSEEN UIDNEXT UIDVALIDITY)');
        $out = ['messages' => 0, 'unseen' => 0, 'uidnext' => 0, 'uidvalidity' => 0];
        foreach ($res['untagged'] as $line) {
            $t = ImapParser::parse($line);
            if (strtoupper((string) ($t[1] ?? '')) !== 'STATUS') {
                continue;
            }
            $list = end($t);
            if (is_array($list)) {
                for ($i = 0; $i + 1 < count($list); $i += 2) {
                    $out[strtolower((string) $list[$i])] = (int) $list[$i + 1];
                }
            }
        }
        return $out;
    }

    public function select(string $path, bool $readOnly = false): array
    {
        if ($this->selected === $path && (!$this->selectedReadOnly || $readOnly)) {
            return $this->selectInfo;
        }
        $res = $this->command(($readOnly ? 'EXAMINE ' : 'SELECT ') . $this->quote($path));
        $info = ['exists' => 0, 'uidvalidity' => 0, 'uidnext' => 0];
        foreach ($res['untagged'] as $line) {
            if (preg_match('/^\* (\d+) EXISTS/i', $line, $m)) {
                $info['exists'] = (int) $m[1];
            } elseif (preg_match('/\[UIDVALIDITY (\d+)\]/i', $line, $m)) {
                $info['uidvalidity'] = (int) $m[1];
            } elseif (preg_match('/\[UIDNEXT (\d+)\]/i', $line, $m)) {
                $info['uidnext'] = (int) $m[1];
            }
        }
        $this->selected = $path;
        $this->selectedReadOnly = $readOnly;
        return $this->selectInfo = $info;
    }

    /** @return int[] */
    public function uidSearch(string $criteria = 'ALL'): array
    {
        $res = $this->command('UID SEARCH ' . $criteria);
        $uids = [];
        foreach ($res['untagged'] as $line) {
            if (preg_match('/^\* SEARCH\s*(.*)$/i', rtrim($line), $m)) {
                foreach (preg_split('/\s+/', trim($m[1])) ?: [] as $n) {
                    if ($n !== '' && ctype_digit($n)) {
                        $uids[] = (int) $n;
                    }
                }
            }
        }
        return $uids;
    }

    /**
     * @return array<int, array<string, mixed>> uid => Felder (UID, FLAGS, RFC822.SIZE, INTERNALDATE, HEADER, TEXT, BODY, BODYSTRUCTURE)
     */
    public function uidFetch(string $set, string $items): array
    {
        $res = $this->command('UID FETCH ' . $set . ' ' . $items);
        $out = [];
        foreach ($res['untagged'] as $line) {
            if (!preg_match('/^\* \d+ FETCH /i', $line)) {
                continue;
            }
            $t = ImapParser::parse($line);
            $list = $t[3] ?? null;
            if (!is_array($list)) {
                continue;
            }
            $fields = [];
            for ($i = 0; $i + 1 < count($list); $i += 2) {
                $key = strtoupper((string) $list[$i]);
                $val = $list[$i + 1];
                if (str_starts_with($key, 'BODY[')) {
                    if (str_contains($key, 'HEADER')) {
                        $key = 'HEADER';
                    } elseif (str_starts_with($key, 'BODY[TEXT]')) {
                        $key = 'TEXT';
                    } elseif (str_starts_with($key, 'BODY[]')) {
                        $key = 'BODY';
                    }
                }
                $fields[$key] = $val;
            }
            if (isset($fields['UID'])) {
                $out[(int) $fields['UID']] = $fields;
            }
        }
        return $out;
    }

    public function uidStore(string $set, string $mode, array $flags): void
    {
        if ($set === '') {
            return;
        }
        $this->command('UID STORE ' . $set . ' ' . $mode . ' (' . implode(' ', $flags) . ')');
    }

    public function uidMove(string $set, string $target): void
    {
        if ($set === '') {
            return;
        }
        if ($this->hasCapability('MOVE')) {
            $this->command('UID MOVE ' . $set . ' ' . $this->quote($target));
            return;
        }
        $this->command('UID COPY ' . $set . ' ' . $this->quote($target));
        $this->uidStore($set, '+FLAGS.SILENT', ['\\Deleted']);
        $this->expunge($set);
    }

    public function uidCopy(string $set, string $target): void
    {
        $this->command('UID COPY ' . $set . ' ' . $this->quote($target));
    }

    public function expunge(?string $uidSet = null): void
    {
        if ($uidSet !== null && $this->hasCapability('UIDPLUS')) {
            $this->command('UID EXPUNGE ' . $uidSet);
        } else {
            $this->command('EXPUNGE');
        }
    }

    public function append(string $path, string $message, array $flags = [], ?string $internalDate = null): void
    {
        $message = preg_replace("/\r?\n/", "\r\n", $message) ?? $message;
        $tag = $this->nextTag();
        $flagStr = $flags ? ' (' . implode(' ', $flags) . ')' : '';
        $dateStr = ($internalDate !== null && preg_match('/^[0-9 ]\d-[A-Za-z]{3}-\d{4} \d\d:\d\d:\d\d [+-]\d{4}$/', $internalDate)) ? ' "' . $internalDate . '"' : '';
        $this->write($tag . ' APPEND ' . $this->quote($path) . $flagStr . $dateStr . ' {' . strlen($message) . "}\r\n");
        $line = $this->readLine();
        if (!str_starts_with($line, '+')) {
            throw new ImapException('Ablegen der Nachricht abgelehnt: ' . trim($line));
        }
        $this->write($message . "\r\n");
        $this->readTagged($tag);
    }

    public function create(string $path): void
    {
        $this->command('CREATE ' . $this->quote($path));
        try {
            $this->command('SUBSCRIBE ' . $this->quote($path));
        } catch (ImapException) {
        }
    }

    public function rename(string $from, string $to): void
    {
        $this->command('RENAME ' . $this->quote($from) . ' ' . $this->quote($to));
    }

    public function deleteFolder(string $path): void
    {
        if ($this->selected === $path) {
            $this->command('CLOSE');
            $this->selected = null;
        }
        $this->command('DELETE ' . $this->quote($path));
    }

    public function noop(): void
    {
        $this->command('NOOP');
    }

    public function logout(): void
    {
        if (!$this->stream) {
            return;
        }
        try {
            $this->write($this->nextTag() . " LOGOUT\r\n");
        } catch (\Throwable) {
        }
        @fclose($this->stream);
        $this->stream = null;
        $this->selected = null;
    }

    /** UID-Liste kompakt als IMAP-Set ("1:5,7,9:12"). */
    public static function uidSet(array $uids): string
    {
        $uids = array_values(array_unique(array_map('intval', $uids)));
        sort($uids);
        $out = [];
        $start = $prev = null;
        foreach ($uids as $u) {
            if ($start === null) {
                $start = $prev = $u;
                continue;
            }
            if ($u === $prev + 1) {
                $prev = $u;
                continue;
            }
            $out[] = $start === $prev ? (string) $start : "{$start}:{$prev}";
            $start = $prev = $u;
        }
        if ($start !== null) {
            $out[] = $start === $prev ? (string) $start : "{$start}:{$prev}";
        }
        return implode(',', $out);
    }

    public static function decodeName(string $path): string
    {
        try {
            $s = mb_convert_encoding($path, 'UTF-8', 'UTF7-IMAP');
            return is_string($s) && $s !== '' ? $s : $path;
        } catch (\Throwable) {
            return $path;
        }
    }

    public static function encodeName(string $name): string
    {
        return (string) mb_convert_encoding($name, 'UTF7-IMAP', 'UTF-8');
    }

    // ---------------------------------------------------------------- intern

    /** @return array{status: string, text: string, untagged: string[]} */
    public function command(string $cmd, string $context = ''): array
    {
        $tag = $this->nextTag();
        $this->write($tag . ' ' . $cmd . "\r\n");
        return $this->readTagged($tag, $context);
    }

    private function readTagged(string $tag, string $context = ''): array
    {
        $untagged = [];
        while (true) {
            $line = $this->readLogicalLine();
            if (str_starts_with($line, $tag . ' ')) {
                $rest = substr($line, strlen($tag) + 1);
                $status = strtoupper(strtok($rest, ' ') ?: '');
                $text = trim((string) substr($rest, strlen($status)));
                if ($status !== 'OK') {
                    $msg = $context === 'login' ? $text : "{$status} {$text}";
                    throw new ImapException(trim($msg));
                }
                return ['status' => $status, 'text' => $text, 'untagged' => $untagged];
            }
            if (str_starts_with($line, '* BYE') && $context !== 'logout') {
                $untagged[] = $line;
                continue;
            }
            $untagged[] = $line;
        }
    }

    /** Eine Antwortzeile inklusive eingebetteter Literale. */
    private function readLogicalLine(): string
    {
        $line = $this->readLine();
        while (preg_match('/\{(\d+)\+?\}\r\n$/', $line, $m)) {
            $line .= $this->readBytes((int) $m[1]);
            $line .= $this->readLine();
        }
        return $line;
    }

    private function readLine(): string
    {
        if (!$this->stream) {
            throw new ImapException('Keine Verbindung zum IMAP-Server.');
        }
        $line = '';
        while (!str_ends_with($line, "\n")) {
            $chunk = fgets($this->stream, 65536);
            if ($chunk === false) {
                $meta = stream_get_meta_data($this->stream);
                throw new ImapException(!empty($meta['timed_out']) ? 'Zeitüberschreitung beim IMAP-Server.' : 'Verbindung zum IMAP-Server unterbrochen.');
            }
            $line .= $chunk;
        }
        return $line;
    }

    private function readBytes(int $n): string
    {
        $buf = '';
        while (strlen($buf) < $n) {
            $chunk = fread($this->stream, min(65536, $n - strlen($buf)));
            if ($chunk === false || ($chunk === '' && feof($this->stream))) {
                throw new ImapException('Verbindung zum IMAP-Server unterbrochen.');
            }
            if ($chunk === '') {
                $meta = stream_get_meta_data($this->stream);
                if (!empty($meta['timed_out'])) {
                    throw new ImapException('Zeitüberschreitung beim IMAP-Server.');
                }
            }
            $buf .= $chunk;
        }
        return $buf;
    }

    private function write(string $data): void
    {
        if (!$this->stream) {
            throw new ImapException('Keine Verbindung zum IMAP-Server.');
        }
        $len = strlen($data);
        $written = 0;
        while ($written < $len) {
            $w = @fwrite($this->stream, substr($data, $written, 65536));
            if ($w === false || $w === 0) {
                throw new ImapException('Senden an den IMAP-Server fehlgeschlagen.');
            }
            $written += $w;
        }
    }

    private function nextTag(): string
    {
        return 'M' . str_pad((string) ++$this->tagCounter, 4, '0', STR_PAD_LEFT);
    }

    private function isSafeQuoted(string $s): bool
    {
        return !preg_match('/[\x00-\x1f\x7f-\xff]/', $s);
    }

    /** Als IMAP quoted string (oder Literal bei Sonderzeichen) kodieren. */
    public function quote(string $s): string
    {
        if (!$this->isSafeQuoted($s)) {
            // 8-Bit/Steuerzeichen: Literal mit LITERAL+ falls verfügbar, sonst synchron
            if ($this->hasCapability('LITERAL+') || $this->hasCapability('LITERAL-')) {
                return '{' . strlen($s) . "+}\r\n" . $s;
            }
            return self::syncLiteralMarker($s);
        }
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $s) . '"';
    }

    private static function syncLiteralMarker(string $s): string
    {
        // Ohne LITERAL+ bleibt nur ein quoted string mit 8-Bit-Inhalt (von den meisten Servern akzeptiert)
        return '"' . str_replace(['\\', '"', "\r", "\n"], ['\\\\', '\\"', '', ''], $s) . '"';
    }
}
