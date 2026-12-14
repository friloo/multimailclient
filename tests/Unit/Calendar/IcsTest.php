<?php
declare(strict_types=1);

namespace Tests\Unit\Calendar;

use App\Calendar\Ics;
use PHPUnit\Framework\TestCase;

final class IcsTest extends TestCase
{
    private const OUTLOOK = "BEGIN:VCALENDAR\r\nMETHOD:REQUEST\r\nPRODID:Microsoft Exchange Server 2010\r\nVERSION:2.0\r\n"
        . "BEGIN:VTIMEZONE\r\nTZID:W. Europe Standard Time\r\nEND:VTIMEZONE\r\n"
        . "BEGIN:VEVENT\r\nORGANIZER;CN=Max Mustermann:mailto:max@kunde.example\r\n"
        . "ATTENDEE;ROLE=REQ-PARTICIPANT;PARTSTAT=NEEDS-ACTION;RSVP=TRUE;CN=Lena Schmidt:mailto:lena@firma.example\r\n"
        . "SUMMARY;LANGUAGE=de-DE:Abstimmung\\, Logo-Relaunch\r\n"
        . "DTSTART;TZID=W. Europe Standard Time:20261217T100000\r\nDTEND;TZID=W. Europe Standard Time:20261217T113000\r\n"
        . "UID:040000008200E00074C5B7101A82E008\r\nSEQUENCE:2\r\nLOCATION:Raum 2\r\n"
        . "DESCRIPTION:Erste Zeile\\nzweite Zeile mit einem sehr langen Text\\, der gefaltet wurde und \r\n weitergeht\r\n"
        . "END:VEVENT\r\nEND:VCALENDAR\r\n";

    public function testParsesOutlookInvitationWithWindowsZone(): void
    {
        $r = Ics::parse(self::OUTLOOK);
        self::assertSame('REQUEST', $r['method']);
        self::assertCount(1, $r['events']);
        $e = $r['events'][0];
        self::assertSame('Abstimmung, Logo-Relaunch', $e['summary']);
        self::assertSame('2026-12-17 09:00:00', $e['start']); // 10:00 Berlin = 09:00 UTC (Winterzeit)
        self::assertSame('2026-12-17 10:30:00', $e['end']);
        self::assertFalse($e['all_day']);
        self::assertSame(2, $e['sequence']);
        self::assertSame('max@kunde.example', $e['organizer']['email']);
        self::assertSame('lena@firma.example', $e['attendees'][0]['email']);
        self::assertSame('NEEDS-ACTION', $e['attendees'][0]['partstat']);
        self::assertStringContainsString("zweite Zeile mit einem sehr langen Text, der gefaltet wurde und weitergeht", $e['description']);
    }

    public function testAllDayAndDuration(): void
    {
        $ics = "BEGIN:VCALENDAR\nBEGIN:VEVENT\nUID:a\nDTSTART;VALUE=DATE:20270101\nSUMMARY:Neujahr\nEND:VEVENT\n"
            . "BEGIN:VEVENT\nUID:b\nDTSTART:20270105T080000Z\nDURATION:PT1H30M\nEND:VEVENT\nEND:VCALENDAR";
        $ev = Ics::parse($ics)['events'];
        self::assertTrue($ev[0]['all_day']);
        self::assertSame('2027-01-01 00:00:00', $ev[0]['start']);
        self::assertSame('2027-01-02 00:00:00', $ev[0]['end']);
        self::assertSame('2027-01-05 09:30:00', $ev[1]['end']);
    }

    public function testBuildRoundTrip(): void
    {
        $out = Ics::build('REQUEST', [
            'uid' => 'x-1@mmc', 'start' => '2027-03-01 08:00:00', 'end' => '2027-03-01 09:00:00',
            'summary' => 'Planung; Teil 2', 'location' => 'Büro', 'description' => str_repeat('Lang ', 40),
            'rrule' => 'FREQ=WEEKLY;BYDAY=MO', 'sequence' => 1,
            'organizer' => ['email' => 'lena@firma.example', 'name' => 'Lena'],
            'attendees' => [['email' => 'max@kunde.example', 'name' => 'Max "M"']],
        ]);
        foreach (explode("\r\n", $out) as $line) {
            self::assertLessThanOrEqual(75, strlen($line));
        }
        self::assertStringContainsString("RSVP=TRUE", $out);
        $e = Ics::parse($out)['events'][0];
        self::assertSame('Planung; Teil 2', $e['summary']);
        self::assertSame('FREQ=WEEKLY;BYDAY=MO', $e['rrule']);
        self::assertSame('2027-03-01 08:00:00', $e['start']);
        self::assertSame(trim(str_repeat('Lang ', 40)), trim($e['description']));

        $cancel = Ics::build('CANCEL', ['uid' => 'x-1@mmc', 'start' => '2027-03-01 08:00:00', 'end' => '2027-03-01 09:00:00']);
        self::assertStringContainsString('STATUS:CANCELLED', $cancel);
    }

    public function testBuildWritesExdatesAndRecurrenceId(): void
    {
        $series = Ics::build('REQUEST', ['uid' => 's-1@mmc', 'start' => '2027-03-01 08:00:00', 'end' => '2027-03-01 09:00:00',
            'rrule' => 'FREQ=WEEKLY', 'exdates' => ['2027-03-08 08:00:00']]);
        $this->assertStringContainsString("EXDATE:20270308T080000Z\r\n", $series);
        $one = Ics::build('CANCEL', ['uid' => 's-1@mmc', 'start' => '2027-03-15 08:00:00', 'end' => '2027-03-15 09:00:00', 'recurrence_id' => '2027-03-15 08:00:00']);
        $this->assertStringContainsString("RECURRENCE-ID:20270315T080000Z\r\n", $one);
        $this->assertStringNotContainsString('EXDATE', $one);
        $day = Ics::build('CANCEL', ['uid' => 's-2@mmc', 'all_day' => true, 'start' => '2027-03-15', 'end' => '2027-03-16', 'recurrence_id' => '2027-03-15 00:00:00']);
        $this->assertStringContainsString("RECURRENCE-ID;VALUE=DATE:20270315\r\n", $day);
        $parsed = Ics::parse($series);
        $ev = ($parsed['events'] ?? $parsed)[0];
        $this->assertContains('2027-03-08 08:00:00', $ev['exdates']);
    }
}
