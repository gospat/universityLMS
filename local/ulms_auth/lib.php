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

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/login/lib.php');
require_once($CFG->dirroot . '/user/lib.php');
require_once($CFG->dirroot . '/local/ulms_mail/lib.php');

/**
 * Returns the ULMS password reset URL.
 *
 * @param string|null $portalkey
 * @return moodle_url
 */
function local_ulms_auth_get_password_reset_url(?string $portalkey = null): moodle_url {
    $routingservice = new \local_ulms_auth\local\service\landing_page_service();

    return match ($portalkey) {
        'student' => $routingservice->get_url_for_route('student.passwordreset'),
        'lecturer' => $routingservice->get_url_for_route('lecturer.passwordreset'),
        'administrator' => $routingservice->get_url_for_route('management.passwordreset'),
        'superadmin' => $routingservice->get_url_for_route('superadmin.passwordreset'),
        default => $routingservice->get_url_for_route('public.passwordreset'),
    };
}

/**
 * Returns the clean ULMS activation URL.
 *
 * @param string|null $token
 * @return moodle_url
 */
function local_ulms_auth_get_activation_url(?string $token = null): moodle_url {
    $routingservice = new \local_ulms_auth\local\service\landing_page_service();
    $params = [];
    if ($token !== null && $token !== '') {
        $params['token'] = $token;
    }

    return $routingservice->get_url_for_route('public.activate', $params);
}

/**
 * Returns the clean unified sign-in URL.
 *
 * @return moodle_url
 */
function local_ulms_auth_get_unified_sign_in_url(): moodle_url {
    $routingservice = new \local_ulms_auth\local\service\landing_page_service();
    return $routingservice->get_url_for_route('public.landing');
}

/**
 * Returns the clean ULMS password reset URL with an optional token.
 *
 * @param string|null $portalkey
 * @param string|null $token
 * @return moodle_url
 */
function local_ulms_auth_get_password_reset_token_url(?string $portalkey = null, ?string $token = null): moodle_url {
    $url = local_ulms_auth_get_password_reset_url($portalkey);
    if ($token !== null && $token !== '') {
        $url->param('token', $token);
    }

    return $url;
}

/**
 * Returns a resettable active user for the supplied identifier.
 *
 * @param string $identifier
 * @return stdClass|null
 */
function local_ulms_auth_find_resettable_user(string $identifier): ?stdClass {
    global $CFG, $DB;

    $identifier = trim($identifier);
    if ($identifier === '') {
        return null;
    }

    if (str_contains($identifier, '@')) {
        $sql = "SELECT *
                  FROM {user}
                 WHERE " . $DB->sql_equal('email', ':email1', false, true) . "
                   AND id IN (SELECT id
                                FROM {user}
                               WHERE mnethostid = :mnethostid
                                 AND deleted = 0
                                 AND suspended = 0
                                 AND " . $DB->sql_equal('email', ':email2', false, false) . ")";
        $params = [
            'email1' => $identifier,
            'email2' => $identifier,
            'mnethostid' => $CFG->mnet_localhost_id,
        ];
        $user = $DB->get_record_sql($sql, $params, IGNORE_MULTIPLE);
    } else {
        $username = core_text::strtolower($identifier);
        $user = $DB->get_record('user', [
            'username' => $username,
            'mnethostid' => $CFG->mnet_localhost_id,
            'deleted' => 0,
            'suspended' => 0,
        ]);
    }

    if (!$user || empty($user->confirmed)) {
        return null;
    }

    $systemcontext = \context::instance_by_id(\context_system::instance()->id);
    $userauth = get_auth_plugin($user->auth);
    if (
        !$userauth->can_reset_password()
        || !is_enabled_auth($user->auth)
        || !has_capability('moodle/user:changeownpassword', $systemcontext, $user->id)
        || $user->auth === 'nologin'
        || isguestuser($user)
        || trim((string)$user->email) === ''
    ) {
        return null;
    }

    return $user;
}

/**
 * Invalidates old password tokens and issues a fresh one.
 *
 * @param stdClass $user
 * @return stdClass|null
 */
function local_ulms_auth_issue_password_token(stdClass $user): ?stdClass {
    global $DB;

    $resettableuser = local_ulms_auth_find_resettable_user((string)$user->username);
    if (!$resettableuser) {
        return null;
    }

    $DB->delete_records('user_password_resets', ['userid' => $resettableuser->id]);
    return (object)core_login_generate_password_reset($resettableuser);
}

/**
 * Returns token validation state for activation/reset completion.
 *
 * @param string $token
 * @return array{status:string,user:?stdClass,pwresettime:int}
 */
function local_ulms_auth_get_password_token_state(string $token): array {
    global $DB, $CFG;

    $pwresettime = isset($CFG->pwresettime) ? (int)$CFG->pwresettime : 1800;
    $sql = "SELECT u.*, upr.token, upr.timerequested, upr.id AS tokenid
              FROM {user} u
              JOIN {user_password_resets} upr ON upr.userid = u.id
             WHERE upr.token = ?";
    $user = $DB->get_record_sql($sql, [$token]);

    if (empty($user) || ($user->timerequested < (time() - $pwresettime - DAYSECS))) {
        return ['status' => 'invalid', 'user' => null, 'pwresettime' => $pwresettime];
    }

    if ($user->timerequested < (time() - $pwresettime)) {
        return ['status' => 'expired', 'user' => $user, 'pwresettime' => $pwresettime];
    }

    if ($user->auth === 'nologin' || !is_enabled_auth($user->auth) || isguestuser($user)) {
        return ['status' => 'invalid', 'user' => null, 'pwresettime' => $pwresettime];
    }

    return ['status' => 'valid', 'user' => $user, 'pwresettime' => $pwresettime];
}

/**
 * Completes a password token flow and signs the user in.
 *
 * @param stdClass $user
 * @param string $password
 * @param bool $logoutothersessions
 * @param bool $completelogin
 * @return stdClass
 */
function local_ulms_auth_complete_password_token(
    stdClass $user,
    string $password,
    bool $logoutothersessions = true,
    bool $completelogin = true
): stdClass {
    global $DB, $CFG, $SESSION;

    $DB->delete_records('user_password_resets', ['id' => $user->tokenid]);
    $userauth = get_auth_plugin($user->auth);
    if (!$userauth->user_update_password($user, $password)) {
        throw new moodle_exception('errorpasswordupdate', 'auth');
    }

    user_add_password_history($user->id, $password);
    if (!empty($CFG->passwordchangelogout) || $logoutothersessions) {
        \core\session\manager::destroy_user_sessions($user->id, session_id());
    }

    login_unlock_account($user);
    unset_user_preference('auth_forcepasswordchange', $user);
    unset_user_preference('create_password', $user);

    if (!empty($user->lang)) {
        unset($SESSION->lang);
    }

    if ($completelogin) {
        complete_user_login($user);
        \core\session\manager::apply_concurrent_login_limit($user->id, session_id());
    }

    return $user;
}

/**
 * Sends an authentication email through the configured ULMS transport.
 *
 * @param stdClass $user
 * @param string $subject
 * @param string $messagetext
 * @param string $messagehtml
 * @param string $idempotencykey
 * @return bool
 */
function local_ulms_auth_send_transactional_email(
    stdClass $user,
    string $subject,
    string $messagetext,
    string $messagehtml,
    string $idempotencykey
): bool {
    global $CFG;

    $replyto = !empty($CFG->ulmsreplyto) ? (string)$CFG->ulmsreplyto : (string)($CFG->supportemail ?? '');
    $replytoname = !empty($CFG->supportname) ? (string)$CFG->supportname : format_string(get_site()->shortname);

    if (($CFG->ulmsmailtransport ?? 'moodle') === 'resend' && class_exists(\local_ulms_mail\local\service\resend_mail_service::class)) {
        $mailservice = new \local_ulms_mail\local\service\resend_mail_service();
        $result = $mailservice->send_transactional_email([
            'to' => [[
                'email' => (string)$user->email,
                'name' => fullname($user),
            ]],
            'subject' => $subject,
            'text' => $messagetext,
            'html' => $messagehtml,
            'replyto' => $replyto !== '' ? [[
                'email' => $replyto,
                'name' => $replytoname,
            ]] : [],
            'idempotencykey' => $idempotencykey,
        ]);

        return !empty($result['success']);
    }

    if (($CFG->ulmsmailtransport ?? 'moodle') === 'resend') {
        return false;
    }

    $sender = core_user::get_support_user();
    if (!empty($CFG->supportname)) {
        $sender->firstname = (string)$CFG->supportname;
        $sender->lastname = '';
    }

    return email_to_user($user, $sender, $subject, $messagetext, $messagehtml, '', '', true, $replyto, $replytoname);
}

/**
 * Returns the shared branding values used by every ULMS branded email.
 *
 * The logo prefers the administrator-configured site logo and falls back to the
 * theme's own hosted PNG. A static, publicly served PNG is deliberately used as
 * the fallback because it cannot expire, cannot require a session and is
 * supported by every mail client, including those that reject SVG.
 *
 * @return array{brandname:string,logourl:string,siteurl:string,support:string,footer:string}
 */
function local_ulms_auth_get_email_branding(): array {
    global $CFG;

    $site = get_site();
    $brandname = format_string($site->fullname);

    $logourl = '';
    if (isset($GLOBALS['OUTPUT']) && is_object($GLOBALS['OUTPUT'])
            && method_exists($GLOBALS['OUTPUT'], 'get_logo_url')) {
        // get_logo_url($maxwidth, $maxheight): the second argument is a pixel
        // height, not a boolean, so request the retina-density variant that is
        // designed to be displayed at 100px.
        $logo = $GLOBALS['OUTPUT']->get_logo_url(null, 200);
        if ($logo instanceof moodle_url) {
            $logourl = $logo->out(false);
        }
    }
    if ($logourl === '') {
        $logourl = $CFG->wwwroot . '/theme/ulms_university/pix/logo.png';
    }

    $supportname = !empty($CFG->supportname) ? (string)$CFG->supportname : $brandname;
    $supportemail = !empty($CFG->supportemail)
        ? (string)$CFG->supportemail
        : (string)($CFG->ulmsreplyto ?? '');

    return [
        'brandname' => $brandname,
        'logourl' => $logourl,
        'siteurl' => (new moodle_url('/'))->out(false),
        'support' => $supportemail !== ''
            ? get_string('emailtemplatesupport', 'local_ulms_auth', (object)[
                'supportname' => $supportname,
                'supportemail' => $supportemail,
            ])
            : get_string('emailtemplatesupportfallback', 'local_ulms_auth', $supportname),
        'footer' => get_string('emailtemplatefooter', 'local_ulms_auth', $brandname),
    ];
}

/**
 * Renders a ULMS branded email by merging caller content with shared branding.
 *
 * @param array $content Content recognised by email_template_service::render_html().
 * @return string Complete HTML document, ready for the mail transport.
 */
function local_ulms_auth_render_branded_email(array $content): string {
    $service = new \local_ulms_auth\local\service\email_template_service();

    return $service->render_html(array_merge(local_ulms_auth_get_email_branding(), $content));
}

/**
 * Sends a dedicated password reset email using the clean ULMS reset route.
 *
 * @param stdClass $user
 * @param stdClass $resetrecord
 * @return bool
 */
function local_ulms_auth_send_password_reset_email(stdClass $user, stdClass $resetrecord): bool {
    global $CFG;

    $site = get_site();
    $sitename = format_string($site->fullname);
    $resetminutes = isset($CFG->pwresettime) ? (int)floor($CFG->pwresettime / MINSECS) : 30;
    $resetlink = local_ulms_auth_get_password_reset_token_url(null, $resetrecord->token)->out(false);
    $signinurl = local_ulms_auth_get_unified_sign_in_url()->out(false);
    $expirynote = get_string('emailvalueexpiry', 'local_ulms_auth', $resetminutes);
    $intro = get_string('passwordresetemailintro', 'local_ulms_auth', (object)['sitename' => $sitename]);

    $data = (object)[
        'firstname' => fullname($user),
        'username' => $user->username,
        'resetlink' => $resetlink,
        'signinurl' => $signinurl,
        'sitename' => $sitename,
        'supportsignature' => generate_email_signoff(),
        'resetminutes' => $resetminutes,
        'expirynote' => $expirynote,
    ];

    $subject = get_string('passwordresetemailsubject', 'local_ulms_auth', $sitename);
    $messagetext = get_string('passwordresetemailbody', 'local_ulms_auth', $data);
    $messagehtml = local_ulms_auth_render_branded_email([
        'preheader' => $intro,
        'heading' => get_string('passwordresetcompleteheading', 'local_ulms_auth'),
        'intro' => $intro,
        'details' => [
            [
                'label' => get_string('emaillabelusername', 'local_ulms_auth'),
                'value' => $user->username,
                'emphasis' => true,
            ],
            [
                'label' => get_string('emaillabellinkexpiry', 'local_ulms_auth'),
                'value' => $expirynote,
            ],
        ],
        'cta' => [
            'label' => get_string('passwordresetemailcta', 'local_ulms_auth'),
            'url' => $resetlink,
        ],
        'fallback' => get_string('emailtemplatebuttonfallback', 'local_ulms_auth'),
        'notice' => get_string('passwordresetemailsecurity', 'local_ulms_auth') . "\n\n"
            . get_string('passwordresetemailrenew', 'local_ulms_auth'),
    ]);

    return local_ulms_auth_send_transactional_email(
        $user,
        $subject,
        $messagetext,
        $messagehtml,
        sha1('ulms_password_reset|' . $user->id . '|' . $resetrecord->token)
    );
}

/**
 * Redacts secrets from a structured security-event payload.
 *
 * Two passes are applied so that a credential cannot leak through either route: any
 * entry whose key resembles a credential is replaced outright, then every remaining
 * string has known secret values (environment secrets and the configured database and
 * SMTP passwords) removed. The second pass matters because an exception message is free
 * text and could embed a secret that was never a named array key.
 *
 * @param array $data Payload destined for the log.
 * @return array Scrubbed payload.
 */
function local_ulms_auth_scrub_log_data(array $data): array {
    if (class_exists(\local_ulms_auth\local\error\ulms_safe_error_handler::class)) {
        \local_ulms_auth\local\error\ulms_safe_error_handler::scrub_secrets($data);
    }
    return local_ulms_auth_scrub_log_values($data);
}

/**
 * Recursively removes known secret values from a value destined for the logs.
 *
 * @param mixed $value Value to scrub.
 * @return mixed Scrubbed value.
 */
function local_ulms_auth_scrub_log_values(mixed $value): mixed {
    if (is_array($value)) {
        $scrubbed = [];
        foreach ($value as $key => $item) {
            $scrubbed[$key] = local_ulms_auth_scrub_log_values($item);
        }
        return $scrubbed;
    }
    if (is_string($value) && class_exists(\local_ulms_auth\local\error\ulms_safe_error_handler::class)) {
        return \local_ulms_auth\local\error\ulms_safe_error_handler::scrub_string_secrets($value);
    }
    return $value;
}

/**
 * Logs a structured security event for developer investigation.
 *
 * The payload is always scrubbed (see local_ulms_auth_scrub_log_data()) so callers can
 * safely pass raw exception messages without a credential reaching the log file.
 *
 * @param string $event
 * @param array $data
 * @return void
 */
function local_ulms_auth_log_security_event(string $event, array $data = []): void {
    global $USER;

    $payload = [
        'event' => $event,
        'userid' => isset($USER->id) ? (int)$USER->id : 0,
        'ip' => getremoteaddr(),
        'url' => qualified_me(),
        'data' => local_ulms_auth_scrub_log_data($data),
    ];

    error_log('[ULMS_SECURITY] ' . json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

/**
 * Returns whether a submitted login token matches the current session token.
 *
 * Reads the session login token without consuming it, so core's own validation later
 * inside authenticate_user_login() still succeeds. This is used only to classify a
 * failed attempt as a non-credential outcome (invalid or expired token) instead of a
 * wrong password, so token expiry never consumes a user's attempt budget.
 *
 * @param string $token Submitted login token.
 * @return bool
 */
function local_ulms_auth_login_token_is_valid(string $token): bool {
    global $CFG;

    if (!empty($CFG->disablelogintoken) || !empty($CFG->alternateloginurl)) {
        // Core skips login-token validation in these configurations.
        return true;
    }
    if ($token === '') {
        return false;
    }

    try {
        $current = \core\session\manager::get_login_token();
    } catch (\Throwable $exception) {
        // Never block a login because the classification helper could not run.
        return true;
    }

    return is_string($current) && $current !== '' && hash_equals($current, $token);
}

/**
 * Returns whether the current password reset request should be allowed.
 *
 * @param string $identifier
 * @return bool
 */
function local_ulms_auth_allow_password_reset_request(string $identifier): bool {
    $cache = cache::make('local_ulms_auth', 'password_reset_requests');
    $window = (int)(get_config('local_ulms_auth', 'passwordresetwindow') ?: 900);
    $limit = (int)(get_config('local_ulms_auth', 'passwordresetlimit') ?: 5);
    $now = time();
    $ip = (string)getremoteaddr();
    $normalisedidentifier = core_text::strtolower(trim($identifier));
    $keys = [
        'ip_' . sha1($ip),
        'identifier_' . sha1($normalisedidentifier),
    ];

    foreach ($keys as $key) {
        $timestamps = $cache->get($key);
        if (!is_array($timestamps)) {
            $timestamps = [];
        }

        $timestamps = array_values(array_filter($timestamps, static function(int $timestamp) use ($now, $window): bool {
            return ($now - $timestamp) < $window;
        }));

        if (count($timestamps) >= $limit) {
            $cache->set($key, $timestamps);
            return false;
        }
    }

    foreach ($keys as $key) {
        $timestamps = $cache->get($key);
        if (!is_array($timestamps)) {
            $timestamps = [];
        }

        $timestamps = array_values(array_filter($timestamps, static function(int $timestamp) use ($now, $window): bool {
            return ($now - $timestamp) < $window;
        }));
        $timestamps[] = $now;
        $cache->set($key, $timestamps);
    }

    return true;
}

/**
 * Splits a password reset identifier into username/email fields.
 *
 * @param string $identifier
 * @return array{0:string,1:string}
 */
function local_ulms_auth_resolve_password_reset_identifier(string $identifier): array {
    $identifier = trim($identifier);

    if (str_contains($identifier, '@')) {
        return ['', $identifier];
    }

    return [$identifier, ''];
}

/**
 * Returns the remembered username from the Moodle cookie when enabled.
 *
 * @return string
 */
function local_ulms_auth_get_saved_username(): string {
    if (!local_ulms_auth_should_offer_remember_username()) {
        return '';
    }

    return trim((string)get_moodle_cookie());
}

/**
 * Returns whether the installation permits remembered usernames.
 *
 * @return bool
 */
function local_ulms_auth_should_offer_remember_username(): bool {
    global $CFG;

    return !empty($CFG->rememberusername);
}

/**
 * Returns whether the remember-username control should start checked.
 *
 * @param bool|null $submittedvalue
 * @return bool
 */
function local_ulms_auth_should_remember_username_by_default(?bool $submittedvalue = null): bool {
    if (!local_ulms_auth_should_offer_remember_username()) {
        return false;
    }

    if ($submittedvalue !== null) {
        return $submittedvalue;
    }

    return local_ulms_auth_get_saved_username() !== '';
}

/**
 * Returns the role icon class for a portal key.
 *
 * Icons are derived from the portal key so the portal-selection grid stays a
 * presentation concern; get_portal_cards() keeps its published contract
 * (key/title/description/eyebrow/audiencesummary/loginurl).
 *
 * @param string $portalkey
 * @return string
 */
function local_ulms_auth_get_portal_icon(string $portalkey): string {
    return [
        'student' => 'fa-user-graduate',
        'lecturer' => 'fa-chalkboard-user',
        'administrator' => 'fa-user-shield',
        'superadmin' => 'fa-shield-halved',
    ][$portalkey] ?? 'fa-user';
}

/**
 * Renders the portal-selection grid.
 *
 * Each tile is one <a> element that wraps its own role icon, title, description
 * and navigation cue, so the entire tile is keyboard accessible and clickable
 * with no nested interactive controls.
 *
 * @param array<int, array<string, mixed>> $portals
 * @param string $headingtag
 * @return string
 */
function local_ulms_auth_render_portal_cards(array $portals, string $headingtag = 'h2'): string {
    $items = '';

    foreach ($portals as $portal) {
        $body = html_writer::tag($headingtag, format_string((string)$portal['title']), [
            'class' => 'ulms-portal-tile__name',
        ]);
        $body .= html_writer::tag('p', format_string((string)$portal['description']), [
            'class' => 'ulms-portal-tile__desc',
        ]);

        $tile = html_writer::div(
            html_writer::span('', 'icon fa ' . local_ulms_auth_get_portal_icon((string)$portal['key']), ['aria-hidden' => 'true']),
            'ulms-portal-tile__icon'
        );
        $tile .= html_writer::div($body, 'ulms-portal-tile__body');
        $tile .= html_writer::div(
            html_writer::span('', 'icon fa fa-arrow-right', ['aria-hidden' => 'true']) .
            html_writer::tag('span', get_string('portaltilecta', 'local_ulms_auth')),
            'ulms-portal-tile__cue'
        );

        $items .= html_writer::tag(
            'li',
            html_writer::link((string)$portal['loginurl'], $tile, ['class' => 'ulms-portal-tile']),
            ['class' => 'ulms-portal-grid__item']
        );
    }

    return html_writer::tag('ul', $items, ['class' => 'ulms-portal-grid']);
}

/**
 * Renders the compact institutional authentication footer.
 *
 * @param array<int, array{url: string|\moodle_url, label: string}> $links
 * @return string
 */
function local_ulms_auth_render_auth_footer(array $links = []): string {
    global $CFG;

    $parts = [];

    $nav = '';
    foreach ($links as $link) {
        $nav .= html_writer::link($link['url'], $link['label'], ['class' => 'ulms-auth-footer__link']);
    }
    if ($nav !== '') {
        $parts[] = html_writer::tag('nav', $nav, [
            'class' => 'ulms-auth-footer__nav',
            'aria-label' => get_string('authfooterlinkslabel', 'local_ulms_auth'),
        ]);
    }

    $supportemail = trim((string)($CFG->supportemail ?? ''));
    if ($supportemail !== '') {
        $parts[] = html_writer::tag('p', get_string('authfooterhelp', 'local_ulms_auth') . ' ' . html_writer::link(
            'mailto:' . $supportemail,
            $supportemail,
            ['class' => 'ulms-auth-footer__link']
        ), ['class' => 'ulms-auth-footer__support']);
    }

    $parts[] = html_writer::tag('p',
        html_writer::link(
            new moodle_url('/local/ulms_privacy/legal.php', ['page' => 'privacy']),
            get_string('authfooterprivacy', 'local_ulms_auth'),
            ['class' => 'ulms-auth-footer__link']
        ) .
        html_writer::span('·', 'ulms-auth-footer__sep', ['aria-hidden' => 'true']) .
        html_writer::link(
            new moodle_url('/local/ulms_privacy/legal.php', ['page' => 'cookie-policy']),
            get_string('authfootercookie', 'local_ulms_auth'),
            ['class' => 'ulms-auth-footer__link']
        ),
        ['class' => 'ulms-auth-footer__legal']
    );

    return html_writer::tag('footer', implode('', $parts), ['class' => 'ulms-auth-footer']);
}

/**
 * Loads shared ULMS auth UI assets.
 *
 * @param moodle_page $page
 * @return void
 */
function local_ulms_auth_require_shared_ui(moodle_page $page): void {
    $page->requires->css('/local/ulms_auth/auth-ui.css');
}

/**
 * Finds a local login user by username or email for UX messaging.
 *
 * @param string $identifier
 * @return stdClass|null
 */
function local_ulms_auth_find_login_user(string $identifier): ?stdClass {
    global $CFG, $DB;

    $identifier = trim($identifier);
    if ($identifier === '') {
        return null;
    }

    if (str_contains($identifier, '@')) {
        $sql = "SELECT *
                  FROM {user}
                 WHERE mnethostid = :mnethostid
                   AND deleted = 0
                   AND " . $DB->sql_equal('email', ':email', false, false);
        $user = $DB->get_record_sql($sql, [
            'mnethostid' => $CFG->mnet_localhost_id,
            'email' => $identifier,
        ], IGNORE_MULTIPLE);
    } else {
        $user = $DB->get_record('user', [
            'username' => trim(core_text::strtolower($identifier)),
            'mnethostid' => $CFG->mnet_localhost_id,
            'deleted' => 0,
        ]);
    }

    return $user ?: null;
}

/**
 * Returns whether the matched account still requires activation.
 *
 * @param string $identifier
 * @return bool
 */
function local_ulms_auth_user_requires_activation(string $identifier): bool {
    $user = local_ulms_auth_find_login_user($identifier);
    if (!$user) {
        return false;
    }

    if (empty($user->confirmed)) {
        return true;
    }

    return !empty(get_user_preferences('create_password', 0, $user))
        || !empty(get_user_preferences('auth_forcepasswordchange', 0, $user));
}

/**
 * Returns a safe login error message for the supplied auth outcome.
 *
 * @param string $identifier
 * @param int $errorcode
 * @param stdClass|null $user
 * @return string
 */
function local_ulms_auth_get_login_error_message(string $identifier, int $errorcode, ?stdClass $user = null): string {
    if ($user && empty($user->confirmed)) {
        return get_string('portalloginactivationrequired', 'local_ulms_auth');
    }

    if ($user && (!empty($user->suspended) || ($user->auth ?? '') === 'nologin')) {
        return get_string('portalloginsuspended', 'local_ulms_auth');
    }

    if ($errorcode === AUTH_LOGIN_SUSPENDED) {
        return get_string('portalloginsuspended', 'local_ulms_auth');
    }

    if (local_ulms_auth_user_requires_activation($identifier)) {
        return get_string('portalloginactivationrequired', 'local_ulms_auth');
    }

    return get_string('portallogininvalid', 'local_ulms_auth');
}

/**
 * Adds shared password-visibility behavior for ULMS auth forms.
 *
 * @param moodle_page $page
 * @param string $fieldid
 * @param string $toggleid
 * @param string $statusid
 * @return void
 */
function local_ulms_auth_require_password_toggle(moodle_page $page, string $fieldid, string $toggleid, string $statusid): void {
    local_ulms_auth_require_shared_ui($page);

    $showlabel = json_encode(get_string('portalshowpassword', 'local_ulms_auth'));
    $hidelabel = json_encode(get_string('portalhidepassword', 'local_ulms_auth'));
    $fieldidjson = json_encode($fieldid);
    $toggleidjson = json_encode($toggleid);
    $statusidjson = json_encode($statusid);

    $page->requires->js_init_code(<<<JS
(function() {
    var field = document.getElementById({$fieldidjson});
    var toggle = document.getElementById({$toggleidjson});
    var status = document.getElementById({$statusidjson});
    var showLabel = {$showlabel};
    var hideLabel = {$hidelabel};

    if (!field || !toggle) {
        return;
    }

    var updateState = function() {
        var visible = field.getAttribute('type') === 'text';
        var label = visible ? hideLabel : showLabel;
        var labelNode = toggle.querySelector('[data-role="label"]');
        var iconNode = toggle.querySelector('[data-role="icon"]');

        toggle.setAttribute('aria-label', label);
        toggle.setAttribute('title', label);
        toggle.setAttribute('aria-pressed', visible ? 'true' : 'false');
        toggle.classList.toggle('is-visible', visible);

        if (labelNode) {
            labelNode.textContent = label;
        }

        if (iconNode) {
            iconNode.classList.toggle('fa-eye', !visible);
            iconNode.classList.toggle('fa-eye-slash', visible);
        }

        if (status) {
            status.textContent = label;
        }
    };

    toggle.addEventListener('click', function(event) {
        event.preventDefault();
        field.setAttribute('type', field.getAttribute('type') === 'password' ? 'text' : 'password');
        updateState();
        field.focus({preventScroll: true});
    });

    updateState();
})();
JS
    );
}

/**
 * Adds independent visibility toggles and live feedback to Moodle's reset form.
 *
 * The core toggle module keeps a single active field ID, so initializing it for
 * both password fields causes its document handlers to act on the same input.
 * This page-scoped initializer gives each field its own visibility control.
 *
 * @param moodle_page $page
 * @return void
 */
function local_ulms_auth_require_password_reset_controls(moodle_page $page): void {
    global $CFG;

    $fields = json_encode([
        'password' => 'id_password',
        'confirmation' => 'id_password2',
    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);

    $policy = json_encode([
        'enabled' => !empty($CFG->passwordpolicy),
        'minimumlength' => max(0, (int)($CFG->minpasswordlength ?? 0)),
        'digits' => max(0, (int)($CFG->minpassworddigits ?? 0)),
        'lowercase' => max(0, (int)($CFG->minpasswordlower ?? 0)),
        'uppercase' => max(0, (int)($CFG->minpasswordupper ?? 0)),
        'special' => max(0, (int)($CFG->minpasswordnonalphanum ?? 0)),
    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);

    $strings = json_encode([
        'show' => get_string('portalshowpassword', 'local_ulms_auth'),
        'hide' => get_string('portalhidepassword', 'local_ulms_auth'),
        'feedbackheading' => get_string('passwordresetfeedbackheading', 'local_ulms_auth'),
        'matchheading' => get_string('passwordresetmatchheading', 'local_ulms_auth'),
        'matchempty' => get_string('passwordresetmatchempty', 'local_ulms_auth'),
        'matchsuccess' => get_string('passwordresetmatchsuccess', 'local_ulms_auth'),
        'matchfailure' => get_string('passwordresetmatchfailure', 'local_ulms_auth'),
        'met' => get_string('passwordresetrequirementmet', 'local_ulms_auth'),
        'unmet' => get_string('passwordresetrequirementunmet', 'local_ulms_auth'),
        'servercheck' => get_string('passwordresetservercheck', 'local_ulms_auth'),
        'length' => get_string('informminpasswordlength', 'auth', (int)($CFG->minpasswordlength ?? 0)),
        'digits' => get_string('informminpassworddigits', 'auth', (int)($CFG->minpassworddigits ?? 0)),
        'lowercase' => get_string('informminpasswordlower', 'auth', (int)($CFG->minpasswordlower ?? 0)),
        'uppercase' => get_string('informminpasswordupper', 'auth', (int)($CFG->minpasswordupper ?? 0)),
        'special' => get_string('informminpasswordnonalphanum', 'auth', (int)($CFG->minpasswordnonalphanum ?? 0)),
        'policyoff' => get_string('passwordresetpolicyoff', 'local_ulms_auth'),
    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);

    $page->requires->js_init_code(<<<JS
(function() {
    var fields = {$fields};
    var policy = {$policy};
    var strings = {$strings};

    var initialise = function() {
        var password = document.getElementById(fields.password);
        var confirmation = document.getElementById(fields.confirmation);
        if (!password || !confirmation) {
            return;
        }

        var addToggle = function(input) {
            if (input.parentNode.classList.contains('ulms-password-reset__input-wrap')) {
                return;
            }

            var wrapper = document.createElement('div');
            wrapper.className = 'ulms-password-reset__input-wrap';
            input.parentNode.insertBefore(wrapper, input);
            wrapper.appendChild(input);

            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-light ulms-password-reset__toggle';
            button.setAttribute('aria-controls', input.id);
            button.setAttribute('aria-pressed', 'false');
            button.setAttribute('aria-label', strings.show);
            button.title = strings.show;

            var icon = document.createElement('span');
            icon.className = 'fa fa-eye';
            icon.setAttribute('aria-hidden', 'true');
            button.appendChild(icon);
            wrapper.appendChild(button);

            button.addEventListener('click', function() {
                var visible = input.type === 'password';
                input.type = visible ? 'text' : 'password';
                button.setAttribute('aria-pressed', visible ? 'true' : 'false');
                button.setAttribute('aria-label', visible ? strings.hide : strings.show);
                button.title = visible ? strings.hide : strings.show;
                icon.className = visible ? 'fa fa-eye-slash' : 'fa fa-eye';
                input.focus();
            });
        };

        addToggle(password);
        addToggle(confirmation);

        var feedback = document.createElement('section');
        feedback.className = 'ulms-password-reset__feedback';
        feedback.setAttribute('aria-labelledby', 'ulms-password-reset-feedback-heading');

        var heading = document.createElement('h3');
        heading.id = 'ulms-password-reset-feedback-heading';
        heading.textContent = strings.feedbackheading;
        feedback.appendChild(heading);

        var checklist = document.createElement('ul');
        checklist.className = 'ulms-password-reset__requirements';
        feedback.appendChild(checklist);

        var ruleDefinitions = [
            ['minimumlength', strings.length, function(value) {
                return Array.from(value).length >= policy.minimumlength;
            }],
            ['digits', strings.digits, function(value) {
                return countMatches(value, /\p{Nd}/u) >= policy.digits;
            }],
            ['lowercase', strings.lowercase, function(value) {
                return countMatches(value, /\p{Ll}/u) >= policy.lowercase;
            }],
            ['uppercase', strings.uppercase, function(value) {
                return countMatches(value, /\p{Lu}/u) >= policy.uppercase;
            }],
            ['special', strings.special, function(value) {
                return countMatches(value, /[^\p{Lu}\p{Ll}\p{Nd}]/u) >= policy.special;
            }],
        ];

        var activeRules = policy.enabled ? ruleDefinitions.filter(function(rule) {
            return policy[rule[0]] > 0;
        }) : [];

        if (activeRules.length === 0) {
            var noRules = document.createElement('li');
            noRules.className = 'ulms-password-reset__requirement';
            noRules.textContent = strings.policyoff;
            checklist.appendChild(noRules);
        } else {
            activeRules.forEach(function(rule) {
                var item = document.createElement('li');
                item.className = 'ulms-password-reset__requirement';
                item.setAttribute('data-rule', rule[0]);

                var label = document.createElement('span');
                label.className = 'ulms-password-reset__requirement-label';
                label.textContent = rule[1];
                item.appendChild(label);

                var status = document.createElement('span');
                status.className = 'ulms-password-reset__requirement-status';
                item.appendChild(status);
                checklist.appendChild(item);
                rule[3] = status;
            });
        }

        var serverNote = document.createElement('p');
        serverNote.className = 'ulms-password-reset__server-note';
        serverNote.textContent = strings.servercheck;
        feedback.appendChild(serverNote);

        var match = document.createElement('div');
        match.className = 'ulms-password-reset__match';
        match.setAttribute('role', 'status');
        match.setAttribute('aria-live', 'polite');

        var matchHeading = document.createElement('strong');
        matchHeading.textContent = strings.matchheading;
        match.appendChild(matchHeading);

        var matchMessage = document.createElement('span');
        matchMessage.textContent = strings.matchempty;
        match.appendChild(matchMessage);
        feedback.appendChild(match);

        var policyrow = document.getElementById('fitem_id_passwordpolicyinfo');
        var passwordrow = password.closest('.fitem');
        var insertAfter = policyrow || passwordrow;
        if (insertAfter && insertAfter.parentNode) {
            insertAfter.parentNode.insertBefore(feedback, insertAfter === policyrow
                ? insertAfter.nextSibling : insertAfter);
        }
        if (policyrow) {
            policyrow.setAttribute('aria-hidden', 'true');
        }

        var update = function() {
            var value = password.value;
            activeRules.forEach(function(rule) {
                var valid = value.length > 0 && rule[2](value);
                rule[3].textContent = valid ? strings.met : strings.unmet;
                rule[3].parentNode.classList.toggle('is-met', valid);
                rule[3].parentNode.classList.toggle('is-unmet', value.length > 0 && !valid);
            });

            var confirmationvalue = confirmation.value;
            var bothentered = value.length > 0 && confirmationvalue.length > 0;
            var matched = bothentered && value === confirmationvalue;
            var mismatched = bothentered && !matched;
            matchMessage.textContent = matched ? strings.matchsuccess
                : (mismatched ? strings.matchfailure : strings.matchempty);
            match.classList.toggle('is-matched', matched);
            match.classList.toggle('is-mismatched', mismatched);
            confirmation.setAttribute('aria-invalid', mismatched ? 'true' : 'false');
        };

        password.addEventListener('input', update);
        confirmation.addEventListener('input', update);
        update();
    };

    var countMatches = function(value, expression) {
        return Array.from(value).filter(function(character) {
            return expression.test(character);
        }).length;
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initialise, {once: true});
    } else {
        initialise();
    }
})();
JS
    );
}
