<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace local_ulms_dashboard;

defined('MOODLE_INTERNAL') || die();

use advanced_testcase;
use local_ulms_dashboard\local\service\task_diagnostics_service;

require_once(__DIR__ . '/../../../config.php');

/**
 * Tests the read-only task diagnostics collector (F-D5).
 *
 * @covers \local_ulms_dashboard\local\service\task_diagnostics_service
 * @package   local_ulms_dashboard
 * @copyright 2026 Bells University of Technology
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class task_diagnostics_service_test extends advanced_testcase {

    /**
     * Component used to isolate synthetic rows from the installed core task set
     * (the PHPUnit database already contains every core scheduled task).
     */
    private const TESTCOMP = 'ulms_diagnostics_test';

    /**
     * Creates a scheduled task row with all NOT NULL columns populated.
     *
     * @param array $overrides
     * @return int
     */
    private function add_scheduled(array $overrides = []): int {
        global $DB;
        $record = (object)array_merge([
            'component' => self::TESTCOMP,
            'classname' => '\\core\\task\\sched_' . uniqid('', true),
            'lastruntime' => 0,
            'nextruntime' => 0,
            'minute' => '*',
            'hour' => '*',
            'day' => '*',
            'month' => '*',
            'dayofweek' => '*',
            'faildelay' => 0,
            'customised' => 0,
            'disabled' => 0,
            'timestarted' => null,
            'hostname' => null,
            'pid' => null,
        ], $overrides);
        return $DB->insert_record('task_scheduled', $record);
    }

    /**
     * Creates an ad hoc task row with all NOT NULL columns populated.
     *
     * @param array $overrides
     * @return int
     */
    private function add_adhoc(array $overrides = []): int {
        global $DB;
        $record = (object)array_merge([
            'component' => self::TESTCOMP,
            'classname' => '\\core\\task\\adhoc_' . uniqid('', true),
            'nextruntime' => time(),
            'faildelay' => 0,
            'customdata' => null,
            'userid' => null,
            'timecreated' => time(),
            'timestarted' => null,
            'hostname' => null,
            'pid' => null,
            'attemptsavailable' => 1,
            'firststartingtime' => null,
        ], $overrides);
        return $DB->insert_record('task_adhoc', $record);
    }

    /**
     * Creates a task log row with all NOT NULL columns populated.
     *
     * @param array $overrides
     * @return int
     */
    private function add_log(array $overrides = []): int {
        global $DB;
        $record = (object)array_merge([
            'type' => 0,
            'component' => self::TESTCOMP,
            'classname' => '\\core\\task\\log_' . uniqid('', true),
            'userid' => 0,
            'timestart' => time(),
            'timeend' => time() + 1,
            'dbreads' => 0,
            'dbwrites' => 0,
            'result' => 0,
            'output' => '',
            'hostname' => 'testhost',
            'pid' => 4321,
        ], $overrides);
        return $DB->insert_record('task_log', $record);
    }

    /**
     * @return task_diagnostics_service
     */
    private function service(int $now, ?string $component = self::TESTCOMP): task_diagnostics_service {
        return new task_diagnostics_service(20, $component, 180, 5, $now);
    }

    public function test_collect_returns_expected_structure(): void {
        $this->resetAfterTest(true);
        $report = $this->service(time(), null)->collect();

        foreach (['generated_at', 'generated_at_iso', 'host', 'scheduled', 'adhoc', 'task_log',
            'running', 'cron', 'problems', 'status'] as $key) {
            $this->assertArrayHasKey($key, $report, "Missing report key: $key");
        }
        $this->assertContains($report['status'], ['ok', 'warn']);
    }

    public function test_latest_scheduled_execution_reported(): void {
        $this->resetAfterTest(true);
        $now = time();
        $id = $this->add_scheduled(['classname' => '\\core\\task\\latest_task', 'lastruntime' => $now - 100]);

        $report = $this->service($now)->collect();
        $latest = $report['scheduled']['latest_execution'];

        $this->assertNotNull($latest);
        $this->assertSame('\\core\\task\\latest_task', $latest['classname']);
        $this->assertSame($now - 100, $latest['lastruntime']);
        $this->assertSame(100, $latest['age_seconds']);
        $this->assertNotSame(0, $id);
    }

    public function test_failed_scheduled_task_is_detected(): void {
        $this->resetAfterTest(true);
        $now = time();
        $this->add_scheduled(['classname' => '\\core\\task\\failing_sched', 'faildelay' => 3600, 'lastruntime' => $now - 60]);

        $report = $this->service($now)->collect();
        $this->assertSame(1, $report['scheduled']['failed_count']);
        $this->assertSame('warn', $report['status']);
        $this->assertSame(3600, $report['scheduled']['failed'][0]['retry_delay_seconds']);
    }

    public function test_failed_adhoc_task_reports_retry_delay(): void {
        $this->resetAfterTest(true);
        $now = time();
        $this->add_adhoc([
            'classname' => '\\core\\task\\failing_adhoc',
            'faildelay' => 120,
            'attemptsavailable' => 2,
            'nextruntime' => $now + 120,
        ]);

        $report = $this->service($now)->collect();
        $adhoc = $report['adhoc'];

        $this->assertSame(1, $adhoc['failed_count']);
        $this->assertSame(120, $adhoc['failed'][0]['retry_delay_seconds']);
        $this->assertSame(2, $adhoc['failed'][0]['attemptsavailable']);
        $this->assertSame('warn', $report['status']);
    }

    public function test_pending_and_due_adhoc_counts(): void {
        $this->resetAfterTest(true);
        $now = time();
        $this->add_adhoc(['classname' => '\\core\\task\\pending_due', 'nextruntime' => $now - 10]);
        $this->add_adhoc(['classname' => '\\core\\task\\pending_future', 'nextruntime' => $now + 3600]);

        $report = $this->service($now)->collect();
        $adhoc = $report['adhoc'];

        $this->assertSame(2, $adhoc['total']);
        $this->assertSame(2, $adhoc['pending_count']);
        $this->assertSame(1, $adhoc['due_count']);
        $this->assertSame(0, $adhoc['failed_count']);
    }

    public function test_stopped_adhoc_task_is_detected(): void {
        $this->resetAfterTest(true);
        $now = time();
        $this->add_adhoc(['classname' => '\\core\\task\\stopped_task', 'attemptsavailable' => 0]);

        $report = $this->service($now)->collect();
        $this->assertSame(1, $report['adhoc']['stopped_count']);
        $this->assertSame('warn', $report['status']);
    }

    public function test_overdue_scheduled_task_is_detected(): void {
        $this->resetAfterTest(true);
        $now = time();
        $this->add_scheduled([
            'classname' => '\\core\\task\\overdue_task',
            'disabled' => 0,
            'nextruntime' => $now - 3600,
        ]);

        $report = $this->service($now)->collect();
        $this->assertSame(1, $report['scheduled']['overdue_count']);
        $this->assertSame(3600, $report['scheduled']['overdue'][0]['overdue_seconds']);
    }

    public function test_disabled_scheduled_task_is_not_overdue(): void {
        $this->resetAfterTest(true);
        $now = time();
        $this->add_scheduled([
            'classname' => '\\core\\task\\disabled_overdue',
            'disabled' => 1,
            'nextruntime' => $now - 3600,
        ]);

        $report = $this->service($now)->collect();
        $this->assertSame(0, $report['scheduled']['overdue_count']);
        $this->assertSame(1, $report['scheduled']['disabled']);
    }

    public function test_recent_failures_and_last_success_from_task_log(): void {
        $this->resetAfterTest(true);
        $now = time();
        $this->add_log(['classname' => '\\core\\task\\ok_task', 'result' => 0, 'timestart' => $now - 300]);
        $this->add_log(['classname' => '\\core\\task\\bad_task', 'result' => 1, 'timestart' => $now - 120, 'timeend' => $now - 118]);

        $report = $this->service($now)->collect();
        $log = $report['task_log'];

        $this->assertTrue($log['readable']);
        $this->assertSame(2, $log['row_count']);
        $this->assertSame(1, $log['recent_failure_count']);
        $this->assertSame('\\core\\task\\bad_task', $log['recent_failures'][0]['classname']);
        $this->assertSame(1, $log['recent_failures'][0]['result']);
        $this->assertSame(2, $log['recent_failures'][0]['duration_seconds']);
        $this->assertSame($now - 300, $log['last_success']);
        $this->assertSame('warn', $report['status']);
    }

    public function test_component_filter_scopes_results(): void {
        $this->resetAfterTest(true);
        $now = time();
        $this->add_scheduled(['component' => 'local_alpha', 'classname' => '\\core\\task\\alpha_task', 'faildelay' => 600]);
        $this->add_scheduled(['component' => 'local_beta', 'classname' => '\\core\\task\\beta_task', 'faildelay' => 600]);

        $alpha = $this->service($now, 'local_alpha')->collect();
        $this->assertSame(1, $alpha['scheduled']['total']);
        $this->assertSame(1, $alpha['scheduled']['failed_count']);
        $this->assertSame('local_alpha', $alpha['scheduled']['failed'][0]['component']);

        $all = $this->service($now, null)->collect();
        $this->assertSame(2, $all['scheduled']['failed_count']);
    }

    public function test_cron_fresh_when_recent_log_exists_despite_old_lastcron(): void {
        $this->resetAfterTest(true);
        $now = time();
        set_config('lastcron', $now - 100000);
        $this->add_log(['timestart' => $now - 60, 'result' => 0]);

        $report = $this->service($now)->collect();
        $this->assertFalse($report['cron']['stale']);
        $this->assertSame($now - 60, $report['cron']['most_recent_signal']);
    }

    public function test_cron_stale_when_all_signals_old(): void {
        $this->resetAfterTest(true);
        $now = time();
        set_config('lastcron', $now - 100000);

        $report = $this->service($now)->collect();
        $this->assertTrue($report['cron']['stale']);
        $this->assertSame('warn', $report['status']);
    }

    public function test_healthy_state_reports_ok(): void {
        $this->resetAfterTest(true);
        $now = time();
        set_config('lastcron', $now - 60);
        $this->add_scheduled([
            'classname' => '\\core\\task\\healthy_task',
            'lastruntime' => $now - 60,
            'nextruntime' => $now + 3600,
        ]);
        $this->add_log(['timestart' => $now - 60, 'result' => 0]);

        $report = $this->service($now)->collect();
        $this->assertSame('ok', $report['status']);
        $this->assertSame([], $report['problems']);
    }
}
