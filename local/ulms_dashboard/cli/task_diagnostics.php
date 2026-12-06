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

/**
 * Read-only scheduled and ad-hoc task diagnostics (F-D5).
 *
 * Prints the latest scheduled task execution, failed scheduled tasks, failed
 * ad hoc tasks, retry delays (faildelay), overdue tasks, pending ad hoc counts,
 * recent failures, task-log availability and the running-task set.
 *
 * This script is READ-ONLY: it performs only SELECT operations. It is safe to
 * run against a live system at any time. Cron freshness is derived from several
 * independent signals, so it does not depend on `lastcron` alone.
 *
 * Usage:
 *   php local/ulms_dashboard/cli/task_diagnostics.php [options]
 *
 * Options:
 *   --format=table|json          Output format (default: table)
 *   --component=<name>           Restrict to a single component
 *   --limit=<n>                  Max rows per list (default: 20)
 *   --max-cron-age-minutes=<n>   Cron staleness threshold (default: 180)
 *   --overdue-grace-minutes=<n>  Overdue grace period (default: 5)
 *   --problems-only              Print only detected problems
 *   --help                       Show this help
 *
 * Exit codes:
 *   0  healthy - no problems detected
 *   1  problems detected (see the `problems` list)
 *   2  usage or argument error
 *
 * @package   local_ulms_dashboard
 * @copyright 2026 Bells University of Technology
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require_once(__DIR__ . '/../../../config.php');

// OQ-4 Production Boot Guard. MUST execute as EARLY as possible after $CFG populated.
// Prevents ANY production boot that still uses MySQL root account (minimum-privilege violation).
global $CFG;
$dbuser = $CFG->dbuser ?? $_ENV['DB_USER'] ?? getenv('DB_USER') ?: '';
$appenv = $_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: 'local';
if ((defined('APP_ENV') ? APP_ENV === 'production' : (stripos((string)$appenv, 'prod') !== false))
    && (strcasecmp((string)$dbuser, 'root') === 0)) {
    http_response_code(500);
    if (PHP_SAPI !== 'cli') {
        header('Content-Type: text/plain; charset=utf-8');
    }
    $msg = "ULMS-SAFETY-P0: Production environment detected but DB_USER='root' in active configuration. "
         . "Create a dedicated minimum-privilege user (ulms_rw) per .env.example L64-68, update .env DB_USER/DB_PASS, "
         . "then retry. ULMS refuses to boot in production with root MySQL account. See: SECURITY.md / deployment checklist.";
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "ERROR [OQ-4]: " . $msg . PHP_EOL);
        exit(2);
    } else {
        die($msg);
    }
}

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    die('This script may only be run from the command line.');
}

require_once($CFG->libdir . '/clilib.php');

/**
 * Prints the human-readable report.
 *
 * @param array $report
 * @param bool $problemsonly
 * @return void
 */
function ulms_task_diagnostics_print(array $report, bool $problemsonly): void {
    cli_heading('ULMS task diagnostics');
    cli_writeln('Generated: ' . $report['generated_at_iso'] . '  Host: ' . $report['host']
        . '  Component filter: ' . ($report['component_filter'] ?? '(all)'));

    if ($problemsonly) {
        if (empty($report['problems'])) {
            cli_writeln('No problems detected.');
            return;
        }
        cli_writeln('Problems:');
        foreach ($report['problems'] as $problem) {
            cli_writeln('  - ' . $problem);
        }
        return;
    }

    $s = $report['scheduled'];
    cli_heading('Scheduled tasks');
    cli_writeln("total={$s['total']} enabled={$s['enabled']} disabled={$s['disabled']}"
        . " failed={$s['failed_count']} overdue={$s['overdue_count']}");
    if (!empty($s['latest_execution'])) {
        $l = $s['latest_execution'];
        cli_writeln("latest: {$l['classname']} ({$l['component']}) lastruntime="
            . ($l['lastruntime'] > 0 ? userdate($l['lastruntime'], '%Y-%m-%d %H:%M:%S') : 'never')
            . " age={$l['age_seconds']}s faildelay={$l['faildelay']}");
    } else {
        cli_writeln('latest: (no scheduled task has run yet)');
    }
    foreach ($s['failed'] as $row) {
        cli_writeln("  FAILED {$row['classname']} ({$row['component']}) faildelay={$row['faildelay']}s"
            . " lastruntime=" . ($row['lastruntime'] > 0 ? userdate($row['lastruntime']) : 'never'));
    }
    foreach ($s['overdue'] as $row) {
        cli_writeln("  OVERDUE {$row['classname']} ({$row['component']}) nextruntime="
            . userdate($row['nextruntime']) . " overdue={$row['overdue_seconds']}s");
    }

    $a = $report['adhoc'];
    cli_heading('Ad hoc tasks');
    cli_writeln("total={$a['total']} pending={$a['pending_count']} running={$a['running_count']}"
        . " failed={$a['failed_count']} due={$a['due_count']} stopped={$a['stopped_count']}");
    foreach ($a['failed'] as $row) {
        cli_writeln("  FAILED {$row['classname']} ({$row['component']}) faildelay={$row['faildelay']}s"
            . " attemptsavailable=" . ($row['attemptsavailable'] ?? 'n/a'));
    }
    foreach ($a['by_class'] as $row) {
        cli_writeln("  {$row['component']} :: {$row['classname']} count={$row['count']}"
            . " failed={$row['failed']} running={$row['running']} due={$row['due']}"
            . ($row['stop'] ? ' [STOPPED]' : ''));
    }

    $l = $report['task_log'];
    cli_heading('Task log');
    cli_writeln('readable=' . ($l['readable'] ? 'yes' : 'no')
        . ' logging_enabled=' . ($l['logging_enabled'] ? 'yes' : 'no')
        . " rows={$l['row_count']} recent_failures={$l['recent_failure_count']}");
    cli_writeln('oldest_run=' . ($l['oldest_run'] ? userdate($l['oldest_run']) : 'n/a')
        . ' newest_run=' . ($l['newest_run'] ? userdate($l['newest_run']) : 'n/a')
        . ' last_success=' . ($l['last_success'] ? userdate($l['last_success']) : 'n/a'));
    foreach ($l['recent_failures'] as $row) {
        cli_writeln("  FAILURE {$row['type']} {$row['classname']} ({$row['component']}) at "
            . userdate($row['timestart']) . " duration={$row['duration_seconds']}s");
    }

    $c = $report['cron'];
    cli_heading('Cron freshness');
    cli_writeln('lastcron=' . ($c['lastcron'] ? userdate($c['lastcron']) : 'never')
        . ' task_log_newest=' . ($c['task_log_newest'] ? userdate($c['task_log_newest']) : 'n/a')
        . ' scheduled_latest=' . ($c['scheduled_latest'] ? userdate($c['scheduled_latest']) : 'n/a'));
    cli_writeln('most_recent_signal_age=' . ($c['most_recent_age_seconds'] ?? 'n/a')
        . "s threshold={$c['max_age_minutes']}m stale=" . ($c['stale'] ? 'YES' : 'no'));

    $r = $report['running'];
    cli_heading('Running tasks');
    cli_writeln('count=' . $r['count']);
    foreach ($r['tasks'] as $row) {
        cli_writeln("  {$row['type']} {$row['classname']} running={$row['running_seconds']}s"
            . " host={$row['hostname']} pid={$row['pid']}");
    }

    cli_heading('Result');
    if (empty($report['problems'])) {
        cli_writeln('OK: no problems detected.');
    } else {
        cli_writeln('WARN: ' . count($report['problems']) . ' problem(s) detected:');
        foreach ($report['problems'] as $problem) {
            cli_writeln('  - ' . $problem);
        }
    }
}

$usage = <<<EOT
Read-only scheduled and ad-hoc task diagnostics.

Usage:
  php local/ulms_dashboard/cli/task_diagnostics.php [options]

Options:
  --format=table|json          Output format (default: table)
  --component=<name>           Restrict to a single component
  --limit=<n>                  Max rows per list (default: 20)
  --max-cron-age-minutes=<n>   Cron staleness threshold (default: 180)
  --overdue-grace-minutes=<n>  Overdue grace period (default: 5)
  --problems-only              Print only detected problems
  --help                       Show this help

Exit codes:
  0  healthy - no problems detected
  1  problems detected
  2  usage or argument error
EOT;

$rawopts = getopt('', [
    'help',
    'format:',
    'component::',
    'limit:',
    'max-cron-age-minutes:',
    'overdue-grace-minutes:',
    'problems-only',
]);

if (isset($rawopts['help'])) {
    cli_writeln($usage);
    exit(0);
}

$format = $rawopts['format'] ?? 'table';
if (!in_array($format, ['table', 'json'], true)) {
    fwrite(STDERR, "ERROR: --format must be 'table' or 'json'." . PHP_EOL . $usage . PHP_EOL);
    exit(2);
}

$limit = 20;
if (isset($rawopts['limit'])) {
    if (!ctype_digit((string)$rawopts['limit']) || (int)$rawopts['limit'] < 1) {
        fwrite(STDERR, "ERROR: --limit must be a positive integer." . PHP_EOL);
        exit(2);
    }
    $limit = (int)$rawopts['limit'];
}

$maxcron = 180;
if (isset($rawopts['max-cron-age-minutes'])) {
    if (!ctype_digit((string)$rawopts['max-cron-age-minutes']) || (int)$rawopts['max-cron-age-minutes'] < 1) {
        fwrite(STDERR, "ERROR: --max-cron-age-minutes must be a positive integer." . PHP_EOL);
        exit(2);
    }
    $maxcron = (int)$rawopts['max-cron-age-minutes'];
}

$grace = 5;
if (isset($rawopts['overdue-grace-minutes'])) {
    if (!ctype_digit((string)$rawopts['overdue-grace-minutes'])) {
        fwrite(STDERR, "ERROR: --overdue-grace-minutes must be a non-negative integer." . PHP_EOL);
        exit(2);
    }
    $grace = (int)$rawopts['overdue-grace-minutes'];
}

$component = isset($rawopts['component']) && $rawopts['component'] !== '' ? (string)$rawopts['component'] : null;
$problemsonly = isset($rawopts['problems-only']);

$service = new \local_ulms_dashboard\local\service\task_diagnostics_service(
    $limit,
    $component,
    $maxcron,
    $grace,
    null
);

try {
    $report = $service->collect();
} catch (\Throwable $e) {
    fwrite(STDERR, 'ERROR: failed to collect task diagnostics: ' . $e->getMessage() . PHP_EOL);
    exit(2);
}

if ($format === 'json') {
    cli_writeln(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
} else {
    ulms_task_diagnostics_print($report, $problemsonly);
}

exit($report['status'] === 'ok' ? 0 : 1);
