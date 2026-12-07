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
 * Subprocess fixture for the ULMS safe error handler path-shortening walk.
 *
 * The handler's shorten_path() walks up from its own directory to locate the
 * Moodle root whenever CFG_DIRROOT_CONST is not defined. That walk previously
 * failed to make forward progress at the filesystem root and hung the process.
 * This fixture places a copy of the real handler class in a controlled
 * directory tree and invokes the private walk through reflection, so every
 * termination condition can be reproduced deterministically and in isolation.
 *
 * Layouts:
 *   nomoodle  .../<base>/app/local/ulms_auth/classes/local/error  (no "moodle" ancestor)
 *   moodle    .../<base>/moodle/local/ulms_auth/classes/local/error (has a "moodle" ancestor)
 *   const     .../<base>/pluginroot/... with CFG_DIRROOT_CONST defined
 *
 * The probe argument may contain the token %BASE%, replaced with the random
 * temporary base so the caller can reference the generated tree. The fixture
 * always exits, and removes its tree before it does.
 *
 * @package    local_ulms_auth
 * @copyright  2026 Bells University of Technology
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('MOODLE_INTERNAL', true);
define('CLI_SCRIPT', true);

$layout = $argv[1] ?? 'nomoodle';
$probe = $argv[2] ?? '/';

$srchandler = __DIR__ . '/../../classes/local/error/ulms_safe_error_handler.php';
// Resolve the temp base so the generated tree and the probe path share the same
// real path. PHP resolves __DIR__ through symlinks (for example macOS
// /var -> /private/var), so an unresolved base would never prefix-match it.
$tmpbase = realpath(sys_get_temp_dir()) ?: sys_get_temp_dir();
$base = $tmpbase . '/ulms-walk-' . getmypid() . '-' . bin2hex(random_bytes(4));
$probe = str_replace('%BASE%', $base, $probe);

switch ($layout) {
    case 'moodle':
        $target = $base . '/moodle/local/ulms_auth/classes/local/error';
        break;
    case 'const':
        $root = $base . '/pluginroot';
        $target = $root . '/local/ulms_auth/classes/local/error';
        define('CFG_DIRROOT_CONST', $root);
        break;
    case 'nomoodle':
    default:
        $target = $base . '/app/local/ulms_auth/classes/local/error';
        break;
}

if (!is_dir($target) && !mkdir($target, 0777, true) && !is_dir($target)) {
    fwrite(STDERR, "cannot create {$target}\n");
    exit(2);
}

$copy = $target . '/ulms_safe_error_handler.php';
if (!copy($srchandler, $copy)) {
    fwrite(STDERR, "cannot copy handler\n");
    exit(2);
}

/**
 * Best-effort recursive removal of the generated tree.
 *
 * @param string $dir
 * @return void
 */
function ulms_walk_probe_rrmdir(string $dir): void {
    if ($dir === '' || $dir === '/' || !is_dir($dir)) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($dir);
}

require $copy;

$method = new ReflectionMethod(\local_ulms_auth\local\error\ulms_safe_error_handler::class, 'shorten_path');
$method->setAccessible(true);
$result = $method->invoke(null, $probe);

echo 'WALK-OK layout=' . $layout . ' result=' . $result . "\n";

ulms_walk_probe_rrmdir($base);
exit(0);
