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

namespace local_ulms_auth;

defined('MOODLE_INTERNAL') || die();
defined('PHPUNIT_TEST') || define('PHPUNIT_TEST', true);

global $CFG;
require_once($CFG->dirroot . '/local/ulms_auth/lib.php');

/**
 * UI contract regression tests for the Phase 2 authentication experience.
 *
 * These assertions pin the source-level contracts of the approved Option D
 * ("BELLSTECH Institutional Hybrid") implementation so that a later change
 * cannot silently remove a security field, break the shared form contract,
 * re-introduce duplicated DOM ids, or drop an accessibility affordance. They
 * complement the runtime browser verification in the Phase 2 evidence pack.
 *
 * They cover: the unified portal selection grid (§3), the shared role-login
 * form contract (§4), the password-recovery and activation flows (§6), the
 * branded maintenance and HTTP 429 surfaces (§7), the single-crest brand shell
 * (§2/§8) and the shared footer/portal render helpers.
 *
 * @package    local_ulms_auth
 * @copyright  2026 Bells University of Technology
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class auth_ui_contract_test extends \advanced_testcase {

    /**
     * Returns the source of a repository file.
     *
     * @param string $relative
     * @return string
     */
    private function get_source(string $relative): string {
        global $CFG;

        $path = $CFG->dirroot . '/' . ltrim($relative, '/');
        $this->assertFileExists($path, 'Expected source file ' . $relative . ' to exist.');

        return (string)file_get_contents($path);
    }

    /**
     * The portal icon map must cover all four institutional roles.
     *
     * @return void
     */
    public function test_portal_icon_map_covers_all_roles(): void {
        $this->assertSame('fa-user-graduate', local_ulms_auth_get_portal_icon('student'));
        $this->assertSame('fa-chalkboard-user', local_ulms_auth_get_portal_icon('lecturer'));
        $this->assertSame('fa-user-shield', local_ulms_auth_get_portal_icon('administrator'));
        $this->assertSame('fa-shield-halved', local_ulms_auth_get_portal_icon('superadmin'));
        $this->assertSame('fa-user', local_ulms_auth_get_portal_icon('unknown'));
    }

    /**
     * Each portal tile is a single interactive element carrying the role icon,
     * name, description and navigation cue — with no nested interactive controls.
     *
     * @return void
     */
    public function test_portal_grid_emits_one_interactive_element_per_tile(): void {
        $portals = [
            [
                'key' => 'student',
                'title' => 'Student Portal',
                'description' => 'Access your courses and results.',
                'loginurl' => 'https://example.test/student/login/',
            ],
            [
                'key' => 'lecturer',
                'title' => 'Lecturer Portal',
                'description' => 'Manage your teaching.',
                'loginurl' => 'https://example.test/lecturer/login/',
            ],
            [
                'key' => 'administrator',
                'title' => 'Administrator Portal',
                'description' => 'Institutional administration.',
                'loginurl' => 'https://example.test/management/login/',
            ],
            [
                'key' => 'superadmin',
                'title' => 'Super Administrator Portal',
                'description' => 'Platform oversight.',
                'loginurl' => 'https://example.test/super-admin/login/',
            ],
        ];

        // format_string() can surface incidental core output under PHPUnit; the
        // helper itself only returns markup, so absorb anything it emits.
        ob_start();
        $html = local_ulms_auth_render_portal_cards($portals, 'h2');
        ob_end_clean();
        $this->assertNotSame('', $html);

        $this->assertStringContainsString('class="ulms-portal-grid"', $html);
        $this->assertSame(4, substr_count($html, 'ulms-portal-grid__item'));
        $this->assertSame(4, substr_count($html, 'class="ulms-portal-tile"'));
        // Exactly one anchor per tile and no nested interactive controls.
        $this->assertSame(4, substr_count($html, '<a '));
        $this->assertSame(4, substr_count($html, '</a>'));
        $this->assertStringNotContainsString('<button', $html);
        $this->assertStringNotContainsString('tabindex', $html);
        // Each role icon and navigation cue is present.
        $this->assertSame(4, substr_count($html, 'fa-arrow-right'));
        $this->assertStringContainsString('fa-user-graduate', $html);
        $this->assertStringContainsString('fa-chalkboard-user', $html);
        $this->assertStringContainsString('fa-user-shield', $html);
        $this->assertStringContainsString('fa-shield-halved', $html);
        // Every login target is preserved in the markup.
        foreach ($portals as $portal) {
            $this->assertStringContainsString($portal['loginurl'], $html);
        }
    }

    /**
     * The shared authentication footer renders the institutional support and
     * privacy links over the legal routes, and marks the nav landmark.
     *
     * @return void
     */
    public function test_auth_footer_renders_support_and_legal_links(): void {
        $html = local_ulms_auth_render_auth_footer([
            ['url' => '/sign-in/', 'label' => 'All portals'],
        ]);

        $this->assertStringContainsString('class="ulms-auth-footer"', $html);
        $this->assertStringContainsString('aria-label="Portal navigation"', $html);
        $this->assertStringContainsString('local/ulms_privacy/legal.php?page=privacy', $html);
        $this->assertStringContainsString('local/ulms_privacy/legal.php?page=cookie-policy', $html);
        $this->assertStringContainsString('ulms-auth-footer__sep', $html);
    }

    /**
     * The unified sign-in page must render exactly one primary heading and use
     * the shared portal grid helper.
     *
     * @return void
     */
    public function test_unified_sign_in_page_has_single_heading_and_grid(): void {
        $source = $this->get_source('local/ulms_auth/index.php');

        $this->assertSame(1, substr_count($source, "html_writer::tag('h1'"), 'Exactly one primary heading is allowed.');
        $this->assertStringContainsString('local_ulms_auth_render_portal_cards($portals', $source);
        $this->assertStringContainsString('local_ulms_auth_render_auth_footer()', $source);
        // The former oversized support card and duplicated security copy are gone.
        $this->assertStringNotContainsString('portalloginhelpdesc', $source);
        $this->assertStringNotContainsString('portalsecurityheading', $source);
        // Security headers are injected and the login layout is used.
        $this->assertStringContainsString('inject_http_security_headers', $source);
        $this->assertStringContainsString("set_pagelayout('login')", $source);
    }

    /**
     * The role-login form contract: POST to the portal URL, sesskey + login
     * token, a labelled current-password field with a visibility toggle, one
     * primary heading and a clear submit action.
     *
     * @return void
     */
    public function test_role_login_form_contract_is_preserved(): void {
        $source = $this->get_source('local/ulms_auth/role_login.php');

        // Submission target and method.
        $this->assertStringContainsString("'method' => 'post',", $source);
        $this->assertStringContainsString("'action' => \$url,", $source);
        $this->assertStringContainsString("'id' => 'ulms-role-login-form',", $source);

        // Hidden security fields.
        $this->assertStringContainsString("'name' => 'sesskey', 'value' => sesskey()", $source);
        $this->assertStringContainsString("'name' => 'logintoken', 'value' => \\core\\session\\manager::get_login_token()", $source);
        $this->assertStringContainsString('require_sesskey();', $source);

        // Credential field contract.
        $this->assertStringContainsString("'name' => 'username',", $source);
        $this->assertStringContainsString("'autocomplete' => 'username',", $source);
        $this->assertStringContainsString("'autocomplete' => 'current-password',", $source);
        $this->assertStringContainsString("'aria-controls' => 'password',", $source);
        $this->assertStringContainsString("'aria-pressed' => 'false',", $source);
        $this->assertStringContainsString("'id' => 'ulms-role-login-submit',", $source);
        $this->assertStringContainsString("'data-loading-text' =>", $source);

        // Exactly one primary heading; the footer is the shared component.
        $this->assertSame(1, substr_count($source, "html_writer::tag('h1'"));
        $this->assertStringContainsString('local_ulms_auth_render_auth_footer([', $source);

        // Authentication, redirect and remember-me semantics are untouched.
        $this->assertStringContainsString('complete_user_login($user);', $source);
        $this->assertStringContainsString('redirect_to_portal_dashboard($portalkey);', $source);
        $this->assertStringContainsString('set_moodle_cookie(', $source);
        $this->assertStringContainsString('authenticate_user_login(', $source);
    }

    /**
     * The copy emitted on the sign-in, recovery and activation pages must not
     * expose rate-limiting or internal security implementation detail.
     *
     * @return void
     */
    public function test_user_facing_copy_avoids_rate_limit_details(): void {
        $controllers = [
            'local/ulms_auth/index.php',
            'local/ulms_auth/role_login.php',
            'local/ulms_auth/password_reset.php',
            'local/ulms_auth/activate.php',
        ];

        foreach ($controllers as $controller) {
            $source = $this->get_source($controller);
            preg_match_all("/get_string\\(\\s*'([a-z0-9_]+)'\\s*,\\s*'local_ulms_auth'/i", $source, $matches);

            foreach (array_unique($matches[1]) as $key) {
                $text = get_string($key, 'local_ulms_auth');
                $this->assertStringNotContainsStringIgnoringCase(
                    'rate limit',
                    $text,
                    'User-facing string ' . $key . ' (in ' . $controller . ') must not expose rate-limiting detail.'
                );
                $this->assertStringNotContainsStringIgnoringCase(
                    'rate-limit',
                    $text,
                    'User-facing string ' . $key . ' (in ' . $controller . ') must not expose rate-limiting detail.'
                );
            }
        }
    }

    /**
     * The password-recovery request form must keep the honeypot, the sesskey
     * guard, the Moodle mform set-password step and the neutral success notice.
     *
     * @return void
     */
    public function test_password_recovery_contract_is_preserved(): void {
        $source = $this->get_source('local/ulms_auth/password_reset.php');

        $this->assertStringContainsString("\$honeypotname = 'organisation';", $source);
        $this->assertStringContainsString("'name' => \$honeypotname,", $source);
        $this->assertStringContainsString("'tabindex' => '-1',", $source);
        $this->assertStringContainsString('require_sesskey();', $source);
        // Moodle mform and token machinery are preserved.
        $this->assertStringContainsString('new \\login_set_password_form(', $source);
        $this->assertStringContainsString('local_ulms_auth_get_password_token_state(', $source);
        $this->assertStringContainsString('local_ulms_auth_complete_password_token(', $source);
        // Account-enumeration protection: one neutral notice on every outcome.
        $this->assertStringContainsString("get_string('passwordresetgenericnotice'", $source);
        // Single heading and shared footer.
        $this->assertSame(1, substr_count($source, "html_writer::tag('h1'"));
        $this->assertStringContainsString('local_ulms_auth_render_auth_footer()', $source);
        $this->assertStringContainsString("set_pagelayout('login')", $source);
    }

    /**
     * The activation surface must keep the Moodle mform, the token-state gate
     * and the shared layout.
     *
     * @return void
     */
    public function test_activation_contract_is_preserved(): void {
        $source = $this->get_source('local/ulms_auth/activate.php');

        $this->assertStringContainsString('new \\login_set_password_form(', $source);
        $this->assertStringContainsString('local_ulms_auth_get_password_token_state(', $source);
        $this->assertStringContainsString('local_ulms_auth_complete_password_token(', $source);
        $this->assertStringContainsString("get_string('activationtokeninvalid'", $source);
        $this->assertStringContainsString("get_string('activationtokenexpired'", $source);
        $this->assertSame(1, substr_count($source, "html_writer::tag('h1'"));
        $this->assertStringContainsString('local_ulms_auth_render_auth_footer()', $source);
    }

    /**
     * The HTTP 429 response must keep its status, Retry-After, no-cache and
     * termination contract, and now carry the institutional crest.
     *
     * @return void
     */
    public function test_rate_limit_429_contract_is_preserved(): void {
        $source = $this->get_source('local/ulms_auth/classes/local/service/login_rate_limit.php');

        $this->assertStringContainsString('@http_response_code(429);', $source);
        $this->assertStringContainsString("\$retryafter = max(1, \$retryafter);", $source);
        $this->assertStringContainsString("@header('Retry-After: ' . \$retryafter);", $source);
        $this->assertStringContainsString("@header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');", $source);
        $this->assertStringContainsString("@header('X-Content-Type-Options: nosniff');", $source);
        $this->assertStringContainsString("@header('X-Frame-Options: DENY');", $source);
        $this->assertStringContainsString("while (ob_get_level() > 0) {", $source);
        $this->assertStringContainsString('exit(1);', $source);
        // The support reference and security-event log are retained.
        $this->assertStringContainsString("'[ULMS-LOGIN-RL-429-' . \$ref", $source);
        $this->assertStringContainsString('Support Reference', $source);
        // The institutional crest replaced the initials tile.
        $this->assertStringContainsString('class="crest"', $source);
        $this->assertStringContainsString('theme/ulms_university/pix/logo-mini.svg', $source);
    }

    /**
     * The theme must declare a maintenance layout and ship the branded
     * maintenance template that pairs one crest with the LMS designation.
     *
     * @return void
     */
    public function test_branded_maintenance_surface_is_present(): void {
        $config = $this->get_source('theme/ulms_university/config.php');
        $this->assertStringContainsString("'maintenance' =>", $config);
        $this->assertStringContainsString("'file' => 'maintenance.php'", $config);

        $layout = $this->get_source('theme/ulms_university/layout/maintenance.php');
        $this->assertStringContainsString("theme_ulms_university/maintenance", $layout);

        $template = $this->get_source('theme/ulms_university/templates/maintenance.mustache');
        $this->assertStringContainsString('ulms-maintenance', $template);
        $this->assertStringContainsString('lmsdesignation, theme_ulms_university', $template);
        $this->assertSame(1, substr_count($template, 'ulms-maintenance__crest'));
        $this->assertStringContainsString('{{{ output.main_content }}}', $template);

        $scss = $this->get_source('theme/ulms_university/scss/preset/default.scss');
        $this->assertStringContainsString('.ulms-maintenance__card', $scss);
    }

    /**
     * The login shell must render exactly one crest, the university name and
     * the LMS designation, and own the layout exactly once.
     *
     * @return void
     */
    public function test_login_shell_renders_single_crest_and_owns_layout(): void {
        $template = $this->get_source('theme/ulms_university/templates/login.mustache');

        $this->assertSame(1, substr_count($template, 'ulms-auth-brand__crest'), 'Exactly one crest is allowed.');
        $this->assertSame(1, substr_count($template, '{{{ output.main_content }}}'), 'The shell must own the layout once.');
        $this->assertStringContainsString('{{sitefullname}}', $template);
        $this->assertStringContainsString('lmsdesignation, theme_ulms_university', $template);
        // The crest uses the circular seal (output.image_url); the wide banner
        // crop is deliberately not used.
        $this->assertStringContainsString('src="{{output.image_url}}"', $template);
    }

    /**
     * No authentication surface may hardcode duplicate element ids: the login
     * shell emits each structural id exactly once.
     *
     * @return void
     */
    public function test_login_shell_structural_ids_are_unique(): void {
        $template = $this->get_source('theme/ulms_university/templates/login.mustache');

        foreach (['id="page"', 'id="page-content"', 'id="region-main"', 'id="region-main-box"', 'id="page-wrapper"'] as $id) {
            $this->assertSame(
                1,
                substr_count($template, $id),
                'Duplicate structural id detected: ' . $id
            );
        }
    }
}
