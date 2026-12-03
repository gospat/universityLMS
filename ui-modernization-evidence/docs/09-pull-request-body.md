> Prepared per spec §23. **Do not merge** — awaiting independent review and explicit approval.
> Documentation set: [`ui-modernization-evidence/docs/`](https://github.com/gospat/universityLMS/tree/feature/ulms-design-system-modernization/ui-modernization-evidence/docs)

**Suggested PR title:** Modernize BELLSTECH LMS UI/UX and establish a unified platform-wide design system

## Executive summary

This PR modernizes the BELLSTECH University LMS interface and establishes a unified,
token-based design system for the `ulms_university` theme, without changing any
functional, security or academic behaviour. It replaces the theme's 7,331-line SCSS
monolith with a token layer plus component partials, adopts self-hosted Inter and the
spec palette, fixes the excessive card nesting platform-wide (spec §5), repairs a Moodle
core form-layout regression (spec §12), and adds a full evidence package (gallery,
manifest, §17 coverage matrix, audit and implementation reports) — 305 after-captures,
all with zero horizontal overflow.

The change set is complete for the work performed and ready for independent review. It is
**not** deployed, **not** merged, and several coverage items are explicitly outstanding
(§ Known limitations).

- Base commit (`main`): `28253677f1692974799bbb2ac6633f94e58e4ac6`
- Branch: `feature/ulms-design-system-modernization`
- **Implementation commit (frozen code state): `54ccefdec4eec7125e128af4ca9ad159bca6c263`**
- Final commit SHA: the branch tip at the moment this PR is opened (the tip advances only
  with documentation/evidence commits after `54ccefdec`; no code changes after it)

## Original problems

- A single 7,331-line `default.scss` with stacked override "layers" and 1,830+
  `!important` declarations.
- Excessive card nesting (spec §5): 108 of 126 measured states showed nested card
  surfaces, up to 3 levels deep.
- Decorative borders/shadows on headings, values and descriptions; radii up to 20px;
  pills used for long descriptions.
- A `form > fieldset` grid rule that re-flowed **every** core Moodle form under the shell,
  squeezing the TinyMCE editor to 249px.
- Inconsistent sidebar icon/label alignment and spacing, oversized welcome sections,
  right-aligned page titles, and weak typographic hierarchy.
- The 18 enumerated §3 defects (see the audit report).

## Root causes

Documented in [`docs/01-frontend-audit-report.md`](https://github.com/gospat/universityLMS/blob/feature/ulms-design-system-modernization/ui-modernization-evidence/docs/01-frontend-audit-report.md):

- **Monolithic preset** — no token layer, so every change was an override of the previous
  override, driving `!important` saturation.
- **Missing single-surface principle** — panel wrappers and their item surfaces both
  painted a background/border/shadow, producing double surfaces.
- **Over-broad descendant selectors** that reached into native Moodle components
  (`form > fieldset`, `main [class*="card"]`).
- **Partials imported at the top of the preset**, so a bare-class rule in a partial loses
  the cascade to a later shell-scoped rule (fix pattern documented).

## Implementation approach

Design-system-first, then targeted template/renderer modernization, on one coordinated
branch (spec §25). Phase order per §18: audit/baseline → design system → shell → student →
staff → admin → public/auth → Moodle compatibility → testing/evidence → documentation.
Presentation-layer changes only; no core patch was added for cosmetic purposes.

## Design system changes

- New partials: `_tokens.scss` (semantic colour / type / spacing / radius tokens),
  `_mixins.scss`, `_typography.scss` (self-hosted Inter via Moodle's font handler),
  `_components.scss` (canonical shared components).
- Spec palette adopted as token values, preserving the institutional blue identity
  (navy `#123B60`, action `#17558A`, app bg `#F4F6F9`, …).
- Inter typography hierarchy and the 4/8/12/16/24/32/40/48 spacing scale.
- Radii canonicalised to `--ulms-radius-card: 12px`; decorative borders/shadows removed.
- Single-surface principle applied centrally in `local_ulms_dashboard_render_panel()` and
  to the two hand-written dashboard columns (a borderless `.ulms-section`), with a
  higher-specificity reset so the shell's forced panel surface cannot re-nest a card.
- Full detail: [`docs/02-design-system.md`](https://github.com/gospat/universityLMS/blob/feature/ulms-design-system-modernization/ui-modernization-evidence/docs/02-design-system.md).

## Student portal improvements

Single-surface dashboard sections; §7 header (left-aligned title + description, consistent
action position); reduced welcome height; oversized status pills removed; Inter/token
typography. **No academic data was invented**; components without a backend source are
documented separately. See [`docs/03-page-modernization-report.md`](https://github.com/gospat/universityLMS/blob/feature/ulms-design-system-modernization/ui-modernization-evidence/docs/03-page-modernization-report.md).

- **§8.5 finding:** "Current academic period not yet configured." is **not** a UI defect.
  `local_ulms_academics | currentsessioncode` is unset, so the dashboard correctly degrades
  to a fallback label. **No production academic session was configured.** Recommended
  action: an administrator sets the current session code.

## Staff and lecturer portal improvements

Same single-surface + header + typography treatment; the lecturer dashboard's nested
surfaces went **5 → 0**. All capabilities, permissions and exam rules were preserved.

## Administrator portal improvements

Item-grid panels converted to borderless sections; enterprise header; token decorations.
No operational information was concealed and no capability was removed.

## Authentication interface improvements

Landing and role-login surfaces use the token colours/radius, with the portal card grid in
a borderless section (it was a card grid nested inside a panel). **Auth decisions,
rate-limit policy, session handling and password validation were not modified** (§11/§16).
No sensitive diagnostics appear on error pages.

## Moodle compatibility verification

- **Fixed:** removed the `form > fieldset` grid hijack. Verified TinyMCE editor
  **249px → 786px**, `fieldset { display: block }`, and `form>fieldset` **0 occurrences**
  in the compiled CSS.
- **Verified harmless:** the broad shell selectors (`main [class*="card"]:not([class*="ulms-"])`,
  `[class*="summary"]`, `[class*="grid"] >`, `main input/select/textarea`) apply to core
  pages by design and have **0 matches** on gradebook, assignment grading, forum and
  participants pages.
- 12 core surfaces probed (course, participants, course edit, gradebook, forum, forum
  post, assign, assign grading, quiz, question bank, calendar, messages): all HTTP 200,
  overflow 0, shell applied. Metrics table in the technical report.
- **Blocked/not locally testable:** Kortext content picker (tool configured, 0 LTI course
  modules), file-picker dialogue, drag-and-drop upload, quiz attempt (headless limits).
- Security headers (`frame-ancestors 'self'`, Kortext `frame-src`) **unchanged**, still
  guarded by `theme/ulms_university/tests/security_headers_test.php`.
- Detail: [`docs/04-technical-implementation-report.md`](https://github.com/gospat/universityLMS/blob/feature/ulms-design-system-modernization/ui-modernization-evidence/docs/04-technical-implementation-report.md).

## Responsive design improvements

Every captured page was asserted to have
`documentElement.scrollWidth == clientWidth` (zero horizontal overflow) at 1440×900 and
390×844 — **0 overflow** across 305 after-rows. Mobile drawer with focus management, Esc to
close and no background scroll. Additional widths (1920/1280/1024/768/320) remain
outstanding per page.

## Accessibility improvements

0 images missing `alt`; heading hierarchy inspected; shell drawer accessibility guarded by
`theme/ulms_university/tests/sidebar_aria_state_test.php`. A full axe/WCAG 2.2 AA contrast,
keyboard and screen-reader audit was **not** performed in this pass and is **not** claimed
(spec §14 forbids claiming compliance from a scanner alone).

## Functional regression results

No functional, security or academic behaviour was changed. Route-level probes confirmed
HTTP 200 + zero overflow across all portals; the security-critical behaviour is exercised
by the existing PHPUnit suites in CI. Full area-by-area table (with honest
"render verified — not exercised end-to-end" markers) in
[`docs/05-testing-report.md`](https://github.com/gospat/universityLMS/blob/feature/ulms-design-system-modernization/ui-modernization-evidence/docs/05-testing-report.md).

## CI results

Workflow **ULMS CI** (`.github/workflows/ulms-ci.yml`), triggered by push to this branch.

| | |
|---|---|
| Run id | **46591320767** |
| Commit | `8790aeafad70f67f30daae99de464df84f65881e` |
| Conclusion | **success** (4/4 jobs) |
| Run URL | https://github.com/gospat/universityLMS/actions/runs/46591320767 |

Other green runs: `46588831907` on the code commit `54ccefdec`, and `46593151650` on the
documentation commit `4c9b059fe` — all **success (4/4 jobs)**.

Required PHPUnit gate annotation (merge gate):

```
Required ULMS PHPUnit suites: 375 test(s), 2437 assertion(s), 0 failure(s), 0 error(s), 0 skipped.
```

Jobs: PHP syntax + Composer validation **success**; Moodle coding standard (advisory)
success; PHPUnit required **success**; PHPUnit full suite (advisory) success. Totals match
the approved production baseline (375 / 2,437) — **no regression**.

## Screenshot evidence references

- Comparison gallery: [`ui-modernization-evidence/index.html`](https://github.com/gospat/universityLMS/blob/feature/ulms-design-system-modernization/ui-modernization-evidence/index.html)
- Machine-readable index: [`ui-modernization-evidence/manifest.csv`](https://github.com/gospat/universityLMS/blob/feature/ulms-design-system-modernization/ui-modernization-evidence/manifest.csv) (479 rows)
- The ~76 MB PNG collection is delivered as a downloadable artifact rather than committed (spec §19).

## Page coverage matrix

[`ui-modernization-evidence/coverage-matrix.csv`](https://github.com/gospat/universityLMS/blob/feature/ulms-design-system-modernization/ui-modernization-evidence/coverage-matrix.csv)
— 80 rows, the 13 §17 fields, grouped by portal.

## Known limitations

Reported honestly; nothing untested is claimed as tested:

- Only **Chrome 158.0.8127.37** was used for visual verification. **Firefox and Safari were
  not tested.**
- Additional responsive widths (1920/1280/1024/768/320) not captured per page.
- Full WCAG 2.2 AA audit (contrast, keyboard, screen reader, zoom, reduced motion) outstanding.
- Kortext content picker not locally testable (0 LTI course modules); file-picker dialogue,
  drag-and-drop upload and quiz-attempt submission not automatable headless.
- §15 temporary-CSS-file warnings **not reproduced locally** (theme build is clean, no
  custom temp-file code); documented as an open, environment-specific observation.
- Several parameterised admin routes return 404/500 on invalid parameters by design
  (documented, not UI defects).
- Phase-2 remainder (further de-monolithising `default.scss`, folding three inline `<style>`
  blocks from `local/ulms_dashboard/lib.php`, tokenising `local/ulms_auth/auth-ui.css`) is
  optional and not included here.

## Deployment considerations

**No deployment has been performed and none is performed by this PR.** Deployment is the
production administrator's responsibility. The change bumps the theme plugin version
(`2026062200 → 2026113001`) and adds SCSS partials, so a deploy requires a Moodle upgrade
(`admin/cli/upgrade.php`) and a cache purge (`admin/cli/purge_caches.php`), in a maintenance
window.

## Rollback considerations

A plain `git revert` is **not** sufficient: the theme version bump means Moodle's stored
version can run ahead of rolled-back code. A **forward-version rollback** (revert the code,
then set `version.php` above `2026113001`) plus a cache purge is the recommended path. Full
procedure in
[`docs/06-release-and-rollback-guide.md`](https://github.com/gospat/universityLMS/blob/feature/ulms-design-system-modernization/ui-modernization-evidence/docs/06-release-and-rollback-guide.md).

---

**Do not merge.** Awaiting independent review and explicit approval.
