<?php

namespace NextDeveloper\Flow\Tests\Unit;

use NextDeveloper\Flow\Helpers\ResponsibleOwnerRule;
use PHPUnit\Framework\TestCase;

/**
 * leo4#1534: the pipeline's responsible person is the default owner of its deals; manual changes and
 * closed deals are kept.
 */
class ResponsibleOwnerRuleTest extends TestCase
{
    private const RESPONSIBLE = 7;

    /**
     * @return array<string, array{0: bool, 1: bool, 2: ?int, 3: bool, 4: ?int, 5: bool}>
     */
    public static function cases(): array
    {
        return [
            'creator owns an open deal' => [false, false, 3, true, 3, true],
            'deal without owner (empty avatar)' => [false, false, null, true, null, true],
            'card in sync, opportunity is not' => [false, false, 7, true, 3, true],
            'opportunity in sync, card is not' => [false, false, 3, true, 7, true],
            'already the responsible person' => [false, false, 7, true, 7, false],
            'owner changed by hand' => [true, false, 3, true, 3, false],
            'manual even when it is the same user' => [true, false, 7, true, 3, false],
            'closed (won or lost) deal' => [false, true, 3, true, 3, false],
            'card without opportunity, other user' => [false, false, 3, false, null, true],
            'card without opportunity, in sync' => [false, false, 7, false, null, false],
        ];
    }

    /**
     * @dataProvider cases
     */
    public function test_which_deals_follow_the_responsible_person(
        bool $manual,
        bool $closed,
        ?int $itemOwner,
        bool $hasObject,
        ?int $objectOwner,
        bool $expected
    ): void {
        $this->assertSame(
            $expected,
            ResponsibleOwnerRule::shouldFollow($manual, $closed, $itemOwner, $hasObject, $objectOwner, self::RESPONSIBLE)
        );
    }
}
