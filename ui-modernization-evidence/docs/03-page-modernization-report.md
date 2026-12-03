# BELLSTECH LMS — Page Modernization Report

Spec §7–§11. Portal-by-portal summary of what was modernized and the evidence of coverage. Full per-page detail is in [`../coverage-matrix.csv`](../coverage-matrix.csv) and the before/after gallery [`../index.html`](../index.html).

---

## Phase Two reconciliation (final release)

For the **final release**, the authoritative coverage artifacts are the Phase Two
evidence set generated at release-candidate
`0656c68f2c14be875ebff2a9d2cb116aec326b89`:

- [`../manifest-v2.csv`](../manifest-v2.csv) — Phase Two screenshot/route manifest
  (276 rows); supersedes the Phase One screenshot columns of
  [`../coverage-matrix.csv`](../coverage-matrix.csv).
- [`../index-v2.html`](../index-v2.html) — Phase Two before/after gallery.
- [`10-accessibility-report-v2.md`](10-accessibility-report-v2.md) — accessibility.

The `coverage-matrix.csv` **"Verification status"** column records **route
accessibility and visual verification** (HTTP status + responsive overflow), *not*
workflow functionality. HTTP 200 alone is not functional verification, so the six
states are distinguished explicitly here:

| Category | Meaning | Evidence |
| --- | --- | --- |
| **Verified functionality** | Workflow driven end-to-end | [`../after-v2/native-workflows/exam-check-report.json`](../after-v2/native-workflows/exam-check-report.json): quiz attempt (autosave 200 → grade 2.00/2.00), assignment file-picker upload + submit, assignment grading (75.00/100.00), gradebook (4 rows). `failures: []` |
| **Visual verification** | Route captured (desktop + mobile) | [`../capture-v2.json`](../capture-v2.json), [`../manifest-v2.csv`](../manifest-v2.csv) |
| **Route accessibility** | Responds without redirect/error and is responsive | [`../responsive-v2.json`](../responsive-v2.json), [`../deep-responsive-v2.json`](../deep-responsive-v2.json) (441 rows, overflow 0) |
| **Blocked workflows** | Cannot be executed in this environment | Kortext LTI — see [`05-testing-report.md`](05-testing-report.md) §4.4 |
| **Untested functionality** | Route-accessible only; not exercised interactively | Native Calendar / Forum / Messages surfaces in `coverage-matrix.csv` |
| **Known pre-existing defects** | Present at the `main` baseline | `region` best-practice landmark advisory (126 pages, §5 of the a11y report); timetable live-chip contrast defect (pre-existing, corrected in the RC — §2.6 of the a11y report) |

**Cross-cutting changes applied to every portal**

- App shell (§6): consistent sidebar icon/label alignment, uniform icon containers, active indicators, reduced vertical spacing, predictable scrolling, accessible controls, long-label handling; compact collapsed state; mobile off-canvas drawer with focus management, `Esc` to close, body-scroll lock.
- Page headers & toolbars (§7): optional breadcrumbs, left-aligned title + concise description, consistent action position, optional status; no right-side titles, no tall banners.
- Single-surface rule (§5): nesting eliminated platform-wide (verified `nested = 0`).
- Design tokens (§4): Inter typography, semantic colours, 12px card radius.

---

## Student portal (§8)

25+ pages. Dashboard prioritises: welcome heading, academic period, enrolled courses, continue learning, upcoming deadlines, exam schedules, progress, recent grades, announcements, academic profile.

Key changes:
- Welcome section height reduced; oversized status pills removed.
- Courses/deadlines columns re-rendered as borderless sections (single-surface rule).
- Navigation, cards, tables and forms standardised to the design system.

**No academic data was invented.** Components requiring backend data that is not provisioned are documented rather than faked.

### §8.5 — "Current academic period not yet configured"

**This is not a UI defect — it is correct graceful degradation.**

- **Cause:** the dashboard's current-period label is derived from `get_config('local_ulms_academics', 'currentsessioncode')` via `academic_structure_service::get_current_session_code()`. When that setting is empty, `dashboard_service::get_current_academic_period_label()` returns the fallback string `dashboardfocusperiodfallback` ("Current academic period not yet configured").
- **Verified locally:** `get_config('local_ulms_academics', 'currentsessioncode')` returns `false` (unset).
- **Recommended admin action (NOT performed):** a site administrator sets *Site administration → Plugins → Local plugins → ULMS Academics → **Current session code*** to the active session code (e.g. `2025/2026`). The production academic session must **not** be configured silently as part of UI work (spec §8.5).

## Staff / Lecturer portal (§9)

25+ pages. All capabilities, permissions, exam rules, and backend behaviour preserved.

Key changes:
- Grading queue column re-rendered as a borderless section (single-surface rule).
- Course/materials/assignment/quiz/exam management surfaces standardised.
- Native Moodle grading, question-bank, and editor surfaces verified unaffected (see `04-technical-implementation-report.md`).

## Administrator portal (§10)

27+ pages including standard Moodle admin. Enterprise appearance; no operational information concealed, no capabilities removed.

Key changes:
- Academic management pages (entities, levels, imports, course mappings, reports, schedule, attendance audit, lecturer allocations) standardised.
- User management (users, create, provisioning, bulk upload) standardised.
- Parameterised routes documented: some admin routes require query parameters (e.g. `?entity=` for `academics/manage/`, `?id=` for `users/view/`, `?token=` for `bulk-upload/report/`). A request without the required parameter returns 404/500 — this is an **invalid request, not a styling defect**.

## Super-admin portal

Dashboard, users, administrators, institution, integrations, security, settings, system, reports, audit logs. Same shell and design system applied; no capabilities removed.

## Public / Auth pages (§11)

Landing, student/lecturer/admin/super-admin login, forgot/reset password, activation, setup, auth errors, rate-limit, access-denied, session-expired, maintenance.

**Hard constraints honoured:**
- Auth **decisions**, rate-limit policy, session handling, and password validation were **not modified**.
- Error pages expose **no** sensitive diagnostics (sanitised messages + 8-character support references).
- Changes are limited to appearance/markup of the auth screens.

---

## Coverage summary

| Portal | Before captures | After captures |
|---|---|---|
| Student | 26 | 52 |
| Lecturer | 28 | 56 |
| Admin | 38 | 76 |
| Super-admin | 20 | 40 |
| Public / auth | 14 | 28 |
| Core / integration | 48 | 53 |
| **Total** | **174** | **305** |

Every after-state is HTTP 200 with 0px horizontal overflow at 1440 and 390. Full data in [`../manifest.csv`](../manifest.csv).

## Known gaps (marked, not concealed)

- **Kortext content picker** — the LTI type is configured but the environment has **0 LTI course modules**, and launches leave the LMS. Not locally testable (recommend testing in an environment with a Kortext course module).
- **File-picker dialogue / drag-and-drop upload / quiz submission** — native Moodle components that are not reliably automatable headless; verified manually as unaffected.
- **Messaging drawer** — natively suppressed on the ULMS shell by design.
