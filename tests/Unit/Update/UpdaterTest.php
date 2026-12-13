<?php
declare(strict_types=1);

namespace Tests\Unit\Update;

use App\Update\HttpClient;
use App\Update\Maintenance;
use App\Update\Progress;
use App\Update\ProtectedPaths;
use App\Update\UpdateException;
use App\Update\Updater;
use App\Update\UpdaterFactory;
use App\Update\Version;
use Tests\TestCase;

/** Simuliert den Update-Proxy ohne Netz. */
final class FakeHttp extends HttpClient
{
    public array $calls = [];
    public array $json = [];
    public ?string $zipFile = null;
    public array $headers = [];

    public function getJson(string $url, int $timeout = 20): array
    {
        $this->calls[] = $url;
        foreach ($this->json as $prefix => $data) {
            if (str_contains($url, $prefix)) {
                if ($data instanceof \Throwable) {
                    throw $data;
                }
                return $data;
            }
        }
        throw new UpdateException('Update-Server nicht erreichbar.');
    }

    public function download(string $url, string $targetFile, int $timeout = 180): array
    {
        $this->calls[] = $url;
        copy((string) $this->zipFile, $targetFile);
        return $this->headers;
    }
}

final class UpdaterTest extends TestCase
{
    private const SHA = '0123456789abcdef0123456789abcdef01234567';
    private const OLD = 'ffffffffffffffffffffffffffffffffffffffff';

    private FakeHttp $http;
    private string $root;
    private int $migrateCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->http = new FakeHttp();
        $this->root = $this->tmp . '/app';
        mkdir($this->root . '/config', 0777, true);
        file_put_contents($this->root . '/index.php', 'ALT');
        file_put_contents($this->root . '/config/config.php', 'GEHEIM');
        $db = $this->sqlite('t_');
        $db->exec('CREATE TABLE #__audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at TEXT, actor TEXT, action TEXT, details TEXT, ip TEXT)');
    }

    private function updater(int $migrations = 2): Updater
    {
        $this->migrateCalls = 0;
        return new Updater(
            'stable',
            'https://update.example.test/app/',
            $this->http,
            $this->root,
            new Version(),
            new Progress(),
            new Maintenance(),
            new ProtectedPaths(),
            function () use ($migrations): int {
                $this->migrateCalls++;
                return $migrations;
            },
        );
    }

    private function audit(): array
    {
        $rows = \App\Core\Database::get()->all('SELECT * FROM #__audit_log ORDER BY id');
        return array_map(static fn ($r) => ['actor' => $r['actor'], 'action' => $r['action']] + json_decode($r['details'], true), $rows);
    }

    public function testSuccessfulInstall(): void
    {
        (new Version())->save(self::OLD);
        $zip = $this->makeZip($this->tmp . '/u.zip', [
            'app-x/index.php' => 'NEU',
            'app-x/src/New.php' => '<?php',
            'app-x/config/config.php' => 'ÜBERSCHRIEBEN?',
            'app-x/storage/.version' => self::OLD,
        ]);
        $this->http->json['/version'] = ['sha' => self::SHA, 'version' => '1.0.1'];
        $this->http->zipFile = $zip;
        $this->http->headers = ['x-commit-sha' => self::SHA, 'x-content-sha256' => hash_file('sha256', $zip)];

        $res = $this->updater(2)->installUpdate('admin');

        $this->assertSame(self::SHA, $res['sha']);
        $this->assertSame(2, $res['migrations']);
        $this->assertSame(1, $this->migrateCalls);
        $this->assertSame('NEU', file_get_contents($this->root . '/index.php'));
        $this->assertFileExists($this->root . '/src/New.php');
        $this->assertSame('GEHEIM', file_get_contents($this->root . '/config/config.php'));
        $this->assertSame(self::SHA, (new Version())->current());

        $p = (new Progress())->get();
        $this->assertSame(100, $p['pct']);
        $this->assertSame('done', $p['step']);
        $this->assertFalse((new Maintenance())->isActive(), 'Wartungsmodus muss danach aus sein');
        $this->assertDirectoryDoesNotExist($this->tmp . '/storage/.update-staging');
        $this->assertFileDoesNotExist($this->tmp . '/storage/.update-download.zip');
        $this->assertContains('https://update.example.test/app/zip?ref=' . self::SHA, $this->http->calls);

        $audit = $this->audit();
        $this->assertCount(1, $audit);
        $this->assertSame('update.install', $audit[0]['action']);
        $this->assertSame('success', $audit[0]['result']);
        $this->assertSame('stable', $audit[0]['channel']);
        $this->assertSame(self::SHA, $audit[0]['target_sha']);
        $this->assertSame(2, $audit[0]['migrations']);
        $this->assertSame('admin', $audit[0]['user']);
    }

    public function testNotAZipFailsCleanly(): void
    {
        file_put_contents($this->tmp . '/err.html', '<html>502 Bad Gateway</html>');
        $this->http->json['/version'] = ['sha' => self::SHA];
        $this->http->zipFile = $this->tmp . '/err.html';

        try {
            $this->updater()->installUpdate('admin');
            $this->fail('Kein Fehler.');
        } catch (UpdateException $e) {
            $this->assertStringContainsString('kein ZIP', $e->getMessage());
        }
        $p = (new Progress())->get();
        $this->assertSame(-1, $p['pct']);
        $this->assertSame('error', $p['step']);
        $this->assertFalse((new Maintenance())->isActive());
        $this->assertSame(0, $this->migrateCalls);
        $this->assertSame('ALT', file_get_contents($this->root . '/index.php'));
        $audit = $this->audit();
        $this->assertSame('error', $audit[0]['result']);
        $this->assertSame(self::SHA, $audit[0]['target_sha']);
    }

    public function testChecksumMismatchAborts(): void
    {
        $zip = $this->makeZip($this->tmp . '/u.zip', ['a/index.php' => 'NEU']);
        $this->http->json['/version'] = ['sha' => self::SHA];
        $this->http->zipFile = $zip;
        $this->http->headers = ['x-content-sha256' => str_repeat('0', 64)];
        $this->expectException(UpdateException::class);
        $this->expectExceptionMessageMatches('/Prüfsumme/');
        $this->updater()->installUpdate();
    }

    public function testWrongCommitHeaderAborts(): void
    {
        $zip = $this->makeZip($this->tmp . '/u.zip', ['a/index.php' => 'NEU']);
        $this->http->json['/version'] = ['sha' => self::SHA];
        $this->http->zipFile = $zip;
        $this->http->headers = ['x-commit-sha' => self::OLD];
        $this->expectException(UpdateException::class);
        $this->updater()->installUpdate();
    }

    public function testZipSlipArchiveChangesNothing(): void
    {
        $zip = $this->makeZip($this->tmp . '/u.zip', ['a/index.php' => 'NEU', '../../evil.php' => 'x']);
        $this->http->json['/version'] = ['sha' => self::SHA];
        $this->http->zipFile = $zip;
        try {
            $this->updater()->installUpdate();
            $this->fail('Kein Fehler.');
        } catch (UpdateException) {
        }
        $this->assertSame('ALT', file_get_contents($this->root . '/index.php'));
        $this->assertFileDoesNotExist($this->tmp . '/evil.php');
        $this->assertFileDoesNotExist(dirname($this->tmp) . '/evil.php');
    }

    public function testProxyUnreachable(): void
    {
        try {
            $this->updater()->installUpdate();
            $this->fail('Kein Fehler.');
        } catch (UpdateException $e) {
            $this->assertStringContainsString('nicht erreichbar', $e->getMessage());
        }
        $this->assertFalse((new Maintenance())->isActive());
        $this->assertSame('error', (new Progress())->get()['step']);
    }

    public function testCheckWithoutShaRemembersLatest(): void
    {
        $this->http->json['/check'] = ['has_update' => false, 'latest_sha' => self::SHA];
        $data = $this->updater()->check();
        $this->assertSame('https://update.example.test/app/check', $this->http->calls[0]);
        $this->assertTrue($data['remembered_sha']);
        $this->assertSame(self::SHA, (new Version())->current());
    }

    public function testCheckSendsCurrentSha(): void
    {
        (new Version())->save(self::OLD);
        $this->http->json['/check'] = ['has_update' => true, 'latest_sha' => self::SHA, 'versions_behind' => 3];
        $data = $this->updater()->check();
        $this->assertSame('https://update.example.test/app/check?current_sha=' . self::OLD, $this->http->calls[0]);
        $this->assertTrue($data['has_update']);
        $this->assertSame(self::OLD, (new Version())->current(), 'check() darf den Stand nicht ändern');
    }

    public function testFactoryRejectsUnknownChannel(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        UpdaterFactory::make('nightly', $this->http);
    }

    public function testFactoryKnowsBothChannels(): void
    {
        $ch = UpdaterFactory::channels();
        $this->assertSame('https://update.loheide.cloud/multimailclient', $ch['stable']);
        $this->assertSame('https://update.loheide.cloud/multimailclient-development', $ch['development']);
        $this->assertSame('development', UpdaterFactory::make('development', $this->http)->channel());
    }
}
