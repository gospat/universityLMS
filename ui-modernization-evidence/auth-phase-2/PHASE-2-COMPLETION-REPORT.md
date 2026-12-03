# BELLSTECH LMS — Authentication Experience Modernization

## Phase 2 — Approved Hybrid Design Implementation — Completion Report (§11)

**Approved direction:** Option D — BELLSTECH Institutional Hybrid
(Option A institutional split-screen + Option B concise headings / form discipline + Option C branding and portal selection).
**Branch:** `feature/ulms-auth-experience-redesign`
**Branch base / production commit incorporated:** `62836d86a5363ffb72dbf4ac46ed6dae5bb531d7`
**Report status:** FOR INDEPENDENT REVIEW — **not merged into `main`, not deployed. Stopped at the approval gate.**

This report records what was delivered against §1–§9, the verification evidence produced for §10,
and — as the brief requires — **every limitation, unresolved issue and deviation from the approved design.**

---

## 1. Deliverables summary (§2 – §9)

| Section | Requirement | Delivered |
|---|---|---|
| §2 | Institutional branding, **one** authentic crest | Single crest lockup in the shared brand panel; per-page `crest_count = 1` verified on every shell surface (never duplicated). No invented or stock institutional assets were introduced. |
| §3 | Unified sign-in with a **balanced 2×2 portal grid** | `/sign-in/` renders exactly four portal tiles (student / lecturer / admin / super-admin) in a responsive grid — 2 columns on desktop, compact single column on mobile. One interactive element per tile, no nested interactive controls. |
| §4 | Consistent shared auth forms | Shared role-login form contract (sesskey, login token, `require_sesskey()`, autocomplete attributes, `id="ulms-role-login-submit"`, password visibility toggle, `aria-controls`). |
| §5 | **High-priority cookie / privacy experience** | Cookie banner + preferences reworked for mobile so it no longer obstructs content; preferences reachable with equal prominence (Accept / Reject / Preferences); Escape-key and focus behaviour preserved. A real horizontal-overflow defect in the legal cookie-inventory table at ≤390 px was found and fixed. |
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
| `FAIL` rows | 0 |
| Horizontal-overflow rows | 0 |
| Unexpected missing-CSP rows (shell surfaces) | 0 |
| Screenshots packaged | 216 PNG |
| Checksummed files | 220 |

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
| Full required suite (7 suites) | PHPUnit all `local_ulms_*` + `theme_ulms_university` suites | **422 tests, 2698 assertions, 13 skipped, 2 risky — 0 failures, 0 errors** |
| CI syntax gate | `find local theme/ulms_university -type f -name '*.php' … php -l` | **194 / 194 PHP files passed** |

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

5. **5 benign `pageErrors` on the `invalid-credentials` surface.** `RequireJS` reports
   `Script error for "core/first" / "jquery" / "jqueryprivate"` when the form is submitted while the AMD
   loader is still resolving (a navigation race). All five captures are `ok`; no layout, CSP or functional
   check was affected.

6. **2 pre-existing risky tests in `local_ulms_academics`.** Unrelated to this change set; disclosed in §3.

7. **Local `wwwroot` artifact.** On the dev host `$CFG->wwwroot` is `http://127.0.0.1:8000`, so the `Location`
   header on `/login/index.php` (303 → `/sign-in/`) points at plain HTTP locally while verification runs over
   the `:8050` TLS listener. This is a local-environment artifact, not production behaviour.

8. **Original prototypes not reused.** Per the brief, Option D was implemented as a hybrid; none of the three
   Phase 1 prototypes (A/B/C) was implemented unchanged.

---

## 6. Items reported for separate approval (not actioned)

From `ROUTING-AND-STATUS-PAGES-RECOMMENDATION.md`:

- 4.1 Branded 404 (touches `.htaccess` / Nginx routing).
- 4.2 Branded 403 (presentation-only; no permission logic change).
- 4.3 Session-expired explanation (must not weaken session handling).
- 4.4 HTTP security headers on legal pages (changes an HTTP security control).

---

## 7. Evidence-pack contents

```
auth-phase-2/
  PHASE-2-COMPLETION-REPORT.md          this report
  ROUTING-AND-STATUS-PAGES-RECOMMENDATION.md   §7 / §5 approval report
  SCREENSHOT-MANIFEST.csv               216 rows (surface, engine, viewport, status, CSP, h1,
                                        crest, tiles, duplicate ids, overflow, result, sha256, bytes)
  CHECKSUMS-SHA256.txt                  SHA-256 of every packaged file
  index.html                            grouped visual gallery (per engine × surface)
  phase2-verify-results.json            raw harness output
  screenshots/<engine>/<width>/<surface>.png    216 PNG
```

PNG evidence is deliberately excluded from the Git tree (`ui-modernization-evidence/.gitignore`: `**/*.png`)
and ships only inside the delivered ZIP artifact, so no large binaries are committed.

---

## 8. Approval gate

Phase 2 implementation and evidence are complete and green. Per the brief:

> "Push the completed feature branch for independent review, but do not merge into `main` or deploy to production."
> "Stop at the final approval gate."

The feature branch is pushed for review. **No merge and no deployment has been performed.**
Awaiting review and approval before any further action.
