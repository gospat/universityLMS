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
use local_ulms_auth\local\service\landing_page_service;
use local_ulms_dashboard\local\service\admin_portal_service;
use local_ulms_dashboard\local\service\super_admin_portal_service;

require_once(__DIR__ . '/../../../config.php');

/**
 * Regression tests for §4 — simplification of the navigation architecture.
 *
 * Phase Two established a single principal navigation system (the portal
 * sidebar). Previously the same destinations were duplicated by a second
 * quick-access card grid on every internal page and by a third set of
 * page-header "pills". These tests pin the corrections:
 *
 *  - Quick-access shortcuts are retained on the portal dashboard only and are
 *    empty on internal pages (the shared shell template then suppresses the
 *    section for every page without per-page CSS overrides).
 *  - The role portal header contexts no longer expose redundant navigation
 *    pills.
 *  - No destination was removed: every primary destination is still present
 *    in the sidebar navigation groups for its authorised role.
 *
 * @coversNothing
 */
final class redundant_navigation_test extends advanced_testcase {

    /**
     * Internal admin pages must not repeat the sidebar through quick-access.
     *
     * @return void
     */
    public function test_internal_admin_pages_expose_no_quick_access_shortcuts(): void {
        $this->resetAfterTest(true);

        $manager = $this->getDataGenerator()->create_user();
        $this->assign_system_role($manager, 'manager');
        $this->setUser($manager);

        $service = new admin_portal_service();
        $page = $this->create_page('/management/users');
        $shell = $service->get_shell_context_for_page($page);

        $this->assertNotNull($shell);
        $this->assertArrayHasKey('quickaccess', $shell);
        $this->assertSame(
            [],
            $shell['quickaccess'],
            'Internal admin pages must not render the redundant quick-access shortcut grid.'
        );
    }

    /**
     * Internal super admin pages must not repeat the sidebar either.
     *
     * @return void
     */
    public function test_internal_super_admin_pages_expose_no_quick_access_shortcuts(): void {
        $this->resetAfterTest(true);

        $this->setAdminUser();
        $service = new super_admin_portal_service();
        $page = $this->create_page('/management/users');
        $shell = $service->get_shell_context_for_page($page);

        $this->assertNotNull($shell);
        $this->assertArrayHasKey('quickaccess', $shell);
        $this->assertSame(
            [],
            $shell['quickaccess'],
            'Internal super admin pages must not render the redundant quick-access shortcut grid.'
        );
    }

    /**
     * The dashboard keeps the quick-access shortcuts (they are genuinely useful
     * there and do not duplicate a redundant layer on internal pages).
     *
     * @return void
     */
    public function test_dashboard_retains_quick_access_shortcuts(): void {
        $this->resetAfterTest(true);

        $manager = $this->getDataGenerator()->create_user();
        $this->assign_system_role($manager, 'manager');
        $this->setUser($manager);

        $routingservice = new landing_page_service();
        $dashboardpath = $routingservice->get_url_for_route('management.dashboard')->get_path();

        $service = new admin_portal_service();
        $shell = $service->get_shell_context_for_page($this->create_page($dashboardpath));

        $this->assertNotNull($shell);
        $this->assertNotEmpty(
            $shell['quickaccess'],
            'The portal dashboard must retain its quick-access shortcuts.'
        );
    }

    /**
     * Removing the duplicate navigation must not remove any destination. Every
     * destination that the deleted page-header pills used to expose must still
     * be reachable in the sidebar navigation groups.
     *
     * @return void
     */
    public function test_admin_sidebar_still_exposes_every_removed_pill_destination(): void {
        $this->resetAfterTest(true);

        $routingservice = new landing_page_service();
        $service = new admin_portal_service();

        // The rendered sidebar items deliberately do not expose their internal
        // "key": mark_active_items() consumes it to set the active flag, so a
        // destination is identified by the URL it resolves to.
        $urls = [];
        foreach ($service->get_navigation_groups('users') as $group) {
            foreach (($group['items'] ?? []) as $item) {
                if (isset($item['url'])) {
                    $urls[] = (string)$item['url'];
                }
            }
        }

        // Every destination the deleted page-header pills used to expose must
        // still be reachable in the sidebar, identified by the route it maps to.
        $expected = [
            ['management.dashboard'],
            ['management.users'],
            ['management.provisioning'],
            ['management.bulkupload'],
            ['management.academics'],
            ['management.academicsmanage', ['entity' => 'faculties']],
            ['management.academicsmanage', ['entity' => 'departments']],
            ['management.academicsmanage', ['entity' => 'programmes']],
            ['management.academicsmanage', ['entity' => 'sessions']],
            ['management.academicsmanage', ['entity' => 'semesters']],
            ['management.academicslevels'],
            ['management.academicsmappings'],
            ['management.academicsimport'],
            ['management.courses'],
            ['management.academicsschedule'],
            ['management.academicsattendanceaudit'],
            ['management.lecturers'],
            ['management.analytics'],
            ['management.reports'],
            ['management.auditlogs'],
            ['management.settings'],
        ];

        foreach ($expected as $entry) {
            $route = $entry[0];
            $params = $entry[1] ?? [];
            $url = $routingservice->get_url_for_route($route, $params)->out(false);
            $this->assertContains(
                $url,
                $urls,
                'Sidebar destination "' . $route . '" must remain reachable after the redundant pill removal.'
            );
        }
    }

    /**
     * The role portal header contexts must not re-expose navigation pills that
     * only duplicate sidebar destinations.
     *
     * @return void
     */
    public function test_role_header_contexts_expose_no_redundant_navigation_pills(): void {
        $this->resetAfterTest(true);

        $manager = $this->getDataGenerator()->create_user();
        $this->assign_system_role($manager, 'manager');
        $this->setUser($manager);
        $adminheader = (new admin_portal_service())->get_header_context_for_page($this->create_page('/management/users'));
        $this->assertNotNull($adminheader);
        $this->assertEmpty(
            $adminheader['navitems'] ?? [],
            'The admin header context must not expose redundant navigation pills.'
        );

        $this->setAdminUser();
        $superheader = (new super_admin_portal_service())->get_header_context_for_page($this->create_page('/management/users'));
        $this->assertNotNull($superheader);
        $this->assertEmpty(
            $superheader['navitems'] ?? [],
            'The super admin header context must not expose redundant navigation pills.'
        );
    }

    /**
     * Every role portal service must gate the quick-access shortcuts to the
     * dashboard section, so the suppression is driven by shared layout
     * configuration rather than dozens of per-page CSS overrides.
     *
     * @return void
     */
    public function test_every_portal_service_gates_quick_access_to_the_dashboard(): void {
        global $CFG;

        $files = [
            'student' => '/local/ulms_dashboard/classes/local/service/student_portal_service.php',
            'lecturer' => '/local/ulms_dashboard/classes/local/service/lecturer_portal_service.php',
            'admin' => '/local/ulms_dashboard/classes/local/service/admin_portal_service.php',
            'super_admin' => '/local/ulms_dashboard/classes/local/service/super_admin_portal_service.php',
        ];

        foreach ($files as $role => $relative) {
            $source = file_get_contents($CFG->dirroot . $relative);
            $this->assertNotFalse($source, 'Unable to read ' . $relative);

            $this->assertMatchesRegularExpression(
                "/'quickaccess'\s*=>\s*\(\s*\\\$section\s*===\s*'dashboard'\s*\)\s*\?\s*\\\$quickaccess\s*:\s*\[\s*\]/",
                $source,
                'The ' . $role . ' portal service must gate quick-access shortcuts to the dashboard section.'
            );
        }
    }

    /**
     * The bespoke per-section header navigation builder must be gone from the
     * role portal services that used to emit redundant pills.
     *
     * @return void
     */
    public function test_role_portal_services_no_longer_define_header_navigation_builder(): void {
        global $CFG;

        $files = [
            '/local/ulms_dashboard/classes/local/service/student_portal_service.php',
            '/local/ulms_dashboard/classes/local/service/lecturer_portal_service.php',
            '/local/ulms_dashboard/classes/local/service/admin_portal_service.php',
        ];

        foreach ($files as $relative) {
            $source = file_get_contents($CFG->dirroot . $relative);
            $this->assertNotFalse($source, 'Unable to read ' . $relative);
            $this->assertStringNotContainsString(
                'function get_navigation_items(',
                $source,
                'Redundant page-header navigation builder must be removed from ' . $relative
            );
        }
    }

    /**
     * Creates a lightweight Moodle page for route-based portal tests.
     *
     * @param string $path
     * @param array $params
     * @return \moodle_page
     */
    private function create_page(string $path, array $params = []): \moodle_page {
        $page = new \moodle_page();
        $page->set_context(\context_system::instance());
        $page->set_url(new \moodle_url($path, $params));
        return $page;
    }

    /**
     * Assigns a role to a user at system level, creating the role if needed.
     *
     * @param \stdClass $user
     * @param string $roleshortname
     * @return void
     */
    private function assign_system_role(\stdClass $user, string $roleshortname): void {
        global $DB;

        $role = $DB->get_record('role', ['shortname' => $roleshortname], 'id');
        $roleid = $role ? (int)$role->id : create_role(ucfirst($roleshortname), $roleshortname, ucfirst($roleshortname) . ' role');
        role_assign($roleid, $user->id, \context_system::instance()->id);
        accesslib_clear_all_caches_for_unit_testing();
    }
}
