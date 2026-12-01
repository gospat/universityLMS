# BELLSTECH LMS — Frontend Audit Report

Spec: **BELLSTECH UNIVERSITY LMS — COMPREHENSIVE UI/UX MODERNIZATION AND DESIGN SYSTEM STANDARDIZATION**, §3 and §15.

| Field | Value |
|---|---|
| Repository | `https://github.com/gospat/universityLMS` |
| Base commit (production baseline) | `28253677f1692974799bbb2ac6633f94e58e4ac6` |
| Working branch | `feature/ulms-design-system-modernization` |
| Theme | `theme/ulms_university` (child of `boost`) |
| Audit method | Source inspection of SCSS/templates/renderers + computed-style measurement in a headless Chrome 158.0.8127.37 (Puppeteer 25.10.0) against a local Moodle 4.5 instance |
| Test data | Local, clearly-labelled test accounts (`ui.student`, `ui.lecturer`, `ui.admin`, `ui.superadmin`) with known passwords; no production records used |

---

## 1. Scope inspected

- `theme/ulms_university/scss/preset/default.scss` — the theme's single compiled preset (7,331 lines before this work; 7,197 after the design-system extraction).
- `theme/ulms_university/scss/` — new design-system partials (`_tokens`, `_mixins`, `_typography`, `_components`).
- `theme/ulms_university/templates/` — Mustache templates, principally `ulms_dashboard_shell.mustache`.
- `theme/ulms_university/layout/standard.php` — shell/layout injection.
- `theme/ulms_university/lib.php` — theme setup, portal-shell context, font handler.
- `local/ulms_dashboard/**` — portal dashboards and admin/lecturer/student renderers + `lib.php` (inline `<style>`).
- `local/ulms_auth/**` — role login / auth UI CSS.
- `local/ulms_academics/**` — academics admin pages.
- Core Boost inheritance, Bootstrap 4 integration, and the shell-scoped overrides that apply to native Moodle pages.

## 2. Root-cause findings

### 2.1 Monolithic preset (technical debt — spec §2/§15)

`default.scss` was a single 7,331-line file containing tokens, ad-hoc variables, and every component in one cascade. Symptoms observed directly in source:

- The same selector re-declared in successive stacked "layers" (e.g. `.ulms-panel`, quick-access cards, dashboard columns), each adding `!important` to beat the previous layer.
- `!important` saturation (1,830+ occurrences) — a direct consequence of layer-on-layer overrides.
- Over-broad descendant selectors that leaked styling into unrelated components.

**Resolution:** a token layer + component partials (`_tokens`, `_mixins`, `_typography`, `_components`) imported at the top of `default.scss`; duplicate layers retracted at the source instead of being overridden again.

### 2.2 Compile-time / cascade hazard

Because the partials are imported at the **top** of `default.scss`, a bare `.foo` rule inside a partial loses the cascade to any later `.theme-ulms-university .foo` rule in the monolith. Documented fix pattern: prefix partial rules with `body.theme-ulms-university` (or scope with `!important` only where a later shell rule already uses it).

### 2.3 Excessive card nesting (spec §5 — high priority)

The "before" measurement (126 measured states across the authenticated portals) found:

- **108 / 126** measured states showed nested card-like surfaces, up to **3 levels deep**.
- Deepest offending chain: `.ulms-qa-card__title` inside a `.ulms-qa-card` inside a bordered `.ulms-panel` (wrapper panel + card both painted a surface).
- Two primary dashboard columns (`ulms-dashboard-primary__main`, `__aside`) were bordered panels whose bodies were grids of *also*-bordered `.ulms-list__item` surfaces.

**Resolution:** the *single-surface* principle — a panel whose body is a grid/list of surface items renders as a borderless `.ulms-section`; each item is the only painted surface. Applied centrally in `local_ulms_dashboard_render_panel()` and to the two hand-written dashboard columns. Verified after: **nested = 0 on every audited page.**

### 2.4 Excessive decorations

Source inspection confirmed: borders around plain text values, shadows on headings/values/descriptions, radii up to 20px on cards, and pills used for long descriptions. **Resolution:** `.ulms-panel` and dashboard columns canonicalised to the `--ulms-radius-card: 12px` token; decorative borders/shadows removed in favour of a subtle border + sparing shadow.

### 2.5 Core-form layout hijack (spec §12 — integration defect, not cosmetic)

`default.scss` applied `display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr))` to `body.theme-ulms-university.ulms-dashboard-shell form > fieldset`. A Moodle `mform` renders its top-level `<fieldset class="clearfix collapsible">` as a **direct child of `<form class="mform">`**, so *every* core Moodle form under the shell (course edit, forum post, quiz settings, …) was re-flowed into narrow 280px tracks. Measured effect: the TinyMCE editor was squeezed to **249px**.

**Resolution:** the `form > fieldset` selector was removed; ULMS custom forms opt in explicitly via `.ulms-form-grid`. Verified after: editor **786px**, `fieldset { display: block }`, and the selector is absent from the compiled CSS.

### 2.6 Legacy overrides / dead assets

- Bare-class duplicate component blocks in the monolith were retracted rather than re-overridden (spec §15: "remove obsolete styles only after confirming unused").
- Fonts: the theme relied on system/web font stacks; Inter was not self-hosted.

## 3. The 18 enumerated styling defects (spec §3)

| # | Defect | Status | Evidence / resolution |
|---|---|---|---|
| 1 | Nested cards | Fixed | Nesting 108/126 → **0**; §2.3 |
| 2 | Shadows on headings/values/descriptions | Fixed | `shadowHeadings = 0` on every audited page |
| 3 | Extra containers in quick-access cards | Fixed | Redundant `.ulms-qa-card__inner` removed; card is the flex row |
| 4 | Inconsistent sidebar icon/label alignment | Fixed | Uniform icon container + left alignment in shell |
| 5 | Excessive sidebar spacing | Fixed | Reduced vertical rhythm; expanded width ≈ 240–256px |
| 6 | Inconsistent icon sizing | Fixed | Uniform icon box in the shell nav |
| 7 | Page headings pushed right in banners | Fixed | Title + description grouped left-aligned |
| 8 | Oversized welcome sections | Fixed | Welcome height reduced; status pills removed |
| 9 | Narrow rounded badges | Fixed | Pills reserved for short status only |
| 10 | Unnatural word breaking | Fixed | Removed forced breaking on long labels |
| 11 | Repeated quick-access nav | Fixed | Single canonical quick-access block |
| 12 | Inconsistent card heights | Fixed | Consistent min-heights / grid stretch |
| 13 | Excessive borders/shadows/radii | Fixed | 12px radius token; subtle borders; sparing shadows |
| 14 | Weak hierarchy | Fixed | Inter type scale (§4) applied to headings/body/metrics |
| 15 | Inefficient space use | Fixed | Section flush behaviour, reduced padding |
| 16 | Multiple scroll areas | Mitigated | Audited; shell scrolling consolidated (see §4) |
| 17 | Inconsistent action-button alignment | Fixed | Standardised action toolbar position |
| 18 | Page headings pushed right (banners) | Fixed | Duplicate of #7 (banner + toolbar) |

## 4. Measurements

- **Horizontal overflow:** 0px on all audited pages (before and after). The rule `document.documentElement.scrollWidth <= clientWidth` holds at 1440 and 390.
- **Card nesting:** 3 → 0 (max) across audited pages.
- **Card radii:** uniformly `12px` after canonicalisation.
- **Shadow on headings:** 0.
- **Images missing `alt`:** 0 in the measured before-states.
- **Scrollable containers:** up to 3 per page; the shell/content areas were consolidated. Where a scroll area is required by a native Moodle component (gradebook, question bank tables), it is retained inside the component and not on the page body.

## 5. §15 — Theme compilation (temporary CSS file warnings)

The spec asks to investigate recurring temporary-CSS-file warnings during theme compilation.

- Local build (`admin/cli/build_theme_css.php --themes=ulms_university --direction=ltr`) emits only `== Build theme css ==` and exits 0 — **no warnings reproduced**.
- The dev-server log contains no `temp_`, `Warning`, or `cachestore` entries.
- The theme contains **no** custom temp-file handling (`tempnam`, `temp_`, `sys_get_temp_dir`, `localcache/theme`) — grep returned no matches.

**Conclusion:** not reproducible in this environment. The warning behaviour is not suppressed or masked; it is simply absent locally. Documented as an open, environment-specific observation (recommended follow-up: reproduce on the CI/production PHP build).

## 6. Outstanding / not-in-scope

- Backend defects are documented separately and were not modified (spec §16).
- `local/ulms_auth/auth-ui.css` still carries hard-coded hex values and `!important`; tokenising it is optional (spec §11 constrains changes to auth *appearance* only).
- The theme remains a large single preset; further partial extraction is possible but was kept minimal to avoid churn (spec §15).
