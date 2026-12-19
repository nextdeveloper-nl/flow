<?php

namespace NextDeveloper\Flow\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use NextDeveloper\Flow\Database\Models\Pipelines;

/**
 * Burndown, burnup and velocity of a project pipeline, calculated on the server.
 *
 * Counts leaf tasks only (a task with subtasks is the sum of them). A task is done when it sits in a won stage
 * now; its finish day is the last time it moved into such a stage (flow_stage_history, real moves only). Its
 * added day is the card's created_at. Deleted cards stay in the past scope until the day they were deleted.
 *
 * Days are UTC calendar days. A task that is done now but has no real move into a won stage on record (it was
 * created in a won stage before the history was kept, only a backfilled row exists) has an unknown finish day:
 * it is left out of every series and counted in unknown_finish_count, never guessed.
 */
class ProjectProgressService
{
    /** Weeks in the velocity series, and how many full weeks the average uses. */
    public const VELOCITY_WEEKS = 8;
    public const AVERAGE_WEEKS  = 4;

    /**
     * @param int $days Length of the daily series (1 to 365); the series has $days + 1 points, ending today.
     */
    public static function forPipeline(Pipelines $pipeline, int $days = 30): array
    {
        $now = Carbon::now('UTC');

        return self::calculate(self::loadTasks($pipeline), $now, max(1, min($days, 365)));
    }

    /**
     * Pure calculation on plain rows, so it is unit-tested without a database.
     *
     * @param  array<int, array{added_at: mixed, deleted_at: mixed, done: bool, finished_at: mixed, hours: float|int|null}> $tasks
     *         done = in a won stage now (for a deleted task: when it was deleted); finished_at = the day it last
     *         moved into a won stage, or null when unknown; hours = estimated hours or null.
     */
    public static function calculate(array $tasks, Carbon $now, int $days): array
    {
        $now = $now->copy()->utc();

        $rows        = [];
        $unknown     = 0;
        $unestimated = 0;

        foreach ($tasks as $t) {
            $done       = (bool) $t['done'];
            $finishedAt = $t['finished_at'] ? Carbon::parse($t['finished_at'])->utc() : null;

            if ($done && $finishedAt === null) {
                // Done, but no real finish on record: not guessed, not in the series.
                $unknown++;

                continue;
            }

            if ($t['hours'] === null) {
                $unestimated++;
            }

            $rows[] = [
                'added'    => Carbon::parse($t['added_at'])->utc(),
                'deleted'  => $t['deleted_at'] ? Carbon::parse($t['deleted_at'])->utc() : null,
                'finished' => $done ? $finishedAt : null,
                'hours'    => (float) ($t['hours'] ?? 0),
            ];
        }

        $series = [];

        for ($i = $days; $i >= 0; $i--) {
            $end = $now->copy()->subDays($i)->endOfDay();

            $scope = $scopeHours = $done = $doneHours = 0;

            foreach ($rows as $r) {
                if ($r['added']->greaterThan($end) || ($r['deleted'] && $r['deleted']->lessThanOrEqualTo($end))) {
                    continue; // not added yet, or already deleted that day
                }

                $scope++;
                $scopeHours += $r['hours'];

                if ($r['finished'] && $r['finished']->lessThanOrEqualTo($end)) {
                    $done++;
                    $doneHours += $r['hours'];
                }
            }

            $series[] = [
                'day'             => $end->toDateString(),
                'scope'           => $scope,
                'done'            => $done,
                'remaining'       => $scope - $done,
                'scope_hours'     => round($scopeHours, 2),
                'done_hours'      => round($doneHours, 2),
                'remaining_hours' => round($scopeHours - $doneHours, 2),
            ];
        }

        return [
            'days'                 => $days,
            'daily'                => $series,
            'velocity'             => self::velocity($rows, $now),
            'unknown_finish_count' => $unknown,
            'unestimated_count'    => $unestimated,
            'counts_deleted_tasks' => true,
        ];
    }

    /**
     * Done per week for the last VELOCITY_WEEKS weeks, Monday start, oldest first. The current week is partial and
     * is left out of the average, which is taken over the last AVERAGE_WEEKS full weeks.
     */
    private static function velocity(array $rows, Carbon $now): array
    {
        $thisMonday = $now->copy()->startOfWeek(Carbon::MONDAY)->startOfDay();
        $weeks      = [];

        for ($i = self::VELOCITY_WEEKS - 1; $i >= 0; $i--) {
            $start = $thisMonday->copy()->subWeeks($i);
            $end   = $start->copy()->addWeek(); // exclusive

            $tasks = $hours = 0;

            foreach ($rows as $r) {
                if ($r['finished'] && $r['finished']->greaterThanOrEqualTo($start) && $r['finished']->lessThan($end)) {
                    $tasks++;
                    $hours += $r['hours'];
                }
            }

            $weeks[] = [
                'week_start' => $start->toDateString(),
                'is_partial' => $i === 0,
                'done'       => $tasks,
                'done_hours' => round($hours, 2),
            ];
        }

        $full = array_slice(array_values(array_filter($weeks, fn ($w) => !$w['is_partial'])), -self::AVERAGE_WEEKS);

        return [
            'weeks'                  => $weeks,
            'average_weeks'          => count($full),
            'average_done'           => $full ? round(array_sum(array_column($full, 'done')) / count($full), 2) : null,
            'average_done_hours'     => $full ? round(array_sum(array_column($full, 'done_hours')) / count($full), 2) : null,
        ];
    }

    /**
     * Leaf task cards of the pipeline (live and deleted) with what the calculation needs. Reads without the
     * authorization scopes because the pipeline itself was fetched through the scoped model by the caller.
     */
    private static function loadTasks(Pipelines $pipeline): array
    {
        $stages  = DB::table('flow_stages')->where('flow_pipeline_id', $pipeline->id)->get(['id', 'is_won', 'deleted_at']);
        $doneIds = $stages->where('is_won', true)->pluck('id')->map(fn ($i) => (int) $i)->all();

        if (!$doneIds) {
            return self::cardsWithoutDone($pipeline);
        }

        $items = DB::table('flow_items')
            ->where('flow_pipeline_id', $pipeline->id)
            ->where('object_type', PipelinesService::BOARD_TASK_TYPE)
            ->get(['id', 'object_id', 'flow_stage_id', 'created_at', 'deleted_at']);

        $taskRows = DB::table('crm_tasks')
            ->whereIn('id', $items->pluck('object_id')->unique()->values())
            ->get(['id', 'crm_task_id', 'estimated_hours'])
            ->keyBy('id');

        // A task with a subtask on this board is a parent; only leaves are counted.
        $parentIds = $taskRows->pluck('crm_task_id')->filter()->unique()->flip();

        $finished = DB::table('flow_stage_history')
            ->whereIn('flow_item_id', $items->pluck('id'))
            ->whereIn('to_stage_id', $doneIds)
            ->when(StageEventService::columnsExist(), fn ($q) => $q->where('is_backfilled', false))
            ->groupBy('flow_item_id')
            ->selectRaw('flow_item_id, max(moved_at) as finished_at')
            ->pluck('finished_at', 'flow_item_id');

        $out = [];

        foreach ($items as $item) {
            $task = $taskRows->get($item->object_id);

            if (!$task || $parentIds->has($task->id)) {
                continue;
            }

            $out[] = [
                'added_at'    => $item->created_at,
                'deleted_at'  => $item->deleted_at,
                'done'        => in_array((int) $item->flow_stage_id, $doneIds, true),
                'finished_at' => $finished->get($item->id),
                'hours'       => $task->estimated_hours === null ? null : (float) $task->estimated_hours,
            ];
        }

        return $out;
    }

    /** A project board without a won stage has no done tasks: every leaf is open scope. */
    private static function cardsWithoutDone(Pipelines $pipeline): array
    {
        $items = DB::table('flow_items')
            ->where('flow_pipeline_id', $pipeline->id)
            ->where('object_type', PipelinesService::BOARD_TASK_TYPE)
            ->get(['object_id', 'created_at', 'deleted_at']);

        $taskRows  = DB::table('crm_tasks')->whereIn('id', $items->pluck('object_id')->unique()->values())->get(['id', 'crm_task_id', 'estimated_hours'])->keyBy('id');
        $parentIds = $taskRows->pluck('crm_task_id')->filter()->unique()->flip();

        $out = [];

        foreach ($items as $item) {
            $task = $taskRows->get($item->object_id);

            if (!$task || $parentIds->has($task->id)) {
                continue;
            }

            $out[] = [
                'added_at'    => $item->created_at,
                'deleted_at'  => $item->deleted_at,
                'done'        => false,
                'finished_at' => null,
                'hours'       => $task->estimated_hours === null ? null : (float) $task->estimated_hours,
            ];
        }

        return $out;
    }
}
