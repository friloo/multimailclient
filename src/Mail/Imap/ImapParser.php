<?php
declare(strict_types=1);

namespace App\Mail\Imap;

/**
 * Zerlegt IMAP-Antwortzeilen in Token: Atome und Zeichenketten als string,
 * NIL als null, Klammerlisten als array. Literale ({n}\r\n…) werden exakt gelesen.
 */
final class ImapParser
{
    private string $s;
    private int $pos = 0;
    private int $len;

    private function __construct(string $s)
    {
        $this->s = $s;
        $this->len = strlen($s);
    }

    public static function parse(string $line): array
    {
        $p = new self(rtrim($line, "\r\n"));
        return $p->parseSequence(null);
    }

    private function parseSequence(?string $close): array
    {
        $out = [];
        while ($this->pos < $this->len) {
            $c = $this->s[$this->pos];
            if ($c === ' ') {
                $this->pos++;
                continue;
            }
            if ($close !== null && $c === $close) {
                $this->pos++;
                return $out;
            }
            $out[] = $this->parseToken();
        }
        return $out;
    }

    private function parseToken(): mixed
    {
        $c = $this->s[$this->pos];
        if ($c === '(') {
            $this->pos++;
            return $this->parseSequence(')');
        }
        if ($c === '"') {
            return $this->parseQuoted();
        }
        if ($c === '{' && preg_match('/\{(\d+)\+?\}\r\n/A', $this->s, $m, 0, $this->pos)) {
            $this->pos += strlen($m[0]);
            $n = (int) $m[1];
            $lit = substr($this->s, $this->pos, $n);
            $this->pos += $n;
            return $lit;
        }
        return $this->parseAtom();
    }

    private function parseQuoted(): string
    {
        $this->pos++; // "
        $out = '';
        while ($this->pos < $this->len) {
            $c = $this->s[$this->pos++];
            if ($c === '\\' && $this->pos < $this->len) {
                $out .= $this->s[$this->pos++];
                continue;
            }
            if ($c === '"') {
                break;
            }
            $out .= $c;
        }
        return $out;
    }

    private function parseAtom(): ?string
    {
        $start = $this->pos;
        $depth = 0;
        while ($this->pos < $this->len) {
            $c = $this->s[$this->pos];
            if ($c === '[') {
                $depth++;
            } elseif ($c === ']') {
                $depth = max(0, $depth - 1);
            } elseif ($depth === 0 && ($c === ' ' || $c === '(' || $c === ')')) {
                break;
            }
            $this->pos++;
        }
        $atom = substr($this->s, $start, $this->pos - $start);
        if ($atom === '' && $this->pos < $this->len) {
            $this->pos++; // ungültiges Zeichen überspringen
            return '';
        }
        return strtoupper($atom) === 'NIL' ? null : $atom;
    }
}
