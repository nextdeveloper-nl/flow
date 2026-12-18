<?php

namespace NextDeveloper\Flow\Pushers\Drivers;

use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use NextDeveloper\Commons\Database\Models\PusherLogs;
use NextDeveloper\Commons\Database\Models\Pushers;
use NextDeveloper\Commons\Pushers\AbstractPusher;
use NextDeveloper\Commons\Pushers\PusherResult;
use NextDeveloper\Commons\Exceptions\NotAllowedException;
use NextDeveloper\Flow\Services\ItemsService;
use NextDeveloper\Flow\Services\StageEventService;

/**
 * Moves a Flow item to a target stage. This pusher is exclusively for
 * Flow\Items — it does not interact with any other object in the project.
 *
 * Provider key: flow_stage
 *
 * Expected payload keys:
 *   flow_item_id  — UUID of the flow item to move (or falls back to body 'id')
 *
 * Required provider_metadata keys:
 *   flow_stage_id — UUID of the destination stage
 */
class FlowStagePusher extends AbstractPusher
{
    public static function provider(): string
    {
        return 'flow_stage';
    }

    /**
     * Objects this pusher works with (used for UI filtering).
     */
    public static function supportedObjects(): array
    {
        return [
            \NextDeveloper\Flow\Database\Models\Items::class,
        ];
    }

    /**
     * Self-description used by GET /commons/pushers/providers.
     */
    public static function definition(): array
    {
        return array_merge(parent::definition(), [
            'label'           => 'Flow Stage Pusher',
            'description'     => 'Moves a Flow item to a target stage.',
            'is_internal'     => true,
            'requires_url'    => false,
            'requires_token'  => false,
            'supports_auth'   => false,
            'metadata_fields' => [
                ['key' => 'flow_stage_id', 'type' => 'uuid', 'required' => true, 'label' => 'Destination stage', 'references' => 'NextDeveloper\\Flow\\Database\\Models\\Stages'],
                ['key' => 'hourly_limit', 'type' => 'integer', 'required' => false, 'label' => 'Hourly limit', 'default' => 10],
            ],
        ]);
    }

    public function send(PusherLogs $log, Pushers $pusher): PusherResult
    {
        if (!$this->isWithinLimit($pusher)) {
            $limit = $pusher->provider_metadata['hourly_limit'] ?? 10;

            Log::warning('[FlowStagePusher] Hourly push limit reached — skipping.', [
                'pusher_log_id' => $log->id,
                'pusher_id'     => $pusher->id,
                'hourly_limit'  => $limit,
            ]);

            return PusherResult::fail(429, 'Hourly push limit of ' . $limit . ' reached. Skipping.');
        }

        $body = $this->decodeBody($log);

        // Accept flow_item_id explicitly or fall back to the item's own uuid
        // when the pusher is fired directly from a Flow item automation.
        $itemUuid  = $body['flow_item_id'] ?? $body['id'] ?? null;

        // Destination stage is always configured on the pusher, never from the payload.
        $stageUuid = $pusher->provider_metadata['flow_stage_id'] ?? null;

        if (empty($itemUuid) || empty($stageUuid)) {
            Log::warning('[FlowStagePusher] Missing flow_item_id or flow_stage_id — cannot update stage.', [
                'pusher_log_id' => $log->id,
                'flow_item_id'  => $itemUuid,
                'flow_stage_id' => $stageUuid,
            ]);

            return PusherResult::fail(422, 'Missing flow_item_id or flow_stage_id in payload.');
        }

        // The log may have waited in the queue long after it was created. If the item
        // has already left the stage captured in the payload, this move is stale.
        if (ItemsService::hasLeftStage($itemUuid, $body['flow_stage_id'] ?? null)) {
            Log::info('[FlowStagePusher] Item already left the payload stage — skipping stale push.', [
                'pusher_log_id' => $log->id,
                'flow_item_id'  => $itemUuid,
            ]);

            return PusherResult::ok(200, 'Skipped: item already left the stage this push was created for: ' . $itemUuid);
        }

        Log::info('[FlowStagePusher] Updating flow item stage.', [
            'pusher_log_id' => $log->id,
            'flow_item_id'  => $itemUuid,
            'flow_stage_id' => $stageUuid,
        ]);

        try {
            // The automation behind this push (when it is the only one using this pusher on the card's pipeline)
            // is kept in the card's stage event.
            $pipelineId   = \Illuminate\Support\Facades\DB::table('flow_items')->where('uuid', $itemUuid)->value('flow_pipeline_id');
            $automationId = $pipelineId ? StageEventService::automationIdForPusher((int) $pusher->id, (int) $pipelineId) : null;

            ItemsService::update($itemUuid, [
                'flow_stage_id'      => $stageUuid,
                'flow_automation_id' => $automationId,
            ]);

            Log::info('[FlowStagePusher] Stage updated successfully.', [
                'pusher_log_id' => $log->id,
                'flow_item_id'  => $itemUuid,
                'flow_stage_id' => $stageUuid,
            ]);

            return PusherResult::ok(200, 'Stage updated for flow item: ' . $itemUuid);
        } catch (ValidationException $e) {
            // WIP limit (hard mode): the target stage is full. The card stays in its source stage and the run
            // is recorded as failed, so it shows up in the pusher logs instead of being dropped silently.
            Log::warning('[FlowStagePusher] Target stage is at its hard WIP limit — item stays in its stage.', [
                'pusher_log_id' => $log->id,
                'flow_item_id'  => $itemUuid,
                'flow_stage_id' => $stageUuid,
                'error'         => $e->getMessage(),
            ]);

            return PusherResult::fail(422, $e->getMessage());
        } catch (NotAllowedException $e) {
            Log::warning('[FlowStagePusher] Flow item not found or not accessible.', [
                'pusher_log_id' => $log->id,
                'flow_item_id'  => $itemUuid,
            ]);

            return PusherResult::fail(404, 'Flow item not found: ' . $itemUuid);
        } catch (\Throwable $e) {
            Log::error('[FlowStagePusher] Failed to update flow item stage.', [
                'pusher_log_id' => $log->id,
                'flow_item_id'  => $itemUuid,
                'flow_stage_id' => $stageUuid,
                'error'         => $e->getMessage(),
                'trace'         => $e->getTraceAsString(),
            ]);

            return PusherResult::fail(500, 'Failed to update stage: ' . $e->getMessage());
        }
    }

    private function isWithinLimit(Pushers $pusher): bool
    {
        $limit = (int) ($pusher->provider_metadata['hourly_limit'] ?? 10);

        $recentCount = PusherLogs::withoutGlobalScopes()
            ->where('common_pusher_id', $pusher->id)
            ->where('status', 'completed')
            ->where('created_at', '>=', now()->subHour())
            ->count();

        return $recentCount < $limit;
    }
}
