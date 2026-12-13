<?php
declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Mcp\McpError;
use App\Mcp\Tokens;
use PHPUnit\Framework\TestCase;

final class McpErrorTest extends TestCase
{
    public function testCodeAndMessage(): void
    {
        $e = new McpError(-32601, 'Method not found');
        $this->assertSame(-32601, $e->getCode());
        $this->assertSame('Method not found', $e->getMessage());
    }

    public function testNoSendScopeExists(): void
    {
        // Senden ist über die KI-Schnittstelle bewusst unmöglich.
        $this->assertSame(['read', 'organize', 'draft', 'unsubscribe'], array_keys(Tokens::SCOPES));
    }
}
