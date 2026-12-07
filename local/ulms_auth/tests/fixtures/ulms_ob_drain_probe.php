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
 * Subprocess fixture for the ULMS output-buffer drain idiom.
 *
 * A buffer started without PHP_OUTPUT_HANDLER_REMOVABLE cannot be closed, so
 * ob_end_clean() returns false and ob_get_level() never falls. An unguarded
 * `while (ob_get_level() > 0) { @ob_end_clean(); }` drain therefore never makes
 * forward progress and spins the worker; the corrected idiom stops as soon as a
 * buffer cannot be closed.
 *
 * Every loop here is bounded by an explicit iteration cap so the fixture itself
 * can never run forever.
 *
 * Modes:
 *   inspect  push a non-removable buffer; report what ob_end_clean() returns and
 *            whether the level moved. Proves the condition exists.
 *   legacy   run the pre-fix unguarded drain under a hard cap; report that it
 *            burned the whole cap without reducing the level (no progress).
 *   guarded  run the corrected drain; report that it returns immediately.
 *
 * @package    local_ulms_auth
 * @copyright  2026 Bells University of Technology
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

$mode = $argv[1] ?? 'inspect';

/**
 * Starts a buffer that lacks the REMOVABLE flag.
 *
 * @return void
 */
function ulms_ob_probe_push_non_removable(): void {
    ob_start(null, 0, PHP_OUTPUT_HANDLER_CLEANABLE | PHP_OUTPUT_HANDLER_FLUSHABLE);
}

if ($mode === 'inspect') {
    ulms_ob_probe_push_non_removable();
    $before = ob_get_level();
    $ret = @ob_end_clean();
    $after = ob_get_level();
    echo 'INSPECT level_before=' . $before
        . ' ret=' . var_export($ret, true)
        . ' level_after=' . $after . "\n";
    @ob_end_clean();
    exit(0);
}

if ($mode === 'legacy') {
    ulms_ob_probe_push_non_removable();
    $cap = 200000;
    $iterations = 0;
    while (ob_get_level() > 0 && $iterations < $cap) {
        @ob_end_clean();
        $iterations++;
    }
    echo 'LEGACY iterations=' . $iterations . ' level=' . ob_get_level() . "\n";
    exit(0);
}

if ($mode === 'guarded') {
    ulms_ob_probe_push_non_removable();
    $progressed = 0;
    while (ob_get_level() > 0) {
        if (!@ob_end_clean()) {
            break;
        }
        $progressed++;
    }
    echo 'GUARDED progressed=' . $progressed . ' level=' . ob_get_level() . "\n";
    exit(0);
}

echo "unknown mode\n";
exit(3);
