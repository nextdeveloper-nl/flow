<?php

namespace NextDeveloper\Flow\Services;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use NextDeveloper\Flow\Database\Models\Items;
use NextDeveloper\Flow\Database\Models\StageHistories;
use NextDeveloper\Flow\Database\Models\Stages;

/**
 * WIP (work-in-progress) limits of a stage: how MANY cards may sit in the stage at once.
 *
 * Not to be confused with the SLA (stage.sla_days), which caps how LONG one card may stay.
 * The two are independent; nothing here reads or changes SLA data, except that the optional
 * suggestion uses sla_days as the target time.
 *
 *  - soft mode: a card may enter a full stage, a warning is logged (the UI shows a toast);
 *  - hard mode: entering a full stage is rejected (HTTP 422), the card stays where it was.
 *
 * Every path that puts a card into a stage (create, move, restore, automations, outcome moves)
 * goes through guardEntry(), so the rule lives in one place. The server is the source of truth.
 */
class WipLimitService
{
    public const MODE_SOFT = 'soft';
    public const MODE_HARD = 'hard';

    public const DECISION_OK    = 'ok';
    public const DECISION_WARN  = 'warn';
    public const DECISION_BLOCK = 'block';

    /**
     * How many days of stage history the suggestion looks at.
     */
    public const SUGGESTION_WINDOW_DAYS = 30;

    /**
     * Cached answer of columnsExist() for this process.
     */
    private static ?bool $columnsExist = null;

    /**
     * flow_stages.wip_limit / wip_mode exist (schemas/changes/2026_12_18_flow_stages_wip_limit.sql). Until that
     * DDL has run on an environment, stages simply have no limit. Checked once per process.
     */
    public static function columnsExist(): bool
    {
        return self::$columnsExist ??= Schema::hasColumn('flow_stages', 'wip_limit')
            && Schema::hasColumn('flow_stages', 'wip_mode');
    }

    /**
     * Pure rule: what happens when one more card enters a stage that holds $currentCount cards now.
     * No limit (null) never restricts. A limit of 3 allows the 3rd card, the 4th is the one over it.
     */
    public static function decide(?int $limit, ?string $mode, int $currentCount): string
    {
        if ($limit === null || $limit < 1) {
            return self::DECISION_OK;
        }

        if ($currentCount + 1 <= $limit) {
            return self::DECISION_OK;
        }

        return $mode === self::MODE_HARD ? self::DECISION_BLOCK : self::DECISION_WARN;
    }

    /**
     * Pure rule: where a column stands for the header: 'none' (no limit), 'under', 'at' or 'over'.
     */
    public static function state(?int $limit, int $count): string
    {
        if ($limit === null || $limit < 1) {
            return 'none';
        }

        if ($count > $limit) {
            return 'over';
        }

        return $count === $limit ? 'at' : 'under';
    }

    /**
     * Cards that count against the limit: the active ones, i.e. not soft-deleted. This is the same set the
     * board shows (flow_items_perspective / buildBoard filter deleted_at IS NULL); flow_items has no archive flag.
     */
    // Blocked cards are active cards: they STILL count toward the limit (a blocked card is still work in progress).
    public static function activeCount(int $stageId): int
    {
        return Items::withoutGlobalScopes()
            ->where('flow_stage_id', $stageId)
            ->whereNull('deleted_at')
            ->count();
    }

    /**
     * Runs $write (the statement that puts a card into $stage) under the stage's WIP rule.
     *
     * The stage row is locked (SELECT ... FOR UPDATE) inside a transaction, the active cards are counted and
     * $write runs before the lock is released, so two simultaneous entries into the last free slot are
     * serialized: the second one sees the first one's card and is rejected in hard mode.
     *
     * Call it ONLY when the card really changes stage (moving inside a column never adds to it).
     *
     * @throws ValidationException (HTTP 422) in hard mode when the stage is full; $write is not run then.
     */
    public static function guardEntry(Stages $stage, Closure $write)
    {
        if (!self::columnsExist()) {
            return $write();
        }

        return DB::transaction(function () use ($stage, $write) {
            // Re-read under the lock: the limit may have changed since the caller loaded the stage.
            $locked = Stages::withoutGlobalScopes()
                ->where('id', $stage->id)
                ->lockForUpdate()
                ->first();

            $limit = $locked?->wip_limit === null ? null : (int) $locked->wip_limit;

            if ($limit !== null) {
                $count    = self::activeCount($locked->id);
                $decision = self::decide($limit, $locked->wip_mode, $count);

                if ($decision === self::DECISION_BLOCK) {
                    throw ValidationException::withMessages([
                        'flow_stage_id' => [self::blockedMessage($locked->name, $limit)],
                    ]);
                }

                if ($decision === self::DECISION_WARN) {
                    // Soft mode: allowed. The board shows the column as over its limit.
                    Log::warning('[WipLimit] Stage is over its soft WIP limit after this entry.', [
                        'flow_stage_id' => $locked->uuid,
                        'wip_limit'     => $limit,
                        'count_after'   => $count + 1,
                    ]);
                }
            }

            return $write();
        });
    }

    /**
     * The user-facing message of a rejected entry.
     */
    public static function blockedMessage(string $stageName, int $limit): string
    {
        return "Stage '{$stageName}' is at its WIP limit ({$limit}). Move or finish a task first.";
    }

    /**
     * wip_limit / wip_mode attributes to copy when a stage is cloned. Empty before the DDL has run.
     *
     * @return array<string, mixed>
     */
    public static function cloneAttributes(Stages $stage): array
    {
        if (!self::columnsExist()) {
            return [];
        }

        return [
            'wip_limit' => $stage->wip_limit,
            'wip_mode'  => $stage->wip_mode ?? self::MODE_SOFT,
        ];
    }

    /**
     * wip_limit / wip_mode of every stage of a pipeline, keyed by stage id. The board reads them from here
     * because the perspective view only gets the columns once its SQL is re-run. Empty before the DDL has run.
     *
     * @return array<int, array{wip_limit: ?int, wip_mode: string}>
     */
    public static function limitsForPipeline(int $pipelineId): array
    {
        if (!self::columnsExist()) {
            return [];
        }

        return Stages::withoutGlobalScopes()
            ->where('flow_pipeline_id', $pipelineId)
            ->whereNull('deleted_at')
            ->get(['id', 'wip_limit', 'wip_mode'])
            ->mapWithKeys(fn ($s) => [(int) $s->id => [
                'wip_limit' => $s->wip_limit === null ? null : (int) $s->wip_limit,
                'wip_mode'  => $s->wip_mode ?? self::MODE_SOFT,
            ]])
            ->all();
    }

    /**
     * Pure rule: suggested WIP = ceil(throughput per day x target days), at least 1.
     * Null when either input is missing or not positive: no data, no suggestion.
     */
    public static function suggestionFor(?float $throughputPerDay, ?float $targetDays): ?int
    {
        if ($throughputPerDay === null || $targetDays === null || $throughputPerDay <= 0 || $targetDays <= 0) {
            return null;
        }

        return max(1, (int) ceil($throughputPerDay * $targetDays));
    }

    /**
     * Suggested limit for a stage from its last 30 days of history (Little's Law: WIP = throughput x time).
     *   throughput = cards that LEFT the stage per day, from flow_stage_history (from_stage_id = stage);
     *   target time = the stage's SLA (sla_days), as the target for time spent in the stage.
     * Returns null when there is no SLA or no card left the stage in the window; nothing is invented.
     *
     * @return array{suggested: int, throughput_per_day: float, target_days: int, window_days: int, left_count: int}|null
     */
    public static function suggest(Stages $stage): ?array
    {
        if ($stage->sla_days === null || (int) $stage->sla_days < 1) {
            return null;
        }

        $window = self::SUGGESTION_WINDOW_DAYS;

        $left = StageHistories::withoutGlobalScopes()
            ->where('from_stage_id', $stage->id)
            ->where('moved_at', '>=', now()->subDays($window))
            ->count();

        $throughput = $left / $window;
        $suggested  = self::suggestionFor($throughput, (float) $stage->sla_days);

        if ($suggested === null) {
            return null;
        }

        return [
            'suggested'          => $suggested,
            'throughput_per_day' => round($throughput, 3),
            'target_days'        => (int) $stage->sla_days,
            'window_days'        => $window,
            'left_count'         => $left,
        ];
    }
}
