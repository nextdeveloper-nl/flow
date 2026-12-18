<?php

namespace NextDeveloper\Flow\Tests\Unit;

use NextDeveloper\Flow\Services\ItemOwnerService;
use PHPUnit\Framework\TestCase;

/**
 * Pure ownership rules. The server-side rejection through the API, "assign to me and move" and the
 * unassigned filter need a database and are not covered here.
 */
class ItemOwnerServiceTest extends TestCase
{
    public function test_stage_without_the_rule_accepts_unowned_cards(): void
    {
        $this->assertTrue(ItemOwnerService::entryAllowed(false, null));
        $this->assertTrue(ItemOwnerService::entryAllowed(false, 5));
    }

    public function test_stage_requiring_an_owner_rejects_unowned_cards(): void
    {
        $this->assertFalse(ItemOwnerService::entryAllowed(true, null));
        $this->assertTrue(ItemOwnerService::entryAllowed(true, 5));
    }

    public function test_blocked_message_names_the_stage(): void
    {
        $this->assertSame(
            "Stage 'Review' requires an owner. Assign the task to someone first.",
            ItemOwnerService::blockedMessage('Review')
        );
    }

    public function test_owner_event_row(): void
    {
        $row = ItemOwnerService::eventRow(10, 3, null, 7, 7);

        $this->assertSame(10, $row['flow_item_id']);
        $this->assertNull($row['from_iam_user_id']);
        $this->assertSame(7, $row['to_iam_user_id']);
        $this->assertSame(7, $row['changed_by_iam_user_id']);
        $this->assertSame(3, $row['iam_account_id']);
    }
}
