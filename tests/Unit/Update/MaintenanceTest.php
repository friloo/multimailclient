<?php
declare(strict_types=1);

namespace Tests\Unit\Update;

use App\Update\Maintenance;
use Tests\TestCase;

final class MaintenanceTest extends TestCase
{
    public function testActivateAndDeactivate(): void
    {
        $file = $this->tmp . '/storage/.maintenance';
        $m = new Maintenance($file);
        $this->assertFalse($m->isActive());

        $m->activate(600);
        $this->assertTrue($m->isActive());
        $data = json_decode((string) file_get_contents($file), true);
        $this->assertArrayHasKey('since', $data);
        $this->assertSame($data['since'] + 600, $data['until']);

        $m->deactivate();
        $this->assertFalse($m->isActive());
        $this->assertFileDoesNotExist($file);
    }

    public function testSelfHealsWhenExpired(): void
    {
        $file = $this->tmp . '/storage/.maintenance';
        $m = new Maintenance($file);
        $m->activate(60);
        $this->assertTrue($m->isActive(time() + 30));
        // Update abgestürzt, "until" verstrichen → Flag verschwindet beim Prüfen
        $this->assertFalse($m->isActive(time() + 61));
        $this->assertFileDoesNotExist($file);
    }

    public function testBrokenFlagFileHealsToo(): void
    {
        $file = $this->tmp . '/storage/.maintenance';
        file_put_contents($file, 'kaputt');
        $this->assertFalse((new Maintenance($file))->isActive());
        $this->assertFileDoesNotExist($file);
    }

    public function testRetryAfterIsBounded(): void
    {
        $m = new Maintenance($this->tmp . '/storage/.maintenance');
        $m->activate(600);
        $this->assertSame(120, $m->retryAfter());
        $this->assertSame(5, $m->retryAfter(time() + 599));
    }
}
