<?php

namespace NextDeveloper\Flow\Helpers;

/**
 * Pure id-remapping rules used when a pipeline is cloned (panel-v6.2#364).
 *
 * The clone copies stages and columns first and keeps old → new maps of their ids. Everything that
 * points at a stage or a column (stage required columns, automations, pusher settings, campaigns)
 * is then rewritten through these maps, so no copied row points back at the source pipeline.
 */
class PipelineCloneMap
{
    /**
     * Pairs of new stage id and new column id for the copied stage required columns.
     * A link whose stage or column was not copied (deleted in the source) is dropped.
     *
     * @param  iterable<array{flow_stage_id: int, flow_column_id: int}|object>  $links
     * @param  array<int, int>  $stageIdMap  old stage id => new stage id
     * @param  array<int, int>  $columnIdMap  old column id => new column id
     * @return array<int, array{flow_stage_id: int, flow_column_id: int}>
     */
    public static function requiredColumns(iterable $links, array $stageIdMap, array $columnIdMap): array
    {
        $pairs = [];

        foreach ($links as $link) {
            $stageId = is_array($link) ? $link['flow_stage_id'] : $link->flow_stage_id;
            $columnId = is_array($link) ? $link['flow_column_id'] : $link->flow_column_id;

            if (! isset($stageIdMap[$stageId], $columnIdMap[$columnId])) {
                continue;
            }

            $pairs[] = [
                'flow_stage_id' => $stageIdMap[$stageId],
                'flow_column_id' => $columnIdMap[$columnId],
            ];
        }

        return $pairs;
    }

    /**
     * The stage id of a copied automation or campaign.
     * Null stays null (pipeline-wide); a stage that was not copied gives false, so the caller skips
     * the row instead of silently turning a stage automation into a pipeline-wide one.
     *
     * @param  array<int, int>  $stageIdMap  old stage id => new stage id
     */
    public static function stageId(?int $stageId, array $stageIdMap): int|null|false
    {
        if ($stageId === null) {
            return null;
        }

        return $stageIdMap[$stageId] ?? false;
    }

    /**
     * Pusher settings rewritten for the clone, or null when they do not refer to the source pipeline.
     *
     * Pushers store stage uuids in their settings (destination_flow_stage_id, flow_stage_id,
     * source_stage_id, ...). A pusher that names a source stage would move the clone's items into
     * the source pipeline, so it must be copied with the uuids remapped; any other pusher is shared.
     * The campaign marker of a generated SLA pusher (generated_for_campaign) follows the cloned
     * campaign, or is dropped when the campaign was not cloned.
     *
     * @param  array<string, mixed>|null  $metadata
     * @param  array<string, string>  $stageUuidMap  old stage uuid => new stage uuid
     * @param  array<string, string>  $campaignUuidMap  old campaign uuid => new campaign uuid
     * @return array<string, mixed>|null
     */
    public static function pusherMetadata(?array $metadata, array $stageUuidMap, array $campaignUuidMap): ?array
    {
        if (! $metadata) {
            return null;
        }

        $refersToSource = false;

        foreach ($metadata as $key => $value) {
            if (is_string($value) && isset($stageUuidMap[$value])) {
                $metadata[$key] = $stageUuidMap[$value];
                $refersToSource = true;
            }
        }

        if (! $refersToSource) {
            return null;
        }

        if (array_key_exists('generated_for_campaign', $metadata)) {
            $campaign = $metadata['generated_for_campaign'];

            if (is_string($campaign) && isset($campaignUuidMap[$campaign])) {
                $metadata['generated_for_campaign'] = $campaignUuidMap[$campaign];
            } else {
                unset($metadata['generated_for_campaign']);
            }
        }

        return $metadata;
    }
}
