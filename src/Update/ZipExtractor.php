<?php
declare(strict_types=1);

namespace App\Update;

use ZipArchive;

/**
 * Entpackt das Update-Archiv kontrolliert ins Staging-Verzeichnis.
 *
 * ZIP-SLIP-SCHUTZ, zweistufig:
 *  a) Eintragsnamen vorab ablehnen: absolute Pfade, Laufwerksbuchstaben, ".."-Segmente, Null-Bytes
 *  b) NACH dem Schreiben den aufgelösten Pfad prüfen – liegt er wirklich im Staging?
 *     Sonst die Datei sofort wieder löschen und abbrechen.
 */
final class ZipExtractor
{
    /** Liefert die Anzahl entpackter Dateien. */
    public function extract(string $zipFile, string $stagingDir): int
    {
        if (!class_exists(ZipArchive::class)) {
            throw new UpdateException('Die PHP-Erweiterung „zip“ fehlt auf diesem Server – bitte beim Hoster aktivieren.');
        }
        $zip = new ZipArchive();
        if ($zip->open($zipFile) !== true) {
            throw new UpdateException('Das heruntergeladene Archiv lässt sich nicht öffnen (beschädigt oder kein ZIP).');
        }

        try {
            if (!is_dir($stagingDir) && !@mkdir($stagingDir, 0775, true)) {
                throw new UpdateException("Staging-Verzeichnis nicht anlegbar: {$stagingDir} – bitte Schreibrechte für storage/ prüfen.");
            }
            $stagingReal = realpath($stagingDir);
            if ($stagingReal === false) {
                throw new UpdateException('Staging-Verzeichnis nicht auflösbar.');
            }

            $names = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                self::assertSafeName($name); // Stufe a
                $names[$i] = str_replace('\\', '/', $name);
            }
            $prefix = self::commonTopLevel($names);

            $count = 0;
            foreach ($names as $i => $name) {
                $rel = $prefix !== '' ? substr($name, strlen($prefix)) : $name;
                $rel = ltrim($rel, '/');
                if ($rel === '') {
                    continue;
                }
                if (self::isSymlinkEntry($zip, $i)) {
                    continue; // Symlinks aus dem Archiv werden nie angelegt
                }
                $target = $stagingReal . '/' . $rel;
                if (str_ends_with($name, '/')) {
                    if (!is_dir($target) && !@mkdir($target, 0775, true)) {
                        throw new UpdateException("Verzeichnis nicht anlegbar: {$target}");
                    }
                    self::assertInside($target, $stagingReal, true);
                    continue;
                }
                $dir = dirname($target);
                if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
                    throw new UpdateException("Verzeichnis nicht anlegbar: {$dir} – bitte Schreibrechte prüfen.");
                }
                $in = method_exists($zip, 'getStreamIndex') ? $zip->getStreamIndex($i) : $zip->getStream((string) $zip->getNameIndex($i));
                if ($in === false) {
                    throw new UpdateException("Archiveintrag nicht lesbar: {$rel}");
                }
                $out = @fopen($target, 'wb');
                if ($out === false) {
                    fclose($in);
                    throw new UpdateException("Datei nicht schreibbar: {$target} – bitte Schreibrechte prüfen.");
                }
                stream_copy_to_stream($in, $out);
                fclose($in);
                fclose($out);
                self::assertInside($target, $stagingReal, false); // Stufe b
                $count++;
            }
            return $count;
        } finally {
            $zip->close();
        }
    }

    /** Stufe a: verdächtige Eintragsnamen ablehnen. */
    public static function assertSafeName(string $name): void
    {
        if ($name === '' || str_contains($name, "\0")) {
            throw new UpdateException('Archiv enthält einen ungültigen Dateinamen (Null-Byte) – Update abgebrochen.');
        }
        $n = str_replace('\\', '/', $name);
        if (str_starts_with($n, '/') || preg_match('#^[A-Za-z]:#', $n)) {
            throw new UpdateException("Archiv enthält einen absoluten Pfad ({$name}) – Update abgebrochen.");
        }
        foreach (explode('/', $n) as $segment) {
            if ($segment === '..') {
                throw new UpdateException("Archiv enthält einen Pfad mit „..“ ({$name}) – Update abgebrochen.");
            }
        }
    }

    /** Stufe b: liegt der aufgelöste Pfad wirklich im Staging? Sonst löschen. */
    private static function assertInside(string $path, string $stagingReal, bool $isDir): void
    {
        $real = realpath($path);
        if ($real === false || !str_starts_with($real . '/', rtrim($stagingReal, '/') . '/')) {
            if ($isDir) {
                @rmdir($path);
            } else {
                @unlink($path);
            }
            throw new UpdateException('Archiv versucht, außerhalb des Staging-Verzeichnisses zu schreiben – Update abgebrochen.');
        }
    }

    /** Gemeinsamer Top-Level-Ordner im GitHub-Stil ("repo-<sha>/") oder "". */
    public static function commonTopLevel(array $names): string
    {
        $first = null;
        foreach ($names as $n) {
            $pos = strpos($n, '/');
            if ($pos === false) {
                return ''; // Datei auf oberster Ebene → kein gemeinsamer Ordner
            }
            $top = substr($n, 0, $pos + 1);
            if ($first === null) {
                $first = $top;
            } elseif ($top !== $first) {
                return '';
            }
        }
        return $first ?? '';
    }

    private static function isSymlinkEntry(ZipArchive $zip, int $i): bool
    {
        $opsys = 0;
        $attr = 0;
        if (!$zip->getExternalAttributesIndex($i, $opsys, $attr)) {
            return false;
        }
        if ($opsys !== ZipArchive::OPSYS_UNIX) {
            return false;
        }
        return (($attr >> 16) & 0170000) === 0120000;
    }
}
