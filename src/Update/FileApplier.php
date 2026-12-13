<?php
declare(strict_types=1);

namespace App\Update;

/**
 * Legt das Staging über die Produktion. Geschützte Pfade werden ausgelassen.
 * Je Datei erst daneben schreiben, dann umbenennen (kein halber Stand bei Abbruch).
 * Es wird NUR überschrieben und ergänzt, nie gelöscht.
 */
final class FileApplier
{
    public function __construct(private ProtectedPaths $protected)
    {
    }

    /** @return array{written:int, skipped:int, files:string[]} */
    public function apply(string $stagingDir, string $targetRoot): array
    {
        $files = $this->collect($stagingDir);
        $targetRoot = rtrim($targetRoot, '/');

        // Vorprüfung: alles schreibbar? Dann erst anfangen.
        $todo = [];
        $skipped = 0;
        foreach ($files as $rel) {
            if ($this->protected->isProtected($rel)) {
                $skipped++;
                continue;
            }
            $target = $targetRoot . '/' . $rel;
            $this->assertWritable($target);
            $todo[] = $rel;
        }

        foreach ($todo as $rel) {
            $src = $stagingDir . '/' . $rel;
            $target = $targetRoot . '/' . $rel;
            $dir = dirname($target);
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new UpdateException("Verzeichnis nicht anlegbar: {$dir} – bitte Schreibrechte (z. B. 755 für Verzeichnisse) für den Webserver-Benutzer setzen.");
            }
            $tmp = $target . '.mmc-new-' . bin2hex(random_bytes(3));
            if (!@copy($src, $tmp)) {
                throw new UpdateException("Datei nicht schreibbar: {$target} – bitte Schreibrechte (z. B. 644 für Dateien, 755 für Verzeichnisse) für den Webserver-Benutzer setzen.");
            }
            $perm = is_file($target) ? (fileperms($target) & 0777) : 0644;
            @chmod($tmp, $perm);
            if (!@rename($tmp, $target)) {
                @unlink($tmp);
                throw new UpdateException("Datei nicht ersetzbar: {$target} – bitte Schreibrechte prüfen.");
            }
            if (function_exists('opcache_invalidate') && str_ends_with($target, '.php')) {
                @opcache_invalidate($target, true);
            }
        }

        return ['written' => count($todo), 'skipped' => $skipped, 'files' => $todo];
    }

    /** @return string[] relative Pfade aller Dateien im Staging */
    private function collect(string $dir): array
    {
        $out = [];
        $base = rtrim($dir, '/');
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $file) {
            /** @var \SplFileInfo $file */
            if ($file->isLink() || !$file->isFile()) {
                continue;
            }
            $out[] = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($base))), '/');
        }
        sort($out);
        return $out;
    }

    private function assertWritable(string $target): void
    {
        if (is_file($target)) {
            if (!is_writable($target) && !is_writable(dirname($target))) {
                throw new UpdateException("Datei nicht schreibbar: {$target} – bitte Schreibrechte (z. B. 644) für den Webserver-Benutzer setzen.");
            }
            if (!is_writable(dirname($target))) {
                throw new UpdateException('Verzeichnis nicht schreibbar: ' . dirname($target) . ' – bitte Schreibrechte (z. B. 755) für den Webserver-Benutzer setzen.');
            }
            return;
        }
        $dir = dirname($target);
        while (!is_dir($dir) && $dir !== dirname($dir)) {
            $dir = dirname($dir);
        }
        if (!is_writable($dir)) {
            throw new UpdateException("Verzeichnis nicht schreibbar: {$dir} – bitte Schreibrechte (z. B. 755) für den Webserver-Benutzer setzen.");
        }
    }
}
