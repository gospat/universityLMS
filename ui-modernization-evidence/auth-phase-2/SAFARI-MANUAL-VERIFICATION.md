# BELLSTECH LMS — Authentication Phase 2 · Safari manual keyboard verification

## 1. Purpose and scope

The automated evidence harness (`ulms-auth-phase2-verify.mjs`) exercises Chromium, Firefox and
WebKit. In the **headless WebKit 26.5** build used by Playwright, pressing `Tab` does not perform
focus traversal at all (`document.activeElement` never leaves `document.body`), so the keyboard
assertion cannot be evaluated there — see `PHASE-2-COMPLETION-REPORT.md` §5 limitation 6. That is a
headless-engine limitation, not a consent-UI defect.

This document provides access to the **corrected development environment** so the keyboard behaviour
can be verified manually in **actual Safari** (`Tab`, `Shift+Tab`, `Enter`, `Space`, `Escape`).

Scope is limited to the accepted authentication surfaces and the cookie-consent panel. The legal-page
security headers, the branded 403/404, the session-expired presentation and the routing workstreams
are **out of scope** here and remain separately documented, pending approval.

## 2. Corrected development environment

The environment is served from a **local port-unified origin** that terminates both TLS and plain HTTP
on the same host and port. This satisfies the verbatim Content-Security-Policy (which ends with
`upgrade-insecure-requests`) by delivering the document over real TLS rather than by weakening the
header. **No production host is contacted.**

| Item | Value |
|---|---|
| Browser-facing origin | `https://127.0.0.1:8050` |
| Backend | `php -S 127.0.0.1:8100 -t .` (project root) |
| Unified origin (TLS + HTTP) | `node /tmp/ulms-origin-8050.mjs` |
| Moodle configuration | `WWWROOT=https://127.0.0.1:8050`, `APP_ENV=staging`, `reverseproxy` + `sslproxy` enabled |

When this document was issued the environment was already running:

- backend `php -S 127.0.0.1:8100 -t .` — PID 32275
- unified origin `node /tmp/ulms-origin-8050.mjs` — PID 32490
- `GET https://127.0.0.1:8050/sign-in/` → `200`

### 2.1 Reproducing the environment

If the environment is not running, start it as follows.

**Terminal 1 — backend:**

```bash
cd "/Users/gloriousanjorin-adeboye/UNIVERSITY LMS"
APP_ENV=staging WWWROOT=https://127.0.0.1:8050 php -S 127.0.0.1:8100 -t .
```

**Terminal 2 — unified TLS + HTTP origin on port 8050.** The self-signed certificate is expected in
`/tmp`. If it is missing, generate a fresh one (the private key is never committed):

```bash
openssl req -x509 -newkey rsa:2048 -nodes -days 365 \
  -keyout /tmp/ulms-origin-key.pem -out /tmp/ulms-origin-cert.pem \
  -subj "/CN=127.0.0.1" -addext "subjectAltName=IP:127.0.0.1,DNS:localhost"
```

Save the following as `/tmp/ulms-origin-8050.mjs` and run `node /tmp/ulms-origin-8050.mjs`:

```js
// ULMS local verification origin — port-unified HTTP + TLS listener on :8050.
import net from 'node:net';
import http from 'node:http';
import https from 'node:https';
import fs from 'node:fs';

const TARGET = { host: '127.0.0.1', port: Number(process.env.ULMS_BACKEND_PORT || 8100) };
const PORT = Number(process.env.ULMS_ORIGIN_PORT || 8050);
const key = fs.readFileSync('/tmp/ulms-origin-key.pem');
const cert = fs.readFileSync('/tmp/ulms-origin-cert.pem');

const forward = (req, res) => {
    const headers = { ...req.headers };
    // Behave like a real reverse proxy: keep the Host header pointing at the
    // INTERNAL server, so Moodle's initialise_fullme() does not raise
    // `reverseproxyabused` while $CFG->reverseproxy is enabled.
    headers.host = TARGET.host + ':' + TARGET.port;
    const p = http.request(
        { host: TARGET.host, port: TARGET.port, method: req.method, path: req.url, headers },
        (r) => { res.writeHead(r.statusCode || 502, r.headers); r.pipe(res); },
    );
    p.on('error', () => { try { res.writeHead(502); res.end('origin backend error'); } catch (e) {} });
    req.pipe(p);
};

const httpServer = http.createServer(forward);
const httpsServer = https.createServer({ key, cert }, forward);

net.createServer((socket) => {
    socket.once('data', (buf) => {
        socket.pause();
        if (buf[0] === 0x16) { httpsServer.emit('connection', socket); }
        else { httpServer.emit('connection', socket); }
        socket.unshift(buf);
        socket.resume();
    });
    socket.on('error', () => {});
}).listen(PORT, '127.0.0.1', () => {
    process.stdout.write(`unified origin :${PORT} (http+tls) -> ${TARGET.host}:${TARGET.port}\n`);
});
```

### 2.2 Trusting the certificate in Safari

The origin uses a self-signed certificate for `127.0.0.1`. On first visit Safari shows a
"not private" warning:

1. Open `https://127.0.0.1:8050/sign-in/`.
2. Choose **Show Details → visit this website**.
3. Optionally mark the certificate as always trusted in **Keychain Access** (System keychain →
   the `127.0.0.1` certificate → *Get Info* → *Trust* → **Always Trust**) so the warning does not
   reappear for each asset.

The `upgrade-insecure-requests` CSP directive means the page **must** be opened over `https://`.
Opening `http://127.0.0.1:8050/` will load, but the TLS tests must be run over `https://`.

## 3. Resetting the consent state (to re-show the banner)

The consent banner only appears on a first visit, i.e. when the `ulms_cookie_consent` cookie is
absent. To restore that state for repeated testing:

- Safari → **Settings → Privacy → Manage Website Data…** → search `127.0.0.1` → **Remove**, **or**
- use a **Private Browsing** window (fresh, isolated cookie jar per window), **or**
- the panel can be re-opened at any time from the footer **"Cookie preferences"** control once a
  choice has been stored.

## 4. Keyboard verification checklist

For each surface, load the URL, then press the keys and confirm the expected behaviour. `Tab`
forward and `Shift+Tab` backward must move focus in a visible order and never trap.

| # | Surface | URL | Keys to press | Expected |
|---|---|---|---|---|
| 1 | Unified sign-in / portal selection | `/sign-in/` | `Tab` repeatedly, then `Shift+Tab` | Focus order moves through the institutional header → portal tiles → the **Cookie preferences** (footer) control → the consent controls; `Shift+Tab` reverses the order; every focused element shows a visible focus ring. |
| 2 | Consent panel controls | `/sign-in/` (first visit) | `Tab` / `Shift+Tab` into the panel, then `Enter` and `Space` on each | `Tab` reaches **Accept all**, **Reject non-essential** and **Cookie preferences** in order. `Enter` and `Space` both activate the focused button (accept/reject store the choice and hide the panel; preferences expands the details region). |
| 3 | Consent preferences details | `/sign-in/` first visit → **Cookie preferences** | `Tab`, `Space`, `Escape` | `Tab` reaches the category toggles, **Save preferences** and **Cancel**. `Space` toggles a checkbox. `Escape` closes the details region and returns focus to the preferences button. |
| 4 | Consent panel — Escape semantics | `/sign-in/` first visit | `Escape` | With no stored choice, `Escape` = **Reject non-essential** (stores the choice and hides the panel). With a choice already stored and the panel re-opened, `Escape` only dismisses the panel and preserves the stored choice. |
| 5 | Student portal login | `/student/login/` | `Tab`, `Enter`, `Space` | Focus order: username → password → **password visibility toggle** → primary submit button (visible focus ring throughout). `Enter` in the form submits; `Space` activates the visibility toggle. |
| 6 | Lecturer / Management / Super-admin login | `/lecturer/login/`, `/management/login/`, `/super-admin/login/` | `Tab`, `Enter`, `Space` | Same as the student form; each role form exposes one primary heading and a distinct role-specific submit control. |
| 7 | Password reset | `/reset-password/` | `Tab`, `Enter`, `Space` | Focus order: identifier field → submit; `Enter` submits, `Space` activates the focused button. |
| 8 | Account activation landing | `/sign-in/activate/` | `Tab`, `Enter` | Informational surface; focus moves through the presented links/buttons; `Enter` follows the focused link. |
| 9 | Cookie policy | `/local/ulms_privacy/legal.php?page=cookie-policy` | `Tab`, `Enter` | Long legal document; focus traverses the document's links and the footer control; `Enter` follows the focused link. |
| 10 | Invalid credentials | `/student/login/` (submit an unknown username/password) | `Tab`, `Enter` | The error is announced; focus remains operable; the branded error presentation is keyboard reachable. |

Additional checks:

- **Escape to close** any open drawer/overlay and return focus to the control that opened it.
- **No focus trap**: `Tab` from the last focusable element reaches the browser chrome in a normal
  cycle; `Shift+Tab` from the first element likewise.
- **Visible focus** on every control (`:focus-visible` outline is navy `#0f4c81`, 3px).
- **Consent panel does not require acceptance**: the authentication controls remain reachable and
  operable without accepting or rejecting the consent notice.

## 5. Recording results

| # | Surface | Tab order OK | Shift+Tab OK | Enter OK | Space OK | Escape OK | Notes |
|---|---|---|---|---|---|---|---|
| 1 | Unified sign-in | | | | | | |
| 2 | Consent controls | | | | | | |
| 3 | Consent preference details | | | | | | |
| 4 | Consent Escape semantics | | | | | | |
| 5 | Student login | | | | | | |
| 6 | Lecturer / Management / Super-admin | | | | | | |
| 7 | Password reset | | | | | | |
| 8 | Activation landing | | | | | | |
| 9 | Cookie policy | | | | | | |
| 10 | Invalid credentials | | | | | | |

## 6. Notes / expected non-defects

- The consent notice is intentionally compact on small viewports: a shortened notice line and the
  three consent controls on one row. All three choices remain present, equally reachable and equally
  operable; nothing is hidden behind an extra step and acceptance is never required to reach the
  authentication controls.
- The `banner_obscures_tile` signal in `cookie-regression.csv` records a *geometric* intersection of
  the fixed panel with the first portal tile sampled at rest; it is independent of the PASS gate
  (which requires only that the tile is reachable after scrolling). At the two shortest viewports
  (320×568, 360×568) the first portal tile already extends below the fold, so any bottom-docked panel
  of any height intersects it; those are the only remaining rows.
- This guide deliberately does not re-open or redesign the accepted authentication interfaces.
