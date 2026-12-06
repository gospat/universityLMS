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
 * Subprocess fixture for the ULMS safe error handler.
 *
 * Runs the handler in a real PHP process (outside Moodle bootstrap) so the
 * bootstrap registration, PHP error suppression and fatal-render paths that
 * cannot be exercised from PHPUnit in-process can be verified. It is driven by
 * security_logging_regression_test and is never loaded by Moodle itself.
 *
 * Modes:
 *   suppression <logfile>  register, then emit a suppressed and an unsuppressed
 *                          warning; expect only the unsuppressed one recorded.
 *   fatal <logfile>        emit an E_USER_ERROR carrying a synthetic credential;
 *                          expect a scrubbed CLI render and a non-zero exit.
 *
 * @package    local_ulms_auth
 * @copyright  2026 Bells University of Technology
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('MOODLE_INTERNAL', true);
define('CLI_SCRIPT', true);

$mode = $argv[1] ?? 'suppression';
$log = $argv[2] ?? sys_get_temp_dir() . '/ulms_safe_handler_probe.log';

// The 'noroot' mode deliberately leaves CFG_DIRROOT_CONST undefined so the
// handler's own dirname() walk (used to shorten paths when the wrapper config
// is absent, as in the CI checkout) is exercised. It must terminate rather than
// loop forever when no ancestor directory is named "moodle".
if ($mode !== 'noroot') {
    define('CFG_DIRROOT_CONST', '/srv/ulms');
}

@unlink($log);
ini_set('error_log', $log);

$CFG = new stdClass();
$CFG->dbpass = 'QZFIX_DBPASS_11';
$CFG->wwwroot = 'https://fixture.example';
$_ENV['ULMS_FIX_KEY'] = 'QZFIX_ENV_22';

require __DIR__ . '/../../classes/local/error/ulms_safe_error_handler.php';

\local_ulms_auth\local\error\ulms_safe_error_handler::register();

if ($mode === 'suppression') {
    @trigger_error('QZFIXSUP', E_USER_WARNING);
    trigger_error('QZFIXUNSUP', E_USER_WARNING);
    echo "DONE-SUPPRESSION\n";
    exit(0);
}

if ($mode === 'fatal') {
    trigger_error('fatal token=QZFIXTOKEN_66 password=QZFIXPWD_77', E_USER_ERROR);
    echo "UNREACHABLE\n";
    exit(0);
}

if ($mode === 'noroot') {
    error_reporting(E_ALL);
    $handled = \local_ulms_auth\local\error\ulms_safe_error_handler::handle_error(
        E_WARNING,
        'QZFIXNOROOT',
        __FILE__,
        __LINE__
    );
    echo $handled ? "DONE-NOROOT\n" : "SKIPPED-NOROOT\n";
    exit(0);
}

exit(3);
