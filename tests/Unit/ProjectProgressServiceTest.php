<?php

namespace NextDeveloper\Flow\Tests\Unit;

use Carbon\Carbon;
use NextDeveloper\Flow\Services\ProjectProgressService;
use PHPUnit\Framework\TestCase;

/**
 * The burndown / velocity arithmetic on fixture rows. Reading the cards, the CRM tasks and the stage history
 * is SQL in ProjectProgressService::loadTasks and needs a database, so it is not covered here.
 */
class ProjectProgressServiceTest extends TestCase
{
    private function now(): Carbon
    {
        return Carbon::parse('2026-12-23 12:00:00', 'UTC'); // a Wednesday
    }

    private function task(string $added, ?string $finished, ?bool $done = null, ?float $hours = 4.0, ?string $deleted = null): array
    {
        return ['added_at' => $added, 'deleted_at' => $deleted, 'done' => $done ?? $finished !== null, 'finished_at' => $finished, 'hours' => $hours];
    }

    public function test_daily_scope_done_and_remaining(): void
    {
        $r = ProjectProgressService::calculate([
            $this->task('2026-12-10 09:00:00', '2026-12-20 10:00:00', true, 4.0),
            $this->task('2026-12-15 09:00:00', null, false, 6.0),
        ], $this->now(), 14);

        $this->assertCount(15, $r['daily']); // days + 1 points, ending today

        $byDay = array_column($r['daily'], null, 'day');

        $this->assertSame(['scope' => 1, 'done' => 0, 'remaining' => 1], array_intersect_key($byDay['2026-12-12'], array_flip(['scope', 'done', 'remaining'])));
        $this->assertSame(2, $byDay['2026-12-16']['scope']);
        $this->assertSame(0, $byDay['2026-12-19']['done']);
        $this->assertSame(1, $byDay['2026-12-20']['done']);   // finished that day counts
        $this->assertSame(1, $byDay['2026-12-23']['remaining']);
        $this->assertSame(10.0, $byDay['2026-12-23']['scope_hours']);
        $this->assertSame(4.0, $byDay['2026-12-23']['done_hours']);
        $this->assertSame(6.0, $byDay['2026-12-23']['remaining_hours']);
    }

    public function test_a_task_not_done_now_is_not_done_in_the_past_either(): void
    {
        // Finished once, moved back to review: no finished_at / not done now.
        $r = ProjectProgressService::calculate([$this->task('2026-12-10 09:00:00', null, false)], $this->now(), 7);

        $this->assertSame(0, end($r['daily'])['done']);
        $this->assertSame(1, end($r['daily'])['remaining']);
    }

    public function test_deleted_tasks_stay_in_the_past_scope_until_deleted(): void
    {
        $r = ProjectProgressService::calculate([
            $this->task('2026-12-10 09:00:00', null, false, 2.0, '2026-12-21 08:00:00'),
        ], $this->now(), 14);

        $byDay = array_column($r['daily'], null, 'day');

        $this->assertSame(1, $byDay['2026-12-20']['scope']);  // still counted the day before
        $this->assertSame(0, $byDay['2026-12-21']['scope']);  // gone on the day it was deleted
        $this->assertSame(0, $byDay['2026-12-23']['scope']);
    }

    public function test_done_without_a_known_finish_day_is_counted_not_guessed(): void
    {
        $r = ProjectProgressService::calculate([
            $this->task('2026-12-01 09:00:00', null, true),          // done now, no real move on record
            $this->task('2026-12-05 09:00:00', '2026-12-18 09:00:00'),
        ], $this->now(), 7);

        $this->assertSame(1, $r['unknown_finish_count']);
        $this->assertSame(1, end($r['daily'])['scope']); // the unknown one is left out of the series
    }

    public function test_tasks_without_hours_are_counted_and_add_zero_hours(): void
    {
        $r = ProjectProgressService::calculate([$this->task('2026-12-10 09:00:00', null, false, null)], $this->now(), 3);

        $this->assertSame(1, $r['unestimated_count']);
        $this->assertSame(0.0, end($r['daily'])['scope_hours']);
        $this->assertSame(1, end($r['daily'])['scope']);
    }

    public function test_velocity_weeks_start_on_monday_and_current_week_is_partial(): void
    {
        $r = ProjectProgressService::calculate([
            $this->task('2026-11-01 09:00:00', '2026-12-14 10:00:00', true, 3.0), // Mon 14 Dec: week of 14 Dec
            $this->task('2026-11-01 09:00:00', '2026-12-20 23:59:00', true, 5.0), // Sun 20 Dec: still the week of 14 Dec
            $this->task('2026-11-01 09:00:00', '2026-12-21 00:00:00', true, 2.0), // Mon 21 Dec: next week
            $this->task('2026-11-01 09:00:00', '2026-12-22 09:00:00', true, 1.0), // Tue 22 Dec: current week
        ], $this->now(), 30);

        $weeks = array_column($r['velocity']['weeks'], null, 'week_start');

        $this->assertCount(8, $r['velocity']['weeks']);
        $this->assertSame('2026-12-21', end($r['velocity']['weeks'])['week_start']);
        $this->assertTrue($weeks['2026-12-21']['is_partial']);
        $this->assertFalse($weeks['2026-12-14']['is_partial']);

        $this->assertSame(2, $weeks['2026-12-14']['done']);
        $this->assertSame(8.0, $weeks['2026-12-14']['done_hours']);
        $this->assertSame(2, $weeks['2026-12-21']['done']);
    }

    public function test_average_uses_the_last_four_full_weeks_only(): void
    {
        $tasks = [];

        foreach (['2026-11-30', '2026-12-07', '2026-12-14'] as $monday) { // 1 task in each of three full weeks
            $tasks[] = $this->task('2026-10-01 09:00:00', $monday . ' 10:00:00', true, 2.0);
        }

        $tasks[] = $this->task('2026-10-01 09:00:00', '2026-12-22 10:00:00', true, 2.0); // current partial week: not averaged

        $r = ProjectProgressService::calculate($tasks, $this->now(), 30);

        $this->assertSame(4, $r['velocity']['average_weeks']);
        $this->assertSame(0.75, $r['velocity']['average_done']);       // 3 tasks over 4 full weeks
        $this->assertSame(1.5, $r['velocity']['average_done_hours']);  // 6 hours over 4 full weeks
    }

    public function test_empty_project(): void
    {
        $r = ProjectProgressService::calculate([], $this->now(), 5);

        $this->assertCount(6, $r['daily']);
        $this->assertSame(0, end($r['daily'])['scope']);
        $this->assertSame(0.0, $r['velocity']['average_done']);
        $this->assertSame(0, $r['unknown_finish_count']);
    }
}
