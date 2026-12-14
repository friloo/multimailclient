<?php
declare(strict_types=1);

namespace Tests\Unit\Mail;

use App\Mail\FolderSuggest;
use PHPUnit\Framework\TestCase;

final class FolderSuggestTest extends TestCase
{
    public function testThreadBeatsSenderAndSingleDomainHitIsTooWeak(): void
    {
        self::assertSame(4, FolderSuggest::fromHistory([
            3 => ['sender' => 2, 'domain' => 3, 'thread' => 0],
            4 => ['sender' => 0, 'domain' => 0, 'thread' => 2],
        ]));
        self::assertSame(3, FolderSuggest::fromHistory([3 => ['sender' => 1, 'domain' => 1, 'thread' => 0]]));
        self::assertNull(FolderSuggest::fromHistory([3 => ['sender' => 0, 'domain' => 1, 'thread' => 0]]));
        self::assertNull(FolderSuggest::fromHistory([]));
    }

    public function testFreemailDomainsAreNotUsedAsHint(): void
    {
        self::assertTrue(FolderSuggest::isFreemail('gmail.com'));
        self::assertTrue(FolderSuggest::isFreemail('web.de'));
        self::assertFalse(FolderSuggest::isFreemail('nordlicht-design.example'));
    }
}
