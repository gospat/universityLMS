# §7 Supplementary Recommendation — Authentication Status Surfaces & Routing

**Project:** BELLSTECH LMS Authentication Experience Modernization — Phase 2
**Approved direction:** Option D — BELLSTECH Institutional Hybrid
**Status:** REPORT FOR SEPARATE APPROVAL — no routing or navigation change has been made.

Phase 2 §5 and §7 require that any change to routing or the handling of application
status surfaces be **reported as requiring separate approval** rather than implemented
unilaterally. This document is that report. Everything below is evidence gathered on the
local verification host; nothing here has been changed.

---

## 1. What the approved design already delivered (§7 in scope)

| Surface | Delivered | Evidence |
|---|---|---|
| Maintenance mode | Branded maintenance layout + template that reuses the auth shell | `theme/ulms_university/layout/maintenance.php`, `theme/ulms_university/templates/maintenance.mustache` |
| Rate limit (HTTP 429) | Standalone branded page with `Support Reference`, `Retry-After`, and the institutional crest lockup; renders correctly even when the normal page pipeline is unavailable | `local/ulms_auth/classes/local/service/login_rate_limit.php::emit_429_and_exit()`; captured by the §10 harness on Chromium/Firefox/WebKit at 1920 and 390 |
| Authentication entry points | Unified `/sign-in/`, per-role `/student|lecturer|management|super-admin/login/`, `/reset-password/`, `/sign-in/activate/` | captured by the §10 harness |

## 2. Verified facts — routing that exists today

Measured on the local verification host (`https://127.0.0.1:8050`, `curl`, no redirect following):

| Request | Result | Interpretation |
|---|---|---|
| `GET /definitely-not-a-route-xyz/` | `302 → /sign-in/` | Unknown routes are **silently redirected**, not surfaced as a branded 404 |
| `GET /login/index.php` | `303 → {wwwroot}/sign-in/` | Moodle's own login script forwards to the unified sign-in page |
| `GET /course/view.php?id=999999` | `500` | Moodle exception; unbranded (development error display) |
| `GET /admin/` (guest) | `200` | Renders the guest/login gate rather than a dedicated denied surface |
| `GET /local/ulms_privacy/legal.php?page=bogus` | `200` | Whitelist fallback to `privacy` — correct |
| `GET /reset-password/`, `/sign-in/activate/` | `200` | Canonical routes resolve |

Relevant implementation (read-only inspection):

- `landing_page_service::get_route_definitions()` — canonical route map (`public.landing` → `/sign-in/`,
  `public.activate` → `/sign-in/activate/`, `public.passwordreset` → `/reset-password/`, per-role `*.login`).
- Legacy redirect table in the same service maps `/privacy`, `/privacy.php`, `/gdpr`, `/gdpr.php`,
  `/cookie-policy`, `/cookie-policy.php`, `/data-protection`, `/data-protection.php` to
  `/local/ulms_privacy/legal.php?page=…`. It is executed only from PHP entry points through
  `maybe_redirect_legacy_request()`, which **early-returns when `ULMS_PUBLIC_ROUTE_REQUEST` is defined**
  and otherwise issues a `301`.
- Root shims `privacy.php`, `gdpr.php`, `cookie-policy.php`, `data-protection.php` define
  `ULMS_PUBLIC_ROUTE_REQUEST`, set `$_GET['page']`, and require `local/ulms_privacy/legal.php`.
- Physical route directories `sign-in/`, `sign-in/activate/`, `student/`, `lecturer/`, `management/`,
  `super-admin/` each contain an `index.php`.
- Root `index.php` sends logged-in non-guest users to their role dashboard and guests to `/sign-in/`.
- `.htaccess` provides the clean-route `RewriteRule`s and a fallback that forwards unknown paths to `index.php`.

## 3. Gaps identified (out of the approved Option D design scope)

1. **No branded 404 / unknown-route surface.** Any unrecognised path is `302`-redirected to `/sign-in/`,
   so a mistyped or stale link is indistinguishable from a successful landing. There is no branded
   "page not found" page that keeps the user inside the institutional experience.
2. **No branded 403 (permission-denied) surface.** Denied access is rendered by Moodle's generic
   `print_error`/notification output, outside the Option D shell.
3. **No dedicated session-expired surface.** Session expiry is folded into the standard sign-in flow
   (`/login/index.php` → `/sign-in/`). This is functional but does not explain *why* the user was returned
   to sign-in.
4. **Missing HTTP security headers on the standalone legal pages.** Response headers for
   `/local/ulms_privacy/legal.php` and the `privacy.php` shim contain **no** `Content-Security-Policy`,
   `X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy` or `Permissions-Policy`, unlike every
   shell-rendered page (e.g. `/sign-in/`), which carries the full header set. This is a pre-existing
   condition, not caused by the Phase 2 change set.

> Note on the `Location` value seen for `/login/index.php`: it uses `$CFG->wwwroot`. On this dev host that
> is `http://127.0.0.1:8000` while verification is served over the TLS listener on `:8050`, so the header
> appears to point at a plain-HTTP origin. This is a **local environment artifact**, not a production
> behaviour; on production `wwwroot` is the canonical HTTPS origin.

## 4. Recommended remediation (for approval)

Each item is small and independently approvable.

### 4.1 Branded 404
- Add a theme-level error view that renders inside the Option D auth shell (or a dedicated
  `not-found/` clean route backed by a physical directory).
- Serve it for unknown paths by adjusting the `.htaccess` fallback (currently forwards to `index.php`)
  and, if required, the Nginx `try_files` chain, so that a genuine unknown path returns an HTTP `404`
  with the branded page instead of a `302` to `/sign-in/`.
- Risk: touches `.htaccess`/Nginx routing → **requires approval and a staging check**.

### 4.2 Branded 403
- Override the permission-denied presentation so it uses the shared auth shell components
  (one primary heading, institutional footer), without changing any capability or permission check.
- Risk: low; presentation-only, provided no permission logic is touched.

### 4.3 Session-expired
- Recommended: keep folding into `/sign-in/` but pass a one-time, non-sensitive reason
  (e.g. `?reason=expired`) that renders a single explanatory line above the form.
- Alternative: add `/session-expired/` reusing the auth shell.
- Risk: low; must not weaken session handling.

### 4.4 Security headers on legal pages
- Minimal, one-line change: call `inject_http_security_headers();` immediately after the
  `require_once(config.php)` bootstrap in `local/ulms_privacy/legal.php` (which is reached by the
  `privacy.php`/`gdpr.php`/`cookie-policy.php`/`data-protection.php` shims).
- Expected effect: the legal pages emit the same header set as the rest of the site
  (`Content-Security-Policy`, `X-Frame-Options: sameorigin`, `X-Content-Type-Options: nosniff`,
  `Referrer-Policy`, `Permissions-Policy`, etc.), with no change to page content.
- Risk: low, but it is a change to an HTTP security control → **requires approval**.

## 5. Approval request

No action has been taken. Please confirm which, if any, of items 4.1–4.4 should be implemented,
and whether the routing changes (4.1) should be prepared as a separate branch/PR.
