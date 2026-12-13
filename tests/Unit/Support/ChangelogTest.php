<?php
declare(strict_types=1);

namespace Tests\Unit\Support;

use App\App;
use App\Support\Changelog;
use App\Support\Markdown;
use PHPUnit\Framework\TestCase;

final class ChangelogTest extends TestCase
{
    public function testParsesSectionsNewestFirst(): void
    {
        $md = "# Änderungsprotokoll\n\nEinleitung\n\n## 1.1.0\n\n- Neu: Ordner\n- Fix\n\n### Details\n\nmehr\n\n## [1.0.0] – 2026-12-13\n\n- Erste Version\n";
        $s = Changelog::parse($md);
        $this->assertCount(2, $s);
        $this->assertSame('1.1.0', $s[0]['version']);
        $this->assertSame('1.0.0', $s[1]['version']);
        $this->assertSame('[1.0.0] – 2026-12-13', $s[1]['heading']);
        $this->assertStringContainsString('<li>Neu: Ordner</li>', $s[0]['html']);
        $this->assertStringContainsString('Details', $s[0]['html'], '### gehört zum Abschnitt');
        $this->assertStringNotContainsString('Einleitung', $s[0]['text']);
    }

    public function testShippedChangelogMatchesVersionConstant(): void
    {
        $s = Changelog::fromFile(MMC_ROOT . '/CHANGELOG.md');
        $this->assertNotEmpty($s);
        $this->assertSame(App::VERSION, $s[0]['version'], 'Oberster CHANGELOG-Abschnitt muss App::VERSION entsprechen');
        foreach ($s as $section) {
            $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', (string) $section['version']);
        }
    }

    public function testMissingFile(): void
    {
        $this->assertSame([], Changelog::fromFile('/nicht/da.md'));
    }

    public function testMarkdownStripsUnsafeLinksAndEscapes(): void
    {
        $html = Markdown::toHtml("- [Klick](javascript:alert(1)) <script>x</script>\n- [ok](https://example.org/?a=1&b=2) **fett**");
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('href="https://example.org/?a=1&amp;b=2"', $html);
        $this->assertStringContainsString('<strong>fett</strong>', $html);
        $this->assertStringNotContainsString('data:', Markdown::toHtml('[x](data:text/html,abc)'));
        $this->assertStringNotContainsString('href', Markdown::toHtml('[x](vbscript:msgbox)'));
    }
}
