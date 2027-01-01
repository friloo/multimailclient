<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use PHPUnit\Framework\TestCase;

final class LogoTest extends TestCase
{
    public function testSchriftzugInPhpUndJsGleich(): void
    {
        $root = dirname(__DIR__, 3);
        $svg = trim((string) file_get_contents($root . '/assets/img/logo.svg'));
        $js = (string) file_get_contents($root . '/assets/js/logo.js');
        self::assertStringStartsWith('<svg ', $svg);
        self::assertStringContainsString('aria-label="MultiMail"', $svg);
        self::assertStringContainsString("'" . $svg . "'", $js, 'assets/js/logo.js muss dieselbe Grafik enthalten wie assets/img/logo.svg');
        self::assertSame($svg, logo());
    }
}
