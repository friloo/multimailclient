<?php
declare(strict_types=1);

namespace App\Mail;

/** Wandelt HTML in gut lesbaren Klartext (für Vorschau, KI und Text-Alternative). */
final class HtmlToText
{
    private const BLOCK = ['p', 'div', 'section', 'article', 'header', 'footer', 'table', 'tr', 'h1', 'h2', 'h3',
        'h4', 'h5', 'h6', 'ul', 'ol', 'blockquote', 'pre', 'address', 'center', 'dl', 'dt', 'dd', 'figure', 'main', 'nav', 'hr'];

    public static function convert(string $html, bool $withLinks = true): string
    {
        if (trim($html) === '') {
            return '';
        }
        $html = mb_encode_numericentity(mb_scrub($html, 'UTF-8'), [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8');
        $html = preg_replace('/<!--.*?-->/s', '', $html) ?? $html;
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>', LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $body = $doc->getElementsByTagName('body')->item(0);
        if ($body === null) {
            return '';
        }
        $text = self::walk($body, $withLinks, 0);
        $text = preg_replace("/[ \t\x{00A0}]+/u", ' ', $text) ?? $text;
        $text = preg_replace("/ *\n */", "\n", $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
        return trim($text);
    }

    /** „- “ in Aufzählungen, „1. “, „2. “ … in nummerierten Listen (auch mit start-Attribut). */
    private static function bullet(\DOMElement $li): string
    {
        $list = $li->parentNode;
        if (!($list instanceof \DOMElement) || strtolower($list->nodeName) !== 'ol') {
            return '- ';
        }
        $n = ctype_digit($list->getAttribute('start')) ? (int) $list->getAttribute('start') : 1;
        for ($sib = $li->previousSibling; $sib !== null; $sib = $sib->previousSibling) {
            if ($sib instanceof \DOMElement && strtolower($sib->nodeName) === 'li') {
                $n++;
            }
        }
        return $n . '. ';
    }

    private static function walk(\DOMNode $node, bool $links, int $quote): string
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMText) {
                $out .= preg_replace('/\s+/u', ' ', $child->textContent) ?? '';
                continue;
            }
            if (!($child instanceof \DOMElement)) {
                continue;
            }
            $tag = strtolower($child->nodeName);
            if (in_array($tag, ['script', 'style', 'head', 'title', 'noscript', 'template'], true)) {
                continue;
            }
            switch ($tag) {
                case 'br':
                    $out .= "\n";
                    break;
                case 'hr':
                    $out .= "\n----------\n";
                    break;
                case 'li':
                    $out .= "\n" . self::bullet($child) . trim(self::walk($child, $links, $quote));
                    break;
                case 'td':
                case 'th':
                    $out .= self::walk($child, $links, $quote) . ' ';
                    break;
                case 'img':
                    $alt = trim($child->getAttribute('alt'));
                    if ($alt !== '') {
                        $out .= '[' . $alt . ']';
                    }
                    break;
                case 'a':
                    $label = self::walk($child, $links, $quote);
                    $href = trim($child->getAttribute('href'));
                    $out .= $label;
                    if ($links && $href !== '' && preg_match('#^https?://#i', $href) && trim($label) !== $href && mb_strlen($href) < 300) {
                        $out .= ' <' . $href . '>';
                    }
                    break;
                case 'blockquote':
                    $inner = trim(self::walk($child, $links, $quote + 1));
                    $out .= "\n" . implode("\n", array_map(static fn ($l) => '> ' . $l, explode("\n", $inner))) . "\n";
                    break;
                case 'pre':
                    $out .= "\n" . $child->textContent . "\n";
                    break;
                default:
                    $inner = self::walk($child, $links, $quote);
                    if (in_array($tag, self::BLOCK, true)) {
                        $out .= "\n" . $inner . "\n";
                    } else {
                        $out .= $inner;
                    }
            }
        }
        return $out;
    }
}
