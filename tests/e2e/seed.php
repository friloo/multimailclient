<?php
/**
 * Nach der Installation: Testkonto anlegen, Testmails ins IMAP-Postfach legen (Posteingang und ein eigener Ordner)
 * und einmal abgleichen. Nur CLI.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require __DIR__ . '/env.php';

use App\Mail\Accounts;
use App\Mail\Imap\ImapClient;
use App\Mail\Sync;

$host = getenv('E2E_IMAP_HOST') ?: '127.0.0.1';
$user = getenv('E2E_MAIL_USER') ?: 'e2e@test.example';
$pass = getenv('E2E_MAIL_PASS') ?: 'e2e-pass';

$imap = new ImapClient($host, (int) (getenv('E2E_IMAP_PORT') ?: 143), 'none', false, 10);
$imap->connect();
$imap->login($user, $pass);
$paths = array_column($imap->listFolders(), 'path');
foreach (['Sent', 'Drafts', 'Trash', 'E2E-Projekte', 'E2E-Newsletter'] as $f) {
    if (!in_array($f, $paths, true)) {
        $imap->create($f);
    }
}
$mail = static function (string $from, string $subject, string $body, int $minutesAgo) use ($user): string {
    return "From: {$from}\r\nTo: {$user}\r\nSubject: {$subject}\r\n"
        . 'Date: ' . gmdate('D, d M Y H:i:s', time() - $minutesAgo * 60) . " +0000\r\n"
        . 'Message-ID: <' . bin2hex(random_bytes(8)) . "@e2e.test>\r\nMIME-Version: 1.0\r\n"
        . "Content-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n{$body}\r\n";
};
// Eingangsdatum passend zum Date-Kopf, damit die Reihenfolge der Ansichten stimmt
$put = static function (string $folder, string $from, string $subject, string $body, int $minutesAgo, array $flags = []) use ($imap, $mail): void {
    $imap->append($folder, $mail($from, $subject, $body, $minutesAgo), $flags, gmdate('d-M-Y H:i:s', time() - $minutesAgo * 60) . ' +0000');
};
$put('INBOX', 'Anna Beispiel <anna@kunde.example>', 'Angebot Gartenbau', "Hallo,\r\n\r\nanbei das Angebot.\r\n\r\nGrüße\r\nAnna", 30);
$put('INBOX', 'Bernd Muster <bernd@lieferant.example>', 'Lieferung Dienstag', 'Die Lieferung kommt am Dienstag.', 20);
$put('INBOX', 'Clara <clara@freunde.example>', 'Grillen am Samstag?', 'Hast du Zeit?', 10);
$put('INBOX', 'Shop <noreply@shop.example>', 'Ihre Bestellung ist unterwegs', 'Automatische Versandmeldung.', 40, ['\\Seen']);
$put('E2E-Projekte', 'Dora Planer <dora@projekt.example>', 'Projektplan Q1', 'Der Plan steht.', 60, ['\\Seen']);
$put('E2E-Projekte', 'Emil <emil@projekt.example>', 'Rückfragen Projektplan', 'Zwei Fragen …', 50);
// Newsletter-Sammlung für die Darstellungstests (tests/e2e/newsletters/*.html), gelesen in eigenem Ordner
foreach (glob(__DIR__ . '/newsletters/*.html') ?: [] as $i => $file) {
    $name = basename($file, '.html');
    $raw = "From: Newsletter <news@newsletter.example>\r\nTo: {$user}\r\nSubject: Darstellung {$name}\r\n"
        . 'Date: ' . gmdate('D, d M Y H:i:s', time() - (90 + $i) * 60) . " +0000\r\n"
        . 'Message-ID: <nl-' . $name . "@e2e.test>\r\nMIME-Version: 1.0\r\n"
        . "Content-Type: text/html; charset=utf-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode((string) file_get_contents($file)));
    $imap->append('E2E-Newsletter', $raw, ['\\Seen'], gmdate('d-M-Y H:i:s', time() - (90 + $i) * 60) . ' +0000');
}
$imap->logout();

$id = Accounts::create([
    'name' => 'Test', 'email' => $user, 'display_name' => 'E2E Test', 'color' => '#0891b2',
    'imap_host' => $host, 'imap_port' => (int) (getenv('E2E_IMAP_PORT') ?: 143), 'imap_security' => 'none', 'imap_user' => $user, 'imap_pass' => $pass,
    'smtp_host' => getenv('E2E_SMTP_HOST') ?: '127.0.0.1', 'smtp_port' => (int) (getenv('E2E_SMTP_PORT') ?: 2525), 'smtp_security' => 'none',
    'smtp_user' => getenv('E2E_SMTP_USER') ?: '', 'smtp_pass' => getenv('E2E_SMTP_PASS') ?: '',
    'verify_cert' => false, 'save_sent' => true, 'enabled' => true,
]);
$res = (new Sync())->syncAccount(Accounts::find($id) ?? Accounts::all()[0], microtime(true) + 60, null, true);
echo json_encode(['account' => $id, 'sync' => $res]), "\n";
