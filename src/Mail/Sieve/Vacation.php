<?php
declare(strict_types=1);

namespace App\Mail\Sieve;

use App\Core\Audit;
use App\Mail\Accounts;

/**
 * Abwesenheitsnotiz als Sieve-Skript auf dem Mailserver – antwortet auch, wenn dieses Programm nicht läuft.
 *
 * Ein Postfach hat genau ein aktives Skript. Ist schon eins aktiv (z. B. Filter des Hosters), bindet unser Skript
 * es per „include“ ein und merkt sich den Namen; beim Ausschalten wird es wieder aktiviert.
 */
final class Vacation
{
    public const SCRIPT = 'multimail-abwesenheit';

    public static function client(array $account): ManageSieve
    {
        $c = new ManageSieve(
            (string) $account['imap_host'],
            4190,
            $account['imap_security'] !== 'none',
            (bool) $account['verify_cert'],
        );
        $c->connect();
        $c->login((string) $account['imap_user'], Accounts::imapPassword($account));
        return $c;
    }

    /** Aktueller Stand: {available, enabled, config, other_active} */
    public static function get(array $account): array
    {
        $c = self::client($account);
        $ext = $c->extensions();
        if (!in_array('vacation', $ext, true)) {
            throw new SieveException('Der Mailserver unterstützt keine Abwesenheitsnotiz (Sieve-Erweiterung „vacation“ fehlt).');
        }
        $scripts = $c->listScripts();
        $ours = null;
        $otherActive = null;
        foreach ($scripts as $s) {
            if ($s['name'] === self::SCRIPT) {
                $ours = $s;
            } elseif ($s['active']) {
                $otherActive = $s['name'];
            }
        }
        $config = null;
        if ($ours !== null) {
            $src = (string) $c->getScript(self::SCRIPT);
            if (preg_match('/^# mmc-config: (.+)$/m', $src, $m)) {
                $config = json_decode(base64_decode($m[1]), true) ?: null;
            }
        }
        return [
            'available' => true,
            'enabled' => $ours !== null && $ours['active'],
            'config' => $config,
            'other_active' => $otherActive,
            'can_include' => in_array('include', $ext, true),
        ];
    }

    /**
     * Einschalten/aktualisieren.
     * $in: subject, text, from (Datum Y-m-d, optional), until (optional), days (1–30), addresses (eigene Adressen/Aliase)
     */
    public static function enable(array $account, array $in, string $actor): array
    {
        $cfg = self::normalize($account, $in);
        $c = self::client($account);
        $ext = $c->extensions();
        if (!in_array('vacation', $ext, true)) {
            throw new SieveException('Der Mailserver unterstützt keine Abwesenheitsnotiz (Sieve-Erweiterung „vacation“ fehlt).');
        }
        if (($cfg['from'] || $cfg['until']) && !in_array('date', $ext, true)) {
            throw new SieveException('Der Mailserver kann keinen Zeitraum auswerten (Sieve-Erweiterung „date“ fehlt). Bitte ohne Zeitraum speichern und später von Hand ausschalten.');
        }
        $previous = null;
        foreach ($c->listScripts() as $s) {
            if ($s['active'] && $s['name'] !== self::SCRIPT) {
                $previous = $s['name'];
            }
        }
        // Schon aktiv: den gemerkten Vorgänger aus unserem bisherigen Skript übernehmen
        if ($previous === null && ($old = $c->getScript(self::SCRIPT)) !== null && preg_match('/^# mmc-previous: (.+)$/m', $old, $m)) {
            $previous = base64_decode($m[1]) ?: null;
        }
        if ($previous !== null && !in_array('include', $ext, true)) {
            throw new SieveException("Auf dem Server ist bereits das Filter-Skript „{$previous}“ aktiv, und der Server kann Skripte nicht verketten. Die Abwesenheitsnotiz würde es ersetzen – bitte beim Hoster einrichten.");
        }
        $script = self::build($cfg, $previous);
        $c->putScript(self::SCRIPT, $script);
        $c->setActive(self::SCRIPT);
        Audit::log('vacation.enabled', ['account' => $account['email'], 'from' => $cfg['from'], 'until' => $cfg['until']], $actor);
        return self::get($account);
    }

    public static function disable(array $account, string $actor): array
    {
        $c = self::client($account);
        $old = $c->getScript(self::SCRIPT);
        if ($old !== null) {
            $previous = preg_match('/^# mmc-previous: (.+)$/m', $old, $m) ? (base64_decode($m[1]) ?: null) : null;
            $active = false;
            foreach ($c->listScripts() as $s) {
                if ($s['name'] === self::SCRIPT && $s['active']) {
                    $active = true;
                }
            }
            if ($active) {
                $c->setActive($previous ?? '');
            }
            // Skript behalten (Text für das nächste Mal), nur deaktiviert
        }
        Audit::log('vacation.disabled', ['account' => $account['email']], $actor);
        return self::get($account);
    }

    public static function normalize(array $account, array $in): array
    {
        $subject = trim(mb_substr((string) ($in['subject'] ?? ''), 0, 200));
        $text = trim(str_replace("\r\n", "\n", mb_substr((string) ($in['text'] ?? ''), 0, 10000)));
        if ($text === '') {
            throw new \InvalidArgumentException('Bitte einen Abwesenheitstext eingeben.');
        }
        $date = static function ($v): ?string {
            $v = trim((string) $v);
            if ($v === '') {
                return null;
            }
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
                throw new \InvalidArgumentException('Ungültiges Datum.');
            }
            return $v;
        };
        $from = $date($in['from'] ?? '');
        $until = $date($in['until'] ?? '');
        if ($from && $until && $from > $until) {
            throw new \InvalidArgumentException('Das Ende liegt vor dem Beginn.');
        }
        $own = [strtolower((string) $account['email'])];
        foreach (Accounts::aliases($account) as $al) {
            $own[] = strtolower($al['email']);
        }
        return [
            'subject' => $subject !== '' ? $subject : 'Abwesenheitsnotiz',
            'text' => $text,
            'from' => $from,
            'until' => $until,
            'days' => max(1, min(30, (int) ($in['days'] ?? 1))),
            'addresses' => array_values(array_unique($own)),
        ];
    }

    /** Sieve-Skript erzeugen (RFC 5228/5230/5260). */
    public static function build(array $cfg, ?string $previous): string
    {
        $q = static fn (string $s) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $s) . '"';
        $req = ['vacation'];
        $conds = [];
        if ($cfg['from'] || $cfg['until']) {
            array_push($req, 'date', 'relational');
            if ($cfg['from']) {
                $conds[] = 'currentdate :value "ge" "date" ' . $q($cfg['from']);
            }
            if ($cfg['until']) {
                $conds[] = 'currentdate :value "le" "date" ' . $q($cfg['until']);
            }
        }
        if ($previous !== null) {
            $req[] = 'include';
        }
        $lines = [
            '# Abwesenheitsnotiz – erstellt von MultiMailClient. Änderungen bitte dort vornehmen.',
            '# mmc-config: ' . base64_encode(json_encode(['subject' => $cfg['subject'], 'text' => $cfg['text'], 'from' => $cfg['from'], 'until' => $cfg['until'], 'days' => $cfg['days']], JSON_UNESCAPED_UNICODE)),
        ];
        if ($previous !== null) {
            $lines[] = '# mmc-previous: ' . base64_encode($previous);
        }
        $lines[] = 'require [' . implode(', ', array_map($q, $req)) . '];';
        $vac = 'vacation :days ' . $cfg['days'] . ' :subject ' . $q($cfg['subject'])
            . ' :addresses [' . implode(', ', array_map($q, $cfg['addresses'])) . '] ' . $q($cfg['text']) . ';';
        if ($conds) {
            $lines[] = (count($conds) > 1 ? 'if allof(' . implode(', ', $conds) . ')' : 'if ' . $conds[0]) . ' {';
            $lines[] = '  ' . $vac;
            $lines[] = '}';
        } else {
            $lines[] = $vac;
        }
        if ($previous !== null) {
            $lines[] = 'include :personal ' . $q($previous) . ';';
        }
        return implode("\r\n", $lines) . "\r\n";
    }
}
