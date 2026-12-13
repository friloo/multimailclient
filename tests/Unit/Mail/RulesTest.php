<?php
declare(strict_types=1);

namespace Tests\Unit\Mail;

use App\Mail\Rules;
use PHPUnit\Framework\TestCase;

final class RulesTest extends TestCase
{
    private static function msg(int $id, array $o = []): array
    {
        return $o + [
            'id' => $id, 'account_id' => 1, 'folder_id' => 10, 'subject' => 'Ihre Rechnung Nr. 4711',
            'from_name' => 'Druckerei Wellenschlag', 'from_email' => 'rechnung@druckerei.example',
            'to_list' => json_encode([['name' => 'Lena', 'email' => 'lena@nordlicht.example']]), 'cc_list' => '[]',
            'list_id' => null, 'seen' => 0, 'flagged' => 0,
        ];
    }

    private static function rule(int $id, array $conds, array $actions, array $o = []): array
    {
        return $o + ['id' => $id, 'account_id' => null, 'match_all' => true, 'conditions' => $conds, 'actions' => $actions + ['move' => null, 'mark_read' => false, 'flag' => false], 'enabled' => true];
    }

    public function testOperators(): void
    {
        $m = self::msg(1);
        $c = static fn ($field, $op, $value) => Rules::matches(self::rule(1, [compact('field', 'op', 'value')], []), $m);
        self::assertTrue($c('from', 'contains', 'DRUCKEREI'));
        self::assertTrue($c('from', 'ends_with', '@druckerei.example'));
        self::assertTrue($c('from', 'equals', 'rechnung@druckerei.example'));
        self::assertFalse($c('from', 'equals', 'druckerei.example'));
        self::assertTrue($c('subject', 'contains', 'rechnung'));
        self::assertTrue($c('subject', 'not_contains', 'mahnung'));
        self::assertFalse($c('subject', 'not_contains', 'rechnung'));
        self::assertTrue($c('to', 'contains', 'lena@'));
        self::assertFalse($c('list', 'contains', 'news'));
    }

    public function testAllVersusAnyAndAccount(): void
    {
        $conds = [['field' => 'from', 'op' => 'contains', 'value' => 'druckerei'], ['field' => 'subject', 'op' => 'contains', 'value' => 'angebot']];
        self::assertFalse(Rules::matches(self::rule(1, $conds, []), self::msg(1)));
        self::assertTrue(Rules::matches(self::rule(1, $conds, [], ['match_all' => false]), self::msg(1)));
        $one = [['field' => 'from', 'op' => 'contains', 'value' => 'druckerei']];
        self::assertFalse(Rules::matches(self::rule(1, $one, [], ['account_id' => 2]), self::msg(1)));
        self::assertTrue(Rules::matches(self::rule(1, $one, [], ['account_id' => 1]), self::msg(1)));
    }

    public function testPlanFirstMoveWinsFlagsAccumulate(): void
    {
        $rules = [
            self::rule(1, [['field' => 'from', 'op' => 'ends_with', 'value' => '@druckerei.example']], ['move' => 'folder:20']),
            self::rule(2, [['field' => 'subject', 'op' => 'contains', 'value' => 'rechnung']], ['move' => 'role:archive', 'mark_read' => true]),
            self::rule(3, [['field' => 'subject', 'op' => 'contains', 'value' => 'rechnung']], ['flag' => true]),
        ];
        $plan = Rules::plan($rules, [self::msg(1), self::msg(2, ['from_email' => 'x@other.example', 'from_name' => '']), self::msg(3, ['subject' => 'Hallo', 'from_email' => 'a@b.example', 'from_name' => '']), self::msg(4, ['seen' => 1, 'flagged' => 1])]);
        self::assertSame(['folder:20' => [1, 4], 'role:archive' => [2]], $plan['move']);
        self::assertSame([1, 2], $plan['seen']);
        self::assertSame([1, 2], $plan['flag']);
        self::assertSame([1 => 2, 2 => 3, 3 => 3], $plan['hits']);
        self::assertSame(3, $plan['matched']);
    }
}
