<?php
declare(strict_types=1);

namespace App\Dav;

/** WebDAV-XML lesen und schreiben. Eigenschaften werden in Clark-Schreibweise geführt: „{DAV:}getetag“. */
final class Xml
{
    public const D = '{DAV:}';
    public const C = '{urn:ietf:params:xml:ns:caldav}';
    public const CARD = '{urn:ietf:params:xml:ns:carddav}';
    public const CS = '{http://calendarserver.org/ns/}';
    public const ICAL = '{http://apple.com/ns/ical/}';

    private const PREFIX = [
        'DAV:' => 'd',
        'urn:ietf:params:xml:ns:caldav' => 'c',
        'urn:ietf:params:xml:ns:carddav' => 'card',
        'http://calendarserver.org/ns/' => 'cs',
        'http://apple.com/ns/ical/' => 'ical',
    ];

    /** Leerer Körper → null. Keine DTDs (Schutz vor Entity-Angriffen). */
    public static function parse(string $body): ?\DOMDocument
    {
        if (trim($body) === '') {
            return null;
        }
        if (preg_match('/<!(DOCTYPE|ENTITY)/i', $body)) {
            throw new \InvalidArgumentException('DTDs sind nicht erlaubt.');
        }
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($body, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok || $doc->documentElement === null) {
            throw new \InvalidArgumentException('Ungültiges XML.');
        }
        return $doc;
    }

    public static function clark(\DOMNode $n): string
    {
        return '{' . ($n->namespaceURI ?? '') . '}' . $n->localName;
    }

    /** @return list<\DOMElement> */
    public static function children(\DOMNode $n): array
    {
        $out = [];
        foreach ($n->childNodes as $c) {
            if ($c instanceof \DOMElement) {
                $out[] = $c;
            }
        }
        return $out;
    }

    public static function child(\DOMNode $n, string $clark): ?\DOMElement
    {
        foreach (self::children($n) as $c) {
            if (self::clark($c) === $clark) {
                return $c;
            }
        }
        return null;
    }

    /** Alle Elemente mit diesem Namen irgendwo unterhalb. @return list<\DOMElement> */
    public static function find(\DOMNode $n, string $clark): array
    {
        [$ns, $name] = self::split($clark);
        $doc = $n instanceof \DOMDocument ? $n : $n->ownerDocument;
        $list = $n instanceof \DOMDocument ? $doc->getElementsByTagNameNS($ns, $name) : $n->getElementsByTagNameNS($ns, $name);
        $out = [];
        foreach ($list as $el) {
            $out[] = $el;
        }
        return $out;
    }

    /** Angefragte Eigenschaften aus <d:prop>. @return list<string> */
    public static function propNames(?\DOMElement $prop): array
    {
        if ($prop === null) {
            return [];
        }
        return array_map([self::class, 'clark'], self::children($prop));
    }

    /** @return array{0: string, 1: string} */
    public static function split(string $clark): array
    {
        if (!preg_match('/^\{([^}]*)\}(.+)$/', $clark, $m)) {
            return ['', $clark];
        }
        return [$m[1], $m[2]];
    }

    public static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Ein Element; $inner ist bereits fertiges XML (leer → selbstschließend). */
    public static function el(string $clark, string $inner = ''): string
    {
        [$ns, $name] = self::split($clark);
        if (isset(self::PREFIX[$ns])) {
            $tag = self::PREFIX[$ns] . ':' . $name;
            $attr = '';
        } else {
            $tag = 'x:' . $name;
            $attr = ' xmlns:x="' . self::esc($ns) . '"';
        }
        return $inner === '' ? '<' . $tag . $attr . '/>' : '<' . $tag . $attr . '>' . $inner . '</' . $tag . '>';
    }

    public static function href(string $href): string
    {
        return '<d:href>' . self::esc($href) . '</d:href>';
    }

    public static function document(string $rootClark, string $inner): string
    {
        [$ns, $name] = self::split($rootClark);
        $decl = '';
        foreach (self::PREFIX as $uri => $p) {
            $decl .= ' xmlns:' . $p . '="' . $uri . '"';
        }
        $tag = (self::PREFIX[$ns] ?? 'd') . ':' . $name;
        return '<?xml version="1.0" encoding="utf-8"?>' . "\n<" . $tag . $decl . '>' . $inner . '</' . $tag . ">\n";
    }

    /** @param list<string> $responses */
    public static function multistatus(array $responses): string
    {
        return self::document(self::D . 'multistatus', implode('', $responses));
    }

    /**
     * <d:response> mit gefundenen (200) und fehlenden (404) Eigenschaften.
     * @param array<string, string> $found
     * @param list<string> $missing
     */
    public static function response(string $href, array $found, array $missing = []): string
    {
        $x = '<d:response>' . self::href($href);
        if ($found || !$missing) {
            $x .= '<d:propstat><d:prop>';
            foreach ($found as $k => $v) {
                $x .= self::el($k, $v);
            }
            $x .= '</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat>';
        }
        if ($missing) {
            $x .= '<d:propstat><d:prop>';
            foreach ($missing as $k) {
                $x .= self::el($k);
            }
            $x .= '</d:prop><d:status>HTTP/1.1 404 Not Found</d:status></d:propstat>';
        }
        return $x . '</d:response>';
    }

    public static function statusResponse(string $href, int $code, string $text): string
    {
        return '<d:response>' . self::href($href) . '<d:status>HTTP/1.1 ' . $code . ' ' . $text . '</d:status></d:response>';
    }

    /** Fehlerkörper nach RFC 4918 16, z. B. <c:no-uid-conflict/>. */
    public static function error(string $clark, string $inner = ''): string
    {
        return self::document(self::D . 'error', self::el($clark, $inner));
    }
}
