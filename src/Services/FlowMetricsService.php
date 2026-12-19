<?php

namespace NextDeveloper\Flow\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NextDeveloper\Flow\Database\Models\Pipelines;
use NextDeveloper\Flow\Database\Models\Stages;

/**
 * Flow metrics of a board, computed from the stage event log (flow_stage_history) and the block log
 * (flow_item_block_events). Synthetic backfilled rows are ignored: they are not real transitions.
 *
 *  - done stage: the stage with is_won (a project task is finished there); without one, the last stage.
 *  - work-start stage: the stage flagged is_work_start; without a flag, the 2nd stage.
 *  - lead time: creation event -> first entry into the done stage.
 *  - cycle time: first entry into the work-start stage -> first entry into the done stage.
 *  - percentiles, not averages (median and 85th).
 *  - flow efficiency: share of the lead time a card was not blocked.
 */
class FlowMetricsService
{
    /**
     * Age thresholds when neither the stage SLA nor the pipeline settings say otherwise (days).
     */
    public const DEFAULT_ATTENTION_DAYS = 3;
    public const DEFAULT_DANGER_DAYS    = 7;

    private static ?bool $columnsExist = null;

    /**
     * flow_stages.is_work_start and the pipeline age settings exist
     * (schemas/changes/2026_12_22_flow_metrics.sql). Until then the defaults apply. Checked once per process.
     */
    public static function columnsExist(): bool
    {
        return self::$columnsExist ??= Schema::hasColumn('flow_stages', 'is_work_start')
            && Schema::hasColumn('flow_pipelines', 'age_attention_days');
    }

    // ── Pure rules ────────────────────────────────────────────────────────────────────────────────────

    /**
     * Percentile (0-100) with linear interpolation. Null for no data.
     *
     * @param array<int, int|float> $values
     */
    public static function percentile(array $values, float $p): ?float
    {
        if (!$values) {
            return null;
        }

        sort($values);
        $rank = ($p / 100) * (count($values) - 1);
        $low  = (int) floor($rank);
        $high = (int) ceil($rank);

        return $values[$low] + ($values[$high] - $values[$low]) * ($rank - $low);
    }

    /**
     * Hours after which a card is "attention" / "danger" in a stage: >50% / >100% of the stage SLA, else the
     * pipeline's own thresholds (days), else the defaults. Won / lost stages have no age warning (null).
     *
     * @return array{attention_hours: float, danger_hours: float}|null
     */
    public static function ageThresholds(?int $slaDays, bool $isFinal, ?int $pipelineAttentionDays, ?int $pipelineDangerDays): ?array
    {
        if ($isFinal) {
            return null;
        }

        if ($slaDays !== null && $slaDays > 0) {
            return ['attention_hours' => $slaDays * 24 * 0.5, 'danger_hours' => (float) ($slaDays * 24)];
        }

        return [
            'attention_hours' => ($pipelineAttentionDays ?: self::DEFAULT_ATTENTION_DAYS) * 24.0,
            'danger_hours'    => ($pipelineDangerDays ?: self::DEFAULT_DANGER_DAYS) * 24.0,
        ];
    }

    /**
     * 'normal' | 'attention' | 'danger' for a card that has been in its stage for $ageHours.
     */
    public static function ageState(float $ageHours, ?array $thresholds): string
    {
        if ($thresholds === null) {
            return 'normal';
        }

        if ($ageHours > $thresholds['danger_hours']) {
            return 'danger';
        }

        return $ageHours > $thresholds['attention_hours'] ? 'attention' : 'normal';
    }

    /**
     * The stage a card starts being worked on in: the flagged one, else the 2nd of the board (by position).
     *
     * @param array<int, array{id: int, is_work_start: bool}> $orderedStages stages in board order
     */
    public static function workStartStageId(array $orderedStages): ?int
    {
        foreach ($orderedStages as $stage) {
            if (!empty($stage['is_work_start'])) {
                return (int) $stage['id'];
            }
        }

        return isset($orderedStages[1]) ? (int) $orderedStages[1]['id'] : null;
    }

    /**
     * Cards done per week for the last $weeks weeks, oldest first. The last bucket ends at $now.
     *
     * @param  array<int, Carbon|string> $doneAt
     * @return array<int, array{week_start: string, done: int}>
     */
    public static function weeklyThroughput(array $doneAt, $now, int $weeks = 4): array
    {
        $now     = Carbon::parse($now);
        $buckets = [];

        for ($i = $weeks - 1; $i >= 0; $i--) {
            $end   = $now->copy()->subWeeks($i);
            $start = $end->copy()->subWeek();

            $count = 0;
            foreach ($doneAt as $at) {
                $at = Carbon::parse($at);
                if ($at->greaterThan($start) && $at->lessThanOrEqualTo($end)) {
                    $count++;
                }
            }

            $buckets[] = ['week_start' => $start->toDateString(), 'done' => $count];
        }

        return $buckets;
    }

    /**
     * Share (0-1) of the lead time a card was not blocked. Null when there is no lead time.
     */
    public static function flowEfficiency(int $leadSeconds, int $blockedSeconds): ?float
    {
        if ($leadSeconds <= 0) {
            return null;
        }

        return max(0.0, min(1.0, ($leadSeconds - $blockedSeconds) / $leadSeconds));
    }

    // ── Database ──────────────────────────────────────────────────────────────────────────────────────

    /**
     * Cards leaving a stage per day over the last $days days (flow_stage_history.from_stage_id = stage).
     * The input of the WIP "Suggest" button.
     */
    public static function getStageThroughput(int $stageId, int $days): float
    {
        if ($days < 1) {
            return 0.0;
        }

        $query = DB::table('flow_stage_history')
            ->where('from_stage_id', $stageId)
            ->where('moved_at', '>=', Carbon::now()->subDays($days));

        if (StageEventService::columnsExist()) {
            $query->where('is_backfilled', false);
        }

        return $query->count() / $days;
    }

    /**
     * Metrics of one pipeline for the board's metrics panel.
     *
     * @param int $days window for lead / cycle time percentiles (cards that finished inside it)
     */
    public static function forPipeline(Pipelines $pipeline, int $days = 90): array
    {
        $now    = Carbon::now();
        $stages = Stages::withoutGlobalScopes()
            ->where('flow_pipeline_id', $pipeline->id)
            ->whereNull('deleted_at')
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        $ordered = $stages->map(fn ($s) => ['id' => (int) $s->id, 'is_work_start' => (bool) ($s->is_work_start ?? false)])->all();

        $doneIds = $stages->where('is_won', true)->pluck('id')->map(fn ($i) => (int) $i)->all();
        if (!$doneIds) {
            // No won stage: the last open stage is the done stage.
            $last    = $stages->where('is_lost', false)->last();
            $doneIds = $last ? [(int) $last->id] : [];
        }

        $startId = self::workStartStageId($ordered);

        $base = fn () => DB::table('flow_stage_history')
            ->where('flow_pipeline_id', $pipeline->id)
            ->when(StageEventService::columnsExist(), fn ($q) => $q->where('is_backfilled', false));

        // Cards that are in a done stage right now. A card moved back out (e.g. to Review) is no longer
        // finished, so it drops out of throughput, lead time and cycle time until it is done again.
        $currentlyDone = $doneIds
            ? DB::table('flow_items')
                ->where('flow_pipeline_id', $pipeline->id)
                ->whereNull('deleted_at')
                ->whereIn('flow_stage_id', $doneIds)
                ->pluck('id')
                ->all()
            : [];

        // Latest entry into the done stage, per currently done card, inside the window
        // (throughput uses the last 4 weeks of it). The latest entry, not the first, so a card
        // that was reopened and finished again counts on its new completion date.
        $done = $currentlyDone
            ? $base()->whereIn('flow_item_id', $currentlyDone)
                ->whereIn('to_stage_id', $doneIds)
                ->groupBy('flow_item_id')
                ->havingRaw('max(moved_at) >= ?', [$now->copy()->subDays(max($days, 28))])
                ->selectRaw('flow_item_id, max(moved_at) as done_at')
                ->pluck('done_at', 'flow_item_id')
                ->all()
            : [];

        $itemIds = array_map('intval', array_keys($done));

        // Creation event (from_stage_id NULL) and first entry into the work-start stage, per done card.
        $created = $itemIds
            ? $base()->whereIn('flow_item_id', $itemIds)->whereNull('from_stage_id')
                ->groupBy('flow_item_id')->selectRaw('flow_item_id, min(moved_at) as at')->pluck('at', 'flow_item_id')->all()
            : [];

        $started = ($itemIds && $startId)
            ? $base()->whereIn('flow_item_id', $itemIds)->where('to_stage_id', $startId)
                ->groupBy('flow_item_id')->selectRaw('flow_item_id, min(moved_at) as at')->pluck('at', 'flow_item_id')->all()
            : [];

        $periods = $itemIds && ItemBlockService::columnsExist()
            ? DB::table('flow_item_block_events')->whereIn('flow_item_id', $itemIds)->get(['flow_item_id', 'blocked_at', 'unblocked_at'])->groupBy('flow_item_id')
            : collect();

        $windowStart = $now->copy()->subDays($days);
        $lead = $cycle = $efficiency = [];

        foreach ($done as $itemId => $doneAt) {
            $doneAt = Carbon::parse($doneAt);

            if ($doneAt->lessThan($windowStart)) {
                continue;
            }

            if (isset($created[$itemId])) {
                $leadSeconds = Carbon::parse($created[$itemId])->diffInSeconds($doneAt);
                $lead[] = $leadSeconds;

                $blocked = ItemBlockService::blockedSeconds(
                    $created[$itemId],
                    $doneAt,
                    ($periods->get($itemId) ?? collect())->map(fn ($r) => [$r->blocked_at, $r->unblocked_at])->all()
                );

                if (($eff = self::flowEfficiency($leadSeconds, $blocked)) !== null) {
                    $efficiency[] = $eff;
                }
            }

            if (isset($started[$itemId]) && Carbon::parse($started[$itemId])->lessThanOrEqualTo($doneAt)) {
                $cycle[] = Carbon::parse($started[$itemId])->diffInSeconds($doneAt);
            }
        }

        $itemsQuery = DB::table('flow_items')->where('flow_pipeline_id', $pipeline->id)->whereNull('deleted_at');
        $openIds    = $stages->where('is_won', false)->where('is_lost', false)->pluck('id')->all();

        return [
            'window_days'        => $days,
            'throughput_weekly'  => self::weeklyThroughput(array_values($done), $now, 4),
            'lead_time'          => self::summary($lead),
            'cycle_time'         => self::summary($cycle),
            'flow_efficiency'    => [
                'median' => ($m = self::percentile($efficiency, 50)) === null ? null : round($m, 3),
                'count'  => count($efficiency),
            ],
            'blocked_count'      => ItemBlockService::columnsExist()
                ? (int) (clone $itemsQuery)->where('is_blocked', true)->count()
                : 0,
            // Open cards without an owner (won / lost stages are finished work).
            'unowned_count'      => (int) (clone $itemsQuery)->whereNull('iam_user_id')->whereIn('flow_stage_id', $openIds)->count(),
        ];
    }

    /**
     * Median / 85th percentile in seconds and the number of cards they come from.
     *
     * @param array<int, int|float> $seconds
     */
    private static function summary(array $seconds): array
    {
        $median = self::percentile($seconds, 50);
        $p85    = self::percentile($seconds, 85);

        return [
            'median_seconds' => $median === null ? null : (int) round($median),
            'p85_seconds'    => $p85 === null ? null : (int) round($p85),
            'count'          => count($seconds),
        ];
    }

    /**
     * Age thresholds per stage for the board payload (hours), keyed by stage id; absent for final stages.
     *
     * @return array<int, array{attention_hours: float, danger_hours: float}>
     */
    public static function thresholdsForPipeline(Pipelines $pipeline): array
    {
        $attention = self::columnsExist() ? $pipeline->age_attention_days : null;
        $danger    = self::columnsExist() ? $pipeline->age_danger_days : null;

        return Stages::withoutGlobalScopes()
            ->where('flow_pipeline_id', $pipeline->id)
            ->whereNull('deleted_at')
            ->get(['id', 'sla_days', 'is_won', 'is_lost'])
            ->mapWithKeys(fn ($s) => [(int) $s->id => self::ageThresholds(
                $s->sla_days === null ? null : (int) $s->sla_days,
                (bool) ($s->is_won || $s->is_lost),
                $attention === null ? null : (int) $attention,
                $danger === null ? null : (int) $danger
            )])
            ->filter()
            ->all();
    }

    /**
     * is_work_start of every stage of a pipeline (raw flag, keyed by stage id) for the board payload. Empty before the DDL.
     *
     * @return array<int, bool>
     */
    public static function workStartForPipeline(int $pipelineId): array
    {
        if (!self::columnsExist()) {
            return [];
        }

        return Stages::withoutGlobalScopes()
            ->where('flow_pipeline_id', $pipelineId)
            ->whereNull('deleted_at')
            ->get(['id', 'is_work_start'])
            ->mapWithKeys(fn ($s) => [(int) $s->id => (bool) $s->is_work_start])
            ->all();
    }

    /**
     * is_work_start to copy when a stage is cloned. Empty before the DDL.
     *
     * @return array<string, bool>
     */
    public static function cloneAttributes(Stages $stage): array
    {
        return self::columnsExist() ? ['is_work_start' => (bool) $stage->is_work_start] : [];
    }
}
