<?php
declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Core\Settings;
use App\Support\HealthAlerts;
use App\Support\MorningMail;
use Tests\TestCase;

/** Systemzustand meldet sich selbst: erst nach zwei Prüfungen, jedes Problem einmal, nach Behebung wieder. */
final class HealthAlertsTest extends TestCase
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

    private static function c(string $label, string $status, string $value = 'x'): array
    {
        return ['group' => 'Konten', 'label' => $label, 'status' => $status, 'value' => $value, 'hint' => ''];
    }

    public function testAlertsOncePersistentProblemsOnly(): void
    {
        $t = 1_800_000_000;
        $bad = [self::c('Büro', 'bad', 'Fehler beim Abruf'), self::c('Privat', 'warn'), self::c('Info', 'ok')];
        self::assertSame([], HealthAlerts::run($t, $bad, false), 'erste Prüfung: nur vormerken (kurzer Aussetzer?)');
        self::assertSame(['Konten · Büro: Fehler beim Abruf'], HealthAlerts::run($t + 900, $bad, false), 'besteht weiter → melden');
        self::assertSame([], HealthAlerts::run($t + 1800, $bad, false), 'nur einmal');
        // Gelb wird nie per Push gemeldet
        self::assertSame([], HealthAlerts::run($t + 2700, [self::c('Privat', 'warn')], false), 'behoben');
        self::assertSame([], HealthAlerts::run($t + 3600, $bad, false));
        self::assertSame(['Konten · Büro: Fehler beim Abruf'], HealthAlerts::run($t + 4500, $bad, false), 'wieder da → neue Meldung');
    }

    public function testSwitchedOffAndThrottled(): void
    {
        $t = 1_800_000_000;
        Settings::set('health_alerts', false);
        HealthAlerts::run($t, [self::c('Büro', 'bad')], false);
        self::assertSame([], HealthAlerts::run($t + 900, [self::c('Büro', 'bad')], false));
        self::assertNull(Settings::get('health_alert_state'));
        // Ohne vorgegebene Prüfungen läuft es höchstens alle 15 Minuten
        Settings::set('health_alerts', true);
        Settings::set('health_alert_checked', $t);
        self::assertSame([], HealthAlerts::run($t + 60));
        self::assertSame($t, Settings::get('health_alert_checked'));
    }

    public function testMorningMailNamesProblems(): void
    {
        $now = new \DateTimeImmutable('2026-12-14 07:05', new \DateTimeZone('Europe/Berlin'));
        $data = ['list' => ['total' => 0, 'items' => []], 'mails' => [], 'events' => []];
        $r = MorningMail::render($now, $data, null, 0, [], [self::c('Büro', 'bad', 'Fehler beim Abruf'), self::c('Privat', 'warn', 'Postfach zu 92 % voll')]);
        self::assertStringContainsString('SYSTEMZUSTAND: EIN PROBLEM', $r['text']);
        self::assertStringContainsString('Konten · Privat: Postfach zu 92 % voll', $r['text']);
        self::assertStringContainsString('#fef2f2', $r['html']);
        $r = MorningMail::render($now, $data, null, 0, []);
        self::assertStringNotContainsString('SYSTEMZUSTAND', $r['text']);
    }
}
