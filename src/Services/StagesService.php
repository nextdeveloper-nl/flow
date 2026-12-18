<?php

namespace NextDeveloper\Flow\Services;

use Illuminate\Support\Facades\DB;
use NextDeveloper\Commons\Exceptions\NotAllowedException;
use NextDeveloper\Flow\Database\Models\Columns;
use NextDeveloper\Flow\Database\Models\StageRequiredColumns;
use NextDeveloper\Flow\Database\Models\Stages;
use NextDeveloper\IAM\Helpers\UserHelper;
use NextDeveloper\Flow\Services\AbstractServices\AbstractStagesService;

/**
 * This class is responsible from managing the data for Stages
 *
 * Class StagesService.
 *
 * @package NextDeveloper\Flow\Database\Models
 */
class StagesService extends AbstractStagesService
{

    // EDIT AFTER HERE - WARNING: ABOVE THIS LINE MAY BE REGENERATED AND YOU MAY LOSE CODE

    /**
     * The fields a card must have filled before it can enter this stage (leo4#1243).
     *
     * @return array<int, string> Column uuids.
     */
    public static function requiredColumnUuids(string $stageUuid): array
    {
        $stage = self::findStageOrFail($stageUuid);

        return Columns::withoutGlobalScopes()
            ->whereIn('id', StageRequiredColumns::withoutGlobalScopes()->where('flow_stage_id', $stage->id)->select('flow_column_id'))
            ->orderBy('position')
            ->pluck('uuid')
            ->all();
    }

    /**
     * Replaces the stage's required fields with the given columns of the same pipeline (leo4#1243).
     *
     * @param  array<int, string>  $columnUuids
     * @return array<int, string> Column uuids now required.
     */
    public static function syncRequiredColumns(string $stageUuid, array $columnUuids): array
    {
        $stage = self::findStageOrFail($stageUuid);

        throw_if(
            !UserHelper::can('update', $stage),
            new NotAllowedException('You are not allowed to change this stage.')
        );

        $columnIds = Columns::withoutGlobalScopes()
            ->where('flow_pipeline_id', $stage->flow_pipeline_id)
            ->whereIn('uuid', array_values(array_unique($columnUuids)))
            ->pluck('id');

        if ($columnIds->count() !== count(array_unique($columnUuids))) {
            throw new NotAllowedException('Some of these fields do not belong to this pipeline.');
        }

        DB::transaction(function () use ($stage, $columnIds) {
            StageRequiredColumns::withoutGlobalScopes()
                ->where('flow_stage_id', $stage->id)
                ->whereNotIn('flow_column_id', $columnIds)
                ->delete();

            $existing = StageRequiredColumns::withoutGlobalScopes()
                ->where('flow_stage_id', $stage->id)
                ->pluck('flow_column_id');

            foreach ($columnIds->diff($existing) as $columnId) {
                StageRequiredColumns::create(['flow_stage_id' => $stage->id, 'flow_column_id' => $columnId]);
            }
        });

        PipelinesService::invalidateBoardByPipelineId($stage->flow_pipeline_id);

        return self::requiredColumnUuids($stageUuid);
    }

    /**
     * Cleans the WIP fields of a stage write (leo4 WIP limits; independent of the SLA fields):
     * an empty limit means "no limit" (null), the mode is soft unless set to hard, and before the DDL
     * (schemas/changes/2026_12_18_flow_stages_wip_limit.sql) has run the fields are dropped instead of failing.
     * Lowering a limit below the current count is allowed; cards are never moved automatically.
     */
    private static function normalizeWipFields(array $data): array
    {
        if (!FlowMetricsService::columnsExist()) {
            unset($data['is_work_start']);
        }

        if (!ItemBlockService::columnsExist()) {
            unset($data['sla_pauses_when_blocked']);
        }

        // requires_owner has its own DDL (ownership); drop it too until that has run.
        if (!ItemOwnerService::stageColumnExists()) {
            unset($data['requires_owner']);
        }

        if (!WipLimitService::columnsExist()) {
            unset($data['wip_limit'], $data['wip_mode']);

            return $data;
        }

        if (array_key_exists('wip_limit', $data) && ($data['wip_limit'] === '' || $data['wip_limit'] === null)) {
            $data['wip_limit'] = null;
        }

        if (array_key_exists('wip_mode', $data) && $data['wip_mode'] === null) {
            $data['wip_mode'] = WipLimitService::MODE_SOFT;
        }

        return $data;
    }

    /**
     * Suggested WIP limit of a stage from its last 30 days (see WipLimitService::suggest), or null when the
     * stage has no SLA or no history to base it on. Only a suggestion: nothing is saved.
     */
    public static function wipSuggestion(string $stageUuid): ?array
    {
        return WipLimitService::suggest(self::findStageOrFail($stageUuid));
    }

    private static function findStageOrFail(string $stageUuid): Stages
    {
        $stage = Stages::where('uuid', $stageUuid)->first();

        if (!$stage) {
            throw new NotAllowedException('We cannot find this stage.');
        }

        return $stage;
    }

    /**
     * Updates the stage. flow_items.sla_breached_at is stored per item at stage
     * entry (entered + sla_days), so when the stage's SLA rules change — sla_days,
     * or it becomes a won/lost stage — every item currently in it gets its deadline
     * recalculated.
     */
    public static function update($id, array $data)
    {
        $data = self::normalizeWipFields($data);

        $slaFields = ['sla_days', 'is_won', 'is_lost', 'sla_pauses_when_blocked'];
        $affectsSla = (bool) array_intersect($slaFields, array_keys($data));

        $previousProbability = array_key_exists('probability', $data)
            ? Stages::withoutGlobalScopes()->where('uuid', $id)->value('probability')
            : null;
        $previousProbability = $previousProbability === null ? null : (int) $previousProbability;

        $model = parent::update($id, $data);

        if ($affectsSla) {
            ItemsService::recalculateSlaBreachedAtForStage($model);
        }

        if (array_key_exists('probability', $data) && $previousProbability !== $model->probability) {
            ItemsService::syncObjectProbabilityForStage($model, $previousProbability);
        }

        // Stage name/color/position/SLA changes alter the board: drop the cached board snapshots.
        PipelinesService::invalidateBoardByPipelineId($model->flow_pipeline_id);

        return $model;
    }

    /**
     * Creates the stage and drops the cached board snapshots of its pipeline.
     */
    public static function create(array $data)
    {
        $data = self::normalizeWipFields($data);

        $model = parent::create($data);

        PipelinesService::invalidateBoardByPipelineId($model->flow_pipeline_id);

        return $model;
    }

    /**
     * Deletes the stage and drops the cached board snapshots of its pipeline.
     */
    public static function delete($id)
    {
        $stage = Stages::withoutGlobalScopes()->where('uuid', $id)->first();

        $result = parent::delete($id);

        if ($stage) {
            PipelinesService::invalidateBoardByPipelineId($stage->flow_pipeline_id);
        }

        return $result;
    }
}
