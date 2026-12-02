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

global $ULMS_REQUEST_START_MICROTIME;
if (!isset($ULMS_REQUEST_START_MICROTIME)) {
    $ULMS_REQUEST_START_MICROTIME = microtime(true);
}

if (!function_exists('local_ulms_dashboard_mark_request_start')) {
    function local_ulms_dashboard_mark_request_start(): void {
        global $ULMS_REQUEST_START_MICROTIME;
        if (!isset($ULMS_REQUEST_START_MICROTIME) || $ULMS_REQUEST_START_MICROTIME === null) {
            $ULMS_REQUEST_START_MICROTIME = microtime(true);
        }
    }
}

if (!function_exists('local_ulms_dashboard_register_x_render_time_shutdown')) {
    function local_ulms_dashboard_register_x_render_time_shutdown(): void {
        static $registered = false;
        if ($registered) {
            return;
        }
        $registered = true;
        if (PHP_SAPI === 'cli' || headers_sent()) {
            return;
        }
        register_shutdown_function(static function (): void {
            global $ULMS_REQUEST_START_MICROTIME;
            if (PHP_SAPI === 'cli' || headers_sent()) {
                return;
            }
            if (!isset($ULMS_REQUEST_START_MICROTIME) || !is_numeric($ULMS_REQUEST_START_MICROTIME)) {
                return;
            }
            $durationMs = (int)round((microtime(true) - (float)$ULMS_REQUEST_START_MICROTIME) * 1000);
            @header('X-ULMS-Render-Time: ' . $durationMs . 'ms');
        });
    }
}

if (!function_exists('local_ulms_dashboard_emit_x_render_time')) {
    function local_ulms_dashboard_emit_x_render_time(): void {
        global $ULMS_REQUEST_START_MICROTIME;
        if (PHP_SAPI === 'cli' || headers_sent()) {
            return;
        }
        if (!isset($ULMS_REQUEST_START_MICROTIME) || !is_numeric($ULMS_REQUEST_START_MICROTIME)) {
            return;
        }
        $durationMs = (int)round((microtime(true) - (float)$ULMS_REQUEST_START_MICROTIME) * 1000);
        @header('X-ULMS-Render-Time: ' . $durationMs . 'ms');
    }
}

/**
 * Prepares a ULMS dashboard page before service data is generated.
 *
 * @param \context $context
 * @param \moodle_url $url
 * @param string $title
 * @return void
 */
function local_ulms_dashboard_prepare_page(\context $context, \moodle_url $url, string $title): void {
    global $PAGE;

    $PAGE->set_context($context);
    $PAGE->set_url($url);
    $PAGE->set_title($title);
    $PAGE->set_heading($title);
    $PAGE->set_pagelayout('ulmsdashboard');
}

/**
 * Returns the portal service that should render management functionality for
 * the current authenticated user.
 *
 * Admin users stay in the admin portal. Super admins may open management
 * functionality while retaining the super admin portal shell and header.
 *
 * @return object
 */
function local_ulms_dashboard_get_management_portal_service(): object {
    $routingservice = new \local_ulms_auth\local\service\landing_page_service();

    if (isloggedin() && !isguestuser() && $routingservice->get_current_user_portal_key() === 'superadmin') {
        return new \local_ulms_dashboard\local\service\super_admin_portal_service();
    }

    return new \local_ulms_dashboard\local\service\admin_portal_service();
}

/**
 * Returns header context for management functionality based on the user's
 * portal identity.
 *
 * @param string $section
 * @return array<string, mixed>
 */
function local_ulms_dashboard_get_management_header_context(string $section): array {
    $portalservice = local_ulms_dashboard_get_management_portal_service();

    if ($portalservice instanceof \local_ulms_dashboard\local\service\super_admin_portal_service) {
        return $portalservice->get_header_context_for_management_section($section);
    }

    return $portalservice->get_header_context_for_section($section);
}

/**
 * Renders a reusable ULMS page header.
 *
 * @param array<string, mixed> $config
 * @return string
 */
function local_ulms_dashboard_render_page_header(array $config): string {
    static $cssemitted = false;
    $content = '';
    if (!$cssemitted) {
        $css = <<<'ULMSCSS'
.ulms-action-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:1rem}
.ulms-action-card{display:block;height:100%;padding:1.1rem 1.15rem;border:1px solid #e2e8f0;border-radius:12px;background:#f8fafc;color:inherit;text-decoration:none;transition:border-color .2s ease,box-shadow .2s ease;min-width:0}
.ulms-action-card:hover,.ulms-action-card:focus-visible{color:inherit;text-decoration:none;border-color:#94a3b8;box-shadow:0 1px 2px rgba(15,23,42,.04)}
.ulms-action-card__title{margin:0;font-size:1rem;font-weight:700}
.ulms-action-card__meta{margin-top:.45rem;color:#64748b;line-height:1.55}
.ulms-action-card__footer{margin-top:.85rem;font-weight:600;color:#0f4c81}
.ulms-action-card img,
.ulms-action-card__cover,
.ulms-action-card__cover img,
.ulms-action-card [class*="__cover"]{display:block;width:100%;max-width:100%;height:auto;aspect-ratio:16/9;object-fit:cover;border-radius:10px;overflow:hidden;margin:0 0 .85rem;background:#eef2f7}
.ulms-summary-cards__grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:.9rem}
.ulms-quick-access__grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:.9rem}
.ulms-panel__body>.ulms-action-grid{margin-top:.1rem}
@media (min-width:1400px){.ulms-action-grid{grid-template-columns:repeat(auto-fit,minmax(260px,1fr))}}
@media (max-width:991.98px){.ulms-action-grid{grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:.85rem}}
@media (max-width:767.98px){.ulms-action-grid{grid-template-columns:1fr;gap:.75rem}.ulms-action-card{padding:.95rem 1rem}}
@media (max-width:479.98px){.ulms-action-card{padding:.85rem .9rem;border-radius:10px}.ulms-action-card__cover,.ulms-action-card img{aspect-ratio:4/3}}
ULMSCSS;
        $content .= html_writer::tag('style', $css, ['data-ulms-inline' => 'cards-responsive']);
        $tilecss = <<<'ULMSTILECSS'
.ulms-tiles{display:grid;gap:.9rem;margin:0 0 1.1rem 0}
.ulms-programme-tile{padding:1.25rem 1.35rem;border-radius:14px;background:linear-gradient(135deg,#f0f6ff 0%,#eef4ff 100%);border:1px solid #dbeafe;position:relative;overflow:hidden}
.ulms-programme-tile__body{display:flex;flex-direction:column;gap:.55rem}
.ulms-programme-tile__title{margin:0;font-size:1.25rem;font-weight:800;color:#0f172a}
.ulms-programme-tile__meta{margin:0;color:#475569;line-height:1.55;font-size:.96rem}
.ulms-programme-tile__footer{font-weight:600;color:#1d4ed8;margin-top:.2rem;font-size:.95rem}
.ulms-programme-tile__action{margin-top:.35rem}
.ulms-action-card__footer[data-ulms-raw="1"] form{display:inline-block}
.ulms-enroled-badge{display:inline-block;padding:.12rem .55rem;background:#dcfce7;color:#166534;border-radius:999px;font-size:.82rem;font-weight:700}
.ulms-enroled-sep{display:inline-block;color:#94a3b8;font-weight:500}
.ulms-enrol-link{color:#0f4c81;font-weight:600;text-decoration:underline;white-space:nowrap}
.ulms-enroled-line{display:inline-flex;flex-wrap:nowrap;gap:.45rem;align-items:center;white-space:nowrap;margin:0;padding:0}
.ulms-action-card__footer[data-ulms-raw="1"]{display:flex;flex-wrap:wrap;gap:.55rem;align-items:center}
ULMSTILECSS;
        $content .= html_writer::tag('style', $tilecss, ['data-ulms-inline' => 'programme-tile-enrol']);
        $assigncss = <<<'ULMSASSIGNCSS'
.ulms-course-groups{display:grid;gap:.9rem;margin-top:.1rem}
.ulms-course-group{border:1px solid #e2e8f0;border-radius:14px;background:#f8fafc;overflow:hidden;transition:border-color .2s ease,box-shadow .2s ease}
.ulms-course-group:hover{border-color:#94a3b8;box-shadow:0 2px 6px rgba(15,23,42,.05)}
.ulms-course-group__toplink{display:block;color:inherit;text-decoration:none}
.ulms-course-group__toplink:hover{color:inherit;text-decoration:none}
.ulms-course-group__header{display:flex;gap:1rem;align-items:flex-start;justify-content:space-between;padding:1rem 1.1rem 1rem 1.1rem;border-bottom:1px solid #eef2f7;background:linear-gradient(135deg,#f8fafc 0%,#f1f5f9 100%)}
.ulms-course-group__head{min-width:0;flex:1}
.ulms-course-group__title{margin:0;font-size:1.02rem;font-weight:700;color:#0f172a;line-height:1.35}
.ulms-course-group__meta{margin-top:.35rem;color:#475569;line-height:1.55;font-size:.9rem}
.ulms-course-group__badges{display:flex;gap:.35rem;flex-wrap:wrap;align-items:center;justify-content:flex-end;flex:0 0 auto}
.ulms-course-group__list{list-style:none;margin:0;padding:.55rem .75rem .85rem}
.ulms-course-group__subitem{padding:.65rem .5rem;border-top:1px dashed #e2e8f0}
.ulms-course-group__subitem:first-child{border-top:none}
.ulms-course-group__subitem-title{display:block;font-weight:600;color:#0f172a;text-decoration:none;font-size:.95rem;line-height:1.35}
.ulms-course-group__subitem-title:hover{color:#1d4ed8;text-decoration:underline}
.ulms-course-group__subitem-meta{margin-top:.3rem;color:#64748b;font-size:.85rem;line-height:1.5}
.ulms-course-group__empty{padding:1rem 1.1rem;color:#475569;font-style:italic;font-size:.88rem}
.ulms-coursestat{display:inline-flex;align-items:center;padding:.25rem .6rem;border-radius:999px;font-size:.78rem;font-weight:700;line-height:1}
.ulms-coursestat--zero{background:#f1f5f9;color:#475569;font-weight:600}
.ulms-coursestat--open{background:#dbeafe;color:#1e40af}
.ulms-coursestat--duesoon{background:#fef3c7;color:#92400e}
.ulms-coursestat--duesoon7{background:#ede9fe;color:#5b21b6}
.ulms-coursestat--overdue{background:#fee2e2;color:#991b1b}
.ulms-coursestat--submitted{background:#dcfce7;color:#166534}
.ulms-assignstatus{display:inline-flex;align-items:center;padding:.08rem .42rem;border-radius:6px;font-size:.78rem;font-weight:700;line-height:1.4}
.ulms-assignstatus--open{background:#e0f2fe;color:#075985}
.ulms-assignstatus--duesoon{background:#fef3c7;color:#92400e}
.ulms-assignstatus--overdue{background:#fee2e2;color:#991b1b}
.ulms-assignstatus--submitted{background:#dcfce7;color:#166534}
.ulms-assignstatus--graded{background:#e0e7ff;color:#3730a3}
.ulms-quizstatus{display:inline-flex;align-items:center;padding:.08rem .45rem;border-radius:6px;font-size:.78rem;font-weight:700;line-height:1.4}
.ulms-quizstatus--notyetopen{background:#f1f5f9;color:#475569}
.ulms-quizstatus--open{background:#e0f2fe;color:#075985}
.ulms-quizstatus--inprogress{background:#fef3c7;color:#92400e}
.ulms-quizstatus--completed{background:#ede9fe;color:#4c1d95}
.ulms-quizstatus--closed{background:#fee2e2;color:#991b1b}
.ulms-quizstatus--graded{background:#dcfce7;color:#166534}
.ulms-quizmeta{display:inline-flex;align-items:center;padding:.05rem .4rem;border-radius:6px;font-size:.78rem;font-weight:600;line-height:1.4;background:#f1f5f9;color:#334155}
.ulms-quizmeta--time{background:#e0f2fe;color:#0c4a6e}
.ulms-quizmeta--attempts{background:#ede9fe;color:#4c1d95}
.ulms-examstatus{display:inline-flex;align-items:center;padding:.08rem .45rem;border-radius:6px;font-size:.78rem;font-weight:700;line-height:1.4}
.ulms-examstatus--upcoming{background:#f1f5f9;color:#475569}
.ulms-examstatus--open{background:#e0f2fe;color:#075985}
.ulms-examstatus--inprogress{background:#fef3c7;color:#92400e}
.ulms-examstatus--submitted{background:#ede9fe;color:#4c1d95}
.ulms-examstatus--missed{background:#fee2e2;color:#991b1b}
.ulms-examstatus--graded{background:#dcfce7;color:#166534}
.ulms-exammeta{display:inline-flex;align-items:center;padding:.05rem .4rem;border-radius:6px;font-size:.78rem;font-weight:600;line-height:1.4;background:#f1f5f9;color:#334155}
.ulms-exammeta--duration{background:#e0f2fe;color:#0c4a6e}
.ulms-exammeta--pass{background:#fef3c7;color:#92400e}
.ulms-gradestatus{display:inline-flex;align-items:center;padding:.08rem .45rem;border-radius:6px;font-size:.78rem;font-weight:700;line-height:1.4}
.ulms-gradestatus--graded{background:#dcfce7;color:#166534}
.ulms-gradestatus--submitted{background:#ede9fe;color:#4c1d95}
.ulms-gradestatus--inprogress{background:#fef3c7;color:#92400e}
.ulms-gradestatus--missing{background:#fee2e2;color:#991b1b}
.ulms-gradestatus--pending{background:#e0f2fe;color:#075985}
.ulms-gradestatus--dropped{background:#f1f5f9;color:#475569}
.ulms-grademeta{display:inline-flex;align-items:center;padding:.05rem .4rem;border-radius:6px;font-size:.78rem;font-weight:600;line-height:1.4;background:#f1f5f9;color:#334155}
.ulms-grademeta--letter{background:#ede9fe;color:#4c1d95}
.ulms-grademeta--weight{background:#f0fdf4;color:#166534}
.ulms-progressstatus{display:inline-flex;align-items:center;padding:.08rem .45rem;border-radius:6px;font-size:.78rem;font-weight:700;line-height:1.4}
.ulms-progressstatus--completed{background:#dcfce7;color:#166534}
.ulms-progressstatus--inprogress{background:#e0f2fe;color:#075985}
.ulms-progressstatus--pending{background:#f1f5f9;color:#475569}
.ulms-progressstatus--overdue{background:#fee2e2;color:#991b1b}
.ulms-progressstatus--incomplete{background:#fef3c7;color:#92400e}
.ulms-progressstatus--excluded{background:#f1f5f9;color:#475569}
.ulms-progressmeta{display:inline-flex;align-items:center;padding:.05rem .4rem;border-radius:6px;font-size:.78rem;font-weight:600;line-height:1.4;background:#f1f5f9;color:#334155}
.ulms-progressmeta--type{background:#eff6ff;color:#1e40af}
.ulms-progressmeta--due{background:#fff7ed;color:#9a3412}
.ulms-progressmeta--pct{background:#f0fdf4;color:#166534}
.ulms-progress-track{position:relative;width:100%;height:8px;background:#e2e8f0;border-radius:9999px;overflow:hidden;flex-shrink:0}
.ulms-progress-fill{position:absolute;left:0;top:0;bottom:0;border-radius:9999px;transition:width .3s ease}
.ulms-progress-bar--complete{background:linear-gradient(90deg,#22c55e 0%,#16a34a 100%)}
.ulms-progress-bar--progress{background:linear-gradient(90deg,#0ea5e9 0%,#2563eb 100%)}
.ulms-progress-bar--start{background:linear-gradient(90deg,#cbd5e1 0%,#94a3b8 100%)}
.ulms-progress-bar--overdue{background:linear-gradient(90deg,#f87171 0%,#dc2626 100%)}
.ulms-timetablestatus{display:inline-flex;align-items:center;padding:.08rem .45rem;border-radius:6px;font-size:.78rem;font-weight:700;line-height:1.4}
.ulms-timetablestatus--live{background:#fee2e2;color:#991b1b}
.ulms-timetablestatus--starting{background:#fef3c7;color:#92400e}
.ulms-timetablestatus--upcoming{background:#f1f5f9;color:#475569}
.ulms-timetablestatus--completed{background:#dcfce7;color:#166534}
.ulms-timetablestatus--missed{background:#e5e7eb;color:#374151}
.ulms-timetablestatus--cancelled{background:#f1f5f9;color:#475569}
.ulms-timetablemeta{display:inline-flex;align-items:center;padding:.05rem .4rem;border-radius:6px;font-size:.78rem;font-weight:600;line-height:1.4;background:#f1f5f9;color:#334155}
.ulms-timetablemeta--time{background:#e0e7ff;color:#3730a3}
.ulms-timetablemeta--location{background:#eff6ff;color:#1e40af}
.ulms-timetablemeta--delivery-lecture{background:#dcfce7;color:#166534}
.ulms-timetablemeta--delivery-tutorial{background:#e0f2fe;color:#075985}
.ulms-timetablemeta--delivery-lab{background:#fef3c7;color:#92400e}
.ulms-timetablemeta--delivery-seminar{background:#ede9fe;color:#4c1d95}
.ulms-timetablemeta--delivery-workshop{background:#fce7f3;color:#9d174d}
.ulms-timetablemeta--delivery-officehour{background:#f1f5f9;color:#334155}
.ulms-timetablemeta--delivery-onlinelive{background:#fee2e2;color:#991b1b}
.ulms-timetablemeta--joinlive{background:#0ea5e9;color:#fff;font-weight:700}
.ulms-coursestat--att-absent{background:#fee2e2;color:#991b1b}
.ulms-coursestat--att-late{background:#fef3c7;color:#92400e}
.ulms-coursestat--att-present{background:#dcfce7;color:#166534}
.ulms-coursestat--att-excused{background:#f1f5f9;color:#475569}
.ulms-coursestat--att-zero{background:#f1f5f9;color:#475569}
.ulms-attendancestatus{display:inline-flex;align-items:center;padding:.08rem .45rem;border-radius:6px;font-size:.78rem;font-weight:700;line-height:1.4}
.ulms-attendancestatus--present{background:#dcfce7;color:#166534}
.ulms-attendancestatus--late{background:#fef3c7;color:#92400e}
.ulms-attendancestatus--absent{background:#fee2e2;color:#991b1b}
.ulms-attendancestatus--excused{background:#f1f5f9;color:#475569}
.ulms-attendancemeta{display:inline-flex;align-items:center;padding:.05rem .4rem;border-radius:6px;font-size:.78rem;font-weight:600;line-height:1.4;background:#f1f5f9;color:#334155}
.ulms-attendancemeta--rate{background:#f0fdf4;color:#166534}
.ulms-attendancemeta--rate-low{background:#fee2e2;color:#991b1b}
.ulms-attendancemeta--rate-mid{background:#fef3c7;color:#92400e}
.ulms-attendance-track{position:relative;width:100%;height:8px;background:#e2e8f0;border-radius:9999px;overflow:hidden;flex-shrink:0}
.ulms-attendance-fill{position:absolute;left:0;top:0;bottom:0;border-radius:9999px}
.ulms-attendance-bar--present{background:linear-gradient(90deg,#22c55e 0%,#16a34a 100%)}
.ulms-attendance-bar--mid{background:linear-gradient(90deg,#f59e0b 0%,#d97706 100%)}
.ulms-attendance-bar--low{background:linear-gradient(90deg,#f87171 0%,#dc2626 100%)}
@media (max-width:640px){.ulms-course-group__header{flex-direction:column;gap:.55rem}.ulms-course-group__badges{justify-content:flex-start}}
ULMSASSIGNCSS;
        $content .= html_writer::tag('style', $assigncss, ['data-ulms-inline' => 'course-assignments-grouped']);
        $cssemitted = true;
    }
    $eyebrow = (string)($config['eyebrow'] ?? '');
    $title = (string)($config['title'] ?? '');
    $meta = (string)($config['meta'] ?? '');
    $actions = $config['actions'] ?? [];
    $navitems = $config['navitems'] ?? [];

    $content .= html_writer::start_div('ulms-page-header');
    if ($eyebrow !== '') {
        $content .= html_writer::tag('div', format_string($eyebrow), ['class' => 'ulms-page-header__eyebrow']);
    }

    $content .= html_writer::start_div('ulms-page-header__content');
    $content .= html_writer::start_div('ulms-page-header__main');
    $content .= html_writer::tag('h1', format_string($title), ['class' => 'ulms-page-header__title']);
    if ($meta !== '') {
        $content .= html_writer::tag('p', format_string($meta), ['class' => 'ulms-page-header__meta']);
    }
    $content .= html_writer::end_div();

    if (!empty($actions)) {
        $buttons = [];
        foreach ($actions as $action) {
            $label = (string)($action['label'] ?? '');
            $url = $action['url'] ?? null;
            $class = (string)($action['class'] ?? 'btn btn-outline-secondary');
            if ($label === '' || $url === null) {
                continue;
            }
            $attributes = ['class' => $class];
            foreach (($action['attributes'] ?? []) as $name => $value) {
                $attributes[(string)$name] = (string)$value;
            }
            $buttons[] = html_writer::link($url, format_string($label), $attributes);
        }
        if (!empty($buttons)) {
            $content .= html_writer::div(implode('', $buttons), 'ulms-page-header__actions');
        }
    }
    $content .= html_writer::end_div();

    if (!empty($navitems)) {
        $links = [];
        foreach ($navitems as $item) {
            $label = (string)($item['label'] ?? '');
            $url = $item['url'] ?? null;
            $active = !empty($item['active']);
            if ($label === '') {
                continue;
            }

            if ($url === null) {
                // No destination = not navigation. These are meta/status values
                // (e.g. the dashboard's current academic period, course count and
                // progress), so they are rendered with the non-interactive
                // `ulms-chip` class instead of the button-like `ulms-nav-pill`
                // (§3 "narrow rounded badges", §5 "pills reserved for short
                // status", §8 "remove oversized status pills"). This follows the
                // established convention that only a real <a> destination carries
                // `ulms-nav-pill` (see AC11 in the lecturer-portal refactor spec).
                $links[] = html_writer::tag('span', format_string($label), ['class' => 'ulms-chip']);
            } else if ($active) {
                $links[] = html_writer::tag('span', format_string($label), ['class' => 'ulms-nav-pill ulms-nav-pill--active']);
            } else {
                $links[] = html_writer::link($url, format_string($label), ['class' => 'ulms-nav-pill']);
            }
        }
        if (!empty($links)) {
            $content .= html_writer::div(implode('', $links), 'ulms-page-header__nav ulms-nav-pills');
        }
    }

    $content .= html_writer::end_div();
    return $content;
}

/**
 * Normalises a summary-card value into trimmed, non-empty parts.
 *
 * Comma-separated values (for example a list of enabled authentication plugins)
 * are split so they can be presented as individual chips instead of one long
 * wrapped string.
 *
 * @param string $value
 * @return array<int, string>
 */
function local_ulms_dashboard_split_summary_card_value(string $value): array {
    $parts = array_map('trim', explode(',', $value));
    $parts = array_values(array_filter($parts, static function(string $part): bool {
        return $part !== '';
    }));

    return $parts === [] ? [trim($value)] : $parts;
}

/**
 * Infers a presentation variant for a summary card that does not declare one.
 *
 * Numerical and percentage metrics keep the large numeric treatment. Values that
 * are clearly long textual configuration strings (or comma-separated lists of
 * enabled services) are presented as text or chip lists so long configuration
 * values never render as oversized, awkwardly wrapped numbers (spec §7).
 *
 * @param string $value
 * @return string One of numeric, percent, status, text or list.
 */
function local_ulms_dashboard_infer_summary_card_variant(string $value): string {
    $plain = trim($value);
    if ($plain === '') {
        return 'numeric';
    }

    // Plain numbers, ratios and percentages stay as metrics (e.g. "10", "3 / 10", "42%").
    if (preg_match('/^[+-]?\d[\d,.\s\/]*%?$/', $plain) === 1) {
        return str_ends_with($plain, '%') ? 'percent' : 'numeric';
    }

    // Only genuinely long, non-numeric strings are reclassified; short values keep
    // the existing numeric treatment so unchanged callers render exactly as before.
    if (core_text::strlen($plain) > 18) {
        return count(local_ulms_dashboard_split_summary_card_value($plain)) > 1 ? 'list' : 'text';
    }

    return 'numeric';
}

/**
 * Renders a summary KPI grid.
 *
 * Each card accepts an optional "variant" (numeric, percent, status, text or
 * list). When omitted the variant is inferred from the value so long textual
 * configuration values never appear as oversized metric typography.
 *
 * @param array<int, array<string, mixed>> $cards
 * @return string
 */
function local_ulms_dashboard_render_summary_cards(array $cards): string {
    if (empty($cards)) {
        return '';
    }

    $allowedvariants = ['numeric', 'percent', 'status', 'text', 'list'];

    $content = html_writer::start_div('ulms-kpi-grid');
    foreach ($cards as $card) {
        $rawvalue = (string)($card['value'] ?? '');
        $variant = isset($card['variant']) ? (string)$card['variant'] : null;
        if ($variant === null || !in_array($variant, $allowedvariants, true)) {
            $variant = local_ulms_dashboard_infer_summary_card_variant($rawvalue);
        }

        $content .= html_writer::start_div('ulms-kpi-card ulms-kpi-card--' . $variant);
        $content .= html_writer::tag('span', format_string((string)($card['label'] ?? '')), ['class' => 'ulms-kpi-card__label']);

        if ($variant === 'list') {
            $content .= html_writer::start_div('ulms-kpi-card__value ulms-kpi-card__value--list');
            foreach (local_ulms_dashboard_split_summary_card_value($rawvalue) as $item) {
                $content .= html_writer::span(format_string($item), 'ulms-chip');
            }
            $content .= html_writer::end_div();
        } else {
            $content .= html_writer::tag('strong', format_string($rawvalue), ['class' => 'ulms-kpi-card__value']);
        }

        if (!empty($card['description'])) {
            $content .= html_writer::tag('p', format_string((string)$card['description']), ['class' => 'ulms-kpi-card__meta']);
        }
        $content .= html_writer::end_div();
    }
    $content .= html_writer::end_div();

    return $content;
}

/**
 * Renders a single programme tile banner placed above the catalogue cards.
 *
 * @param array<string, mixed> $tile
 * @return string
 */
function local_ulms_dashboard_render_programme_tile(array $tile): string {
    global $USER;

    $title = (string)($tile['title'] ?? '');
    $meta = (string)($tile['meta'] ?? '');
    $footer = (string)($tile['footer'] ?? '');
    $bulkurl = (string)($tile['bulkurl'] ?? '');
    $showbulk = !empty($tile['showbulk']);

    $content = html_writer::start_div('ulms-programme-tile');
    $content .= html_writer::start_div('ulms-programme-tile__body');
    $content .= html_writer::tag('h2', format_string($title), ['class' => 'ulms-programme-tile__title']);
    if ($meta !== '') {
        $content .= html_writer::tag('p', format_string($meta), ['class' => 'ulms-programme-tile__meta']);
    }
    if ($footer !== '') {
        $content .= html_writer::tag('div', format_string($footer), ['class' => 'ulms-programme-tile__footer']);
    }
    if ($showbulk && $bulkurl !== '' && !empty($USER->sesskey)) {
        $buttonsp = get_string('studentcatalogbulkenrol', 'local_ulms_dashboard');
        $form = <<<ULMSFORM
<form method="post" action="{$bulkurl}" style="margin:0;display:inline-block">
<input type="hidden" name="sesskey" value="{$USER->sesskey}">
<input type="hidden" name="bulk" value="1">
<input type="hidden" name="courseid" value="0">
<button type="submit" class="btn btn-primary">{$buttonsp}</button>
</form>
ULMSFORM;
        $content .= html_writer::div($form, 'ulms-programme-tile__action');
    }
    $content .= html_writer::end_div();
    $content .= html_writer::end_div();

    return $content;
}

/**
 * Renders a panel using a small set of shared content types.
 *
 * @param array<string, mixed> $panel
 * @return string
 */
function local_ulms_dashboard_render_panel(array $panel): string {
    // Spec §5: one primary surface per logical card. A panel whose body is a grid
    // or list of surface items (.ulms-action-card, .ulms-list__item,
    // .ulms-course-group, .ulms-programme-tile) must not itself be a surface, or
    // the page shows a "card inside a card". Such panels therefore render as a
    // borderless .ulms-section so each item is the only surface. Panels whose body
    // is flowing content ('definition' / 'html') keep the bordered .ulms-panel
    // surface, as does a panel with no items (it shows only an empty-state).
    // An explicit 'surface' => true/false always wins over the default.
    $style = (string)($panel['style'] ?? 'cards');
    $items = $panel['items'] ?? [];
    $tiles = $panel['tiles'] ?? [];
    $surfacefulstyles = ['cards', 'list', 'coursegroups'];
    $hassurfacecontent = !empty($tiles)
        || (!empty($items) && in_array($style, $surfacefulstyles, true));
    if (array_key_exists('surface', $panel)) {
        $sectiononly = $panel['surface'] === false;
    } else {
        $sectiononly = $hassurfacecontent;
    }
    $variant = !empty($panel['soft']) ? ' ulms-panel--soft' : '';
    $content = html_writer::start_div($sectiononly ? 'ulms-section' : ('ulms-panel' . $variant));
    $content .= html_writer::start_div('ulms-panel__header');
    $content .= html_writer::start_div();
    $content .= html_writer::tag('h2', format_string((string)($panel['title'] ?? '')), ['class' => 'ulms-panel__title']);
    if (!empty($panel['subtitle'])) {
        $content .= html_writer::tag('p', format_string((string)$panel['subtitle']), ['class' => 'ulms-panel__subtitle']);
    }
    $content .= html_writer::end_div();
    $content .= html_writer::end_div();
    $content .= html_writer::start_div('ulms-panel__body');

    if (!empty($tiles)) {
        $tileshtml = '';
        foreach ($tiles as $tile) {
            $tileshtml .= local_ulms_dashboard_render_programme_tile($tile);
        }
        $content .= html_writer::div($tileshtml, 'ulms-tiles');
    }

    if (empty($items) && !empty($panel['emptytitle'])) {
        $content .= html_writer::div(
            html_writer::tag('h3', format_string((string)$panel['emptytitle']), ['class' => 'ulms-empty-state__title']) .
            html_writer::tag('p', format_string((string)($panel['emptydesc'] ?? '')), ['class' => 'ulms-empty-state__meta']),
            'ulms-empty-state'
        );
        $content .= html_writer::end_div();
        $content .= html_writer::end_div();
        return $content;
    }

    if ($style === 'list') {
        $rows = [];
        foreach ($items as $item) {
            $title = format_string((string)($item['title'] ?? $item['label'] ?? ''));
            $meta = !empty($item['meta_raw'])
                ? (string)($item['meta'] ?? '')
                : format_string((string)($item['meta'] ?? ''));
            $body = !empty($item['url'])
                ? html_writer::link($item['url'], $title, ['class' => 'ulms-list__title'])
                : html_writer::div($title, 'ulms-list__title');
            if ($meta !== '') {
                $body .= html_writer::div($meta, 'ulms-list__meta');
            }
            $rows[] = html_writer::tag('li', $body, ['class' => 'ulms-list__item']);
        }
        $content .= html_writer::tag('ul', implode('', $rows), ['class' => 'ulms-list']);
    } else if ($style === 'coursegroups') {
        $cards = [];
        foreach ($items as $item) {
            $title = format_string((string)($item['title'] ?? ''));
            $meta = format_string((string)($item['meta'] ?? ''));
            $badge = (string)($item['badgehtml'] ?? '');
            $assignments = (array)($item['assignments'] ?? []);
            $headerinner = html_writer::tag('div', $title, ['class' => 'ulms-course-group__title']);
            if ($meta !== '') {
                $headerinner .= html_writer::tag('div', $meta, ['class' => 'ulms-course-group__meta']);
            }
            $headerleft = html_writer::div($headerinner, 'ulms-course-group__head');
            $headerright = $badge !== ''
                ? html_writer::div($badge, 'ulms-course-group__badges')
                : '';
            $header = html_writer::div($headerleft . $headerright, 'ulms-course-group__header');
            if (!empty($item['url'])) {
                $header = html_writer::link($item['url'], $header, ['class' => 'ulms-course-group__toplink', 'aria-label' => $title]);
            }

            $subrows = [];
            foreach ($assignments as $s) {
                $stitle = format_string((string)($s['title'] ?? ''));
                $smeta = !empty($s['meta_raw'])
                    ? (string)($s['meta'] ?? '')
                    : format_string((string)($s['meta'] ?? ''));
                if (!empty($s['url'])) {
                    $sbody = html_writer::link($s['url'], $stitle, ['class' => 'ulms-course-group__subitem-title']);
                } else {
                    $sbody = html_writer::div($stitle, 'ulms-course-group__subitem-title');
                }
                if ($smeta !== '') {
                    $sbody .= html_writer::div($smeta, 'ulms-course-group__subitem-meta');
                }
                $subrows[] = html_writer::tag('li', $sbody, ['class' => 'ulms-course-group__subitem']);
            }
            $sublist = !empty($subrows)
                ? html_writer::tag('ul', implode('', $subrows), ['class' => 'ulms-course-group__list'])
                : html_writer::div(
                    !empty($item['sublistempty']) ? s($item['sublistempty']) : get_string('studentassignmentsnoassignmentscourse', 'local_ulms_dashboard'),
                    'ulms-course-group__empty'
                );
            $body = $header . $sublist;
            if (!empty($item['footer'])) {
                $body .= html_writer::tag('div', (string)$item['footer'], ['class' => 'ulms-course-group__footer', 'data-ulms-raw' => '1']);
            }
            $cards[] = html_writer::div($body, 'ulms-course-group');
        }
        $content .= html_writer::div(implode('', $cards), 'ulms-course-groups');
    } else if ($style === 'definition') {
        $rows = [];
        foreach ($items as $item) {
            $rows[] = html_writer::tag('dt', format_string((string)($item['label'] ?? '')), ['class' => 'col-sm-4']) .
                html_writer::tag('dd', format_string((string)($item['value'] ?? '')), ['class' => 'col-sm-8']);
        }
        $content .= html_writer::tag('dl', implode('', $rows), ['class' => 'row']);
    } else if ($style === 'html') {
        $content .= (string)($panel['html'] ?? '');
    } else {
        $cards = [];
        foreach ($items as $item) {
            $cardbody = html_writer::tag('div', format_string((string)($item['title'] ?? $item['label'] ?? '')), ['class' => 'ulms-action-card__title']);
            if (!empty($item['meta'])) {
                $cardbody .= html_writer::tag('div', (string)$item['meta'], ['class' => 'ulms-action-card__meta']);
            }
            if (!empty($item['footer'])) {
                $cardbody .= html_writer::tag('div', (string)$item['footer'], ['class' => 'ulms-action-card__footer', 'data-ulms-raw' => '1']);
            }

            $class = 'ulms-action-card';
            $cards[] = !empty($item['url'])
                ? html_writer::link($item['url'], $cardbody, ['class' => $class])
                : html_writer::div($cardbody, $class);
        }
        $content .= html_writer::div(implode('', $cards), 'ulms-action-grid');
    }

    $content .= html_writer::end_div();
    $content .= html_writer::end_div();

    return $content;
}

/**
 * Opens the canonical ULMS dashboard shell wrapper that provides consistent
 * vertical spacing between page sections. Safe to call multiple times; the
 * depth guard prevents double-wrapping.
 *
 * @return void
 */
function local_ulms_dashboard_start_shell_wrap(): void {
    $depth =& local_ulms_dashboard_shell_depth();
    if ($depth <= 0) {
        echo html_writer::start_div('ulms-dashboard-shell');
    }
    $depth++;
}

/**
 * Closes the canonical ULMS dashboard shell wrapper. Must be paired with
 * local_ulms_dashboard_start_shell_wrap(). The depth guard prevents closing
 * the wrapper more times than it was opened.
 *
 * @return void
 */
function local_ulms_dashboard_end_shell_wrap(): void {
    $depth =& local_ulms_dashboard_shell_depth();
    $depth = max(0, $depth - 1);
    if ($depth === 0) {
        echo html_writer::end_div();
    }
}

/**
 * Shared shell wrapper depth counter (private helper).
 *
 * @return int
 */
function &local_ulms_dashboard_shell_depth(): int {
    static $depth = 0;
    return $depth;
}

/**
 * D2 dedup — Renders the canonical role-portal pipeline used by
 * student_portal.php, admin_portal.php and super_admin.php.  Encapsulates
 * the 17-line identical sequence (OUTPUT header → page header → shell
 * wrap → summary cards → main panel → secondary panels → shell close
 * → footer).  Each controller stays under ~20 lines.
 *
 * Usage from a controller:
 *   local_ulms_dashboard_render_role_portal_page(
 *       $portalserviceclass,
 *       $view,
 *       fn() => $overviewservice->get_admin_overview_data($view)
 *   );
 *
 * @param string   $portalserviceclass Fully qualified class name of the role
 *                                     portal service (used to instantiate and
 *                                     call get_header_context_for_section()).
 * @param string   $view               Current view/section slug (e.g.
 *                                     'courses', 'dashboard').
 * @param callable $datafetcher        Signature: () : array{summarycards?:array, mainpanel?:array, secondarypanels?:array}
 *                                     Callback that returns the overview data.
 * @param callable|null $headermapper  Optional header transformer.
 *                                     Signature: (array $headercontext):array
 *                                     If supplied, its return value is passed
 *                                     to local_ulms_dashboard_render_page_header()
 *                                     instead of the raw service header.
 *                                     Used by the student portal to inject
 *                                     the fixed student eyebrow.
 * @return void
 */
function local_ulms_dashboard_render_role_portal_page(
    string $portalserviceclass,
    string $view,
    callable $datafetcher,
    ?callable $headermapper = null
): void {
    global $OUTPUT;

    $portalservice = new $portalserviceclass();
    $data = $datafetcher();

    echo $OUTPUT->header();

    $headercontext = $portalservice->get_header_context_for_section($view);
    if ($headermapper !== null) {
        $headercontext = $headermapper($headercontext);
    }
    echo local_ulms_dashboard_render_page_header($headercontext);

    local_ulms_dashboard_start_shell_wrap();
    echo local_ulms_dashboard_render_summary_cards($data['summarycards'] ?? []);
    echo local_ulms_dashboard_render_panel($data['mainpanel'] ?? []);

    if (!empty($data['secondarypanels'])) {
        echo html_writer::start_div('ulms-layout-grid');
        foreach ($data['secondarypanels'] as $panel) {
            echo local_ulms_dashboard_render_panel($panel);
        }
        echo html_writer::end_div();
    }

    local_ulms_dashboard_end_shell_wrap();
    echo $OUTPUT->footer();
}

/**
 * Recursively scrubs sensitive PII fields from log payloads to prevent credential
 * leakage into `error_log`. Operates on both array payloads:
 *  • Scrubs keys matching: password, token, api[_-]?key, secret, apikey,
 *    auth, cookie, session, email, idnumber, phone, address, ssn, sin,
 *    (case-insensitive).
 *  • Replaces scalar values with '[REDACTED]' and preserves structure.
 *
 * @param mixed $data
 * @return mixed
 */
function local_ulms_dashboard_scrub_sensitive_details(mixed $data): mixed {
    $pattern = '/(password|token|api[_-]?key|secret|apikey|auth|cookie|session|email|idnumber|phone|address|ssn|sin)/i';

    if (is_array($data)) {
        $scrubbed = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match($pattern, $key)) {
                $scrubbed[$key] = is_array($value) || is_object($value) ? '[REDACTED: ' . gettype($value) . ']' : '[REDACTED]';
            } else {
                $scrubbed[$key] = local_ulms_dashboard_scrub_sensitive_details($value);
            }
        }
        return $scrubbed;
    }

    if (is_object($data)) {
        return (object)local_ulms_dashboard_scrub_sensitive_details((array)$data);
    }

    return $data;
}

/**
 * Emits the same Strict-Transport-Security, Content-Security-Policy,
 * X-Content-Type-Options, X-Frame-Options and Referrer-Policy HTTP headers
 * that core_renderer normally injects for HTML responses. Call this function
 * BEFORE any native PHP header(Content-Type/Disposition) in raw-download
 * endpoints that bypass the renderer pipeline (CSV templates etc.).
 *
 * @return void
 */
function local_ulms_dashboard_emit_security_headers(): void {
    if (headers_sent()) {
        return;
    }
    @header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    @header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval'; style-src 'self' 'unsafe-inline'; img-src 'self' data: https:; font-src 'self' data:; connect-src 'self' https:;");
    @header('X-Content-Type-Options: nosniff');
    @header('X-Frame-Options: SAMEORIGIN');
    @header('Referrer-Policy: strict-origin-when-cross-origin');
}

/**
 * Logs a full operational error payload for developer review.
 * SCRUBS all PII/sensitive data (passwords, tokens, API keys, emails,
 * idnumbers etc.) from the extra payload and from exception context via
 * local_ulms_dashboard_scrub_sensitive_details BEFORE error_log output.
 *
 * @param \Throwable $exception
 * @param string $location
 * @param array $extradata
 * @return void
 */
function local_ulms_dashboard_log_operational_error(\Throwable $exception, string $location, array $extradata = []): void {
    global $USER;

    $payload = [
        'location' => $location,
        'type' => get_class($exception),
        'message' => $exception->getMessage(),
        'code' => $exception->getCode(),
        'file' => $exception->getFile(),
        'line' => $exception->getLine(),
        'trace' => $exception->getTraceAsString(),
        'userid' => isset($USER->id) ? (int)$USER->id : 0,
        'url' => qualified_me(),
        'extra' => local_ulms_dashboard_scrub_sensitive_details($extradata),
    ];

    $payload = local_ulms_dashboard_scrub_sensitive_details($payload);
    error_log('[ULMS_PORTAL_ERROR] ' . json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

/**
 * Returns a sanitized, user-facing message for a failed operational action.
 *
 * Raw exception detail (SQL, filesystem paths, class/method names) must never
 * reach the browser. The full detail is preserved separately by
 * local_ulms_dashboard_log_operational_error(); this helper only produces the
 * generic string shown to the user in a redirect or notification.
 *
 * @return string
 */
function local_ulms_dashboard_operational_error_message(): string {
    return get_string('operationalerroruserfacing', 'local_ulms_dashboard');
}

/**
 * Renders a user-friendly portal error without exposing implementation details.
 *
 * @param string $title
 * @param string $message
 * @param \moodle_url|null $returnurl
 * @return void
 */
function local_ulms_dashboard_render_operational_error(string $title, string $message, ?\moodle_url $returnurl = null): void {
    global $OUTPUT;

    echo $OUTPUT->header();
    echo html_writer::start_div('ulms-page');
    echo html_writer::start_div('ulms-panel ulms-panel--soft');
    echo html_writer::start_div('ulms-panel__header');
    echo html_writer::start_div();
    echo html_writer::tag('h1', format_string($title), ['class' => 'ulms-panel__title']);
    echo html_writer::tag('p', format_string($message), ['class' => 'ulms-panel__subtitle']);
    echo html_writer::end_div();
    echo html_writer::end_div();
    echo html_writer::start_div('ulms-panel__body');
    echo $OUTPUT->notification($message, \core\output\notification::NOTIFY_ERROR);
    if ($returnurl !== null) {
        echo html_writer::div(
            html_writer::link($returnurl, get_string('continue')),
            'ulms-course-card__footer'
        );
    }
    echo html_writer::end_div();
    echo html_writer::end_div();
    echo html_writer::end_div();
    echo $OUTPUT->footer();
}

/**
 * Adds dashboard navigation entry points.
 *
 * @param global_navigation $navigation
 */
function local_ulms_dashboard_extend_navigation(global_navigation $navigation): void {
    $systemcontext = \context::instance_by_id(\context_system::instance()->id);
    $service = new \local_ulms_dashboard\local\service\dashboard_service();
    $routingservice = new \local_ulms_auth\local\service\landing_page_service();

    $canviewstudent = has_capability('local/ulms_dashboard:viewstudentdashboard', $systemcontext);
    $canviewlecturer = has_capability('local/ulms_dashboard:viewlecturerdashboard', $systemcontext);
    $canviewadmin = $service->current_user_has_admin_permissions();

    if (!$canviewstudent && !$canviewlecturer && !$canviewadmin) {
        return;
    }

    $node = $navigation->add(
        get_string('pluginname', 'local_ulms_dashboard'),
        $routingservice->get_dashboard_url_for_current_user()
    );

    if ($canviewadmin) {
        $node->add(
            get_string('admindashboard', 'local_ulms_dashboard'),
            $routingservice->get_url_for_route('management.dashboard')
        );
        $node->add(
            get_string('analyticsdashboard', 'local_ulms_dashboard'),
            $routingservice->get_url_for_route('management.analytics')
        );
    }
}
