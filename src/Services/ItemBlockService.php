<?php

namespace NextDeveloper\Flow\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use NextDeveloper\Commons\Common\Cache\CacheHelper;
use NextDeveloper\Commons\Exceptions\NotAllowedException;
use NextDeveloper\Flow\Database\Models\Items;
use NextDeveloper\Flow\Database\Models\Stages;
use NextDeveloper\IAM\Helpers\UserHelper;

/**
 * The Blocked flag: a card that is stopped by something outside the team's control, made visible.
 *
 *  - blocking needs a reason (waiting_customer | internal_dependency | external_vendor | technical | other,
 *    the note is required for 'other'); one flow_item_block_events row per blocked period;
 *  - a blocked card STILL COUNTS toward the stage WIP limit (WipLimitService::activeCount does not look at it)
 *    and may be moved between stages; it stays blocked until someone unblocks it;
 *  - stage setting sla_pauses_when_blocked: time spent blocked does not count against that stage's SLA;
 *  - pipeline setting blocked_alert_hours: the owner (and the pipeline's responsible person) is notified once
 *    per blocked period when it lasts longer than that.
 */
class ItemBlockService
{
    public const REASONS = ['waiting_customer', 'internal_dependency', 'external_vendor', 'technical', 'other'];

    private static ?bool $columnsExist = null;

    /**
     * The blocked columns exist (schemas/changes/2026_12_21_flow_item_blocked.sql). Until that DDL has run,
     * nothing is blocked and blocking is refused. Checked once per process.
     */
    public static function columnsExist(): bool
    {
        return self::$columnsExist ??= Schema::hasColumn('flow_items', 'is_blocked')
            && Schema::hasColumn('flow_stages', 'sla_pauses_when_blocked')
            && Schema::hasTable('flow_item_block_events');
    }

    /**
     * Pure rule: the error of a block request, or null when it is fine.
     */
    public static function validationError(?string $type, ?string $note): ?string
    {
        if ($type === null || !in_array($type, self::REASONS, true)) {
            return 'Choose why this task is blocked.';
        }

        if ($type === 'other' && trim((string) $note) === '') {
            return 'Describe what is blocking this task.';
        }

        return null;
    }

    /**
     * Pure rule: when the SLA of a stage visit runs out, not counting the time the card was blocked.
     * entered + sla_days + the part of each blocked period that lies inside [entered, now].
     * An open period (null end) counts up to $now. Periods are [start, end|null] pairs.
     *
     * @param array<int, array{0: Carbon|string, 1: Carbon|string|null}> $periods
     */
    public static function slaDeadline($entered, int $slaDays, array $periods, $now): Carbon
    {
        $entered = Carbon::parse($entered);
        $now     = Carbon::parse($now);

        return $entered->copy()->addDays($slaDays)->addSeconds(self::blockedSeconds($entered, $now, $periods));
    }

    /**
     * Pure: seconds of blocked time inside [$from, $to] (periods may overlap the window partially).
     *
     * @param array<int, array{0: Carbon|string, 1: Carbon|string|null}> $periods
     */
    public static function blockedSeconds($from, $to, array $periods): int
    {
        $from = Carbon::parse($from);
        $to   = Carbon::parse($to);
        $sum  = 0;

        foreach ($periods as [$start, $end]) {
            $start = Carbon::parse($start);
            $end   = $end === null ? $to : Carbon::parse($end);

            $start = $start->greaterThan($from) ? $start : $from;
            $end   = $end->lessThan($to) ? $end : $to;

            if ($end->greaterThan($start)) {
                $sum += $start->diffInSeconds($end);
            }
        }

        return $sum;
    }

    /**
     * Marks a card as blocked, with a reason.
     *
     * @throws ValidationException (422) without a valid reason or when it is already blocked.
     * @throws NotAllowedException when the caller may not edit the card.
     */
    public static function block(string $itemUuid, ?string $type, ?string $note): Items
    {
        $item = self::findEditableOrFail($itemUuid);

        if ($error = self::validationError($type, $note)) {
            throw ValidationException::withMessages(['blocked_reason_type' => [$error]]);
        }

        if ($item->is_blocked) {
            throw ValidationException::withMessages(['blocked_reason_type' => ['This task is already blocked.']]);
        }

        $me  = UserHelper::me()?->id;
        $now = Carbon::now();

        DB::transaction(function () use ($item, $type, $note, $me, $now) {
            DB::table('flow_items')->where('id', $item->id)->update([
                'is_blocked'          => true,
                'blocked_reason_type' => $type,
                'blocked_note'        => $note,
                'blocked_at'          => $now,
                'blocked_by_iam_user_id' => $me,
                'updated_at'          => $now,
            ]);

            DB::table('flow_item_block_events')->insert([
                'uuid'                   => (string) Str::uuid(),
                'flow_item_id'           => $item->id,
                'iam_account_id'         => $item->iam_account_id,
                'reason_type'            => $type,
                'note'                   => $note,
                'blocked_at'             => $now,
                'blocked_by_iam_user_id' => $me,
            ]);

            // The SLA clock stops while blocked (stages with sla_pauses_when_blocked): no deadline to breach.
            if (self::stagePauses((int) $item->flow_stage_id)) {
                DB::table('flow_items')->where('id', $item->id)->update(['sla_breached_at' => null]);
            }
        });

        return self::refreshed($item);
    }

    /**
     * Clears the blocked flag. The SLA deadline of a pausing stage is rebuilt from the block periods.
     *
     * @throws ValidationException when the task is not blocked.
     */
    public static function unblock(string $itemUuid): Items
    {
        $item = self::findEditableOrFail($itemUuid);

        if (!$item->is_blocked) {
            throw ValidationException::withMessages(['blocked_reason_type' => ['This task is not blocked.']]);
        }

        $me  = UserHelper::me()?->id;
        $now = Carbon::now();

        DB::transaction(function () use ($item, $me, $now) {
            DB::table('flow_item_block_events')
                ->where('flow_item_id', $item->id)
                ->whereNull('unblocked_at')
                ->update(['unblocked_at' => $now, 'unblocked_by_iam_user_id' => $me]);

            DB::table('flow_items')->where('id', $item->id)->update([
                'is_blocked'             => false,
                'blocked_reason_type'    => null,
                'blocked_note'           => null,
                'blocked_at'             => null,
                'blocked_by_iam_user_id' => null,
                'updated_at'             => $now,
            ]);

            $stage = Stages::withoutGlobalScopes()->where('id', $item->flow_stage_id)->first();

            if ($stage && $stage->sla_pauses_when_blocked && $stage->sla_days !== null && !$stage->is_won && !$stage->is_lost && $item->last_stage_changed_at) {
                $deadline = self::slaDeadline($item->last_stage_changed_at, (int) $stage->sla_days, self::periodsOf((int) $item->id), $now);

                DB::table('flow_items')->where('id', $item->id)->update(['sla_breached_at' => $deadline]);
            }
        });

        return self::refreshed($item);
    }

    /**
     * SLA deadline for a card entering $stage at $enteredAt. A blocked card entering a pausing stage has no
     * deadline until it is unblocked; otherwise it is the normal entered + sla_days.
     */
    public static function deadlineForEntry(Items $item, Stages $stage, $enteredAt): ?Carbon
    {
        if (self::columnsExist() && $item->is_blocked && $stage->sla_pauses_when_blocked) {
            return null;
        }

        return ItemsService::calculateSlaBreachedAt($stage, $enteredAt);
    }

    /**
     * Block state of the given cards for the board payload, keyed by item id. Empty before the DDL.
     *
     * @param  array<int, int> $itemIds
     * @return array<int, array<string, mixed>>
     */
    public static function boardState(array $itemIds): array
    {
        if (!self::columnsExist() || !$itemIds) {
            return [];
        }

        return DB::table('flow_items as fi')
            ->leftJoin('iam_users as bu', 'bu.id', '=', 'fi.blocked_by_iam_user_id')
            ->whereIn('fi.id', $itemIds)
            ->where('fi.is_blocked', true)
            ->get(['fi.id', 'fi.blocked_reason_type', 'fi.blocked_note', 'fi.blocked_at', 'bu.uuid as blocked_by'])
            ->mapWithKeys(fn ($r) => [(int) $r->id => [
                'is_blocked'          => true,
                'blocked_reason_type' => $r->blocked_reason_type,
                'blocked_note'        => $r->blocked_note,
                'blocked_at'          => Carbon::parse($r->blocked_at)->toIso8601String(),
                'blocked_by'          => $r->blocked_by,
            ]])
            ->all();
    }

    /**
     * Notifies about cards blocked longer than their pipeline's blocked_alert_hours (null = off). One alert per
     * blocked period: the block event is stamped with alerted_at. Recipients: the card's owner and the pipeline's
     * responsible person. Run hourly by flow:alert-blocked-items.
     *
     * @return int notifications created
     */
    public static function alertOverdue(): int
    {
        if (!self::columnsExist() || !Schema::hasColumn('flow_pipelines', 'blocked_alert_hours')) {
            return 0;
        }

        $due = DB::table('flow_item_block_events as e')
            ->join('flow_items as fi', 'fi.id', '=', 'e.flow_item_id')
            ->join('flow_pipelines as fp', 'fp.id', '=', 'fi.flow_pipeline_id')
            ->whereNull('e.unblocked_at')
            ->whereNull('e.alerted_at')
            ->whereNull('fi.deleted_at')
            ->whereNotNull('fp.blocked_alert_hours')
            ->whereRaw("e.blocked_at <= now() - (fp.blocked_alert_hours * interval '1 hour')")
            ->get(['e.id as event_id', 'e.reason_type', 'e.note', 'e.blocked_at', 'fi.id as item_id', 'fi.uuid as item_uuid',
                'fi.iam_user_id as owner_id', 'fi.iam_account_id', 'fp.responsible_iam_user_id as responsible_id', 'fp.uuid as pipeline_uuid', 'fp.name as pipeline_name']);

        $created = 0;

        foreach ($due as $row) {
            // Stamp first: a failure while notifying must not turn into a notification every hour.
            $claimed = DB::table('flow_item_block_events')
                ->where('id', $row->event_id)
                ->whereNull('alerted_at')
                ->update(['alerted_at' => Carbon::now()]);

            if (!$claimed) {
                continue;
            }

            $recipients = collect([$row->owner_id, $row->responsible_id])->filter()->unique()->values();

            foreach ($recipients as $userId) {
                $created += self::notify((int) $userId, $row) ? 1 : 0;
            }
        }

        return $created;
    }

    /**
     * Sends one in-app notification (Communication module) when that module is installed.
     */
    private static function notify(int $userId, object $row): bool
    {
        $service = '\\NextDeveloper\\Communication\\Services\\NotificationsService';

        if (!class_exists($service) || !$row->iam_account_id) {
            Log::info('[Flow] Blocked-too-long alert not sent: no notification service or card account.', ['flow_item_id' => $row->item_uuid]);

            return false;
        }

        try {
            UserHelper::runAsAdmin(fn () => $service::create([
                'severity'       => 'warning',
                'object_type'    => Items::class,
                'object_id'      => (int) $row->item_id,
                'iam_user_id'    => $userId,
                'iam_account_id' => (int) $row->iam_account_id,
                'data'           => [
                    'type'        => 'flow_item_blocked_too_long',
                    'flow_item_id' => $row->item_uuid,
                    'pipeline_id' => $row->pipeline_uuid,
                    'pipeline'    => $row->pipeline_name,
                    'reason_type' => $row->reason_type,
                    'note'        => $row->note,
                    'blocked_at'  => Carbon::parse($row->blocked_at)->toIso8601String(),
                ],
            ]));

            return true;
        } catch (\Throwable $e) {
            Log::warning('[Flow] Blocked-too-long alert failed: ' . $e->getMessage(), ['flow_item_id' => $row->item_uuid]);

            return false;
        }
    }

    /**
     * Block periods of a card as [start, end|null] pairs, oldest first.
     *
     * @return array<int, array{0: string, 1: string|null}>
     */
    /**
     * sla_pauses_when_blocked of every stage of a pipeline, keyed by stage id (the board payload). Empty before the DDL.
     *
     * @return array<int, bool>
     */
    public static function pausesForPipeline(int $pipelineId): array
    {
        if (!self::columnsExist()) {
            return [];
        }

        return Stages::withoutGlobalScopes()
            ->where('flow_pipeline_id', $pipelineId)
            ->whereNull('deleted_at')
            ->get(['id', 'sla_pauses_when_blocked'])
            ->mapWithKeys(fn ($s) => [(int) $s->id => (bool) $s->sla_pauses_when_blocked])
            ->all();
    }

    /**
     * sla_pauses_when_blocked to copy when a stage is cloned. Empty before the DDL.
     *
     * @return array<string, bool>
     */
    public static function cloneAttributes(Stages $stage): array
    {
        return self::columnsExist() ? ['sla_pauses_when_blocked' => (bool) $stage->sla_pauses_when_blocked] : [];
    }

    private static function periodsOf(int $itemId): array
    {
        return DB::table('flow_item_block_events')
            ->where('flow_item_id', $itemId)
            ->orderBy('blocked_at')
            ->get(['blocked_at', 'unblocked_at'])
            ->map(fn ($r) => [$r->blocked_at, $r->unblocked_at])
            ->all();
    }

    private static function stagePauses(int $stageId): bool
    {
        return (bool) Stages::withoutGlobalScopes()->where('id', $stageId)->value('sla_pauses_when_blocked');
    }

    private static function findEditableOrFail(string $itemUuid): Items
    {
        if (!self::columnsExist()) {
            throw new NotAllowedException('Blocking is not available yet: the database update for it has not been applied.');
        }

        // Scoped lookup = the caller can see the card; update permission = the caller may edit it.
        $item = Items::where('uuid', $itemUuid)->first();

        if (!$item || !UserHelper::can('update', $item)) {
            throw new NotAllowedException('We cannot find this task, or you are not allowed to change it.');
        }

        return $item;
    }

    private static function refreshed(Items $item): Items
    {
        CacheHelper::deleteKeys(Items::class, $item->uuid);
        PipelinesService::invalidateBoardByPipelineId($item->flow_pipeline_id);

        return Items::withoutGlobalScopes()->where('id', $item->id)->first();
    }
}
