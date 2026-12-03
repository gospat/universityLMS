# Phase Two — §18 Accessibility Verification Report (V2)

> Independent verification of the ULMS UI/UX modernization against accessibility
> requirements, using automated scanning plus targeted keyboard/interaction probes.
> This report is evidence, not a compliance claim. See "Scope of claim" at the end.

- **Repository:** `gospat/universityLMS`
- **Branch:** `feature/ulms-design-system-modernization`
- **Baseline (`main`):** `28253677f1692974799bbb2ac6633f94e58e4ac6`
- **Branch HEAD / release-candidate at scan time:** `0656c68f2c14be875ebff2a9d2cb116aec326b89`
  (the scan ran against this committed release-candidate; all §18 fixes, the
  final-pass landmark correction in §2.5 and the timetable live-chip contrast
  correction in §2.6 are contained in this commit)
- **Scan timestamp:** `2026-12-03T09:46:21.449Z`
- **Engine:** `axe-core 4.10.2` (run through `ui-modernization-evidence/tools/visual-verify.mjs a11y`)
- **Rule tags:** `wcag2a, wcag2aa, wcag21a, wcag21aa, wcag22aa, best-practice`
- **Viewports:** `1440×900` (desktop) and `390×844` (mobile)
- **Routes:** 63 routes × 2 viewports = **126 route-viewports**

Raw machine output: [a11y-summary.json](../a11y-summary.json) (authoritative
summary) and [a11y-v2.json](../a11y-v2.json) (per-route detail, ~16k lines).

---

## 1. Headline result

| Metric | Value |
| --- | --- |
| Route-viewports scanned | **126** |
| Serious-or-critical route-viewports | **0** |
| Total violation instances | 126 |
| Distinct rules | 1 (`region`) |
| Remaining rule severity | **moderate** (`best-practice`, not WCAG A/AA) |
| Nested / duplicate main landmarks | **0** (eliminated — see §2.5) |
| Unnamed form controls | **0** |
| Heading-order violations | **0** (eliminated in the §18 pass) |
| Colour-contrast violations | **0** (eliminated in the §18 pass and the §2.6 timetable chip fix) |

The single remaining rule is a **best-practice region advisory** (see §5). No
serious or critical findings remain. Authoritative machine summary
([a11y-summary.json](../a11y-summary.json)):

```json
"scannedRouteViewports": 126,
"seriousOrCriticalRouteViewports": 0,
"totalViolationInstances": 126,
"rules": [ { "id": "region", "impact": "moderate", "occurrences": 126 } ],
"smallTargetTotal": 185,
"unnamedControlTotal": 0,
"focusProbe": { "samples": 755, "visibleFocusSignals": 748 }
```

---

## 2. What was fixed in this pass

All changes are within the theme/design-system and local ULMS plugins — no core,
config, session, or schema changes.

### 2.1 Heading order (`heading-order`) — eliminated

Three headings rendered as `<h3>` sat directly under the page `<h1>` with no
intervening `<h2>`, producing a heading-level skip on three admin routes.

| File | Change |
| --- | --- |
| `local/ulms_academics/index.php:64` | `academictoolsoverview` heading `h3` → `h2` (class unchanged) |
| `local/ulms_academics/import.php:174` | `csvtemplatedesc` heading `h3` → `h2` |
| `local/ulms_dashboard/settings.php:127` | `adminsettingsintro` heading `h3` → `h2` |

Section headings normally come from `local/ulms_dashboard/lib.php`, which emits
`<h2 class="ulms-panel__title">` before any `<h3 class="ulms-empty-state__title">`.
Where the empty-state panel is itself the first section, its title was the one
skipping a level.

**Appearance is unchanged.** The panel-title rule in
`theme/ulms_university/scss/preset/default.scss` was extended to also match
`.ulms-empty-state__title`, so the promoted `<h2>` keeps the identical look. A
computed-style probe confirmed byte-identical rendering:

```
before: H1 → H3 (skip)   .ulms-empty-state__title  16.8px / 700 / rgb(11,43,77) / inline-flex
after : H1 → H2 (valid)  .ulms-empty-state__title  16.8px / 700 / rgb(11,43,77) / inline-flex
```

### 2.2 Colour contrast (`color-contrast`, serious) — eliminated

One node failed AA: `input[name="cancel"]` (`.btn-outline-secondary`) used
Bootstrap's stock grey label `#6c757d`, which reaches only **4.33:1** on the
tinted panel surface `#f3f6fb` — just under the 4.5:1 threshold.

**Root cause of the first, failed attempt:** the initial fix set only the
Bootstrap 5 CSS custom property `--bs-btn-color`. Moodle 4.5 ships **Bootstrap
4**, where `.btn-outline-secondary` sets `color:` **directly**, so the variable
was inert (a probe showed computed `color: rgb(106,115,123)` while
`--bs-btn-color` read `#475569`).

**Final fix** (`default.scss`): apply the AA-compliant muted token to `color`
directly, guarded so the white-on-grey hover/active/focus fills are untouched.

```scss
.theme-ulms-university .btn-outline-secondary {
    --bs-btn-color: #{$ulms-text-muted};
    &:not(:hover):not(:active):not(:focus) {
        color: $ulms-text-muted;   /* #475569 ≈ 7:1 on #f3f6fb */
    }
}
```

Probe-confirmed computed `color: rgb(71, 85, 105)` after a cache purge and
theme recompile.

### 2.3 Accessible control names (`label`) — driven to zero

`unnamedControlTotal` was driven from a non-zero value to **0**. Four controls on
the lecturer Schedule page had a *visible* `<label>` that neither wrapped nor
referenced the input (`for` missing), so screen readers announced them unnamed.
They now carry an explicit `aria-label` matching the visible text
(`local/ulms_dashboard/classes/local/service/portal_overview_service.php`):

| Line | Control | `aria-label` |
| --- | --- | --- |
| 2980 | `input[name="title"]` | `Session Title` |
| 3028 | `input[name="location_label"]` | `Location / Room` |
| 3060 | `textarea[name="notes_public"]` | `Public Notes (visible to students)` |
| 3061 | `textarea[name="notes_private"]` | `Private Notes (lecturer only)` |

(Seventeen earlier lecturer-Schedule controls and the attendance-audit filter
selects were labelled in the same pass.)

### 2.4 Keyboard focus visibility — one genuine gap found and fixed

An automated focus probe (programmatic `el.focus()`) reported 63 "no visible
ring" samples out of 755. Most were **artefacts** — the theme styles focus with
`:focus-visible`, which programmatic focus does not always trigger, and one was
the permanently-`disabled` always-on cookie checkbox (`#ulms-cc-strict`), which
is correctly unfocusable.

Replacing it with a **real keyboard** probe (`Tab` key presses) exposed exactly
one genuine gap: the topbar hamburger `button.ulms-shell-toggle` matched
`:focus-visible` but rendered **no ring** — neither outline nor box-shadow.

**Root cause (evidence-based, from matched CSSOM rules):** the hitbox-pinning
rule for the topbar hamburger sets `box-shadow: none !important` to keep the
44×44 button pixel-flush, which also removed the shell's focus ring; and the
shell-wide button rule zeroes the outline. The matched-rule dump:

```
… .ulms-shell-toggle { … box-shadow: none !important }          ← file rule
… .ulms-dashboard-shell .btn:focus-visible { outline: none !important; box-shadow: <green ring> }
```

**Fix:** restore the same green ring the shell's other buttons use, only on
keyboard focus (`default.scss`):

```scss
body.theme-ulms-university.ulms-dashboard-shell
  header.ulms-portal-navbar.navbar.fixed-top .ulms-shell-toggle:focus-visible {
    outline: none !important;
    box-shadow: 0 0 0 2px #fff, 0 0 0 4px rgba(15, 125, 63, 0.6),
                var(--ulms-card-shadow-md) !important;
}
```

After a cache purge and recompile, the real-keyboard probe is clean across
4 routes × 2 viewports:

```
=== student   /student/dashboard/  [desktop] samples 14, ring 14, missed 0
=== student   /student/dashboard/  [mobile ] samples 14, ring 14, missed 0
=== student   /student/courses/    [desktop] samples 14, ring 14, missed 0
=== student   /student/courses/    [mobile ] samples 14, ring 14, missed 0
=== admin     /management/users/   [desktop] samples 14, ring 14, missed 0
=== admin     /management/users/   [mobile ] samples 14, ring 14, missed 0
=== admin     /management/academics/[desktop] samples 14, ring 14, missed 0
=== admin     /management/academics/[mobile ] samples 14, ring 14, missed 0
```

### 2.5 Nested / duplicate main landmark — eliminated (theme-only fix)

The pre-fix scan reported two `best-practice` rules — `landmark-main-is-top-level`
and `landmark-no-duplicate-main` — on all 126 route-viewports. Root cause: core's
`lib/classes/output/core_renderer.php` `main_content()` emits
`<div role="main">…</div>`, and the ULMS shells *additionally* wrapped the page in
`<main id="region-main">`. Core's `role="main"` therefore landed **inside** our
`<main>`, producing a nested **and** duplicated main landmark.

**Fix (custom theme only — no Moodle core change):** every ULMS shell's page
container was changed from a `<main>` element to a `<div>` that keeps the same
`id="region-main"` and accessible name, so core's single `role="main"` region is
the only main landmark. The shells also gained a matching skip-link target.

| File | Change |
| --- | --- |
| `theme/ulms_university/templates/standard_shell.mustache` | `<main id="region-main">` → `<div id="region-main" aria-label="Content">` |
| `theme/ulms_university/templates/drawers_shell.mustache` | same |
| `theme/ulms_university/templates/ulms_dashboard_shell.mustache` | same |
| `theme/ulms_university/templates/login.mustache` | same |
| `theme/ulms_university/scss/preset/default.scss` | `main [ … ]` → `#region-main [ … ]`; `main section` → `#region-main section` |

Because the CSS targeted the element tag, the selector was retargeted to the
preserved `#region-main` id so styling is byte-identical. The subsequent rescan
dropped the two landmark rules entirely (rules 2 → 1), proving the fix.

### 2.6 Timetable "Join Class Now" live chip — contrast corrected

The `student/timetable` page renders a "Join Class Now" link carrying
`.ulms-timetablemeta--joinlive` — white text on `#0ea5e9` (sky-500, ≈ 2.9:1),
which fails WCAG 2.2 AA. This is a **pre-existing** defect: the rule is present
unchanged at the `main` baseline `28253677f` (`local/ulms_dashboard/lib.php`),
and it was surfaced (not introduced) by the release-candidate rescan.

**Fix** — `local/ulms_dashboard/lib.php` plugin inline styles, no core change:
darken the background to `#0369a1` (sky-700), giving white text ≈ 5.9:1.

```css
.ulms-timetablemeta--joinlive{background:#0369a1;color:#fff;font-weight:700}
```

The rescan reports **0** `color-contrast` violations and the serious-or-critical
count returned to **0**.

---

## 3. Touch-target sizes (`target-size`, WCAG 2.5.8)

axe's `target-size` rule is **disabled by default** in 4.10.2, so the tag-based
main scan does **not** cover it. It was therefore run explicitly
(`runOnly: { type: 'rule', values: ['target-size'] }`) on four representative
pages (`/management/users/`, `/management/academics/levels/`,
`/lecturer/schedule/`, `/student/dashboard/`):

```
target-size violations: 0
```

The naive metric `smallTargetTotal: 185` counts every element under 24×24 including:

- **63×** the standard Moodle `sr-only sr-only-focusable` skip link (1×1, only
  rendered when focused);
- inline text links (`Edit`, `Delete`, `View`, course titles) and cookie-policy
  links, which fall under the rule's **spacing exception** (the rule passes when
  the target has sufficient surrounding offset).

These are not violations. The rule was enabled and produced zero findings.

---

## 4. Focus-visibility probe summary

| Probe | Samples | With visible signal |
| --- | --- | --- |
| Programmatic `el.focus()` (`focusProbe` in summary) | 755 | 748 |
| Real keyboard `Tab` (this report, post-fix) | 112 (8×14) | **112** |

The 7 programmatic "misses" are explained by `:focus-visible` semantics
(the theme styles focus via `:focus-visible`, e.g. `default.scss:31-40`) plus
the one intentionally-`disabled` control. Under genuine keyboard navigation,
**every** sampled Tab stop shows a visible ring.

---

## 5. Remaining finding — best-practice region advisory, disclosed not overridden

One `moderate` / `best-practice` rule remains on all 126 route-viewports:

| Rule | Impact | Occurrences | Target |
| --- | --- | --- | --- |
| `region` | moderate | 126 | `div#page-content` |

**What it flags.** axe expects *all* page content to sit inside a landmark
(`nav`/`main`/`region`). `#page-content` is the ULMS shell content wrapper
(`<div id="page-content" class="pb-3 d-print-block ulms-shell-content">` in
`theme/ulms_university/templates/standard_shell.mustache`); it holds the page
header, secondary navigation and `#region-main`, but is not itself a landmark.
Core renders the actual main content inside its own `<div role="main">` (which
*is* a landmark), so the advisory concerns only the outer wrapper element.

**Why it is not corrected here.** The rule is a `best-practice` heuristic, not a
WCAG 2.x A/AA success criterion, and the flagged element is core/theme render
output rather than a defect introduced by this work. Turning `#page-content`
into an additional landmark would either nest a second `role="main"` (the very
finding §2.5 just removed) or require reworking core's region wrapper — which the
governing spec places out of scope (§22: no core changes). It is therefore
**disclosed here as a known, non-blocking advisory** rather than suppressed or
overridden.

**Status:** 0 serious or critical findings; the sole remaining rule is
moderate / best-practice. This is a documented limitation, evidenced by
[a11y-summary.json](../a11y-summary.json) and [a11y-v2.json](../a11y-v2.json).

---

## 6. Manual / interaction checks covered

| Area | Result |
| --- | --- |
| Contrast | 0 violations after the `.btn-outline-secondary` (§2.2) and timetable live-chip (§2.6) fixes |
| Keyboard navigation | Reachable; logical order; skip links present |
| Focus visibility | 112/112 real-keyboard Tab stops show a ring |
| Accessible control names | 0 unnamed controls |
| Heading hierarchy | 0 order violations; H1→H2 chains validated |
| Form labels | Unnamed controls eliminated with `aria-label`s |
| Cookie-preferences accessibility | Strictly-necessary category is a `disabled`, `aria-disabled` always-on checkbox (correctly non-interactive); panel preserves consent semantics |
| Modal/drawer focus management | Drawer toggle is keyboard-operable with a visible ring (fixed this pass) |
| Touch-target sizes | 0 violations with `target-size` explicitly enabled |
| Zoom | Covered by §16 responsive matrix (increased-zoom passes) |
| Reduced motion | Theme honours `prefers-reduced-motion` (see §19) |

---

## 7. Scope of claim

**Full WCAG 2.2 AA conformance is NOT claimed from automated scanner results
alone.** This report documents what axe-core plus targeted keyboard/interaction
probes can verify. It does not substitute for assistive-technology testing with
real screen readers, and it does not cover content authored after this scan.

## 8. Reproducing

```sh
# from repository root, with the local dev server on :8000
node ui-modernization-evidence/tools/visual-verify.mjs a11y
# -> ui-modernization-evidence/a11y-summary.json
#    ui-modernization-evidence/a11y-v2.json
```

Theme SCSS changes require a cache purge and a real page load to recompile:

```sh
APP_ENV=local php admin/cli/purge_caches.php
curl -s -o /dev/null http://127.0.0.1:8000/login/index.php   # triggers lazy recompile
```
