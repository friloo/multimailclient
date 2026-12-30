<?php
declare(strict_types=1);

namespace App\Mail;

/**
 * Bereinigt HTML-Mails per Positivliste (DOM-basiert).
 *
 * Schutzschichten gegen schadhafte Mails:
 *  1. dieser Bereiniger entfernt Skripte, Ereignis-Attribute, gefährliche Tags und URLs
 *  2. die Mail wird in einem sandboxed iframe OHNE allow-scripts angezeigt
 *  3. die Antwort trägt eine CSP mit "default-src 'none'" und "sandbox"
 * Selbst wenn eine Schicht etwas übersieht, kann kein Code ausgeführt werden.
 */
final class HtmlSanitizer
{
    /** Elemente, die samt Inhalt entfernt werden. */
    private const DROP = [
        'script', 'noscript', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'param',
        'template', 'svg', 'math', 'link', 'meta', 'base', 'title', 'input', 'button', 'select',
        'textarea', 'option', 'optgroup', 'datalist', 'output', 'audio', 'video', 'source', 'track',
        'canvas', 'portal', 'dialog', 'xml', 'xmp', 'plaintext', 'listing', 'noembed', 'noframes',
        'keygen', 'menu', 'slot', 'head',
    ];

    /** Erlaubte Elemente. Alles andere wird "ausgepackt" (Kinder bleiben). */
    private const ALLOW = [
        'a', 'abbr', 'acronym', 'address', 'article', 'aside', 'b', 'bdi', 'bdo', 'big', 'blockquote', 'br',
        'caption', 'center', 'cite', 'code', 'col', 'colgroup', 'dd', 'del', 'details', 'dfn', 'div', 'dl',
        'dt', 'em', 'fieldset', 'figcaption', 'figure', 'font', 'footer', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'header', 'hr', 'i', 'img', 'ins', 'kbd', 'label', 'legend', 'li', 'main', 'mark', 'nav', 'ol', 'p',
        'pre', 'q', 'rp', 'rt', 'ruby', 's', 'samp', 'section', 'small', 'span', 'strike', 'strong', 'sub',
        'summary', 'sup', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'time', 'tr', 'tt', 'u', 'ul',
        'var', 'wbr', 'style',
    ];

    private const ATTRS = [
        'align', 'alt', 'bgcolor', 'border', 'cellpadding', 'cellspacing', 'class', 'color', 'colspan', 'dir',
        'face', 'height', 'width', 'hspace', 'vspace', 'lang', 'rowspan', 'size', 'style', 'title', 'valign',
        'start', 'type', 'headers', 'scope', 'summary', 'nowrap', 'abbr', 'span', 'cite', 'datetime',
        'reversed', 'id', 'name', 'open', 'clear', 'frame', 'rules', 'char', 'charoff', 'compact', 'noshade',
    ];

    private int $blockedImages = 0;

    public const BLANK_GIF = 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';
    private array $opts = [];

    /**
     * @param array{allow_remote?: bool, cid_resolver?: callable(string): ?string, placeholder?: bool} $opts
     *        placeholder: blockierte Bilder bekommen ein transparentes Pixel (Anzeige im Lesebereich)
     * @return array{html: string, css: string, blocked_images: int}
     */
    public function sanitize(string $html, array $opts = []): array
    {
        $this->opts = $opts + ['allow_remote' => false, 'cid_resolver' => null, 'placeholder' => false];
        $this->blockedImages = 0;

        if (trim($html) === '') {
            return ['html' => '', 'css' => '', 'blocked_images' => 0];
        }
        // In reines ASCII wandeln, damit libxml keinen Zeichensatz raten muss.
        $html = mb_encode_numericentity(mb_scrub($html, 'UTF-8'), [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8');
        // Bedingte Kommentare (Outlook) und Kommentare vorab entfernen
        $html = preg_replace('/<!--.*?-->/s', '', $html) ?? $html;

        $doc = new \DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>', LIBXML_NONET | LIBXML_COMPACT | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        // <style>-Blöcke aus dem gesamten Dokument einsammeln (auch aus <head>)
        $css = [];
        foreach (iterator_to_array($doc->getElementsByTagName('style')) as $style) {
            $css[] = $this->sanitizeCss((string) $style->textContent);
            $style->parentNode?->removeChild($style);
        }

        $body = $doc->getElementsByTagName('body')->item(0);
        if ($body === null) {
            return ['html' => '', 'css' => '', 'blocked_images' => 0];
        }
        $this->cleanChildren($body);

        $out = '';
        foreach (iterator_to_array($body->childNodes) as $child) {
            $out .= $doc->saveHTML($child);
        }
        return [
            'html' => $out,
            'css' => trim(implode("\n", array_filter($css))),
            'blocked_images' => $this->blockedImages,
        ];
    }

    private function cleanChildren(\DOMNode $node): void
    {
        foreach (iterator_to_array($node->childNodes) as $child) {
            $this->cleanNode($child);
        }
    }

    private function cleanNode(\DOMNode $node): void
    {
        if ($node instanceof \DOMText && !($node instanceof \DOMCdataSection)) {
            return;
        }
        if (!($node instanceof \DOMElement)) {
            // Kommentare, CDATA, Processing Instructions …
            $node->parentNode?->removeChild($node);
            return;
        }
        $tag = strtolower($node->localName ?? $node->nodeName);

        if (in_array($tag, self::DROP, true) || str_contains($tag, ':')) {
            $node->parentNode?->removeChild($node);
            return;
        }
        if ($tag === 'form') {
            $this->unwrap($node);
            return;
        }
        if (!in_array($tag, self::ALLOW, true)) {
            $this->unwrap($node);
            return;
        }

        $this->cleanAttributes($node, $tag);
        $this->cleanChildren($node);
    }

    private function unwrap(\DOMElement $el): void
    {
        $parent = $el->parentNode;
        if ($parent === null) {
            return;
        }
        $children = iterator_to_array($el->childNodes);
        foreach ($children as $child) {
            $parent->insertBefore($child, $el);
        }
        $parent->removeChild($el);
        foreach ($children as $child) {
            $this->cleanNode($child);
        }
    }

    private function cleanAttributes(\DOMElement $el, string $tag): void
    {
        $keep = [];
        foreach (iterator_to_array($el->attributes) as $attr) {
            /** @var \DOMAttr $attr */
            $name = strtolower($attr->name);
            $value = (string) $attr->value;
            $el->removeAttributeNode($attr);

            if ($name === 'href' && $tag === 'a') {
                $url = $this->safeLink($value);
                if ($url !== null) {
                    $keep['href'] = $url;
                }
                continue;
            }
            if ($name === 'src' && $tag === 'img') {
                $url = $this->safeImage($value);
                if ($url !== null) {
                    $keep['src'] = $url;
                }
                continue;
            }
            if ($name === 'background' && in_array($tag, ['table', 'td', 'th', 'tr', 'div', 'tbody'], true)) {
                $url = $this->safeImage($value);
                if ($url !== null) {
                    $keep['background'] = $url;
                }
                continue;
            }
            if ($name === 'style') {
                $style = $this->sanitizeDeclarations($value);
                if ($style !== '') {
                    $keep['style'] = $style;
                }
                continue;
            }
            if (in_array($name, ['id', 'name', 'class'], true)) {
                // Nur harmlose Zeichen (keine Kollision mit Ankern der Oberfläche möglich, da iframe)
                $value = preg_replace('/[^A-Za-z0-9 _-]/', '', $value) ?? '';
                if ($value !== '') {
                    $keep[$name] = mb_substr($value, 0, 200);
                }
                continue;
            }
            if (in_array($name, self::ATTRS, true)) {
                if (preg_match('/(javascript|vbscript|expression|data)\s*:/i', $value)) {
                    continue;
                }
                $keep[$name] = mb_substr($value, 0, 500);
            }
        }
        if (in_array($tag, ['table', 'td', 'th'], true)) {
            $keep = $this->fluidWidth($tag, $keep);
        }
        foreach ($keep as $k => $v) {
            $el->setAttribute($k, $v);
        }
        if ($tag === 'a' && isset($keep['href'])) {
            if (!str_starts_with($keep['href'], '#')) {
                $el->setAttribute('target', '_blank');
                $el->setAttribute('rel', 'noopener noreferrer nofollow');
            }
        }
        if ($tag === 'img' && !isset($keep['src'])) {
            // Ruhiger Platzhalter statt „kaputtes Bild“: transparentes Pixel, Größe bleibt, Hinweis per CSS
            $el->setAttribute('data-mmc-blocked', '1');
            if ($this->opts['placeholder']) {
                $el->setAttribute('src', self::BLANK_GIF);
                // Das transparente Pixel ist quadratisch – feste Maße verhindern riesige Quadrate
                $style = (string) ($keep['style'] ?? '');
                $w = isset($keep['width']) && preg_match('/^\s*(\d{1,4})(px)?\s*$/', $keep['width'], $m) ? (int) $m[1] : 0;
                $hgt = isset($keep['height']) && preg_match('/^\s*(\d{1,4})(px)?\s*$/', $keep['height'], $m) ? (int) $m[1] : 0;
                $add = '';
                if ($w > 0 && !preg_match('/(^|;)\s*width\s*:/i', $style)) {
                    $add .= 'width:' . $w . 'px;';
                }
                if (!preg_match('/(^|;)\s*height\s*:/i', $style)) {
                    $add .= 'height:' . ($hgt > 0 ? $hgt : ($w > 0 ? min(160, max(24, intdiv($w, 4))) : 24)) . 'px;';
                }
                if ($add !== '') {
                    $el->setAttribute('style', rtrim($style, '; ') . ($style !== '' ? ';' : '') . $add);
                }
            }
            if (isset($keep['alt']) && $keep['alt'] !== '' && !isset($keep['title'])) {
                $el->setAttribute('title', 'Bild blockiert: ' . $keep['alt']);
            }
            $el->setAttribute('alt', '');
        }
    }

    /**
     * Newsletter bauen auf feste Breiten (meist 600 px). In einer Tabellenzelle greift
     * max-width:100 % dafür nicht – auf dem Handy ragte die Mail seitlich hinaus. Feste Breiten
     * von Tabellen werden darum zur Obergrenze (width:100 %; max-width:600px), breite Zellen verlieren
     * ihre feste Breite und richten sich nach der Tabelle.
     *
     * @param array<string, string> $keep
     * @return array<string, string>
     */
    private function fluidWidth(string $tag, array $keep): array
    {
        $style = (string) ($keep['style'] ?? '');
        $decl = '/(^|;)\s*width\s*:\s*(\d{3,4})(?:\.\d+)?\s*(?:px)?\s*(?:!\s*important)?\s*(?=;|$)/i';
        $w = 0;
        if (preg_match($decl, $style, $m)) {
            $w = (int) $m[2];
        } elseif (isset($keep['width']) && preg_match('/^\s*(\d{3,4})\s*(px)?\s*$/i', $keep['width'], $m)) {
            $w = (int) $m[1];
        }
        if ($w < ($tag === 'table' ? 200 : 480)) {
            return $keep;
        }
        unset($keep['width']);
        $style = trim((string) preg_replace($decl, '$1', $style), " ;");
        if ($tag === 'table') {
            $style .= ($style !== '' ? '; ' : '') . 'width: 100%'
                . (preg_match('/(^|;)\s*max-width\s*:/i', $style) ? '' : '; max-width: ' . $w . 'px');
        }
        if ($style !== '') {
            $keep['style'] = $style;
        } else {
            unset($keep['style']);
        }
        return $keep;
    }

    private function safeLink(string $url): ?string
    {
        // Entitäten hat der DOM-Parser bereits aufgelöst.
        $u = trim($url);
        $check = strtolower(preg_replace('/[\x00-\x20\x7f]+/', '', $u) ?? '');
        if ($check === '') {
            return null;
        }
        if (str_starts_with($u, '#')) {
            return '#' . preg_replace('/[^A-Za-z0-9_-]/', '', substr($u, 1));
        }
        if (preg_match('#^(https?:|mailto:|tel:)#', $check)) {
            return preg_replace('/[\x00-\x1f\x7f]/', '', $u);
        }
        if (str_starts_with($check, '//')) {
            return 'https:' . $u;
        }
        return null; // javascript:, data:, vbscript:, relative Pfade …
    }

    private function safeImage(string $url): ?string
    {
        $u = trim($url);
        $check = strtolower(preg_replace('/[\x00-\x20\x7f]+/', '', $u) ?? '');
        if (preg_match('#^data:image/(png|jpe?g|gif|webp|bmp);base64,[a-z0-9+/=\s]+$#i', $u)) {
            return $u;
        }
        if (str_starts_with($check, 'cid:')) {
            $resolver = $this->opts['cid_resolver'];
            $res = is_callable($resolver) ? $resolver(trim(substr($u, 4), '<> ')) : null;
            return $res;
        }
        if (preg_match('#^(https?:)?//#', $check)) {
            if ($this->opts['allow_remote']) {
                return str_starts_with($check, '//') ? 'https:' . $u : $u;
            }
            $this->blockedImages++;
            return null;
        }
        return null;
    }

    /** Inline-Stile (style-Attribut) bereinigen. */
    public function sanitizeDeclarations(string $style): string
    {
        // CSS-Escapes (\6A etc.) würden Filter umgehen → verwerfen
        if (preg_match('/\\\\[0-9a-f]/i', $style)) {
            $style = preg_replace('/\\\\[0-9a-f]{1,6}\s?/i', '', $style) ?? '';
        }
        $out = [];
        foreach ($this->splitDeclarations($style) as $decl) {
            $pos = strpos($decl, ':');
            if ($pos === false) {
                continue;
            }
            $prop = strtolower(trim(substr($decl, 0, $pos)));
            $val = trim(substr($decl, $pos + 1));
            if (!preg_match('/^-?[a-z][a-z0-9-]*$/', $prop)) {
                continue;
            }
            if (in_array($prop, ['behavior', '-moz-binding', 'binding'], true)) {
                continue;
            }
            $val = $this->cleanCssValue($val);
            if ($val === null) {
                continue;
            }
            if ($prop === 'position' && preg_match('/fixed|sticky/i', $val)) {
                continue;
            }
            // Höhen in Bildschirmeinheiten (100vh …) beziehen sich im iframe auf dessen eigene
            // Höhe – die wächst mit dem Inhalt mit, und die Mail würde endlos länger.
            if (str_contains($prop, 'height') && preg_match('/\d\s*(d|s|l)?(vh|vmin|vmax)\b/i', $val)) {
                continue;
            }
            $out[] = $prop . ': ' . $val;
        }
        return implode('; ', $out);
    }

    private function cleanCssValue(string $val): ?string
    {
        $lower = strtolower($val);
        if (preg_match('/expression\s*\(|javascript:|vbscript:|@import|-moz-binding|behavior\s*:|image-set\s*\(|src\s*\(/', $lower)) {
            return null;
        }
        if (str_contains($lower, 'url(')) {
            $blocked = false;
            $val = preg_replace_callback('/url\(\s*([\'"]?)(.*?)\1\s*\)/i', function ($m) use (&$blocked) {
                $safe = $this->safeImage($m[2]);
                if ($safe === null) {
                    $blocked = true;
                    return 'none';
                }
                return 'url("' . str_replace(['"', '\\', "\n", "\r"], '', $safe) . '")';
            }, $val) ?? '';
            if (stripos($val, 'url(') !== false && preg_match('/url\(\s*[^"]/i', $val)) {
                return null;
            }
        }
        $val = str_replace(['<', '>'], '', $val);
        return trim($val) === '' ? null : $val;
    }

    private function splitDeclarations(string $style): array
    {
        $out = [];
        $buf = '';
        $depth = 0;
        $quote = null;
        $len = strlen($style);
        for ($i = 0; $i < $len; $i++) {
            $c = $style[$i];
            if ($quote !== null) {
                if ($c === $quote) {
                    $quote = null;
                }
            } elseif ($c === '"' || $c === "'") {
                $quote = $c;
            } elseif ($c === '(') {
                $depth++;
            } elseif ($c === ')') {
                $depth = max(0, $depth - 1);
            } elseif ($c === ';' && $depth === 0) {
                $out[] = $buf;
                $buf = '';
                continue;
            }
            $buf .= $c;
        }
        $out[] = $buf;
        return $out;
    }

    /** <style>-Blöcke bereinigen: Regeln behalten, gefährliche Werte entfernen. */
    public function sanitizeCss(string $css): string
    {
        $css = preg_replace('#/\*.*?\*/#s', '', $css) ?? '';
        $css = str_replace(['<', '>'], '', $css);
        $css = preg_replace('/\\\\[0-9a-f]{1,6}\s?/i', '', $css) ?? '';
        $css = preg_replace('/@import[^;]*;?/i', '', $css) ?? '';
        $css = preg_replace('/@(charset|namespace)[^;]*;/i', '', $css) ?? '';
        $css = preg_replace('/@font-face\s*\{[^}]*\}/i', '', $css) ?? '';

        // Deklarationsblöcke einzeln bereinigen
        $css = preg_replace_callback('/\{([^{}]*)\}/', function ($m) {
            return '{' . $this->sanitizeDeclarations($m[1]) . '}';
        }, $css) ?? '';
        if (preg_match('/expression\s*\(|javascript:|vbscript:|behavior|-moz-binding/i', $css)) {
            return '';
        }
        return trim($css);
    }
}
