<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Blind-Index für die Suche in verschlüsselten Inhalten (Stufe 2).
 *
 * Statt der Wörter speichert der Suchindex nur Kennungen: HMAC(Teilschlüssel, Feld + Wort), gekürzt auf 64 Bit.
 * Ohne den Schlüssel lässt sich daraus kein Wort zurückrechnen; gleiche Wörter ergeben aber gleiche Kennungen
 * (das ist der Preis dafür, dass die Datenbank suchen kann).
 *
 * Felder: s = Betreff, f = Absender (Name und Adresse), t = Empfänger (An/Cc), a = Anhangnamen, b = Text.
 * Betreff, Namen, Adressen und Anhänge bekommen zusätzlich Kennungen für Wortanfänge (ab zwei Zeichen) –
 * dort findet „Bröt“ also auch „Brötchentüten“. Im Nachrichtentext zählen ganze Wörter.
 */
final class BlindIndex
{
    /** Wortanfänge bis zu dieser Länge; längere Suchwörter werden darauf gekürzt. */
    public const PREFIX_MAX = 16;
    public const HEAD_FIELDS = ['s', 'f', 't', 'a'];

    public static function enabled(): bool
    {
        return self::key() !== null;
    }

    /** Kurze Kennung des verwendeten Schlüssels – ändert sie sich, muss der Index neu aufgebaut werden. */
    public static function keyId(): string
    {
        $k = self::key();
        return $k === null ? '' : substr(hash('sha256', $k), 0, 12);
    }

    private static function key(): ?string
    {
        return Vault::subkey('blind index v1');
    }

    /** Wörter eines Texts: klein geschrieben, nur Buchstaben und Ziffern, ohne Dubletten. @return list<string> */
    public static function words(string $text): array
    {
        $out = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text)) ?: [] as $w) {
            if ($w !== '' && mb_strlen($w) <= 64) {
                $out[$w] = true;
            }
        }
        return array_map('strval', array_keys($out));
    }

    public static function token(string $field, string $word): string
    {
        $k = self::key() ?? throw new \RuntimeException('Kein Schlüssel für den Suchindex.');
        // Mit Buchstabe vorn: so ist die Kennung für den FULLTEXT-Index sicher ein Wort
        return 'k' . substr(hash_hmac('sha256', $field . "\0" . $word, $k), 0, 16);
    }

    /** Kennungen eines Kopfzeilen-Felds: jedes Wort mit allen Anfängen ab zwei Zeichen. @return list<string> */
    public static function headTokens(string $field, string $text): array
    {
        $out = [];
        foreach (self::words($text) as $w) {
            $len = mb_strlen($w);
            for ($i = min(2, $len); $i <= min($len, self::PREFIX_MAX); $i++) {
                $out[self::token($field, mb_substr($w, 0, $i))] = true;
            }
        }
        return array_keys($out);
    }

    /** Kennungen des Nachrichtentexts: ganze Wörter. @return list<string> */
    public static function bodyTokens(string $text): array
    {
        $out = [];
        foreach (self::words($text) as $w) {
            $out[self::token('b', $w)] = true;
        }
        return array_keys($out);
    }

    /**
     * Index-Dokument einer Nachricht (für message_text.content).
     * @param array<string, string> $head Feld => Text (s, f, t, a)
     */
    public static function document(array $head, string $body = ''): string
    {
        $tokens = [];
        foreach ($head as $field => $text) {
            foreach (self::headTokens($field, $text) as $t) {
                $tokens[$t] = true;
            }
        }
        foreach (self::bodyTokens($body) as $t) {
            $tokens[$t] = true;
        }
        return implode(' ', array_keys($tokens));
    }

    /**
     * Kennungen, von denen für ein Suchwort mindestens eine vorkommen muss.
     * @param list<string> $fields Kopfzeilen-Felder; $body: auch ganze Wörter im Text
     * @return list<list<string>> je Wortteil eine Gruppe (alle Gruppen müssen passen)
     */
    public static function queryGroups(string $term, array $fields, bool $body): array
    {
        $groups = [];
        foreach (self::words($term) as $w) {
            $prefix = mb_substr($w, 0, self::PREFIX_MAX);
            $g = [];
            foreach ($fields as $f) {
                $g[] = self::token($f, $prefix);
            }
            if ($body) {
                $g[] = self::token('b', $w);
            }
            $groups[] = array_values(array_unique($g));
        }
        return $groups;
    }

    /** Gruppen als Ausdruck für MATCH … AGAINST (BOOLEAN MODE). */
    public static function booleanQuery(array $groups): ?string
    {
        $parts = [];
        foreach ($groups as $g) {
            if ($g) {
                $parts[] = '+(' . implode(' ', $g) . ')';
            }
        }
        return $parts ? implode(' ', $parts) : null;
    }
}
