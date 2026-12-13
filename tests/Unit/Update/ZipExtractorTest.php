<?php
declare(strict_types=1);

namespace Tests\Unit\Update;

use App\Update\UpdateException;
use App\Update\ZipExtractor;
use Tests\TestCase;

final class ZipExtractorTest extends TestCase
{
    public function testStripsTopLevelFolder(): void
    {
        $zip = $this->makeZip($this->tmp . '/a.zip', [
            'repo-abc123/' => '',
            'repo-abc123/index.php' => '<?php // neu',
            'repo-abc123/src/App.php' => '<?php',
        ]);
        $staging = $this->tmp . '/staging';
        $n = (new ZipExtractor())->extract($zip, $staging);
        $this->assertSame(2, $n);
        $this->assertFileExists($staging . '/index.php');
        $this->assertFileExists($staging . '/src/App.php');
        $this->assertDirectoryDoesNotExist($staging . '/repo-abc123');
    }

    public function testWithoutCommonFolderNothingIsStripped(): void
    {
        $zip = $this->makeZip($this->tmp . '/b.zip', ['index.php' => 'x', 'src/a.php' => 'y']);
        (new ZipExtractor())->extract($zip, $this->tmp . '/staging');
        $this->assertFileExists($this->tmp . '/staging/src/a.php');
    }

    public function testZipSlipWithDotDotCreatesNothingOutsideStaging(): void
    {
        $zip = $this->makeZip($this->tmp . '/evil.zip', [
            'repo/ok.txt' => 'ok',
            '../evil' => 'böse',
            'repo/../../evil2' => 'böse',
        ]);
        $staging = $this->tmp . '/sub/staging';
        try {
            (new ZipExtractor())->extract($zip, $staging);
            $this->fail('Zip-Slip wurde nicht erkannt.');
        } catch (UpdateException $e) {
            $this->assertStringContainsString('..', $e->getMessage());
        }
        $this->assertFileDoesNotExist($this->tmp . '/sub/evil');
        $this->assertFileDoesNotExist($this->tmp . '/evil');
        $this->assertFileDoesNotExist($this->tmp . '/evil2');
        $this->assertFileDoesNotExist($staging . '/ok.txt', 'Stufe a muss VOR dem ersten Schreiben greifen.');
    }

    /** @dataProvider badNames */
    public function testStageARejectsSuspiciousNames(string $name): void
    {
        $this->expectException(UpdateException::class);
        ZipExtractor::assertSafeName($name);
    }

    public static function badNames(): array
    {
        return [
            ['../evil'], ['a/../../evil'], ['/etc/passwd'], ['C:/Windows/x'], ['c:evil'], ["a\0b"], ['..\\evil'], ['a\\..\\..\\b'],
        ];
    }

    public function testStageBDeletesFileThatEscapesViaSymlinkedDirectory(): void
    {
        // Ein Verzeichnis im Staging zeigt (z. B. durch Altlasten) nach außen.
        $staging = $this->tmp . '/staging';
        mkdir($staging . '/repo', 0777, true);
        mkdir($this->tmp . '/outside');
        symlink($this->tmp . '/outside', $staging . '/link');
        $zip = $this->makeZip($this->tmp . '/c.zip', ['link/evil.php' => 'x', 'other.txt' => 'y']);
        try {
            (new ZipExtractor())->extract($zip, $staging);
            $this->fail('Stufe b hat nicht gegriffen.');
        } catch (UpdateException $e) {
            $this->assertStringContainsString('außerhalb', $e->getMessage());
        }
        $this->assertFileDoesNotExist($this->tmp . '/outside/evil.php');
    }

    public function testNotAZipGivesClearError(): void
    {
        file_put_contents($this->tmp . '/x.zip', '<html>Fehler</html>');
        $this->expectException(UpdateException::class);
        $this->expectExceptionMessageMatches('/kein ZIP/');
        (new ZipExtractor())->extract($this->tmp . '/x.zip', $this->tmp . '/staging');
    }

    public function testCommonTopLevel(): void
    {
        $this->assertSame('r/', ZipExtractor::commonTopLevel(['r/', 'r/a', 'r/b/c']));
        $this->assertSame('', ZipExtractor::commonTopLevel(['r/a', 's/b']));
        $this->assertSame('', ZipExtractor::commonTopLevel(['a.txt', 'r/b']));
    }
}
