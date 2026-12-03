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

require_once(__DIR__ . '/../../../config.php');

/**
 * Regression tests for named form controls in the lecturer planning form (§18).
 *
 * The browser accessibility scan reported the session-title, location, public
 * notes and private notes controls as "unnamed form fields": their visible
 * <label> was not programmatically associated with the input/textarea, so screen
 * readers announced them without a name. The fix names each control directly
 * with a matching aria-label, which is asserted here so the names cannot be
 * silently dropped again.
 *
 * @coversNothing
 */
final class named_form_controls_test extends advanced_testcase {

    /**
     * Reads the service that renders the lecturer planning form.
     *
     * @return string
     */
    private function get_service_source(): string {
        global $CFG;

        return file_get_contents(
            $CFG->dirroot . '/local/ulms_dashboard/classes/local/service/portal_overview_service.php'
        );
    }

    /**
     * Every previously-unnamed planning-form control must carry its accessible name.
     *
     * @return void
     */
    public function test_planning_form_controls_have_accessible_names(): void {
        $source = $this->get_service_source();
        $this->assertNotFalse($source, 'Unable to read portal_overview_service.php');

        $controls = [
            'title' => 'Session Title',
            'location_label' => 'Location / Room',
            'notes_public' => 'Public Notes (visible to students)',
            'notes_private' => 'Private Notes (lecturer only)',
        ];

        foreach ($controls as $name => $label) {
            $this->assertMatchesRegularExpression(
                '/<(?:input|textarea)\b[^>]*\bname="' . preg_quote($name, '/') . '"[^>]*\baria-label="'
                    . preg_quote($label, '/') . '"[^>]*>/',
                $source,
                'The "' . $name . '" control must expose the accessible name "' . $label . '".'
            );
        }
    }

    /**
     * The static label text and the accessible name must agree, so the two do not
     * drift apart when the form is edited.
     *
     * @return void
     */
    public function test_visible_label_text_matches_accessible_name(): void {
        $source = $this->get_service_source();

        foreach (['Session Title', 'Location / Room', 'Public Notes (visible to students)', 'Private Notes (lecturer only)'] as $label) {
            $escaped = preg_quote($label, '/');
            $this->assertMatchesRegularExpression(
                '/>' . $escaped . '<\/label>.*?\baria-label="' . $escaped . '"/s',
                $source,
                'The visible label "' . $label . '" must be followed by a matching aria-label on its control.'
            );
        }
    }
}
