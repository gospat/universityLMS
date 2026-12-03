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

require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

if (method_exists(\theme_ulms_university\output\core_renderer::class, 'inject_http_security_headers')) {
    \theme_ulms_university\output\core_renderer::inject_http_security_headers();
}

global $OUTPUT, $PAGE;

$service = new \local_ulms_auth\local\service\landing_page_service();
$service->maybe_redirect_legacy_request('public.landing');
if (isloggedin() && !isguestuser()) {
    $service->redirect_to_current_user_dashboard(
        get_string('alreadyauthenticatedredirect', 'local_ulms_auth'),
        \core\output\notification::NOTIFY_INFO,
        302
    );
}

$PAGE->set_context(\context_system::instance());
$PAGE->set_url($service->get_public_portal_landing_url());
$PAGE->set_pagelayout('login');
$PAGE->set_title(get_string('portallandingtitle', 'local_ulms_auth'));
$PAGE->set_heading(get_string('portallandingtitle', 'local_ulms_auth'));
$PAGE->add_body_class('ulms-role-login-page');
$PAGE->add_body_class('ulms-role-landing-page');
local_ulms_auth_require_shared_ui($PAGE);
if (function_exists('local_ulms_privacy_extend_navigation')) {
    local_ulms_privacy_extend_navigation(null);
}

$portals = $service->get_portal_cards();

if (function_exists('local_ulms_dashboard_emit_x_render_time')) {
    local_ulms_dashboard_emit_x_render_time();
}
echo $OUTPUT->header();
// Spec §3: one primary heading, one concise introduction, then the balanced
// two-by-two portal grid. The former oversized "Sign-in support" card and its
// duplicated security copy were removed; institutional support and privacy
// links now live in the compact authentication footer (§4).
echo html_writer::start_div('ulms-auth-card ulms-auth-card--wide');
echo html_writer::start_div('ulms-auth-card__header');
echo html_writer::tag('h1', get_string('portallandingtitle', 'local_ulms_auth'), ['class' => 'ulms-auth-card__title']);
echo html_writer::tag('p', get_string('portallandingdesc', 'local_ulms_auth'), ['class' => 'ulms-auth-card__intro']);
echo html_writer::end_div();
echo local_ulms_auth_render_portal_cards($portals, 'h2');
echo local_ulms_auth_render_auth_footer();
echo html_writer::end_div();
echo $OUTPUT->footer();
