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
 * Regression tests for the responsive layout of shared components (§16).
 *
 * Two production defects are pinned here:
 *
 *  - The cookie preferences panel used to be pinned to the left edge on small
 *    viewports, so it extended past the left boundary of the screen. It is now
 *    centred (`left: 50%` + `translateX(-50%)`) with a viewport-relative width
 *    cap, so it can never cross either horizontal edge at any width.
 *  - Page-header action buttons and the banner actions must reflow to a single
 *    full-width column on very small screens instead of overflowing.
 *
 * These assertions pin the stylesheet source contract; the rendered geometry is
 * verified separately in a real browser with bounding-box measurements.
 *
 * @coversNothing
 */
final class responsive_components_test extends \advanced_testcase {

    /**
     * Reads the theme stylesheet that positions the shared components.
     *
     * @return string
     */
    private function get_scss(): string {
        global $CFG;

        $path = $CFG->dirroot . '/theme/ulms_university/scss/preset/default.scss';

        return file_get_contents($path);
    }

    /**
     * Extracts a simple (brace-free body) rule block for a selector.
     *
     * @param string $scss
     * @param string $selector
     * @return string
     */
    private function get_rule_block(string $scss, string $selector): string {
        $start = strpos($scss, $selector);
        $this->assertNotFalse($start, 'Missing rule for selector: ' . $selector);

        $open = strpos($scss, '{', $start);
        $this->assertNotFalse($open, 'Missing rule body for selector: ' . $selector);

        $close = strpos($scss, '}', $open);
        $this->assertNotFalse($close, 'Unterminated rule for selector: ' . $selector);

        return substr($scss, $start, $close - $start + 1);
    }

    /**
     * The consent panel is horizontally centred by the single source of truth,
     * never pinned to an edge, so it cannot leave the viewport.
     *
     * @return void
     */
    public function test_cookie_panel_is_centred_and_viewport_capped(): void {
        $scss = $this->get_scss();
        $block = $this->get_rule_block($scss, '#ulms-cookie-banner {');

        $this->assertStringContainsString('position: fixed;', $block);
        $this->assertStringContainsString('left: 50%;', $block);
        $this->assertStringContainsString('transform: translateX(-50%);', $block);
        $this->assertStringContainsString('box-sizing: border-box;', $block);
        $this->assertStringContainsString('width: calc(100% - 32px);', $block);
        $this->assertStringContainsString('max-width: 720px;', $block);

        $this->assertStringNotContainsString(
            'left: 0;',
            $block,
            'The panel must not be pinned to the left edge (the reported off-screen-left defect).'
        );
        $this->assertStringNotContainsString(
            'right: 0;',
            $block,
            'The panel must not be pinned to the right edge.'
        );
    }

    /**
     * On small viewports the panel width is capped against the viewport itself.
     *
     * @return void
     */
    public function test_cookie_panel_is_capped_on_small_viewports(): void {
        $scss = $this->get_scss();

        // Locate the mobile override: the "@media (max-width: 767.98px)" block that
        // governs the consent panel (there is more than one media query of this width).
        $media = '@media (max-width: 767.98px)';
        $offset = 0;
        $found = null;
        while (($pos = strpos($scss, $media, $offset)) !== false) {
            if (strpos(substr($scss, $pos, 160), '#ulms-cookie-banner') !== false) {
                $found = $pos;
                break;
            }
            $offset = $pos + 1;
        }
        $this->assertNotNull($found, 'The consent panel must have a small-viewport media override.');

        $block = substr($scss, $found, 600);
        $this->assertStringContainsString('width: calc(100% - 24px);', $block);
        $this->assertStringContainsString('max-width: calc(100% - 24px);', $block);
        $this->assertStringContainsString('bottom: 8px;', $block);
    }

    /**
     * Page-header actions must stack to a full-width column on very small screens.
     *
     * @return void
     */
    public function test_page_header_actions_stack_on_small_screens(): void {
        $scss = $this->get_scss();

        $this->assertStringContainsString(
            '.theme-ulms-university .ulms-page-header__actions{width:100%;flex-direction:column}',
            $scss,
            'Page-header actions must collapse to a full-width column on narrow viewports.'
        );
    }

    /**
     * Banner actions must distribute across the full width on very small screens.
     *
     * @return void
     */
    public function test_banner_actions_stretch_on_small_screens(): void {
        $scss = $this->get_scss();

        $this->assertStringContainsString('.ulms-banner-actions { justify-content: stretch; }', $scss);
        $this->assertStringContainsString('.ulms-banner-actions button { flex: 1 1 auto; }', $scss);
    }

    /**
     * The consent panel must honour the reduced-motion preference.
     *
     * @return void
     */
    public function test_consent_panel_respects_reduced_motion(): void {
        $scss = $this->get_scss();

        $this->assertStringContainsString('@media (prefers-reduced-motion: no-preference) {', $scss);
        $this->assertStringContainsString(
            '#ulms-cookie-banner { transition: transform 0.18s ease, opacity 0.18s ease; }',
            $scss,
            'The consent panel transition must be gated behind prefers-reduced-motion.'
        );
    }
}
