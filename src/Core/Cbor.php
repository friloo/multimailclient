<?php
declare(strict_types=1);

namespace App\Core;

use InvalidArgumentException;

/** Minimaler CBOR-Decoder (RFC 8949) für WebAuthn: Ganzzahlen, Byte- und Textketten, Listen, Maps, einfache Werte. */
final class Cbor
{
    private const MAX_DEPTH = 16;

    public static function decode(string $data, int &$pos = 0, int $depth = 0): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            throw new InvalidArgumentException('CBOR zu tief verschachtelt.');
        }
        $ib = self::byte($data, $pos);
        $major = $ib >> 5;
        $info = $ib & 0x1f;
        if ($major === 7) {
            return match ($info) {
                20 => false,
                21 => true,
                22, 23 => null,
                25 => self::half(self::take($data, $pos, 2)),
                26 => unpack('G', self::take($data, $pos, 4))[1],
                27 => unpack('E', self::take($data, $pos, 8))[1],
                default => throw new InvalidArgumentException('CBOR: nicht unterstützter Wert.'),
            };
        }
        $n = self::argument($data, $pos, $info);
        switch ($major) {
            case 0:
                return $n;
            case 1:
                return -1 - $n;
            case 2:
                return self::take($data, $pos, $n);
            case 3:
                return self::take($data, $pos, $n);
            case 4:
                if ($n > 10000) {
                    throw new InvalidArgumentException('CBOR: Liste zu lang.');
                }
                $out = [];
                for ($i = 0; $i < $n; $i++) {
                    $out[] = self::decode($data, $pos, $depth + 1);
                }
                return $out;
            case 5:
                if ($n > 1000) {
                    throw new InvalidArgumentException('CBOR: Map zu groß.');
                }
                $out = [];
                for ($i = 0; $i < $n; $i++) {
                    $k = self::decode($data, $pos, $depth + 1);
                    if (!is_int($k) && !is_string($k)) {
                        throw new InvalidArgumentException('CBOR: ungültiger Schlüssel.');
                    }
                    $out[$k] = self::decode($data, $pos, $depth + 1);
                }
                return $out;
            case 6: // Tag: Inhalt zurückgeben
                return self::decode($data, $pos, $depth + 1);
        }
        throw new InvalidArgumentException('CBOR: ungültige Daten.');
    }

    private static function argument(string $d, int &$pos, int $info): int
    {
        if ($info < 24) {
            return $info;
        }
        return match ($info) {
            24 => self::byte($d, $pos),
            25 => unpack('n', self::take($d, $pos, 2))[1],
            26 => unpack('N', self::take($d, $pos, 4))[1],
            27 => (static function (string $b): int {
                $v = unpack('J', $b)[1];
                if ($v < 0) {
                    throw new InvalidArgumentException('CBOR: Zahl zu groß.');
                }
                return $v;
            })(self::take($d, $pos, 8)),
            default => throw new InvalidArgumentException('CBOR: unbestimmte Längen werden nicht unterstützt.'),
        };
    }

    private static function byte(string $d, int &$pos): int
    {
        if ($pos >= strlen($d)) {
            throw new InvalidArgumentException('CBOR: Daten zu kurz.');
        }
        return ord($d[$pos++]);
    }

    private static function take(string $d, int &$pos, int $n): string
    {
        if ($n < 0 || $pos + $n > strlen($d)) {
            throw new InvalidArgumentException('CBOR: Daten zu kurz.');
        }
        $r = substr($d, $pos, $n);
        $pos += $n;
        return $r;
    }

    private static function half(string $b): float
    {
        $h = unpack('n', $b)[1];
        $exp = ($h >> 10) & 0x1f;
        $mant = $h & 0x3ff;
        $v = $exp === 0 ? $mant * 2 ** -24 : ($exp !== 31 ? ($mant + 1024) * 2 ** ($exp - 25) : ($mant ? NAN : INF));
        return ($h & 0x8000) ? -$v : $v;
    }
}
