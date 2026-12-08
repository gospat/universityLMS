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
 *   bootstrap <config.php>
 *            read the real root configuration wrapper, extract the fatal-branch
 *            drain from ulms_emergency_shutdown_fallback() by balanced-brace
 *            scan, and execute that verbatim source under a non-removable buffer.
 *            This exercises the actual bootstrap drain statement rather than a
 *            copy of the idiom. A regression (missing forward-progress escape)
 *            spins here and is caught by the caller's bounded timeout.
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

/**
 * Returns the text between the brace at $open and its matching closing brace.
 *
 * The drain bodies under scrutiny contain no string or comment literals with
 * braces, so a plain depth counter is exact here.
 *
 * @param string $source PHP source.
 * @param int $open Offset of the opening brace.
 * @return string Body text (outer braces excluded).
 */
function ulms_ob_probe_brace_body(string $source, int $open): string {
    $depth = 0;
    $body = '';
    $length = strlen($source);
    for ($i = $open; $i < $length; $i++) {
        $char = $source[$i];
        if ($char === '{') {
            $depth++;
            if ($depth === 1) {
                continue;
            }
        } elseif ($char === '}') {
            $depth--;
            if ($depth === 0) {
                break;
            }
        }
        if ($depth >= 1) {
            $body .= $char;
        }
    }
    return $body;
}

/**
 * Extracts the fatal-branch `while (ob_get_level() > 0) { ... }` drain from the
 * root configuration wrapper's ulms_emergency_shutdown_fallback() function.
 *
 * @param string $source Contents of the root config.php.
 * @return string|null The verbatim drain statement, or null when the wrapper or
 *                     the drain is absent (for example the CI config template).
 */
function ulms_ob_probe_extract_bootstrap_drain(string $source): ?string {
    if (!preg_match('/function\s+ulms_emergency_shutdown_fallback\s*\(\s*\)\s*:\s*void\s*\{/', $source, $m, PREG_OFFSET_CAPTURE)) {
        return null;
    }
    $braceopen = strpos($source, '{', (int)$m[0][1]);
    if ($braceopen === false) {
        return null;
    }
    $body = ulms_ob_probe_brace_body($source, $braceopen);

    if (!preg_match('/while\s*\(\s*ob_get_level\s*\(\s*\)\s*>\s*0\s*\)\s*\{/', $body, $m2, PREG_OFFSET_CAPTURE)) {
        return null;
    }
    $loopbrace = strpos($body, '{', (int)$m2[0][1]);
    if ($loopbrace === false) {
        return null;
    }
    return 'while (ob_get_level() > 0) {' . ulms_ob_probe_brace_body($body, $loopbrace) . '}';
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

if ($mode === 'bootstrap') {
    $configpath = $argv[2] ?? '';
    if ($configpath === '' || !is_readable($configpath)) {
        echo "BOOTSTRAP-ERROR unreadable config\n";
        exit(4);
    }
    $source = (string)file_get_contents($configpath);
    $drain = ulms_ob_probe_extract_bootstrap_drain($source);
    if ($drain === null) {
        // The active bootstrap is not the ULMS wrapper (for example the CI
        // template), so there is no bootstrap drain to exercise.
        echo "BOOTSTRAP-ABSENT\n";
        exit(0);
    }

    ulms_ob_probe_push_non_removable();
    $before = ob_get_level();
    // Execute the verbatim drain statement taken from the real config.php. If the
    // forward-progress escape is removed, this spins until the caller's timeout.
    eval($drain);
    $after = ob_get_level();
    echo 'BOOTSTRAP-DRAIN level_before=' . $before . ' level_after=' . $after . "\n";
    exit(0);
}

echo "unknown mode\n";
exit(3);
