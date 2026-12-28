<?php

namespace NextDeveloper\Flow\Services;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use NextDeveloper\Commons\Common\Cache\CacheHelper;
use NextDeveloper\Commons\Database\Models\PusherLogs;
use NextDeveloper\Commons\Database\Models\Pushers;
use NextDeveloper\Commons\Exceptions\NotAllowedException;
use NextDeveloper\Commons\Services\PushersService;
use NextDeveloper\Events\Services\Events;
use NextDeveloper\Flow\Database\Models\Automations;
use NextDeveloper\Flow\Database\Models\ItemValues;
use NextDeveloper\Flow\Database\Models\ItemWatchers;
use NextDeveloper\Flow\Database\Models\Items;
use NextDeveloper\Flow\Database\Models\ItemsPerspective;
use NextDeveloper\Flow\Database\Models\StageHistories;
use NextDeveloper\Flow\Database\Models\StageRequiredColumns;
use NextDeveloper\Flow\Database\Models\Stages;
use NextDeveloper\Flow\Jobs\TriggerSlaBreachAutomationJob;
use NextDeveloper\Flow\Services\AbstractServices\AbstractItemsService;
use NextDeveloper\Commons\Helpers\DatabaseHelper;
use NextDeveloper\IAM\Database\Models\Users;
use NextDeveloper\IAM\Helpers\UserHelper;

/**
 * This class is responsible from managing the data for Items
 *
 * Class ItemsService.
 *
 * @package NextDeveloper\Flow\Database\Models
 */
class ItemsService extends AbstractItemsService
{
    /**
     * object_type of flow items that are CRM opportunities.
     */
    public const OPPORTUNITY_TYPE = 'NextDeveloper\CRM\Opportunities';

    /**
     * crm_opportunities.opportunity_stage an opportunity falls back to when its card leaves a won / lost stage.
     */
    public const OPPORTUNITY_REOPENED_STAGE = 'negotiation';

    // EDIT AFTER HERE - WARNING: ABOVE THIS LINE MAY BE REGENERATED AND YOU MAY LOSE CODE

        /**
     * Creates the item, records the initial history entry and fires item_created automations.
     */
    public static function create(array $data)
    {
        $values = $data['values'] ?? [];
        unset($data['values']);

        self::assertPipelineAccessible($data['flow_pipeline_id'] ?? null);
        self::assertStageOfPipeline($data['flow_stage_id'] ?? null, $data['flow_pipeline_id'] ?? null);

        if (!empty($data['object_id']) && !empty($data['object_type']) && Str::isUuid($data['object_id'])) {
            // The card changes its object (probability, outcome, owner), so seeing the object is not enough.
            $data['object_id'] = self::resolveObjectId($data['object_type'], $data['object_id'], 'update');
        }

        // A card without an object (leo4#1243): custom pipelines only, and it needs a title.
        if (empty($data['object_id'])) {
            unset($data['object_type'], $data['object_id']);
            self::assertObjectlessAllowed($data['flow_pipeline_id'] ?? null, $data['title'] ?? null);
            $data['title'] = trim($data['title']);
        }

        // Auto assignment: when the caller did not name an owner, the pipeline decides (sales team round-robin,
        // else its responsible person). An explicit iam_user_id (importers, campaign jobs) is never overridden.
        $assigneeId = null;
        if (empty($data['iam_user_id']) && !empty($data['flow_pipeline_id'])) {
            $pipelineId = DatabaseHelper::uuidToId('\NextDeveloper\Flow\Database\Models\Pipelines', $data['flow_pipeline_id']);
            // Everything below is checked against the caller's current account (cross-tenant guard).
            $accountId = (int) UserHelper::currentAccount()->id;
            $objectOwnerId = ItemAssignmentService::objectOwnerId($data['object_type'] ?? null, $data['object_id'] ?? null, $accountId);

            $assigneeId = $pipelineId ? ItemAssignmentService::resolveAssignee((int) $pipelineId, $accountId, $objectOwnerId) : null;

            if ($assigneeId) {
                $data['iam_user_id'] = Users::withoutGlobalScopes()->where('id', $assigneeId)->value('uuid');
            }
        }

        // Owner of the new card: explicit (importers, assignment above) or the creator by default;
        // an explicit null means "no owner". A stage that requires an owner refuses an unowned card.
        $ownerId = array_key_exists('iam_user_id', $data)
            ? DatabaseHelper::uuidToId(Users::class, $data['iam_user_id'])
            : UserHelper::me()?->id;

        $write = function () use ($data, $values) {
            return DB::transaction(function () use ($data, $values) {
                $item = parent::create($data);

                self::saveValues($item, $values);

                return $item;
            });
        };

        // WIP limit: a new card enters its stage. The count check and the insert share the stage row lock.
        // By id or uuid: system callers (the lead importer) pass the integer id, because a uuid would be resolved
        // through their authorization scope and miss another account's stage.
        $entryStage = !empty($data['flow_stage_id'])
            ? Stages::withoutGlobalScopes()->where(self::refColumn($data['flow_stage_id']), $data['flow_stage_id'])->first()
            : null;

        if ($entryStage) {
            ItemOwnerService::assertCanEnter($entryStage, $ownerId ? (int) $ownerId : null);
        }

        $item = $entryStage ? WipLimitService::guardEntry($entryStage, $write) : $write();

        ItemOwnerService::logChange($item, null, $item->iam_user_id ? (int) $item->iam_user_id : null, UserHelper::me()?->id);

        // The linked CRM object follows the assignee (opportunity / task owner), see ItemAssignmentService.
        if ($assigneeId) {
            ItemAssignmentService::assignObject($item->object_type, $item->object_id, $assigneeId, (int) UserHelper::currentAccount()->id);
        }

        $stage = Stages::withoutGlobalScopes()->where('id', $item->flow_stage_id)->first();

        // Store when the item's SLA in its first stage runs out (see calculateSlaBreachedAt).
        $slaBreachedAt = self::calculateSlaBreachedAt(
            $stage,
            $item->last_stage_changed_at ?? $item->created_at
        );

        self::syncObjectProbability($item, $stage);
        self::syncTaskState($item, $stage);
        self::syncOpportunityOutcome($item, $stage);

        if ($slaBreachedAt) {
            // By id, not through parent::update(): that looks the item up by uuid through the caller's authorization
            // scope, which a system caller (the lead importer) creating another account's card does not pass.
            Items::withoutGlobalScopes()->whereKey($item->id)->update(['sla_breached_at' => $slaBreachedAt]);
            $item = $item->fresh();
        }

        StageEventService::record($item, null, (int) $item->flow_stage_id, $item->iam_user_id ? (int) $item->iam_user_id : null);

        self::fireAutomations($item, null, $item->flow_stage_id, 'item_created');

        // A new item changes the board: drop the cached board snapshots of its pipeline.
        PipelinesService::invalidateBoardByPipelineId($item->flow_pipeline_id);

        return $item;
    }

    /**
     * Updates the item. When flow_stage_id changes, validates required columns,
     * resets the checklist, records history, fires automations and notifies watchers.
     */
    public static function update($id, array $data)
    {
        $item = Items::where('uuid', $id)->first();

        if (!$item) {
            throw new NotAllowedException(
                'We cannot find the related object to update. ' .
                'Maybe you dont have the permission to update this object?'
            );
        }

        // Owner changes from a request: owner_id (uuid of an account member, null clears it) or assign_to_me.
        // Both are turned into iam_user_id here; the request never carries iam_user_id itself.
        if (!empty($data['assign_to_me'])) {
            $data['iam_user_id'] = UserHelper::me()->id;
        } elseif (array_key_exists('owner_id', $data)) {
            $data['iam_user_id'] = ItemOwnerService::resolveOwnerId($data['owner_id']);
        }
        unset($data['assign_to_me'], $data['owner_id']);

        // An owner given here is someone's choice (the CRM change-owner action, leo4#1534): mark it manual so a
        // later change of the pipeline's responsible person leaves this card alone. The HTTP request does not
        // accept iam_user_id, and the responsible-person bulk assignment writes the column directly.
        if (array_key_exists('iam_user_id', $data) && !array_key_exists('is_owner_manual', $data)
            && self::hasOwnerManualColumn()) {
            $data['is_owner_manual'] = true;
        }

        // Internal, never from a request (the form request only passes validated fields): the automation that
        // moves the card (FlowStagePusher), kept in the stage event.
        $automationId = $data['flow_automation_id'] ?? null;
        unset($data['flow_automation_id']);

        $isStageMove = false;
        $oldStageId  = $item->flow_stage_id;
        $newStageId  = null;

        // The owner after this update: the one being set here, else the current one.
        $oldOwnerId = $item->iam_user_id ? (int) $item->iam_user_id : null;
        $newOwnerId = array_key_exists('iam_user_id', $data)
            ? (DatabaseHelper::uuidToId(Users::class, $data['iam_user_id']) ?: null)
            : $oldOwnerId;

        // A card never sits in a stage of another pipeline, whether the stage, the pipeline or both change.
        if (!empty($data['flow_pipeline_id'])) {
            self::assertPipelineAccessible($data['flow_pipeline_id']);
        }
        if (!empty($data['flow_stage_id']) || !empty($data['flow_pipeline_id'])) {
            self::assertStageOfPipeline(
                $data['flow_stage_id'] ?? (int) $item->flow_stage_id,
                $data['flow_pipeline_id'] ?? (int) $item->flow_pipeline_id
            );
        }

        if (array_key_exists('flow_stage_id', $data)) {
            $stage = Stages::withoutGlobalScopes()
                ->where(self::refColumn($data['flow_stage_id']), $data['flow_stage_id'])
                ->first();

            if (!$stage) {
                throw new NotAllowedException('Stage not found: ' . $data['flow_stage_id']);
            }

            $newStageId = $stage->id;
            // Replace UUID with the resolved integer so parent::update() skips re-conversion
            $data['flow_stage_id'] = $newStageId;

            if ($newStageId !== $oldStageId) {
                self::validateStageEntry($item, $newStageId);

                // Ownership rule of the target stage (the same request may assign the owner and move: "assign to me and move").
                ItemOwnerService::assertCanEnter($stage, $newOwnerId);

                $isStageMove                   = true;
                $data['checklist_state']       = null;
                $data['last_stage_changed_at'] = now();
                // New stage visit: new SLA deadline, and no SLA action taken yet.
                $data['sla_breached_at']       = ItemBlockService::deadlineForEntry($item, $stage, $data['last_stage_changed_at']);
                $data['sla_actioned_at']       = null;
            } else {
                Log::info('[ItemsService::update] flow_stage_id unchanged — no stage move, automations will not fire.', [
                    'flow_item_id' => $item->uuid,
                    'stage_id'     => $newStageId,
                ]);
            }
        }

        // WIP limit: only a real stage change adds a card to the target stage (reordering inside a column
        // never does). The count check and the update share the target stage's row lock.
        $model = $isStageMove
            ? WipLimitService::guardEntry($stage, fn () => parent::update($id, $data))
            : parent::update($id, $data);

        // Owner changed: log it, and let the linked object (task / opportunity) follow the new owner.
        if ($newOwnerId !== $oldOwnerId) {
            ItemOwnerService::logChange($model, $oldOwnerId, $newOwnerId, UserHelper::me()?->id);

            if ($newOwnerId) {
                ItemAssignmentService::assignObject($model->object_type, $model->object_id, $newOwnerId, (int) UserHelper::currentAccount()->id);
            }
        }

        Log::info('[ItemsService::update] Stage move check', [
            'flow_item_id'  => $item->uuid,
            'old_stage_id'  => $oldStageId,
            'new_stage_id'  => $newStageId,
            'is_stage_move' => $isStageMove,
        ]);

        if ($isStageMove) {
            // The previous stage's default tells us whether the user changed the probability by hand.
            $previousStageProbability = Stages::withoutGlobalScopes()->where('id', $oldStageId)->value('probability');

            self::syncObjectProbability($model, $stage, $previousStageProbability);
            self::syncTaskState($model, $stage);
            self::syncOpportunityOutcome($model, $stage);

            // Logged by a query (not the model) so automation / queued moves with no user are recorded too.
            StageEventService::record($model, (int) $oldStageId, (int) $newStageId, UserHelper::me()?->id, $automationId);

            self::fireAutomations($model, $oldStageId, $newStageId, 'stage_exited');
            self::fireAutomations($model, $oldStageId, $newStageId, 'stage_entered');
            self::fireAutomations($model, $oldStageId, $newStageId, 'item_moved');
            self::notifyWatchers($model);
        }

        // Any item change (stage move, position, checklist...) alters the board: drop its snapshots.
        PipelinesService::invalidateBoardByPipelineId($model->flow_pipeline_id);

        return $model;
    }

    /**
     * flow_items.is_owner_manual exists (schemas/changes/2026_12_15_flow_items_owner_manual.sql). Until that DDL
     * runs, owner changes keep working and are simply not marked. Checked once per process.
     */
    public static function hasOwnerManualColumn(): bool
    {
        static $exists = null;

        return $exists ??= Schema::hasColumn('flow_items', 'is_owner_manual');
    }

    /**
     * When the item's SLA in this stage runs out: entered + sla_days. It is stored
     * at stage entry (and may be in the future), so "breached" is simply
     * sla_breached_at <= now() — no scheduler needs to flip anything. NULL when the
     * stage has no SLA or is a won/lost stage (same rules as the old view logic).
     */
    public static function calculateSlaBreachedAt(?Stages $stage, $enteredAt): ?Carbon
    {
        if (!$stage || $stage->sla_days === null || $stage->is_won || $stage->is_lost || !$enteredAt) {
            return null;
        }

        return Carbon::parse($enteredAt)->addDays($stage->sla_days);
    }

    /**
     * Recalculates sla_breached_at for every item in a stage. Needed when the
     * stage's sla_days or won/lost flags change (see StagesService::update) and by
     * the backfill. Returns the number of items updated.
     */
    public static function recalculateSlaBreachedAtForStage(Stages $stage): int
    {
        $query = Items::withoutGlobalScopes()
            ->where('flow_stage_id', $stage->id)
            ->whereNull('deleted_at');

        if ($stage->deleted_at || $stage->sla_days === null || $stage->is_won || $stage->is_lost) {
            return $query->update(['sla_breached_at' => null]);
        }

        // Stage that pauses its SLA while blocked: a blocked card has no deadline until it is unblocked, the
        // others get the deadline plus the blocked time of this stage visit (ItemBlockService::slaDeadline, in SQL).
        if ($stage->sla_pauses_when_blocked && ItemBlockService::columnsExist()) {
            (clone $query)->where('is_blocked', true)->update(['sla_breached_at' => null]);

            return $query->whereNotNull('last_stage_changed_at')->where('is_blocked', false)->update([
                'sla_breached_at' => DB::raw(
                    'last_stage_changed_at + make_interval(days => ' . (int) $stage->sla_days . ')'
                    . " + COALESCE((SELECT sum(GREATEST(COALESCE(e.unblocked_at, now()) - GREATEST(e.blocked_at, flow_items.last_stage_changed_at), interval '0'))"
                    . ' FROM flow_item_block_events e WHERE e.flow_item_id = flow_items.id), interval \'0\')'
                ),
            ]);
        }

        // Same arithmetic as calculateSlaBreachedAt, done in bulk in the database.
        return $query->whereNotNull('last_stage_changed_at')->update([
            'sla_breached_at' => DB::raw('last_stage_changed_at + make_interval(days => ' . (int) $stage->sla_days . ')'),
        ]);
    }

    /**
     * Copies the stage's probability onto the item's linked object (e.g. a CRM
     * opportunity) when that object has a probability field, so a deal shows the
     * win probability its pipeline stage defines. Called whenever an item enters a
     * stage (create, move, restore). Written with a query update so the object's
     * observers and authorization checks do not block this system-side sync.
     */
    /**
     * The column a pipeline/stage reference is matched on: an integer (or a string of digits) is the row id, anything
     * else the uuid. Callers send either: the API the uuid, system callers the id.
     */
    public static function refColumn(mixed $ref): string
    {
        return is_int($ref) || (is_string($ref) && ctype_digit($ref)) ? 'id' : 'uuid';
    }

    /**
     * A pipeline named by uuid (a request) must be one the caller can see. Integer ids come from system code.
     */
    private static function assertPipelineAccessible(mixed $pipelineRef): void
    {
        if (empty($pipelineRef) || self::refColumn($pipelineRef) === 'id' || UserHelper::bypassRolesCheck()) {
            return;
        }

        if (!\NextDeveloper\Flow\Database\Models\Pipelines::where('uuid', $pipelineRef)->exists()) {
            throw new NotAllowedException('Cannot find or access the pipeline.');
        }
    }

    private static function assertStageOfPipeline(mixed $stageRef, mixed $pipelineRef): void
    {
        if (empty($stageRef) || empty($pipelineRef)) {
            return;
        }

        $stage = Stages::withoutGlobalScopes()->where(self::refColumn($stageRef), $stageRef)->first();
        $pipelineId = self::refColumn($pipelineRef) === 'id'
            ? (int) $pipelineRef
            : (int) \NextDeveloper\Flow\Database\Models\Pipelines::withoutGlobalScopes()->where('uuid', $pipelineRef)->value('id');

        if (!$stage || (int) $stage->flow_pipeline_id !== $pipelineId) {
            throw new NotAllowedException('This stage does not belong to the card\'s pipeline.');
        }
    }

    /**
     * Object-less cards exist only on custom pipelines and always have a title.
     */
    private static function assertObjectlessAllowed($pipelineRef, ?string $title): void
    {
        $pipeline = $pipelineRef === null ? null : \NextDeveloper\Flow\Database\Models\Pipelines::withoutGlobalScopes()
            ->where(self::refColumn($pipelineRef), $pipelineRef)
            ->first();

        if (!$pipeline || $pipeline->kind !== 'custom') {
            throw new NotAllowedException('Only cards on a custom pipeline can be created without a linked record.');
        }

        if ($title === null || trim($title) === '') {
            throw new NotAllowedException('Give the card a title.');
        }
    }

    /**
     * @param  array<int, array{flow_column_id: string, value?: mixed}>  $values
     */
    private static function saveValues(Items $item, array $values): void
    {
        foreach ($values as $entry) {
            $column = \NextDeveloper\Flow\Database\Models\Columns::withoutGlobalScopes()
                ->where('uuid', $entry['flow_column_id'] ?? null)
                ->where('flow_pipeline_id', $item->flow_pipeline_id)
                ->first();

            if (!$column) {
                throw new NotAllowedException('A field does not belong to this pipeline.');
            }

            ItemValuesService::saveValue($item, $column, $entry['value'] ?? null);
        }
    }

    /**
     * Links a card to a record (leo4#1243). The record is resolved and authorized as on create,
     * and a record can sit on a pipeline only once.
     */
    public static function linkObject(string $itemUuid, string $objectType, string $objectUuid): Items
    {
        $item = Items::where('uuid', $itemUuid)->first();

        if (!$item) {
            throw new NotAllowedException('We cannot find this card.');
        }

        $objectId = self::resolveObjectId($objectType, $objectUuid);

        $taken = Items::withoutGlobalScopes()
            ->where('flow_pipeline_id', $item->flow_pipeline_id)
            ->where('object_type', $objectType)
            ->where('object_id', $objectId)
            ->where('id', '<>', $item->id)
            ->exists();

        if ($taken) {
            throw new NotAllowedException('This record is already on another card of this pipeline.');
        }

        $item->update(['object_type' => $objectType, 'object_id' => $objectId]);

        PipelinesService::invalidateBoardByPipelineId($item->flow_pipeline_id);

        return $item->fresh();
    }

    /**
     * Detaches the record from a card on a custom pipeline. The card keeps a title (the record's
     * name if it had none), so it stays readable on the board.
     */
    public static function unlinkObject(string $itemUuid): Items
    {
        $item = Items::where('uuid', $itemUuid)->first();

        if (!$item) {
            throw new NotAllowedException('We cannot find this card.');
        }

        if (!$item->object_id) {
            return $item;
        }

        $title = $item->title;

        if ($title === null || trim($title) === '') {
            $title = ItemsPerspective::withoutGlobalScopes()->where('id', $item->id)->value('object_name') ?: 'Card';
        }

        self::assertObjectlessAllowed($item->flow_pipeline_id, $title);

        $item->update(['object_type' => null, 'object_id' => null, 'title' => $title]);

        PipelinesService::invalidateBoardByPipelineId($item->flow_pipeline_id);

        return $item->fresh();
    }

    /**
     * Creates a CRM task and its card on a project board together (leo4#1242): both rows or
     * neither. The task goes to the given stage or the pipeline's first one. The assignee
     * defaults to the current user and must be a member of the current account; a CRM
     * account is optional.
     *
     * Schedule fields (leo4#1245): start_date, progress, is_milestone, estimated_hours and
     * parent_id, a task that must already be on this pipeline; the subtask is a card too.
     *
     * @param  array{name: string, description?: ?string, due_date?: ?string, priority?: ?int,
     *               assignee_id?: ?string, crm_account_id?: ?string, flow_stage_id?: ?string,
     *               start_date?: ?string, progress?: ?int, is_milestone?: ?bool,
     *               estimated_hours?: ?float, parent_id?: ?string}  $data
     */
    public static function createTaskItem(string $pipelineUuid, array $data): Items
    {
        $pipeline = \NextDeveloper\Flow\Database\Models\Pipelines::where('uuid', $pipelineUuid)->first();

        if (!$pipeline) {
            throw new NotAllowedException('We cannot find this pipeline.');
        }

        $stages = Stages::withoutGlobalScopes()
            ->where('flow_pipeline_id', $pipeline->id)
            ->whereNull('deleted_at')
            ->orderBy('position');

        $stage = !empty($data['flow_stage_id'])
            ? (clone $stages)->where('uuid', $data['flow_stage_id'])->first()
            : (clone $stages)->first();

        if (!$stage) {
            throw new NotAllowedException('This pipeline has no such stage.');
        }

        $task = [
            'name'        => $data['name'],
            // crm_tasks.description is NOT NULL.
            'description' => $data['description'] ?? '',
            'due_date'    => $data['due_date'] ?? null,
            'priority'    => $data['priority'] ?? null,
        ];

        foreach (['start_date', 'progress', 'is_milestone', 'estimated_hours'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null) {
                $task[$field] = $data[$field];
            }
        }

        if (!empty($data['parent_id'])) {
            $parentId = DB::table('crm_tasks')->where('uuid', $data['parent_id'])->value('id');

            $parentOnBoard = $parentId && DB::table('flow_items')
                ->where('flow_pipeline_id', $pipeline->id)
                ->where('object_type', PipelinesService::BOARD_TASK_TYPE)
                ->where('object_id', $parentId)
                ->whereNull('deleted_at')
                ->exists();

            if (!$parentOnBoard) {
                throw new NotAllowedException('The parent task is not on this project.');
            }

            $task['crm_task_id'] = $data['parent_id'];
        }

        if (!empty($data['assignee_id'])) {
            $assigneeId = DB::table('iam_users')->where('uuid', $data['assignee_id'])->value('id');

            $isMember = $assigneeId && DB::table('iam_account_user')
                ->where('iam_user_id', $assigneeId)
                ->where('iam_account_id', UserHelper::currentAccount()->id)
                ->exists();

            if (!$isMember) {
                throw new NotAllowedException('The assignee is not a member of this account.');
            }

            $task['iam_user_id'] = $data['assignee_id'];
        }

        if (!empty($data['crm_account_id'])) {
            $task['crm_account_id'] = $data['crm_account_id'];
        }

        // A pipeline that belongs to a CRM project: its tasks belong to the project too (plan, progress and
        // counts of the project roll up from them). A subtask already inherits the project of its parent.
        if (empty($task['crm_task_id']) && $pipeline->object_type === 'NextDeveloper\CRM\Projects' && $pipeline->object_id) {
            $projectUuid = DB::table('crm_projects')->where('id', $pipeline->object_id)->value('uuid');

            if ($projectUuid) {
                $task['object_type'] = \NextDeveloper\CRM\Database\Models\Projects::class;
                $task['object_id'] = $projectUuid;
            }
        }

        return DB::transaction(function () use ($task, $pipeline, $stage) {
            $created = \NextDeveloper\CRM\Services\TasksService::create($task);

            // The board card's owner is the task assignee when one is given, otherwise nobody (explicit null:
            // the pipeline's auto assignment may still pick one, and "No owner" shows until someone takes it).
            return self::create([
                'flow_pipeline_id' => $pipeline->uuid,
                'flow_stage_id'    => $stage->uuid,
                'iam_user_id'      => $data['assignee_id'] ?? null,
                'object_type'      => PipelinesService::BOARD_TASK_TYPE,
                'object_id'        => $created->uuid,
                'position'         => 0,
            ]);
        });
    }

    /**
     * A task on a project board follows its stage (leo4#1242): a won stage finishes it,
     * any other stage reopens it. Entering a stage starts a fresh SLA, so the task is no
     * longer delayed; syncTaskDelays() flips it back once that SLA runs out.
     */
    public static function syncTaskState(Items $item, ?Stages $stage = null): void
    {
        if ($item->object_type !== PipelinesService::BOARD_TASK_TYPE || !$item->object_id) {
            return;
        }

        $stage ??= Stages::withoutGlobalScopes()->where('id', $item->flow_stage_id)->first();

        if (!$stage) {
            return;
        }

        $task = DB::table('crm_tasks')->where('id', $item->object_id)->first(['uuid', 'progress', 'crm_task_id']);

        if (!$task) {
            return;
        }

        $changes = ['is_finished' => (bool) $stage->is_won, 'is_delayed' => false, 'updated_at' => now()];

        // A won stage means done: 100%. Leaving it undoes that, unless the task's progress follows
        // its subtasks (leo4#1245).
        $hasSubtasks = \NextDeveloper\CRM\Services\TaskScheduleService::hasSubtasks($item->object_id);

        if (!$hasSubtasks) {
            if ($stage->is_won) {
                $changes['progress'] = 100;
            } elseif ((int) $task->progress === 100) {
                $changes['progress'] = 0;
            }
        }

        DB::table('crm_tasks')->where('id', $item->object_id)->update($changes);

        // The query update skips the model events that normally clear the cached transformer output.
        CacheHelper::deleteKeys('Tasks', $task->uuid);

        \NextDeveloper\CRM\Services\TaskScheduleService::rollUp($task->crm_task_id);

        // A stage move changes the project's progress, counts and (derived) status.
        \NextDeveloper\CRM\Services\ProjectBoardService::rollUp(
            \NextDeveloper\CRM\Services\ProjectBoardService::projectIdOfTask($item->object_id)
        );
    }

    /**
     * Keeps crm_opportunities.opportunity_stage in step with the card's stage (leo4#1517):
     * a won stage (is_won) marks the opportunity won, a lost stage (is_lost) marks it lost.
     * Moving the card back to an open stage reopens a won / lost opportunity, unless another
     * card of the same opportunity still sits in a won / lost stage of another pipeline.
     */
    public static function syncOpportunityOutcome(Items $item, ?Stages $stage = null): void
    {
        if ($item->object_type !== self::OPPORTUNITY_TYPE || !$item->object_id) {
            return;
        }

        $stage ??= Stages::withoutGlobalScopes()->where('id', $item->flow_stage_id)->first();

        if (!$stage) {
            return;
        }

        $opportunity = DB::table('crm_opportunities')
            ->where('id', $item->object_id)
            ->whereNull('deleted_at')
            ->first(['id', 'uuid', 'opportunity_stage']);

        if (!$opportunity) {
            return;
        }

        $target = self::opportunityStageFor($stage);

        if ($target === null) {
            if (!in_array($opportunity->opportunity_stage, ['won', 'lost'], true)) {
                return;
            }

            if (self::objectHasOutcomeCard($item)) {
                return;
            }

            $target = self::OPPORTUNITY_REOPENED_STAGE;
        }

        if ($opportunity->opportunity_stage === $target) {
            return;
        }

        DB::table('crm_opportunities')
            ->where('id', $opportunity->id)
            ->update(['opportunity_stage' => $target, 'updated_at' => now()]);

        // The query update skips the model events that normally clear the cached transformer output.
        self::forgetTransformedCache('\NextDeveloper\CRM\Database\Models\Opportunities', [$opportunity->uuid]);
    }

    /**
     * Moves every card of the object to its pipeline's won (or lost) stage, the stage with
     * is_won (is_lost) and the lowest position. Cards already in such a stage, and pipelines
     * without one, are left alone. Used when an opportunity is won outside the board, e.g. its
     * quote was converted to an invoice (leo4#1517). Works without a logged-in user (queued jobs).
     * Returns the cards moved.
     *
     * @return Collection<int, Items>
     */
    public static function moveObjectToOutcomeStage(string $objectType, int $objectId, string $outcome = 'won'): Collection
    {
        $flag = $outcome === 'lost' ? 'is_lost' : 'is_won';

        $items = Items::withoutGlobalScopes()
            ->where('object_type', $objectType)
            ->where('object_id', $objectId)
            ->whereNull('deleted_at')
            ->get();

        $moved = collect();

        foreach ($items as $item) {
            $current = Stages::withoutGlobalScopes()->where('id', $item->flow_stage_id)->first();

            if ($current && $current->{$flag}) {
                continue;
            }

            $target = Stages::withoutGlobalScopes()
                ->where('flow_pipeline_id', $item->flow_pipeline_id)
                ->where($flag, true)
                ->whereNull('deleted_at')
                ->orderBy('position')
                ->first();

            if (!$target) {
                continue;
            }

            $oldStageId = $item->flow_stage_id;
            $movedAt    = now();

            // WIP limit: this runs from jobs / system events with nobody to show an error to. A full hard-limit
            // outcome stage leaves the card in its source stage and is logged (it is not dropped silently).
            try {
                ItemOwnerService::assertCanEnter($target, $item->iam_user_id ? (int) $item->iam_user_id : null);
                WipLimitService::guardEntry($target, fn () => Items::withoutGlobalScopes()->where('id', $item->id)->update([
                'flow_stage_id'         => $target->id,
                'checklist_state'       => null,
                'last_stage_changed_at' => $movedAt,
                'sla_breached_at'       => self::calculateSlaBreachedAt($target, $movedAt),
                'sla_actioned_at'       => null,
                'updated_at'            => $movedAt,
                ]));
            } catch (ValidationException $e) {
                Log::warning('[ItemsService::moveObjectToOutcomeStage] Target stage refused the card (hard WIP limit or owner required), card not moved.', [
                    'flow_item_id'  => $item->uuid,
                    'flow_stage_id' => $target->uuid,
                    'error'         => $e->getMessage(),
                ]);

                continue;
            }

            CacheHelper::deleteKeys('Items', $item->uuid);

            $item = Items::withoutGlobalScopes()->where('id', $item->id)->first();

            $previousStageProbability = $current?->probability;

            self::syncObjectProbability($item, $target, $previousStageProbability);
            self::syncTaskState($item, $target);
            self::syncOpportunityOutcome($item, $target);

            // Logged by a query: the model observer refuses the write when no user is logged in (queued jobs).
            StageEventService::record($item, (int) $oldStageId, (int) $target->id, UserHelper::me()?->id, null, $movedAt);

            self::fireAutomations($item, $oldStageId, $target->id, 'stage_exited');
            self::fireAutomations($item, $oldStageId, $target->id, 'stage_entered');
            self::fireAutomations($item, $oldStageId, $target->id, 'item_moved');
            self::notifyWatchers($item);

            PipelinesService::invalidateBoardByPipelineId($item->flow_pipeline_id);

            $moved->push($item);
        }

        return $moved;
    }

    /**
     * The opportunity_stage a stage stands for: 'won', 'lost', or null for an open stage.
     */
    public static function opportunityStageFor(Stages $stage): ?string
    {
        if ($stage->is_won) {
            return 'won';
        }

        if ($stage->is_lost) {
            return 'lost';
        }

        return null;
    }

    /**
     * Whether another live card of the item's object sits in a won or lost stage.
     */
    private static function objectHasOutcomeCard(Items $item): bool
    {
        return Items::withoutGlobalScopes()
            ->where('object_type', $item->object_type)
            ->where('object_id', $item->object_id)
            ->where('id', '!=', $item->id)
            ->whereNull('deleted_at')
            ->whereIn('flow_stage_id', Stages::withoutGlobalScopes()
                ->select('id')
                ->whereNull('deleted_at')
                ->where(fn ($query) => $query->where('is_won', true)->orWhere('is_lost', true)))
            ->exists();
    }

    /**
     * Marks tasks on project boards as delayed while their stage SLA has run out and they
     * are not finished, and clears the flag otherwise. Runs with the hourly SLA check.
     * Returns how many tasks changed.
     */
    public static function syncTaskDelays(): int
    {
        $overdue = DB::table('flow_items')
            ->select('object_id')
            ->where('object_type', PipelinesService::BOARD_TASK_TYPE)
            ->whereNull('deleted_at')
            ->whereNotNull('sla_breached_at')
            ->where('sla_breached_at', '<=', now());

        $onBoards = DB::table('flow_items')
            ->select('object_id')
            ->where('object_type', PipelinesService::BOARD_TASK_TYPE)
            ->whereNull('deleted_at');

        $delayed = DB::table('crm_tasks')
            ->whereIn('id', $overdue)
            ->where(fn ($q) => $q->whereNull('is_finished')->orWhere('is_finished', false))
            ->where(fn ($q) => $q->whereNull('is_delayed')->orWhere('is_delayed', false))
            ->update(['is_delayed' => true, 'updated_at' => now()]);

        $cleared = DB::table('crm_tasks')
            ->whereIn('id', $onBoards)
            ->whereNotIn('id', $overdue)
            ->where('is_delayed', true)
            ->update(['is_delayed' => false, 'updated_at' => now()]);

        return $delayed + $cleared;
    }

    /**
     * Copies the stage's probability onto the item's linked object (e.g. a CRM opportunity) when it has a
     * probability field. Called whenever an item enters a stage (create, move, restore).
     *
     * A probability the user set by hand is kept: only an object still on the 0 default (or NULL), or, on a stage
     * move, still on the PREVIOUS stage's probability ($previousStageProbability), is replaced. Without this, an
     * explicit probability given at create was overwritten with the "Lead" stage default right after create.
     */
    public static function syncObjectProbability(Items $item, ?Stages $stage = null, ?int $previousStageProbability = null): void
    {
        $stage ??= Stages::withoutGlobalScopes()->where('id', $item->flow_stage_id)->first();

        if (!$stage || $stage->probability === null || !$item->object_type || !$item->object_id) {
            return;
        }

        $modelClass = self::probabilityModelClass($item->object_type);

        if (!$modelClass) {
            return;
        }

        $object = $modelClass::withoutGlobalScopes()
            ->where('id', $item->object_id)
            ->whereRaw('probability IS DISTINCT FROM ?', [$stage->probability])
            // Only replace values that were never set by hand (0 / NULL / the previous stage's default).
            ->where(function ($query) use ($previousStageProbability) {
                $replaceable = array_values(array_unique(array_filter(
                    [0, $previousStageProbability],
                    fn ($probability) => $probability !== null
                )));

                $query->whereNull('probability')->orWhereIn('probability', $replaceable);
            })
            ->first(['id', 'uuid']);

        if (!$object) {
            return;
        }

        $modelClass::withoutGlobalScopes()
            ->where('id', $object->id)
            ->update(['probability' => $stage->probability]);

        // The query update skips the model events that normally clear the cached transformer output.
        CacheHelper::deleteKeys(class_basename($modelClass), $object->uuid);
    }

    /**
     * Applies the stage's probability to the linked objects of every item currently
     * in the stage. Only objects still on the 0 default or on the stage's previous
     * probability are updated, so a probability set by hand on a deal is kept.
     * Used when a stage's probability changes and by flow:sync-stage-probabilities.
     * Returns the number of objects updated.
     */
    public static function syncObjectProbabilityForStage(Stages $stage, ?int $previousProbability = null): int
    {
        if ($stage->probability === null || $stage->deleted_at) {
            return 0;
        }

        $replaceableProbabilities = array_values(array_unique(array_filter(
            [0, $previousProbability],
            fn ($probability) => $probability !== null && (int) $probability !== (int) $stage->probability
        )));

        if (!$replaceableProbabilities) {
            return 0;
        }

        $objectTypes = Items::withoutGlobalScopes()
            ->where('flow_stage_id', $stage->id)
            ->whereNull('deleted_at')
            ->distinct()
            ->pluck('object_type');

        $updated = 0;

        foreach ($objectTypes as $objectType) {
            $modelClass = $objectType ? self::probabilityModelClass($objectType) : null;

            if (!$modelClass) {
                continue;
            }

            $objectIds = Items::withoutGlobalScopes()
                ->select('object_id')
                ->where('flow_stage_id', $stage->id)
                ->where('object_type', $objectType)
                ->whereNull('deleted_at');

            $modelClass::withoutGlobalScopes()
                ->select(['id', 'uuid'])
                ->whereIn('id', $objectIds)
                ->whereIn('probability', $replaceableProbabilities)
                ->chunkById(1000, function ($objects) use ($modelClass, $stage, &$updated) {
                    $updated += $modelClass::withoutGlobalScopes()
                        ->whereIn('id', $objects->pluck('id'))
                        ->update(['probability' => $stage->probability]);

                    self::forgetTransformedCache($modelClass, $objects->pluck('uuid'));
                });
        }

        return $updated;
    }

    /**
     * Forgets the cached transformer output of the given objects and their perspectives.
     * Query-builder updates skip the model events that normally do this (CleanCache), so
     * without it the API keeps serving the old values until the cache entry expires.
     */
    private static function forgetTransformedCache(string $modelClass, iterable $uuids): void
    {
        $shortName = class_basename($modelClass);

        foreach ($uuids as $uuid) {
            Cache::forget(CacheHelper::getKey($shortName, $uuid, CacheHelper::TRANSFORMED));
            Cache::forget(CacheHelper::getKey($shortName . 'Perspective', $uuid, CacheHelper::TRANSFORMED));
        }
    }

    /**
     * Returns the model class behind a short object_type (e.g. NextDeveloper\CRM\Opportunities)
     * when that model has a fillable probability field, otherwise null.
     */
    private static function probabilityModelClass(string $objectType): ?string
    {
        $parts      = array_values(array_filter(explode('\\', $objectType)));
        $className  = array_pop($parts);
        $modelClass = '\\' . implode('\\', $parts) . '\\Database\\Models\\' . $className;

        if (!class_exists($modelClass) || !in_array('probability', (new $modelClass())->getFillable(), true)) {
            return null;
        }

        return $modelClass;
    }

    /**
     * One-off backfill for items that existed before sla_breached_at /
     * sla_actioned_at were introduced (flow:backfill-sla-timestamps):
     *   - sla_breached_at for every item, stage by stage
     *   - sla_actioned_at from the newest SLA pusher log created during the item's
     *     current stage visit, so items that were already notified are not
     *     notified again right after the deploy
     */
    public static function backfillSlaTimestamps(): array
    {
        $stages = Stages::withoutGlobalScopes()->get();
        $breachedAtUpdated = 0;

        foreach ($stages as $stage) {
            $breachedAtUpdated += self::recalculateSlaBreachedAtForStage($stage);
        }

        // Every pusher ever used by an SLA automation, including disabled ones.
        $pusherIds = Automations::withoutGlobalScopes()
            ->where('trigger', 'sla_breached')
            ->whereNotNull('common_pusher_id')
            ->pluck('common_pusher_id')
            ->unique()
            ->values()
            ->all();

        // Newest SLA push per item, across its SLA pushers.
        $lastPushAt = [];

        foreach (self::getLastPushes($pusherIds) as $key => $push) {
            $uuid = substr($key, strpos($key, ':') + 1);

            if (!isset($lastPushAt[$uuid]) || $push['last_at']->gt($lastPushAt[$uuid])) {
                $lastPushAt[$uuid] = $push['last_at'];
            }
        }

        $actionedAtUpdated = 0;

        foreach (array_chunk(array_keys($lastPushAt), 500) as $uuids) {
            $items = Items::withoutGlobalScopes()
                ->whereIn('uuid', $uuids)
                ->whereNull('deleted_at')
                ->whereNull('sla_actioned_at')
                ->get(['id', 'uuid', 'last_stage_changed_at']);

            foreach ($items as $item) {
                $pushedAt = $lastPushAt[$item->uuid];

                // Only a push from the current stage visit counts.
                if ($item->last_stage_changed_at && $pushedAt->lt($item->last_stage_changed_at)) {
                    continue;
                }

                Items::withoutGlobalScopes()->where('id', $item->id)->update(['sla_actioned_at' => $pushedAt]);
                $actionedAtUpdated++;
            }
        }

        return [
            'sla_breached_at' => $breachedAtUpdated,
            'sla_actioned_at' => $actionedAtUpdated,
        ];
    }

    public static function delete($id)
    {
        $item = Items::withoutGlobalScopes()->where('uuid', $id)->first();

        if ($item) {
            self::fireAutomations($item, $item->flow_stage_id, null, 'item_deleted');
        }

        $result = parent::delete($id);

        // The item left the board: drop the cached board snapshots of its pipeline.
        if ($item) {
            PipelinesService::invalidateBoardByPipelineId($item->flow_pipeline_id);
        }

        return $result;
    }

    public static function restore(Items $item): Items
    {
        // WIP limit: a restored card re-enters its stage, so it counts like a new entry.
        $stage = Stages::withoutGlobalScopes()->where('id', $item->flow_stage_id)->first();

        if ($stage) {
            ItemOwnerService::assertCanEnter($stage, $item->iam_user_id ? (int) $item->iam_user_id : null);
            WipLimitService::guardEntry($stage, fn () => $item->restore());
        } else {
            $item->restore();
        }

        $item = $item->fresh();

        self::syncObjectProbability($item);
        self::syncOpportunityOutcome($item);

        StageEventService::record($item, null, (int) $item->flow_stage_id, $item->iam_user_id ? (int) $item->iam_user_id : null);

        self::fireAutomations($item, null, $item->flow_stage_id, 'item_created');

        // The item is back on the board: drop the cached board snapshots of its pipeline.
        PipelinesService::invalidateBoardByPipelineId($item->flow_pipeline_id);

        return $item;
    }

    /**
     * Marks a single checklist key as complete for the given item.
     */
    public static function completeChecklistItem(string $itemUuid, string $key): Items
    {
        $item  = Items::where('uuid', $itemUuid)->firstOrFail();
        $state = $item->checklist_state ?? [];

        $state[$key] = [
            'completed'    => true,
            'completed_by' => UserHelper::me()->id,
            'completed_at' => now()->toIso8601String(),
        ];

        $item->update(['checklist_state' => $state]);

        return $item->fresh();
    }

    /**
     * Marks a single checklist key as incomplete for the given item.
     */
    public static function uncompleteChecklistItem(string $itemUuid, string $key): Items
    {
        $item  = Items::where('uuid', $itemUuid)->firstOrFail();
        $state = $item->checklist_state ?? [];

        $state[$key] = [
            'completed'    => false,
            'completed_by' => null,
            'completed_at' => null,
        ];

        $item->update(['checklist_state' => $state]);

        return $item->fresh();
    }

    /**
     * Validates that all required columns for the target stage have values on this item.
     *
     * @throws NotAllowedException if any required column value is missing.
     */
    private static function validateStageEntry(Items $item, int $newStageId): void
    {
        $requiredColumnIds = StageRequiredColumns::withoutGlobalScopes()
            ->where('flow_stage_id', $newStageId)
            ->pluck('flow_column_id');

        if ($requiredColumnIds->isEmpty()) {
            return;
        }

        $filledColumnIds = ItemValues::withoutGlobalScopes()
            ->where('flow_item_id', $item->id)
            ->whereIn('flow_column_id', $requiredColumnIds)
            ->whereNotNull('value')
            ->where('value', '<>', '')
            ->where('value', '<>', '[]')
            ->pluck('flow_column_id');

        $missing = $requiredColumnIds->diff($filledColumnIds);

        if ($missing->isNotEmpty()) {
            $labels = \NextDeveloper\Flow\Database\Models\Columns::withoutGlobalScopes()
                ->whereIn('id', $missing)
                ->orderBy('position')
                ->get(['label', 'name'])
                ->map(fn ($column) => $column->label ?: $column->name)
                ->implode(', ');

            throw new NotAllowedException('Fill in ' . $labels . ' before moving the card to this stage.');
        }
    }

    /**
     * Queries active automations for the given trigger and fires each one via the Events system.
     */
    private static function fireAutomations(Items $item, ?int $fromStageId, ?int $toStageId, string $trigger): void
    {
        $query = Automations::withoutGlobalScope(\NextDeveloper\IAM\Database\Scopes\AuthorizationScope::class)
            ->where('flow_pipeline_id', $item->flow_pipeline_id)
            ->where('is_active', true)
            ->where('trigger', $trigger);

        if ($trigger === 'stage_entered') {
            $query->where(function ($q) use ($toStageId) {
                $q->whereNull('flow_stage_id')
                  ->orWhere('flow_stage_id', $toStageId);
            });
        } elseif ($trigger === 'stage_exited' || $trigger === 'stage_left') {
            $query->where(function ($q) use ($fromStageId) {
                $q->whereNull('flow_stage_id')
                  ->orWhere('flow_stage_id', $fromStageId);
            });
        }
        // item_moved, item_created, item_deleted have no stage filter

        $automations = $query->get();

        Log::info('[ItemsService::fireAutomations] Matched automations', [
            'flow_item_id'    => $item->uuid,
            'trigger'         => $trigger,
            'from_stage_id'   => $fromStageId,
            'to_stage_id'     => $toStageId,
            'automation_ids'  => $automations->pluck('id')->all(),
        ]);

        foreach ($automations as $automation) {
            if ($automation->common_pusher_id) {
                Log::info('[ItemsService::fireAutomations] Dispatching pusher for automation', [
                    'flow_item_id'    => $item->uuid,
                    'automation_id'   => $automation->id,
                    'common_pusher_id' => $automation->common_pusher_id,
                ]);

                self::triggerPusher($automation, $item);
            }

            if (!$automation->event_name) {
                continue;
            }

            Events::fire($automation->event_name, $item);
        }
    }

    /**
     * Fires a stage-change event so registered listeners can notify each watcher.
     */
    private static function notifyWatchers(Items $item): void
    {
        $hasWatchers = ItemWatchers::withoutGlobalScopes()->where('flow_item_id', $item->id)->exists();

        if (!$hasWatchers) {
            return;
        }

        Events::fire('item_stage_changed:NextDeveloper\Flow\Items', $item);
    }

    /**
     * Used by the hourly SLA breach check. The check re-fires every hour while the
     * item is still in the breached stage, so when the pushers queue lags, each run
     * used to queue another pusher log for the same item — and once the queue caught
     * up, every one of them sent the email again. We now skip the trigger while a
     * previous log for the same pusher + item is still waiting to be executed.
     */
    public static function triggerPusherForAutomation(Automations $automation, Items $item): void
    {
        if (self::hasPendingPush($automation->common_pusher_id, $item)) {
            Log::info('[Flow] Skipping pusher trigger — a pending push already exists for this item.', [
                'flow_automation_id' => $automation->id,
                'common_pusher_id'   => $automation->common_pusher_id,
                'flow_item_id'       => $item->uuid,
            ]);

            return;
        }

        self::triggerPusher($automation, $item);
    }

    /**
     * Returns the ids of items whose SLA is breached, keyed by id for fast lookup.
     *
     * Reads flow_items_perspective.sla_breached — the same value the UI shows —
     * instead of recomputing it in PHP. The previous PHP rule floored the day count
     * ((int) diffInDays), so the check fired up to a full day after the UI already
     * showed the item as breached. Using the view keeps backend and UI identical.
     */
    public static function getSlaBreachedItemIds(): array
    {
        return ItemsPerspective::withoutGlobalScopes()
            ->where('sla_breached', true)
            ->whereNull('deleted_at')
            ->pluck('id')
            ->flip()
            ->all();
    }

    /**
     * Finds SLA-breached items and dispatches one TriggerSlaBreachAutomationJob per
     * matching (item, automation) pair. Used by flow:check-sla-breaches and
     * CheckSlaBreachesJob.
     *
     * Kept cheap on purpose — it runs inside the hourly scheduler, and the old inline
     * version (per-item automation query, per-item JSON scan of common_pusher_logs,
     * transformers and log writes) ran long enough to hold up the whole schedule:
     *   - automations are loaded first; ones whose only action is a missing or
     *     disabled pusher are dropped, and only breached items (sla_breached_at
     *     passed) in a pipeline/stage covered by a remaining automation are loaded
     *   - automations are matched to items in memory
     *   - the heavy work (transform + pusher log + event) runs in the queued job
     *
     * Automations fire once per stage visit (sla_actioned_at), and again only after
     * the pusher is changed by its owner (see slaAlreadyActioned), instead of every
     * hour while the item stays breached.
     *
     * Returns a report per breached item for the command's output:
     *   [['item' => Items, 'stage' => Stages, 'automations' => [['automation' => Automations, 'status' => string]]]]
     * Status is one of: dispatched, dry_run, skipped_already_fired.
     */
    public static function checkSlaBreaches(bool $dryRun = false): array
    {
        // Task delays follow the SLA whether or not an automation acts on it.
        if (!$dryRun) {
            self::syncTaskDelays();
        }

        // Start from the automations, not the items: only items an automation could
        // actually act on are worth loading. Most breached items have no SLA
        // automation at all, and some point at a disabled pusher.
        $automations = self::getActionableSlaAutomations();

        if ($automations->isEmpty()) {
            return [];
        }

        // Pipeline-wide automations (no stage) cover every stage of their pipeline;
        // the rest cover only their own stage.
        $pipelineIds = $automations->whereNull('flow_stage_id')->pluck('flow_pipeline_id')->unique()->values()->all();
        $stageIds    = $automations->whereNotNull('flow_stage_id')->pluck('flow_stage_id')->unique()->values()->all();

        // Breached = the stored deadline has passed (set at stage entry, see
        // calculateSlaBreachedAt). Straight from flow_items — no view needed.
        $items = Items::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereNotNull('sla_breached_at')
            ->where('sla_breached_at', '<=', now())
            ->where(function ($query) use ($pipelineIds, $stageIds) {
                $query->whereIn('flow_pipeline_id', $pipelineIds ?: [0])
                      ->orWhereIn('flow_stage_id', $stageIds ?: [0]);
            })
            ->get();

        if ($items->isEmpty()) {
            return [];
        }

        // The view does not check stages.deleted_at; the old check skipped deleted stages.
        $stages = Stages::withoutGlobalScopes()
            ->whereIn('id', $items->pluck('flow_stage_id')->unique()->values())
            ->whereNull('deleted_at')
            ->get()
            ->keyBy('id');

        $pusherIds = $automations->pluck('common_pusher_id')->filter()->unique()->values()->all();

        // When each pusher was last changed. Editing it (e.g. fixing its URL) or
        // re-enabling it bumps updated_at, which gives its items a fresh try.
        $pusherUpdatedAt = $pusherIds
            ? Pushers::withoutGlobalScopes()->whereIn('id', $pusherIds)->get(['id', 'updated_at'])->keyBy('id')
            : collect();

        $report      = [];
        $actionedIds = [];

        foreach ($items as $item) {
            $stage = $stages->get($item->flow_stage_id);

            if (!$stage) {
                continue;
            }

            // Same matching as before: pipeline-wide (no stage) or this item's stage.
            $matching = $automations->filter(function ($automation) use ($item) {
                return $automation->flow_pipeline_id === $item->flow_pipeline_id
                    && ($automation->flow_stage_id === null || $automation->flow_stage_id === $item->flow_stage_id);
            });

            if ($matching->isEmpty()) {
                continue;
            }

            $entry = ['item' => $item, 'stage' => $stage, 'automations' => []];

            foreach ($matching as $automation) {
                $alreadyActioned = self::slaAlreadyActioned(
                    $item,
                    $automation->common_pusher_id ? $pusherUpdatedAt->get($automation->common_pusher_id)?->updated_at : null
                );

                if ($alreadyActioned) {
                    $status = 'skipped_already_fired';
                } elseif ($dryRun) {
                    $status = 'dry_run';
                } else {
                    TriggerSlaBreachAutomationJob::dispatch($item->id, $automation->id, $item->flow_stage_id);
                    $status = 'dispatched';
                    $actionedIds[$item->id] = true;
                }

                $entry['automations'][] = ['automation' => $automation, 'status' => $status];
            }

            $report[] = $entry;
        }

        // Mark as actioned at dispatch time (not when the job runs), so the next
        // hourly run does not queue the same item again while its job still waits.
        foreach (array_chunk(array_keys($actionedIds), 1000) as $ids) {
            Items::withoutGlobalScopes()->whereIn('id', $ids)->update(['sla_actioned_at' => now()]);
        }

        return $report;
    }

    /**
     * SLA automations fire once per stage visit: once sla_actioned_at is set (it is
     * cleared on every stage move) they are not repeated every hour, whether the
     * push succeeded or failed. The one exception: if the automation's pusher was
     * changed by its owner after that (fixed URL, re-enabled — bumps updated_at),
     * the item gets another try, since the previous attempt may have failed only
     * because of the broken pusher.
     */
    private static function slaAlreadyActioned(Items $item, $pusherUpdatedAt): bool
    {
        if (!$item->sla_actioned_at) {
            return false;
        }

        if ($pusherUpdatedAt && $pusherUpdatedAt->gt($item->sla_actioned_at)) {
            return false;
        }

        return true;
    }

    /**
     * Active sla_breached automations that can actually do something: they fire an
     * event, or they push through a pusher that exists, has a URL and is not
     * disabled. An automation whose only action is a disabled pusher is skipped —
     * PushersService::trigger() would drop the push anyway.
     */
    private static function getActionableSlaAutomations(): Collection
    {
        $automations = Automations::withoutGlobalScopes()
            ->where('trigger', 'sla_breached')
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->get();

        $pusherIds = $automations->pluck('common_pusher_id')->filter()->unique()->values()->all();

        $usablePusherIds = $pusherIds
            ? Pushers::withoutGlobalScopes()
                ->whereIn('id', $pusherIds)
                ->whereNull('deleted_at')
                ->whereNotNull('url')
                ->where('status', '!=', 'disabled')
                ->pluck('id')
                ->flip()
                ->all()
            : [];

        return $automations->filter(function ($automation) use ($usablePusherIds) {
            return $automation->event_name
                || ($automation->common_pusher_id && isset($usablePusherIds[$automation->common_pusher_id]));
        })->values();
    }

    /**
     * Fires one sla_breached automation for one item. Called by
     * TriggerSlaBreachAutomationJob; reloads everything so a job that waited in the
     * queue does not act on stale data.
     */
    public static function fireSlaBreachAutomation(int $itemId, int $automationId, int $stageId, bool $firePusher = true): void
    {
        $item = Items::withoutGlobalScopes()
            ->where('id', $itemId)
            ->whereNull('deleted_at')
            ->first();

        $automation = Automations::withoutGlobalScopes()
            ->where('id', $automationId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->first();

        // The item may have been deleted or moved while the job was queued.
        if (!$item || $item->flow_stage_id !== $stageId) {
            Log::info('[Flow] Skipping SLA automation — item deleted or left the breached stage.', [
                'flow_item_id'       => $itemId,
                'flow_automation_id' => $automationId,
            ]);

            if ($item && $automation && $firePusher) {
                AutomationRunsService::recordSkipped($automation, $item, AutomationRunsService::REASON_ITEM_LEFT_STAGE);
            }

            return;
        }

        if (!$automation) {
            return;
        }

        // $firePusher is false when the push already ran for this stage visit and only
        // the automation's event should fire.
        if ($firePusher && $automation->common_pusher_id) {
            // Still checks for a pending log: two hourly runs can dispatch jobs for
            // the same item before either one has created its log.
            self::triggerPusherForAutomation($automation, $item);
        }

        if ($automation->event_name) {
            Events::fire($automation->event_name, $item);
        }
    }

    /**
     * For every (pusher, item) pair of the given pushers: when the latest pusher log
     * was created and whether one is still pending. One grouped query instead of one
     * JSON scan per item. The item's uuid is stored as "id" in the pushed payload.
     *
     * @return array<string, array{last_at: \Carbon\Carbon, has_pending: bool}> keyed "pusherId:itemUuid"
     */
    private static function getLastPushes(array $commonPusherIds): array
    {
        if (!$commonPusherIds) {
            return [];
        }

        return PusherLogs::withoutGlobalScopes()
            ->whereIn('common_pusher_id', $commonPusherIds)
            ->whereNull('deleted_at')
            // Skipped runs (debug records, panel-v6.2#415) never pushed anything.
            ->where('status', '!=', AutomationRunsService::STATUS_SKIPPED)
            ->selectRaw("common_pusher_id, body->>'id' as flow_item_uuid, max(created_at) as last_at, bool_or(status = 'pending') as has_pending")
            ->groupByRaw("common_pusher_id, body->>'id'")
            ->toBase()
            ->get()
            ->mapWithKeys(fn ($row) => [
                $row->common_pusher_id . ':' . $row->flow_item_uuid => [
                    'last_at'     => \Carbon\Carbon::parse($row->last_at),
                    'has_pending' => (bool) $row->has_pending,
                ],
            ])
            ->all();
    }

    /**
     * Returns true when a pusher log for the given pusher and item has not been
     * executed yet. The item's uuid is stored as "id" in the pushed payload
     * (see triggerPusher / transformObject).
     */
    private static function hasPendingPush(int $commonPusherId, Items $item): bool
    {
        return PusherLogs::withoutGlobalScopes()
            ->where('common_pusher_id', $commonPusherId)
            ->where('status', 'pending')
            ->whereNull('deleted_at')
            ->where('body->id', $item->uuid)
            ->exists();
    }

    /**
     * Returns true when the item is no longer in the stage captured in a pusher
     * payload (or no longer exists). Pusher logs are executed asynchronously and can
     * run long after they were created; pushers call this before acting so a stale
     * log does not repeat an action (e.g. an email) for an item that already moved.
     *
     * When the payload carries no stage, there is nothing to compare, so the log is
     * treated as current.
     */
    public static function hasLeftStage(string $itemUuid, ?string $snapshotStageUuid): bool
    {
        if (empty($snapshotStageUuid)) {
            return false;
        }

        $item = Items::withoutGlobalScopes()
            ->where('uuid', $itemUuid)
            ->whereNull('deleted_at')
            ->first();

        if (!$item) {
            return true;
        }

        $currentStageUuid = Stages::withoutGlobalScopes()
            ->where('id', $item->flow_stage_id)
            ->value('uuid');

        return $currentStageUuid !== $snapshotStageUuid;
    }

    private static function triggerPusher(Automations $automation, Items $item): void
    {
        // Cards without an object (custom pipelines) push only the item itself.
        $object = $item->object_type && $item->object_id
            ? self::resolveObject($item->object_type, $item->object_id)
            : null;

        $payload = array_merge(
            $automation->payload_template ?? [],
            self::transformObject($item),
            ['object' => $object ? self::withForeignKeyUuids($object, self::transformObject($object)) : null]
        );

        // A pusher that cannot push is recorded as a skipped run with its reason, so
        // the pipeline's debug view can tell why nothing was sent (panel-v6.2#415).
        $skipReason = AutomationRunsService::pusherSkipReason($automation->common_pusher_id);

        if ($skipReason) {
            AutomationRunsService::recordSkipped($automation, $item, $skipReason);

            return;
        }

        try {
            // Linked to the card through the indexed object columns; the payload is unchanged.
            PushersService::trigger($automation->common_pusher_id, $payload, Items::class, $item->id);
        } catch (\Throwable $e) {
            Log::warning('[Flow] Pusher trigger failed for automation ' . $automation->id . ': ' . $e->getMessage());
        }
    }

    /**
     * Transforms a model through its corresponding HTTP transformer if one exists.
     * Falls back to toArray() when no transformer class can be found.
     */
    private static function transformObject(object $object): array
    {
        $modelClass       = get_class($object);
        $transformerClass = str_replace('\\Database\\Models\\', '\\Http\\Transformers\\', $modelClass) . 'Transformer';

        if (class_exists($transformerClass)) {
            try {
                return (new $transformerClass())->transform($object);
            } catch (\Throwable $e) {
                Log::warning('[Flow] Transformer failed for ' . $modelClass . ': ' . $e->getMessage());
            }
        }

        return $object->toArray();
    }

    /**
     * Transformers turn foreign keys into uuids with scoped lookups, so whoever (or
     * whatever job) moved the item decides whether e.g. crm_account_id survives.
     * In a job or for a user who can't see the related row it comes back null,
     * and pushers then fail on data that is in the DB (leo4#1257). Fill those nulls
     * from the raw column, without scopes, using the `<module>_<object>_id` →
     * `<module>_<objects>` table convention.
     *
     * @param  array<string, mixed>  $transformed
     * @return array<string, mixed>
     */
    public static function withForeignKeyUuids(object $model, array $transformed): array
    {
        if (!$model instanceof Model) {
            return $transformed;
        }

        foreach ($model->getAttributes() as $column => $rawId) {
            if (
                !str_ends_with($column, '_id')
                || !is_numeric($rawId)
                || !array_key_exists($column, $transformed)
                || $transformed[$column] !== null
            ) {
                continue;
            }

            $table = self::foreignKeyTable($column);

            if (!$table) {
                continue;
            }

            $uuid = DB::table($table)->where('id', $rawId)->value('uuid');

            if ($uuid) {
                $transformed[$column] = $uuid;
            }
        }

        return $transformed;
    }

    /**
     * crm_account_id → crm_accounts, common_currency_id → common_currencies.
     * Null when no such table with a uuid column exists, checked up front so a
     * bad guess never runs a failing query (that would abort a surrounding
     * Postgres transaction).
     */
    public static function foreignKeyTable(string $column): ?string
    {
        static $tables = [];

        if (array_key_exists($column, $tables)) {
            return $tables[$column];
        }

        $table = self::guessForeignKeyTable($column);

        return $tables[$column] = ($table && Schema::hasTable($table) && Schema::hasColumn($table, 'uuid')) ? $table : null;
    }

    /**
     * The table name a `<module>_<object>_id` column points to, by convention only.
     */
    public static function guessForeignKeyTable(string $column): ?string
    {
        if (!str_ends_with($column, '_id')) {
            return null;
        }

        $parts = explode('_', Str::beforeLast($column, '_id'));

        if (count($parts) < 2) {
            return null;
        }

        $parts[] = Str::plural(array_pop($parts));

        return implode('_', $parts);
    }

    private static function resolveObject(string $objectType, int $id): ?object
    {
        $parts      = array_values(array_filter(explode('\\', $objectType)));
        $className  = array_pop($parts);
        $modelClass = '\\' . implode('\\', $parts) . '\\Database\\Models\\' . $className;

        if (!class_exists($modelClass)) {
            return null;
        }

        return $modelClass::withoutGlobalScopes()->where('id', $id)->first();
    }

    /**
     * Converts a short namespace (e.g. \NextDeveloper\CRM\Opportunities) and a UUID
     * into the integer primary key by routing through the full model class so that
     * authorization scopes are enforced and arbitrary table access is prevented.
     */
    private static function resolveObjectId(string $objectType, string $uuid, ?string $operation = null): int
    {
        $parts      = array_values(array_filter(explode('\\', $objectType)));
        $className  = array_pop($parts);
        $modelClass = '\\' . implode('\\', $parts) . '\\Database\\Models\\' . $className;

        if (!class_exists($modelClass)) {
            throw new NotAllowedException('Invalid object_type: ' . $objectType);
        }

        $object = $modelClass::where('uuid', $uuid)->first();

        if (!$object) {
            throw new NotAllowedException(
                'Cannot find or access the referenced object. ' .
                'Check that the object exists and that you have permission to use it.'
            );
        }

        if ($operation && !UserHelper::can($operation, $object)) {
            throw new NotAllowedException('You are not allowed to change the referenced object.');
        }

        return $object->id;
    }
}
