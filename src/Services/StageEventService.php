<?php

namespace NextDeveloper\Flow\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use NextDeveloper\Flow\Database\Models\Items;

/**
 * The single writer of flow_stage_history, the stage event log of a card: one row per stage change
 * (from_stage_id NULL = the card was created / restored), who did it and, for automations, which one.
 *
 * Every path that changes a card's stage goes through record(): create, drag and drop / forms / API
 * (ItemsService::update), restore, outcome moves and automation moves (FlowStagePusher -> update).
 * Reordering inside a column is not a stage change and never gets here.
 *
 * It writes with a query, not the model: the model observer refuses the write when nobody is logged in,
 * which is exactly the case for automations and queued jobs, and those moves must be logged too.
 */
class StageEventService
{
    private static ?bool $columnsExist = null;

    /**
     * flow_stage_history.is_backfilled / flow_automation_id exist
     * (schemas/changes/2026_12_19_flow_stage_history_events.sql). Until that DDL has run only the
     * original columns are written. Checked once per process.
     */
    public static function columnsExist(): bool
    {
        return self::$columnsExist ??= Schema::hasColumn('flow_stage_history', 'is_backfilled')
            && Schema::hasColumn('flow_stage_history', 'flow_automation_id');
    }

    /**
     * Records one stage change of a card.
     *
     * @param int|null $userId       iam_users.id of who moved it; null for automations / system.
     * @param int|null $automationId flow_automations.id when an automation moved it.
     */
    public static function record(Items $item, ?int $fromStageId, int $toStageId, ?int $userId, ?int $automationId = null, $at = null): void
    {
        DB::table('flow_stage_history')->insert(
            self::buildRow((int) $item->id, (int) $item->flow_pipeline_id, $fromStageId, $toStageId, $userId, $automationId, $at, self::columnsExist())
        );
    }

    /**
     * The row written for one stage change. Pure (no database), so the shape is unit-tested.
     * The automation / backfill columns are only included once their DDL has run.
     *
     * @return array<string, mixed>
     */
    public static function buildRow(int $itemId, int $pipelineId, ?int $fromStageId, int $toStageId, ?int $userId, ?int $automationId, $at, bool $withEventColumns): array
    {
        $row = [
            'uuid'                 => (string) Str::uuid(),
            'flow_item_id'         => $itemId,
            'flow_pipeline_id'     => $pipelineId,
            'from_stage_id'        => $fromStageId,
            'to_stage_id'          => $toStageId,
            'moved_by_iam_user_id' => $userId,
            'moved_at'             => $at ?? Carbon::now(),
        ];

        if ($withEventColumns) {
            $row['flow_automation_id'] = $automationId;
            $row['is_backfilled']      = false;
        }

        return $row;
    }

    /**
     * The one automation of the card's pipeline that uses this pusher, or null when there is none or the
     * pusher is shared by several (then we cannot tell which one fired, and we do not guess).
     */
    public static function automationIdForPusher(int $pusherId, int $pipelineId): ?int
    {
        $ids = DB::table('flow_automations')
            ->where('common_pusher_id', $pusherId)
            ->where('flow_pipeline_id', $pipelineId)
            ->whereNull('deleted_at')
            ->pluck('id');

        return $ids->count() === 1 ? (int) $ids->first() : null;
    }
}
