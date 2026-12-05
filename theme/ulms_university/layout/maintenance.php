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
 * Branded maintenance layout for the ULMS university theme.
 *
 * The theme configuration maps the `maintenance` layout to this file. Before it
 * existed the theme fell back to the parent (Boost) maintenance template, so the
 * maintenance and mid-upgrade screens carried no institutional branding.
 *
 * This layout is also reached during upgrades and, in some flows, very early
 * boot, so it must not assume that site context or theme configuration is
 * available. Every value below is resolved defensively and the crest is dropped
 * rather than fatal if it cannot be built.
 *
 * @package   theme_ulms_university
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/** @var \moodle_page $PAGE */
/** @var mixed $OUTPUT */
/** @var \stdClass $SITE */

$shortname = isset($SITE->shortname) ? format_string($SITE->shortname, true, ['escape' => false]) : '';
$fullname = (isset($SITE->fullname) && (string)$SITE->fullname !== '')
    ? format_string($SITE->fullname, true, ['escape' => false])
    : $shortname;

$cresturl = '';
if (method_exists($OUTPUT, 'image_url')) {
    try {
        $cresturl = $OUTPUT->image_url('logo-mini', 'theme_ulms_university')->out(false);
    } catch (\Throwable $e) {
        $cresturl = '';
    }
}

$templatecontext = [
    'sitename' => $shortname,
    'sitefullname' => $fullname,
    'cresturl' => $cresturl,
    'output' => $OUTPUT,
];

echo $OUTPUT->render_from_template('theme_ulms_university/maintenance', $templatecontext);
