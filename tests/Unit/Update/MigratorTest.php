<?php
declare(strict_types=1);

namespace Tests\Unit\Update;

use App\Database\Migrator;
use App\Update\AutoMigrator;
use Tests\TestCase;

final class MigratorTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = $this->tmp . '/migrations';
        mkdir($this->dir);
        $this->addMigration('2026_01_01_000001_a.php', 'CREATE TABLE #__a (id INTEGER)');
        $this->addMigration('2026_01_02_000001_b.php', 'CREATE TABLE #__b (id INTEGER)');
    }

    private function addMigration(string $name, string $sql): void
    {
        file_put_contents("{$this->dir}/{$name}", "<?php return function (App\\Core\\Database \$db): void { \$db->exec('{$sql}'); };");
    }

    public function testCountsAppliedMigrations(): void
    {
        $db = $this->sqlite('p_');
        $m = new Migrator($db, $this->dir);
        $this->assertCount(2, $m->pending());
        $this->assertSame(2, $m->run());
        $this->assertSame(0, $m->run(), 'Zweiter Lauf hat nichts zu tun');

        $this->addMigration('2026_01_03_000001_c.php', 'CREATE TABLE #__c (id INTEGER)');
        $this->assertSame(1, $m->run());
        $this->assertSame(3, (int) $db->value('SELECT COUNT(*) FROM #__migrations'));
        $this->assertNotNull($db->value("SELECT name FROM sqlite_master WHERE name = 'p_c'"), 'Präfix wird ersetzt');

        $status = $m->status();
        $this->assertSame(['2026_01_01_000001_a.php', '2026_01_02_000001_b.php', '2026_01_03_000001_c.php'], array_column($status, 'name'));
        $this->assertSame([true, true, true], array_column($status, 'applied'));
    }

    public function testParallelRunIsNoError(): void
    {
        // Während „c“ läuft, trägt ein anderer Prozess „c“ und „d“ als erledigt ein (Update + Seitenaufruf gleichzeitig).
        file_put_contents("{$this->dir}/2026_01_03_000001_c.php", "<?php return function (App\\Core\\Database \$db): void {"
            . " \$db->exec('CREATE TABLE #__c (id INTEGER)');"
            . " \$db->insert('migrations', ['name' => '2026_01_03_000001_c.php', 'applied_at' => '2026-01-01 00:00:00']);"
            . " \$db->insert('migrations', ['name' => '2026_01_04_000001_d.php', 'applied_at' => '2026-01-01 00:00:00']); };");
        $this->addMigration('2026_01_04_000001_d.php', 'KAPUTT');
        $db = $this->sqlite('p_');
        $m = new Migrator($db, $this->dir);
        $this->assertSame(3, $m->run(), '„d“ wird übersprungen, doppelter Eintrag von „c“ ist kein Fehler');
        $this->assertSame([], $m->pending());
    }

    public function testRunLockedRemembersFingerprint(): void
    {
        $db = $this->sqlite('p_');
        $storage = $this->tmp . '/storage';
        @mkdir($storage);
        $this->assertSame(2, AutoMigrator::runLocked(new Migrator($db, $this->dir), $this->dir, $storage));
        $this->assertSame(Migrator::fingerprintOf($this->dir), trim((string) file_get_contents($storage . '/.migrations-fingerprint')));
        $this->assertSame(0, AutoMigrator::runLocked(new Migrator($db, $this->dir), $this->dir, $storage));
    }

    public function testFailingMigrationIsReported(): void
    {
        $this->addMigration('2026_01_03_000001_bad.php', 'KAPUTT');
        $m = new Migrator($this->sqlite(), $this->dir);
        try {
            $m->run();
            $this->fail('Kein Fehler.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('bad.php', $e->getMessage());
        }
        $this->assertSame(['2026_01_03_000001_bad.php'], $m->pending());
    }

    public function testFingerprintChangesWithFileNames(): void
    {
        $a = Migrator::fingerprintOf($this->dir);
        $this->assertSame($a, Migrator::fingerprintOf($this->dir));
        $this->addMigration('2026_02_01_000001_x.php', 'SELECT 1');
        $this->assertNotSame($a, Migrator::fingerprintOf($this->dir));
    }

    public function testAutoMigratorRunsOnlyOnFingerprintChange(): void
    {
        $storage = $this->tmp . '/storage';
        $m = new Migrator($this->sqlite(), $this->dir);
        $this->assertSame(2, AutoMigrator::run($m, $this->dir, $storage, true));
        $this->assertFileExists($storage . '/.migrations-fingerprint');
        $this->assertSame(0, AutoMigrator::run($m, $this->dir, $storage, true), 'Gleicher Fingerabdruck → kein Lauf');

        $this->addMigration('2026_01_03_000001_c.php', 'CREATE TABLE #__c (id INTEGER)');
        $this->assertSame(1, AutoMigrator::run($m, $this->dir, $storage, true));
    }

    public function testAutoMigratorSkipsInTestsAndWhenNotInstalled(): void
    {
        $this->assertNull(AutoMigrator::run(new Migrator($this->sqlite(), $this->dir), $this->dir, $this->tmp . '/storage'));
    }

    public function testAutoMigratorLogsErrorsInsteadOfThrowing(): void
    {
        $this->addMigration('2026_01_03_000001_bad.php', 'KAPUTT');
        $storage = $this->tmp . '/storage';
        $m = new Migrator($this->sqlite(), $this->dir);
        $this->assertNull(AutoMigrator::run($m, $this->dir, $storage, true));
        $this->assertFileExists($storage . '/.migrations-failed');
        $this->assertFileDoesNotExist($storage . '/.migrations-fingerprint');
        // Sperrfrist: nicht bei jedem Request erneut versuchen
        $this->assertNull(AutoMigrator::run($m, $this->dir, $storage, true));
    }

    public function testAutoMigratorRespectsLock(): void
    {
        $storage = $this->tmp . '/storage';
        $lock = fopen($storage . '/.migrate.lock', 'c');
        flock($lock, LOCK_EX);
        try {
            // flock ist pro Prozess-Handle exklusiv – ein zweites Handle bekommt die Sperre nicht.
            $this->assertNull(AutoMigrator::run(new Migrator($this->sqlite(), $this->dir), $this->dir, $storage, true));
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function testShippedMigrationsAreLoadable(): void
    {
        foreach (glob(MMC_ROOT . '/migrations/*.php') as $file) {
            $this->assertIsCallable(require $file, basename($file));
        }
    }
}
