<?php
declare(strict_types=1);

namespace Tests\Unit\Update;

use App\Update\Progress;
use Tests\TestCase;

final class ProgressTest extends TestCase
{
    public function testDefaultIsIdle(): void
    {
        $p = new Progress($this->tmp . '/storage/.update-progress');
        $this->assertSame(['pct' => 0, 'step' => 'idle', 'text' => '', 'ts' => 0], $p->get());
        $this->assertFalse($p->isRunning());
    }

    public function testSetAndRunning(): void
    {
        $p = new Progress($this->tmp . '/storage/.update-progress');
        $p->set(50, 'extract', 'Entpacken');
        $g = $p->get();
        $this->assertSame(50, $g['pct']);
        $this->assertSame('extract', $g['step']);
        $this->assertSame('Entpacken', $g['text']);
        $this->assertTrue($p->isRunning());
    }

    public function testStaleRunIsNotRunning(): void
    {
        $p = new Progress($this->tmp . '/storage/.update-progress');
        $p->set(65, 'apply', 'x');
        $this->assertTrue($p->isRunning(time() + Progress::STALE_AFTER - 5));
        $this->assertFalse($p->isRunning(time() + Progress::STALE_AFTER + 1));
    }

    public function testErrorState(): void
    {
        $p = new Progress($this->tmp . '/storage/.update-progress');
        $p->set(20, 'download', 'Lade');
        $p->fail('Proxy nicht erreichbar');
        $g = $p->get();
        $this->assertSame(-1, $g['pct']);
        $this->assertSame('error', $g['step']);
        $this->assertSame('Proxy nicht erreichbar', $g['text']);
        $this->assertFalse($p->isRunning());
    }

    public function testDoneIsNotRunning(): void
    {
        $p = new Progress($this->tmp . '/storage/.update-progress');
        $p->set(100, 'done', 'fertig');
        $this->assertFalse($p->isRunning());
    }

    public function testPercentIsClamped(): void
    {
        $p = new Progress($this->tmp . '/storage/.update-progress');
        $p->set(150, 'x');
        $this->assertSame(100, $p->get()['pct']);
    }
}
