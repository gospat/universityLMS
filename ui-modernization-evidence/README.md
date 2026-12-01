# BELLSTECH University LMS — UI/UX Modernization Evidence

This directory holds the before/after visual evidence collected for the UI/UX
modernization and design-system standardization work described in the governing
specification.

- **Base commit:** `28253677f1692974799bbb2ac6633f94e58e4ac6` (`main`, the approved
  production baseline).
- **Working branch:** `feature/ulms-design-system-modernization` (uncommitted at
  capture time; see the technical implementation report for the final commit).
- **Capture environment:** local Moodle 4.5 development instance at
  `http://127.0.0.1:8000` (MySQL 8, PHP 8.4.11).
- **Capture tooling:** Puppeteer 25.10.0 driving Google Chrome 158.0.8127.37 (headless),
  viewports **1440×900 (desktop)** and **390×844 (mobile)**.

## How to read this

Open [index.html](index.html) in a browser. It is a self-contained comparison
gallery grouped by portal and page, showing **before → after** pairs side by side
for desktop and mobile, each with its route, HTTP status, horizontal-overflow
measurement and capture date. Images link to their full-page versions.

The machine-readable index is [manifest.csv](manifest.csv) — one row per
screenshot file with: `Portal, Page, State, Viewport, Kind, Route, Role, Url,
Status, OverflowPx, Shell, Cards, File, CapturedAt, BaseCommit`.

## Structure

```
ui-modernization-evidence/
  index.html                     comparison gallery
  manifest.csv                   machine-readable evidence index (479 rows)
  coverage-matrix.csv            spec §17 page inventory & coverage matrix (80 rows)
  docs/                          spec §21 documentation deliverables
    01-frontend-audit-report.md
    02-design-system.md
    03-page-modernization-report.md
    04-technical-implementation-report.md
    05-testing-report.md
    06-release-and-rollback-guide.md
    07-final-completion-report.md
    08-acceptance-criteria-walkthrough.md
    09-pull-request-body.md
  before/                        original (pre-modernization) captures
    manifest-before.json         raw metrics recorded during the "before" pass
    <portal>/<page>-<viewport>.png
  after/                         modernized captures
    <portal>/<page>-<viewport>.png
    <portal>/<page>-<viewport>-full.png   full-page variant
    core/                        Moodle core & integration surfaces
```

Portals: `student`, `lecturer`, `admin`, `superadmin`, `public`, `core`.

The PNG collections (~76 MB) are **not committed** — the governing spec §19 asks
for large collections to be delivered as a downloadable artifact instead of
bloating the repository. Everything that describes the captures (the gallery,
the manifest, the before-pass metrics, the coverage matrix and the reports)
remains tracked, so every capture is documented in the repository even when the
images themselves live in the artifact.

## Capture integrity

- All captures use **synthetic test accounts and seeded demo data only**. No real
  student records, credentials, tokens or personal data appear in any screenshot.
- Screenshots are genuine renders of the running application. No mock-ups, no
  post-processing, no reused images across routes.
- The `before/` set was captured against the pre-change theme; the `after/` set was
  captured against the working-tree changes (design-system partials, self-hosted
  Inter, `.ulms-section` single-surface fix, and the Moodle core form-grid fix).
- `before/core` was captured with the legacy `form > fieldset` grid rule
  temporarily reinstated so the TinyMCE/file-picker regression is demonstrable;
  the rule was then removed and the theme rebuilt (verified: editor width
  249px → 786px).
- Every `after` page was verified to return HTTP 200 and to have
  `scrollWidth == clientWidth` (zero horizontal overflow) at both viewports.

## Coverage summary

| Portal | Before | After (incl. full-page) |
| --- | --: | --: |
| Student | 26 | 52 |
| Staff / lecturer | 28 | 56 |
| Administrator | 38 | 76 |
| Super-admin | 20 | 40 |
| Public / auth | 14 | 28 |
| Moodle core / integrations | 48 | 53 |
| **Total** | **174** | **305** |

## Known gaps (marked "blocked" in the coverage matrix)

These surfaces could not be captured fully in the local environment and are
reported honestly rather than omitted:

- **Kortext LTI content picker** — the `kortext` LTI 1.3 tool is configured
  (`https://vle.kortext.com`) but no course activity uses it locally, and the
  picker launches externally. CSP `frame-src` allowances are covered by
  `theme/ulms_university/tests/security_headers_test.php`.
- **File-picker dialogue** — the file manager renders full-width and its "Add"
  control is present, but Moodle's YUI file-picker dialogue does not open under
  headless automation; a static render is included.
- **Drag-and-drop upload / quiz-attempt submission** — require an authenticated
  interactive drag gesture and a live attempt; not automatable headlessly.
- **Messaging drawer** — the native drawer is intentionally suppressed on the
  ULMS portal shell; messaging entry is provided through the user menu.

## Regenerating

The capture and manifest scripts are throwaway tooling kept outside the
repository (in `/tmp`). They are documented in the technical implementation
report so the evidence can be reproduced against a running instance.
