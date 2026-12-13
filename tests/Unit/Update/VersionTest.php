<?php
declare(strict_types=1);

namespace Tests\Unit\Update;

use App\App;
use App\Update\Version;
use Tests\TestCase;

final class VersionTest extends TestCase
{
    private const SHA = 'a1b2c3d4e5f60718293a4b5c6d7e8f9012345678';

    public function testNoFileMeansUnknown(): void
    {
        $v = new Version($this->tmp . '/storage/.version');
        $this->assertNull($v->current());
        $this->assertNull($v->short());
        $this->assertSame(App::VERSION, $v->full());
    }

    public function testSaveAndRead(): void
    {
        $v = new Version($this->tmp . '/storage/.version');
        $v->save(strtoupper(self::SHA) . "\n");
        $this->assertSame(self::SHA, $v->current());
        $this->assertSame('a1b2c3d', $v->short());
        $this->assertSame(App::VERSION . ' (a1b2c3d)', $v->full());
        $this->assertSame(App::VERSION, Version::release());
    }

    public function testDefaultFileLivesInStorage(): void
    {
        (new Version())->save(self::SHA);
        $this->assertFileExists($this->tmp . '/storage/.version');
    }

    /** @dataProvider invalidShas */
    public function testInvalidValuesAreRejected(string $bad): void
    {
        $v = new Version($this->tmp . '/storage/.version');
        try {
            $v->save($bad);
            $this->fail('Ungültige SHA wurde akzeptiert: ' . $bad);
        } catch (\InvalidArgumentException) {
            $this->assertNull($v->current());
        }
    }

    public static function invalidShas(): array
    {
        return [
            'leer' => [''],
            'zu kurz' => ['a1b2c3d'],
            'zu lang' => [self::SHA . 'a'],
            'kein Hex' => [str_repeat('g', 40)],
            'Pfad' => ['../../etc/passwd'],
        ];
    }

    public function testGarbageInFileReadsAsUnknown(): void
    {
        $file = $this->tmp . '/storage/.version';
        file_put_contents($file, "<?php echo 1; ?>\n");
        $this->assertNull((new Version($file))->current());
    }
}
