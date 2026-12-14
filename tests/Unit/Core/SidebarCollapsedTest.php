<?php
declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Http\SettingsController;
use Tests\TestCase;

/** Eingeklappte Bereiche der Seitenleiste: nur kurze, harmlose Schlüssel, ohne Dubletten. */
final class SidebarCollapsedTest extends TestCase
{
    public function testKeysAreFilteredAndDeduplicated(): void
    {
        self::assertSame(['3', 'd:firma.de', 'searches'], SettingsController::collapsedKeys([3, 'd:firma.de', 'searches', '3', '<b>', '', ['x']]));
        self::assertSame([], SettingsController::collapsedKeys('kaputt'));
        self::assertCount(200, SettingsController::collapsedKeys(range(1, 500)));
    }
}
