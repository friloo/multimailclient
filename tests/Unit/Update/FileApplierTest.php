<?php
declare(strict_types=1);

namespace Tests\Unit\Update;

use App\Update\FileApplier;
use App\Update\ProtectedPaths;
use Tests\TestCase;

final class FileApplierTest extends TestCase
{
    private function put(string $file, string $content): void
    {
        @mkdir(dirname($file), 0777, true);
        file_put_contents($file, $content);
    }

    public function testProtectedPathsAreSkipped(): void
    {
        $staging = $this->tmp . '/staging';
        $prod = $this->tmp . '/prod';
        foreach (['index.php', 'src/App.php', '.env', 'storage/.version', 'storage/logs/x.log', 'vendor/autoload.php',
            'config/config.php', 'config/channels.php', 'composer.lock', '.git/HEAD', 'node_modules/x/y.js', 'package-lock.json'] as $f) {
            $this->put("{$staging}/{$f}", 'NEU');
        }
        $this->put("{$prod}/.env", 'ALT');
        $this->put("{$prod}/config/config.php", 'ALT');
        $this->put("{$prod}/storage/.version", 'ALT');
        $this->put("{$prod}/index.php", 'ALT');
        $this->put("{$prod}/only-local.txt", 'BLEIBT');

        $res = (new FileApplier(new ProtectedPaths()))->apply($staging, $prod);

        $this->assertSame(['config/channels.php', 'index.php', 'src/App.php'], $res['files']);
        $this->assertSame(3, $res['written']);
        $this->assertSame(9, $res['skipped']);
        $this->assertSame('NEU', file_get_contents("{$prod}/index.php"));
        $this->assertSame('NEU', file_get_contents("{$prod}/src/App.php"));
        $this->assertSame('ALT', file_get_contents("{$prod}/.env"));
        $this->assertSame('ALT', file_get_contents("{$prod}/config/config.php"));
        $this->assertSame('ALT', file_get_contents("{$prod}/storage/.version"));
        $this->assertFileDoesNotExist("{$prod}/vendor/autoload.php");
        $this->assertFileDoesNotExist("{$prod}/.git/HEAD");
        // Nie löschen: lokale Datei bleibt
        $this->assertSame('BLEIBT', file_get_contents("{$prod}/only-local.txt"));
        // Keine Zwischendateien übrig
        $this->assertSame([], glob("{$prod}/*.mmc-new-*") ?: []);
    }

    public function testMatchingRules(): void
    {
        $p = new ProtectedPaths(['storage/', '.env', 'config/local.php']);
        $this->assertTrue($p->isProtected('storage/x'));
        $this->assertTrue($p->isProtected('storage/a/b/c'));
        $this->assertTrue($p->isProtected('.env'));
        $this->assertTrue($p->isProtected('/.env'));
        $this->assertTrue($p->isProtected('config/local.php'));
        $this->assertFalse($p->isProtected('storage.php'), 'Verzeichnisregel darf keine gleichnamige Datei treffen');
        $this->assertFalse($p->isProtected('.env.example'), 'Dateiregel gilt exakt');
        $this->assertFalse($p->isProtected('src/storage/x'));
        $this->assertFalse($p->isProtected('config/local.php.bak'));
    }

    public function testDefaultsContainRequiredPaths(): void
    {
        foreach (['.env', '.git/', 'storage/', 'vendor/', 'node_modules/', 'composer.lock', 'package-lock.json'] as $p) {
            $this->assertContains($p, ProtectedPaths::DEFAULTS);
        }
    }

    public function testNotWritableGivesPermissionHint(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('Als root greifen Dateirechte nicht.');
        }
        $staging = $this->tmp . '/staging';
        $prod = $this->tmp . '/prod';
        $this->put("{$staging}/index.php", 'NEU');
        $this->put("{$prod}/index.php", 'ALT');
        chmod($prod, 0555);
        chmod("{$prod}/index.php", 0444);
        try {
            (new FileApplier(new ProtectedPaths()))->apply($staging, $prod);
            $this->fail('Keine Fehlermeldung.');
        } catch (\App\Update\UpdateException $e) {
            $this->assertStringContainsString('Schreibrechte', $e->getMessage());
        } finally {
            chmod($prod, 0777);
        }
        $this->assertSame('ALT', file_get_contents("{$prod}/index.php"));
    }
}
