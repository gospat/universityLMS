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

namespace local_ulms_dashboard\local\service;

defined('MOODLE_INTERNAL') || die();

/**
 * Read-only scheduled and ad-hoc task diagnostics collector (F-D5).
 *
 * Every operation in this service is a SELECT. It never writes, locks, resets,
 * schedules or deletes anything, and it is intended to be safe to run against a
 * live system at any time.
 *
 * The column set used below is verified against Moodle 4.5 `lib/db/install.xml`:
 *   {task_scheduled}: id, component, classname, lastruntime, nextruntime,
 *                     faildelay, disabled, timestarted, hostname, pid
 *   {task_adhoc}:     id, component, classname, nextruntime, faildelay,
 *                     timestarted, attemptsavailable
 *   {task_log}:       id, type (0=scheduled, 1=adhoc), component, classname,
 *                     timestart, timeend, result (0=pass, 1=fail), hostname, pid
 *
 * Cron freshness is derived from the most recent task-execution signal across
 * {task_log}, {task_scheduled}.lastruntime and `lastcron`, so the report does
 * NOT depend on `lastcron` alone.
 *
 * @package   local_ulms_dashboard
 * @copyright 2026 Bells University of Technology
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class task_diagnostics_service {

    /**
     * A task-log failure is considered "recent" if it started within this many
     * seconds of the report generation time. Older failures are historical and
     * are not treated as an active problem signal.
     */
    private const RECENT_FAILURE_WINDOW = 86400;

    /** @var int Maximum number of rows returned per list. */
    private int $limit;

    /** @var string|null Optional component filter. */
    private ?string $component;

    /** @var int Cron is considered stale beyond this many minutes. */
    private int $maxcronageminutes;

    /** @var int Overdue grace period, in minutes. */
    private int $overduegraceminutes;

    /** @var int|null Fixed "now" timestamp for deterministic tests. */
    private ?int $now;

    /**
     * @param int $limit Maximum rows per list.
     * @param string|null $component Optional component filter.
     * @param int $maxcronageminutes Cron staleness threshold in minutes.
     * @param int $overduegraceminutes Overdue grace in minutes.
     * @param int|null $now Fixed timestamp for tests (null = time()).
     */
    public function __construct(
        int $limit = 20,
        ?string $component = null,
        int $maxcronageminutes = 180,
        int $overduegraceminutes = 5,
        ?int $now = null
    ) {
        $this->limit = max(1, $limit);
        $this->component = ($component === '' ? null : $component);
        $this->maxcronageminutes = max(1, $maxcronageminutes);
        $this->overduegraceminutes = max(0, $overduegraceminutes);
        $this->now = $now;
    }

    /**
     * Collects the full read-only diagnostics report.
     *
     * @return array
     */
    public function collect(): array {
        global $DB;

        $now = $this->now ?? time();

        $scheduled = $this->collect_scheduled($now);
        $adhoc = $this->collect_adhoc($now);
        $log = $this->collect_log($now);
        $running = $this->collect_running();
        $cron = $this->collect_cron($now, $scheduled, $log);
        $problems = $this->assess_problems($scheduled, $adhoc, $log, $cron);

        return [
            'generated_at' => $now,
            'generated_at_iso' => gmdate('c', $now),
            'host' => (string)(gethostname() ?: 'unknown'),
            'component_filter' => $this->component,
            'scheduled' => $scheduled,
            'adhoc' => $adhoc,
            'task_log' => $log,
            'running' => $running,
            'cron' => $cron,
            'problems' => $problems,
            'status' => empty($problems) ? 'ok' : 'warn',
            'version' => (string)get_config('local_ulms_dashboard', 'version'),
        ];
    }

    /**
     * Returns the component filter SQL fragment and registers its parameter.
     *
     * @param array $params Parameter array, modified by reference.
     * @return string
     */
    private function component_condition(array &$params): string {
        if ($this->component === null) {
            return '';
        }
        $params['component'] = $this->component;
        return ' AND component = :component';
    }

    /**
     * Scheduled task diagnostics.
     *
     * @param int $now
     * @return array
     */
    private function collect_scheduled(int $now): array {
        global $DB;

        $params = [];
        $cond = '1=1' . $this->component_condition($params);

        $total = $DB->count_records_select('task_scheduled', $cond, $params);
        $disabled = $DB->count_records_select('task_scheduled', $cond . ' AND disabled = 1', $params);

        $failedcount = $DB->count_records_select('task_scheduled', $cond . ' AND faildelay > 0', $params);

        $overdueparams = $params;
        $overdueparams['overduethreshold'] = $now - ($this->overduegraceminutes * 60);
        $overduecond = $cond . ' AND disabled = 0 AND nextruntime > 0 AND nextruntime < :overduethreshold';
        $overduecount = $DB->count_records_select('task_scheduled', $overduecond, $overdueparams);

        $latestparams = [];
        $latestcond = 'lastruntime > 0' . $this->component_condition($latestparams);
        $latestrows = $DB->get_records_sql(
            "SELECT id, classname, component, lastruntime, nextruntime, faildelay, disabled, hostname, pid
               FROM {task_scheduled}
              WHERE " . $latestcond . "
           ORDER BY lastruntime DESC",
            $latestparams,
            0,
            1
        );
        $latest = null;
        foreach ($latestrows as $row) {
            $latest = [
                'classname' => $row->classname,
                'component' => $row->component,
                'lastruntime' => (int)$row->lastruntime,
                'age_seconds' => $now - (int)$row->lastruntime,
                'nextruntime' => (int)$row->nextruntime,
                'faildelay' => (int)$row->faildelay,
                'disabled' => (int)$row->disabled,
                'hostname' => $row->hostname,
                'pid' => (int)$row->pid,
            ];
        }

        $failedparams = [];
        $failedcond = 'faildelay > 0' . $this->component_condition($failedparams);
        $failedrows = $DB->get_records_sql(
            "SELECT id, classname, component, faildelay, lastruntime, nextruntime, disabled, hostname, pid
               FROM {task_scheduled}
              WHERE " . $failedcond . "
           ORDER BY faildelay DESC, classname ASC",
            $failedparams,
            0,
            $this->limit
        );
        $failed = [];
        foreach ($failedrows as $row) {
            $failed[] = [
                'classname' => $row->classname,
                'component' => $row->component,
                'faildelay' => (int)$row->faildelay,
                'retry_delay_seconds' => (int)$row->faildelay,
                'lastruntime' => (int)$row->lastruntime,
                'nextruntime' => (int)$row->nextruntime,
                'disabled' => (int)$row->disabled,
                'hostname' => $row->hostname,
                'pid' => (int)$row->pid,
            ];
        }

        $overduerows = $DB->get_records_sql(
            "SELECT id, classname, component, nextruntime, faildelay, disabled
               FROM {task_scheduled}
              WHERE " . $overduecond . "
           ORDER BY nextruntime ASC, classname ASC",
            $overdueparams,
            0,
            $this->limit
        );
        $overdue = [];
        foreach ($overduerows as $row) {
            $overdue[] = [
                'classname' => $row->classname,
                'component' => $row->component,
                'nextruntime' => (int)$row->nextruntime,
                'overdue_seconds' => $now - (int)$row->nextruntime,
                'faildelay' => (int)$row->faildelay,
                'disabled' => (int)$row->disabled,
            ];
        }

        return [
            'total' => $total,
            'enabled' => $total - $disabled,
            'disabled' => $disabled,
            'failed_count' => $failedcount,
            'failed' => $failed,
            'overdue_count' => $overduecount,
            'overdue' => $overdue,
            'latest_execution' => $latest,
        ];
    }

    /**
     * Ad-hoc task diagnostics.
     *
     * @param int $now
     * @return array
     */
    private function collect_adhoc(int $now): array {
        global $DB;

        $params = [];
        $cond = '1=1' . $this->component_condition($params);

        $total = $DB->count_records_select('task_adhoc', $cond, $params);
        $running = $DB->count_records_select('task_adhoc', $cond . ' AND timestarted IS NOT NULL', $params);
        $pending = $DB->count_records_select('task_adhoc', $cond . ' AND timestarted IS NULL', $params);
        $failed = $DB->count_records_select('task_adhoc', $cond . ' AND faildelay > 0', $params);

        $dueparams = $params;
        $dueparams['duenow'] = $now;
        $due = $DB->count_records_select(
            'task_adhoc',
            $cond . ' AND timestarted IS NULL AND nextruntime <= :duenow',
            $dueparams
        );

        $stop = $DB->count_records_select('task_adhoc', $cond . ' AND attemptsavailable = 0', $params);

        $failedparams = [];
        $failedcond = 'faildelay > 0' . $this->component_condition($failedparams);
        $failedrows = $DB->get_records_sql(
            "SELECT id, classname, component, faildelay, nextruntime, timestarted, attemptsavailable, hostname, pid
               FROM {task_adhoc}
              WHERE " . $failedcond . "
           ORDER BY faildelay DESC, nextruntime ASC",
            $failedparams,
            0,
            $this->limit
        );
        $failedlist = [];
        foreach ($failedrows as $row) {
            $failedlist[] = [
                'classname' => $row->classname,
                'component' => $row->component,
                'faildelay' => (int)$row->faildelay,
                'retry_delay_seconds' => (int)$row->faildelay,
                'nextruntime' => (int)$row->nextruntime,
                'timestarted' => ((int)$row->timestarted > 0 ? (int)$row->timestarted : null),
                'attemptsavailable' => ($row->attemptsavailable === null ? null : (int)$row->attemptsavailable),
                'hostname' => $row->hostname,
                'pid' => (int)$row->pid,
            ];
        }

        // Supported read-only API: per component/classname summary.
        $byclass = [];
        try {
            $summary = \core\task\manager::get_adhoc_tasks_summary();
            foreach ($summary as $componentname => $classes) {
                if ($this->component !== null && $componentname !== $this->component) {
                    continue;
                }
                foreach ($classes as $classname => $info) {
                    $byclass[] = [
                        'component' => $componentname,
                        'classname' => $classname,
                        'count' => $info['count'] ?? 0,
                        'failed' => $info['failed'] ?? 0,
                        'running' => $info['running'] ?? 0,
                        'due' => $info['due'] ?? 0,
                        'stop' => !empty($info['stop']),
                        'nextruntime' => $info['nextruntime'] ?? null,
                    ];
                }
            }
            usort($byclass, static fn($a, $b) => [$b['failed'], $b['count']] <=> [$a['failed'], $a['count']]);
            $byclass = array_slice($byclass, 0, $this->limit);
        } catch (\Throwable $e) {
            $byclass = [];
        }

        return [
            'total' => $total,
            'pending_count' => $pending,
            'running_count' => $running,
            'failed_count' => $failed,
            'due_count' => $due,
            'stopped_count' => $stop,
            'failed' => $failedlist,
            'by_class' => $byclass,
        ];
    }

    /**
     * Task-log availability and recent failures.
     *
     * "Recent" failures are those that started within RECENT_FAILURE_WINDOW
     * seconds of $now. Bounding the window keeps the failure signal meaningful
     * on long-lived systems that retain historic task-log rows.
     *
     * @param int $now
     * @return array
     */
    private function collect_log(int $now): array {
        global $DB;

        $params = [];
        $cond = '1=1' . $this->component_condition($params);
        $recentfrom = $now - self::RECENT_FAILURE_WINDOW;

        $readable = true;
        $count = 0;
        $oldest = null;
        $newest = null;
        try {
            $count = $DB->count_records_select('task_log', $cond, $params);
            $bounds = $DB->get_record_sql(
                'SELECT MIN(timestart) AS oldest, MAX(timestart) AS newest FROM {task_log} WHERE ' . $cond,
                $params
            );
            if ($bounds) {
                $oldest = ((int)$bounds->oldest > 0 ? (int)$bounds->oldest : null);
                $newest = ((int)$bounds->newest > 0 ? (int)$bounds->newest : null);
            }
        } catch (\dml_exception $e) {
            $readable = false;
        }

        $recentcount = 0;
        $recent = [];
        $lastsuccess = null;
        if ($readable) {
            $recentcountparams = array_merge($params, ['recentfrom' => $recentfrom]);
            $recentcount = $DB->count_records_select(
                'task_log',
                $cond . ' AND result = 1 AND timestart >= :recentfrom',
                $recentcountparams
            );

            $recentparams = [];
            $recentcond = 'result = 1 AND timestart >= :recentfrom' . $this->component_condition($recentparams);
            $recentparams['recentfrom'] = $recentfrom;
            $rows = $DB->get_records_sql(
                "SELECT id, type, component, classname, timestart, timeend, result, hostname, pid
                   FROM {task_log}
                  WHERE " . $recentcond . "
               ORDER BY timestart DESC",
                $recentparams,
                0,
                $this->limit
            );
            foreach ($rows as $row) {
                $recent[] = [
                    'type' => ((int)$row->type === 1 ? 'adhoc' : 'scheduled'),
                    'type_code' => (int)$row->type,
                    'component' => $row->component,
                    'classname' => $row->classname,
                    'timestart' => (int)$row->timestart,
                    'timeend' => (int)$row->timeend,
                    'duration_seconds' => max(0, (int)$row->timeend - (int)$row->timestart),
                    'result' => (int)$row->result,
                    'hostname' => $row->hostname,
                    'pid' => (int)$row->pid,
                ];
            }

            $lastsuccparams = [];
            $lastsucccond = 'result = 0' . $this->component_condition($lastsuccparams);
            $succrow = $DB->get_record_sql(
                'SELECT MAX(timestart) AS lastsuccess FROM {task_log} WHERE ' . $lastsucccond,
                $lastsuccparams
            );
            if ($succrow && (int)$succrow->lastsuccess > 0) {
                $lastsuccess = (int)$succrow->lastsuccess;
            }
        }

        return [
            'readable' => $readable,
            'logging_enabled' => (bool)get_config('core', 'task_logging'),
            'row_count' => $count,
            'oldest_run' => $oldest,
            'newest_run' => $newest,
            'last_success' => $lastsuccess,
            'recent_failure_count' => $recentcount,
            'recent_failures' => $recent,
            'recent_failure_window_seconds' => self::RECENT_FAILURE_WINDOW,
            'retention_seconds' => (int)get_config('core', 'task_logretention'),
            'retention_runs' => (int)get_config('core', 'task_logretainruns'),
        ];
    }

    /**
     * Currently running tasks (supported read-only API).
     *
     * @return array
     */
    private function collect_running(): array {
        $running = [];
        try {
            $tasks = \core\task\manager::get_running_tasks();
            foreach ($tasks as $task) {
                $running[] = [
                    'type' => $task->type,
                    'classname' => $task->classname,
                    'timestarted' => (int)$task->timestarted,
                    'running_seconds' => (int)$task->time,
                    'hostname' => $task->hostname,
                    'pid' => (int)$task->pid,
                ];
            }
        } catch (\Throwable $e) {
            $running = [];
        }
        $count = count($running);
        return [
            'count' => $count,
            'tasks' => array_slice($running, 0, $this->limit),
        ];
    }

    /**
     * Cron freshness across multiple independent signals.
     *
     * @param int $now
     * @param array $scheduled
     * @param array $log
     * @return array
     */
    private function collect_cron(int $now, array $scheduled, array $log): array {
        $lastcron = (int)get_config('core', 'lastcron');
        $lastlog = (int)($log['newest_run'] ?? 0);
        $lastsched = (int)($scheduled['latest_execution']['lastruntime'] ?? 0);

        $signals = [
            'lastcron' => $lastcron,
            'task_log_newest' => $lastlog,
            'scheduled_latest' => $lastsched,
        ];
        $present = array_filter($signals, static fn($v) => $v > 0);
        $mostrecent = $present ? max($present) : 0;
        $age = ($mostrecent > 0 ? $now - $mostrecent : null);
        $maxage = $this->maxcronageminutes * 60;

        return [
            'lastcron' => ($lastcron > 0 ? $lastcron : null),
            'lastcron_age_seconds' => ($lastcron > 0 ? $now - $lastcron : null),
            'task_log_newest' => ($lastlog > 0 ? $lastlog : null),
            'scheduled_latest' => ($lastsched > 0 ? $lastsched : null),
            'most_recent_signal' => ($mostrecent > 0 ? $mostrecent : null),
            'most_recent_age_seconds' => $age,
            'max_age_minutes' => $this->maxcronageminutes,
            'stale' => ($age === null || $age > $maxage),
        ];
    }

    /**
     * Builds the list of detected problems (empty = healthy).
     *
     * @param array $scheduled
     * @param array $adhoc
     * @param array $log
     * @param array $cron
     * @return string[]
     */
    private function assess_problems(array $scheduled, array $adhoc, array $log, array $cron): array {
        $problems = [];
        if ($scheduled['failed_count'] > 0) {
            $problems[] = $scheduled['failed_count'] . ' scheduled task(s) in retry/back-off (faildelay > 0)';
        }
        if ($adhoc['failed_count'] > 0) {
            $problems[] = $adhoc['failed_count'] . ' ad hoc task(s) failing (faildelay > 0)';
        }
        if ($adhoc['stopped_count'] > 0) {
            $problems[] = $adhoc['stopped_count'] . ' ad hoc task(s) stopped (attemptsavailable = 0)';
        }
        if ($scheduled['overdue_count'] > 0) {
            $problems[] = $scheduled['overdue_count'] . ' scheduled task(s) overdue';
        }
        if ($log['recent_failure_count'] > 0) {
            $problems[] = $log['recent_failure_count']
                . ' task run(s) failed within the last '
                . round(self::RECENT_FAILURE_WINDOW / 3600) . ' hour(s) (task_log result = 1)';
        }
        if (!$log['readable']) {
            $problems[] = 'task log table is not readable';
        }
        if ($cron['stale']) {
            $problems[] = 'no recent task-execution signal within ' . $cron['max_age_minutes'] . ' minute(s) (cron may be stale)';
        }
        return $problems;
    }
}
