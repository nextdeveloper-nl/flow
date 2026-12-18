<?php

namespace NextDeveloper\Flow\Tests\Unit;

use NextDeveloper\Flow\Services\ItemBlockService;
use PHPUnit\Framework\TestCase;

/**
 * Pure blocked-flag rules: the reason check and the SLA pause arithmetic.
 * Counting toward WIP, the filter and "alert once per period" need a database and are not covered here.
 */
class ItemBlockServiceTest extends TestCase
{
    public function test_a_reason_is_required(): void
    {
        $this->assertNotNull(ItemBlockService::validationError(null, null));
        $this->assertNotNull(ItemBlockService::validationError('bored', null));
        $this->assertNull(ItemBlockService::validationError('technical', null));
    }

    public function test_other_needs_a_note(): void
    {
        $this->assertNotNull(ItemBlockService::validationError('other', null));
        $this->assertNotNull(ItemBlockService::validationError('other', '   '));
        $this->assertNull(ItemBlockService::validationError('other', 'Waiting for the permit'));
    }

    public function test_sla_without_blocked_time_is_entered_plus_days(): void
    {
        $deadline = ItemBlockService::slaDeadline('2026-12-01 00:00:00', 3, [], '2026-12-02 00:00:00');

        $this->assertSame('2026-12-04 00:00:00', $deadline->format('Y-m-d H:i:s'));
    }

    public function test_one_closed_blocked_period_pushes_the_deadline_out(): void
    {
        // Blocked for 1 day inside the visit: 3 day SLA becomes 4 days.
        $deadline = ItemBlockService::slaDeadline(
            '2026-12-01 00:00:00', 3,
            [['2026-12-02 00:00:00', '2026-12-03 00:00:00']],
            '2026-12-05 00:00:00'
        );

        $this->assertSame('2026-12-05 00:00:00', $deadline->format('Y-m-d H:i:s'));
    }

    public function test_several_periods_add_up(): void
    {
        $deadline = ItemBlockService::slaDeadline(
            '2026-12-01 00:00:00', 2,
            [['2026-12-01 12:00:00', '2026-12-02 00:00:00'], ['2026-12-03 00:00:00', '2026-12-03 06:00:00']],
            '2026-12-10 00:00:00'
        );

        // 12h + 6h blocked = +18h on top of 2 days.
        $this->assertSame('2026-12-03 18:00:00', $deadline->format('Y-m-d H:i:s'));
    }

    public function test_time_blocked_before_entering_the_stage_does_not_count(): void
    {
        // The card was blocked from Nov 28 to Dec 2 but entered this stage on Dec 1: only Dec 1-2 counts.
        $seconds = ItemBlockService::blockedSeconds('2026-12-01 00:00:00', '2026-12-10 00:00:00', [['2026-11-28 00:00:00', '2026-12-02 00:00:00']]);

        $this->assertSame(86400, $seconds);
    }

    public function test_an_open_period_counts_until_now(): void
    {
        $seconds = ItemBlockService::blockedSeconds('2026-12-01 00:00:00', '2026-12-02 12:00:00', [['2026-12-02 00:00:00', null]]);

        $this->assertSame(12 * 3600, $seconds);
    }
}
