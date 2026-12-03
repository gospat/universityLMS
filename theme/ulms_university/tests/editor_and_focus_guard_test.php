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

namespace theme_ulms_university;

defined('MOODLE_INTERNAL') || die();

/**
 * Regression tests for the Moodle-editor guard and keyboard focus visibility (§13, §18).
 *
 * Two contracts are pinned:
 *
 *  - The theme's button/control polish must exclude Moodle's own TinyMCE editor
 *    chrome, so a previously corrected editor defect (theme styling overriding
 *    the editor toolbar buttons) cannot be reintroduced. The exclusion is the
 *    $ulms-not-editor-control Sass variable applied to every themed button rule.
 *
 *  - The topbar shell toggle must show a visible keyboard focus indicator. A
 *    later hitbox-pinning rule zeroed its box-shadow and the shell-wide button
 *    rule zeroed its outline, leaving the toggle with no focus ring at all; the
 *    :focus-visible rule asserted here restores it.
 *
 * @coversNothing
 */
final class editor_and_focus_guard_test extends \advanced_testcase {

    /**
     * Reads the theme stylesheet that owns both contracts.
     *
     * @return string
     */
    private function get_scss(): string {
        global $CFG;

        $path = $CFG->dirroot . '/theme/ulms_university/scss/preset/default.scss';

        return file_get_contents($path);
    }

    /**
     * The editor-control exclusion chain must remain exactly as designed.
     *
     * @return void
     */
    public function test_editor_control_exclusion_chain_is_intact(): void {
        $scss = $this->get_scss();

        $this->assertStringContainsString(
            "\$ulms-not-editor-control: ':not(.tox-tbtn):not(.tox-mbtn):not(.tox-button)"
                . ":not(.tox-listbox):not(.tox-menu-item)';",
            $scss,
            'The TinyMCE exclusion chain must keep every editor control class.'
        );
    }

    /**
     * Themed button rules must apply the exclusion to buttons and role=button.
     *
     * @return void
     */
    public function test_themed_button_rules_exclude_editor_controls(): void {
        $scss = $this->get_scss();

        $this->assertStringContainsString(
            'button#{$ulms-not-editor-control}',
            $scss,
            'Themed <button> rules must exclude editor controls.'
        );
        $this->assertStringContainsString(
            '[role="button"]#{$ulms-not-editor-control}',
            $scss,
            'Themed role="button" rules must exclude editor controls.'
        );
    }

    /**
     * The topbar shell toggle must show a keyboard focus ring.
     *
     * @return void
     */
    public function test_shell_toggle_has_a_focus_visible_ring(): void {
        $scss = $this->get_scss();

        $this->assertStringContainsString(
            'header.ulms-portal-navbar.navbar.fixed-top .ulms-shell-toggle:focus-visible,',
            $scss,
            'The shell toggle must carry a :focus-visible rule.'
        );
        $this->assertStringContainsString(
            'header.ulms-portal-navbar.navbar.fixed-top .btn.btn-link.ulms-shell-toggle:focus-visible {',
            $scss,
            'The btn-link variant of the shell toggle must also carry the focus ring.'
        );
        $this->assertStringContainsString(
            '0 0 0 4px rgba(15, 125, 63, 0.6),',
            $scss,
            'The toggle focus ring must use the shell accent-green ring.'
        );
    }

    /**
     * Controls inside the consent panel must show a focus outline.
     *
     * @return void
     */
    public function test_consent_panel_controls_have_visible_focus(): void {
        $scss = $this->get_scss();

        $this->assertStringContainsString('#ulms-cookie-banner button:focus-visible,', $scss);
        $this->assertStringContainsString('#ulms-cookie-banner input:focus-visible,', $scss);
        $this->assertStringContainsString('#ulms-cookie-banner a:focus-visible,', $scss);
        $this->assertStringContainsString('#ulms-cookie-banner label:focus-within {', $scss);
        $this->assertStringContainsString('outline: 3px solid #0f4c81;', $scss);
    }
}
