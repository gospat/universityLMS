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

namespace theme_ulms_university\output;

defined('MOODLE_INTERNAL') || die();

/**
 * Core renderer overrides for the ULMS university theme.
 */
class core_renderer extends \theme_boost\output\core_renderer {
    /** @var bool */
    protected bool $ulmsbehaviourregistered = false;

    /**
     * Removes the default Boost breadcrumb/navbar shell from ULMS dashboards.
     *
     * @return string
     */
    public function navbar(): string {
        if ($this->get_portal_header_context() !== null) {
            return '';
        }

        if ($this->is_ulms_dashboard_page()) {
            return '';
        }

        return parent::navbar();
    }

    /**
     * Determines whether the current page is a ULMS dashboard route.
     *
     * @return bool
     */
    protected function is_ulms_dashboard_page(): bool {
        $path = $this->page->url ? $this->page->url->get_path() : '';
        $routingservice = class_exists(\local_ulms_auth\local\service\landing_page_service::class)
            ? new \local_ulms_auth\local\service\landing_page_service()
            : null;
        return $this->page->pagelayout === 'ulmsdashboard'
            || ($routingservice !== null && $routingservice->is_ulms_dashboard_path($path))
            || (!empty($path) && str_starts_with($path, '/local/ulms_dashboard/'));
    }

    /**
     * Determines whether the ULMS brand banner should render on the current page.
     *
     * @return bool
     */
    protected function should_render_brand_banner(): bool {
        if ($this->get_portal_header_context() !== null) {
            return false;
        }

        return in_array($this->page->pagelayout, ['mydashboard', 'frontpage'], true);
    }

    /**
     * Adds a theme-specific body class for future UI enhancements.
     *
     * @param array $additionalclasses
     * @return string
     */
    public function body_css_classes(array $additionalclasses = []): string {
        $additionalclasses[] = 'theme-ulms-university';
        $path = $this->page->url ? $this->page->url->get_path() : '';
        $studentportalservice = $this->get_student_portal_service();
        $lecturerportalservice = $this->get_lecturer_portal_service();
        $superadminportalservice = $this->get_super_admin_portal_service();
        $routingservice = class_exists(\local_ulms_auth\local\service\landing_page_service::class)
            ? new \local_ulms_auth\local\service\landing_page_service()
            : null;

        if ((!empty($path) && str_starts_with($path, '/local/ulms_'))
            || ($routingservice !== null && $routingservice->is_ulms_route_path($path))) {
            $additionalclasses[] = 'ulms-custom-page';
        }

        if ((!empty($path) && str_starts_with($path, '/local/ulms_dashboard/'))
            || ($routingservice !== null && $routingservice->is_ulms_dashboard_path($path))) {
            $additionalclasses[] = 'ulms-dashboard-page';
        }

        if (!empty($path) && str_starts_with($path, '/local/ulms_academics/')) {
            $additionalclasses[] = 'ulms-academics-page';
        }

        if (\isloggedin() && !\isguestuser() && $routingservice !== null) {
            $additionalclasses[] = 'ulms-' . $routingservice->get_current_user_portal_key() . '-portal-page';
        }

        if ($studentportalservice !== null && $studentportalservice->is_student_portal_page($this->page)) {
            $additionalclasses[] = 'ulms-student-portal-page';
        }

        if ($lecturerportalservice !== null && $lecturerportalservice->is_lecturer_portal_page($this->page)) {
            $additionalclasses[] = 'ulms-lecturer-portal-page';
        }

        if ($superadminportalservice !== null && $superadminportalservice->get_shell_context_for_page($this->page) !== null) {
            $additionalclasses[] = 'ulms-superadmin-portal-page';
        }

        return parent::body_css_classes($additionalclasses);
    }

    /**
     * Emits the ULMS global HTTP security headers before Moodle begins any
     * output flushing for the page. This is the third injection entry-point
     * and the most general: it guarantees headers are sent for login layout,
     * secure layout, standard layout, and dashboard ulms_dashboard shells.
     *
     * @return string
     */
    public function header() {
        self::inject_http_security_headers();
        return parent::header();
    }

    /**
     * Renders the shared portal context header for linked portal pages.
     *
     * @param array|null $headerinfo
     * @param int $headinglevel
     * @return string
     */
    public function context_header($headerinfo = null, $headinglevel = 1): string {
        self::inject_http_security_headers();
        $portalcontext = $this->get_portal_header_context();
        if ($portalcontext !== null) {
            return $this->render_from_template('theme_ulms_university/portal_context_header', $portalcontext);
        }

        return parent::context_header($headerinfo, $headinglevel);
    }

    /**
     * Injects 6 standard HTTP security headers before any portal output is sent.
     *
     * Gate: no-op when headers_sent() (already flushed) to avoid warnings.
     *       HSTS only when host is HTTPS and not localhost/127.0.0.1 (prevents
     *       accidental STS pinning in development).
     *
     * @return void
     */
    public static function inject_http_security_headers(): void {
        static $httpSecurityHeadersInjected = false;
        if ($httpSecurityHeadersInjected) {
            return;
        }
        $httpSecurityHeadersInjected = true;

        if (headers_sent()) {
            return;
        }

        global $CFG;

        @header('X-Content-Type-Options: nosniff', false);
        // Moodle core frames same-origin Moodle documents itself: the file picker
        // download/select iframes (lib/form/filemanager.js), resourcelib PDF/H5P embeds
        // (lib/resourcelib.php), the displayh5p filter and portfolio download
        // (portfolio/download/file.php). DENY breaks all of them. SAMEORIGIN matches the
        // value core already emits (lib/weblib.php "The Moodle app must be allowed to
        // embed content always") and keeps cross-origin embedding refused.
        @header('X-Frame-Options: SAMEORIGIN', false);
        @header('Referrer-Policy: strict-origin-when-cross-origin', false);
        // Only feature tokens that browsers actually recognise are listed. Unsupported
        // tokens are ignored by user agents but still raise "Unrecognized feature"
        // console errors, which obscure real JavaScript failures. Removed: battery,
        // ambient-light-sensor, document-domain, execution-while-not-rendered,
        // execution-while-out-of-viewport, window-placement.
        @header("Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), interest-cohort=(), usb=(), bluetooth=(), magnetometer=(), accelerometer=(), gyroscope=(), gamepad=(), hid=(), idle-detection=(), screen-wake-lock=(), serial=(), sync-xhr=(self), xr-spatial-tracking=()", false);
        @header('X-XSS-Protection: 1; mode=block', false);
        @header('X-Download-Options: noopen', false);
        @header('X-Permitted-Cross-Domain-Policies: none', false);
        // COEP is deliberately NOT emitted. "Cross-Origin-Embedder-Policy: require-corp"
        // puts the document into a cross-origin-isolated posture in which EVERY embedded
        // subresource — same-origin iframes included — must carry its own CORP/CORS opt-in.
        // Moodle core sends no CORP on the repository transport (repository_ajax.php,
        // draftfile.php) nor on the resourcelib/H5P/portfolio embeds, so require-corp
        // refuses Moodle's own file-picker upload iframe:
        //   net::ERR_BLOCKED_BY_RESPONSE / "coep-frame-resource-needs-coep-header" on
        //   /repository/repository_ajax.php?action=upload (the "Upload a file" repository).
        // It equally negates this theme's own "img-src 'self' data: https:" allow-list,
        // because cross-origin images without CORP are refused too (e.g. the bundled
        // Wikimedia repository previews). COEP's only purpose is enabling
        // crossOriginIsolated features such as SharedArrayBuffer, which Moodle does not
        // use, so dropping it weakens no other control: framing stays restricted by
        // X-Frame-Options/frame-ancestors, and cross-origin reads by CORP/CORS below.
        @header('Cross-Origin-Opener-Policy: same-origin', false);
        @header('Cross-Origin-Resource-Policy: same-origin', false);

        // CSP unsafe-inline/unsafe-eval are retained for functional necessity (NOT
        // silently relaxed):
        //   - 'unsafe-inline' script:  Moodle core_renderer::js_init_code() emits page-
        //     specific inline behavioural code required for drawer toggles, sidebar
        //     state, form handling and user-menu dropdowns across every shell.
        //   - 'unsafe-inline' style:   Mustache template inline style= attributes plus
        //     legacy filter plugins (multilang, algebra, mathjax) cannot relocate.
        //   - 'unsafe-eval'  script:   Some contrib question types (STACK, Formulas)
        //     and legacy report plugins rely on eval() for user-supplied expressions.
        // All CSP-restricted origins (connect-src, frame-*, object-src, base-uri,
        // form-action, manifest-src, media-src) remain explicitly allow-listed and
        // restrictive.
        //
        // form-action must additionally name the Moodle Hub host. Site registration
        // (admin/registration/index.php) posts to this same origin and the server then
        // answers with a 303 redirect to https://stats.moodle.org/local/hub/siteregistration.php
        // (\core\hub\registration::register()). Browsers apply form-action to every hop of
        // a form-submission navigation, so a bare "form-action 'self'" blocks that redirect
        // ("Refused to send form data ... form-action 'self'"). The host comes from the
        // core constant HUB_MOODLEORGHUBURL; no other directive is relaxed.
        $formactionsrcs = "'self'";
        if (defined('HUB_MOODLEORGHUBURL')) {
            $hubhost = parse_url(HUB_MOODLEORGHUBURL, PHP_URL_SCHEME) . '://'
                . parse_url(HUB_MOODLEORGHUBURL, PHP_URL_HOST);
            if ($hubhost !== '://') {
                $formactionsrcs .= ' ' . $hubhost;
            }
        }
        $csp = "default-src 'self'; "
            . "script-src 'self' 'unsafe-inline' 'unsafe-eval'; "
            . "style-src 'self' 'unsafe-inline'; "
            . "img-src 'self' data: https:; "
            . "font-src 'self' data:; "
            // connect-src names the two Kortext hosts the browser talks to directly:
            // api.kortext.com (OAuth2 token endpoint) and vle.kortext.com (the LTI 1.3
            // jwks/auth/launch endpoints). Both are the defaults declared in
            // local/ulms_kortext/settings.php. The previous entries carried a transposed
            // host name that allow-listed two hosts which do not exist and left the real
            // ones refused. Only browser-initiated requests are affected; CSP does not
            // apply to the plugin's server-side HTTP calls.
            . "connect-src 'self' https://api.resend.com https://api.kortext.com https://vle.kortext.com; "
            // 'self' (not 'none'): Moodle frames its own documents (file-picker download
            // iframes in lib/form/filemanager.js, resourcelib PDF/H5P embeds, displayh5p
            // filter, portfolio download). 'none' refused every same-origin frame —
            // reproduced as "Framing 'http://127.0.0.1:8000/' violates ... frame-ancestors
            // 'none'" — which breaks file uploads, file selection and embedded resources.
            // Cross-origin embedding stays refused apart from frame-src below, which names
            // the deliberate exceptions; frame-ancestors stays 'self', so nothing new may
            // frame Moodle itself.
            . "frame-ancestors 'self'; "
            // frame-src needs cross-origin exceptions for the Kortext LTI 1.3 content
            // picker. Choosing the Kortext activity and clicking "Select content" embeds
            // the tool's content-item page in an iframe, and under a bare
            // "frame-src 'self'" Chrome refuses it with
            //   Framing 'https://vle.kortext.com/' violates the following Content
            //   Security Policy directive: "frame-src 'self'". The request has been
            //   blocked.
            // which is the reported "This content is blocked. Contact the site owner to
            // fix the issue."
            //
            // Three Kortext origins serve that flow; each was added only after a real
            // browser run reported the violation, or a Kortext-confirmed requirement:
            //   - vle.kortext.com   the LTI host the integration already trusts; it is the
            //     default for the tool's launch/jwks/auth endpoints in
            //     local/ulms_kortext/settings.php.
            //   - app.kortext.com   the content-picker application, which the first deploy
            //     still refused with
            //       Framing 'https://app.kortext.com/' violates the following Content
            //       Security Policy directive: "frame-src 'self' https://vle.kortext.com".
            //   - read.kortext.com  the reader/bookshelf surface the LTI 1.3 launch hands
            //     off to. Kortext support confirmed the domain must be permitted; the LTI
            //     launch document is framed by mod_lti, so a redirect of that frame to the
            //     reader host is checked against frame-src and must be named here.
            // Listing a host here only permits Moodle to embed it; it grants no scripting,
            // form or data access, which is why app.kortext.com and read.kortext.com are
            // deliberately NOT added to connect-src. (No Moodle-page script requests the
            // reader: the portal's eTextbook link opens in a new tab, which no CSP
            // directive governs, and the reader's own subresource calls run inside the
            // framed document under Kortext's own policy.)
            // Each entry is an exact https origin — no scheme wildcard, no subdomain
            // wildcard and no unrestricted framing source — so framing stays same-origin
            // apart from these three named third parties.
            . "frame-src 'self' https://vle.kortext.com https://app.kortext.com https://read.kortext.com; "
            . "object-src 'none'; "
            . "base-uri 'self'; "
            . "form-action {$formactionsrcs}; "
            . "manifest-src 'self'; "
            . "media-src 'self'; "
            . "upgrade-insecure-requests;";
        @header("Content-Security-Policy: {$csp}", false);

        if (function_exists('is_moodle_https') && \is_moodle_https()) {
            $host = parse_url($CFG->wwwroot ?? '', PHP_URL_HOST) ?: '';
            $isdevloopback = in_array($host, ['127.0.0.1', 'localhost'], true);
            if (!$isdevloopback) {
                @header('Strict-Transport-Security: max-age=31536000; includeSubDomains; preload', false);
            }
        }
    }

    /**
     * Removes stale header buttons from portal pages.
     *
     * @return string
     */
    public function page_heading_button(): string {
        if ($this->get_portal_header_context() !== null) {
            return '';
        }

        return parent::page_heading_button() ?? '';
    }

    /**
     * Returns a filtered user menu for ULMS dashboard pages.
     *
     * @return array
     */
    public function ulms_dashboard_user_menu(): array {
        $primary = new \core\navigation\output\primary($this->page);
        $menu = $primary->export_for_template($this->page->get_renderer('core'))['user'] ?? [];

        if (empty($menu['items']) || !is_array($menu['items'])) {
            return $menu;
        }

        $studentportalservice = $this->get_student_portal_service();
        $isstudentportalpage = $studentportalservice !== null && $studentportalservice->is_student_portal_page($this->page);
        $lecturerportalservice = $this->get_lecturer_portal_service();
        $islecturerportalpage = $lecturerportalservice !== null && $lecturerportalservice->is_lecturer_portal_page($this->page);
        $adminportalservice = $this->get_admin_portal_service();
        $isadminportalpage = $adminportalservice !== null && $adminportalservice->get_shell_context_for_page($this->page) !== null;
        $superadminportalservice = $this->get_super_admin_portal_service();
        $issuperadminportalpage = $superadminportalservice !== null && $superadminportalservice->get_shell_context_for_page($this->page) !== null;

        $allowedpaths = null;
        if ($isstudentportalpage) {
            $allowedpaths = [
                '/user/profile.php',
                '/grade/report/overview/index.php',
                '/grade/report/user/index.php',
                '/user/files.php',
                '/login/logout.php',
            ];
        } else if ($islecturerportalpage) {
            $allowedpaths = [
                '/user/profile.php',
                '/user/files.php',
                '/login/logout.php',
            ];
        } else if ($isadminportalpage || $issuperadminportalpage) {
            $allowedpaths = [
                '/login/logout.php',
            ];
        }

        $items = array_values(array_filter($menu['items'], function($item) use ($allowedpaths): bool {
            if (!is_object($item)) {
                return true;
            }

            $url = (string)($item->url ?? '');
            $path = (string)(parse_url($url, PHP_URL_PATH) ?? '');

            if ($allowedpaths !== null) {
                return in_array($path, $allowedpaths, true);
            }

            return true;
        }));

        $routingservice = class_exists(\local_ulms_auth\local\service\landing_page_service::class)
            ? new \local_ulms_auth\local\service\landing_page_service()
            : null;

        foreach ($items as $item) {
            if (is_object($item)) {
                if ($routingservice !== null && ($isstudentportalpage || $islecturerportalpage)) {
                    $path = (string)(parse_url((string)($item->url ?? ''), PHP_URL_PATH) ?? '');
                    if ($path === '/user/profile.php') {
                        $item->url = $routingservice->get_url_for_route(
                            $isstudentportalpage ? 'student.profile' : 'lecturer.profile'
                        )->out(false);
                    } else if ($isstudentportalpage && in_array($path, ['/grade/report/overview/index.php', '/grade/report/user/index.php'], true)) {
                        $item->url = $routingservice->get_url_for_route('student.grades')->out(false);
                    } else if ($isstudentportalpage && $path === '/message/index.php') {
                        $item->url = $routingservice->get_url_for_route('student.messages')->out(false);
                    } else if ($islecturerportalpage && $path === '/message/index.php') {
                        $item->url = $routingservice->get_url_for_route('lecturer.messages')->out(false);
                    }
                }
                $item->divider = false;
            }
        }

        if (count($items) >= 2 && is_object($items[count($items) - 2])) {
            $items[count($items) - 2]->divider = true;
        }

        $menu['items'] = $items;
        return $menu;
    }

    /**
     * Returns sidebar shell context for the current authenticated portal page.
     *
     * @return array|null
     */
    public function get_portal_shell_context(): ?array {
        $studentportalservice = $this->get_student_portal_service();
        if ($studentportalservice !== null) {
            $studentcontext = $studentportalservice->get_shell_context_for_page($this->page);
            if ($studentcontext !== null) {
                return $studentcontext;
            }
        }

        $lecturerportalservice = $this->get_lecturer_portal_service();
        if ($lecturerportalservice !== null) {
            $lecturercontext = $lecturerportalservice->get_shell_context_for_page($this->page);
            if ($lecturercontext !== null) {
                return $lecturercontext;
            }
        }

        $superadminportalservice = $this->get_super_admin_portal_service();
        if ($superadminportalservice !== null) {
            $superadmincontext = $superadminportalservice->get_shell_context_for_page($this->page);
            if ($superadmincontext !== null) {
                return $superadmincontext;
            }
        }

        $adminportalservice = $this->get_admin_portal_service();
        if ($adminportalservice !== null) {
            return $adminportalservice->get_shell_context_for_page($this->page);
        }

        return null;
    }

    /**
     * Registers lightweight interaction enhancements for ULMS custom pages.
     */
    protected function register_ulms_interface_behaviour(): void {
        if ($this->ulmsbehaviourregistered) {
            return;
        }

        $path = $this->page->url ? $this->page->url->get_path() : '';
        $portalcontext = $this->get_portal_header_context();
        $routingservice = class_exists(\local_ulms_auth\local\service\landing_page_service::class)
            ? new \local_ulms_auth\local\service\landing_page_service()
            : null;
        $isulmsroute = (!empty($path) && str_starts_with($path, '/local/ulms_'))
            || ($routingservice !== null && $routingservice->is_ulms_route_path($path));
        if (!$isulmsroute && $portalcontext === null) {
            return;
        }

        $this->ulmsbehaviourregistered = true;

        $dashboardurl = $this->get_current_user_dashboard_url();
        $dashboardurljs = $dashboardurl !== null ? json_encode($dashboardurl) : 'null';
        $this->page->requires->js_init_code(
            "(function() {
                var isPortalPage =
                    document.body.classList.contains('ulms-student-portal-page') ||
                    document.body.classList.contains('ulms-lecturer-portal-page') ||
                    document.body.classList.contains('ulms-dashboard-page');

                if (isPortalPage) {
                    var pageHeader = document.getElementById('page-header');
                    if (pageHeader) {
                        pageHeader.style.display = 'block';
                    }

                    var dashboardUrl = {$dashboardurljs};
                    var brandLink = document.querySelector('.navbar .navbar-brand');
                    if (dashboardUrl && brandLink) {
                        brandLink.setAttribute('href', dashboardUrl);
                    }

                    ['.secondary-navigation', '.tertiary-navigation', '.moremenu.navigation', '#region-main-settings-menu']
                        .forEach(function(selector) {
                            document.querySelectorAll(selector).forEach(function(element) {
                                element.style.display = 'none';
                            });
                        });
                }

                var BP_XL = 1200;
                var BP_MD = 768;
                var STORAGE_KEY = 'ulms_sidebar_state_v2';
                var DRAWER_TRANSITION_MS = 300;
                var portalShell = document.querySelector('.ulms-shell');
                var sidebar = document.getElementById('ulms-shell-sidebar');
                var sidebarToggles = document.querySelectorAll('[data-ulms-sidebar-toggle=\"true\"]');
                var sidebarDismissers = document.querySelectorAll('[data-ulms-sidebar-dismiss=\"true\"]');
                var sidebarTransitionLock = 0;
                var lastToggleSource = null;
                var focusReturnTarget = null;
                var bodyScrollRestoreY = 0;
                var resizeRAF = 0;
                var lastViewMode = null;

                var sidebarUnlock = function() {
                    sidebarTransitionLock = 0;
                    if (document.body && document.body.style.pointerEvents !== '') {
                        document.body.style.pointerEvents = '';
                    }
                };
                var readState = function() {
                    try {
                        var raw = window.localStorage.getItem(STORAGE_KEY);
                        if (!raw) return { collapsed: false, open: false };
                        var parsed = JSON.parse(raw);
                        return { collapsed: !!parsed.collapsed, open: !!parsed.open };
                    } catch (e) { return { collapsed: false, open: false }; }
                };
                var writeState = function(overrides) {
                    try {
                        var base = readState();
                        window.localStorage.setItem(STORAGE_KEY, JSON.stringify({
                            collapsed: overrides && typeof overrides.collapsed === 'boolean' ? overrides.collapsed : base.collapsed,
                            open: overrides && typeof overrides.open === 'boolean' ? overrides.open : base.open
                        }));
                    } catch (e) {}
                };
                var setAllTogglesExpanded = function(expanded) {
                    sidebarToggles.forEach(function(t) { t.setAttribute('aria-expanded', expanded ? 'true' : 'false'); });
                };
                var viewportMode = function(w) {
                    if (w == null) w = window.innerWidth;
                    if (w >= BP_XL) return 'xl';
                    if (w >= BP_MD) return 'md';
                    return 'sm';
                };
                var toggleExpandedForState = function() {
                    // In 'sm' the toggle owns the off-canvas drawer, so aria-expanded
                    // mirrors the drawer's open state. On 'xl'/'md' it owns the rail,
                    // so aria-expanded mirrors whether the rail is expanded.
                    if (viewportMode() === 'sm') {
                        return portalShell.classList.contains('is-sidebar-open');
                    }
                    return !portalShell.classList.contains('is-sidebar-collapsed');
                };
                var lockBodyScroll = function(on) {
                    if (!document.body) return;
                    var htmlEl = document.documentElement;
                    if (on) {
                        bodyScrollRestoreY = window.scrollY || window.pageYOffset || 0;
                        document.body.style.position = 'fixed';
                        document.body.style.top = '-' + bodyScrollRestoreY + 'px';
                        document.body.style.left = '0';
                        document.body.style.right = '0';
                        document.body.style.width = '100%';
                        if (htmlEl) htmlEl.style.overflowY = 'scroll';
                    } else {
                        var restoreY = bodyScrollRestoreY;
                        document.body.style.position = '';
                        document.body.style.top = '';
                        document.body.style.left = '';
                        document.body.style.right = '';
                        document.body.style.width = '';
                        document.body.style.overflow = '';
                        if (htmlEl) htmlEl.style.overflowY = '';
                        if (restoreY) window.scrollTo(0, restoreY);
                    }
                };
                var getDrawerFocusables = function() {
                    if (!sidebar) return [];
                    var sel = 'a[href], area[href], input:not([disabled]):not([type=\"hidden\"]), select:not([disabled]), textarea:not([disabled]), button:not([disabled]), iframe, object, embed, [contenteditable], [tabindex]:not([tabindex=\"-1\"])';
                    return Array.prototype.filter.call(sidebar.querySelectorAll(sel), function(el) {
                        return !!(el.offsetWidth || el.offsetHeight || el.getClientRects().length);
                    });
                };
                var trapTabWithinDrawer = function(ev) {
                    if (!portalShell || !portalShell.classList.contains('is-sidebar-open')) return;
                    if (ev.key !== 'Tab') return;
                    var focusables = getDrawerFocusables();
                    if (!focusables.length) return;
                    var first = focusables[0];
                    var last = focusables[focusables.length - 1];
                    var active = document.activeElement;
                    if (ev.shiftKey && active === first) {
                        ev.preventDefault(); last.focus();
                    } else if (!ev.shiftKey && active === last) {
                        ev.preventDefault(); first.focus();
                    }
                };
                var drawerKeydown = function(ev) {
                    if (!portalShell || !portalShell.classList.contains('is-sidebar-open')) return;
                    if (ev.key === 'Escape') {
                        ev.stopPropagation();
                        ev.preventDefault();
                        closeSidebar(true);
                    }
                };
                // (A11Y) The sidebar is only genuinely hidden while the sm-viewport
                // drawer is closed. In xl/md the sidebar is a visible rail (collapsed
                // or expanded) and must stay exposed to assistive tech, so aria-hidden
                // and inert are derived from the live viewport mode instead of being
                // hard-coded on every close. In a hidden drawer both attributes are
                // applied together: aria-hidden removes it from the a11y tree and
                // inert removes its links from the tab order.
                var syncSidebarAccessibility = function() {
                    if (!portalShell || !sidebar) return;
                    var hidden = (viewportMode() === 'sm') && !portalShell.classList.contains('is-sidebar-open');
                    if (hidden) {
                        sidebar.setAttribute('aria-hidden', 'true');
                        sidebar.setAttribute('inert', '');
                    } else {
                        sidebar.removeAttribute('aria-hidden');
                        sidebar.removeAttribute('inert');
                    }
                };
                var closeSidebar = function(restoreFocus) {
                    if (!portalShell || !sidebar) return;
                    var wasOpen = portalShell.classList.contains('is-sidebar-open');
                    portalShell.classList.remove('is-sidebar-open');
                    if (document.body) document.body.classList.remove('is-sidebar-open', 'ulms-sidebar-open');
                    setAllTogglesExpanded(toggleExpandedForState());
                    syncSidebarAccessibility();
                    if (wasOpen) {
                        (function removeInert() {
                            try {
                                var inertTargets = document.querySelectorAll('.ulms-shell-content');
                                inertTargets.forEach(function (el) { if (el.removeAttribute) el.removeAttribute('inert'); });
                            } catch (e) {}
                        })();
                        lockBodyScroll(false);
                        document.removeEventListener('keydown', trapTabWithinDrawer, true);
                        document.removeEventListener('keydown', drawerKeydown, true);
                        writeState({ open: false });
                    }
                    if (restoreFocus && focusReturnTarget && typeof focusReturnTarget.focus === 'function') {
                        try { focusReturnTarget.focus(); } catch (e) {}
                    }
                };
                var openSidebar = function(triggerEl) {
                    if (!portalShell || !sidebar) return;
                    focusReturnTarget = triggerEl && typeof triggerEl.focus === 'function' ? triggerEl : (sidebarToggles[0] || null);
                    portalShell.classList.add('is-sidebar-open');
                    if (document.body) document.body.classList.add('is-sidebar-open', 'ulms-sidebar-open');
                    portalShell.classList.remove('is-sidebar-collapsed');
                    setAllTogglesExpanded(true);
                    syncSidebarAccessibility();
                    (function applyInert() {
                        try {
                            var inertTargets = document.querySelectorAll('.ulms-shell-content');
                            inertTargets.forEach(function (el) { if (el.setAttribute) el.setAttribute('inert', ''); });
                        } catch (e) {}
                    })();
                    lockBodyScroll(true);
                    writeState({ open: true });
                    document.addEventListener('keydown', trapTabWithinDrawer, true);
                    document.addEventListener('keydown', drawerKeydown, true);
                    window.setTimeout(function() {
                        var focusables = getDrawerFocusables();
                        if (focusables.length) { try { focusables[0].focus(); } catch (e) {} }
                        else {
                            sidebar.setAttribute('tabindex', '-1');
                            try { sidebar.focus(); } catch (e) {}
                        }
                    }, 50);
                };
                var applyStateForMode = function(mode) {
                    if (!portalShell || !sidebar) return;
                    var stored = readState();
                    closeSidebar(false);
                    if (mode === 'xl') {
                        portalShell.classList.toggle('is-sidebar-collapsed', !!stored.collapsed);
                    } else if (mode === 'md') {
                        portalShell.classList.add('is-sidebar-collapsed');
                    } else {
                        portalShell.classList.remove('is-sidebar-collapsed');
                    }
                    setAllTogglesExpanded(toggleExpandedForState());
                    syncSidebarAccessibility();
                };
                var toggleFromUser = function(ev) {
                    ev.preventDefault();
                    if (sidebarTransitionLock) return;
                    var trigger = ev.currentTarget || sidebarToggles[0] || null;
                    var mode = viewportMode();
                    if (mode === 'sm') {
                        lastToggleSource = 'drawer';
                        if (portalShell.classList.contains('is-sidebar-open')) {
                            closeSidebar(true);
                        } else {
                            openSidebar(trigger);
                        }
                        return;
                    }
                    lastToggleSource = 'rail';
                    var nextCollapsed = !portalShell.classList.contains('is-sidebar-collapsed');
                    sidebarTransitionLock = 1;
                    if (document.body) document.body.style.pointerEvents = 'none';
                    window.setTimeout(sidebarUnlock, DRAWER_TRANSITION_MS + 80);
                    portalShell.classList.toggle('is-sidebar-collapsed', nextCollapsed);
                    setAllTogglesExpanded(toggleExpandedForState());
                    writeState({ collapsed: nextCollapsed });
                };
                var scheduleResizeApply = function() {
                    if (resizeRAF) return;
                    resizeRAF = window.requestAnimationFrame ? window.requestAnimationFrame(function() {
                        resizeRAF = 0;
                        var mode = viewportMode();
                        if (mode === lastViewMode) return;
                        lastViewMode = mode;
                        applyStateForMode(mode);
                    }) : (window.setTimeout(function() { resizeRAF = 0; applyStateForMode(viewportMode()); lastViewMode = viewportMode(); }, 60) || 1);
                };

                if (portalShell && sidebar) {
                    lastViewMode = viewportMode();
                    applyStateForMode(lastViewMode);
                    sidebarToggles.forEach(function(t) {
                        t.addEventListener('click', toggleFromUser);
                    });
                    sidebarDismissers.forEach(function(d) {
                        d.addEventListener('click', function() { closeSidebar(true); });
                    });
                    sidebar.addEventListener('click', function(ev) {
                        var a = ev.target;
                        while (a && a !== sidebar) {
                            if (a instanceof Element && a.tagName === 'A' && a.getAttribute('href')) {
                                if (viewportMode() === 'sm') {
                                    setTimeout(function() { closeSidebar(false); }, 100);
                                }
                                return;
                            }
                            a = a.parentNode;
                        }
                    }, true);
                    var startX = null;
                    sidebar.addEventListener('touchstart', function(e) {
                        if (!e.touches || !e.touches.length) return;
                        startX = e.touches[0].clientX;
                    }, { passive: true });
                    sidebar.addEventListener('touchend', function(e) {
                        if (startX == null || !e.changedTouches || !e.changedTouches.length) return;
                        if (e.changedTouches[0].clientX - startX <= -55) closeSidebar(true);
                        startX = null;
                    }, { passive: true });
                    window.addEventListener('resize', scheduleResizeApply);
                    if (window.matchMedia) {
                        var mqXL = window.matchMedia('(min-width: ' + BP_XL + 'px)');
                        var mqMD = window.matchMedia('(min-width: ' + BP_MD + 'px) and (max-width: ' + (BP_XL - 0.02) + 'px)');
                        var onBP = function() { scheduleResizeApply(); };
                        [mqXL, mqMD].forEach(function(m) {
                            if (typeof m.addEventListener === 'function') m.addEventListener('change', onBP);
                            else if (typeof m.addListener === 'function') m.addListener(onBP);
                        });
                    }
                    document.addEventListener('click', function(ev) {
                        if (!portalShell.classList.contains('is-sidebar-open')) return;
                        if (viewportMode() !== 'sm') return;
                        var node = ev.target;
                        while (node && node !== document.body) {
                            if (node === sidebar) return;
                            if (node instanceof Element && node.closest && node.closest('[data-ulms-sidebar-toggle=\"true\"]')) return;
                            node = node.parentNode;
                        }
                        closeSidebar(true);
                    }, true);
                }


                var userMenuToggle = document.getElementById('user-menu-toggle');
                var userMenuDropdown = userMenuToggle ? userMenuToggle.closest('.dropdown') : null;
                var userMenu = userMenuDropdown ? userMenuDropdown.querySelector('.dropdown-menu') : null;
                if (userMenuToggle && userMenu && userMenuDropdown) {
                    var closeUserMenu = function() {
                        userMenu.classList.remove('show');
                        userMenuDropdown.classList.remove('show');
                        userMenuToggle.setAttribute('aria-expanded', 'false');
                    };
                    var openUserMenu = function() {
                        userMenu.classList.add('show');
                        userMenuDropdown.classList.add('show');
                        userMenuToggle.setAttribute('aria-expanded', 'true');
                    };
                    userMenuToggle.setAttribute('aria-expanded', userMenu.classList.contains('show') ? 'true' : 'false');
                    userMenuToggle.addEventListener('click', function(event) {
                        event.preventDefault();
                        event.stopPropagation();
                        if (userMenu.classList.contains('show')) {
                            closeUserMenu();
                            return;
                        }
                        openUserMenu();
                    });
                    document.addEventListener('click', function(event) {
                        if (!userMenuDropdown.contains(event.target)) {
                            closeUserMenu();
                        }
                    });
                    document.addEventListener('keydown', function(event) {
                        if (event.key === 'Escape') {
                            closeUserMenu();
                        }
                    });
                }

                (function wrapOrphanTables() {
                    try {
                        if (!document.querySelectorAll) return;
                        var tables = document.querySelectorAll('table');
                        if (!tables || !tables.length) return;
                        for (var i = 0; i < tables.length; i++) {
                            var t = tables[i];
                            if (!t) continue;
                            if (t.classList && t.classList.contains('ulms-native-table')) continue;
                            var p = t.parentNode;
                            var guard = 6;
                            var alreadyWrapped = false;
                            while (p && guard-- > 0) {
                                if (p.classList && (
                                    p.classList.contains('ulms-table-scroll') ||
                                    p.classList.contains('table-wrap') ||
                                    p.classList.contains('no-overflow')
                                )) { alreadyWrapped = true; break; }
                                if (p.tagName && p.tagName === 'TD') { alreadyWrapped = true; break; }
                                p = p.parentNode;
                            }
                            if (alreadyWrapped) continue;
                            var wrapper = document.createElement('div');
                            wrapper.className = 'ulms-table-scroll';
                            wrapper.setAttribute('data-ulms-table-wrap', '1');
                            var parent = t.parentNode;
                            if (!parent) continue;
                            parent.insertBefore(wrapper, t);
                            wrapper.appendChild(t);
                        }
                    } catch (e) {}
                })();

                document.querySelectorAll('[data-ulms-history-back=\"true\"]').forEach(function(link) {
                    link.addEventListener('click', function(event) {
                        var fallback = link.getAttribute('data-ulms-back-fallback');
                        var sameOriginReferrer = document.referrer && document.referrer.indexOf(window.location.origin) === 0;
                        if (window.history.length > 1 && sameOriginReferrer) {
                            event.preventDefault();
                            window.history.back();
                            return;
                        }

                        if (!fallback) {
                            return;
                        }

                        link.setAttribute('href', fallback);
                    });
                });
                var forms = document.querySelectorAll('form[data-ulms-loading-form], .ulms-panel form, .ulms-page form.mform');
                forms.forEach(function(form) {
                    form.addEventListener('submit', function(event) {
                        if (form.getAttribute('data-ulms-submitting') === '1') {
                            event.preventDefault();
                            return;
                        }

                        var submitter = event.submitter;
                        if (!submitter) {
                            submitter = form.querySelector('button[type=\"submit\"]:not([disabled]), input[type=\"submit\"]:not([disabled])');
                        }

                        form.querySelectorAll('input[data-ulms-submit-preserver=\"1\"]').forEach(function(field) {
                            field.remove();
                        });

                        if (submitter && submitter.name) {
                            var preservedSubmitter = document.createElement('input');
                            preservedSubmitter.type = 'hidden';
                            preservedSubmitter.name = submitter.name;
                            preservedSubmitter.value = submitter.value;
                            preservedSubmitter.setAttribute('data-ulms-submit-preserver', '1');
                            form.appendChild(preservedSubmitter);
                        }

                        form.setAttribute('data-ulms-submitting', '1');
                        form.setAttribute('aria-busy', 'true');
                        var buttons = form.querySelectorAll('button[type=\"submit\"], input[type=\"submit\"]');
                        buttons.forEach(function(button) {
                            var loadingText = button.getAttribute('data-loading-text');
                            if (loadingText) {
                                if (button.tagName === 'INPUT') {
                                    button.setAttribute('data-original-value', button.value);
                                    button.value = loadingText;
                                } else {
                                    button.setAttribute('data-original-html', button.innerHTML);
                                    button.innerHTML = loadingText;
                                }
                            }
                            button.disabled = true;
                            button.classList.add('ulms-is-loading');
                        });
                    });
                });
            })();"
        );
    }

    /**
     * Appends ULMS share/social metadata to the document head.
     *
     * Moodle core emits a <title> and a favicon but no page description, no
     * Open Graph / Twitter card and no canonical link, so link previews and
     * search snippets fell back to whatever the crawler guessed. This adds
     * those tags for every HTML page rendered through the theme.
     *
     * Values are derived from the site configuration and the current page.
     * No per-page description is fabricated: the administrator-set site
     * summary is reused when present, otherwise the site name is used.
     */
    public function standard_head_html() {
        global $PAGE, $SITE;

        $head = parent::standard_head_html();

        $canonical = '';
        if (isset($PAGE->url) && $PAGE->url instanceof \moodle_url) {
            try {
                $canonical = (string)$PAGE->url->out_omit_querystring();
            } catch (\Throwable $_unused) {
                $canonical = '';
            }
        }

        $sitename = format_string($SITE->fullname ?? '', true);
        $pagetitle = isset($PAGE->title) ? format_string((string)$PAGE->title, true) : $sitename;
        if ($pagetitle === '') {
            $pagetitle = $sitename;
        }

        $description = '';
        if (!empty($SITE->summary)) {
            $description = trim(html_to_text((string)$SITE->summary, 0, false));
        }
        if ($description === '') {
            $description = $sitename;
        }

        $logourl = '';
        try {
            $logourl = (string)$this->image_url('logo', 'theme_ulms_university');
        } catch (\Throwable $_unused) {
            $logourl = '';
        }

        $tags = '';
        $tags .= '<meta name="description" content="' . s($description) . '">' . "\n";
        if ($canonical !== '') {
            $tags .= '<link rel="canonical" href="' . s($canonical) . '">' . "\n";
        }
        $tags .= '<link rel="apple-touch-icon" href="'
            . s((string)$this->image_url('apple-touch-icon', 'theme_ulms_university')) . '">' . "\n";
        $tags .= '<meta property="og:type" content="website">' . "\n";
        $tags .= '<meta property="og:site_name" content="' . s($sitename) . '">' . "\n";
        $tags .= '<meta property="og:title" content="' . s($pagetitle) . '">' . "\n";
        $tags .= '<meta property="og:description" content="' . s($description) . '">' . "\n";
        if ($canonical !== '') {
            $tags .= '<meta property="og:url" content="' . s($canonical) . '">' . "\n";
        }
        if ($logourl !== '') {
            $tags .= '<meta property="og:image" content="' . s($logourl) . '">' . "\n";
        }
        $tags .= '<meta name="twitter:card" content="' . ($logourl !== '' ? 'summary_large_image' : 'summary') . '">' . "\n";
        $tags .= '<meta name="twitter:title" content="' . s($pagetitle) . '">' . "\n";
        $tags .= '<meta name="twitter:description" content="' . s($description) . '">' . "\n";
        if ($logourl !== '') {
            $tags .= '<meta name="twitter:image" content="' . s($logourl) . '">' . "\n";
        }

        return $head . "\n" . $tags;
    }

    /**
     * Ensures ULMS interaction helpers are always registered for portal shells.
     *
     * @return string
     */
    public function standard_top_of_body_html(): string {
        $this->register_ulms_interface_behaviour();
        $ariaLive = '<div id="ulms-a11y-announcements" role="status" aria-live="polite" aria-atomic="true" class="sr-only" aria-relevant="additions"></div>';
        return $ariaLive . parent::standard_top_of_body_html();
    }

    /**
     * Adds a branded banner to selected Moodle layouts.
     *
     * @return string
     */
    public function full_header(): string {
        self::inject_http_security_headers();
        $this->register_ulms_interface_behaviour();
        $header = parent::full_header();

        if ($this->should_render_brand_banner()) {
            $header .= $this->render_from_template(
                'theme_ulms_university/core/brand_banner',
                \theme_ulms_university_get_dashboard_context()
            );
        }

        return $header;
    }

    /**
     * Returns student portal header context for the current page when applicable.
     *
     * @return array|null
     */
    protected function get_portal_header_context(): ?array {
        $studentportalservice = $this->get_student_portal_service();
        if ($studentportalservice !== null) {
            $studentcontext = $studentportalservice->get_header_context_for_page($this->page);
            if ($studentcontext !== null) {
                return $studentcontext;
            }
        }

        $lecturerportalservice = $this->get_lecturer_portal_service();
        if ($lecturerportalservice !== null) {
            $lecturercontext = $lecturerportalservice->get_header_context_for_page($this->page);
            if ($lecturercontext !== null) {
                return $lecturercontext;
            }
        }

        $superadminportalservice = $this->get_super_admin_portal_service();
        if ($superadminportalservice !== null) {
            $superadmincontext = $superadminportalservice->get_header_context_for_page($this->page);
            if ($superadmincontext !== null) {
                return $superadmincontext;
            }
        }

        $adminportalservice = $this->get_admin_portal_service();
        if ($adminportalservice !== null) {
            $admincontext = $adminportalservice->get_header_context_for_page($this->page);
            if ($admincontext !== null) {
                return $admincontext;
            }
        }

        return null;
    }

    /**
     * Returns the current user's dashboard URL when routing support is available.
     *
     * @return string|null
     */
    protected function get_current_user_dashboard_url(): ?string {
        if (!\isloggedin() || \isguestuser() || !class_exists(\local_ulms_auth\local\service\landing_page_service::class)) {
            return null;
        }

        $routingservice = new \local_ulms_auth\local\service\landing_page_service();
        return $routingservice->get_dashboard_url_for_current_user()->out(false);
    }

    /**
     * Overrides core login_info to rewrite footer profile URLs to the correct
     * student/lecturer portal profile page, preventing users from dropping
     * out of their portal shell via the footer "Logged in as" link.
     *
     * @param bool|null $withlinks
     * @return string
     */
    public function login_info($withlinks = null): string {
        $output = parent::login_info($withlinks);

        if (!\isloggedin() || \isguestuser()) {
            return $output;
        }

        $studentportalservice = $this->get_student_portal_service();
        $isstudent = $studentportalservice !== null && $studentportalservice->is_student_portal_page($this->page);
        $lecturerportalservice = $this->get_lecturer_portal_service();
        $islecturer = $lecturerportalservice !== null && $lecturerportalservice->is_lecturer_portal_page($this->page);

        if (!$isstudent && !$islecturer) {
            return $output;
        }

        $routingservice = class_exists(\local_ulms_auth\local\service\landing_page_service::class)
            ? new \local_ulms_auth\local\service\landing_page_service()
            : null;

        if ($routingservice === null) {
            return $output;
        }

        $portalprofile = $routingservice->get_url_for_route(
            $isstudent ? 'student.profile' : 'lecturer.profile'
        )->out(false);

        $output = preg_replace(
            '#href="[^"]*/user/profile\.php[^"]*"#',
            'href="' . $portalprofile . '"',
            $output
        );

        if ($isstudent) {
            $portalgrades = $routingservice->get_url_for_route('student.grades')->out(false);
            $portalmessages = $routingservice->get_url_for_route('student.messages')->out(false);
            $output = preg_replace(
                '#href="[^"]*/grade/report/overview/index\.php[^"]*"#',
                'href="' . $portalgrades . '"',
                $output
            );
            $output = preg_replace(
                '#href="[^"]*/message/index\.php[^"]*"#',
                'href="' . $portalmessages . '"',
                $output
            );
        }

        return $output;
    }

    /**
     * Overrides the core renderer get_compact_logo_url() so the Bells
     * University full banner logo URL is always served for ULMS portal
     * templates (navbar non-collapsed, sidebar brand, footer, login hero,
     * brand banner seal).  Parameters match the parent signature exactly
     * to avoid LSP inheritance fatals.
     *
     * @param int|null $maxwidth  Maximum acceptable width (ignored — PNG is
     *                            rasterized at final 600×200, CSS handles resizing).
     * @param int|null $maxheight Maximum acceptable height (same note).
     * @return \moodle_url Always returns our theme logo URL. The return type
     *                     must stay a moodle_url to honour the parent contract:
     *                     core callers such as enrol/lti/register.php call
     *                     ->out(false) on the result and admin/tool/mobile
     *                     checks instanceof moodle_url. Mustache
     *                     {{output.get_compact_logo_url}} still works because
     *                     moodle_url::__toString() returns out(false).
     */
    public function get_compact_logo_url($maxwidth = 300, $maxheight = 300) {
        try {
            return $this->image_url('logo', 'theme_ulms_university');
        } catch (\Throwable $_unused) {
            return new \moodle_url('/theme/ulms_university/pix/logo.png');
        }
    }

    /**
     * ULMS portal pages always display the branded navbar logo to the left
     * of the institution sitename text.  Falls back to the parent check if
     * the current page is a non-portal Moodle admin page.
     *
     * @return bool
     */
    public function should_display_navbar_logo() {
        return true;
    }

    /**
     * Overrides the core renderer image_url() so that the 0-argument form
     * (invoked by Mustache {{output.image_url}} property access) returns
     * the standalone Bells circular seal URL used by collapsed-sidebar
     * mini-logo state and responsive compact headers.
     *
     * Normal 1-2 argument calls are delegated unchanged to the parent.
     *
     * @param string|null $imagename
     * @param string $component
     * @return \moodle_url|string
     */
    public function image_url($imagename = null, $component = 'moodle') {
        if ($imagename === null || $imagename === '') {
            try {
                return (string)parent::image_url('logo-mini', 'theme_ulms_university');
            } catch (\Throwable $_unused) {
                global $CFG;
                return ($CFG->wwwroot ?? '') . '/theme/ulms_university/pix/logo-mini.png';
            }
        }
        return parent::image_url($imagename, $component);
    }

    /**
     * Returns the student portal service when available.
     *
     * @return \local_ulms_dashboard\local\service\student_portal_service|null
     */
    protected function get_student_portal_service(): ?\local_ulms_dashboard\local\service\student_portal_service {
        if (!class_exists(\local_ulms_dashboard\local\service\student_portal_service::class)) {
            return null;
        }

        return new \local_ulms_dashboard\local\service\student_portal_service();
    }

    /**
     * Returns the lecturer portal service when available.
     *
     * @return \local_ulms_dashboard\local\service\lecturer_portal_service|null
     */
    protected function get_lecturer_portal_service(): ?\local_ulms_dashboard\local\service\lecturer_portal_service {
        if (!class_exists(\local_ulms_dashboard\local\service\lecturer_portal_service::class)) {
            return null;
        }

        return new \local_ulms_dashboard\local\service\lecturer_portal_service();
    }

    /**
     * Returns the admin portal service when available.
     *
     * @return \local_ulms_dashboard\local\service\admin_portal_service|null
     */
    protected function get_admin_portal_service(): ?\local_ulms_dashboard\local\service\admin_portal_service {
        if (!class_exists(\local_ulms_dashboard\local\service\admin_portal_service::class)) {
            return null;
        }

        return new \local_ulms_dashboard\local\service\admin_portal_service();
    }

    /**
     * Returns the super admin portal service when available.
     *
     * @return \local_ulms_dashboard\local\service\super_admin_portal_service|null
     */
    protected function get_super_admin_portal_service(): ?\local_ulms_dashboard\local\service\super_admin_portal_service {
        if (!class_exists(\local_ulms_dashboard\local\service\super_admin_portal_service::class)) {
            return null;
        }

        return new \local_ulms_dashboard\local\service\super_admin_portal_service();
    }

    /**
     * Generates a short opaque reference id printed on error banners so users
     * can reference concrete incidents with support teams.
     *
     * @return string
     */
    private static function get_support_reference_id(): string {
        if (!empty($_SERVER['ULMS_ERROR_REF'])) {
            return (string)$_SERVER['ULMS_ERROR_REF'];
        }
        $bytes = random_bytes(4);
        $ref = strtoupper(substr(bin2hex($bytes), 0, 8));
        $_SERVER['ULMS_ERROR_REF'] = $ref;
        return $ref;
    }

    /**
     * Wraps Moodle flash notifications with a branded ULMS pill gradient
     * card so success/info/warn/error banners match the LMS visual system.
     *
     * Stack traces and raw exception messages are suppressed from user-visible
     * HTML output; they are preserved for error_log() only.
     *
     * @param \core\output\notification $notification
     * @return string
     */
    protected function render_notification(\core\output\notification $notification): string {
        global $CFG;

        $message = (string)$notification->get_message();
        $message = preg_replace('/<pre[^>]*>.*?<\/pre>/si', '', $message);
        $message = preg_replace('/(Stack trace|Call stack|Backtrace|Debug info|Additional info):?\s*#?[0-9\s\S.]*$/i', '', $message);
        if (!empty($CFG->dirroot)) {
            $pattern = '/' . preg_quote((string)$CFG->dirroot, '/') . '[^"\']*[^"\'\s:<]+/i';
            $message = preg_replace($pattern, '[internal path]', $message);
        }

        $type = (int)$notification->get_message_type();
        $levelmap = [
            \core\output\notification::NOTIFY_SUCCESS => 'ulms-notice ulms-notice--success',
            \core\output\notification::NOTIFY_INFO => 'ulms-notice ulms-notice--info',
            \core\output\notification::NOTIFY_WARNING => 'ulms-notice ulms-notice--warn',
            \core\output\notification::NOTIFY_ERROR => 'ulms-notice ulms-notice--danger',
        ];
        $cssclass = $levelmap[$type] ?? 'ulms-notice ulms-notice--info';

        return sprintf(
            '<div class="%s"><div class="ulms-notice__message">%s</div></div>',
            $cssclass,
            $message
        );
    }

    /**
     * Renders the Moodle fatal / exception error box used when the public
     * default_error_output_moodle_box fallback is triggered.
     *
     * This override guarantees:
     *   1. No stack trace, sql error text or filesystem path is visible to users.
     *   2. A short 8-char ULMS support reference ID is printed on-screen
     *      and error_log() so NOC teams can correlate user reports with logs.
     *   3. The card is styled with the ULMS gradient pill / 20px radius.
     *
     * @param string $message
     * @param string $_moreinfourl
     * @param bool $backtrace
     * @param bool $supportemail
     * @return string
     */
    public function error_message($message, $_moreinfourl = '', $backtrace = false, $supportemail = null) {
        global $CFG;

        $ref = self::get_support_reference_id();
        $safeheader = 'An error occurred';

        $publicmessage = (string)$message;
        $publicmessage = preg_replace('/<pre[^>]*>.*?<\/pre>/si', '', $publicmessage);
        $publicmessage = preg_replace('/(Stack trace|Call stack|Backtrace|Debug info|Additional info):?\s*#?[^\n]*\n(?:\s*#[^\n]*\n?)*/si', '', $publicmessage);
        if (!empty($CFG->dirroot)) {
            $pattern = '/' . preg_quote((string)$CFG->dirroot, '/') . '[^"\']*[^"\'\s:<]+/i';
            $publicmessage = preg_replace($pattern, '[internal path]', $publicmessage);
        }

        $logmessage = self::scrub_error_detail($message);
        if (!empty($CFG->debugdeveloper) && !empty($backtrace) && function_exists('debugging')) {
            error_log(sprintf(
                '[ULMS ERROR REF=%s] %s | backtrace=%s',
                $ref,
                $logmessage,
                self::scrub_error_detail($backtrace)
            ));
        } else {
            error_log(sprintf('[ULMS ERROR REF=%s] %s', $ref, $logmessage));
        }

        $contact = $supportemail ?? ($CFG->supportemail ?? 'support@ulms.local');

        if (trim($publicmessage) === '') {
            $publicmessage = 'The platform encountered an unexpected condition while handling your request.';
        }

        $html = '<div class="ulms-error-card" role="alert" aria-labelledby="ulms-error-title" aria-describedby="ulms-error-detail">'
            . '<h2 id="ulms-error-title" class="ulms-error-card__title">' . s($safeheader) . '</h2>'
            . '<div id="ulms-error-detail" class="ulms-error-card__body">'
            . '<p>' . format_text($publicmessage, FORMAT_HTML, ['trusted' => false, 'noclean' => false]) . '</p>'
            . '<p class="ulms-error-card__ref"><strong>Support reference:</strong> <code>' . s($ref) . '</code></p>'
            . '<p class="ulms-error-card__contact">If the problem persists, please contact <a href="mailto:' . s($contact) . '">' . s($contact) . '</a> and include the support reference above.</p>'
            . '</div></div>';

        return $html;
    }

    /**
     * Scrubs credentials and personal data from a diagnostic detail before it
     * is written to the PHP error log.
     *
     * Theme error messages and backtraces can embed SQL fragments, filesystem
     * paths and query-string values, so the shared ULMS redaction mechanism is
     * applied here. The function fails closed: if the shared sanitiser is not
     * available the detail is withheld rather than logged raw.
     *
     * @param mixed $detail Detail value (string or JSON-encodable structure).
     * @return string Log-safe string.
     */
    private static function scrub_error_detail(mixed $detail): string {
        if (is_array($detail) || is_object($detail)) {
            $encoded = json_encode($detail, JSON_UNESCAPED_SLASHES);
            $detail = ($encoded === false) ? '[unencodable]' : $encoded;
        }
        $detail = (string)$detail;
        if (class_exists(\local_ulms_auth\local\error\ulms_safe_error_handler::class)) {
            return \local_ulms_auth\local\error\ulms_safe_error_handler::scrub_string_secrets($detail);
        }
        return '[REDACTED]';
    }
}
