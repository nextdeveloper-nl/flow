<?php

namespace NextDeveloper\Flow\Tests\Unit;

use NextDeveloper\Flow\Services\PipelinesService;
use PHPUnit\Framework\TestCase;

/**
 * The project templates in config/flow.php and the optional stage flags they carry. Creating the pipeline
 * itself needs a database and is not covered here.
 */
class PipelineTemplatesTest extends TestCase
{
    private function templates(): array
    {
        return (require __DIR__ . '/../../config/flow.php')['pipeline_templates'];
    }

    public function test_requested_project_templates_exist_with_the_agreed_stages(): void
    {
        $expected = [
            'customer-onboarding'     => ['Handoff', 'Kickoff', 'Setup', 'Training', 'Go-live', 'Success', 'Fail'],
            'software-implementation' => ['Discovery', 'Design', 'Build', 'Test', 'Launch', 'Success', 'Fail'],
            'consulting-engagement'   => ['Discovery', 'Planning', 'Delivery', 'Review', 'Close', 'Success', 'Fail'],
            'simple-board'            => ['To do', 'Doing', 'Success', 'Fail'],
        ];

        foreach ($expected as $id => $names) {
            $t = $this->templates()[$id] ?? null;

            $this->assertNotNull($t, $id);
            $this->assertSame('project', $t['kind'], $id);
            $this->assertNull($t['campaign_type'], $id);
            $this->assertSame($names, array_column($t['stages'], 'name'), $id);
        }

        $this->assertArrayHasKey('blank-project', $this->templates()); // kept
    }

    public function test_every_project_template_has_one_won_and_one_lost_stage_last_and_zero_probability(): void
    {
        foreach ($this->templates() as $id => $t) {
            if (($t['kind'] ?? '') !== 'project' || !in_array($id, ['customer-onboarding', 'software-implementation', 'consulting-engagement', 'simple-board'], true)) {
                continue;
            }

            $stages = $t['stages'];
            $last   = array_slice($stages, -2);

            $this->assertTrue($last[0]['is_won'] && !$last[0]['is_lost'], "$id: second to last is the won stage");
            $this->assertTrue($last[1]['is_lost'] && !$last[1]['is_won'], "$id: last is the lost stage");
            $this->assertCount(1, array_filter($stages, fn ($s) => $s['is_won']), $id);
            $this->assertCount(1, array_filter($stages, fn ($s) => $s['is_lost']), $id);
            $this->assertSame([0], array_values(array_unique(array_column($stages, 'probability'))), $id);
            $this->assertCount(1, array_filter($stages, fn ($s) => !empty($s['is_work_start'])), "$id: one work-start stage");
        }
    }

    public function test_work_start_is_never_the_first_stage_or_a_final_stage(): void
    {
        foreach (['customer-onboarding', 'software-implementation', 'consulting-engagement', 'simple-board'] as $id) {
            foreach ($this->templates()[$id]['stages'] as $i => $s) {
                if (!empty($s['is_work_start'])) {
                    $this->assertGreaterThan(0, $i, $id);
                    $this->assertFalse($s['is_won'] || $s['is_lost'], $id);
                }
            }
        }
    }

    public function test_template_stage_flags_are_copied_only_when_the_column_exists(): void
    {
        $stage = ['name' => 'Setup', 'is_work_start' => true, 'requires_owner' => true];

        $this->assertSame([], PipelinesService::templateStageFlags($stage, []));
        $this->assertSame(['is_work_start' => true], PipelinesService::templateStageFlags($stage, ['is_work_start' => true]));
        $this->assertSame(['is_work_start' => true, 'requires_owner' => true], PipelinesService::templateStageFlags($stage, ['is_work_start' => true, 'requires_owner' => true]));
        $this->assertSame([], PipelinesService::templateStageFlags(['name' => 'To do'], ['is_work_start' => true, 'requires_owner' => true]));
    }
}
