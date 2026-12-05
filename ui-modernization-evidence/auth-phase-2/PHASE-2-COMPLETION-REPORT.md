# BELLSTECH LMS — Authentication Experience Modernization

## Phase 2 — Approved Hybrid Design Implementation — Completion Report (§11)

**Approved direction:** Option D — BELLSTECH Institutional Hybrid
(Option A institutional split-screen + Option B concise headings / form discipline + Option C branding and portal selection).
**Branch:** `feature/ulms-auth-experience-redesign`
**Branch base / production commit incorporated:** `62836d86a5363ffb72dbf4ac46ed6dae5bb531d7`
**Report status:** FINAL ACCEPTANCE SUBMISSION — FOR INDEPENDENT REVIEW — **not merged into `main`, not deployed. Stopped at the approval gate.**
**Deliverable:** `BELLSTECH-LMS-AUTHENTICATION-PHASE-2-FINAL-ACCEPTANCE-VERIFICATION.zip`

This report records what was delivered against §1–§9, the verification evidence produced for §10,
and — as the brief requires — **every limitation, unresolved issue and deviation from the approved design.**
This revision responds to the independent review's conditional approval (the *"Phase 2 Independent Review
Decision"*): its four final acceptance requirements are addressed by the "Mobile consent compact pass" in §1,
the Safari manual-verification guide (§5 limitation 6) and the scope-control note (§6). The earlier
*"Mandatory Corrections Before Approval"* change set is retained in §1.

---

## 1. Deliverables summary (§2 – §9)

| Section | Requirement | Delivered |
|---|---|---|
| §2 | Institutional branding, **one** authentic crest | Single crest lockup in the shared brand panel; per-page `crest_count = 1` verified on every shell surface (never duplicated). No invented or stock institutional assets were introduced. |
| §3 | Unified sign-in with a **balanced 2×2 portal grid** | `/sign-in/` renders exactly four portal tiles (student / lecturer / admin / super-admin) in a responsive grid — 2 columns on desktop, compact single column on mobile. One interactive element per tile, no nested interactive controls. |
| §4 | Consistent shared auth forms | Shared role-login form contract (sesskey, login token, `require_sesskey()`, autocomplete attributes, `id="ulms-role-login-submit"`, password visibility toggle, `aria-controls`). |
| §5 | **High-priority cookie / privacy experience** | Cookie banner + preferences reworked for mobile so it no longer obstructs content; preferences reachable with equal prominence (Accept / Reject / Preferences); Escape-key and focus behaviour preserved. A real horizontal-overflow defect in the legal cookie-inventory table at ≤390 px was found and fixed. A further **compact mobile consent pass** (independent-review acceptance requirement #1) shortened the notice and kept the three consent controls on one compact row, reducing the at-rest geometric overlap of the first portal tile (`banner_obscures_tile`) from **8 to 6** of the 21 browser/viewport rows; the residual two shortest viewports are physically unavoidable with any bottom-docked panel (see §5 limitation 3). |
| §6 | Password recovery + activation | `/reset-password/` and `/sign-in/activate/` now render inside the shared auth shell (consistent heading, spacing, footer). |
| §7 | Maintenance + HTTP 429 + auth status | Branded maintenance layout (`layout/maintenance.php`) + template (`templates/maintenance.mustache`). Standalone branded HTTP 429 page with institutional crest, `Support Reference`, and `Retry-After`, which renders correctly even when the normal page pipeline is unavailable. Other status surfaces (404 / 403 / session-expired) are reported for separate approval — see §6 of this report. |
| §8 | Shared component architecture | Auth shell, brand panel, portal grid, form fields, password field and footer are shared helpers, so the surfaces cannot drift apart. |
| §9 | Security / regression requirements | Full test suite and CI syntax gate re-run — see §3 below. No authentication, session, CSRF, rate-limiting or permission logic was weakened. |

### Source change set

14 tracked files modified, 3 source/test files added (working tree, uncommitted at time of writing):

```
 local/ulms_auth/activate.php                       |  49 +-
 local/ulms_auth/auth-ui.css                        |  32 --
 local/ulms_auth/classes/local/service/login_rate_limit.php |  21 +-
 local/ulms_auth/index.php                          |  59 +--
 local/ulms_auth/lang/en/local_ulms_auth.php        |  10 +-
 local/ulms_auth/lib.php                            | 116 ++++-
 local/ulms_auth/password_reset.php                 |  59 +--
 local/ulms_auth/role_login.php                     |  52 +-
 local/ulms_privacy/legal.php                       |   7 +-
 local/ulms_privacy/lib.php                         | 148 ++++--
 local/ulms_privacy/tests/cookie_consent_test.php   |  31 ++
 theme/ulms_university/lang/en/theme_ulms_university.php |   1 +
 theme/ulms_university/scss/preset/default.scss     | 567 +++++++++++++++------
 theme/ulms_university/templates/login.mustache     |  51 +-
 14 files changed, 773 insertions(+), 430 deletions(-)

 local/ulms_auth/tests/auth_ui_contract_test.php    (new — 12 UI-contract tests, §9)
 theme/ulms_university/layout/maintenance.php       (new — §7)
 theme/ulms_university/templates/maintenance.mustache (new — §7)
```

No Moodle core file was modified. `config.php` was temporarily given a PHPUnit isolation block for the
regression run and has been **fully reverted** (SHA-256 `cb4a6a502f3f35251825caa5ab8f7169ffe5a3e23ab7ad8b8f0cdaea53cca387`; `git diff` clean).

### Corrective-pass change set ("Mandatory Corrections Before Approval")

An independent review of the first submission reported release-blocking visual defects. The following
targeted, forward-only changes correct the **cause** (not CSS overrides):

| File | Change |
|---|---|
| `theme/ulms_university/scss/preset/default.scss` | +21 lines. Root-cause fix for the consent panel still overlapping the last auth control: on the auth shell `#page.ulms-auth-shell__page` is a **grid item stretched to `100vh` with `box-sizing: border-box`**, so `padding-bottom` is absorbed inside the already-full box and reserves **no** scrollable space. A real block spacer is emitted instead — `#page.ulms-auth-shell__page::after { display:block; height: var(--ulms-cookie-reserve) }` — which grows the shell's own scroll container by exactly the panel height. `padding-bottom` is zeroed on that element (the pre-existing padding rule still applies to standard layouts), and the spacer collapses to `height:0` while a Moodle modal/dialogue is open. |
| `theme/ulms_university/version.php` | `2026120200` → `2026120400` (forward-only; SCSS/lang/template changed). |
| `theme/ulms_university/config.php` | `$THEME->revision` `2026120301` → `2026120402` (forces theme CSS cache regeneration). |
| `local/ulms_auth/version.php` | `2026112900` → `2026120400` (forward-only). |
| `ulms-auth-phase2-verify.mjs` | Harness: added computed-style, language-token, stylesheet HTTP/content-type, real-scroller cookie-overlap and keyboard-focus assertions; raised the Tab budget 8 → 30 (the consent panel mounts last, after 8 page tabbables) and records the reach index; timestambs page errors and records explicit navigate-away markers so the RequireJS classification is evidence-based (two independent lines) rather than assertion. |
| `ulms-auth-phase2-package.mjs` | Packager: now emits `computed-style-verification.csv`, `stylesheet-verification.csv`, `language-verification.csv`, `cookie-regression.csv` and `js-error-analysis.csv` alongside the manifest, checksums and gallery. |
| `ulms-auth-phase2-compare.mjs` | New: generates the side-by-side approval boards (live Option D vs the approved Option A/C references). |
| `ulms-auth-phase2-kbprobe.mjs` | New: reproducible keyboard-focus traversal diagnostic (see §5 limitation 6). |

No authentication, CSRF, session, Redis rate-limiting, permission or security-header behaviour was modified,
and the consent model is unchanged. After `php admin/tool/phpunit/cli/init.php` and a full cache purge, the
served theme CSS (`/theme/styles.php/ulms_university/1796370293_1796367008/all`, HTTP 200 `text/css`,
1,146,785 bytes) carries the auth rules and the new spacer rule.

### Mobile consent compact pass (independent-review acceptance requirement #1)

The independent review accepted the corrected shell/branding/portal grid/forms/layouts/language fixes and
granted conditional approval, subject to a compact mobile consent presentation that minimises initial
obstruction **without** hiding consent choices or gating the authentication controls behind acceptance.

The consent panel was made compact on small viewports. No consent choice was removed, renamed, hidden
behind an extra step, or made less reachable; the consent model (cookie contract, persistence, Escape
semantics, opt-in defaults) is unchanged.

| File | Change |
|---|---|
| `local/ulms_privacy/lib.php` | The single notice sentence is now emitted as two variants inside the same `<p class="ulms-cc-notice__text">`: a **full** sentence (`--full`) shown on larger screens and a **shortened** sentence (`--compact`) shown on small screens. Both variants keep the Cookie Policy link; all three consent controls (`#ulms-cc-acceptall`, `#ulms-cc-reject`, `#ulms-cc-preferences`) are unchanged. |
| `theme/ulms_university/scss/preset/default.scss` | The `≤767.98px` tier of `#ulms-cookie-banner` now uses tighter padding/radius/type, and the three consent controls are held on one compact row (`flex-wrap: nowrap`, `flex: 1 1 0`, `min-height: 38px`). The centring contract pinned by `cookie_consent_test.php` (`left: 50%`, `transform: translateX(-50%)`, `width: calc(100% - 32px)`, `max-width: calc(100% - 24px)`) is preserved. |
| `local/ulms_privacy/version.php` | `2026100100` → `2026120400` (forward-only). |
| `theme/ulms_university/version.php` | `2026120400` → `2026120401` (forward-only). |
| `theme/ulms_university/config.php` | `$THEME->revision` `2026120402` → `2026120403` (forces theme CSS cache regeneration). |

Measured effect (`banner_obscures_tile` in `cookie-regression.csv`): **8 → 6** of the 21 browser/viewport
rows. The 390 px row is cleared on all three engines. Panel height fell from 285→150 px (320×568),
231→135 px (360×568) and 209→116 px (390×844). The residual six rows are 320×568 and 360×568 on all three
engines, where the first portal tile already extends below the fold; see §5 limitation 3. All 21 rows keep
`first_visit_banner`, `accept_ok`, `reject_ok`, `preferences_ok`, persistence and underlying-control
visibility green, `portal_tile_visible = yes`, and every capture remains PASS (assertions 2999 / failed 0).

---

## 2. §10 Visual & functional evidence

Harness: `ulms-auth-phase2-verify.mjs` → packager `ulms-auth-phase2-package.mjs`.
Served over local HTTPS (`https://127.0.0.1:8050`) so the `upgrade-insecure-requests` CSP directive is satisfied.

| Axis | Values |
|---|---|
| Engines | Chromium 151.0.7922.34 · Firefox 159.0 · WebKit 26.5 |
| Viewports | 1920 · 1440 · 1280 · 768 · 390 · 360 · 320 |
| Surfaces | `sign-in`, `student-login`, `lecturer-login`, `management-login`, `super-admin-login`, `password-reset`, `activation`, `cookie-policy`, `cookie-preferences`, `invalid-credentials` (rate-limited) |

**Result: 210 surface captures + 6 rate-limit captures = 216 captures; every manifest row `PASS`.**

| Metric | Result |
|---|---|
| Total captures | 216 |
| Harness assertions | **2913 — 0 failed** |
| `FAIL` rows | 0 |
| Horizontal-overflow rows | 0 |
| Unresolved language tokens (visible or raw) | **0** |
| Unexpected missing-CSP rows (shell surfaces) | 0 |
| Unexplained JavaScript errors | **0** (all classified navigation-teardown) |
| Screenshots packaged | 216 PNG |
| Comparison boards | 12 PNG (6 surfaces × desktop/mobile) |
| Checksummed files | 302 |

### Corrected verification artifacts (§1, §3, §4, §5, §6)

| File | Section | Purpose |
|---|---|---|
| `computed-style-verification.csv` | §3 | Per capture: `#ulms-auth-shell__inner` display + grid tracks, brand-panel visibility + navy background + x/width, card max-width, portal-grid track count, crest width, `assert_pass`. |
| `stylesheet-verification.csv` | §1 | Each stylesheet actually requested, its HTTP status, content-type, whether it carries the auth rules and its rule count. |
| `language-verification.csv` | §4 | Visible/received text scanned for unresolved Moodle tokens (`[[lmsdesignation]]`, `[[portalall]]`, `[[authfooterhelp]]`). |
| `cookie-regression.csv` | §5 | First-visit banner, accept/reject/preferences, persistence, focusable-control count, keyboard reach, consent-model checks and underlying-control visibility per engine/viewport. |
| `js-error-analysis.csv` | §6 | Per page error: matched aborted/abandoned module request, navigation correlation, control-run loadability and verdict. |

The `computed-style-verification.csv` assertion enforces: at ≥992 px the shell is `display:grid` with a
visible left-hand navy brand column, the login card is capped at `--wide` (≤962 px) and the portal grid is
two-track; below 992 px the shell collapses to the single-column institutional header with a proportionate
crest. All 216 captures pass (`assert_pass = true`).

**Rate-limit (HTTP 429) verification** — triggered on all three engines:

| Engine | Limit status | `Retry-After` | CSP on 429 response |
|---|---|---|---|
| Chromium | 429 | 178 / 177 s | present (`upgrade-insecure-requests`) |
| Firefox | 429 | 168 / 166 s | present |
| WebKit | 429 | 159 / 152 s | present |

The 429 body renders the branded standalone page (crest + support reference) with the security header
set intact — i.e. it degrades safely when the normal page pipeline is unavailable.

**CSP integrity:** the Content-Security-Policy observed on every shell surface is byte-identical to the
pre-existing policy (Kortext LTI domains allowed in `frame-src`; `frame-ancestors 'self'`; `object-src 'none'`;
`upgrade-insecure-requests`). No directive was relaxed to make a test pass.

---

## 3. §9 Regression & quality gates

| Gate | Command | Result |
|---|---|---|
| Auth + privacy focus | PHPUnit `local_ulms_auth_testsuite,local_ulms_privacy_testsuite` | **209 tests, 1474 assertions, 13 skipped — 0 failures, 0 errors** |
| Full required suite (7 suites) | PHPUnit all `local_ulms_*` + `theme_ulms_university` suites | **422 tests, 2694 assertions, 13 skipped, 2 risky — 0 failures, 0 errors** |
| CI syntax gate | `find local theme/ulms_university -type f -name '*.php' … php -l` | **194 / 194 PHP files passed** |

Re-run after the forward-only version increments: `php admin/tool/phpunit/cli/init.php` re-initialised the
PHPUnit environment for the new plugin versions, then both gates above were re-executed against the current
working tree. (The full-suite assertion count moves by a few units between runs where a Moodle core test
asserts on time/ordering; the pass/fail and skipped/risky sets are unchanged.)


The 2 risky tests are **pre-existing** and live in `local_ulms_academics`
(`academic_status_test::test_enrol_helper_enrols_into_active_programme_courses`,
`manage_routing_test::test_academic_entity_form_action_can_keep_entity_in_the_query_string`); they are
unrelated to the Phase 2 change set.

New regression guard: `local/ulms_auth/tests/auth_ui_contract_test.php` (12 tests) pins the unified grid,
the shared form contract, the recovery/activation flows, the maintenance + 429 surfaces, the single-crest
shell, and the absence of duplicated structural DOM ids. `local/ulms_privacy/tests/cookie_consent_test.php`
gained a guard against re-injecting duplicate structural ids.

---

## 4. Defects found and fixed during Phase 2

1. **Cookie-policy horizontal overflow at ≤390 px (real responsive defect — fixed).**
   The 5-column cookie-inventory table in `local/ulms_privacy/legal.php` rendered inside a fixed-width
   `.card`/`.page` container with no scroll region, so it overflowed the viewport on small screens.
   Fixed by wrapping both tables in `.ulms-legal-table-wrap { max-width:100%; overflow-x:auto }`.
   Verified: 0 overflow on all three engines at all seven widths after the fix.

2. **Duplicate structural DOM ids (fixed).**
   `region-main` / `maincontent` were duplicated on every rendered auth page by hidden anchors that
   `local/ulms_privacy/lib.php` prepended into `additionalhtmltopofbody`. The injection was removed and
   pinned by a regression test. Post-fix counts: `region-main = 1`, `maincontent = 1`, `main-content = 0`.

3. **Consent panel still overlapped the last auth control (corrective pass — fixed at the cause).**
   The reserve used `#page { padding-bottom: var(--ulms-cookie-reserve) }`. On the auth shell `#page` is a
   grid item **stretched to `100vh` with `box-sizing: border-box`**, so the padding was absorbed inside the
   already-full box and reserved **no scrollable space** — the panel could still sit over the final control.
   Replaced with a real block spacer (`#page.ulms-auth-shell__page::after { display:block; height: var(--ulms-cookie-reserve) }`)
   so the shell's own scroll container grows by exactly the panel height. Verified by the harness's
   real-scroller probe: the previously-overlapping captures (1280×900 prefs-open, 768×1024, 390×844,
   360×568, 320×568) now report `overlapRevealed = false`, and `cookieNotObscuringPrimaryAction` is asserted
   on every engine/viewport.

   **Compact mobile consent pass (review acceptance requirement #1).** The at-rest geometric signal
   `banner_obscures_tile` (intersection of the fixed panel with the first portal tile, sampled on first
   visit on `/sign-in/`) stood at **8 of 21** rows. The panel is now compact on small viewports (shortened
   notice + the three consent controls on one row; see §1 "Mobile consent compact pass"), which reduces the
   signal to **6 of 21**: the 390 px row is cleared on all three engines; only 320×568 and 360×568 remain, on
   all three engines. Those two are **physically unavoidable for any bottom-docked panel**: at 320×568 and
   360×568 the first portal tile already extends below the fold (its lower edge is at 728 px and 634 px
   respectively, against a 568 px viewport), so the tile spans the entire lower region of the viewport and
   any panel anchored to the bottom edge intersects it regardless of height. No consent choice is hidden and
   the authentication controls are never gated behind acceptance; the tile remains reachable after scrolling
   (`overlapRevealed = false`, `cookieNotObscuringPrimaryAction` asserted everywhere).

---

## 5. Limitations, unresolved issues and deviations

Recorded as required by the brief.

1. **Standalone legal pages emit no HTTP security headers (pre-existing — reported, not fixed).**
   `/local/ulms_privacy/legal.php` (and the `privacy.php` / `gdpr.php` / `cookie-policy.php` /
   `data-protection.php` shims) return **no** `Content-Security-Policy`, `X-Frame-Options`,
   `X-Content-Type-Options`, `Referrer-Policy` or `Permissions-Policy` — unlike every shell-rendered page
   such as `/sign-in/`, which carries the full set. This condition **predates Phase 2** and is not caused
   by the change set. A one-line remediation (`inject_http_security_headers();` after the config bootstrap)
   is proposed in `ROUTING-AND-STATUS-PAGES-RECOMMENDATION.md` §4.4 and **is left for separate approval**,
   because it changes an HTTP security control. Consequence in the §10 evidence: the `cookie-policy`
   surface records `csp_present = no` on all three engines (21 rows); this is the expected, documented result.

2. **No branded 404 / 403 / session-expired surfaces (out of scope — reported for separate approval).**
   Unknown routes are `302`-redirected to `/sign-in/` rather than shown a branded 404; denied access uses
   Moodle's generic output; session expiry folds into the standard sign-in flow without explaining why.
   Full evidence and recommended remediation are in `ROUTING-AND-STATUS-PAGES-RECOMMENDATION.md`. No routing
   or navigation change was made.

3. **Firefox engine revision.** The bundled Playwright Firefox revision (`firefox-1538`) is absent from the
   local browser cache; verification used the installed `firefox-1572` binary via `executablePath`, which
   reports version 159.0. Behaviour is equivalent for layout/CSP checks; noted for transparency.

4. **Local runtime is PHP 8.4.11; CI target is PHP 8.3.** PHPUnit emits `E_STRICT is deprecated` notices on
   8.4. These are noise only — every run exited 0 with 0 failures/errors. The CI syntax gate and targeted
   suites are the authoritative signals.

5. **RequireJS `Script error` entries are navigation-teardown artifacts — evidenced, not assumed (corrective pass).**
   The harness now timestamps every page error and records an explicit navigate-away marker for the race and
   teardown scenarios, then classifies each error against **(a)** an aborted/abandoned module request naming
   the same module and **(b)** a temporal correlation with the deliberate navigate-away — corroborated by a
   CONTROL run that loads the same module successfully. Result on the current run: Chromium 0 errors;
   Firefox 4 (`core/first` ×2, `jqueryprivate` ×2 — each matched an aborted/abandoned module request with a
   control run proving loadability); WebKit 2 (`core/first` and `jqueryprivate`, both matched aborted
   requests). **Unexplained = 0 on all three engines.** The per-engine count varies run-to-run (these are
   navigation-teardown races, sensitive to timing); the invariant that matters — every entry matched an
   aborted module request and a deliberate navigate-away, with unexplained = 0 — holds. Full per-error
   evidence is in `js-error-analysis.csv`. No error was declared benign without the diagnostics above.

6. **WebKit keyboard-focus row is a headless-engine limitation, not a consent-UI defect.**
   `cookie-regression.csv` records `keyboard_reached_banner = true` (tab 9/10) on Chromium and Firefox but
   `false` on WebKit. This is reproducible with `ulms-auth-phase2-kbprobe.mjs`: in this headless WebKit 26.5
   build, pressing Tab does not move focus at all — `document.activeElement` remains `document.body` across
   14 presses — whereas Chromium traverses the portal tiles, footer links and then the consent controls
   (`#ulms-cc-acceptall` at tab 9, followed by `#ulms-cc-reject` and `#ulms-cc-preferences`). The consent
   panel is plain `<button>` markup and is reached on every engine that performs Tab traversal; no
   consent-model change was made. To close this limitation out (review acceptance requirement #2),
   `SAFARI-MANUAL-VERIFICATION.md` provides access to the corrected development environment plus a full
   `Tab` / `Shift+Tab` / `Enter` / `Space` / `Escape` checklist for manual verification in **actual Safari**.

7. **2 pre-existing risky tests in `local_ulms_academics`.** Unrelated to this change set; disclosed in §3.

8. **Local `wwwroot` artifact.** On the dev host `$CFG->wwwroot` is `http://127.0.0.1:8000`, so the `Location`
   header on `/login/index.php` (303 → `/sign-in/`) points at plain HTTP locally while verification runs over
   the `:8050` TLS listener. This is a local-environment artifact, not production behaviour.

9. **Original prototypes not reused.** Per the brief, Option D was implemented as a hybrid; none of the three
   Phase 1 prototypes (A/B/C) was implemented unchanged.

---

## 6. Items reported for separate approval (not actioned)

From `ROUTING-AND-STATUS-PAGES-RECOMMENDATION.md`:

- 4.1 Branded 404 (touches `.htaccess` / Nginx routing).
- 4.2 Branded 403 (presentation-only; no permission logic change).
- 4.3 Session-expired explanation (must not weaken session handling).
- 4.4 HTTP security headers on legal pages (changes an HTTP security control).

Per the independent review's scope-control requirement, none of the above was reopened or redesigned in this
pass; the accepted shell, branding, portal grid and forms were left untouched, and the compact mobile consent
change is confined to the cookie-consent panel.

---

## 7. Evidence-pack contents

```
auth-phase-2/
  PHASE-2-COMPLETION-REPORT.md          this report
  SAFARI-MANUAL-VERIFICATION.md         Safari manual keyboard-verification guide + dev-environment access
  ROUTING-AND-STATUS-PAGES-RECOMMENDATION.md   §7 / §5 approval report
  SCREENSHOT-MANIFEST.csv               216 rows × 28 cols (surface, engine, viewport, status, CSP,
                                        h1, crest, tiles, duplicate ids, overflow, grid/brand/card/
                                        portal/crest computed values, language tokens, result, sha256, bytes)
  computed-style-verification.csv       §3 computed-style / bounding-box evidence
  stylesheet-verification.csv           §1 stylesheet HTTP status + content-type + auth-rule evidence
  language-verification.csv             §4 unresolved Moodle language-token evidence
  cookie-regression.csv                 §5 cookie consent regression evidence (incl. keyboard reach)
  js-error-analysis.csv                 §6 page-error classification evidence
  CHECKSUMS-SHA256.txt                  SHA-256 of every packaged file
  index.html                            grouped visual gallery + verification tables
  phase2-verify-results.json            raw harness output
  screenshots/<engine>/<width>/<surface>.png            279 PNG
                                        (216 manifest-referenced surfaces + rate-limit, + 63 cookie-flow shots)
  comparisons/compare-<surface>-<view>.png              12 approval boards
  comparisons/comparisons.json          board index

harness (repo root):
  ulms-auth-phase2-verify.mjs           capture + assertion harness
  ulms-auth-phase2-package.mjs          evidence packager
  ulms-auth-phase2-compare.mjs          side-by-side approval-board generator
  ulms-auth-phase2-kbprobe.mjs          keyboard-focus diagnostic (§5 limitation 6)
```

PNG evidence is deliberately excluded from the Git tree (`ui-modernization-evidence/.gitignore`: `**/*.png`)
and ships only inside the delivered ZIP artifact, so no large binaries are committed.

The raw harness output (`phase2-verify-results.json`) is sanitised: any session-key value captured in a
network-log request URL is redacted to `sesskey=REDACTED` (local anonymous-session values only; no credential
is ever recorded). The same redaction is applied by `ulms-auth-phase2-verify.mjs` before the results file is
written, so the pack never ships a session token.

The approved design basis for the comparison boards is the Phase 1 prototype pack
(`ui-modernization-evidence/auth-design-review/`, Option A split-screen + Option C portal grid). Option D is
the approved composition and has no standalone prototype render, so each board pairs the **live** implementation
against the prototype(s) it was approved from, annotated accordingly.

---

## 8. Approval gate

Phase 2 implementation and evidence are complete and green after the corrective pass and the final-acceptance
pass (compact mobile consent): `assertions total = 2999, failed = 0`; `unexplained JS errors = 0`; unresolved
language tokens `= 0`; all 216 captures `PASS` (the 6 rate-limit rows are additionally asserted on HTTP 429 +
`Retry-After` + CSP integrity and all triggered). Per the brief:

> "Push the completed feature branch for independent review, but do not merge into `main` or deploy to production."
> "Stop at the final approval gate."

The corrected change set and the final-acceptance pass are pushed to
`feature/ulms-auth-experience-redesign`; the CI workflow (`.github/workflows/ulms-ci.yml`, Moodle 4.5 /
PHP 8.3 / MySQL 8, `phpunit-required` merge gate) runs on the push. **No merge and no deployment has been
performed.** Awaiting independent review and explicit final approval before any further action.
