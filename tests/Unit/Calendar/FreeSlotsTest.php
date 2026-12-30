<?php
declare(strict_types=1);

namespace Tests\Unit\Calendar;

use App\Calendar\Calendar;
use PHPUnit\Framework\TestCase;

final class FreeSlotsTest extends TestCase
{
    public function testSkipsBusyTimesWeekendsAndKeepsBuffer(): void
    {
        $tz = 'Europe/Berlin';
        // Freitag, 18.12.2026, 16:30 Berlin
        $now = (new \DateTimeImmutable('2026-12-18 16:30', new \DateTimeZone($tz)))->getTimestamp();
        $at = static fn (string $s) => (new \DateTimeImmutable($s, new \DateTimeZone($tz)))->getTimestamp();
        // Montag 9–10:30 belegt
        $busy = [[$at('2026-12-21 09:00'), $at('2026-12-21 10:30')]];
        $slots = Calendar::freeSlots(60, 7, 4, 9, 17, $busy, $now, 2, $tz);
        $this->assertCount(4, $slots);
        // erster Vorschlag: Montag, nach dem Termin plus 15 Minuten Luft → 11:00
        $this->assertSame('2026-12-21T10:00:00Z', $slots[0]['start']);
        $this->assertSame('2026-12-21T11:00:00Z', $slots[0]['end']);
        foreach ($slots as $s) {
            $local = (new \DateTimeImmutable($s['start']))->setTimezone(new \DateTimeZone($tz));
            $this->assertLessThan(6, (int) $local->format('N'), 'kein Wochenende');
            $this->assertGreaterThanOrEqual(9, (int) $local->format('G'));
        }
        // höchstens zwei Vorschläge je Tag
        $days = array_count_values(array_map(static fn ($s) => substr($s['start'], 0, 10), $slots));
        $this->assertLessThanOrEqual(2, max($days));
    }

    public function testFullDayLeavesNoSlot(): void
    {
        $tz = 'Europe/Berlin';
        $now = (new \DateTimeImmutable('2026-12-20 12:00', new \DateTimeZone($tz)))->getTimestamp();
        $busy = [[(new \DateTimeImmutable('2026-12-21 08:00', new \DateTimeZone($tz)))->getTimestamp(), (new \DateTimeImmutable('2026-12-21 18:00', new \DateTimeZone($tz)))->getTimestamp()]];
        $slots = Calendar::freeSlots(30, 1, 3, 9, 17, $busy, $now, 3, $tz);
        $this->assertNotEmpty($slots);
        $this->assertStringStartsWith('2026-12-22', $slots[0]['start']);
    }

    public function testBookingPageListsEveryFreeHalfHourOnChosenWeekdays(): void
    {
        $tz = 'Europe/Berlin';
        // Sonntag, 20.12.2026, 12:00 Berlin; Montag 10–11 belegt
        $now = (new \DateTimeImmutable('2026-12-20 12:00', new \DateTimeZone($tz)))->getTimestamp();
        $at = static fn (string $s) => (new \DateTimeImmutable($s, new \DateTimeZone($tz)))->getTimestamp();
        $busy = [[$at('2026-12-21 10:00'), $at('2026-12-21 11:00')]];
        // nur montags und samstags, 9–12 Uhr, eine Woche
        $slots = Calendar::freeSlots(30, 7, 500, 9, 12, $busy, $now, 100, $tz, false, '16');
        $local = array_map(static fn ($s) => (new \DateTimeImmutable($s['start']))->setTimezone(new \DateTimeZone($tz))->format('D H:i'), $slots);
        // Montag: 9:00 und 9:15-Luft → nur 9:00; nach dem Termin ab 11:15 → 11:30. Samstag: 9:00–11:30 lückenlos
        $this->assertSame(['Mon 09:00', 'Mon 11:30', 'Sat 09:00', 'Sat 09:30', 'Sat 10:00', 'Sat 10:30', 'Sat 11:00', 'Sat 11:30'], $local);
    }
}
