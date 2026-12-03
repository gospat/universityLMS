# BELLSTECH LMS — Testing Report

Spec §20, plus the Phase Two brief **BELLSTECH LMS — FINAL RELEASE READINESS AND
ACCEPTANCE VERIFICATION** (§1–§8). Scope: branch
`feature/ulms-design-system-modernization`, on base
`28253677f1692974799bbb2ac6633f94e58e4ac6` (`main`).

> This report states only what was actually executed. Where a workflow was verified by
> rendering/navigation rather than by completing the transaction end-to-end, it is marked
> **"render verified — not exercised end-to-end"**. Nothing untested is claimed as tested.
>
> **Phase One vs Phase Two.** This report was first written for the Phase One
> implementation commit `54ccefdec4eec7125e128af4ca9ad159bca6c263`. It now also records the
> **Phase Two** corrections (`5f3577590`, `73a991508`) and the final release-readiness
> verification pass. Sections that changed for Phase Two are marked **_(Phase Two)_**. The
> authoritative release-candidate commit and its CI run are recorded in §5.1.2.

---

## 1. Environments

| | Local (author) | CI (GitHub Actions) |
|---|---|---|
| PHP | 8.4.11 | 8.3 |
| Web/app | Moodle 4.5.12+ at `http://127.0.0.1:8000` | Moodle 4.5, PHPUnit install |
| Database | MySQL 8 (`ulms`, prefix `mdl_`) | disposable MySQL 8 service container |
| Redis | not used for UI work | disposable Redis 7 with least-privilege ACL (`ulms_auth`, `~ulms:auth:*`) |
| Browser (visual, Phase One) | Google Chrome 158.0.8127.37 via Puppeteer 25.10.0 | n/a |
| Browsers (Phase Two cross-browser) | **Firefox 159.0** and **WebKit 27.2** via Playwright 1.65.2 — Firefox passed, WebKit blocked (§4.5) | n/a |
| Theme compilation under PHP 8.3 | not available locally (only 8.4.11) — asserted by CI (§5.1) | 8.3 |
| Workflow file | — | `.github/workflows/ulms-ci.yml` |
| Node (evidence tooling) | v20.16.0 | n/a |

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

**_Phase Two_** — the Phase Two evidence set (`manifest-v2.csv`, **276 capture rows**) was
captured the same way and re-asserts zero horizontal overflow on every row:

| Metric (Phase Two, `manifest-v2.csv`) | Result |
|---|---|
| Capture rows | 276 |
| Rows returning HTTP 200 | **276 (all)** |
| Rows with horizontal overflow > 0px | **0** |
| Routes covered | 63 custom portal routes (+ cookie states at 3 widths + core-course state) |

### 2.2 Area-by-area status

| Area (spec §20) | Method | Result |
|---|---|---|
| Authentication — role login (student/lecturer/admin/super-admin) | Headless login in all four roles; CI `role_login_regression_test`, `auth_flow_test` | **Pass** |
| Session integrity | CI `session_integrity_test` | **Pass** |
| Login rate limiting (incl. concurrency/admission-settlement) | CI `ratelimit_limiter_test`, `ratelimit_concurrency_test`, `ratelimit_redis_store_test`, `ratelimit_login_outcome_test`, `ratelimit_client_ip_test`, `ratelimit_redis_validation_test` | **Pass** (0 failures, 0 skipped) |
| Logout / re-login / session re-establishment | Observed repeatedly during capture (re-login does not 500 or loop) | Render verified |
| Password reset | `/reset-password/` renders 200 at both viewports; CI `email_template_service_test` | Render verified — full request flow not exercised end-to-end |
| Course navigation / enrolment | `/course/view.php?id=6` and all core pages render 200 | Render verified |
| Assignment view / grading | `/mod/assign/view.php?id=20` (+`&action=grading`) render; tables present | **Pass — exercised end-to-end** (`5f3577590`; §4.6) |
| Quiz view / attempt | `/mod/quiz/view.php?id=27` renders; question bank renders | **Pass — attempt completed end-to-end** (§4.6) |
| Exam participate / create / manage | Student/lecturer/admin exam pages render 200 | Render verified |
| Gradebook | `/grade/report/grader/index.php?id=6` renders; table present | **Pass — table populated** (§4.6) |
| Attendance | Portal attendance + academics attendance-audit render 200 | Render verified |
| Progress | `/student/progress/` renders 200 | Render verified |
| Timetable / schedule | `/student/timetable/`, `/lecturer/schedule/` render 200 | Render verified |
| Announcements | Portal announcements render 200 | Render verified |
| Messaging | `/message/index.php` and portal messages render 200 | Render verified |
| User management | Admin `/management/users/**` render 200 | Render verified |
| Academic management | `/management/academics/**` render 200 (see §6 for parameterised routes) | Render verified |
| Uploads / file picker | File manager full-width; **file picker opened and a repo file selected + submitted** in the interactive run (§4.6) | **Pass — exercised end-to-end** |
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

## 4. Verification detail and coverage limits (reported honestly, spec §19/§20)

### 4.1 Browsers — cross-browser verification (Phase Two)

The Phase One pass tested **Google Chrome 158.0.8127.37** only. Phase Two added a
cross-browser run with **Playwright 1.65.2** driving **Firefox 159.0** and **WebKit 27.2**
against the release-candidate build (see `after-v2/cross-browser/cross-browser-v2.json`).

| Engine | Version | Login | Routes verified | Result |
|---|---|---|---|---|
| Firefox | 159.0 | **yes** | `/student/`, `/student/courses/`, `/student/grades/`, `/course/view.php?id=18` @ 1440×900 and 390×844 (**8 rows**) | **Pass** — HTTP 200, theme applied, token resolved, 0 overflow |
| WebKit | 27.2 | **no** | — | **Blocked** — see §4.4 |

Firefox, all 8 route/viewport rows:

| Check | Result |
|---|---|
| HTTP status | **200** on all 8 |
| ULMS theme applied (`body.ulms-dashboard-shell`) | **yes** on all 8 |
| Design token resolved (`--ulms-…` custom property → `12px`) | **12px** on all 8 |
| Horizontal overflow (`scrollWidth − clientWidth`) | **0 px** on all 8 |
| Native `role="main"` landmark present | **1** (no nested `<main>`; §4.5 of the accessibility report) |

The only console noise was a benign `Error: Script error for "core/first"` (a Moodle AMD
loader probe against the dev server), with no layout or functional impact.

### 4.2 Responsive widths (Phase Two — the spec §13 matrix is now complete)

Phase One captured two widths per page (1440 / 390). Phase Two captured the **full §13
matrix** on every portal route (`responsive-v2.json`, `deep-responsive-v2.json`):

| Width | Captured |
|---|:--:|
| 1920 (large desktop) | ✔ |
| 1440 (standard) | ✔ |
| 1280 (small desktop) | ✔ |
| 1024 (landscape tablet) | ✔ |
| 768 (tablet) | ✔ |
| 390 (mobile) | ✔ |
| 320 (narrow) | ✔ |
| Zoom emulation 150 % / 200 % / 250 % (960 / 720 / 576 viewport) | ✔ |

Every width/route combination reported `overflowPx: 0`. Off-screen and clipped-element
probes are recorded per row (`offscreenUncontainedCount`, `clippedTextCount`); the only
clipped text is the sidebar label inside the **collapsed** icon-rail, which is clipped
deliberately (icon-only collapsed state).

### 4.3 File picker, drag-and-drop and quiz attempts (Phase Two)

The Phase One statement that these were "not automatable headlessly" was **superseded** by
the Phase Two interactive run (§4.5): the file picker *was* opened and a repository file
selected and submitted successfully. Drag-and-drop gesture upload remains the only
upload path **not** separately exercised (a repository-file pick was used instead);
quiz-attempt submission was completed end-to-end.

### 4.4 Blocked

- **Kortext LTI content picker**: the `kortext` LTI 1.3 tool is configured
  (`https://vle.kortext.com`) but **no course activity uses it locally** and the picker
  launches externally. CSP `frame-src` allowances are covered by
  `theme/ulms_university/tests/security_headers_test.php` (unchanged, must not be weakened).
  This remains a **documented, non-blocking limitation**.
- **WebKit / Safari 27.2**: the WebKit Playwright run could not authenticate. The engine
  logged repeated TLS/resource-load failures and `TypeError: undefined is not an object
  (evaluating 'M.util.js_pending')`, then ended on `/sign-in/` with `loginOk: false` on
  every route. A contributing factor was the sandboxed host refusing a WebKit WebsiteData
  write (`~/Library/WebKit/org.webkit.Playwright/WebsiteData/IsolatedSites`). WebKit is
  therefore **reported as an untested environment** (Safari is **not claimed**); Firefox
  provides the non-Chromium engine coverage. The CSS uses only standard, widely-supported
  properties (custom properties, flex/grid, `clamp()`).

### 4.5 Native Moodle interactive workflows (Phase Two) — genuinely exercised

Phase One verified native Moodle surfaces by **render** (HTTP 200 + DOM probes). Phase Two
added an **interactive, transaction-level** run
(`after-v2/native-workflows/exam-check-report.json`) that completes real workflows as the
relevant role, on the fixture course (`course 18`, quiz `cmid 39`, assignment `cmid 38`,
student `userid 66`). **`failures: []`, `separateDefects: []`.**

| Workflow | Role | Evidence of completion |
|---|---|---|
| Quiz attempt | student | pre-flight dialogue → `startattempt.php` POST → attempt page (2 questions, timer running `0:09:56`) → answer save → **autosave AJAX 200** (`{"status":"OK"}`) → "Finish attempt" → summary → confirmation modal → **review page: Grade 2.00/2.00 (100 %)** |
| Assignment submission | student | `action=editsubmission` form → **file picker opened, repo file `assignment-upload.txt` selected** → "Save changes" → status becomes **"Submitted for grading"**, uploaded file visible |
| Assignment grading | lecturer | `action=grading` table (11 rows) → `action=grade&userid=66` grade form + feedback editor → save → grading table shows **`75.00 / 100.00`** |
| Gradebook | lecturer | `/grade/report/grader/index.php?id=18` → grader table populated (4 rows) |
| Quiz authoring / reports | lecturer | `quiz/edit.php` (2 question slots, add-question + question-bank link), `report.php?mode=overview` (30 rows), `report.php?mode=grading` |
| Course / participants | student, lecturer | `/course/view.php?id=18` (4 activities), `/user/index.php?id=18` (20 user rows) |

The exercise also confirms the ULMS shell does not break native YUI components: the quiz
page's `M.mod_quiz` sub-objects (`timer`, `autosave`, `nav`, `questionengine`) are all
present, and the gradebook / grading tables render without uncontained overflow.

### 4.6 Cookie preferences (Phase Two §3)

Verified at **320×568** and **390×844** in isolated browser contexts
(`cookie-consent-verification.json`). Full detail in §7.2. Summary: every consent action
(Accept all / Reject non-essential / Save preferences) is reachable and hit-testable at both
widths (after the panel's own internal scroll), keyboard-only completion works, customised
preferences persist across refresh, and reopening the panel reflects the stored choice.

One **behavioural finding** is disclosed rather than fixed in this pass: the Escape handler
is a document-level listener with no overlay guard, so pressing Escape while the panel is
visible (first visit **or** after reopening) stores an implicit reject-non-essential choice
and reloads — which, after a reopen, **overwrites** a previously saved preference and can
also fire when Escape was intended for another Moodle dialog. This is a pre-existing
`local/ulms_privacy` behaviour, is not caused by the UI modernization, and is out of scope
for the presentation-layer brief (§16); it is recorded for a follow-up and listed in the
final report's residual list.

### 4.7 Theme compilation under PHP 8.3

Local PHP is **8.4.11** only; PHP 8.3 is not installed in this environment. Theme
compilation is therefore asserted where PHP 8.3 *is* present: the CI job
**"PHPUnit required (Moodle 4.5, PHP 8.3, MySQL 8)"** runs on PHP 8.3 and the
`coding-standard` job runs the Moodle code checker (§5.1). Locally, the SCSS compiles
clean under 8.4.11 via
`php admin/cli/build_theme_css.php --themes=ulms_university --direction=ltr` (exit 0, no
warnings). **PHP 8.3 is not independently compiled locally and is not claimed as such.**

### 4.8 Performance (§15) — representative before/after

A full synthetic timing benchmark was not run; the following representative measurements
were taken (baseline = `main` `28253677f`, "after" = the release candidate):

| Measure | Before | After | Notes |
|---|--:|--:|---|
| Compiled/`default.scss` bytes | 324,432 | **332,516** | +8,084 bytes (+2.5 %) — the Phase Two mobile-grid + landmark-selector rules |
| Firefox `loadMs` — student dashboard | — | 2,448 (desktop) / 2,168 (mobile) | cold load against the local PHP dev server |
| Firefox `loadMs` — `courses` | — | 1,694 / 1,587 | |
| Firefox `loadMs` — `grades` | — | 1,558 / 1,576 | |
| Firefox `loadMs` — core course | — | 2,429 / 2,162 | |

No new front-end framework, bundle or blocking asset was introduced; the only added weight
is the CSS rules above and the previously-added 48 KB self-hosted Inter font. Timing was
measured on a single-process PHP development server (not a production stack), so these
figures are **representative, not production benchmarks**.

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

### 5.1.2 Final release-candidate run (Phase Two acceptance)

The release candidate submitted for final acceptance is the tip of
`feature/ulms-design-system-modernization`:

| | Value |
|---|---|
| Release-candidate commit | `eea85b26ea598000af21ca1c9a96a608fd40dd71` |
| Preceding application-source commit | `0656c68f2c14be875ebff2a9d2cb116aec326b89` (timetable live-chip contrast fix) |
| Preceding feature commit | `a6b102266bcd278b677edce6a91f75306aa93d71` (single `main` landmark + compact mobile quick-access grid) |
| Run id | **47080336005** |
| Workflow | ULMS CI (`.github/workflows/ulms-ci.yml`) |
| Workflow status | **success (4/4 jobs)** |
| Run URL | https://github.com/gospat/universityLMS/actions/runs/47080336005 |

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

The RC totals are identical to the §5.1.1 Phase Two totals (409 / 2,586): the final RC
adds **no** test and **no** change to the tested corpus beyond a single CSS colour value
(`local/ulms_dashboard/lib.php`, `.ulms-timetablemeta--joinlive` `#0ea5e9` → `#0369a1`),
which is not exercised by the PHPUnit suites. The approved baseline corpus
(375 tests / 2,437 assertions) is unchanged and the critical-class checks
(`session_integrity_test`, `ratelimit_limiter_test`, `ratelimit_concurrency_test`,
`ratelimit_redis_store_test`, `role_login_regression_test`) executed and were **not
skipped**.

**Documentation-reconciliation commit run.** The documentation-only commit that introduced
this section (`ae2f8707e049cb7ae826fafbe33c114028502319`) was itself validated by a
subsequent ULMS CI run — run `47082036954` on `ae2f8707e` completed **success (4/4 jobs)**
with the identical required annotation (`409 test(s), 2586 assertion(s), 0 failure(s), 0
error(s), 0 skipped.`), consistent with the §5.1 treatment of documentation-only commits.
Because it touches no application source, any further documentation-only commit is
validated by an equivalent run.

**Commit / evidence reconciliation (brief item 1).** The earlier Phase Two screenshot
manifest cited `a84790b4758862add026115a6500a500a256c2b7` while the latest independently
reviewed GitHub commit was `7545245899dc282f3c0510c908ab32e4a348db0c`. The difference is
explained by the **documentation-only** commits interleaved between those two commits on
this same branch (`6ff168e7f`, `4c9b059fe`, `1a597a441`, `8790aeafa` … `754524589`) — no
application source changed across that range. To remove the ambiguity entirely, the full
evidence set was regenerated against the release candidate: every artifact
(`capture-v2.json`, `responsive-v2.json`, `deep-responsive-v2.json`, `a11y-v2.json`,
`a11y-summary.json`, `cookie-v2.json`, `duplicates-v2.json`, `manifest-v2.csv`,
`index-v2.html`, `after-v2/.manifest-rows.json`) now records the single application-source
commit `0656c68f2c14be875ebff2a9d2cb116aec326b89`. At capture time the working tree held
**no uncommitted change to any tracked file** (only untracked author diagnostics), the
branch tip equalled `origin/feature/ulms-design-system-modernization`, and the approved
baseline `28253677f1692974799bbb2ac6633f94e58e4ac6` remained an ancestor.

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

## 7. Accessibility

### 7.1 Automated WCAG scanner (Phase Two)

An **axe-core 4.10.2** scan (`a11y-summary.json`, `a11y-v2.json`) was run against **126
route/viewport combinations** with the tag set
`wcag2a, wcag2aa, wcag21a, wcag21aa, wcag22aa, best-practice`:

| Metric | Result |
|---|---|
| Route/viewports scanned | 126 |
| **Serious or critical route-viewports** | **0** |
| Total violation instances | **126** |
| Distinct rules | **1** |
| That rule | `region` — *"All page content should be contained by landmarks"* (**moderate / best-practice**) on `div#page-content` |
| Small target total | 185 |
| Unnamed form controls | **0** |
| Focus probe | 755 samples, **748 with a visible focus signal** |

The nested/duplicate `<main>` landmark defect found in the Phase Two review was **fixed** in
the theme (see §2.5 of the accessibility report) — the two main-landmark rules
(`landmark-no-duplicate-main`, `landmark-unique`) are **gone**, dropping the distinct-rule
count from 2 to 1. The sole remaining rule is `moderate / best-practice` (not a WCAG A/AA
failure) and is a **documented limitation**: axe expects every node to sit inside a
landmark, and the one unwrapped node is the ULMS shell wrapper `<div id="page-content">`,
which is intentionally *not* given a landmark role (making it one would re-nest
`role="main"`, and unwrapping it would require a Moodle core change, which §22 forbids).
Focus and target measurements are as reported above.

> A scanner is **not** claimed as full WCAG 2.2 AA compliance (spec §14). A manual
> screen-reader walkthrough and reduced-motion check were **not** performed and are not
> claimed. The verified automated checks are: 0 serious/critical findings, 0 unnamed
> controls, landmark structure correct, and 748/755 visible focus signals.

### 7.2 Cookie-consent accessibility (Phase Two §3)

Verified at 320 px and 390 px (`cookie-consent-verification.json`): all three consent
actions are reachable and hit-testable, the panel scrolls internally, and the flow can be
completed with the keyboard alone (Tab → Enter on "Accept all"). Customised preferences
persist after refresh and are reflected when the panel is reopened. The one disclosed
Escape-key behaviour is recorded in §4.6 and the final report's residual list.

---

## 8. Summary of test evidence

| Item | Value |
|---|---|
| CI run (baseline) | `46588831907` — success (4/4 jobs) |
| CI run (Phase Two tip `73a991508`) | `46853536758` — success (4/4 jobs) |
| CI run (release-candidate `eea85b26e`) | **`47080336005` — success (4/4 jobs)** |
| Required suite (baseline) | 375 tests, 2,437 assertions, 0 failures, 0 errors, 0 skipped |
| Required suite (Phase Two) | 409 tests, 2,586 assertions, 0 failures, 0 errors, 0 skipped |
| Required suite (release candidate) | **409 tests, 2,586 assertions, 0 failures, 0 errors, 0 skipped** |
| Regression vs baseline | none — baseline corpus unchanged; +34 tests / +149 assertions added |
| Local PHP lint | 12/12 pass |
| Theme build (PHP 8.4.11) | clean, no warnings |
| Visual captures (Phase One) | 305 after-rows, 0 overflow |
| Visual captures (Phase Two) | `manifest-v2.csv` 276 capture rows, all HTTP 200, 0 overflow |
| Responsive matrix (Phase Two) | spec §13 widths (1920→320) + 150/200/250 % zoom, 0 overflow |
| Cross-browser (Phase Two) | Firefox 159.0 **pass** (8/8); WebKit 27.2 **blocked** (documented) |
| Native workflows (Phase Two) | quiz attempt, assignment submit + grade, gradebook — **0 failures** |
| axe scan (Phase Two) | 126 route-viewports, **0 serious/critical**, 1 moderate/best-practice rule |
| Outstanding (documented, non-blocking) | Kortext LTI picker; WebKit environment; manual screen-reader walkthrough; reduced-motion check; drag-and-drop gesture upload |
