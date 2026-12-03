# BELLSTECH LMS — Final Independent Screenshot Review: Corrections Report

**Scope:** targeted correction exercise for the 7 items raised during independent
visual inspection of the 802-screenshot evidence archive. No new design direction.
No change to authentication, session integrity, rate limiting, CSP, database
schema, user permissions, academic business logic or Moodle core for cosmetic
purposes.

| | |
|---|---|
| Working branch | `feature/ulms-design-system-modernization` |
| Baseline branch tip under review | `5a433daee5a05b21cb371c619854b818face323a` |
| Application source commit the historical evidence was captured against | `0656c68f2c14be875ebff2a9d2cb116aec326b89` |
| Fix commit (this exercise) | `17b2ca1f777b75266a22bed370275a48f9bbe033` |
| Evidence commit | `679d7d5ab868f8ac650688de4dd621e9a90359df` |
| CI (required) | run [47114436371](https://github.com/gospat/universityLMS/actions/runs/47114436371) — **success**; PHPUnit required 409 test(s), 2586 assertion(s), 0 failure(s), 0 error(s), 0 skipped |
| Deploy target | none — **not merged to `main`, not deployed** |

The commits between `0656c68f2` and `5a433dae` are documentation/evidence-only
(`Regenerate Phase Two evidence…`, `Record … CI run`, `Finalize repository-status
rows…`); no application source changed, so `0656c68f2` is the correct identity for
all historical screenshots.

---

## Item 1 — Native Moodle assignment grading table (HIGH)

**Defect.** At 1440px the `mod/assign` grading table (`#submissions`) compressed
its columns so that headings and data wrapped letter-by-letter. Affected columns:
Select, Email address, Last modified (submission), Online text, Submission
comments, Last modified (grade), Submission status.

**Root cause (computed styles / devtools).** The theme root sets
`overflow-wrap: anywhere` on `.theme-ulms-university` (used so long unbroken
strings break inside flex/grid components). Unlike `break-word`, the `anywhere`
value **participates in intrinsic min-content sizing**. Because Moodle's native
tables use `table-layout: auto`, every `th`/`td` was allowed a ~1-character
minimum width; with `hyphens: auto` also inherited, headings and data fragmented
mid-word and header rows ballooned to **297px tall** at 1440px. The wrapper
`.ulms-table-scroll` and theme `.ulms-table-wrap` were not the cause.

Measured **before** (`final-fixes/diag-before/grading-diag.json`):
`tableLayout: auto`, `themeRootOverflowWrap: anywhere`, `#submissions` header
heights **297px**, column widths as low as **45–59px**, `hyphens: auto`.

**Correction (targeted, not global).** `theme/ulms_university/scss/preset/default.scss`,
new **T8b** block:

```scss
.theme-ulms-university #region-main table:not(.ulms-table-wrap *) th,
.theme-ulms-university #region-main table:not(.ulms-table-wrap *) td {
    overflow-wrap: break-word;
    word-break: normal;
    hyphens: none;
    white-space: normal;
}
```

The `:not(.ulms-table-wrap *)` guard excludes the theme's own portal tables, so no
broad global override is introduced. Wide native tables now overflow into the
scrolling container the theme already injects (`.ulms-table-scroll` from
`theme/ulms_university/classes/output/core_renderer.php`, or Moodle's
`.no-overflow` / `#region-main`) instead of compressing columns.

**Verified after** (`final-fixes/diag-after/grading-diag.json`): header widths
**78–352px**, header height **117px**, `overflow-wrap: break-word`,
`hyphens: none`. The wrapper scrolls horizontally: `scrollWidth 1905 > clientWidth
1058` at 1440px, and `350 / 280` at 390 / 320px.

**Synthetic-dataset verification** (`final-fixes/synthetic/synthetic-grading-verify.json`
+ `synthetic-grading-*.png`). Representative worst-case fixtures — a 22-character
given name, a 27-character family name, a 74-character student email, a long
submission-status string, long online text, long comments and long "last modified"
timestamps — were injected into the **real** grading-table DOM (no database write)
and measured, then `overflow-wrap: anywhere` was force-reintroduced on the same
table as an A/B control:

| Viewport | Metric | Corrected (this fix) | Control (`anywhere` forced) |
|---|---|---|---|
| 1440px | tallest header | **117px** (≤8 line boxes) | 230px (20 line boxes) |
| 1440px | narrowest column | **78px** | 46px |
| 1440px | horizontal scroll | **yes** (`2224 > 1058`) | no (columns compressed to fit) |
| 390px | tallest header | **113px** (≤8 line boxes) | 289px (28 line boxes) |
| 390px | narrowest column | **77px** | 45px |
| 320px | tallest header | **113px** (≤8 line boxes) | 288px (28 line boxes) |
| 320px | narrowest column | **77px** | 45px |

The control column exactly reproduces the reported defect (columns down to 45px,
headers 20–28 line boxes, no scroll), so the correction is causally attributable to
the T8b word-wrap reset. At desktop the wide table scrolls in `.ulms-table-scroll`;
at mobile Moodle switches the table to `display: block` and the table element itself
becomes the horizontal scroll container (`overflow-x` non-visible), so the wide
table remains reachable by scrolling rather than compressing.

**Related tables reviewed:** participants (`#participants`) and quiz report
overview (`#attempts`, inside `.no-overflow`) show no regression; question bank
(`#categoryquestions`, `table-layout: fixed`) already scrolls; gradebook
(`/grade/report/grader/index.php?id=18`) is confirmed working in the native
exam-workflow evidence (`exam-lecturer-gradebook.png`).

**Files:** `theme/ulms_university/scss/preset/default.scss` (T8b),
`theme/ulms_university/config.php` (`$THEME->revision` `2026110103` → `2026120301`).

---

## Item 2 — Mobile quick-access refinement

**Defect.** `student-cookie-rejected-narrow.png` showed word fragmentation at
320px ("Dashboa/rd", "Course/cata-/logue", "Assignm/ents").

**Root cause.** Same mechanism as item 1, applied to
`.ulms-qa-card__title` / `.ulms-qa-card__subtitle` in
`theme/ulms_university/scss/_components.scss` (`overflow-wrap: anywhere
!important`). In the two-column grid at 320px each card was ~134px wide and the
`anywhere` min-content collapse plus inherited `hyphens: auto` split ordinary
words.

**Correction.**
- `_components.scss`: both `.ulms-qa-card__title` and `.ulms-qa-card__subtitle`
  now use `overflow-wrap: break-word; word-break: normal; hyphens: none`.
- `default.scss` mobile block: `.ulms-qa-card__subtitle { display: none }`
  (removes the redundant supporting description, shortening card height); the
  single-column fallback breakpoint moved from `max-width: 319.98px` to
  `max-width: 359.98px`.

**Verified** across student / lecturer / administrator / super-administrator at
320 / 360 / 390 / 768px (`final-fixes/verify/final-fix-verify.json`):
320px → `columnCount 1`; 360/390/768px → two columns (`154px 154px`,
`169px 169px`, `317px 317px`); `overflowPx: 0` for every role.

---

## Item 3 — WebKit compatibility (HIGH)

**Conclusion: test-environment artefact, not an application defect.** No
authentication, session, CSP or privacy control was weakened.

**Observed.** `cross-browser/webkit-desktop-dashboard.png` showed an unstyled
public sign-in page, missing logo, and failed authentication.

**Evidence (`final-fixes/webkit/webkit-diag.json`).**
- Raw run: `failedRequestCount: 8`; **every** failed sub-resource URL had been
  rewritten to `https://127.0.0.1:8000/...` (theme styles, `local/ulms_auth`
  CSS, `polyfill.js`, `require.min.js`, `logo-mini`, YUI combo) with
  `errorText: "A TLS error caused the secure connection to fail."`;
  `httpsUpgradedAttempts: 8`. Computed `fontFamily: "-webkit-standard"` (i.e. no
  theme font applied = unstyled). Page errors: `M.util.js_pending` (Moodle's JS
  never loaded). This exactly reproduces the reported screenshot.
- The site sends CSP `upgrade-insecure-requests` (`.htaccess`, `core_renderer`).
  WebKit applies that upgrade to **loopback** `127.0.0.1`; Chromium and Firefox
  treat localhost/`127.0.0.1` as potentially-trustworthy and exempt it. The dev
  server is plain HTTP on `127.0.0.1:8000` with **no TLS listener**, so every
  upgraded request fails at the TLS layer.
- Control run (`cspStrip`): an in-browser request interceptor removed only
  `upgrade-insecure-requests` from the response header — **no application or
  server change**. The public portal, student login, student dashboard and course
  navigation then loaded fully with the theme and Inter font applied
  (`qaGridDisplay: "grid"`, `sheetCount: 5`). This isolates the CSP
  upgrade + plain-HTTP loopback as the sole cause.

**Why this is not a production defect.** On the real HTTPS production domain the
`upgrade-insecure-requests` directive is standard hardening and is a no-op for
already-HTTPS sub-resources. It only breaks a plain-HTTP localhost preview.

**Limitations in the control run:** the `lecturer/login/` document load was
interrupted (`Frame load interrupted`) so lecturer login and the TinyMCE editor
probe did not complete under the in-browser strip. Native Safari was not driven
headlessly (no Safari automation harness available in the environment); the
diagnosis rests on the Playwright WebKit engine (Safari's engine) plus the CSP
control experiment. Evidence: `final-fixes/webkit/*.png` and `webkit-diag.json`.

---

## Item 4 — Cookie preferences final usability

**Reachability (PASS).** At both 320px and 390px the panel is horizontally
contained and internally scrollable (`internalScroll: true`); after internal
scrolling **all three consent controls** — Accept all, Reject non-essential, Save
preferences — are `fullyInsideViewport: true` and `hitTestable: true`
(`final-fixes/verify/cookie-probe.json`; top/bottom screenshots
`cookie-narrow-320-{top,bottom}.png`, `cookie-mobile-390-{top,bottom}.png`).

**Real defect found and fixed.** A reopened consent panel dismissed with **Escape**
silently overwrote the previously saved choice with reject-all (probe scenario F
returned `changed: true` at both widths).

**Correction** (`local/ulms_privacy/lib.php`): a `hadStoredConsent` flag records
whether a choice already existed when the page loaded. Escape now dismiss-only
(writes nothing) when the panel was reopened after a choice was stored; a
first-visit Escape keeps the original "dismiss = reject non-essential" semantics.

**Verified after the fix** (`cookie-probe.json`):

| Scenario | Result |
|---|---|
| D — Escape on first visit (no stored choice) | writes reject-all (unchanged intended behaviour) |
| E — Escape with banner already hidden | `changed: false` (no write) |
| F — Escape after reopening a saved panel | `changed: false` (**saved preferences preserved**) |

Customised choices also persist across refresh and are reflected on reopen
(analytics on, marketing off, strictly-necessary disabled).

---

## Item 5 — Final evidence traceability

Independent inspection found **276** rows in the main manifest (all SHA-256
verified) and **47** additional PNGs not covered by it. A **separate supplemental
manifest** now records each of those 47 captures with application commit, browser,
viewport, final URL, role, timestamp and SHA-256:

- `ui-modernization-evidence/after-v2/manifest-supplemental.json` (47 rows)
- `ui-modernization-evidence/after-v2/manifest-supplemental.csv` (18-column schema;
  the 17 columns of the main manifest plus `Browser`)
- Generator: `ui-modernization-evidence/tools/supplemental-manifest.mjs`
- Preserved provenance: `after-v2/native/probe-source.json`

Breakdown: cross-browser 16 (firefox 159.0 + webkit 27.2 × desktop/mobile × 4
pages), native 13 (Chrome/puppeteer, 1440×900), native-workflows 18
(Chrome/puppeteer, 1440). All 47 rows are attributed to the commit actually under
test when captured (`0656c68f2…`), not to any later commit. Verification: 47 rows,
0 missing files, 0 checksum mismatches, 47 unique files (41 unique checksums — the
6 repeats are identical webkit failure captures / duplicate full-page shots).

---

## Item 6 — Preserved functionality

No changes were made to authentication rate limiting, session integrity, CSP,
production/Redis configuration, academic business logic, examination security,
database schema, user permissions or Moodle core. The four modified files are
theme SCSS/PHP and the cookie-consent plugin only. `php -l` passes on the modified
PHP; the theme revision bump forces a cache-bust.

---

## Item 7 — Files modified

| File | Change |
|---|---|
| `theme/ulms_university/scss/preset/default.scss` | item 1 T8b native-table wrap reset; item 2 hide mobile subtitle + `<360px` single-column breakpoint |
| `theme/ulms_university/scss/_components.scss` | item 2 quick-access title/subtitle `break-word` + no hyphenation |
| `theme/ulms_university/config.php` | `$THEME->revision` `2026110103` → `2026120301` |
| `local/ulms_privacy/lib.php` | item 4 Escape does not overwrite a stored consent choice |

Totals: **+50 / −9** across 4 files.

**Evidence (before → after)**
- Grading desktop: `final-fixes/diag-before/grading-desktop-1440{,-full}.png` →
  `final-fixes/diag-after/grading-desktop-1440{,-full}.png`
- Grading synthetic dataset: `final-fixes/synthetic/synthetic-grading-{desktop-1440,desktop-1440-full,mobile-390,narrow-320,desktop-1440-defect}.png` + `synthetic-grading-verify.json`
- Grading mobile/narrow: `…/grading-mobile-390.png`, `…/grading-narrow-320.png`
- Related tables: `related-{participants,quizOverview,questionbank,gradebook}.png`
- Narrow dashboards: `final-fixes/verify/dash-{student,lecturer,admin,superadmin}-{320,360,390,768}.png`
- Cookie top/bottom: `final-fixes/verify/cookie-{narrow-320,mobile-390}-{top,bottom}.png`
- WebKit: `final-fixes/webkit/*.png`

---

## Outstanding limitations

1. **WebKit native Safari** was not automated; the diagnosis uses the Playwright
   WebKit engine plus the CSP control experiment. Lecturer login and TinyMCE were
   not exercised inside the in-browser control run.
2. The item-1 gradebook (`#user-grades`) probe did not match in the grading diag
   page but the grader report is confirmed via `exam-lecturer-gradebook.png`.
3. The item-1 synthetic dataset is injected into the DOM rather than seeded in the
   database (a deliberate no-write choice); it exercises long names, emails, statuses
   and every grading column but uses one data row.
4. All captures use the local dev server on `127.0.0.1:8000`; production is HTTPS
   and is unaffected by the item-3 CSP behaviour.
