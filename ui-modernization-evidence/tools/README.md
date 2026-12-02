# ULMS visual-verification tooling

`visual-verify.mjs` is a single self-contained Puppeteer harness that drives the
running Moodle 4.5 dev instance and regenerates the corrected **after-v2** visual
evidence (screenshots, an HTML gallery, a machine-readable manifest, responsive
measurements and a duplicate report).

Captures use **synthetic test accounts and seeded demo data only** — no real
student records, credentials, tokens or personal data appear in any screenshot.
Everything is a genuine render of the running application; no mock-ups and no
post-processing.

## Prerequisites

- **Node.js 20** (`nvm use 20`, verified with v20.16.0).
- **Puppeteer 25.10.0**, already installed in the repository root `node_modules`.
  Do **not** add it (or anything else) to the root `package.json` — that file is
  Moodle's own. Run the script **from the repository root** so the plain
  `import puppeteer from 'puppeteer'` resolves the repo copy.
- **Google Chrome** for Chrome automation. Default executable:
  `/Applications/Google Chrome.app/Contents/MacOS/Google Chrome`.
- **axe-core 4.10.2**, installed under `tools/node_modules/axe-core/`. It is
  deliberately **not** added to the repository-root `package.json` (Moodle's
  own). The `a11y` subcommand reads `axe.min.js` from there.
- A running Moodle dev server (the harness does **not** start one). Verify it:
  ```bash
  curl -s -o /dev/null -w "%{http_code}" http://127.0.0.1:8000/student/login/   # expect 200
  ```

## Environment variables (all optional)

| Variable | Default | Purpose |
| --- | --- | --- |
| `ULMS_UI_BASE` | `http://127.0.0.1:8000` | Base URL of the running instance |
| `ULMS_UI_CHROME` | `/Applications/Google Chrome.app/Contents/MacOS/Google Chrome` | Chrome executable |
| `ULMS_UI_STUDENT_USER` | `ui.student` | Student login user |
| `ULMS_UI_STUDENT_PASS` | see shared pass | Student login password |
| `ULMS_UI_LECTURER_USER` | `ui.lecturer` | Lecturer login user |
| `ULMS_UI_LECTURER_PASS` | see shared pass | Lecturer login password |
| `ULMS_UI_ADMIN_USER` | `ui.admin` | Administrator login user |
| `ULMS_UI_ADMIN_PASS` | see shared pass | Administrator login password |
| `ULMS_UI_SUPERADMIN_USER` | `ui.superadmin` | Super-admin login user |
| `ULMS_UI_SUPERADMIN_PASS` | see shared pass | Super-admin login password |
| `ULMS_UI_PASS` | `UlmsUI!2026` | Shared fallback password for all roles |

The values above are the **example defaults for the local synthetic accounts**.
Nothing secret is committed: passwords are read from the environment and only the
non-sensitive default usernames are documented here.

## Subcommands

```bash
node ui-modernization-evidence/tools/visual-verify.mjs <command> [role]
```

`[role]` is an optional filter (`student|lecturer|admin|superadmin|public`) for
`capture`, `responsive` and `a11y`; omit it to process every role.

### `capture`

Per role: one browser context, log in, dismiss the cookie consent panel **once**
using its real control (`#ulms-cc-acceptall`), then for every route in the
inventory navigate (`networkidle2`), wait ~500 ms, verify identity + role shell,
measure layout, and screenshot:

- viewport **desktop 1440×900** → `after-v2/<portal>/<page>-desktop.png`
- viewport **mobile 390×844** → `after-v2/<portal>/<page>-mobile.png`
- full-page **desktop** → `after-v2/<portal>/<page>-desktop-full.png`
- full-page **mobile** → `after-v2/<portal>/<page>-mobile-full.png`

A route that renders the branded 500/404 page, returns HTTP ≥ 400, redirects an
authenticated request to `/sign-in/`, or lands in the wrong portal shell is
recorded as a **failure row** (empty `File`) instead of being screenshotted as if
it were real. Writes `after-v2/.manifest-rows.json`, `manifest-v2.csv`,
`capture-v2.json` and `index-v2.html`.

### `cookie`

Fresh anonymous contexts capture the consent panel at **1440×900**, **390×844**
and **320×568** for both `/sign-in/` and an authenticated `/student/` page:

- **default** state (panel visible, no stored choice)
- **accepted** state (after clicking `#ulms-cc-acceptall`)
- **rejected** state (after clicking `#ulms-cc-reject`)
- **reopened** state (after clicking `[data-ulms-cc-reopen]` once a choice is
  stored)

Each shot records the banner bounding rect (`x, y, width, height, right, bottom`)
and whether it is fully inside the viewport. PNGs go to `after-v2/cookie/`; rects
go to `cookie-v2.json`. Cookie rows are merged into `manifest-v2.csv`.

### `responsive`

For every route in the inventory, at widths **1920,1440,1280,1024,768,390,320**
(height 900), records `documentElement.scrollWidth` vs `clientWidth`, whether
horizontal page overflow occurs (> 1 px), the first element exceeding the right
edge, the `.ulms-page-header` bounding rect, the `.ulms-portal-navbar` height,
and every fixed-position element rect. Writes `responsive-v2.json`.

### `deep-responsive`

Like `responsive` but inspects bounding rectangles instead of relying on
`scrollWidth`: per route × width it records off-screen controls, clipped
content, oversized text truncation, sticky-header behaviour, table-container
overflow confinement, form-control accessibility and modal/drawer position; then
re-runs at emulated browser zoom and text-only zoom. Writes
`deep-responsive-v2.json`.

### `a11y`

Runs **axe-core 4.10.2** against every route in the inventory at **desktop
1440×900** and **mobile 390×844** (tags `wcag2a, wcag2aa, wcag21a, wcag21aa,
wcag22aa, best-practice`) plus a dedicated `#ulms-cookie-banner` scan. It also
collects non-axe probes: small touch targets (< 24 px), unnamed form controls,
heading level skips, and focus-visibility samples. Writes `a11y-v2.json`
(per route × viewport) and `a11y-summary.json` (aggregated by rule, sorted
critical→minor).

> Automated scanner results are **not** proof of WCAG 2.2 AA conformance; they
> cover only a subset of success criteria. Manual keyboard, screen-reader and
> zoom checks remain part of the review (§18).

### `dup`

Computes the sha256 of every PNG under `before/`, `after/` and `after-v2/`,
groups byte-identical files, and reconciles against the known Phase One fact
(`before` + `after` = **479 files / 360 unique / 119 extra**). Writes
`duplicates-v2.json`.

### `gallery`

Regenerates `index-v2.html` from the captures already on disk (also run
automatically at the end of `capture` and `cookie`).

## Expected outputs (evidence directory)

```
ui-modernization-evidence/
  tools/visual-verify.mjs     this harness
  tools/README.md             this file
  after-v2/<portal>/<page>-<viewport>[-full].png
  after-v2/cookie/<target>-<state>-<viewport>.png
  manifest-v2.csv             one row per screenshot (17 columns)
  capture-v2.json             per-route identity/role/layout detail
  cookie-v2.json             consent-panel rects & containment
  responsive-v2.json          per-route × width measurements
  deep-responsive-v2.json     bounding-rect/zoom/overflow confinement matrix
  a11y-v2.json                axe-core + custom probes, per route × viewport
  a11y-summary.json           axe findings aggregated by rule
  duplicates-v2.json          sha256 duplicate grouping + reconciliation
  index-v2.html               self-contained gallery (relative image paths)
```

`index-v2.html` uses **relative** `src` paths (e.g.
`after-v2/student/dashboard-desktop.png`) so the gallery keeps working after the
evidence directory is zipped and unzipped anywhere.

## Notes on correctness

- The consent panel is dismissed with its **real control**, never with injected
  CSS. This is the same mechanism a user would use.
- Role identity is verified by asserting the expected portal body class
  (`ulms-student-portal-page`, `ulms-lecturer-portal-page`,
  `ulms-administrator-portal-page`, `ulms-superadmin-portal-page`).
- A route is only captured when it is not the branded error page and not a
  redirect to the login page.
