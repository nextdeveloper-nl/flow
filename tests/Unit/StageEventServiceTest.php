<?php

namespace NextDeveloper\Flow\Tests\Unit;

use NextDeveloper\Flow\Services\StageEventService;
use PHPUnit\Framework\TestCase;

/**
 * Shape of the stage event row. Writing it (and the "every move path logs, reorder does not" rule,
 * which holds because only ItemsService's real stage-change branches call record()) needs a database.
 */
class StageEventServiceTest extends TestCase
{
    public function test_creation_event_has_no_from_stage(): void
    {
        $row = StageEventService::buildRow(1, 2, null, 5, 9, null, null, true);

        $this->assertNull($row['from_stage_id']);
        $this->assertSame(5, $row['to_stage_id']);
        $this->assertSame(9, $row['moved_by_iam_user_id']);
        $this->assertFalse($row['is_backfilled']);
    }

    public function test_automation_move_has_automation_and_no_user(): void
    {
        $row = StageEventService::buildRow(1, 2, 4, 5, null, 77, '2026-12-19 10:00:00', true);

        $this->assertNull($row['moved_by_iam_user_id']);
        $this->assertSame(77, $row['flow_automation_id']);
        $this->assertSame('2026-12-19 10:00:00', $row['moved_at']);
    }

    public function test_event_columns_are_left_out_before_the_ddl(): void
    {
        $row = StageEventService::buildRow(1, 2, 4, 5, 9, 77, null, false);

        $this->assertArrayNotHasKey('flow_automation_id', $row);
        $this->assertArrayNotHasKey('is_backfilled', $row);
    }
}
