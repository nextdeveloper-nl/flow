<?php

namespace NextDeveloper\Flow\Services;

use Carbon\Carbon;
use Illuminate\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use NextDeveloper\Commons\Common\Cache\CacheHelper;
use NextDeveloper\Commons\Helpers\DatabaseHelper;
use NextDeveloper\Commons\Database\GlobalScopes\LimitScope;
use NextDeveloper\CRM\Database\Models\AccountsPerspective;
use NextDeveloper\CRM\Database\Models\OpportunitiesPerspective;
use NextDeveloper\CRM\Database\Models\SalesTeams;
use NextDeveloper\CRM\Database\Models\Tasks;
use NextDeveloper\IAM\Database\Models\AccountUsers;
use NextDeveloper\IAM\Database\Models\Users;
use NextDeveloper\Flow\Database\Models\ItemsPerspective;
use NextDeveloper\Flow\Database\Models\StagesPerspective;
use NextDeveloper\Flow\Http\Transformers\PipelinesTransformer;
use NextDeveloper\Flow\Services\AbstractServices\AbstractPipelinesService;
use NextDeveloper\Flow\Database\Models\Pipelines;
use NextDeveloper\Flow\Database\Models\Stages;
use NextDeveloper\Flow\Database\Models\Columns;
use NextDeveloper\Flow\Database\Models\StageRequiredColumns;
use NextDeveloper\Flow\Database\Models\Automations;
use NextDeveloper\IAM\Helpers\UserHelper;
use NextDeveloper\Commons\Exceptions\NotAllowedException;
use Illuminate\Support\Arr;
use NextDeveloper\Commons\Database\Models\Pushers;
use NextDeveloper\CRM\Database\Models\Campaigns;
use NextDeveloper\Flow\Helpers\PipelineCloneMap;
use NextDeveloper\Flow\Helpers\ResponsibleOwnerRule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * This class is responsible from managing the data for Pipelines
 *
 * Class PipelinesService.
 *
 * @package NextDeveloper\Flow\Database\Models
 */
class PipelinesService extends AbstractPipelinesService
{
    /**
     * Clones a template pipeline into a live pipeline for the current account.
     * Copies stages, columns, stage_required_columns and automations — remapping all IDs.
     *
     * @throws NotAllowedException if the referenced pipeline is not a template.
     */
    public static function cloneFromTemplate(string $templateUuid, ?string $name = null): Pipelines
    {
        $template = Pipelines::withoutGlobalScopes()
            ->where('uuid', $templateUuid)
            ->where('is_template', true)
            ->first();

        if (!$template) {
            throw new NotAllowedException('Pipeline not found or is not a template.');
        }

        $accountId = UserHelper::currentAccount()->id;
        $userId    = UserHelper::me()->id;

        return DB::transaction(function () use ($template, $name, $accountId, $userId) {
            // 1. Create new pipeline from template
            $pipeline = Pipelines::create([
                'name'           => $name ?? $template->name,
                'description'    => $template->description,
                'object_type'    => $template->object_type,
                'is_template'    => false,
                'is_system'      => false,
                'is_active'      => $template->is_active,
                'iam_account_id' => $accountId,
                'iam_user_id'    => $userId,
            ]);

            // 2. Clone stages — build old → new ID map
            $stageIdMap = [];
            $templateStages = Stages::withoutGlobalScopes()
                ->where('flow_pipeline_id', $template->id)
                ->whereNull('deleted_at')
                ->get();

            foreach ($templateStages as $stage) {
                $newStage = Stages::create([
                    'flow_pipeline_id' => $pipeline->id,
                    'name'             => $stage->name,
                    'color'            => $stage->color,
                    'position'         => $stage->position,
                    'probability'      => $stage->probability,
                    'sla_days'         => $stage->sla_days,
                    'is_won'           => $stage->is_won,
                    'is_lost'          => $stage->is_lost,
                    'checklist'        => $stage->checklist,
                    'is_active'        => $stage->is_active,
                ] + WipLimitService::cloneAttributes($stage) + ItemOwnerService::cloneAttributes($stage) + ItemBlockService::cloneAttributes($stage) + FlowMetricsService::cloneAttributes($stage));
                $stageIdMap[$stage->id] = $newStage->id;
            }

            // 3. Clone columns — build old → new ID map
            $columnIdMap = [];
            $templateColumns = Columns::withoutGlobalScopes()
                ->where('flow_pipeline_id', $template->id)
                ->whereNull('deleted_at')
                ->get();

            foreach ($templateColumns as $column) {
                $newColumn = Columns::create([
                    'flow_pipeline_id' => $pipeline->id,
                    'name'             => $column->name,
                    'label'            => $column->label,
                    'field_type'       => $column->field_type,
                    'options'          => $column->options,
                    'default_value'    => $column->default_value,
                    'is_required'      => $column->is_required,
                    'position'         => $column->position,
                    'is_active'        => $column->is_active,
                ]);
                $columnIdMap[$column->id] = $newColumn->id;
            }

            // 4. Clone stage_required_columns using the remapped stage and column IDs
            $requiredColumns = StageRequiredColumns::whereIn('flow_stage_id', array_keys($stageIdMap))->get();

            foreach ($requiredColumns as $req) {
                if (!isset($stageIdMap[$req->flow_stage_id], $columnIdMap[$req->flow_column_id])) {
                    continue;
                }
                StageRequiredColumns::create([
                    'flow_stage_id'  => $stageIdMap[$req->flow_stage_id],
                    'flow_column_id' => $columnIdMap[$req->flow_column_id],
                ]);
            }

            // 5. Clone automations using the remapped stage IDs
            $templateAutomations = Automations::withoutGlobalScopes()
                ->where('flow_pipeline_id', $template->id)
                ->whereNull('deleted_at')
                ->get();

            foreach ($templateAutomations as $automation) {
                $newStageId = $automation->flow_stage_id
                    ? ($stageIdMap[$automation->flow_stage_id] ?? null)
                    : null;

                Automations::create([
                    'flow_pipeline_id' => $pipeline->id,
                    'flow_stage_id'    => $newStageId,
                    'trigger'          => $automation->trigger,
                    'event_name'       => $automation->event_name,
                    'payload_template' => $automation->payload_template,
                    'is_active'        => $automation->is_active,
                    'iam_account_id'   => $accountId,
                ]);
            }

            return $pipeline->fresh();
        });
    }

    /**
     * Returns the catalog of pipeline templates defined in config('flow.pipeline_templates'),
     * for the "start with a template" picker UI.
     *
     * @return array
     */
    public static function listTemplates(): array
    {
        $templates = config('flow.pipeline_templates', []);

        $result = [];
        foreach ($templates as $id => $template) {
            $result[] = [
                'id'            => $id,
                'name'          => $template['name'],
                'description'   => $template['description'],
                'icon'          => $template['icon'],
                'campaign_type' => $template['campaign_type'],
                'kind'          => $template['kind'] ?? self::KIND_CUSTOM,
                'stages'        => $template['stages'],
            ];
        }

        return $result;
    }

    /**
     * Creates a real pipeline + ordered stages for the current account from a config-defined
     * template (config('flow.pipeline_templates')). Unlike cloneFromTemplate(), this does not
     * read from a DB "is_template" row — the template definition itself lives in config.
     *
     * @param string|null $responsibleUuid uuid of the responsible person, a member of the current account (leo4#1399)
     *
     * @throws NotAllowedException if the template id does not exist in config, or the responsible person is not a member.
     */
    public static function createFromTemplate(?string $templateId, ?string $name = null, ?string $kind = null, ?string $responsibleUuid = null): Pipelines
    {
        if ($kind !== null && !in_array($kind, self::KINDS, true)) {
            throw new NotAllowedException('Unknown pipeline kind: ' . $kind);
        }

        // No template: start blank for the kind (leo4#1241).
        $templateId ??= 'blank-' . ($kind ?? self::KIND_CUSTOM);

        $template = config("flow.pipeline_templates.{$templateId}");

        if (!$template) {
            throw new NotAllowedException('Pipeline template not found.');
        }

        $kind ??= $template['kind'] ?? self::KIND_CUSTOM;

        $accountId = UserHelper::currentAccount()->id;
        $userId    = UserHelper::me()->id;
        $responsibleId = self::resolveResponsible($responsibleUuid, $accountId);

        // Optional stage flags of a template are copied only once their DDL has run (see templateStageFlags).
        $stageFlagColumns = [
            'is_work_start'  => Schema::hasColumn('flow_stages', 'is_work_start'),
            'requires_owner' => Schema::hasColumn('flow_stages', 'requires_owner'),
        ];

        return DB::transaction(function () use ($template, $name, $kind, $accountId, $userId, $responsibleId, $stageFlagColumns) {
            $pipeline = Pipelines::create([
                'name'           => $name ?? $template['name'],
                'description'    => $template['description'],
                'kind'           => $kind,
                // What the items are. A campaign pipeline is re-pointed at its campaign afterwards.
                'object_type'    => self::itemObjectTypeForKind($kind),
                'is_template'    => false,
                'is_system'      => false,
                'is_active'      => true,
                'iam_account_id' => $accountId,
                'iam_user_id'    => $userId,
                'responsible_iam_user_id' => $responsibleId,
            ]);

            foreach ($template['stages'] as $position => $stage) {
                Stages::create([
                    'flow_pipeline_id' => $pipeline->id,
                    'name'             => $stage['name'],
                    'color'            => $stage['color'],
                    'position'         => $position,
                    'probability'      => $stage['probability'],
                    'sla_days'         => $stage['sla_days'],
                    'is_won'           => $stage['is_won'],
                    'is_lost'          => $stage['is_lost'],
                    'checklist'        => null,
                    'is_active'        => true,
                ] + self::templateStageFlags($stage, $stageFlagColumns));
            }

            return $pipeline->fresh();
        });
    }

    // EDIT AFTER HERE - WARNING: ABOVE THIS LINE MAY BE REGENERATED AND YOU MAY LOSE CODE

    /**
     * The optional Kanban flags a template stage may carry (is_work_start, requires_owner). A flag is copied only
     * when the template sets it and its column exists, so a template never breaks stage creation before the DDL
     * (schemas/changes/2026_12_20 and 2026_12_22) has run. Pure, so it is unit-tested.
     *
     * @param array<string, mixed>  $stage   one stage of a template
     * @param array<string, bool>   $columns which flag columns exist on flow_stages
     */
    public static function templateStageFlags(array $stage, array $columns): array
    {
        $flags = [];

        foreach (['is_work_start', 'requires_owner'] as $flag) {
            if (!empty($columns[$flag]) && array_key_exists($flag, $stage)) {
                $flags[$flag] = (bool) $stage[$flag];
            }
        }

        return $flags;
    }

    public const KIND_SALES = 'sales';
    public const KIND_MARKETING = 'marketing';
    public const KIND_PROJECT = 'project';
    public const KIND_CUSTOM = 'custom';

    /** What a pipeline is for (flow_pipelines.kind). */
    public const KINDS = [self::KIND_SALES, self::KIND_MARKETING, self::KIND_PROJECT, self::KIND_CUSTOM];

    /**
     * The item type a new pipeline of this kind is designed for. Sales, marketing and custom
     * pipelines hold opportunities for now; project pipelines hold tasks (leo4#1242).
     */
    public static function itemObjectTypeForKind(string $kind): string
    {
        return $kind === self::KIND_PROJECT ? 'NextDeveloper\CRM\Tasks' : self::BOARD_OPPORTUNITY_TYPE;
    }

    /**
     * Item object_type of CRM opportunities as stored in flow_items.object_type (short form).
     */
    private const BOARD_OPPORTUNITY_TYPE = 'NextDeveloper\CRM\Opportunities';

    /**
     * Item object_type of CRM tasks (project pipelines, leo4#1242).
     */
    public const BOARD_TASK_TYPE = 'NextDeveloper\CRM\Tasks';

    /**
     * Safety-net TTL (seconds) of the board snapshot. Write paths invalidate explicitly
     * (see invalidateBoard); the TTL only heals changes made outside Flow, such as an
     * account owner or opportunity edit, and bounds SLA time drift.
     */
    private const BOARD_CACHE_TTL = 300;

    /**
     * Returns everything the pipeline board page needs in one payload: pipeline, stages with
     * stats, ALL items of every stage with opportunity owner data, and the linked campaign.
     *
     * The payload is a disposable Redis snapshot (per pipeline + per current account, so
     * AuthorizationScope results are never shared across accounts). Pass $refresh = true to
     * drop and rebuild it from scratch; it is always safe to delete the keys.
     *
     * @param string $pipelineUuid
     * @param bool   $refresh      forget the snapshot and rebuild it
     * @return array
     */
    public static function board(string $pipelineUuid, bool $refresh = false): array
    {
        // Authorization: the pipeline is fetched through the scoped model on every request,
        // so a user can never read a snapshot of a pipeline they cannot see.
        $pipeline = Pipelines::where('uuid', $pipelineUuid)->firstOrFail();

        $key = self::boardCacheKey($pipeline->uuid, UserHelper::currentAccount()->id);

        if ($refresh) {
            Cache::forget($key);
        }

        $cached = Cache::get($key);

        if ($cached !== null) {
            return $cached;
        }

        // Only one request builds a missing snapshot; the others wait and then read it.
        try {
            return Cache::lock('lock:' . $key, 30)->block(10, function () use ($key, $pipeline) {
                $cached = Cache::get($key);

                if ($cached !== null) {
                    return $cached;
                }

                $payload = self::buildBoard($pipeline);
                Cache::put($key, $payload, self::BOARD_CACHE_TTL);

                return $payload;
            });
        } catch (LockTimeoutException $e) {
            // The builder is taking too long; build our own copy instead of failing.
            return self::buildBoard($pipeline);
        }
    }

    /**
     * Flow metrics of a pipeline for the board's metrics panel (see FlowMetricsService).
     * The pipeline is read through the scoped model, so only a pipeline the caller can see is measured.
     */
    public static function metrics(string $pipelineUuid, int $days = 90): array
    {
        $pipeline = Pipelines::where('uuid', $pipelineUuid)->firstOrFail();

        return FlowMetricsService::forPipeline($pipeline, max(1, min($days, 365)));
    }

    /**
     * Burndown, burnup and velocity of a project pipeline (see ProjectProgressService). Read through the scoped
     * model, so only a pipeline the caller can see is measured; only project pipelines have these charts.
     */
    public static function progress(string $pipelineUuid, int $days = 30): array
    {
        $pipeline = Pipelines::where('uuid', $pipelineUuid)->first();

        if (!$pipeline) {
            throw new NotAllowedException('We cannot find this pipeline.');
        }

        if ($pipeline->kind !== self::KIND_PROJECT) {
            throw new NotAllowedException('Burndown and velocity are only for project pipelines.');
        }

        return ProjectProgressService::forPipeline($pipeline, max(1, min($days, 365)));
    }

    /**
     * Drops every cached board snapshot of a pipeline (all accounts) by bumping the pipeline's
     * snapshot version; the old entries are no longer addressable and expire by TTL.
     * Called from the services that write items, stages and pipelines.
     *
     * @param string|null $pipelineUuid UUID of the pipeline (not the integer id)
     */
    public static function invalidateBoard(?string $pipelineUuid): void
    {
        if (!$pipelineUuid) {
            return;
        }

        $versionKey = CacheHelper::getKey('FlowBoard', $pipelineUuid, 'version');

        // add() only sets the key when missing, so increment() always works on an integer.
        Cache::add($versionKey, 1, 86400 * 30);
        Cache::increment($versionKey);
    }

    /**
     * Same as invalidateBoard() but takes the integer pipeline id (what items and stages store).
     */
    public static function invalidateBoardByPipelineId(?int $pipelineId): void
    {
        if (!$pipelineId) {
            return;
        }

        self::invalidateBoard(Pipelines::withoutGlobalScopes()->where('id', $pipelineId)->value('uuid'));
    }

    /**
     * Drops the board snapshots of one pipeline, or of every pipeline when $pipelineUuid is null
     * (flow:rebuild-board). Snapshots are rebuilt from scratch lazily on the next board request.
     *
     * @return int number of pipelines invalidated
     */
    public static function invalidateAllBoards(?string $pipelineUuid = null): int
    {
        $query = Pipelines::withoutGlobalScopes();

        if ($pipelineUuid) {
            $query->where('uuid', $pipelineUuid);
        }

        $uuids = $query->pluck('uuid');

        foreach ($uuids as $uuid) {
            self::invalidateBoard($uuid);
        }

        return $uuids->count();
    }

    /**
     * Creates a pipeline. A responsible person must be a member of the pipeline's account (leo4#1399).
     *
     * @throws NotAllowedException if the responsible person is not a member of the account.
     */
    public static function create(array $data)
    {
        if (array_key_exists('responsible_iam_user_id', $data)) {
            $accountId = array_key_exists('iam_account_id', $data)
                ? DatabaseHelper::uuidToId('\NextDeveloper\IAM\Database\Models\Accounts', $data['iam_account_id'])
                : UserHelper::currentAccount()->id;

            $data['responsible_iam_user_id'] = self::resolveResponsible($data['responsible_iam_user_id'], $accountId);
        }

        // The sales team must belong to the pipeline's account (round-robin assignment of its items).
        if (!empty($data['crm_sales_team_id'])) {
            $accountId = array_key_exists('iam_account_id', $data)
                ? DatabaseHelper::uuidToId('\NextDeveloper\IAM\Database\Models\Accounts', $data['iam_account_id'])
                : UserHelper::currentAccount()->id;

            self::assertTeamInAccount($data['crm_sales_team_id'], $accountId);
        }

        return parent::create($data);
    }

    /**
     * Updates the pipeline and drops its board snapshots. A responsible person must be a member of
     * the pipeline's own account (leo4#1399); null clears it.
     *
     * @throws NotAllowedException if the responsible person is not a member of the pipeline's account.
     */
    public static function update($id, array $data)
    {
        // Not a column: asks to hand the pipeline's open deals to its responsible person too (leo4#1534).
        $assignExisting = (bool) Arr::pull($data, 'assign_existing_items', false);

        if ($assignExisting) {
            // Checked before anything is written, so a refused request changes nothing.
            self::assertCanAssignResponsible();
        }

        if (array_key_exists('responsible_iam_user_id', $data)) {
            // Scoped fetch, like parent::update(): a pipeline the user can not see throws there.
            $pipeline = Pipelines::where('uuid', $id)->first();

            $data['responsible_iam_user_id'] = $pipeline
                ? self::resolveResponsible($data['responsible_iam_user_id'], $pipeline->iam_account_id)
                : null;
        }

        // The sales team must belong to the pipeline's own account; null clears it.
        if (!empty($data['crm_sales_team_id'])) {
            $pipeline = Pipelines::where('uuid', $id)->first();

            if ($pipeline) {
                self::assertTeamInAccount($data['crm_sales_team_id'], $pipeline->iam_account_id);
            }
        }

        // A new team starts a new rotation: forget where the old one stopped.
        if (array_key_exists('crm_sales_team_id', $data)) {
            $data['last_assigned_iam_user_id'] = null;
        }

        $model = parent::update($id, $data);

        if ($assignExisting) {
            self::assignResponsibleToItems($model);
        }

        self::invalidateBoard($model->uuid);

        return $model;
    }

    /**
     * How the pipeline's deals would follow a responsible person (leo4#1534), for the panel to ask before saving:
     * "Assign N existing deals to <person>? Deals you assigned by hand keep their owner."
     *
     * @param string      $pipelineUuid
     * @param string|null $userUuid the responsible person to check; null means the pipeline's current one
     *
     * @return array{follow_count: int, manual_count: int, closed_count: int, responsible_name: ?string, can_assign: bool, has_sales_team: bool}
     *
     * @throws NotAllowedException when the user is not a member of the pipeline's account.
     */
    public static function responsibleAssignmentPreview(string $pipelineUuid, ?string $userUuid = null): array
    {
        // Scoped: only a pipeline the caller can see.
        $pipeline = Pipelines::where('uuid', $pipelineUuid)->first();

        if (!$pipeline) {
            throw new NotFoundHttpException('Pipeline not found.');
        }

        $responsibleId = $userUuid
            ? self::resolveResponsible($userUuid, $pipeline->iam_account_id)
            : ($pipeline->responsible_iam_user_id ? (int) $pipeline->responsible_iam_user_id : null);

        $counts = ['follow_count' => 0, 'manual_count' => 0, 'closed_count' => 0];

        if ($responsibleId) {
            foreach (self::responsibleCandidates($pipeline) as $row) {
                if ($row->is_owner_manual) {
                    $counts['manual_count']++;
                } elseif ($row->is_closed) {
                    $counts['closed_count']++;
                } elseif (self::rowFollows($row, $responsibleId)) {
                    $counts['follow_count']++;
                }
            }
        }

        $responsible = $responsibleId
            ? Users::withoutGlobalScopes()->where('id', $responsibleId)->first(['name', 'surname', 'email'])
            : null;

        return $counts + [
            'responsible_name' => $responsible ? (trim($responsible->name.' '.$responsible->surname) ?: (string) $responsible->email) : null,
            'can_assign'     => self::canAssignResponsible(),
            'has_sales_team' => (bool) $pipeline->crm_sales_team_id,
        ];
    }

    /**
     * Makes the pipeline's responsible person the owner of its open deals (leo4#1534): the card
     * (flow_items.iam_user_id) and the opportunity behind it, through ItemAssignmentService::assignObject()
     * like a new card. Deals whose owner was changed by hand, and won/lost deals, keep their owner.
     *
     * @return int number of deals reassigned
     *
     * @throws NotAllowedException when the caller may not reassign deals or the pipeline uses a sales team.
     */
    public static function assignResponsibleToItems(Pipelines $pipeline): int
    {
        self::assertCanAssignResponsible();

        $responsibleId = $pipeline->responsible_iam_user_id ? (int) $pipeline->responsible_iam_user_id : null;

        if (!$responsibleId) {
            return 0;
        }

        // A sales team hands new deals out round-robin: one person taking all of them would undo that.
        if ($pipeline->crm_sales_team_id) {
            throw new NotAllowedException('This pipeline hands its deals out across a sales team, so they are not assigned to the responsible person.');
        }

        if (!ItemsService::hasOwnerManualColumn()) {
            // Without the marker, deals assigned by hand could not be told apart and would be taken away.
            throw new NotAllowedException('Assigning existing deals is not available yet: the database update for it has not been applied.');
        }

        $accountId = (int) $pipeline->iam_account_id;
        $count     = 0;

        foreach (self::responsibleCandidates($pipeline) as $row) {
            if ($row->is_owner_manual || $row->is_closed || !self::rowFollows($row, $responsibleId)) {
                continue;
            }

            // Direct write: the observer-less update keeps is_owner_manual false (this is not a manual change).
            DB::table('flow_items')->where('id', $row->id)->update([
                'iam_user_id' => $responsibleId,
                'updated_at'  => now(),
            ]);

            CacheHelper::deleteKeys(\NextDeveloper\Flow\Database\Models\Items::class, $row->uuid);

            // Same rules as a new card: scoped visibility check, own account only, privileged write.
            ItemAssignmentService::assignObject($row->object_type, (int) $row->object_id, $responsibleId, $accountId);

            $count++;
        }

        Log::info('[PipelinesService::assignResponsibleToItems] Deals assigned to the responsible person', [
            'pipeline_id'    => $pipeline->uuid,
            'responsible_id' => $responsibleId,
            'assigned'       => $count,
            'by'             => UserHelper::me()?->id,
        ]);

        return $count;
    }

    /**
     * Opportunity cards of the pipeline with what the rule needs: manual marker, closed stage, card owner and
     * opportunity owner. Unscoped (the account check is the pipeline's): the caller already sees the pipeline.
     */
    private static function responsibleCandidates(Pipelines $pipeline): \Illuminate\Support\Collection
    {
        $hasManual = ItemsService::hasOwnerManualColumn();

        return DB::table('flow_items as fi')
            ->join('flow_stages as fs', 'fs.id', '=', 'fi.flow_stage_id')
            ->leftJoin('crm_opportunities as o', function ($join) {
                $join->on('o.id', '=', 'fi.object_id')->whereNull('o.deleted_at');
            })
            ->where('fi.flow_pipeline_id', $pipeline->id)
            ->where('fi.iam_account_id', $pipeline->iam_account_id)
            ->where('fi.object_type', self::BOARD_OPPORTUNITY_TYPE)
            ->whereNull('fi.deleted_at')
            ->orderBy('fi.id')
            ->get([
                'fi.id',
                'fi.uuid',
                'fi.object_type',
                'fi.object_id',
                'fi.iam_user_id',
                DB::raw($hasManual ? 'fi.is_owner_manual' : 'false AS is_owner_manual'),
                DB::raw('(COALESCE(fs.is_won, false) OR COALESCE(fs.is_lost, false)) AS is_closed'),
                DB::raw('o.id AS opportunity_id'),
                DB::raw('o.iam_user_id AS opportunity_owner_id'),
            ]);
    }

    private static function rowFollows(object $row, int $responsibleId): bool
    {
        return ResponsibleOwnerRule::shouldFollow(
            (bool) $row->is_owner_manual,
            (bool) $row->is_closed,
            $row->iam_user_id !== null ? (int) $row->iam_user_id : null,
            $row->opportunity_id !== null,
            $row->opportunity_owner_id !== null ? (int) $row->opportunity_owner_id : null,
            $responsibleId
        );
    }

    /**
     * Handing other people's deals to someone else is a sales manager's call, the same people the CRM
     * change-owner action allows (a team lead only moves deals inside its own team, so it is not enough here).
     */
    private static function canAssignResponsible(): bool
    {
        return UserHelper::hasRole('sales-manager') || UserHelper::hasRole('sales-admin');
    }

    /**
     * @throws NotAllowedException
     */
    private static function assertCanAssignResponsible(): void
    {
        if (!self::canAssignResponsible()) {
            throw new NotAllowedException('Only sales managers and sales admins can assign the existing deals to the responsible person.');
        }
    }

    /**
     * Deletes the pipeline and drops its board snapshots.
     */
    public static function delete($id)
    {
        $result = parent::delete($id);

        self::invalidateBoard($id);

        return $result;
    }

    /**
     * Throws unless the CRM sales team (uuid) is a live team of the given account.
     * Same message for an unknown team and one of another tenant, so it does not reveal which teams exist.
     *
     * @throws NotAllowedException
     */
    private static function assertTeamInAccount(string|int $team, ?int $accountId): void
    {
        $query = SalesTeams::withoutGlobalScopes()->whereNull('deleted_at')->where('iam_account_id', $accountId);
        $query = is_int($team) ? $query->where('id', $team) : $query->where('uuid', $team);

        if (!$accountId || !$query->exists()) {
            throw new NotAllowedException('The sales team must belong to this pipeline\'s account.');
        }
    }

    /**
     * The user id to store as a pipeline's responsible person (leo4#1399), or null to clear it.
     * The person must be a member of the pipeline's account (iam_account_user), so a pipeline is
     * never assigned to someone outside its tenant.
     *
     * @param string|int|null $user uuid of the user (an integer id is accepted for internal callers)
     * @param int|null        $accountId the pipeline's iam_account_id
     *
     * @throws NotAllowedException when the user does not exist or is not a member of the account.
     */
    public static function resolveResponsible(string|int|null $user, ?int $accountId): ?int
    {
        if ($user === null || $user === '') {
            return null;
        }

        $userId = is_int($user)
            ? $user
            : Users::withoutGlobalScopes()->where('uuid', $user)->whereNull('deleted_at')->value('id');

        $isMember = $userId && $accountId && AccountUsers::withoutGlobalScopes()
            ->where('iam_account_id', $accountId)
            ->where('iam_user_id', $userId)
            ->exists();

        if (!$isMember) {
            // Same message for an unknown user and an outsider, so it does not reveal who exists.
            throw new NotAllowedException('The responsible person must be a member of this pipeline\'s account.');
        }

        return (int) $userId;
    }

    /**
     * The responsible person of a pipeline for the board header (leo4#1399).
     *
     * @return array{id: string, fullname: string, email: string|null}|null
     */
    private static function boardResponsible(Pipelines $pipeline): ?array
    {
        if (!$pipeline->responsible_iam_user_id) {
            return null;
        }

        $user = Users::withoutGlobalScopes()
            ->where('id', $pipeline->responsible_iam_user_id)
            ->first(['id', 'uuid', 'name', 'surname', 'email']);

        return $user ? [
            'id'       => $user->uuid,
            'fullname' => trim($user->name.' '.$user->surname) ?: (string) $user->email,
            'email'    => $user->email,
        ] : null;
    }

    /**
     * Task fields for the board, keyed by crm_tasks.id. Tasks the user may not see stay out,
     * so their cards render without task data, as opportunity cards do.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function boardTasks($items): array
    {
        $taskIds = $items->where('object_type', self::BOARD_TASK_TYPE)->pluck('object_id')->unique()->values();

        if ($taskIds->isEmpty()) {
            return [];
        }

        $tasks = Tasks::withoutGlobalScope(LimitScope::class)
            ->whereIn('id', $taskIds)
            ->get(['id', 'uuid', 'name', 'description', 'due_date', 'priority', 'iam_user_id', 'is_finished', 'is_delayed',
                'start_date', 'progress', 'crm_task_id', 'is_milestone', 'estimated_hours']);

        $parentUuids = Tasks::withoutGlobalScopes()
            ->whereIn('id', $tasks->pluck('crm_task_id')->filter()->unique()->values())
            ->pluck('uuid', 'id');

        $assignees = Users::withoutGlobalScopes()
            ->whereIn('id', $tasks->pluck('iam_user_id')->filter()->unique()->values())
            ->get(['id', 'uuid', 'name', 'surname', 'email'])
            ->keyBy('id');

        $result = [];

        foreach ($tasks as $task) {
            $assignee = $assignees->get($task->iam_user_id);

            $result[$task->id] = [
                'id'          => $task->uuid,
                'name'        => $task->name,
                'description' => $task->description,
                'due_date'    => $task->due_date?->toIso8601String(),
                'priority'    => $task->priority,
                'is_finished' => (bool) $task->is_finished,
                'is_delayed'  => (bool) $task->is_delayed,
                'start_date'      => $task->start_date?->toIso8601String(),
                'progress'        => (int) $task->progress,
                'parent_id'       => $task->crm_task_id ? $parentUuids->get($task->crm_task_id) : null,
                'is_milestone'    => (bool) $task->is_milestone,
                'estimated_hours' => $task->estimated_hours,
                'assignee'    => $assignee ? [
                    'id'       => $assignee->uuid,
                    'fullname' => trim($assignee->name.' '.$assignee->surname) ?: $assignee->email,
                    'email'    => $assignee->email,
                ] : null,
            ];
        }

        return $result;
    }

    /**
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
     */
    private static function boardFields(Pipelines $pipeline, $items): array
    {
        $columns = Columns::withoutGlobalScopes()
            ->where('flow_pipeline_id', $pipeline->id)
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->orderBy('position')
            ->get(['id', 'uuid', 'name', 'label', 'field_type', 'options', 'is_required', 'position']);

        $columnUuids = $columns->pluck('uuid', 'id');

        $values = $items->isEmpty() || $columns->isEmpty()
            ? collect()
            : DB::table('flow_item_values')
                ->whereIn('flow_item_id', $items->pluck('id'))
                ->whereIn('flow_column_id', $columns->pluck('id'))
                ->get(['flow_item_id', 'flow_column_id', 'value']);

        $byItem = [];

        foreach ($values as $value) {
            $byItem[$value->flow_item_id][$columnUuids[$value->flow_column_id]] = $value->value;
        }

        $payload = $columns->map(fn ($c) => [
            'id'          => $c->uuid,
            'name'        => $c->name,
            'label'       => $c->label,
            'field_type'  => $c->field_type,
            'options'     => $c->options,
            'is_required' => (bool) $c->is_required,
            'position'    => $c->position,
        ])->values()->all();

        return [$payload, $byItem];
    }

    /**
     * Cache key of a board snapshot: pipeline uuid + invalidation version + account.
     */
    private static function boardCacheKey(string $pipelineUuid, int $accountId): string
    {
        $version = (int) Cache::get(CacheHelper::getKey('FlowBoard', $pipelineUuid, 'version'), 1);

        return CacheHelper::getKey('FlowBoard', $pipelineUuid, 'v' . $version . ':acc:' . $accountId);
    }

    /**
     * Builds the board payload with a fixed number of queries, regardless of item count:
     * stages, items, opportunities, accounts and campaign. Every query runs through the
     * models' AuthorizationScope; only LimitScope (row cap of 20) is removed.
     */
    private static function buildBoard(Pipelines $pipeline): array
    {
        // 1. Stages, in board order.
        $stages = StagesPerspective::withoutGlobalScope(LimitScope::class)
            ->where('flow_pipeline_id', $pipeline->id)
            ->orderBy('position')
            ->get();

        $stageUuids = $stages->pluck('uuid', 'id');

        // WIP limits come straight from flow_stages (the perspective view gets the columns when its SQL is re-run).
        $wipLimits = WipLimitService::limitsForPipeline($pipeline->id);
        $requiresOwner = ItemOwnerService::requiresOwnerForPipeline($pipeline->id);
        $pausesWhenBlocked = ItemBlockService::pausesForPipeline($pipeline->id);
        $workStart = FlowMetricsService::workStartForPipeline($pipeline->id);
        $ageThresholds = FlowMetricsService::thresholdsForPipeline($pipeline);

        // 2. ALL items of the pipeline in one query; grouped by stage below.
        $items = ItemsPerspective::withoutGlobalScope(LimitScope::class)
            ->where('flow_pipeline_id', $pipeline->id)
            ->orderBy('position')
            ->orderByDesc('created_at')
            ->get();

        // 3. Opportunities for every opportunity item in one query (gives uuid + account id).
        $opportunityIds = $items
            ->where('object_type', self::BOARD_OPPORTUNITY_TYPE)
            ->pluck('object_id')
            ->unique()
            ->values();

        $opportunities = $opportunityIds->isEmpty()
            ? collect()
            : OpportunitiesPerspective::withoutGlobalScope(LimitScope::class)
                ->whereIn('id', $opportunityIds)
                ->get(['id', 'uuid', 'crm_account_id'])
                ->keyBy('id');

        // 4. Account owner data for those opportunities in one query.
        $accountIds = $opportunities->pluck('crm_account_id')->filter()->unique()->values();

        $accounts = $accountIds->isEmpty()
            ? collect()
            : AccountsPerspective::withoutGlobalScope(LimitScope::class)
                ->whereIn('id', $accountIds)
                ->get(['id', 'account_owners_fullname', 'account_owners_email', 'domain_name'])
                ->keyBy('id');

        // 4b. Tasks for every task item in one query, through AuthorizationScope like the
        //     opportunities, plus their assignees (crm_tasks.iam_user_id) in one more.
        $tasks = self::boardTasks($items);

        // 4c. Custom pipelines (leo4#1243): field definitions and every card's field values,
        //     one query each. Other kinds skip this, so large sales boards stay as fast as before.
        [$columns, $valuesByItem] = $pipeline->kind === 'custom' ? self::boardFields($pipeline, $items) : [[], []];

        // 5. Object uuids the scoped lookup could not see (and non-opportunity items), resolved
        //    like ItemsPerspectiveTransformer does, but batched: one query per object type.
        $objectUuids = self::resolveObjectUuids($items, $opportunities);

        // 5b. Owners of the cards (flow_items.iam_user_id) in one query.
        $ownerUsers = Users::withoutGlobalScopes()
            ->whereIn('id', $items->pluck('iam_user_id')->filter()->unique()->values())
            ->get(['id', 'uuid', 'name', 'surname', 'email'])
            ->keyBy('id');

        // 5c. Blocked cards in one query.
        $blockState = ItemBlockService::boardState($items->pluck('id')->all());

        // 6. Shape the items per stage and compute the stage stats from them, so the stats
        //    always match the items shown (the view-based stats come from a cached transformer).
        $now      = now();
        $byStage  = [];

        foreach ($items as $item) {
            if (!isset($stageUuids[$item->flow_stage_id])) {
                continue;
            }

            $opportunity = $item->object_type === self::BOARD_OPPORTUNITY_TYPE
                ? $opportunities->get($item->object_id)
                : null;
            $account = $opportunity ? $accounts->get($opportunity->crm_account_id) : null;
            $task = $item->object_type === self::BOARD_TASK_TYPE ? ($tasks[$item->object_id] ?? null) : null;

            $byStage[$item->flow_stage_id][] = [
                'id'                    => $item->uuid,
                'flow_pipeline_id'      => $pipeline->uuid,
                'flow_stage_id'         => $stageUuids[$item->flow_stage_id],
                'object_type'           => $item->object_type,
                'object_id'             => $item->object_type ? ($objectUuids[$item->object_type][$item->object_id] ?? null) : null,
                'title'                 => $item->title,
                // The items view only names opportunities, accounts, tickets and VMs.
                'object_name'           => $task['name'] ?? $item->object_name,
                'object_subtitle'       => $task ? ($task['assignee']['fullname'] ?? null) : $item->object_subtitle,
                'object_value'          => $item->object_value,
                'position'              => $item->position,
                // The card's single owner (flow_items.iam_user_id), null = "No owner".
                'owner_id'              => $item->iam_user_id ? ($ownerUsers->get($item->iam_user_id)?->uuid) : null,
                'owner_user'            => ($u = $item->iam_user_id ? $ownerUsers->get($item->iam_user_id) : null) ? [
                    'id'       => $u->uuid,
                    'fullname' => trim($u->name.' '.$u->surname) ?: $u->email,
                    'email'    => $u->email,
                ] : null,
                // Blocked flag (reason, note, since when, by whom); null fields when the card is not blocked.
                'is_blocked'            => (bool) ($blockState[$item->id]['is_blocked'] ?? false),
                'blocked_reason_type'   => $blockState[$item->id]['blocked_reason_type'] ?? null,
                'blocked_note'          => $blockState[$item->id]['blocked_note'] ?? null,
                'blocked_at'            => $blockState[$item->id]['blocked_at'] ?? null,
                'blocked_by'            => $blockState[$item->id]['blocked_by'] ?? null,
                'checklist_state'       => $item->checklist_state,
                'last_stage_changed_at' => $item->last_stage_changed_at?->toIso8601String(),
                'sla_breached'          => (bool) $item->sla_breached,
                'sla_breached_at'       => $item->sla_breached_at?->toIso8601String(),
                'sla_actioned_at'       => $item->sla_actioned_at?->toIso8601String(),
                'created_at'            => $item->created_at?->toIso8601String(),
                'updated_at'            => $item->updated_at?->toIso8601String(),
                'task'                  => $task,
                'values'                => $valuesByItem[$item->id] ?? ($pipeline->kind === 'custom' ? [] : null),
                'owner'                 => $account ? [
                    'fullname'    => $account->account_owners_fullname,
                    'email'       => $account->account_owners_email,
                    'domain_name' => $account->domain_name,
                ] : null,
            ];
        }

        $stagePayload = [];

        foreach ($stages as $stage) {
            $stageItems = $byStage[$stage->id] ?? [];
            $daysInStage = array_filter(array_map(
                fn ($i) => $i['last_stage_changed_at']
                    ? Carbon::parse($i['last_stage_changed_at'])->diffInSeconds($now) / 86400
                    : null,
                $stageItems
            ), fn ($d) => $d !== null);

            $stagePayload[] = [
                'id'                 => $stage->uuid,
                'flow_pipeline_id'   => $pipeline->uuid,
                'name'               => $stage->name,
                'color'              => $stage->color,
                'position'           => $stage->position,
                'probability'        => $stage->probability,
                'sla_days'           => $stage->sla_days,
                'is_won'             => (bool) $stage->is_won,
                'is_lost'            => (bool) $stage->is_lost,
                'is_active'          => (bool) $stage->is_active,
                'checklist'          => $stage->checklist,
                // WIP limit (max cards at once, null = none) and its mode; count vs limit drives the column header.
                'wip_limit'          => $wipLimits[$stage->id]['wip_limit'] ?? null,
                'wip_mode'           => $wipLimits[$stage->id]['wip_mode'] ?? 'soft',
                'requires_owner'     => $requiresOwner[$stage->id] ?? false,
                'sla_pauses_when_blocked' => $pausesWhenBlocked[$stage->id] ?? false,
                // Metrics: raw work-start flag, and the hours after which a card in this stage turns attention / danger
                // (>50% / >100% of the SLA, else the pipeline defaults; null for won / lost stages).
                'is_work_start'      => $workStart[$stage->id] ?? false,
                'age_attention_hours' => $ageThresholds[$stage->id]['attention_hours'] ?? null,
                'age_danger_hours'   => $ageThresholds[$stage->id]['danger_hours'] ?? null,
                'item_count'         => count($stageItems),
                'sla_breached_count' => count(array_filter($stageItems, fn ($i) => $i['sla_breached'])),
                'avg_days_in_stage'  => $daysInStage ? round(array_sum($daysInStage) / count($daysInStage), 1) : null,
                'items'              => $stageItems,
            ];
        }

        // 7. Linked CRM campaign (one query); skipped when the CRM package is not installed.
        $campaign = null;
        $campaignModel = '\NextDeveloper\CRM\Database\Models\Campaigns';

        if (class_exists($campaignModel)) {
            $found = $campaignModel::withoutGlobalScope(LimitScope::class)
                ->where('flow_pipeline_id', $pipeline->id)
                ->first();

            $campaign = $found
                ? app('\NextDeveloper\CRM\Http\Transformers\CampaignsTransformer')->transform($found)
                : null;
        }

        return [
            'pipeline' => app(PipelinesTransformer::class)->transform($pipeline),
            'responsible' => self::boardResponsible($pipeline),
            'stages'   => $stagePayload,
            'campaign' => $campaign,
            'columns'  => $columns,
            'built_at' => $now->toIso8601String(),
        ];
    }

    /**
     * Maps [object_type][integer object_id] => uuid for every item. Opportunities already loaded
     * through the scoped query reuse that result; the rest are looked up unscoped, one query per
     * object type (the same unscoped uuid lookup ItemsPerspectiveTransformer does per item).
     */
    private static function resolveObjectUuids($items, $opportunities): array
    {
        $uuids = [];

        foreach ($opportunities as $id => $opportunity) {
            $uuids[self::BOARD_OPPORTUNITY_TYPE][$id] = $opportunity->uuid;
        }

        foreach ($items->whereNotNull('object_type')->groupBy('object_type') as $objectType => $typeItems) {
            $missing = $typeItems->pluck('object_id')->unique()
                ->reject(fn ($id) => isset($uuids[$objectType][$id]))
                ->values();

            if ($missing->isEmpty()) {
                continue;
            }

            $parts      = array_values(array_filter(explode('\\', $objectType)));
            $className  = array_pop($parts);
            $modelClass = '\\' . implode('\\', $parts) . '\\Database\\Models\\' . $className;

            if (!class_exists($modelClass)) {
                continue;
            }

            foreach ($modelClass::withoutGlobalScopes()->whereIn('id', $missing)->pluck('uuid', 'id') as $id => $uuid) {
                $uuids[$objectType][$id] = $uuid;
            }
        }

        return $uuids;
    }

    /**
     * Clones a pipeline of the current account into a new pipeline (panel-v6.2#364), in one transaction.
     *
     * Copies the pipeline settings, stages, columns and stage required columns, and optionally the
     * automations and the campaigns, remapping every stage and column id to the copy. Items, values,
     * history and watchers are not copied. Cloned automations are inactive and cloned campaigns are
     * drafts without dates, so nothing runs or sends until the user enables it.
     *
     * Pushers are shared, except a pusher whose settings name a stage of the source pipeline: that one
     * is copied with the stage uuids remapped, so the clone never moves items into the source pipeline.
     *
     * @param  array{name: string, include_automations?: bool, include_campaigns?: bool}  $options
     *
     * @throws NotFoundHttpException when the pipeline does not exist or belongs to another account.
     * @throws NotAllowedException when the user may not create one of the copied rows.
     */
    public static function clonePipeline(string $pipelineUuid, array $options): Pipelines
    {
        $accountId = UserHelper::currentAccount()->id;
        $userId = UserHelper::me()->id;

        // Scoped fetch: the user must be able to read the source. A pipeline of another account is refused,
        // a template or system pipeline without an account may be cloned into the current one.
        $source = Pipelines::where('uuid', $pipelineUuid)->first();

        $isOwnAccount = $source && (int) $source->iam_account_id === (int) $accountId;
        $isSharedTemplate = $source && $source->iam_account_id === null && ($source->is_template || $source->is_system);

        if (! $isOwnAccount && ! $isSharedTemplate) {
            throw new NotFoundHttpException('Pipeline not found.');
        }

        $includeAutomations = (bool) ($options['include_automations'] ?? true);
        $includeCampaigns = (bool) ($options['include_campaigns'] ?? true);

        return DB::transaction(function () use ($source, $options, $accountId, $userId, $isOwnAccount, $includeAutomations, $includeCampaigns) {
            // A pipeline owned by a campaign or a project clones into a plain pipeline of the same kind.
            $isCampaignPipeline = in_array($source->object_type, ['NextDeveloper\CRM\Campaigns', 'NextDeveloper\CRM\Projects'], true);

            $attributes = [
                'name' => $options['name'],
                'description' => $source->description,
                'kind' => $source->kind ?? self::KIND_CUSTOM,
                // A campaign pipeline is re-pointed at the cloned campaign below; without one it holds its items' type.
                'object_type' => $isCampaignPipeline ? self::itemObjectTypeForKind($source->kind ?? self::KIND_CUSTOM) : $source->object_type,
                'object_id' => $isCampaignPipeline ? null : $source->object_id,
                'is_template' => false,
                'is_system' => false,
                'is_active' => $source->is_active,
                'iam_account_id' => $accountId,
                'iam_user_id' => $userId,
                'responsible_iam_user_id' => $isOwnAccount ? $source->responsible_iam_user_id : null,
            ];

            // Not every database has the sales team columns yet; copy the team only where it exists.
            if ($isOwnAccount && array_key_exists('crm_sales_team_id', $source->getAttributes())) {
                $attributes['crm_sales_team_id'] = $source->crm_sales_team_id;
            }

            $pipeline = Pipelines::create($attributes);

            $stageIdMap = [];

            $stages = Stages::withoutGlobalScopes()
                ->where('flow_pipeline_id', $source->id)
                ->whereNull('deleted_at')
                ->orderBy('position')
                ->orderBy('id')
                ->get();

            foreach ($stages as $stage) {
                $copy = Stages::create([
                    'flow_pipeline_id' => $pipeline->id,
                    'name' => $stage->name,
                    'color' => $stage->color,
                    'position' => $stage->position,
                    'probability' => $stage->probability,
                    'sla_days' => $stage->sla_days,
                    'is_won' => $stage->is_won,
                    'is_lost' => $stage->is_lost,
                    'checklist' => $stage->checklist,
                    'is_active' => $stage->is_active,
                ] + WipLimitService::cloneAttributes($stage) + ItemOwnerService::cloneAttributes($stage) + ItemBlockService::cloneAttributes($stage) + FlowMetricsService::cloneAttributes($stage));

                $stageIdMap[$stage->id] = $copy->id;
            }

            $columnIdMap = [];

            $columns = Columns::withoutGlobalScopes()
                ->where('flow_pipeline_id', $source->id)
                ->whereNull('deleted_at')
                ->orderBy('position')
                ->orderBy('id')
                ->get();

            foreach ($columns as $column) {
                $copy = Columns::create([
                    'flow_pipeline_id' => $pipeline->id,
                    'name' => $column->name,
                    'label' => $column->label,
                    'field_type' => $column->field_type,
                    'options' => $column->options,
                    'default_value' => $column->default_value,
                    'is_required' => $column->is_required,
                    'position' => $column->position,
                    'is_active' => $column->is_active,
                ]);

                $columnIdMap[$column->id] = $copy->id;
            }

            $links = StageRequiredColumns::withoutGlobalScopes()
                ->whereIn('flow_stage_id', array_keys($stageIdMap))
                ->get();

            foreach (PipelineCloneMap::requiredColumns($links, $stageIdMap, $columnIdMap) as $pair) {
                StageRequiredColumns::create($pair);
            }

            $stageUuidMap = self::uuidMap(Stages::class, $stageIdMap);
            $campaignUuidMap = [];

            if ($includeCampaigns) {
                $campaignUuidMap = self::cloneCampaigns($source, $pipeline, $options['name'], $stageIdMap, $accountId, $userId);
            }

            if ($includeAutomations) {
                self::cloneAutomations($source, $pipeline, $stageIdMap, $stageUuidMap, $campaignUuidMap, $accountId, $userId);
            }

            return $pipeline->fresh();
        });
    }

    /**
     * Copies the live campaigns of the source pipeline onto the clone, as drafts without dates.
     * The rows are saved quietly: the campaign service would provision another pipeline, and the
     * "campaign created" handler would provision SLA automations that the automation copy already brings.
     * Targets and email templates are not copied.
     *
     * @param  array<int, int>  $stageIdMap
     * @return array<string, string> old campaign uuid => new campaign uuid
     *
     * @throws NotAllowedException when the user may not create campaigns.
     */
    private static function cloneCampaigns(Pipelines $source, Pipelines $pipeline, string $name, array $stageIdMap, int $accountId, int $userId): array
    {
        $campaigns = Campaigns::withoutGlobalScopes()
            ->where('flow_pipeline_id', $source->id)
            ->where('iam_account_id', $source->iam_account_id)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get();

        $uuidMap = [];

        foreach ($campaigns as $campaign) {
            $stageId = PipelineCloneMap::stageId($campaign->flow_stage_id === null ? null : (int) $campaign->flow_stage_id, $stageIdMap);
            $isOwnCampaign = $source->object_type === 'NextDeveloper\CRM\Campaigns' && (int) $source->object_id === (int) $campaign->id;

            $copy = new Campaigns([
                // The campaign a pipeline was made for carries the pipeline's name.
                'name' => $isOwnCampaign ? $name : $campaign->name,
                'description' => $campaign->description,
                'campaign_type' => $campaign->campaign_type,
                'status' => 'draft',
                'start_date' => null,
                'end_date' => null,
                'flow_pipeline_id' => $pipeline->id,
                'flow_stage_id' => $stageId === false ? null : $stageId,
                'iam_account_id' => $accountId,
                'iam_user_id' => $userId,
            ]);

            throw_if(
                ! UserHelper::can('create', $copy),
                new NotAllowedException('You are not allowed to create this record')
            );

            $copy->saveQuietly();

            $uuidMap[$campaign->uuid] = Campaigns::withoutGlobalScopes()->where('id', $copy->id)->value('uuid');

            if ($isOwnCampaign) {
                $pipeline->update([
                    'object_type' => 'NextDeveloper\CRM\Campaigns',
                    'object_id' => $copy->id,
                ]);
            }
        }

        return $uuidMap;
    }

    /**
     * Copies the automations of the source pipeline onto the clone, inactive, with their stage remapped.
     * An automation of a stage that was not copied is skipped. Pushers are shared unless their settings
     * name a source stage; those are copied into the current account with the uuids remapped.
     *
     * @param  array<int, int>  $stageIdMap
     * @param  array<string, string>  $stageUuidMap
     * @param  array<string, string>  $campaignUuidMap
     */
    private static function cloneAutomations(Pipelines $source, Pipelines $pipeline, array $stageIdMap, array $stageUuidMap, array $campaignUuidMap, int $accountId, int $userId): void
    {
        $automations = Automations::withoutGlobalScopes()
            ->where('flow_pipeline_id', $source->id)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get();

        $pusherIdMap = [];

        foreach ($automations as $automation) {
            $stageId = PipelineCloneMap::stageId($automation->flow_stage_id, $stageIdMap);

            if ($stageId === false) {
                continue;
            }

            $pusherId = $automation->common_pusher_id;

            if ($pusherId) {
                $pusherIdMap[$pusherId] ??= self::clonePusherIfBound($pusherId, $stageUuidMap, $campaignUuidMap, $accountId, $userId);
                $pusherId = $pusherIdMap[$pusherId];
            }

            Automations::create([
                'flow_pipeline_id' => $pipeline->id,
                'flow_stage_id' => $stageId,
                'trigger' => $automation->trigger,
                'event_name' => $automation->event_name,
                'payload_template' => $automation->payload_template,
                'common_pusher_id' => $pusherId,
                // Shared pushers would fire the same destinations: the user turns the copies on.
                'is_active' => false,
                'iam_account_id' => $accountId,
            ]);
        }
    }

    /**
     * The pusher id a cloned automation uses: the same pusher, or a copy when its settings name a source stage.
     * Null when the pusher is deleted or belongs to another account, so its secrets are never copied across
     * accounts. A copy keeps the disabled state of the original.
     */
    private static function clonePusherIfBound(int $pusherId, array $stageUuidMap, array $campaignUuidMap, int $accountId, int $userId): ?int
    {
        $pusher = Pushers::withoutGlobalScopes()
            ->where('id', $pusherId)
            ->where('iam_account_id', $accountId)
            ->whereNull('deleted_at')
            ->first();

        if (! $pusher) {
            return null;
        }

        $metadata = PipelineCloneMap::pusherMetadata($pusher->provider_metadata, $stageUuidMap, $campaignUuidMap);

        if (! $metadata) {
            return $pusherId;
        }

        $copy = Pushers::create(array_merge(
            Arr::only($pusher->getAttributes(), ['name', 'description', 'require_auth', 'token', 'url', 'method', 'provider', 'auth_header', 'is_retryable', 'status', 'disabled_at', 'disabled_reason']),
            [
                'provider_metadata' => $metadata,
                'iam_account_id' => $accountId,
                'iam_user_id' => $userId,
            ]
        ));

        return $copy->id;
    }

    /**
     * Old uuid => new uuid of copied rows, from their old id => new id map.
     *
     * @param  class-string  $model
     * @param  array<int, int>  $idMap
     * @return array<string, string>
     */
    private static function uuidMap(string $model, array $idMap): array
    {
        if (! $idMap) {
            return [];
        }

        $uuids = $model::withoutGlobalScopes()
            ->whereIn('id', array_merge(array_keys($idMap), array_values($idMap)))
            ->pluck('uuid', 'id');

        $map = [];

        foreach ($idMap as $oldId => $newId) {
            $map[(string) $uuids[$oldId]] = (string) $uuids[$newId];
        }

        return $map;
    }

    /**
     * Restores a soft-deleted pipeline.
     *
     * @throws NotAllowedException if the pipeline cannot be found.
     */
    public static function restore($id): Pipelines
    {
        $model = Pipelines::withTrashed()->where('uuid', $id)->first();

        if (!$model) {
            throw new NotAllowedException(
                'We cannot find the related object to restore. ' .
                'Maybe you dont have the permission to update this object?'
            );
        }

        $model->restore();

        return $model->fresh();
    }

    /**
     * The Gantt view of a project pipeline (leo4#1245): every task card with its schedule, stage
     * and assignee, in tree order (a parent, then its subtasks), plus the links between them.
     * A parent's dates and progress are the stored roll-up of its subtasks (see TaskScheduleService).
     * Tasks without both dates come back with is_scheduled = false so the panel can list them.
     *
     * @return array{pipeline: array<string, mixed>, stages: array<int, array<string, mixed>>,
     *               tasks: array<int, array<string, mixed>>, dependencies: array<int, array<string, mixed>>}
     */
    public static function gantt(string $pipelineUuid): array
    {
        // Scoped fetch: a pipeline the user can not see is never returned.
        $pipeline = Pipelines::where('uuid', $pipelineUuid)->first();

        if (!$pipeline) {
            throw new NotAllowedException('We cannot find this pipeline.');
        }

        if ($pipeline->kind !== 'project') {
            throw new NotAllowedException('The Gantt view is only for project pipelines.');
        }

        $stages = Stages::withoutGlobalScopes()
            ->where('flow_pipeline_id', $pipeline->id)
            ->whereNull('deleted_at')
            ->orderBy('position')
            ->get(['id', 'uuid', 'name', 'color', 'is_won', 'is_lost', 'position']);

        $items = \NextDeveloper\Flow\Database\Models\Items::withoutGlobalScopes()
            ->where('flow_pipeline_id', $pipeline->id)
            ->where('object_type', self::BOARD_TASK_TYPE)
            ->whereNull('deleted_at')
            ->get(['id', 'uuid', 'flow_stage_id', 'object_id'])
            ->keyBy('object_id');

        // Tasks the user may not see stay out (AuthorizationScope); the page size limit does not apply.
        $tasks = Tasks::withoutGlobalScope(LimitScope::class)
            ->whereIn('id', $items->keys())
            ->get(['id', 'uuid', 'name', 'start_date', 'due_date', 'progress', 'crm_task_id', 'is_milestone',
                'sort_order', 'estimated_hours', 'priority', 'is_finished', 'is_delayed', 'iam_user_id'])
            ->keyBy('id');

        $assignees = Users::withoutGlobalScopes()
            ->whereIn('id', $tasks->pluck('iam_user_id')->filter()->unique()->values())
            ->get(['id', 'uuid', 'name', 'surname', 'email'])
            ->keyBy('id');

        $stageUuids = $stages->pluck('uuid', 'id');
        $childrenOf = [];

        foreach ($tasks as $task) {
            // A parent outside this pipeline (or hidden) makes the task top level here.
            $parentKey = $task->crm_task_id && $tasks->has($task->crm_task_id) ? $task->crm_task_id : 0;
            $childrenOf[$parentKey][] = $task;
        }

        foreach ($childrenOf as &$siblings) {
            usort($siblings, fn ($a, $b) => [$a->sort_order, $a->start_date?->getTimestamp() ?? PHP_INT_MAX, $a->name]
                <=> [$b->sort_order, $b->start_date?->getTimestamp() ?? PHP_INT_MAX, $b->name]);
        }
        unset($siblings);

        $rows = [];
        $walk = function (int $parentKey, int $depth) use (&$walk, &$rows, $childrenOf, $tasks, $items, $assignees, $stageUuids) {
            foreach ($childrenOf[$parentKey] ?? [] as $task) {
                $item = $items->get($task->id);
                $assignee = $assignees->get($task->iam_user_id);

                $rows[] = [
                    'id'              => $task->uuid,
                    'item_id'         => $item?->uuid,
                    'name'            => $task->name,
                    'start_date'      => $task->start_date?->toIso8601String(),
                    'due_date'        => $task->due_date?->toIso8601String(),
                    'is_scheduled'    => $task->start_date !== null && $task->due_date !== null,
                    'progress'        => (int) $task->progress,
                    'is_milestone'    => (bool) $task->is_milestone,
                    'sort_order'      => (int) $task->sort_order,
                    'estimated_hours' => $task->estimated_hours,
                    'priority'        => $task->priority,
                    'is_finished'     => (bool) $task->is_finished,
                    'is_delayed'      => (bool) $task->is_delayed,
                    'parent_id'       => $parentKey ? $tasks->get($parentKey)?->uuid : null,
                    'depth'           => $depth,
                    'has_subtasks'    => !empty($childrenOf[$task->id]),
                    'stage_id'        => $item ? $stageUuids->get($item->flow_stage_id) : null,
                    'assignee'        => $assignee ? [
                        'id'       => $assignee->uuid,
                        'fullname' => trim($assignee->name.' '.$assignee->surname) ?: $assignee->email,
                    ] : null,
                ];

                if ($depth < 20) {
                    $walk($task->id, $depth + 1);
                }
            }
        };
        $walk(0, 0);

        $uuidById = $tasks->pluck('uuid', 'id');

        $dependencies = \NextDeveloper\CRM\Services\TaskScheduleService::dependenciesAmong($tasks->keys()->all())
            ->map(fn ($link) => [
                'id'             => $link->uuid,
                'predecessor_id' => $uuidById->get($link->predecessor_task_id),
                'successor_id'   => $uuidById->get($link->successor_task_id),
                'type'           => $link->type,
                'lag_days'       => $link->lag_days,
            ])->values()->all();

        return [
            'pipeline'     => ['id' => $pipeline->uuid, 'name' => $pipeline->name, 'kind' => $pipeline->kind],
            'stages'       => $stages->map(fn ($stage) => [
                'id'      => $stage->uuid,
                'name'    => $stage->name,
                'color'   => $stage->color,
                'is_won'  => (bool) $stage->is_won,
                'is_lost' => (bool) $stage->is_lost,
            ])->values()->all(),
            'tasks'        => $rows,
            'dependencies' => $dependencies,
        ];
    }
}
