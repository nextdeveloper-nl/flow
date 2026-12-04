<?php

namespace NextDeveloper\Flow\Services;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use NextDeveloper\Commons\Database\Models\PusherLogs;
use NextDeveloper\Commons\Database\Models\Pushers;
use NextDeveloper\Commons\Services\PusherLogsService;
use NextDeveloper\Commons\Services\PushersService;
use NextDeveloper\Flow\Database\Models\Automations;
use NextDeveloper\Flow\Database\Models\Items;
use NextDeveloper\Flow\Database\Models\Pipelines;
use NextDeveloper\Flow\Database\Models\StageHistoryPerspective;
use NextDeveloper\Flow\Database\Models\Stages;
use NextDeveloper\IAM\Helpers\UserHelper;

/**
 * Debug mode for automation pipelines (panel-v6.2#415): what each automation did for
 * a card, why a run failed or was skipped, as a stable reason code the panel turns
 * into a plain explanation and a next step.
 *
 * No storage of its own. A run is a common_pusher_logs row:
 *  - pushes made by an automation are linked to the card through the log's indexed
 *    object_type/object_id columns (ItemsService::triggerPusher);
 *  - runs that pushed nothing because the pusher could not push are stored as
 *    status "skipped" with the reason in response_body;
 *  - older pushes, made before the link existed, are found by pusher + the card's
 *    uuid in the payload, limited to LEGACY_DAYS.
 * "Nothing happened" cases that leave no row (no automation for the stage, the
 * automation is off, the SLA automation already ran for this visit) are worked out
 * from the current automation settings when the timeline is read.
 */
class AutomationRunsService
{
    public const STATUS_DONE = 'done';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SKIPPED = 'skipped';

    public const STATUS_WAITING = 'waiting';

    public const REASON_SENT = 'sent';

    public const REASON_QUEUED = 'queued';

    public const REASON_PUSHER_MISSING = 'pusher_missing';

    public const REASON_PUSHER_NO_URL = 'pusher_no_url';

    public const REASON_PUSHER_DISABLED = 'pusher_disabled';

    public const REASON_ITEM_LEFT_STAGE = 'item_left_stage';

    public const REASON_NO_AUTOMATION = 'no_automation';

    public const REASON_AUTOMATION_INACTIVE = 'automation_inactive';

    public const REASON_CREATED_NOT_ENTERED = 'created_not_entered';

    public const REASON_SLA_ALREADY_FIRED = 'sla_already_fired';

    public const REASON_MAILBOX_DISCONNECTED = 'mailbox_disconnected';

    public const REASON_NO_RECIPIENT_EMAIL = 'no_recipient_email';

    public const REASON_NO_SENDING_CHANNEL = 'no_sending_channel';

    public const REASON_CARD_NOT_LINKED = 'card_not_linked';

    public const REASON_RATE_LIMITED = 'rate_limited';

    public const REASON_ENDPOINT_REJECTED = 'endpoint_rejected';

    public const REASON_ENDPOINT_NOT_FOUND = 'endpoint_not_found';

    public const REASON_ENDPOINT_ERROR = 'endpoint_error';

    public const REASON_EMAIL_FAILED = 'email_failed';

    public const REASON_SYSTEM_ERROR = 'system_error';

    public const REASON_UNKNOWN = 'unknown';

    /**
     * Pushes made before logs were linked to cards are searched this far back only.
     */
    public const LEGACY_DAYS = 30;

    /**
     * ...and only among the newest this many log ids. created_at is not indexed,
     * so the primary key bounds the scan; without it the search reads the whole
     * (7M+ rows) table whenever a pusher has no recent logs.
     */
    private const LEGACY_ID_WINDOW = 50000;

    public const MAX_DAYS = 30;

    private const MAX_RUNS = 200;

    private const MAX_SCANNED_LOGS = 2000;

    private const MAX_RESPONSE_TEXT = 2000;

    /**
     * Driver messages matched to a reason code, first match wins. Lower case.
     *
     * @var array<string, string>
     */
    private const MESSAGE_REASONS = [
        'token refresh failed' => self::REASON_MAILBOX_DISCONNECTED,
        'invalid_grant' => self::REASON_MAILBOX_DISCONNECTED,
        "scheme 'internal' is not supported" => self::REASON_SYSTEM_ERROR,
        'no owner or contact with an email address' => self::REASON_NO_RECIPIENT_EMAIL,
        'cannot resolve an email channel' => self::REASON_NO_SENDING_CHANNEL,
        'has no iam_account_id' => self::REASON_NO_SENDING_CHANNEL,
        'could not resolve opportunity' => self::REASON_CARD_NOT_LINKED,
        'has no crm_account_id' => self::REASON_CARD_NOT_LINKED,
        'has no customer account' => self::REASON_CARD_NOT_LINKED,
        'hourly push limit' => self::REASON_RATE_LIMITED,
        'item already left the stage' => self::REASON_ITEM_LEFT_STAGE,
        'missing flow_item_id' => self::REASON_SYSTEM_ERROR,
        'email delivery failed' => self::REASON_EMAIL_FAILED,
    ];

    /**
     * Why the pusher cannot push, or null when it can. Mirrors the checks in
     * PushersService::trigger(), which drops such pushes without a log.
     */
    public static function pusherSkipReason(?int $commonPusherId): ?string
    {
        if (! $commonPusherId) {
            return null;
        }

        $pusher = Pushers::withoutGlobalScopes()
            ->where('id', $commonPusherId)
            ->first(['id', 'url', 'status']);

        if (! $pusher) {
            return self::REASON_PUSHER_MISSING;
        }

        if (! $pusher->url) {
            return self::REASON_PUSHER_NO_URL;
        }

        if ($pusher->status === PushersService::STATUS_DISABLED) {
            return self::REASON_PUSHER_DISABLED;
        }

        return null;
    }

    /**
     * Stores a run that pushed nothing, linked to the card, with its reason. Never
     * throws: a failure here must not break a stage move. A missing pusher cannot be
     * stored (the log needs a pusher); the timeline works that case out on read.
     */
    public static function recordSkipped(Automations $automation, Items $item, string $reasonCode): void
    {
        if (! $automation->common_pusher_id || $reasonCode === self::REASON_PUSHER_MISSING) {
            return;
        }

        try {
            PusherLogsService::create([
                'common_pusher_id' => $automation->common_pusher_id,
                'status' => self::STATUS_SKIPPED,
                'object_type' => Items::class,
                'object_id' => $item->id,
                'body' => [
                    'id' => $item->uuid,
                    'flow_stage_id' => Stages::withoutGlobalScopes()->where('id', $item->flow_stage_id)->value('uuid'),
                    'flow_automation_id' => $automation->uuid,
                    'trigger' => $automation->trigger,
                ],
                'response_body' => [
                    'reason_code' => $reasonCode,
                    'flow_automation_id' => $automation->uuid,
                ],
                'iam_user_id' => UserHelper::me()?->id ?? $item->iam_user_id,
                'iam_account_id' => $item->iam_account_id,
            ]);
        } catch (\Throwable $e) {
            Log::warning('[Flow] Could not record a skipped automation run.', [
                'flow_automation_id' => $automation->id,
                'flow_item_id' => $item->id,
                'reason_code' => $reasonCode,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Turns a pusher log's outcome into [status, reason_code].
     *
     * @param  mixed  $responseBody  decoded response_body: a string, an array or null
     * @return array{0: string, 1: string}
     */
    public static function classify(string $logStatus, ?int $responseCode, mixed $responseBody): array
    {
        if (is_array($responseBody) && ! empty($responseBody['reason_code'])) {
            return [$logStatus === 'skipped' ? self::STATUS_SKIPPED : self::STATUS_FAILED, (string) $responseBody['reason_code']];
        }

        if ($logStatus === 'pending' || $logStatus === 'deferred') {
            return [self::STATUS_WAITING, self::REASON_QUEUED];
        }

        $text = mb_strtolower(self::responseText($responseBody));
        $matched = null;

        foreach (self::MESSAGE_REASONS as $needle => $reason) {
            if ($text !== '' && str_contains($text, $needle)) {
                $matched = $reason;
                break;
            }
        }

        if ($logStatus === 'completed') {
            // Drivers report a stale push as a successful no-op.
            return $matched === self::REASON_ITEM_LEFT_STAGE
                ? [self::STATUS_SKIPPED, self::REASON_ITEM_LEFT_STAGE]
                : [self::STATUS_DONE, self::REASON_SENT];
        }

        if ($logStatus === 'skipped') {
            return [self::STATUS_SKIPPED, $matched ?? self::REASON_UNKNOWN];
        }

        if ($matched) {
            return [self::STATUS_FAILED, $matched];
        }

        return [self::STATUS_FAILED, match (true) {
            in_array($responseCode, [401, 403], true) => self::REASON_ENDPOINT_REJECTED,
            in_array($responseCode, [404, 410], true) => self::REASON_ENDPOINT_NOT_FOUND,
            $responseCode === 429 => self::REASON_RATE_LIMITED,
            $responseCode !== null && $responseCode >= 500 => self::REASON_ENDPOINT_ERROR,
            default => self::REASON_UNKNOWN,
        }];
    }

    /**
     * One card's debug timeline: its stage moves (with the automations that match
     * them now), its runs, and a check of the automations for its current stage.
     *
     * @return array<string, mixed>
     */
    public static function itemTimeline(string $itemUuid): array
    {
        // Scoped lookup: only someone who can see the card gets its runs (404 otherwise,
        // like the card itself).
        $item = Items::where('uuid', $itemUuid)->firstOrFail();

        $stages = self::pipelineStages($item->flow_pipeline_id);
        $automations = self::pipelineAutomations($item->flow_pipeline_id);
        $pushers = self::pushersOf($automations);

        $events = [];

        $histories = StageHistoryPerspective::withoutGlobalScopes()
            ->where('flow_item_id', $item->id)
            ->orderByDesc('moved_at')
            ->limit(self::MAX_RUNS)
            ->get();

        foreach ($histories as $history) {
            $matched = self::automationsForMove($automations, $history->from_stage_id, $history->to_stage_id);
            $reason = self::moveReason($matched);

            // Created straight into a stage that only has "stage entered" automations.
            if ($reason === self::REASON_NO_AUTOMATION && $history->from_stage_id === null
                && $automations->contains(fn ($automation) => ! $automation->deleted_at && $automation->trigger === 'stage_entered'
                    && ($automation->flow_stage_id === null || $automation->flow_stage_id === $history->to_stage_id))) {
                $reason = self::REASON_CREATED_NOT_ENTERED;
            }

            $events[] = [
                'type' => 'stage_move',
                'at' => optional($history->moved_at)->toIso8601String(),
                'from_stage' => self::stageRef($stages, $history->from_stage_id),
                'to_stage' => self::stageRef($stages, $history->to_stage_id),
                'moved_by' => $history->moved_by_name,
                'automation_ids' => $matched->where('is_active', true)->pluck('uuid')->values()->all(),
                'reason_code' => $reason,
                'created' => $history->from_stage_id === null,
            ];
        }

        $since = now()->subDays(self::LEGACY_DAYS);
        $logs = self::linkedLogs([$item->id], null)
            ->concat(self::legacyLogs($automations->pluck('common_pusher_id')->filter()->unique()->values()->all(), $since, $item->uuid));

        foreach ($logs->sortByDesc('id')->take(self::MAX_RUNS) as $log) {
            $events[] = self::runEvent($log, $automations, $stages, $pushers);
        }

        usort($events, fn ($a, $b) => strcmp((string) $b['at'], (string) $a['at']));

        return [
            'item' => [
                'id' => $item->uuid,
                'title' => $item->title,
                'stage' => self::stageRef($stages, $item->flow_stage_id),
                'last_stage_changed_at' => optional($item->last_stage_changed_at)->toIso8601String(),
                'sla_breached_at' => optional($item->sla_breached_at)->toIso8601String(),
                'sla_actioned_at' => optional($item->sla_actioned_at)->toIso8601String(),
            ],
            'automations' => self::automationRefs($automations, $stages, $pushers),
            'checks' => self::currentStageChecks($item, $automations, $pushers),
            'legacy_since' => $since->toIso8601String(),
            'events' => $events,
        ];
    }

    /**
     * A pipeline's runs in the last $days days: totals, failures grouped by reason,
     * the last result of each card (for the board) and the newest runs.
     *
     * @param  array{days?: int, stage?: string|null, automation?: string|null, status?: string|null}  $filters
     * @return array<string, mixed>
     */
    public static function pipelineSummary(string $pipelineUuid, array $filters = []): array
    {
        // Scoped lookup: only someone who can see the pipeline gets its runs.
        $pipeline = Pipelines::where('uuid', $pipelineUuid)->firstOrFail();

        $days = max(1, min(self::MAX_DAYS, (int) ($filters['days'] ?? 7)));
        $since = now()->subDays($days);

        $stages = self::pipelineStages($pipeline->id);
        $automations = self::pipelineAutomations($pipeline->id);
        $pushers = self::pushersOf($automations);

        $pipelineItemIds = Items::withoutGlobalScopes()
            ->select('id')
            ->where('flow_pipeline_id', $pipeline->id);

        $logs = self::linkedLogs($pipelineItemIds, $since)
            ->concat(self::legacyLogs($automations->pluck('common_pusher_id')->filter()->unique()->values()->all(), $since, null));

        // Only the cards that appear in a run are loaded: a pipeline can have tens of thousands.
        $items = self::itemsOf($pipeline->id, $logs);

        $runs = $logs->sortByDesc('id')
            ->map(function ($log) use ($automations, $stages, $pushers, $items) {
                $run = self::runEvent($log, $automations, $stages, $pushers);
                $item = $log->object_id ? $items['by_id'][$log->object_id] ?? null : $items['by_uuid'][$log->item_uuid] ?? null;
                $run['item'] = $item ? ['id' => $item->uuid, 'title' => $item->title] : null;

                return $run;
            })
            ->filter(fn ($run) => $run['item'] !== null)
            ->values();

        $filtered = $runs->filter(function ($run) use ($filters) {
            if (! empty($filters['stage']) && ($run['stage']['id'] ?? null) !== $filters['stage']) {
                return false;
            }

            if (! empty($filters['automation']) && $run['automation_id'] !== $filters['automation']) {
                return false;
            }

            if (! empty($filters['status']) && $run['status'] !== $filters['status']) {
                return false;
            }

            return true;
        })->values();

        $totals = array_fill_keys([self::STATUS_DONE, self::STATUS_FAILED, self::STATUS_SKIPPED, self::STATUS_WAITING], 0);
        $byReason = [];
        $lastByItem = [];

        foreach ($filtered as $run) {
            $totals[$run['status']]++;

            if (in_array($run['status'], [self::STATUS_FAILED, self::STATUS_SKIPPED], true)) {
                $byReason[$run['reason_code']] ??= ['reason_code' => $run['reason_code'], 'status' => $run['status'], 'count' => 0, 'item_ids' => []];
                $byReason[$run['reason_code']]['count']++;

                if (count($byReason[$run['reason_code']]['item_ids']) < 5 && ! in_array($run['item']['id'], $byReason[$run['reason_code']]['item_ids'], true)) {
                    $byReason[$run['reason_code']]['item_ids'][] = $run['item']['id'];
                }
            }

            // Runs are newest first, so the first one seen per card is its last result.
            $lastByItem[$run['item']['id']] ??= [
                'status' => $run['status'],
                'reason_code' => $run['reason_code'],
                'at' => $run['at'],
            ];
        }

        usort($byReason, fn ($a, $b) => $b['count'] <=> $a['count']);

        return [
            'pipeline' => ['id' => $pipeline->uuid, 'name' => $pipeline->name],
            'days' => $days,
            'since' => $since->toIso8601String(),
            'automations' => self::automationRefs($automations, $stages, $pushers),
            'stages' => $stages->map(fn ($stage) => ['id' => $stage->uuid, 'name' => $stage->name])->values()->all(),
            'totals' => $totals,
            'reasons' => array_values($byReason),
            'items' => $lastByItem,
            'runs' => $filtered->take(self::MAX_RUNS)->values()->all(),
            'truncated' => $logs->count() >= self::MAX_SCANNED_LOGS,
        ];
    }

    /**
     * Logs linked to the given cards (indexed on object_id, object_type).
     *
     * @param  array<int, int>|Builder  $itemIds  ids, or a query selecting them
     */
    private static function linkedLogs(array|Builder $itemIds, ?Carbon $since): Collection
    {
        if ($itemIds === []) {
            return collect();
        }

        $query = self::logQuery()
            ->where('object_type', Items::class)
            ->whereIn('object_id', $itemIds);

        if ($since) {
            $query->where('created_at', '>=', $since);
        }

        return $query->orderByDesc('id')->limit(self::MAX_SCANNED_LOGS)->get();
    }

    /**
     * Pushes made before logs were linked to cards: the pipeline's pushers, the
     * card's uuid in the payload, newer than $since and among the newest
     * LEGACY_ID_WINDOW logs. With no card given, every card's (the caller keeps
     * only the pipeline's own).
     */
    private static function legacyLogs(array $pusherIds, Carbon $since, ?string $itemUuid): Collection
    {
        if (! $pusherIds) {
            return collect();
        }

        $maxId = (int) PusherLogs::withoutGlobalScopes()->max('id');

        $query = self::logQuery()
            ->where('id', '>', $maxId - self::LEGACY_ID_WINDOW)
            ->whereIn('common_pusher_id', $pusherIds)
            ->whereNull('object_id')
            ->where('created_at', '>=', $since);

        if ($itemUuid) {
            $query->whereRaw("body->>'id' = ?", [$itemUuid]);
        }

        return $query->orderByDesc('id')->limit(self::MAX_SCANNED_LOGS)->get();
    }

    /**
     * The pipeline's cards that appear in the given logs, by id and by uuid.
     *
     * @return array{by_id: array<int, object>, by_uuid: array<string, object>}
     */
    private static function itemsOf(int $pipelineId, Collection $logs): array
    {
        $ids = $logs->pluck('object_id')->filter()->unique()->values()->all();
        $uuids = $logs->whereNull('object_id')->pluck('item_uuid')->filter(fn ($uuid) => Str::isUuid($uuid))->unique()->values()->all();

        if (! $ids && ! $uuids) {
            return ['by_id' => [], 'by_uuid' => []];
        }

        $rows = Items::withoutGlobalScopes()
            ->toBase()
            ->where('flow_pipeline_id', $pipelineId)
            ->whereNull('deleted_at')
            ->where(function ($query) use ($ids, $uuids) {
                $query->whereIn('id', $ids ?: [0])->orWhereIn('uuid', $uuids ?: ['00000000-0000-0000-0000-000000000000']);
            })
            ->get(['id', 'uuid', 'title']);

        return [
            'by_id' => $rows->keyBy('id')->all(),
            'by_uuid' => $rows->keyBy('uuid')->all(),
        ];
    }

    /**
     * The columns a run needs, without the (large) payload body.
     */
    private static function logQuery()
    {
        return PusherLogs::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->select([
                'id', 'uuid', 'common_pusher_id', 'status', 'object_id', 'response_code',
                'response_body', 'retry_count', 'created_at', 'updated_at',
            ])
            ->selectRaw("body->>'id' as item_uuid")
            ->selectRaw("body->>'flow_stage_id' as stage_uuid")
            ->selectRaw("body->>'flow_automation_id' as automation_uuid");
    }

    /**
     * @return array<string, mixed>
     */
    private static function runEvent(PusherLogs $log, Collection $automations, Collection $stages, Collection $pushers): array
    {
        $responseBody = $log->response_body;
        [$status, $reason] = self::classify($log->status, $log->response_code, $responseBody);

        $stage = $log->stage_uuid ? $stages->firstWhere('uuid', $log->stage_uuid) : null;
        $automation = self::automationForLog($log, $automations, $stage);
        $pusher = $pushers->get($log->common_pusher_id);

        return [
            'type' => 'run',
            'id' => $log->uuid,
            'at' => optional($log->created_at)->toIso8601String(),
            'finished_at' => $log->status === 'pending' ? null : optional($log->updated_at)->toIso8601String(),
            'status' => $status,
            'reason_code' => $reason,
            'automation_id' => $automation?->uuid,
            'trigger' => $automation?->trigger,
            'stage' => $stage ? ['id' => $stage->uuid, 'name' => $stage->name, 'color' => $stage->color] : null,
            'pusher' => $pusher ? self::pusherRef($pusher) : null,
            'response_code' => $log->response_code,
            // Skipped runs carry only our own reason code: nothing technical to show.
            'response_text' => is_array($responseBody) && isset($responseBody['reason_code'])
                ? ''
                : mb_substr(self::responseText($responseBody), 0, self::MAX_RESPONSE_TEXT),
            'retry_count' => $log->retry_count,
            'can_retry' => in_array($log->status, ['pending', 'failed'], true),
            'linked' => (bool) $log->object_id,
        ];
    }

    /**
     * The automation behind a log: stored on skipped runs; otherwise the pipeline's
     * automation using the log's pusher, preferring one set on the log's stage.
     */
    private static function automationForLog(PusherLogs $log, Collection $automations, ?Stages $stage): ?Automations
    {
        if ($log->automation_uuid) {
            $stored = $automations->firstWhere('uuid', $log->automation_uuid);

            if ($stored) {
                return $stored;
            }
        }

        $candidates = $automations->where('common_pusher_id', $log->common_pusher_id);

        if ($stage && $candidates->count() > 1) {
            return $candidates->firstWhere('flow_stage_id', $stage->id) ?? $candidates->first();
        }

        return $candidates->first();
    }

    /**
     * Automations that a move from one stage to another fires, by the same rules as
     * ItemsService::fireAutomations (active or not, so "off" can be reported). A
     * history entry without a from-stage is the card's creation, which fires only
     * item_created automations (ItemsService::create).
     */
    private static function automationsForMove(Collection $automations, ?int $fromStageId, ?int $toStageId): Collection
    {
        return $automations->filter(function ($automation) use ($fromStageId, $toStageId) {
            if ($automation->deleted_at) {
                return false;
            }

            if ($fromStageId === null) {
                return $automation->trigger === 'item_created';
            }

            return match ($automation->trigger) {
                'stage_entered' => $automation->flow_stage_id === null || $automation->flow_stage_id === $toStageId,
                'stage_exited', 'stage_left' => $automation->flow_stage_id === null || $automation->flow_stage_id === $fromStageId,
                'item_moved' => true,
                default => false,
            };
        })->values();
    }

    private static function moveReason(Collection $matched): ?string
    {
        if ($matched->isEmpty()) {
            return self::REASON_NO_AUTOMATION;
        }

        if ($matched->where('is_active', true)->isEmpty()) {
            return self::REASON_AUTOMATION_INACTIVE;
        }

        return null;
    }

    /**
     * What would happen for the card in its current stage, with today's settings:
     * one entry per automation set on this stage (or the whole pipeline).
     *
     * @return array<int, array<string, mixed>>
     */
    private static function currentStageChecks(Items $item, Collection $automations, Collection $pushers): array
    {
        $checks = [];

        $forStage = $automations->filter(fn ($automation) => ! $automation->deleted_at
            && ($automation->flow_stage_id === null || $automation->flow_stage_id === $item->flow_stage_id)
            && in_array($automation->trigger, ['stage_entered', 'sla_breached'], true));

        if ($forStage->isEmpty()) {
            return [['automation_id' => null, 'trigger' => null, 'ok' => false, 'reason_code' => self::REASON_NO_AUTOMATION]];
        }

        foreach ($forStage as $automation) {
            $reason = null;

            if (! $automation->is_active) {
                $reason = self::REASON_AUTOMATION_INACTIVE;
            } elseif ($automation->common_pusher_id) {
                $pusher = $pushers->get($automation->common_pusher_id);
                $reason = match (true) {
                    ! $pusher || $pusher->deleted_at => self::REASON_PUSHER_MISSING,
                    ! $pusher->url => self::REASON_PUSHER_NO_URL,
                    $pusher->status === PushersService::STATUS_DISABLED => self::REASON_PUSHER_DISABLED,
                    default => null,
                };
            }

            if (! $reason && $automation->trigger === 'sla_breached' && $item->sla_actioned_at) {
                $pusherUpdatedAt = $pushers->get($automation->common_pusher_id)?->updated_at;

                if (! $pusherUpdatedAt || $pusherUpdatedAt->lte($item->sla_actioned_at)) {
                    $reason = self::REASON_SLA_ALREADY_FIRED;
                }
            }

            $checks[] = [
                'automation_id' => $automation->uuid,
                'trigger' => $automation->trigger,
                'ok' => $reason === null,
                'reason_code' => $reason,
            ];
        }

        return $checks;
    }

    private static function pipelineStages(int $pipelineId): Collection
    {
        return Stages::withoutGlobalScopes()
            ->where('flow_pipeline_id', $pipelineId)
            ->orderBy('position')
            ->get(['id', 'uuid', 'name', 'color', 'position', 'deleted_at'])
            ->keyBy('id');
    }

    /**
     * Every automation of the pipeline, deleted ones included, so old runs still
     * show which automation made them.
     */
    private static function pipelineAutomations(int $pipelineId): Collection
    {
        return Automations::withoutGlobalScopes()
            ->where('flow_pipeline_id', $pipelineId)
            ->get();
    }

    private static function pushersOf(Collection $automations): Collection
    {
        $ids = $automations->pluck('common_pusher_id')->filter()->unique()->values()->all();

        return $ids
            ? Pushers::withoutGlobalScopes()->whereIn('id', $ids)->get(['id', 'uuid', 'name', 'provider', 'url', 'status', 'disabled_reason', 'updated_at', 'deleted_at'])->keyBy('id')
            : collect();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function automationRefs(Collection $automations, Collection $stages, Collection $pushers): array
    {
        return $automations->whereNull('deleted_at')->map(fn ($automation) => [
            'id' => $automation->uuid,
            'trigger' => $automation->trigger,
            'is_active' => (bool) $automation->is_active,
            'event_name' => $automation->event_name,
            'stage' => self::stageRef($stages, $automation->flow_stage_id),
            'pusher' => ($pusher = $pushers->get($automation->common_pusher_id)) ? self::pusherRef($pusher) : null,
        ])->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    private static function pusherRef(Pushers $pusher): array
    {
        return [
            'id' => $pusher->uuid,
            'name' => $pusher->name,
            'provider' => $pusher->provider,
            'status' => $pusher->status,
            'disabled_reason' => $pusher->disabled_reason,
            'deleted' => (bool) $pusher->deleted_at,
        ];
    }

    /**
     * @return array{id: string, name: string, color: ?string}|null
     */
    private static function stageRef(Collection $stages, ?int $stageId): ?array
    {
        $stage = $stageId ? $stages->get($stageId) : null;

        return $stage ? ['id' => $stage->uuid, 'name' => $stage->name, 'color' => $stage->color] : null;
    }

    private static function responseText(mixed $responseBody): string
    {
        if ($responseBody === null) {
            return '';
        }

        if (is_string($responseBody)) {
            return $responseBody;
        }

        if (is_array($responseBody)) {
            foreach (['message', 'error', 'detail'] as $key) {
                if (! empty($responseBody[$key]) && is_string($responseBody[$key])) {
                    return $responseBody[$key];
                }
            }
        }

        return (string) json_encode($responseBody, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
