<?php

namespace NextDeveloper\Flow\Tests\Unit;

use NextDeveloper\Flow\Services\FlowMetricsService;
use PHPUnit\Framework\TestCase;

/**
 * Pure metric rules on fixture numbers. Reading the event log (and leaving backfilled rows out)
 * is done in SQL by FlowMetricsService::forPipeline and needs a database, so it is not covered here.
 */
class FlowMetricsServiceTest extends TestCase
{
    public function test_percentiles_not_averages(): void
    {
        $values = [1, 2, 3, 4, 100]; // the outlier moves an average, not the median

        $this->assertSame(3.0, FlowMetricsService::percentile($values, 50));
        $this->assertSame(42.4, round(FlowMetricsService::percentile($values, 85), 1));
        $this->assertSame(100.0, (float) FlowMetricsService::percentile($values, 100));
    }

    public function test_percentile_interpolates_and_handles_edges(): void
    {
        $this->assertSame(2.5, FlowMetricsService::percentile([1, 2, 3, 4], 50));
        $this->assertSame(7.0, (float) FlowMetricsService::percentile([7], 85));
        $this->assertNull(FlowMetricsService::percentile([], 50));
    }

    public function test_age_thresholds_follow_the_sla(): void
    {
        $t = FlowMetricsService::ageThresholds(4, false, null, null);

        $this->assertSame(48.0, $t['attention_hours']); // 50% of 4 days
        $this->assertSame(96.0, $t['danger_hours']);    // 100%
    }

    public function test_age_thresholds_without_sla_use_pipeline_then_default(): void
    {
        $this->assertSame(['attention_hours' => 48.0, 'danger_hours' => 120.0], FlowMetricsService::ageThresholds(null, false, 2, 5));
        $this->assertSame(['attention_hours' => 72.0, 'danger_hours' => 168.0], FlowMetricsService::ageThresholds(null, false, null, null));
    }

    public function test_final_stages_have_no_age_warning(): void
    {
        $this->assertNull(FlowMetricsService::ageThresholds(4, true, null, null));
        $this->assertSame('normal', FlowMetricsService::ageState(9999, null));
    }

    public function test_age_state_escalates(): void
    {
        $t = FlowMetricsService::ageThresholds(4, false, null, null); // 48h / 96h

        $this->assertSame('normal', FlowMetricsService::ageState(10, $t));
        $this->assertSame('attention', FlowMetricsService::ageState(60, $t));
        $this->assertSame('danger', FlowMetricsService::ageState(100, $t));
    }

    public function test_work_start_defaults_to_the_second_stage(): void
    {
        $stages = [['id' => 1, 'is_work_start' => false], ['id' => 2, 'is_work_start' => false], ['id' => 3, 'is_work_start' => false]];

        $this->assertSame(2, FlowMetricsService::workStartStageId($stages));

        $stages[2]['is_work_start'] = true;
        $this->assertSame(3, FlowMetricsService::workStartStageId($stages));
        $this->assertNull(FlowMetricsService::workStartStageId([['id' => 1, 'is_work_start' => false]]));
    }

    public function test_weekly_throughput_buckets(): void
    {
        $now  = '2026-12-22 12:00:00';
        $done = ['2026-12-21 10:00:00', '2026-12-20 10:00:00', '2026-12-10 10:00:00', '2026-11-01 10:00:00'];

        $weeks = FlowMetricsService::weeklyThroughput($done, $now, 4);

        $this->assertCount(4, $weeks);
        $this->assertSame([0, 0, 1, 2], array_column($weeks, 'done')); // Nov 1 is older than 4 weeks
    }

    public function test_flow_efficiency(): void
    {
        $this->assertSame(0.75, FlowMetricsService::flowEfficiency(100, 25));
        $this->assertSame(1.0, FlowMetricsService::flowEfficiency(100, 0));
        $this->assertNull(FlowMetricsService::flowEfficiency(0, 0));
    }
}
