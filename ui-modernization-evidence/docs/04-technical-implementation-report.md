# BELLSTECH LMS — Technical Implementation Report

Spec §12, §15, §16, §21(4). Scope: branch `feature/ulms-design-system-modernization` on base `28253677f1692974799bbb2ac6633f94e58e4ac6`.

---

## 1. Change inventory

### 1.1 New design-system partials (theme)

| File | Purpose |
|---|---|
| `theme/ulms_university/scss/_tokens.scss` | Compile-time design tokens (colour/type/spacing/radius). No CSS output. |
| `theme/ulms_university/scss/_mixins.scss` | `ulms-clamp`, `ulms-fluid-font`, `ulms-fluid-space`. No CSS output. |
| `theme/ulms_university/scss/_typography.scss` | Self-hosted Inter `@font-face` + body font binding. |
| `theme/ulms_university/scss/_components.scss` | Canonical shared-component rules (e.g. `.ulms-qa-card`, `.ulms-section`). |
| `theme/ulms_university/fonts/inter-variable.woff2` | Self-hosted Inter variable font. |

### 1.2 Modified theme files

| File | Change |
|---|---|
| `scss/preset/default.scss` | Imports the partials at the top; removes the `form > fieldset` grid hijack; adds the §5 surface-reset for dashboard columns; canonicalises card radii; retracts duplicate component layers. |
| `lib.php` | Injects `$font-family-sans-serif` / `$font-family-base` (Inter) into pre-SCSS so every Boost component inherits Inter. |
| `version.php` | `$plugin->version` `2026062200` (main) → **`2026120200`** (final RC; cache-bust, §rev-bump pattern). |
| `templates/ulms_dashboard_shell.mustache` | Removed the redundant `.ulms-qa-card__inner` wrapper (extra container in quick-access cards, defect #3); **Phase Two**: `region-main` landmark changed from `<main>` to `<div aria-label>` (landmark fix). |
| `templates/{standard_shell,drawers_shell,login}.mustache` | **Phase Two**: the `region-main` element changed from `<main id="region-main">` to `<div id="region-main" aria-label>` so exactly one `role="main"` landmark exists per page (no Moodle core patch). |

### 1.3 Modified local-plugin files

| File | Change |
|---|---|
| `local/ulms_dashboard/lib.php` | (a) `render_panel()` single-surface heuristic + explicit `surface` override; (b) non-navigational meta rendered as `ulms-chip` instead of button-like `ulms-nav-pill`. |
| `local/ulms_dashboard/student.php` | Dashboard `__main` / `__aside` columns → borderless `.ulms-section`; quick-actions → section. |
| `local/ulms_dashboard/lecturer.php` | Same as student, plus quick-actions → section. |
| `local/ulms_dashboard/classes/local/service/portal_overview_service.php` | `'surface' => false` for the messages and profile action-card panels. |
| `local/ulms_dashboard/academics_levels.php`, `user_provisioning.php` | Item-grid panels → `.ulms-section`. |
| `local/ulms_academics/index.php`, `import.php`, `course_mappings.php` | Item-grid panels → `.ulms-section`. |
| `local/ulms_auth/index.php` | Portal-landing panel (body = card grid) → `.ulms-section`. |
| `local/ulms_dashboard/*` (Phase Two) | Container-width/alt-text/heading-level corrections from the visual review (§3–§18). |
| `local/ulms_academics/*` (Phase Two) | Table/empty-state/heading corrections from the visual review. |
| `local/ulms_privacy/{legal,lib}.php` (Phase Two) | Cookie-consent panel containment and consent-persistence corrections (§3). |
| `lib/classes/output/core_renderer.php` (Phase Two) | Shared page-header contract for the portal surfaces. |

---

## 2. §12 — Moodle core / third-party compatibility

### 2.1 Defect found and fixed — core form layout hijack

`default.scss` applied a grid to `body.theme-ulms-university.ulms-dashboard-shell form > fieldset`. Because a Moodle `mform` renders its top-level `<fieldset class="clearfix collapsible">` as a **direct child of `<form class="mform">`**, this matched every core form under the shell.

| Measure | Before | After |
|---|---|---|
| TinyMCE editor width | 249px | 786px |
| `fieldset` computed `display` | `grid` | `block` |
| `form>fieldset` occurrences in compiled CSS | 1 | 0 |

Fix: remove the `form > fieldset` selector; ULMS custom forms opt in via `.ulms-form-grid`. Verified via a headless probe (`{"editor":786,"fieldsetDisplay":"block"}`) and by grep on the compiled CSS.

### 2.2 Verified harmless

Broad shell-scoped selectors (`main [class*="card"]:not([class*="ulms-"])`, `[class*="summary"]`, `[class*="grid"] >`, and `main input/select/textarea` sizing) apply to core pages by design but were measured to have **0 matches** on gradebook, assignment grading, forum and participants pages.

### 2.3 Core-page compatibility measurements

Environment: `ui.lecturer`, course 6. Every URL returned **HTTP 200**, `overflow = 0`, shell applied.

| Page | URL | Key component metrics |
|---|---|---|
| Course | `/course/view.php?id=6` | inputs 12, buttons 15 |
| Participants | `/user/index.php?id=6` | inputs 16, buttons 15, 1 table |
| Course edit | `/course/edit.php?id=6` | inputs 40, buttons 83, tiny 1, filepicker 1, iframes 1 |
| Gradebook | `/grade/report/grader/index.php?id=6` | inputs 66, buttons 23, 1 table |
| Forum | `/mod/forum/view.php?id=10` | inputs 8, buttons 42, tiny 1 |
| Forum post | `/mod/forum/post.php?forum=7` | inputs 27, buttons 62, tiny 1 |
| Assignment | `/mod/assign/view.php?id=20` | inputs 4, buttons 8, 1 table |
| Assignment grading | `/mod/assign/view.php?id=20&action=grading` | inputs 68, buttons 18, 1 table |
| Quiz | `/mod/quiz/view.php?id=27` | inputs 4, buttons 9 |
| Question bank | `/question/edit.php?cmid=27` | inputs 34, buttons 16 |
| Calendar | `/calendar/view.php?view=month` | inputs 5, buttons 10, 1 table |
| Messages | `/message/index.php` | inputs 12, buttons 41 |

### 2.4 Unsafe / not locally testable (marked "blocked")

| Component | Reason |
|---|---|
| Kortext content picker | LTI type configured, but **0 LTI course modules**; launches leave the LMS. Documented separately (see `05-testing-report.md` §4.4). |
| Messaging drawer | Natively suppressed on the ULMS shell by design. |
| Drag-and-drop upload gesture | The file **picker** and a file-based submission are now verified end-to-end (`05-testing-report.md` §4.5); only the native drag-and-drop gesture itself is not automatable headlessly. |

> The Phase One caveat that the file-picker dialogue, assignment submission and quiz
> attempt "could not be automated headlessly" was **superseded** by the Phase Two
> interactive run — see `05-testing-report.md` §4.5 and
> `after-v2/native-workflows/exam-check-report.json`.

### 2.5 Security headers (unchanged — §16)

`frame-ancestors 'self'` and the Kortext `frame-src` allow-list (`vle.kortext.com`, `app.kortext.com`, `read.kortext.com`) are **unchanged** and remain guarded by `theme/ulms_university/tests/security_headers_test.php`. This test must not be weakened.

No new core patches were added for cosmetic purposes.

---

## 3. §16 — Safeguards honoured

Not modified: production `config.php`, Redis credentials/config, DB credentials, Nginx config, production env vars, rate-limit policy, session security, DB schema, academic business logic, core security. Backend defects are documented separately.

No `purge_caches.php` was run against live sessions as part of this work.

---

## 4. §21(4) — Decisions taken without prior approval (disclosure)

These implementation-level decisions were made to execute the approved direction and are disclosed for review:

1. **`.ulms-qa-card__inner` wrapper removed** (`ulms_dashboard_shell.mustache`). The wrapper was a redundant container (defect #3); removing it is a template/markup change.
2. **`render_panel()` single-surface heuristic.** A panel whose `style ∈ {cards, list, coursegroups}` or that has `tiles` renders as `.ulms-section` unless an explicit `'surface' => true|false` is supplied.
3. **Non-navigational meta → `ulms-chip`.** In `local/ulms_dashboard/lib.php`, quick-access links with no destination (academic period, course count, progress) render as non-interactive `ulms-chip` rather than button-like `ulms-nav-pill` (defect #9/§5). Only real `<a>` destinations keep `ulms-nav-pill`.
4. **Theme version bump** `2026062200` → **`2026120200`** to cache-bust the recompiled CSS.
5. **`ulms-panel` → `ulms-section`** conversions listed in §1.3 (direct application of the approved §5 single-surface direction).

Already approved by the user before this phase: the SCSS partial strategy, self-hosted Inter, the spec palette mapped onto existing tokens, and the environment/screenshot approach.

---

## 5. §15 — Performance & maintainability

- No new frontend frameworks (no React). Reuses Moodle/Bootstrap.
- Duplicated "layer" styles retracted at the source rather than overridden again.
- Tokens/partials provide reusable, single-source values.
- Asset compilation preserved: `default.scss` remains the compile entry point; the theme font uses Moodle's standard cache-busting font handler (`[[font:theme|…]]`).

### 5.1 Before/after measurements (representative)

These are **representative** measurements on the local dev instance, not production
benchmarks.

**Stylesheet source size** (`theme/ulms_university/scss/preset/default.scss`):

| | Bytes |
|---|--:|
| Baseline `28253677f` (main) | 324,432 |
| Release candidate | 332,516 |
| Delta | **+8,084 (+2.5 %)** |

The increase is the Phase One design-system/token work plus the Phase Two landmark
retarget and mobile quick-access grid; no frontend framework or runtime dependency was
added.

**Firefox 159.0 page `loadMs`** (Playwright, desktop 1440 / mobile 390):

| Route | Desktop | Mobile |
|---|--:|--:|
| `/student/` dashboard | 2448 | 2168 |
| `/student/courses/` | 1694 | 1587 |
| `/student/grades/` | 1558 | 1576 |
| `/course/view.php?id=18` | 2429 | 2162 |

Full detail and the cross-browser/responsive matrix are in the testing report §4.8 and
`after-v2/cross-browser/cross-browser-v2.json`. A full production performance-timing run
was not required by the spec and is out of scope for this pass.
