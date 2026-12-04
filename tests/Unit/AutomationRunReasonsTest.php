<?php

namespace NextDeveloper\Flow\Tests\Unit;

use NextDeveloper\Flow\Services\AutomationRunsService as Runs;
use PHPUnit\Framework\TestCase;

/**
 * Debug mode (panel-v6.2#415): every pusher log outcome maps to a status and a
 * stable reason code the panel can explain.
 */
class AutomationRunReasonsTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: ?int, 2: mixed, 3: string, 4: string}>
     */
    public static function outcomes(): array
    {
        return [
            'gmail token' => ['failed', 502, 'Email delivery failed: ...Gmail::__construct: Failed to initialize Gmail client: Token refresh failed: invalid_grant', Runs::STATUS_FAILED, Runs::REASON_MAILBOX_DISCONNECTED],
            'internal scheme' => ['failed', null, "The scheme 'internal' is not supported.", Runs::STATUS_FAILED, Runs::REASON_SYSTEM_ERROR],
            'no recipient' => ['failed', 422, 'Customer account "X" has no owner or contact with an email address. Add a contact to it, then run the automation again.', Runs::STATUS_FAILED, Runs::REASON_NO_RECIPIENT_EMAIL],
            'no channel' => ['failed', 422, 'Recipient has no iam_account_id — cannot resolve an email channel.', Runs::STATUS_FAILED, Runs::REASON_NO_SENDING_CHANNEL],
            'hourly limit' => ['failed', 429, 'Hourly push limit of 10 reached. Skipping.', Runs::STATUS_FAILED, Runs::REASON_RATE_LIMITED],
            'stale push' => ['completed', 200, 'Skipped: item already left the stage this push was created for: abc', Runs::STATUS_SKIPPED, Runs::REASON_ITEM_LEFT_STAGE],
            'sent' => ['completed', 200, ['message' => 'Workflow was started'], Runs::STATUS_DONE, Runs::REASON_SENT],
            'pending' => ['pending', null, null, Runs::STATUS_WAITING, Runs::REASON_QUEUED],
            'deferred' => ['deferred', null, null, Runs::STATUS_WAITING, Runs::REASON_QUEUED],
            'recorded skip' => ['skipped', null, ['reason_code' => Runs::REASON_PUSHER_DISABLED], Runs::STATUS_SKIPPED, Runs::REASON_PUSHER_DISABLED],
            'webhook 401' => ['failed', 401, ['error' => 'Unauthorized'], Runs::STATUS_FAILED, Runs::REASON_ENDPOINT_REJECTED],
            'webhook 404' => ['failed', 404, '<html>Not Found</html>', Runs::STATUS_FAILED, Runs::REASON_ENDPOINT_NOT_FOUND],
            'webhook 503' => ['failed', 503, null, Runs::STATUS_FAILED, Runs::REASON_ENDPOINT_ERROR],
            'unknown' => ['failed', null, 'Something odd', Runs::STATUS_FAILED, Runs::REASON_UNKNOWN],
        ];
    }

    /**
     * @dataProvider outcomes
     */
    public function test_outcome_is_classified(string $logStatus, ?int $code, mixed $body, string $status, string $reason): void
    {
        $this->assertSame([$status, $reason], Runs::classify($logStatus, $code, $body));
    }
}
