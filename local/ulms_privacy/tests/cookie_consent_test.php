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

namespace local_ulms_privacy;

defined('MOODLE_INTERNAL') || die();

/**
 * Regression tests for the ULMS cookie consent component (Phase Two §3).
 *
 * These assertions pin the source contract that makes the consent panel safe
 * and correct, because a CLI test cannot execute the inline browser script.
 * Runtime behaviour (viewport containment, consent persistence, re-open,
 * Escape and Moodle modal suppression) is verified separately in a real
 * browser; these tests prevent the contract being broken again in review.
 *
 * The defects these tests guard against:
 *  - the panel carrying inline positioning that override the stylesheet's
 *    centring transform, pushing it off the left edge of every viewport;
 *  - the panel being emitted through a display:none container so it never
 *    rendered, or rendering over the last interactive element on a page;
 *  - no legitimate way to re-open the panel after a choice was stored.
 *
 * @coversNothing
 */
final class cookie_consent_test extends \advanced_testcase {

    /**
     * Returns the source of the privacy plugin lib.php.
     *
     * @return string
     */
    private function get_lib_source(): string {
        global $CFG;

        return file_get_contents($CFG->dirroot . '/local/ulms_privacy/lib.php');
    }

    /**
     * Returns the source of the theme's single stylesheet.
     *
     * @return string
     */
    private function get_scss_source(): string {
        global $CFG;

        return file_get_contents($CFG->dirroot . '/theme/ulms_university/scss/preset/default.scss');
    }

    /**
     * The consent panel markup must not carry inline layout properties.
     *
     * Inline `left`/`right`/`width` declarations previously overrode the SSoT
     * stylesheet while the stylesheet `transform: translateX(-50%)` still
     * applied, shifting the panel half its width off the left edge.
     *
     * @return void
     */
    public function test_panel_markup_carries_no_inline_layout_properties(): void {
        $source = $this->get_lib_source();

        $needle = '<div id="ulms-cookie-banner" role="region" aria-label="Cookie consent" aria-live="polite"';
        $start = strpos($source, $needle);
        $this->assertNotFalse($start, 'The consent panel element must be emitted with its ARIA semantics.');

        $end = strpos($source, '>', $start);
        $openingtag = substr($source, $start, $end - $start + 1);

        foreach (['style="', 'position:', 'left:', 'right:', 'transform:', 'max-width:', 'width:'] as $forbidden) {
            $this->assertStringNotContainsString(
                $forbidden,
                $openingtag,
                'The consent panel must not carry inline layout (' . $forbidden . '); the stylesheet is the single source of truth.'
            );
        }
    }

    /**
     * The stylesheet must centre the panel and cap it against the viewport.
     *
     * @return void
     */
    public function test_stylesheet_caps_panel_within_the_viewport(): void {
        $scss = $this->get_scss_source();

        $this->assertStringContainsString('left: 50%;', $scss, 'The panel must be centred horizontally.');
        $this->assertStringContainsString('transform: translateX(-50%);', $scss, 'The centring transform must match the left offset.');
        $this->assertStringContainsString('width: calc(100% - 32px);', $scss, 'The panel width must be capped against the viewport.');
        $this->assertStringContainsString('max-width: calc(100% - 24px);', $scss, 'The mobile width must stay inside the viewport.');
    }

    /**
     * Space must be reserved so the panel never permanently obscures content.
     *
     * @return void
     */
    public function test_stylesheet_reserves_space_for_obscured_content(): void {
        $scss = $this->get_scss_source();

        $this->assertStringContainsString(
            'body.has-ulms-cookie-banner #page {',
            $scss,
            'The page must reserve space while the fixed panel is shown.'
        );
        $this->assertStringContainsString(
            'padding-bottom: var(--ulms-cookie-reserve, 0px);',
            $scss,
            'The reserved space must come from the measured panel height.'
        );
    }

    /**
     * The panel must never obstruct an open Moodle modal or dialogue.
     *
     * @return void
     */
    public function test_panel_is_suppressed_for_moodle_modals(): void {
        $scss = $this->get_scss_source();

        $this->assertStringContainsString(
            'body:has(.modal.show) #ulms-cookie-banner',
            $scss,
            'The panel must hide while a Moodle modal is open (e.g. the file picker).'
        );
        $this->assertStringContainsString(
            'body:has(.moodle-dialogue-base:not(.moodle-dialogue-hidden)) #ulms-cookie-banner',
            $scss,
            'The panel must hide while a Moodle YUI dialogue is open.'
        );
    }

    /**
     * Consent must persist with the expected cookie contract.
     *
     * @return void
     */
    public function test_consent_is_persisted_with_expected_cookie_contract(): void {
        $source = $this->get_lib_source();

        $this->assertStringContainsString("'ulms_cookie_consent='", $source, 'The consent cookie name must be stable.');
        $this->assertStringContainsString("'; Max-Age=' + maxAge", $source, 'Consent must expire, not persist forever.');
        $this->assertStringContainsString("'; Path=/; SameSite=Lax; Secure'", $source, 'The consent cookie must be scoped and Secure.');
        $this->assertStringContainsString('strict: true', $source, 'Strictly necessary consent is always recorded.');
    }

    /**
     * With no stored consent the panel is shown and no re-open control exists.
     *
     * @return void
     */
    public function test_panel_shown_and_reopen_absent_without_consent(): void {
        $source = $this->get_lib_source();

        $this->assertStringContainsString(
            '$showbanner = $consent === null;',
            $source,
            'The panel is shown only while no valid consent is stored.'
        );
        $this->assertStringContainsString(
            'if (!$showbanner) {',
            $source,
            'The re-open control is emitted only once a choice is stored.'
        );
    }

    /**
     * A legitimate re-open control must reveal the stored panel.
     *
     * @return void
     */
    public function test_reopen_control_reveals_the_panel(): void {
        $source = $this->get_lib_source();

        $this->assertStringContainsString(
            'data-ulms-cc-reopen="true"',
            $source,
            'A dedicated re-open control must exist (the policy text promises one).'
        );
        $this->assertStringContainsString(
            'function reopenBanner() {',
            $source,
            'Re-opening must be handled by a dedicated function.'
        );
        $this->assertMatchesRegularExpression(
            '/function reopenBanner\(\) \{.*?b\.style\.display = \'\';/s',
            $source,
            'Re-opening must reveal the existing panel rather than re-fetching it.'
        );
    }

    /**
     * Optional categories must default to opt-in (never pre-selected).
     *
     * @return void
     */
    public function test_optional_categories_default_to_opt_in(): void {
        $source = $this->get_lib_source();

        $this->assertStringContainsString(
            'id="ulms-cc-analytics"{$anachecked}',
            $source,
            'Analytics must be unchecked unless the user previously opted in.'
        );
        $this->assertStringContainsString(
            'id="ulms-cc-marketing"{$mktchecked}',
            $source,
            'Marketing must be unchecked unless the user previously opted in.'
        );
        $this->assertStringContainsString(
            'id="ulms-cc-strict" checked disabled',
            $source,
            'Strictly necessary cookies must be always on and non-interactive.'
        );
    }

    /**
     * The plugin must not inject duplicate structural DOM ids.
     *
     * #maincontent is emitted on every page by core_renderer::skip_link_target()
     * and #region-main by every theme and Boost layout. Injecting anchors with
     * those ids into additionalhtmltopofbody duplicated them site-wide (invalid
     * HTML, WCAG 4.1.1) while still failing to reach the standalone legal page,
     * which prints its own document and never prints additionalhtmltopofbody.
     *
     * @return void
     */
    public function test_plugin_does_not_inject_duplicate_structural_ids(): void {
        $source = $this->get_lib_source();

        $this->assertStringNotContainsString(
            '<a id="maincontent"',
            $source,
            '#maincontent is already emitted by core on every page.'
        );
        $this->assertStringNotContainsString(
            '<a id="region-main"',
            $source,
            '#region-main is already emitted by every theme/Boost layout.'
        );
        $this->assertStringNotContainsString(
            'additionalhtmltopofbody = $anchoranchors',
            $source,
            'No structural id may be injected through additionalhtmltopofbody.'
        );
    }
}
