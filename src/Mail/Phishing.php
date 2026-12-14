<?php
declare(strict_types=1);

namespace App\Mail;

use App\Core\Database;
use App\Mail\Mime\ParsedMessage;

/**
 * Warnhinweise gegen Phishing – bewusst zurückhaltend, damit echte Warnungen auffallen:
 * fehlgeschlagene Absenderprüfung (DMARC/SPF/DKIM), Adressen im Anzeigenamen, Doppelgänger-Domains,
 * Punycode-Domains und Links, deren sichtbarer Text auf eine andere Domain zeigt als das Ziel.
 */
final class Phishing
{
    /**
     * @param array $msg Datenbankzeile (folder_role, account_id …)
     * @return list<array{level: string, title: string, text: string}>
     */
    public static function analyze(ParsedMessage $p, array $msg, ?array $knownDomains = null): array
    {
        $role = $msg['folder_role'] ?? null;
        if (in_array($role, ['sent', 'drafts'], true)) {
            return [];
        }
        $from = strtolower((string) ($p->from['email'] ?? ''));
        $fromDomain = self::domainOf($from);
        if ($from === '' || isset(Sync::ownAddresses()[$from])) {
            return [];
        }
        $out = [];

        // 1) Absenderprüfung des eigenen Mailservers (oberster Authentication-Results-Kopf)
        $auth = self::authResults($p->root->headerAll('authentication-results'));
        if ($auth['dmarc'] === 'fail') {
            $out[] = ['level' => 'danger', 'title' => 'Absender nicht bestätigt',
                'text' => "Die Domain {$fromDomain} hat diese Nachricht nicht bestätigt (DMARC fehlgeschlagen). Die Absenderadresse ist vermutlich gefälscht."];
        } elseif ($auth['spf'] === 'fail' && in_array($auth['dkim'], ['fail', 'none', ''], true) && $auth['spf'] !== '') {
            $out[] = ['level' => 'warn', 'title' => 'Absender nicht bestätigt',
                'text' => "Der versendende Server ist für {$fromDomain} nicht zugelassen (SPF fehlgeschlagen) und die Nachricht trägt keine gültige Signatur."];
        }

        // 2) Adresse im Anzeigenamen, die nicht zur echten Adresse passt („PayPal service@paypal.de“ <x@evil.example>)
        $name = (string) ($p->from['name'] ?? '');
        if (preg_match('/[A-Z0-9._%+-]+@([A-Z0-9.-]+\.[A-Z]{2,})/i', $name, $m) && strtolower($m[0]) !== $from) {
            $out[] = ['level' => 'warn', 'title' => 'Irreführender Absendername',
                'text' => "Der Name zeigt die Adresse {$m[0]}, gesendet wurde aber von {$from}."];
        }

        // 3) Punycode / Doppelgänger bekannter Domains
        if ($fromDomain !== '' && str_contains($fromDomain, 'xn--')) {
            $shown = function_exists('idn_to_utf8') ? (idn_to_utf8($fromDomain, 0, INTL_IDNA_VARIANT_UTS46) ?: $fromDomain) : $fromDomain;
            $out[] = ['level' => 'warn', 'title' => 'Ungewöhnliche Absender-Domain',
                'text' => "Die Domain {$shown} ({$fromDomain}) enthält Sonderzeichen, die bekannten Domains zum Verwechseln ähnlich sehen können."];
        }
        $known = $knownDomains ?? self::knownDomains();
        if ($fromDomain !== '' && !isset($known[$fromDomain])) {
            $look = self::lookalike($fromDomain, array_keys($known));
            if ($look !== null) {
                $out[] = ['level' => $auth['dmarc'] === 'pass' ? 'warn' : 'danger', 'title' => 'Ähnliche, aber andere Domain',
                    'text' => "Die Absender-Domain {$fromDomain} ähnelt {$look}, mit der Sie sonst schreiben – ist aber eine andere. Bitte genau prüfen, bevor Sie Links öffnen oder Daten senden."];
            }
        }

        // 4) Links, deren Text eine andere Domain zeigt als ihr Ziel
        if ($p->html !== null && !(int) ($msg['is_newsletter'] ?? 0) && $p->listId === null) {
            $bad = self::deceptiveLinks($p->html);
            if ($bad) {
                $ex = $bad[0];
                $out[] = ['level' => count($out) ? 'danger' : 'warn', 'title' => 'Links führen woanders hin',
                    'text' => (count($bad) === 1 ? 'Ein Link zeigt' : count($bad) . ' Links zeigen') . " eine andere Adresse an, als sie öffnen – z. B. „{$ex['shown']}“ führt zu {$ex['target']}."];
            }
        }
        return $out;
    }

    /** @return array{spf: string, dkim: string, dmarc: string} */
    public static function authResults(array $headers): array
    {
        $res = ['spf' => '', 'dkim' => '', 'dmarc' => ''];
        if (!$headers) {
            return $res;
        }
        // Nur der oberste Kopf stammt verlässlich vom eigenen Server
        $h = strtolower(preg_replace('/\s+/', ' ', (string) $headers[0]) ?? '');
        foreach (array_keys($res) as $k) {
            if (preg_match_all('/\b' . $k . '=([a-z]+)/', $h, $m)) {
                // Mehrere DKIM-Signaturen: eine gültige genügt
                $vals = $m[1];
                $res[$k] = in_array('pass', $vals, true) ? 'pass' : $vals[0];
            }
        }
        return $res;
    }

    /** Domains, mit denen man in Kontakt steht (eigene und angeschriebene) – Vorlage für den Doppelgänger-Vergleich. */
    public static function knownDomains(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $out = [];
        foreach (array_keys(Sync::ownAddresses()) as $a) {
            $out[self::domainOf($a)] = true;
        }
        try {
            foreach (Database::get()->all('SELECT email FROM #__contacts WHERE sent_count > 0 ORDER BY sent_count DESC LIMIT 1000') as $r) {
                $d = self::domainOf((string) $r['email']);
                if ($d !== '') {
                    $out[$d] = true;
                }
            }
        } catch (\Throwable) {
        }
        // Freemailer sind keine Firmen-Domains – Ähnlichkeiten untereinander (gmx.de/gmx.at) sind normal
        foreach (['gmail.com', 'googlemail.com', 'gmx.de', 'gmx.net', 'gmx.at', 'web.de', 't-online.de', 'outlook.com', 'hotmail.com', 'yahoo.com', 'icloud.com'] as $f) {
            unset($out[$f]);
        }
        unset($out['']);
        return $cache = $out;
    }

    /** Nahe Verwandte (1–2 Zeichen Unterschied oder vertauschte Buchstaben, ohne Subdomains). */
    public static function lookalike(string $domain, array $known): ?string
    {
        $base = self::registrable($domain);
        if (strlen($base) < 6) {
            return null;
        }
        $norm = static fn (string $s) => strtr($s, ['0' => 'o', '1' => 'l', 'rn' => 'm', 'vv' => 'w', 'i' => 'l']);
        foreach ($known as $k) {
            $kb = self::registrable($k);
            if ($kb === $base || strlen($kb) < 6) {
                continue;
            }
            $dist = levenshtein($base, $kb);
            if ($dist <= ($base !== '' && strlen($kb) >= 10 ? 2 : 1) || $norm($base) === $norm($kb)) {
                return $kb;
            }
        }
        return null;
    }

    /** example.co.uk → example.co.uk, mail.firma.de → firma.de */
    private static function registrable(string $domain): string
    {
        $parts = explode('.', $domain);
        $n = count($parts);
        if ($n <= 2) {
            return $domain;
        }
        $two = $parts[$n - 2] . '.' . $parts[$n - 1];
        $take = in_array($two, ['co.uk', 'com.au', 'co.at', 'or.at', 'gv.at', 'co.jp', 'com.br'], true) ? 3 : 2;
        return implode('.', array_slice($parts, -$take));
    }

    /** @return list<array{shown: string, target: string}> */
    public static function deceptiveLinks(string $html): array
    {
        if (strlen($html) > 3_000_000) {
            return [];
        }
        $out = [];
        if (!preg_match_all('#<a\b[^>]*\bhref\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)</a>#is', $html, $m, PREG_SET_ORDER)) {
            return [];
        }
        foreach ($m as $a) {
            $href = html_entity_decode(trim($a[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (!preg_match('#^https?://#i', $href)) {
                continue;
            }
            $text = trim(html_entity_decode(strip_tags($a[3]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $text = preg_replace('/\s+/', '', $text) ?? '';
            // Nur Text, der selbst wie eine Adresse aussieht („www.bank.de“, „https://…“)
            if (!preg_match('#^(?:https?://)?((?:[a-z0-9-]+\.)+[a-z]{2,})(?:[/:?\#].*)?$#i', $text, $tm)) {
                continue;
            }
            $shownHost = strtolower($tm[1]);
            $targetHost = strtolower((string) parse_url($href, PHP_URL_HOST));
            if ($targetHost === '' || $shownHost === '') {
                continue;
            }
            if (self::isRedirector($targetHost)) {
                continue;
            }
            if (self::registrable($shownHost) !== self::registrable($targetHost)) {
                $out[] = ['shown' => mb_substr($tm[0], 0, 80), 'target' => $targetHost];
                if (count($out) >= 5) {
                    break;
                }
            }
        }
        return $out;
    }

    /** Klickzähler und Linkschutz von Mailprogrammen – kein Täuschungsversuch. */
    private static function isRedirector(string $host): bool
    {
        if (preg_match('/^(click|clicks|links?|track(ing)?|email|em|e|t|r|url|go|lnk|trk)\d*\./', $host)) {
            return true;
        }
        foreach (['sendgrid.net', 'list-manage.com', 'mandrillapp.com', 'mailjet.com', 'hubspotlinks.com', 'hs-sites.com', 'safelinks.protection.outlook.com', 'urldefense.com', 'urldefense.proofpoint.com', 'mailchi.mp', 'rs6.net', 'cmail19.com', 'cmail20.com', 'createsend.com', 'mcusercontent.com', 'awstrack.me', 'sparkpostmail.com', 'mailgun.org', 'brevo.com', 'sendibt3.com', 'newsletter2go.com', 'cleverreach.com', 'rapidmail.de', 'google.com'] as $d) {
            if ($host === $d || str_ends_with($host, '.' . $d)) {
                return true;
            }
        }
        return false;
    }

    private static function domainOf(string $email): string
    {
        $at = strrpos($email, '@');
        return $at === false ? '' : strtolower(substr($email, $at + 1));
    }
}
