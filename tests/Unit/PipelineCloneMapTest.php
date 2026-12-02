<?php

namespace NextDeveloper\Flow\Tests\Unit;

use NextDeveloper\Flow\Helpers\PipelineCloneMap;
use PHPUnit\Framework\TestCase;

/**
 * Id remapping of a pipeline clone (panel-v6.2#364): nothing copied may point back at the source pipeline.
 */
class PipelineCloneMapTest extends TestCase
{
    public function test_required_columns_are_remapped_on_both_ids(): void
    {
        $links = [
            ['flow_stage_id' => 10, 'flow_column_id' => 100],
            (object) ['flow_stage_id' => 11, 'flow_column_id' => 101],
        ];

        $this->assertSame(
            [
                ['flow_stage_id' => 20, 'flow_column_id' => 200],
                ['flow_stage_id' => 21, 'flow_column_id' => 201],
            ],
            PipelineCloneMap::requiredColumns($links, [10 => 20, 11 => 21], [100 => 200, 101 => 201])
        );
    }

    public function test_required_columns_of_a_stage_or_column_that_was_not_copied_are_dropped(): void
    {
        $links = [
            ['flow_stage_id' => 10, 'flow_column_id' => 999],
            ['flow_stage_id' => 999, 'flow_column_id' => 100],
        ];

        $this->assertSame([], PipelineCloneMap::requiredColumns($links, [10 => 20], [100 => 200]));
    }

    public function test_stage_id_is_remapped_kept_null_or_refused(): void
    {
        $this->assertSame(20, PipelineCloneMap::stageId(10, [10 => 20]));
        $this->assertNull(PipelineCloneMap::stageId(null, [10 => 20]));
        $this->assertFalse(PipelineCloneMap::stageId(11, [10 => 20]));
    }

    public function test_pusher_naming_a_source_stage_gets_the_clone_stage_and_campaign(): void
    {
        $metadata = [
            'destination_flow_stage_id' => 'old-stage-2',
            'source_stage_id' => 'old-stage-1',
            'generated_for_campaign' => 'old-campaign',
            'hourly_limit' => 10,
            'use_ai' => true,
        ];

        $this->assertSame(
            [
                'destination_flow_stage_id' => 'new-stage-2',
                'source_stage_id' => 'new-stage-1',
                'generated_for_campaign' => 'new-campaign',
                'hourly_limit' => 10,
                'use_ai' => true,
            ],
            PipelineCloneMap::pusherMetadata(
                $metadata,
                ['old-stage-1' => 'new-stage-1', 'old-stage-2' => 'new-stage-2'],
                ['old-campaign' => 'new-campaign']
            )
        );
    }

    public function test_campaign_marker_is_dropped_when_the_campaign_was_not_cloned(): void
    {
        $result = PipelineCloneMap::pusherMetadata(
            ['flow_stage_id' => 'old-stage-1', 'generated_for_campaign' => 'old-campaign'],
            ['old-stage-1' => 'new-stage-1'],
            []
        );

        $this->assertSame(['flow_stage_id' => 'new-stage-1'], $result);
    }

    public function test_pusher_not_naming_a_source_stage_is_shared(): void
    {
        $this->assertNull(PipelineCloneMap::pusherMetadata(['url' => 'https://example.test', 'flow_stage_id' => 'other-pipeline-stage'], ['old-stage-1' => 'new-stage-1'], []));
        $this->assertNull(PipelineCloneMap::pusherMetadata(null, ['old-stage-1' => 'new-stage-1'], []));
        $this->assertNull(PipelineCloneMap::pusherMetadata([], ['old-stage-1' => 'new-stage-1'], []));
    }
}
