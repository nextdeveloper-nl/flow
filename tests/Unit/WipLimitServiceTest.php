<?php

namespace NextDeveloper\Flow\Tests\Unit;

use NextDeveloper\Flow\Services\WipLimitService;
use PHPUnit\Framework\TestCase;

/**
 * Pure rules of the stage WIP limit: no database, no framework.
 * The lock / concurrency behaviour is in tests/Feature/WipLimitEntryTest.php (needs a database).
 */
class WipLimitServiceTest extends TestCase
{
    public function test_null_limit_never_restricts(): void
    {
        $this->assertSame('ok', WipLimitService::decide(null, 'hard', 500));
        $this->assertSame('ok', WipLimitService::decide(null, 'soft', 0));
    }

    public function test_entry_up_to_the_limit_is_ok(): void
    {
        // limit 3: the 1st, 2nd and 3rd card may enter.
        $this->assertSame('ok', WipLimitService::decide(3, 'hard', 0));
        $this->assertSame('ok', WipLimitService::decide(3, 'hard', 2));
    }

    public function test_hard_mode_blocks_the_card_over_the_limit(): void
    {
        $this->assertSame('block', WipLimitService::decide(3, 'hard', 3));
        $this->assertSame('block', WipLimitService::decide(3, 'hard', 7)); // limit was lowered below the count
    }

    public function test_soft_mode_warns_but_allows(): void
    {
        $this->assertSame('warn', WipLimitService::decide(3, 'soft', 3));
        $this->assertSame('warn', WipLimitService::decide(3, null, 3)); // unknown mode behaves like soft
    }

    public function test_column_state_for_the_header(): void
    {
        $this->assertSame('none', WipLimitService::state(null, 9));
        $this->assertSame('under', WipLimitService::state(3, 2));
        $this->assertSame('at', WipLimitService::state(3, 3));
        $this->assertSame('over', WipLimitService::state(3, 5)); // soft mode, or limit lowered
    }

    public function test_blocked_message(): void
    {
        $this->assertSame(
            "Stage 'In progress' is at its WIP limit (3). Move or finish a task first.",
            WipLimitService::blockedMessage('In progress', 3)
        );
    }

    public function test_suggestion_is_ceil_of_throughput_times_target_with_minimum_one(): void
    {
        $this->assertSame(5, WipLimitService::suggestionFor(1.2, 4.0)); // 4.8 -> 5
        $this->assertSame(1, WipLimitService::suggestionFor(0.01, 2.0)); // 0.02 -> min 1
    }

    public function test_no_data_no_suggestion(): void
    {
        $this->assertNull(WipLimitService::suggestionFor(null, 4.0));
        $this->assertNull(WipLimitService::suggestionFor(1.0, null));
        $this->assertNull(WipLimitService::suggestionFor(0.0, 4.0));
    }
}
