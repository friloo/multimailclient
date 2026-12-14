<?php
declare(strict_types=1);

namespace Tests\Unit\Calendar;

use App\Calendar\Recurrence;
use PHPUnit\Framework\TestCase;

final class RecurrenceTest extends TestCase
{
    public function testWeeklyKeepsLocalTimeAcrossDst(): void
    {
        // Montags 09:00 Berlin, über die Umstellung Ende März
        $occ = Recurrence::occurrences('2027-03-15 08:00:00', 3600, 'FREQ=WEEKLY;BYDAY=MO;COUNT=4', 'Europe/Berlin', false, [], '2027-03-01 00:00:00', '2027-05-01 00:00:00');
        self::assertSame(['2027-03-15 08:00:00', '2027-03-22 08:00:00', '2027-03-29 07:00:00', '2027-04-05 07:00:00'], $occ);
    }

    public function testMonthlyOn31stSkipsShortMonths(): void
    {
        $occ = Recurrence::occurrences('2027-01-31 09:00:00', 0, 'FREQ=MONTHLY', 'UTC', false, [], '2027-01-01 00:00:00', '2027-06-01 00:00:00');
        self::assertSame(['2027-01-31 09:00:00', '2027-03-31 09:00:00', '2027-05-31 09:00:00'], $occ);
    }

    public function testExdateAndUntil(): void
    {
        $occ = Recurrence::occurrences('2027-01-04 10:00:00', 0, 'FREQ=DAILY;UNTIL=20270107T235959Z', 'UTC', false, ['2027-01-05 10:00:00'], '2027-01-01 00:00:00', '2027-02-01 00:00:00');
        self::assertSame(['2027-01-04 10:00:00', '2027-01-06 10:00:00', '2027-01-07 10:00:00'], $occ);
    }

    public function testNthWeekday(): void
    {
        $occ = Recurrence::occurrences('2027-01-29 10:00:00', 0, 'FREQ=MONTHLY;BYDAY=-1FR;COUNT=3', 'UTC', false, [], '2027-01-01 00:00:00', '2027-12-31 00:00:00');
        self::assertSame(['2027-01-29 10:00:00', '2027-02-26 10:00:00', '2027-03-26 10:00:00'], $occ);
    }

    public function testDescribe(): void
    {
        self::assertSame('jede Woche am Mo, Mi', Recurrence::describe('FREQ=WEEKLY;BYDAY=MO,WE'));
        self::assertStringStartsWith('alle 2 Wochen', Recurrence::describe('FREQ=WEEKLY;INTERVAL=2'));
    }
}
