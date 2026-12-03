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
require_once(__DIR__ . '/../lib.php');

/**
 * Regression tests for the shared ULMS page-header renderer (§6) and the
 * heading structure the shared renderers produce (§18).
 *
 * Every management page builds its header through
 * local_ulms_dashboard_render_page_header(), so one contract keeps the whole
 * portal consistent: compact breadcrumb/title/description block, genuine
 * contextual actions, and navigation pills reserved for real destinations.
 *
 * The defect these tests pin: status values (current academic period, course
 * count, progress) were rendered with the same button-like "ulms-nav-pill"
 * class as real links, and the empty-state title was emitted one heading level
 * too deep, breaking the document outline. Only a real destination may carry
 * "ulms-nav-pill"; a value without a URL is a non-interactive "ulms-chip".
 *
 * @coversNothing
 */
final class page_header_contract_test extends advanced_testcase {

    /**
     * Builds the complete header markup used by the structural assertions.
     *
     * @return string
     */
    private function render_full_header(): string {
        return local_ulms_dashboard_render_page_header([
            'eyebrow' => 'Administration',
            'title' => 'User management',
            'meta' => 'Manage accounts and access.',
            'actions' => [
                [
                    'label' => 'Add user',
                    'url' => new \moodle_url('/management/users/edit.php'),
                    'class' => 'btn btn-primary',
                ],
            ],
            'navitems' => [
                ['label' => 'Active', 'url' => new \moodle_url('/management/users'), 'active' => true],
                ['label' => 'Archived', 'url' => new \moodle_url('/management/users/archived')],
            ],
        ]);
    }

    /**
     * The header renders the shared, ordered structure every page relies on.
     *
     * @return void
     */
    public function test_page_header_renders_the_shared_structure(): void {
        $html = $this->render_full_header();

        foreach (
            [
                'ulms-page-header',
                'ulms-page-header__eyebrow',
                'ulms-page-header__content',
                'ulms-page-header__main',
                'ulms-page-header__meta',
                'ulms-page-header__actions',
                'ulms-page-header__nav',
            ] as $class
        ) {
            $this->assertStringContainsString($class, $html, 'The shared page header must emit ' . $class . '.');
        }

        $this->assertStringContainsString(
            '<h1 class="ulms-page-header__title">User management</h1>',
            $html,
            'The page header title must be the single page <h1>.'
        );

        // The title must live inside the header "main" block, before the actions
        // and navigation. This is the ordering the stylesheet depends on.
        $this->assertLessThan(
            strpos($html, 'ulms-page-header__title'),
            strpos($html, 'ulms-page-header__main'),
            'The title block must be nested inside ulms-page-header__main.'
        );
        $this->assertLessThan(
            strpos($html, 'ulms-page-header__nav'),
            strpos($html, 'ulms-page-header__actions'),
            'Contextual actions must precede the header navigation pills.'
        );
    }

    /**
     * Optional regions must be omitted entirely when they carry no content.
     *
     * @return void
     */
    public function test_page_header_omits_empty_optional_regions(): void {
        $html = local_ulms_dashboard_render_page_header(['title' => 'Plain page']);

        $this->assertStringNotContainsString('ulms-page-header__eyebrow', $html);
        $this->assertStringNotContainsString('ulms-page-header__meta', $html);
        $this->assertStringNotContainsString('ulms-page-header__actions', $html);
        $this->assertStringNotContainsString('ulms-page-header__nav', $html);
    }

    /**
     * An action without a destination is not navigation and must be dropped.
     *
     * @return void
     */
    public function test_action_without_destination_is_not_rendered(): void {
        $html = local_ulms_dashboard_render_page_header([
            'title' => 'Plain page',
            'actions' => [
                ['label' => 'Ghost', 'url' => null],
                ['label' => 'Real', 'url' => new \moodle_url('/management/users')],
            ],
        ]);

        $this->assertStringNotContainsString('Ghost', $html);
        $this->assertStringContainsString('Real', $html);
    }

    /**
     * A header value with no URL is a non-interactive chip, never a pill link.
     *
     * @return void
     */
    public function test_non_destination_nav_item_renders_as_chip(): void {
        $html = local_ulms_dashboard_render_page_header([
            'title' => 'Dashboard',
            'navitems' => [
                ['label' => '2025/2026', 'url' => null],
            ],
        ]);

        $this->assertStringContainsString('<span class="ulms-chip">2025/2026</span>', $html);
        // The wrapper is "ulms-nav-pills" (plural); a bare "ulms-nav-pill" that is
        // NOT part of that wrapper would be a real pill on a non-destination.
        $this->assertDoesNotMatchRegularExpression(
            '/ulms-nav-pill(?!s)/',
            $html,
            'A value with no destination must not render a navigation pill.'
        );
        $this->assertStringNotContainsString('<a ', $html);
    }

    /**
     * Real destinations are the only things that become navigation pills; the
     * active destination is a non-link span, the rest are links.
     *
     * @return void
     */
    public function test_destination_nav_items_render_as_pills(): void {
        $html = local_ulms_dashboard_render_page_header([
            'title' => 'Dashboard',
            'navitems' => [
                ['label' => 'Overview', 'url' => new \moodle_url('/management'), 'active' => true],
                ['label' => 'Reports', 'url' => new \moodle_url('/management/reports')],
            ],
        ]);

        $this->assertStringContainsString(
            '<span class="ulms-nav-pill ulms-nav-pill--active">Overview</span>',
            $html,
            'The active destination must be a non-interactive active pill.'
        );
        $this->assertMatchesRegularExpression(
            '/<a[^>]*class="ulms-nav-pill"[^>]*>Reports<\/a>/',
            $html,
            'A live destination must be an anchor carrying ulms-nav-pill.'
        );
    }

    /**
     * The shared panel renderer must emit a valid heading order: the panel title
     * is an <h2> and an empty-state below it is an <h3>.
     *
     * @return void
     */
    public function test_panel_heading_chain_is_well_ordered(): void {
        $html = local_ulms_dashboard_render_panel([
            'title' => 'Courses',
            'emptytitle' => 'No courses yet',
            'emptydesc' => 'Nothing to show.',
        ]);

        $this->assertStringContainsString('<h2 class="ulms-panel__title">Courses</h2>', $html);
        $this->assertStringContainsString('<h3 class="ulms-empty-state__title">No courses yet</h3>', $html);
    }

    /**
     * Where an empty-state is the first-level section directly under the page
     * <h1> (with no panel title above it), its title must be an <h2>, not an
     * <h3>, or the document outline skips a level.
     *
     * @return void
     */
    public function test_first_level_empty_states_use_h2(): void {
        global $CFG;

        $files = [
            '/local/ulms_academics/index.php',
            '/local/ulms_academics/import.php',
            '/local/ulms_dashboard/settings.php',
        ];

        foreach ($files as $relative) {
            $source = file_get_contents($CFG->dirroot . $relative);
            $this->assertNotFalse($source, 'Unable to read ' . $relative);

            $this->assertMatchesRegularExpression(
                "/html_writer::tag\('h2',[^;]*\['class' => 'ulms-empty-state__title'\]/s",
                $source,
                $relative . ' must render its first-level empty-state title as an <h2>.'
            );
            $this->assertDoesNotMatchRegularExpression(
                "/html_writer::tag\('h3',[^;]*\['class' => 'ulms-empty-state__title'\]/s",
                $source,
                $relative . ' must not render a first-level empty-state title as an <h3>.'
            );
        }
    }

    /**
     * Promoting the empty-state title to <h2> must not change its appearance:
     * the stylesheet must style it identically to the other panel titles.
     *
     * @return void
     */
    public function test_promoted_empty_state_title_keeps_panel_appearance(): void {
        global $CFG;

        $scss = file_get_contents($CFG->dirroot . '/theme/ulms_university/scss/preset/default.scss');
        $this->assertNotFalse($scss, 'Unable to read the theme stylesheet.');

        $this->assertStringContainsString(
            'body.theme-ulms-university.ulms-dashboard-shell .ulms-panel .ulms-empty-state__title,',
            $scss,
            'The promoted <h2> empty-state title must share the panel-title appearance.'
        );
    }
}
