<?php
declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Core\Settings;
use App\Support\Push;
use Tests\TestCase;

/** Knöpfe in Push-Meldungen: signiertes Token je Nachricht, „Später“ = morgen 8 Uhr. */
final class PushActionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $db = $this->sqlite();
        $db->exec('CREATE TABLE t_settings ("key" TEXT PRIMARY KEY, "value" TEXT)');
        Settings::reset();
    }

    protected function tearDown(): void
    {
        Settings::reset();
        parent::tearDown();
    }

    public function testTokenOnlyValidForItsMessageAndAWeek(): void
    {
        $now = 1_800_000_000;
        $tok = Push::actionToken(42, $now);
        self::assertTrue(Push::verifyActionToken(42, $tok, $now));
        self::assertTrue(Push::verifyActionToken(42, $tok, $now + Push::ACTION_TTL - 1));
        self::assertFalse(Push::verifyActionToken(43, $tok, $now), 'andere Nachricht');
        self::assertFalse(Push::verifyActionToken(42, $tok, $now + Push::ACTION_TTL + 1), 'abgelaufen');
        self::assertFalse(Push::verifyActionToken(42, '', $now));
        self::assertFalse(Push::verifyActionToken(42, 'abc.def', $now));
        // Verfallszeit verlängern macht die Signatur ungültig
        [$exp, $sig] = explode('.', $tok);
        self::assertFalse(Push::verifyActionToken(42, ($exp + 100) . '.' . $sig, $now));
        // Neues Geheimnis → alte Tokens ungültig
        Settings::set('push_action_secret', str_repeat('b', 64));
        self::assertFalse(Push::verifyActionToken(42, $tok, $now));
    }

    public function testSnoozeUntilTomorrowEightLocal(): void
    {
        Settings::set('timezone', 'Europe/Berlin');
        $until = Push::snoozeUntil(new \DateTimeImmutable('2026-12-19 22:30:00', new \DateTimeZone('UTC')));
        // 22:30 UTC = 23:30 Berlin am 19. → morgen ist der 20.
        self::assertSame('2026-12-20T08:00:00+01:00', $until->format(DATE_ATOM));
        $until = Push::snoozeUntil(new \DateTimeImmutable('2026-12-19 23:30:00', new \DateTimeZone('UTC')));
        // 23:30 UTC = 00:30 Berlin am 20. → morgen ist der 21.
        self::assertSame('2026-12-21T08:00:00+01:00', $until->format(DATE_ATOM));
    }

    public function testLabelsForAllActions(): void
    {
        self::assertSame(['archive', 'read', 'snooze'], array_column(Push::actionLabels(), 'action'));
    }
}
