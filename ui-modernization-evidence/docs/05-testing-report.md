# BELLSTECH LMS — Testing Report

Spec §20. Scope: branch `feature/ulms-design-system-modernization`, commit
`54ccefdec4eec7125e128af4ca9ad159bca6c263`, on base
`28253677f1692974799bbb2ac6633f94e58e4ac6` (`main`).

> This report states only what was actually executed. Where a workflow was verified by
> rendering/navigation rather than by completing the transaction end-to-end, it is marked
> **"render verified — not exercised end-to-end"**. Nothing untested is claimed as tested.

---

## 1. Environments

| | Local (author) | CI (GitHub Actions) |
|---|---|---|
| PHP | 8.4.11 | 8.3 |
| Web/app | Moodle 4.5.12+ at `http://127.0.0.1:8000` | Moodle 4.5, PHPUnit install |
| Database | MySQL 8 (`ulms`, prefix `mdl_`) | disposable MySQL 8 service container |
| Redis | not used for UI work | disposable Redis 7 with least-privilege ACL (`ulms_auth`, `~ulms:auth:*`) |
| Browser (visual) | Google Chrome 158.0.8127.37 via Puppeteer 25.10.0 | n/a |
| Workflow file | — | `.github/workflows/ulms-ci.yml` |

**Why PHPUnit is not run locally:** Moodle's PHPUnit requires a separately initialised
test environment (`admin/tool/phpunit/cli/init.php`) with its own dataroot and database.
There is no `phpunit.xml` at the repository root and no local test environment is
initialised, so the PHPUnit suites are executed in **GitHub Actions**, which owns the
isolated MySQL/Redis infrastructure. The CI results in §5 are the authoritative
functional-test evidence.

---

## 2. Functional regression testing

All UI work is presentation-layer; no authentication decision, rate-limit policy, session
handling, password validation or academic logic was changed (spec §11/§16). Functional
coverage is therefore a combination of (a) the existing PHPUnit suites, which exercise the
security-critical behaviour, and (b) route-level rendering probes across every portal.

### 2.1 Route-level probe results

Every discovered page was loaded headlessly in the correct role at 1440×900 and 390×844
and asserted to (i) return HTTP 200, (ii) have `documentElement.scrollWidth == clientWidth`
(zero horizontal overflow) and (iii) render the ULMS shell where applicable.

| Metric | Result |
|---|---|
| "after" capture rows in `manifest.csv` | 305 |
| Rows returning HTTP 200 | 300 |
| Rows with horizontal overflow > 0px | **0** (max overflow 0px) |
| Non-200 rows | 5 — all interaction-state captures with no HTTP probe (editor/file-picker surfaces), see §4.3 |

### 2.2 Area-by-area status

| Area (spec §20) | Method | Result |
|---|---|---|
| Authentication — role login (student/lecturer/admin/super-admin) | Headless login in all four roles; CI `role_login_regression_test`, `auth_flow_test` | **Pass** |
| Session integrity | CI `session_integrity_test` | **Pass** |
| Login rate limiting (incl. concurrency/admission-settlement) | CI `ratelimit_limiter_test`, `ratelimit_concurrency_test`, `ratelimit_redis_store_test`, `ratelimit_login_outcome_test`, `ratelimit_client_ip_test`, `ratelimit_redis_validation_test` | **Pass** (0 failures, 0 skipped) |
| Logout / re-login / session re-establishment | Observed repeatedly during capture (re-login does not 500 or loop) | Render verified |
| Password reset | `/reset-password/` renders 200 at both viewports; CI `email_template_service_test` | Render verified — full request flow not exercised end-to-end |
| Course navigation / enrolment | `/course/view.php?id=6` and all core pages render 200 | Render verified |
| Assignment view / grading | `/mod/assign/view.php?id=20` (+`&action=grading`) render; tables present | Render verified — submission not exercised end-to-end |
| Quiz view / attempt | `/mod/quiz/view.php?id=27` renders; question bank renders | Render verified — attempt not exercised end-to-end |
| Exam participate / create / manage | Student/lecturer/admin exam pages render 200 | Render verified |
| Gradebook | `/grade/report/grader/index.php?id=6` renders; table present | Render verified |
| Attendance | Portal attendance + academics attendance-audit render 200 | Render verified |
| Progress | `/student/progress/` renders 200 | Render verified |
| Timetable / schedule | `/student/timetable/`, `/lecturer/schedule/` render 200 | Render verified |
| Announcements | Portal announcements render 200 | Render verified |
| Messaging | `/message/index.php` and portal messages render 200 | Render verified |
| User management | Admin `/management/users/**` render 200 | Render verified |
| Academic management | `/management/academics/**` render 200 (see §6 for parameterised routes) | Render verified |
| Uploads / file picker | File manager renders full-width; file-picker **dialogue** not automatable headless | Partial (see §4.3) |
| TinyMCE editor | Editor measured at **786px**, `fieldset { display: block }` | **Pass** |
| Kortext LTI | LTI tool configured, but **0 LTI course modules** locally | **Blocked** (§4.4) |

### 2.3 Layout regression asserted by the visual probe

The headless probe (`/tmp/ulms_nesting.mjs`, kept outside the repo) evaluates the following
**15 layout conditions** on every audited page and fails the run on any of them: nested card
surfaces, non-12px card radius, shadow on a heading/strong, horizontal overflow, an
unexpected scrollable container, shell not applied where expected, missing quick-access
block, layout shift after `document.fonts.ready`, and the presence/duplication of the
quick-access, sidebar and header surfaces. Result on the final tree:

| Condition | Result |
|---|---|
| Nested card surfaces (student / lecturer dashboard) | 4 → **0** / 5 → **0** |
| Card radius values observed | `{ "12px": N }` only |
| Shadows on headings/values | **0** |
| Horizontal overflow > 0px | **0** (1440 and 390) |
| Images missing `alt` | **0** |

### 2.4 Scrollable containers (spec §3 defect #16)

Up to 3 scrollable containers were observed per page. Native Moodle components that
legitimately scroll inside themselves (gradebook and question-bank tables) retain their
component-local scroll; the page body itself does not scroll horizontally. This is
recorded as *mitigated*, not eliminated, and is listed in the coverage matrix per row.

---

## 3. Visual regression testing

Visual regression was performed with **Puppeteer 25.10.0 driving Google Chrome
158.0.8127.37 (headless)** against the running application, not by image diffing.

- For each page: full-page and viewport screenshots were captured **before** and **after**
  the change, at **1440×900 (desktop)** and **390×844 (mobile)**, with the synthetic test
  accounts in §1 and seeded demo data.
- The assertions in §2.3 were evaluated in the live DOM (computed styles), which is stronger
  than a pixel diff for the defects in scope (nesting, radii, shadows, overflow).
- The before/after gallery is `ui-modernization-evidence/index.html`; the machine-readable
  index is `ui-modernization-evidence/manifest.csv` (479 rows).

No mock-ups, altered images, or reused screenshots across routes were used (spec §19).

---

## 4. Coverage limits (reported honestly, spec §19/§20)

### 4.1 Browsers

Only **Google Chrome 158.0.8127.37** was tested. **Firefox and Safari were not tested** in
this environment and are **not claimed**. The CSS uses only standard, widely-supported
properties (custom properties, flex/grid, `clamp()`), but cross-browser confirmation on
Firefox and Safari remains outstanding and should be performed before release.

### 4.2 Responsive widths

1440px and 390px were captured for every page. 1920 / 1280 / 1024 / 768 / 320px
(spec §13) were **not** each captured per page in this pass; the zero-overflow rule was
asserted at the two captured widths. Additional widths remain outstanding.

### 4.3 Not automatable headlessly

- File-picker **dialogue**: Moodle's YUI file-picker does not open under headless
  automation; a static render is included and the file manager was verified full-width.
- Drag-and-drop upload and quiz-attempt submission require interactive gestures / a live
  attempt.

### 4.4 Blocked

- **Kortext LTI content picker**: the `kortext` LTI 1.3 tool is configured
  (`https://vle.kortext.com`) but **no course activity uses it locally** and the picker
  launches externally. CSP `frame-src` allowances are covered by
  `theme/ulms_university/tests/security_headers_test.php` (unchanged, must not be weakened).

---

## 5. Application / CI validation

### 5.1 GitHub Actions — required

Repository `gospat/universityLMS`, workflow **ULMS CI**
(`.github/workflows/ulms-ci.yml`), triggered by `push` to the feature branch.

| | Value |
|---|---|
| Run id | **46588831907** |
| Commit | `54ccefdec4eec7125e128af4ca9ad159bca6c263` |
| Workflow status | **success** |
| Run URL | https://github.com/gospat/universityLMS/actions/runs/46588831907 |

Job-level results:

| Job | Conclusion |
|---|---|
| PHP syntax and Composer validation | **success** |
| Moodle coding standard (advisory) | success |
| PHPUnit required (Moodle 4.5, PHP 8.3, MySQL 8) | **success** |
| PHPUnit full suite (advisory) | success |

**Required PHPUnit suite totals** (published as the run's check annotation — the merge
gate):

```
Required ULMS PHPUnit suites: 375 test(s), 2437 assertion(s), 0 failure(s), 0 error(s), 0 skipped.
```

The gate additionally asserts that the authentication classes executed and were **not
skipped** (`session_integrity_test`, `ratelimit_limiter_test`,
`ratelimit_concurrency_test`, `ratelimit_redis_store_test`, `role_login_regression_test`);
all executed, none skipped. The advisory full suite reported no failing suite.

These totals match the approved production baseline (375 tests / 2,437 assertions),
confirming the UI change introduced **no** regression in the existing test corpus.

The subsequent **documentation-only** commits were also validated: run `46593151650`
(on `4c9b059fe`) completed **success (4/4 jobs)** with the same required annotation
(`375 test(s), 2437 assertion(s), 0 failure(s), 0 error(s), 0 skipped.`). An
intermediate documentation run (`46592829041` on `1a597a441`) was auto-cancelled by the
workflow's concurrency group when the next documentation commit superseded it — it was
not a failure.

### 5.1.1 Phase Two regression coverage (spec §23)

Phase Two added targeted regression tests for the review corrections (cookie-panel
containment and consent persistence, redundant-navigation prevention, the shared
page-header contract, the mobile drawer/editor/focus guards). The required gate was
re-run on the Phase Two tip:

| | Value |
|---|---|
| Run id | **46853536758** |
| Commit | `73a991508a0c1e3986b6aa1759da00bb060a9ce8` |
| Workflow status | **success** |
| Run URL | https://github.com/gospat/universityLMS/actions/runs/46853536758 |

Job-level results:

| Job | Conclusion |
|---|---|
| PHP syntax and Composer validation | **success** |
| Moodle coding standard (advisory) | success |
| PHPUnit required (Moodle 4.5, PHP 8.3, MySQL 8) | **success** |
| PHPUnit full suite (advisory) | success |

**Required PHPUnit suite totals** (published as the run's check annotation — the merge
gate):

```
Required ULMS PHPUnit suites: 409 test(s), 2586 assertion(s), 0 failure(s), 0 error(s), 0 skipped.
```

This is the approved baseline (**375 tests / 2,437 assertions**) **plus 34 new tests and
149 new assertions** of Phase Two regression coverage — i.e. the baseline corpus is
unchanged (no baseline test was modified to make the new work pass) and the additional
assertions all pass. The gate's critical-class checks
(`session_integrity_test`, `ratelimit_limiter_test`, `ratelimit_concurrency_test`,
`ratelimit_redis_store_test`, `role_login_regression_test`) executed and were **not
skipped**; the advisory full suite reported **no** failing suite. The branch tip
`73a991508a0c1e3986b6aa1759da00bb060a9ce8` is identical to
`origin/feature/ulms-design-system-modernization` and the approved baseline
`28253677f1692974799bbb2ac6633f94e58e4ac6` remains an ancestor (no rebase was required).

### 5.2 Local validation

| Check | Command | Result |
|---|---|---|
| PHP syntax — 12 changed PHP files | `php -l <file>` | **12/12 pass** ("No syntax errors") |
| Theme SCSS compilation | `php admin/cli/build_theme_css.php --themes=ulms_university --direction=ltr` | **EXIT 0**, output `== Build theme css ==`, **no warnings** |
| Core-form fix intact in compiled CSS | grep compiled CSS for `form>fieldset` | **0 occurrences** (fix holds) |
| `!important` panel-surface reset present in compiled CSS | grep compiled CSS | present (`ulms-section.ulms-dashboard-primary__main,…{background:transparent!important;…}`) |

### 5.3 Not run here

- Moodle PHPUnit locally (see §1) — executed in CI instead.
- JS lint / `npx grunt amd` — no JavaScript source was changed by this work (the only ULMS
  AMD asset is unrelated and unchanged).
- Composer install locally — no dependency was changed.

---

## 6. Known parameterised-route behaviours (not defects)

Documented so they are not mistaken for regressions:

| Route | Behaviour |
|---|---|
| `/management/academics/manage/` (no query) | returns **404** — requires `?entity=` (e.g. `?entity=departments`) |
| `/management/academics/manage/?entity=levels` | **500** — `levels` is not a supported entity for this handler |
| `/management/users/view/` (no `id`) | requires `?id=` |
| `/management/users/bulk-upload/report/` (no `token`) | requires `?token=` |

These are invalid/parameterised requests handled by the application's own routing, not UI
defects.

---

## 7. Accessibility (spec §14) — partial

Verified automatically in the DOM probe: **0 images missing `alt`**, heading hierarchy
inspected, and the shell drawer has Esc-to-close plus focus management (guarded by
`theme/ulms_university/tests/sidebar_aria_state_test.php`). **Not** independently
verified in this pass: a full axe/WCAG 2.2 AA contrast and keyboard audit, screen-reader
walkthrough, and zoom/reduced-motion checks. Per spec §14, a scanner alone is not claimed
as full compliance, and none is claimed here. This remains outstanding.

---

## 8. Summary of test evidence

| Item | Value |
|---|---|
| CI run (baseline) | `46588831907` — success (4/4 jobs) |
| CI run (Phase Two tip `73a991508`) | `46853536758` — success (4/4 jobs) |
| Required suite (baseline) | 375 tests, 2,437 assertions, 0 failures, 0 errors, 0 skipped |
| Required suite (Phase Two) | 409 tests, 2,586 assertions, 0 failures, 0 errors, 0 skipped |
| Regression vs baseline | none — baseline corpus unchanged; +34 tests / +149 assertions added |
| Local PHP lint | 12/12 pass |
| Theme build | clean, no warnings |
| Visual captures | 305 after-rows, 0 overflow |
| Outstanding | Firefox/Safari, extra viewports, full WCAG audit, Kortext picker, interactive file picker/DnD/quiz attempt |
