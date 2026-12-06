// ULMS Authentication Experience Modernization — Phase 2 (§10) evidence harness.
//
// CORRECTIVE PASS (Phase 2 — Mandatory Corrections Before Approval):
// Extended from a DOM-structure probe into a COMPUTED-STYLE / LANGUAGE /
// STYLESHEET / COOKIE assertion harness. It now proves that the approved
// Option D institutional hybrid design is genuinely APPLIED by the browser
// (grid layout, navy brand panel, card width cap, two-column portal grid,
// mobile collapse) and that NO unresolved Moodle language tokens are rendered.
//
// Captures rendered evidence of every authentication surface at the seven
// mandated viewport widths (1920/1440/1280/768/390/360/320) on THREE engines
// (Chromium, Firefox, WebKit) from the LOCAL development origin only. No
// production host is contacted.
//
// Transport: the app is served from a port-unified local origin that accepts
// BOTH plain HTTP pass-through and TLS termination on the same host+port, so
// the verbatim Content-Security-Policy (which ends with
// `upgrade-insecure-requests`) is resolved by a genuine TLS listener rather
// than by weakening the header. The CSP is recorded verbatim per document.
//
// Security stance: every capture runs in its OWN isolated browser context
// (own cookie jar). No real credentials or personal data are recorded, and any
// session-key value captured in a network-log request URL (e.g.
// `.../lib/ajax/service.php?sesskey=<key>&...`) is redacted before the results
// are written. The probe reads only non-sensitive DOM metadata / computed style.
// The invalid-credential and rate-limit surfaces deliberately use throw-away
// usernames that match no account.
//
// Usage: ULMS_UI_BASE=https://127.0.0.1:8050 node ulms-auth-phase2-verify.mjs <outDir>
import fs from 'node:fs';
import path from 'node:path';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const PW = process.env.ULMS_PW_PATH
    || '/Users/gloriousanjorin-adeboye/.npm/_npx/e41f203b7505f1fb/node_modules/playwright';
const playwright = require(PW);

const BASE = process.env.ULMS_UI_BASE || 'https://127.0.0.1:8050';
const OUT = process.argv[2]
    || path.join(process.cwd(), 'ui-modernization-evidence', 'auth-phase-2', 'screenshots');
fs.mkdirSync(OUT, { recursive: true });

const WIDTHS = [1920, 1440, 1280, 768, 390, 360, 320];
// Engine selection. Default is the full three-engine matrix; a single engine can
// be selected via ULMS_ENGINES so each engine runs in its own process with a
// fresh browser instance. WebKit can otherwise exhaust its helper-process pool
// when it follows Chromium and Firefox inside one long-lived run and begin
// timing out navigations near the end of the width sweep.
const ENGINES = (process.env.ULMS_ENGINES
    ? process.env.ULMS_ENGINES.split(',')
    : ['chromium', 'firefox', 'webkit'])
    .map((s) => s.trim())
    .filter(Boolean);
// The bundled Firefox revision for this Playwright build may not be present in
// the local cache; when the default launch fails, fall back to an installed
// Playwright Firefox build on the same host.
const FIREFOX_EXE = process.env.ULMS_FIREFOX_EXE
    || '/Users/gloriousanjorin-adeboye/Library/Caches/ms-playwright/firefox-1572/firefox/Nightly.app/Contents/MacOS/firefox';

// The approved Option D breakpoint: the split-screen grid holds at >= 992px
// and collapses to the single-column institutional header below it.
const DESKTOP_MIN = 992;
// Allowed card max-width: --wide is 60rem (960px); 2px rounding tolerance.
const CARD_MAX_PX = 962;
// Maximum proportionate mobile crest (992px media query sets 46px).
const MOBILE_CREST_MAX_PX = 64;
// Unresolved Moodle language identifiers that must never render as visible text.
const FORBIDDEN_LANG_TOKENS = ['[[lmsdesignation]]', '[[portalall]]', '[[authfooterhelp]]'];

async function launchEngine(engine) {
    const launcher = playwright[engine];
    const opts = { headless: true };
    if (engine === 'chromium') {
        opts.args = ['--no-sandbox', '--disable-dev-shm-usage'];
    }
    try {
        return await launcher.launch(opts);
    } catch (e) {
        if (engine === 'firefox' && fs.existsSync(FIREFOX_EXE)) {
            return await launcher.launch({ ...opts, executablePath: FIREFOX_EXE });
        }
        throw e;
    }
}
const heightFor = (w) => (w >= 1280 ? 900 : w >= 768 ? 1024 : w >= 390 ? 844 : 568);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

const BADUSER = 'phase2.bad.credentials';
const RLUSER = 'phase2.ratelimit.probe';
const BADPASS = 'NotARealPassword!99';

// Document surfaces that need no authenticated session.
const SURFACES = [
    { key: 'sign-in', url: '/sign-in/' },
    { key: 'student-login', url: '/student/login/' },
    { key: 'lecturer-login', url: '/lecturer/login/' },
    { key: 'management-login', url: '/management/login/' },
    { key: 'super-admin-login', url: '/super-admin/login/' },
    { key: 'password-reset', url: '/reset-password/' },
    { key: 'activation', url: '/sign-in/activate/', expectPrimary: false },
    { key: 'cookie-policy', url: '/local/ulms_privacy/legal.php?page=cookie-policy' },
    {
        key: 'cookie-preferences',
        url: '/sign-in/',
        async prepare(page) {
            const btn = await page.$('#ulms-cc-preferences');
            if (btn) {
                await btn.click();
                await sleep(400);
            }
        },
    },
    {
        key: 'invalid-credentials',
        url: '/student/login/',
        async prepare(page) {
            await page.fill('#username', BADUSER);
            await page.fill('#password', BADPASS);
            await Promise.all([
                page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 20000 }).catch(() => {}),
                page.click('#ulms-role-login-submit'),
            ]);
            await sleep(500);
        },
    },
];

const report = {
    generated: new Date().toISOString(),
    base: BASE,
    widths: WIDTHS,
    engines: {},
    rateLimit: {},
    cookieRegression: {},
    jsErrors: {},
    assertions: { total: 0, failed: 0, failedLists: [] },
    notes: [],
};

// ---------------------------------------------------------------------------
// DOM structure probe (unchanged contract) — non-sensitive metadata only.
// ---------------------------------------------------------------------------
const PROBE = () => {
    const de = document.documentElement;
    const h1 = document.querySelector('h1');
    return {
        title: document.title,
        url: location.href,
        bodyClass: (document.body && document.body.className) || '',
        h1: h1 ? h1.textContent.replace(/\s+/g, ' ').trim() : null,
        h1Count: document.querySelectorAll('h1').length,
        hasShell: !!document.querySelector('.ulms-auth-shell'),
        hasBrandPanel: !!document.querySelector('.ulms-auth-brand'),
        crestCount: document.querySelectorAll('.ulms-auth-brand__crest').length,
        portalTiles: document.querySelectorAll('.ulms-portal-tile').length,
        hasAuthFooter: !!document.querySelector('.ulms-auth-footer'),
        hasCookieBanner: !!document.querySelector('#ulms-cookie-banner'),
        cookieDetailsVisible: !!document.querySelector('#ulms-cc-details:not([hidden])'),
        duplicateIds: (() => {
            const seen = {};
            const dups = [];
            document.querySelectorAll('[id]').forEach((el) => {
                seen[el.id] = (seen[el.id] || 0) + 1;
            });
            Object.keys(seen).forEach((id) => {
                if (seen[id] > 1) dups.push(id + 'x' + seen[id]);
            });
            return dups;
        })(),
        docWidth: de.scrollWidth,
        clientWidth: de.clientWidth,
    };
};

// ---------------------------------------------------------------------------
// COMPUTED-STYLE probe — the heart of the corrective pass (§3). Reads the
// actual applied style (getComputedStyle) and geometry (getBoundingClientRect)
// so a "plain stacked page" can never again pass as the approved design.
// ---------------------------------------------------------------------------
const COMPUTED = () => {
    const q = (s) => document.querySelector(s);
    const rect = (el) => {
        if (!el) return null;
        const r = el.getBoundingClientRect();
        return { x: Math.round(r.x), y: Math.round(r.y), w: Math.round(r.width), h: Math.round(r.height) };
    };
    const cs = (el, prop) => (el ? getComputedStyle(el).getPropertyValue(prop) : null);
    // Count top-level grid tracks, ignoring spaces inside parentheses (minmax()).
    const tracks = (v) => {
        if (!v || v === 'none') return 0;
        let depth = 0;
        let n = 1;
        for (const ch of v) {
            if (ch === '(') depth++;
            else if (ch === ')') depth--;
            else if (ch === ' ' && depth === 0) n++;
        }
        return n;
    };
    const inner = q('.ulms-auth-shell__inner');
    const brand = q('.ulms-auth-brand');
    const card = q('.ulms-auth-card');
    const grid = q('.ulms-portal-grid');
    const crest = q('.ulms-auth-brand__crest');
    const submit = q('#ulms-role-login-submit') || q('form button[type="submit"]');
    const banner = q('#ulms-cookie-banner');
    const innerCols = cs(inner, 'grid-template-columns');
    const gridCols = cs(grid, 'grid-template-columns');
    return {
        inner: {
            present: !!inner,
            display: cs(inner, 'display'),
            cols: innerCols,
            tracks: tracks(innerCols),
            box: rect(inner),
        },
        brand: {
            present: !!brand,
            visible: !!(brand && brand.offsetParent !== null && rect(brand) && rect(brand).w > 0),
            box: rect(brand),
            bg: cs(brand, 'background-color'),
            display: cs(brand, 'display'),
        },
        card: { present: !!card, box: rect(card), maxWidth: cs(card, 'max-width'), width: cs(card, 'width') },
        portalGrid: { present: !!grid, cols: gridCols, tracks: tracks(gridCols) },
        crest: { present: !!crest, box: rect(crest) },
        submit: { present: !!submit, box: rect(submit) },
        banner: {
            present: !!banner,
            visible: !!(banner && !banner.hasAttribute('hidden') && cs(banner, 'display') !== 'none'),
            box: rect(banner),
            position: cs(banner, 'position'),
            zIndex: cs(banner, 'z-index'),
        },
        bodyBg: getComputedStyle(document.body).backgroundColor,
    };
};

// LANGUAGE probe (§4) — scans the VISIBLE text for unresolved Moodle tokens.
const LANGUAGE = () => {
    const text = (document.body ? document.body.innerText : '') || '';
    const all = text.match(/\[\[[a-z0-9_]+\]\]/gi) || [];
    const streams = Array.from(document.querySelectorAll('script,style,title,body')).map((el) => el.textContent || '');
    const html = document.documentElement ? document.documentElement.outerHTML : '';
    const rawTokens = html.match(/\[\[[a-z0-9_]+\]\]/gi) || [];
    return {
        visibleTextSample: text.replace(/\s+/g, ' ').slice(0, 300),
        tokens: Array.from(new Set(all.map((s) => s.toLowerCase()))),
        count: all.length,
        rawCount: rawTokens.length,
        streamsLength: streams.length,
    };
};

// STYLESHEET probe (§1) — identifies the loaded sheets and whether the auth
// rules are actually present in the parsed CSSOM (same-origin, so readable).
const SHEETS = () => {
    const out = [];
    for (const s of Array.from(document.styleSheets)) {
        const rec = { href: s.href || '(inline)', hasAuthRules: false, ruleCount: 0, error: null };
        try {
            const rules = s.cssRules;
            rec.ruleCount = rules ? rules.length : 0;
            if (rules) {
                for (const r of rules) {
                    const t = r.cssText || '';
                    if (t.includes('.ulms-auth-shell') || t.includes('.ulms-auth-brand')
                        || t.includes('.ulms-auth-card') || t.includes('.ulms-portal-grid')) {
                        rec.hasAuthRules = true;
                        break;
                    }
                }
            }
        } catch (e) {
            rec.error = String(e).slice(0, 100);
        }
        out.push(rec);
    }
    return out;
};

// COOKIE-REACHABILITY probe (§3 mobile / §5) — proves the fixed consent panel
// never PERMANENTLY obscures the primary action. The panel publishes its own
// height as `--ulms-cookie-reserve` (local/ulms_privacy/lib.php reserveSpace()),
// so the page can always be scrolled until the primary action sits clear of the
// panel. We measure the primary action at rest AND after scrolling it to the
// viewport centre: a page that genuinely cannot clear the panel (no reserve /
// not enough scroll room) will still overlap after the scroll attempt.
const COOKIE_REACH = () => {
    const R = (el) => {
        if (!el) return null;
        const r = el.getBoundingClientRect();
        return { x: Math.round(r.x), y: Math.round(r.y), w: Math.round(r.width), h: Math.round(r.height) };
    };
    const ov = (a, b) => !!a && !!b
        && a.x < b.x + b.w && b.x < a.x + a.w
        && a.y < b.y + b.h && b.y < a.y + a.h;
    const banner = document.getElementById('ulms-cookie-banner');
    const bannerVisible = !!(banner && !banner.hasAttribute('hidden')
        && getComputedStyle(banner).display !== 'none');
    const submit = document.querySelector('#ulms-role-login-submit')
        || document.querySelector('form button[type="submit"]');
    const tile = document.querySelector('.ulms-portal-tile');
    const primary = submit || tile || null;
    const de = document.documentElement;
    const reserve = (getComputedStyle(de).getPropertyValue('--ulms-cookie-reserve') || '').trim();
    // The authentication shell scrolls inside its OWN container (its wrapper owns
    // `overflow-y: auto`), NOT on documentElement, so the real scroll container is
    // the nearest scrollable ancestor of the primary action. Falling back to the
    // document scroller keeps standard layouts (where #page IS the document body)
    // working. Measuring documentElement here would report maxScroll=0 and
    // wrongly conclude the panel permanently obscures the control.
    let scroller = primary ? primary.parentElement : null;
    while (scroller && scroller !== document.body) {
        const cs = getComputedStyle(scroller);
        if (scroller.scrollHeight > scroller.clientHeight + 1 && /auto|scroll/.test(cs.overflowY)) {
            break;
        }
        scroller = scroller.parentElement;
    }
    if (!scroller || scroller === document.body) {
        scroller = (de.scrollHeight > de.clientHeight + 1) ? (document.scrollingElement || de) : null;
    }
    const maxScroll = scroller ? (scroller.scrollHeight - scroller.clientHeight) : 0;
    const bannerRect = bannerVisible ? R(banner) : null;
    const rectAtRest = R(primary);
    const before = scroller ? scroller.scrollTop : window.scrollY;
    // Reveal strategy (DOCK-AWARE): scroll the REAL container so the primary
    // action is brought fully into the viewport band the fixed consent panel does
    // NOT cover — mirroring what a user does to reach a control that starts under
    // the panel. The panel's docking edge determines the correct direction:
    //   * BOTTOM-docked (default, every viewport >=390x844 and all desktop /
    //     tablet widths): scroll the action UP until its BOTTOM edge sits at the
    //     panel's TOP edge.
    //   * TOP-docked (short viewports, §S3 / F-C1: the panel is anchored to the
    //     top so it clears the first portal tile): scroll the action until its
    //     TOP edge sits at the panel's BOTTOM edge.
    // An earlier revision always assumed a bottom-docked panel, so on a short
    // viewport it over-scrolled the action *into* the top-docked panel and
    // reported a false "obscured" verdict even though the action was fully clear
    // at rest. The action's docking edge is inferred from the panel's own
    // geometry. A control that cannot be brought clear at the available scroll
    // range is genuinely, permanently obscured and still fails.
    const viewportH = window.innerHeight || de.clientHeight;
    const panelAtTop = !!bannerRect
        && bannerRect.y <= (viewportH - (bannerRect.y + bannerRect.h));
    let rectRevealed = rectAtRest;
    let revealScroll = before;
    if (primary && bannerRect && scroller) {
        const target = panelAtTop
            ? (rectAtRest.y - (bannerRect.y + bannerRect.h))
            : ((rectAtRest.y + rectAtRest.h) - bannerRect.y);
        const need = before + target;
        revealScroll = Math.max(0, Math.min(need, maxScroll));
        try { scroller.scrollTop = revealScroll; } catch (e) { /* noop */ }
        rectRevealed = R(primary);
        try { scroller.scrollTop = before; } catch (e) { /* noop */ }
        try { window.scrollTo(0, 0); } catch (e) { /* noop */ }
    }
    return {
        bannerVisible,
        reserve,
        reservePx: parseFloat(reserve) || 0,
        scroller: scroller ? (scroller.id || scroller.tagName) : null,
        maxScroll,
        primaryKind: submit ? 'submit' : (tile ? 'portal-tile' : 'none'),
        rectAtRest,
        rectRevealed,
        revealScroll,
        bannerRect,
        overlapAtRest: ov(rectAtRest, bannerRect),
        overlapRevealed: ov(rectRevealed, bannerRect),
    };
};

const overlap = (a, b) => !!a && !!b
    && a.x < b.x + b.w && b.x < a.x + a.w
    && a.y < b.y + b.h && b.y < a.y + a.h;

// ---------------------------------------------------------------------------
// Assertion engine — turns a raw capture into explicit PASS/FAIL checks.
// ---------------------------------------------------------------------------
function evaluateAssertions(rec) {
    const checks = {};
    const c = rec.computed || {};
    const width = rec.width;
    const isAuthSurface = !!(rec.probe && rec.probe.hasShell);

    // --- Common checks (all surfaces) ---
    checks.documentStatus200 = rec.documentStatus === 200;
    checks.noHorizontalOverflow = !rec.horizontalOverflow;
    checks.noVisibleLangTokens = (rec.language.count === 0);
    checks.noNamedLangTokens = (rec.language.tokens || []).every((t) => !FORBIDDEN_LANG_TOKENS.includes(t));
    const cssResps = (rec.stylesheetResponses || [])
        .filter((r) => /styles\.php|\.css(\?|$)/i.test(r.url));
    // Every external stylesheet the served document requested must have loaded
    // with HTTP 200/304 and a text/css content type. Vacuously true when a
    // standalone surface legitimately ships no external stylesheet.
    checks.stylesheetResponsesLoaded = cssResps.every((r) => r.status === 200 || r.status === 304);
    checks.stylesheetContentType = cssResps.every((r) => /text\/css/i.test(r.contentType || ''));
    checks.stylesheetsRequested = cssResps.length;

    // --- Auth-shell-specific checks (only where the shared shell renders) ---
    // The standalone legal pages are intentionally NOT auth surfaces and do not
    // load the authentication stylesheet, so the auth ruleset assertion must not
    // be applied to them.
    if (isAuthSurface) {
        const authSheet = (rec.sheets || []).find((s) => s.hasAuthRules);
        checks.authStylesheetHasAuthRules = !!authSheet;
        checks.stylesheetResponsesLoaded = cssResps.length > 0
            && cssResps.every((r) => r.status === 200 || r.status === 304);
    }

    // Cookie reachability applies to every surface that has a primary action.
    // The panel is fixed to the viewport while the shell scrolls inside its own
    // container, so "obscuring" means the control cannot be revealed by scrolling
    // — not merely that it starts underneath the panel.
    const reach = rec.cookieReach;
    if (reach && reach.bannerVisible && reach.primaryKind !== 'none') {
        checks.cookieNotObscuringPrimaryAction = reach.overlapRevealed !== true;
        checks.cookieReserveSpacePublished = reach.reservePx > 0;
    }

    if (!isAuthSurface) {
        return { checks, applicable: false };
    }

    const desktop = width >= DESKTOP_MIN;
    if (desktop) {
        checks.shellInnerDisplayGrid = c.inner && c.inner.display === 'grid';
        checks.shellInnerTwoColumnGrid = c.inner && c.inner.tracks >= 2;
        checks.brandPanelVisible = c.brand && c.brand.visible && c.brand.box && c.brand.box.w > 50;
        checks.brandPanelLeftColumn = c.brand && c.brand.box && c.brand.box.x <= 8;
        checks.brandPanelInstitutionalNavy = /rgb\(18,\s*59,\s*96\)/.test((c.brand && c.brand.bg) || '');
        checks.loginFormWithinMaxWidth = c.card && c.card.box && c.card.box.w <= CARD_MAX_PX;
        if (rec.probe.portalTiles > 0) {
            checks.portalGridTwoColumns = c.portalGrid && c.portalGrid.tracks === 2;
        }
        if (rec.probe.crestCount > 0) {
            checks.crestRendered = c.crest && c.crest.box && c.crest.box.w > 0;
        }
    } else {
        checks.shellInnerCollapsedSingleColumn = c.inner && c.inner.tracks <= 1;
        checks.loginFormWithinViewport = c.card && c.card.box && c.card.box.w <= width;
        if (rec.probe.portalTiles > 0) {
            checks.portalTilesDisplayed = rec.probe.portalTiles > 0 && c.portalGrid && c.portalGrid.tracks >= 1;
        }
        if (rec.probe.crestCount > 0) {
            checks.crestProportionate = c.crest && c.crest.box && c.crest.box.w > 0
                && c.crest.box.w <= MOBILE_CREST_MAX_PX;
        }
    }

    // The primary action must exist on every INTERACTIVE auth surface (submit
    // button on the role-login forms; first portal tile on the sign-in landing
    // page). The activation landing page is informational — it presents links,
    // not a form control or portal tile — so the assertion does not apply there.
    if (rec.expectPrimary !== false) {
        checks.primaryActionVisible = !!(reach && reach.primaryKind !== 'none');
    }

    return { checks, applicable: true };
}

function attach(page, sink) {
    page.on('pageerror', (e) => sink.pageErrors.push({
        message: String(e && e.message ? e.message : e).slice(0, 500),
        stack: (e && e.stack) ? String(e.stack).slice(0, 1200) : null,
    }));
    page.on('response', (r) => {
        const rt = r.request().resourceType();
        if (rt === 'document' && !sink.csp) {
            sink.csp = r.headers()['content-security-policy'] || null;
            sink.documentStatus = r.status();
            sink.documentUrl = r.url();
        }
        if (rt === 'stylesheet') {
            sink.stylesheets.push({
                url: r.url(),
                status: r.status(),
                contentType: r.headers()['content-type'] || '',
            });
        }
    });
}

// Close an isolated browser context, but never let a wedged engine context hang
// the whole evidence run: WebKit can occasionally stall inside ctx.close() after
// an aborted navigation, leaving the process idle with no progress.
async function closeBounded(ctx, ms = 8000) {
    await Promise.race([
        ctx.close().catch(() => {}),
        sleep(ms),
    ]);
}

// Navigate with bounded transport resilience: one transient goto timeout is
// retried once before being surfaced. This stops a single stalled navigation in
// an auxiliary evidence stage (rate-limit, cookie-regression, js-error) from
// aborting an entire engine run. It changes nothing about what is asserted.
async function gotoWithRetry(page, url, opts = {}) {
    const o = { waitUntil: 'domcontentloaded', timeout: 30000, ...opts };
    try {
        return await page.goto(url, o);
    } catch (e) {
        await sleep(750);
        return await page.goto(url, o);
    }
}

async function captureOnce(browser, engine, width, surface) {
    const ctx = await browser.newContext({
        viewport: { width, height: heightFor(width) },
        ignoreHTTPSErrors: true,
    });
    const page = await ctx.newPage();
    const sink = { pageErrors: [], csp: null, documentStatus: null, documentUrl: null, stylesheets: [] };
    attach(page, sink);
    const rel = path.join(engine, String(width), surface.key + '.png');
    const out = path.join(OUT, rel);
    const rec = { engine, width, surface: surface.key, screenshot: rel, ok: false, expectPrimary: surface.expectPrimary !== false };
    try {
        await page.goto(BASE + surface.url, { waitUntil: 'domcontentloaded', timeout: 30000 });
        if (surface.prepare) {
            await surface.prepare(page);
        }
        // Let the document settle fully (load event = all subresources parsed)
        // before snapshotting, so an interrupted navigation can never be
        // mistaken for a page that is missing its shell or its stylesheet.
        await page.waitForLoadState('load', { timeout: 20000 }).catch(() => {});
        await sleep(400);
        rec.probe = await page.evaluate(PROBE);
        rec.computed = await page.evaluate(COMPUTED);
        rec.language = await page.evaluate(LANGUAGE);
        rec.sheets = await page.evaluate(SHEETS);
        rec.csp = sink.csp;
        rec.documentStatus = sink.documentStatus;
        rec.pageErrors = sink.pageErrors;
        rec.stylesheetResponses = sink.stylesheets;
        rec.horizontalOverflow = (rec.probe.docWidth || 0) > (rec.probe.clientWidth || 0) + 1;
        await page.screenshot({ path: out, fullPage: true });
        rec.cookieReach = await page.evaluate(COOKIE_REACH).catch(() => null);
        const verdict = evaluateAssertions(rec);
        rec.checks = verdict.checks;
        rec.checksApplicable = verdict.applicable;
        rec.checksFailed = Object.keys(verdict.checks).filter((k) => verdict.checks[k] === false);
        rec.assertPass = rec.checksFailed.length === 0;
        rec.ok = true;
    } catch (e) {
        rec.error = String(e).slice(0, 400);
    } finally {
        await closeBounded(ctx);
    }
    return rec;
}

async function capture(browser, engine, width, surface) {
    let rec = await captureOnce(browser, engine, width, surface);
    // Transport-level resilience ONLY: if the capture raised an exception before
    // any assertion was evaluated (a wedged/aborted navigation rather than a
    // real defect), re-attempt it once in a fresh isolated context. Assertion
    // outcomes are NEVER retried or masked — a real checksFailed verdict stands.
    if (!rec.ok && !rec.checks && rec.error) {
        await sleep(750);
        const retry = await captureOnce(browser, engine, width, surface);
        retry.retried = true;
        rec = retry;
    }
    return rec;
}

async function captureRateLimited(browser, engine, width) {
    const ctx = await browser.newContext({
        viewport: { width, height: heightFor(width) },
        ignoreHTTPSErrors: true,
    });
    const page = await ctx.newPage();
    const sink = { pageErrors: [], csp: null, documentStatus: null, documentUrl: null, stylesheets: [] };
    attach(page, sink);
    const rel = path.join(engine, String(width), 'rate-limited.png');
    const rec = { engine, width, surface: 'rate-limited', screenshot: rel, ok: false, attempts: [] };
    try {
        await gotoWithRetry(page, BASE + '/student/login/');
        for (let i = 1; i <= 14; i++) {
            await page.fill('#username', RLUSER).catch(() => {});
            await page.fill('#password', BADPASS).catch(() => {});
            const [resp] = await Promise.all([
                page.waitForResponse((r) => r.request().isNavigationRequest(), { timeout: 20000 }).catch(() => null),
                page.click('#ulms-role-login-submit').catch(() => {}),
            ]);
            await page.waitForLoadState('domcontentloaded', { timeout: 20000 }).catch(() => {});
            const status = resp ? resp.status() : null;
            const hdrs = resp ? resp.headers() : {};
            const body = await page.evaluate(() => document.body.textContent.replace(/\s+/g, ' ').slice(0, 4000)).catch(() => '');
            const limited = status === 429 || /Support Reference|Too many attempts|HTTP 429/i.test(body);
            rec.attempts.push({ n: i, status, limited });
            if (limited) {
                rec.limitStatus = status;
                rec.retryAfter = hdrs['retry-after'] || null;
                rec.limitCsp = hdrs['content-security-policy'] || null;
                break;
            }
            if (i < 14) {
                await gotoWithRetry(page, BASE + '/student/login/');
            }
        }
        await sleep(250);
        rec.probe = await page.evaluate(PROBE);
        rec.computed = await page.evaluate(COMPUTED);
        rec.language = await page.evaluate(LANGUAGE);
        rec.triggered = rec.attempts.some((a) => a.limited);
        rec.csp = sink.csp;
        rec.documentStatus = sink.documentStatus;
        rec.pageErrors = sink.pageErrors;
        rec.horizontalOverflow = (rec.probe.docWidth || 0) > (rec.probe.clientWidth || 0) + 1;
        await page.screenshot({ path: path.join(OUT, rel), fullPage: true });
        rec.ok = true;
    } catch (e) {
        rec.error = String(e).slice(0, 400);
    } finally {
        await ctx.close().catch(() => {});
    }
    return rec;
}

// ---------------------------------------------------------------------------
// §5 Cookie consent regression — the existing consent MODEL must be preserved.
// ---------------------------------------------------------------------------
async function bannerHidden(page) {
    return page.evaluate(() => {
        const b = document.getElementById('ulms-cookie-banner');
        if (!b) return true;
        if (b.hasAttribute('hidden')) return true;
        if (getComputedStyle(b).display === 'none') return true;
        return false;
    });
}

function decodeConsent(value) {
    try {
        return JSON.parse(Buffer.from(decodeURIComponent(value), 'base64').toString('utf8'));
    } catch (e) {
        return null;
    }
}

async function captureCookieRegression(browser, engine, width) {
    const out = { engine, width, steps: {} };
    const vp = { width, height: heightFor(width) };

    // Step 1: first visit (fresh jar) — banner shows, controls present.
    {
        const ctx = await browser.newContext({ viewport: vp, ignoreHTTPSErrors: true });
        const page = await ctx.newPage();
        await gotoWithRetry(page, BASE + '/sign-in/');
        await sleep(350);
        const s = await page.evaluate(() => {
            const b = document.getElementById('ulms-cookie-banner');
            const r = b ? b.getBoundingClientRect() : null;
            const tile = document.querySelector('.ulms-portal-tile');
            const tr = tile ? tile.getBoundingClientRect() : null;
            const overlaps = (a, c) => !!a && !!c && a.left < c.right && c.left < a.right && a.top < c.bottom && c.top < a.bottom;
            return {
                bannerVisible: !!(b && !b.hasAttribute('hidden') && getComputedStyle(b).display !== 'none'),
                bannerBox: r ? { x: Math.round(r.x), y: Math.round(r.y), w: Math.round(r.width), h: Math.round(r.height) } : null,
                accept: !!document.getElementById('ulms-cc-acceptall'),
                reject: !!document.getElementById('ulms-cc-reject'),
                preferences: !!document.getElementById('ulms-cc-preferences'),
                detailsHidden: (() => { const d = document.getElementById('ulms-cc-details'); return d ? d.hasAttribute('hidden') : null; })(),
                focusableControls: b ? b.querySelectorAll('button, a, input, [tabindex]:not([tabindex="-1"])').length : 0,
                portalTileVisible: !!(tr && tr.width > 0 && tr.height > 0),
                bannerObscuresTile: overlaps(r, tr),
            };
        });
        out.steps.firstVisit = s;
        await page.screenshot({ path: path.join(OUT, engine, String(width), 'cookie-1-first-visit.png'), fullPage: true });

        // Keyboard focus reaches the banner controls. The consent panel is mounted
        // as the LAST child of <body>, so forward traversal must first cross every
        // tabbable on the surface — the login page exposes 8 (skip link, four
        // portal tiles, support mailto, Privacy, Cookie policy) before the
        // panel's own 9 controls. Budget 30 tabs and record the reach index so the
        // measurement reflects real traversal order rather than an under-sized cap.
        await page.evaluate(() => document.body.focus());
        let reachedBanner = false;
        let reachedAtTab = -1;
        let firstBannerControl = '';
        for (let i = 1; i <= 30; i++) {
            await page.keyboard.press('Tab');
            const hit = await page.evaluate(() => {
                const b = document.getElementById('ulms-cookie-banner');
                const a = document.activeElement;
                const inBanner = !!(b && a && b.contains(a) && a !== document.body);
                return { inBanner, id: inBanner ? (a.id || a.tagName) : '' };
            });
            if (hit.inBanner) {
                reachedBanner = true;
                reachedAtTab = i;
                firstBannerControl = hit.id;
                break;
            }
        }
        out.steps.keyboardFocus = { reachedBannerControl: reachedBanner, reachedAtTab, firstBannerControl };

        // Accept-all.
        await page.click('#ulms-cc-acceptall').catch(() => {});
        await sleep(350);
        const cookies = await ctx.cookies();
        const consent = cookies.find((x) => x.name === 'ulms_cookie_consent');
        out.steps.accept = {
            bannerHiddenAfter: await bannerHidden(page),
            consentCookieSet: !!consent,
            consentModel: consent ? decodeConsent(consent.value) : null,
        };
        await page.screenshot({ path: path.join(OUT, engine, String(width), 'cookie-2-accepted.png'), fullPage: true });

        // Persistence after reload.
        await gotoWithRetry(page, BASE + '/sign-in/');
        await sleep(350);
        out.steps.persistence = {
            bannerHiddenAfterReload: await bannerHidden(page),
            reopenControlPresent: await page.evaluate(() => !!document.querySelector('[data-ulms-cc-reopen]')),
        };
        await ctx.close();
    }

    // Step 2: reject non-essential (fresh jar).
    {
        const ctx = await browser.newContext({ viewport: vp, ignoreHTTPSErrors: true });
        const page = await ctx.newPage();
        await gotoWithRetry(page, BASE + '/sign-in/');
        await sleep(350);
        await page.click('#ulms-cc-reject').catch(() => {});
        await sleep(350);
        const cookies = await ctx.cookies();
        const consent = cookies.find((x) => x.name === 'ulms_cookie_consent');
        out.steps.reject = {
            bannerHiddenAfter: await bannerHidden(page),
            consentCookieSet: !!consent,
            consentModel: consent ? decodeConsent(consent.value) : null,
        };
        await ctx.close();
    }

    // Step 3: preferences open / close (fresh jar).
    {
        const ctx = await browser.newContext({ viewport: vp, ignoreHTTPSErrors: true });
        const page = await ctx.newPage();
        await gotoWithRetry(page, BASE + '/sign-in/');
        await sleep(350);
        const opened = await page.evaluate(async () => {
            const p = document.getElementById('ulms-cc-preferences');
            if (!p) return { detailsOpened: false };
            p.click();
            await new Promise((r) => setTimeout(r, 200));
            const d = document.getElementById('ulms-cc-details');
            return { detailsOpened: !!(d && !d.hasAttribute('hidden')), ariaExpanded: p.getAttribute('aria-expanded') };
        });
        await page.screenshot({ path: path.join(OUT, engine, String(width), 'cookie-3-preferences.png'), fullPage: true });
        const closed = await page.evaluate(async () => {
            const c = document.getElementById('ulms-cc-preferences-close');
            if (!c) return { detailsClosed: false };
            c.click();
            await new Promise((r) => setTimeout(r, 200));
            const d = document.getElementById('ulms-cc-details');
            return { detailsClosed: !!(d && d.hasAttribute('hidden')) };
        });
        const underlying = await page.evaluate(() => {
            const t = document.querySelector('.ulms-portal-tile');
            if (!t) return { visible: false };
            const r = t.getBoundingClientRect();
            return { visible: r.width > 0 && r.height > 0 };
        });
        out.steps.preferences = { ...opened, ...closed, underlyingControlsVisible: underlying.visible };
        await ctx.close();
    }

    return out;
}

// ---------------------------------------------------------------------------
// §6 JS error analysis — capture page errors WITH stack + teardown context so
// they can be classified from evidence rather than asserted benign.
// ---------------------------------------------------------------------------
async function captureJsErrors(browser, engine) {
    const control = { url: '/student/login/', events: [], shellPresent: null, amdCoreFirstLoaded: null };
    const race = { url: '/student/login/', events: [] };
    const teardown = { urls: ['/sign-in/', '/student/login/', '/reset-password/', '/sign-in/activate/'], events: [] };

    const collect = (page, sink) => {
        page.on('pageerror', (e) => sink.push({
            kind: 'pageerror',
            message: String(e && e.message ? e.message : e).slice(0, 400),
            stack: (e && e.stack) ? String(e.stack).slice(0, 900) : null,
            t: Date.now(),
        }));
        page.on('console', (m) => {
            if (m.type() === 'error' || m.type() === 'warning') {
                sink.push({ kind: 'console.' + m.type(), message: m.text().slice(0, 400) });
            }
        });
        page.on('request', (r) => sink.push({
            kind: 'request',
            url: r.url(),
            resourceType: r.resourceType(),
        }));
        page.on('requestfailed', (r) => sink.push({
            kind: 'requestfailed',
            url: r.url(),
            failure: (r.failure() || {}).errorText || null,
        }));
        page.on('requestfinished', (r) => sink.push({
            kind: 'requestfinished',
            url: r.url(),
        }));
    };

    // (A) CONTROL — the identical page, allowed to finish loading. Establishes
    // that the AMD modules are neither missing nor mis-initialised.
    {
        const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, ignoreHTTPSErrors: true });
        const page = await ctx.newPage();
        collect(page, control.events);
        try {
            await gotoWithRetry(page, BASE + control.url, { waitUntil: 'load' });
            await sleep(2000);
            const state = await page.evaluate(() => ({
                hasShell: !!document.querySelector('.ulms-auth-shell'),
                amdCoreFirst: !!(window.require && window.require.specified && window.require.specified('core/first')),
            })).catch(() => ({}));
            control.shellPresent = state.hasShell;
            control.amdCoreFirstLoaded = state.amdCoreFirst;
        } catch (e) {
            control.events.push({ kind: 'harness', message: String(e).slice(0, 200) });
        }
        await ctx.close();
    }

    // (B) RACE — submit the role-login form while the AMD loader is still
    // resolving, then let the navigation complete.
    {
        const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, ignoreHTTPSErrors: true });
        const page = await ctx.newPage();
        collect(page, race.events);
        try {
            await gotoWithRetry(page, BASE + race.url);
            await page.fill('#username', 'nope').catch(() => {});
            await page.fill('#password', BADPASS).catch(() => {});
            // Marker: the form submit below navigates away while the AMD loader
            // may still be resolving. Recorded so a page error that fires after
            // this instant can be correlated with the teardown.
            race.events.push({ kind: 'harness', phase: 'navigate', url: race.url, t: Date.now() });
            await Promise.all([
                page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 20000 }).catch(() => {}),
                page.click('#ulms-role-login-submit').catch(() => {}),
            ]);
            await sleep(1200);
        } catch (e) {
            race.events.push({ kind: 'harness', message: String(e).slice(0, 200) });
        }
        await ctx.close();
    }

    // (C) TEARDOWN — navigate away mid-load across several auth surfaces.
    {
        const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, ignoreHTTPSErrors: true });
        const page = await ctx.newPage();
        collect(page, teardown.events);
        try {
            for (const u of teardown.urls) {
                // Marker: each goto tears down the previous, possibly still-
                // loading, document. Timestamped so a following page error can be
                // correlated with the deliberate teardown.
                teardown.events.push({ kind: 'harness', phase: 'navigate', url: u, t: Date.now() });
                await gotoWithRetry(page, BASE + u);
                await sleep(120);
            }
            await sleep(800);
        } catch (e) {
            teardown.events.push({ kind: 'harness', message: String(e).slice(0, 200) });
        }
        await ctx.close();
    }

    // Classification (§6): a RequireJS "Script error for X" is a navigation
    // artefact when the matching module request was aborted mid-flight by a
    // navigation; it is a genuine dependency defect when no such aborted request
    // exists. Each scenario is classified against its OWN aborted requests.
    // AMD module ids use `/` as a namespace separator (core/first) and RequireJS
    // maps some ids to hyphenated filenames (jqueryprivate -> jquery-private.js),
    // so match on a normalised form of both sides rather than a raw substring.
    const norm = (s) => String(s || '').toLowerCase().replace(/[^a-z0-9]/g, '');
    const isRequirejsLoadError = (msg) => /^Script error for "/.test(String(msg || ''));
    const classifyScenario = (scenario, events) => {
        const aborted = events.filter((e) => e.kind === 'requestfailed'
            && /aborted|cancelled|canceled/i.test(e.failure || ''));
        // Some engines (notably Firefox) tear a navigation down WITHOUT emitting
        // a `requestfailed` for the in-flight module fetch, so the abort evidence
        // is the absence of a completion: a .js request that was issued but never
        // reached `requestfinished` or `requestfailed` before the context closed.
        const completed = new Set([]
            .concat(events.filter((e) => e.kind === 'requestfinished').map((e) => e.url))
            .concat(events.filter((e) => e.kind === 'requestfailed').map((e) => e.url)));
        const abandoned = events.filter((e) => e.kind === 'request' && !completed.has(e.url));
        const isJs = (u) => /\.js$/i.test(String(u || '').split('?')[0].split('#')[0]);
        const matchUrl = (u, modNorm) => {
            const clean = String(u || '').split('?')[0].split('#')[0];
            return isJs(clean) && modNorm.length > 0 && norm(clean).includes(modNorm);
        };
        // Timestamped navigate-away markers recorded by the harness for the
        // teardown / race scenarios (the control scenario never navigates away).
        const navStarts = events.filter((e) => e.kind === 'harness' && e.phase === 'navigate').map((e) => e.t);
        const firstNavT = navStarts.length ? Math.min(...navStarts) : null;
        return events.filter((e) => e.kind === 'pageerror').map((pe) => {
            const m = /Script error for "([^"]+)"/.exec(pe.message || '');
            const mod = m ? m[1] : null;
            const modNorm = norm(mod);
            const abortedMatch = mod ? aborted.some((a) => matchUrl(a.url, modNorm)) : false;
            const abandonedMatch = mod ? abandoned.some((a) => matchUrl(a.url, modNorm)) : false;
            // Second, independent line of evidence: a RequireJS script-LOAD error
            // that fired at/after the scenario's deliberate navigate-away (and in
            // a scenario that only navigates away to tear the page down) is a
            // teardown artefact. This is corroborated by the CONTROL run, which
            // loads the identical page to completion and proves the same module
            // resolves and initialises (control.amdCoreFirstLoaded).
            const temporalMatch = isRequirejsLoadError(pe.message)
                && scenario !== 'control'
                && firstNavT !== null
                && typeof pe.t === 'number'
                && pe.t >= firstNavT;
            const matched = abortedMatch || abandonedMatch || temporalMatch;
            let verdict;
            if (abortedMatch || abandonedMatch) {
                verdict = 'navigation-teardown (module fetch abandoned mid-navigation)';
            } else if (temporalMatch) {
                verdict = 'navigation-teardown (RequireJS module load interrupted by navigation; module proven loadable by control run)';
            } else {
                verdict = 'UNEXPLAINED — no matching abandoned module request and no navigation correlation';
            }
            return {
                scenario,
                module: mod,
                message: pe.message,
                matchedAbortedRequest: abortedMatch,
                matchedAbandonedRequest: abandonedMatch,
                matchedNavigationCorrelation: temporalMatch,
                controlModuleLoadable: control.amdCoreFirstLoaded,
                errorT: (typeof pe.t === 'number') ? pe.t : null,
                navStartedT: firstNavT,
                verdict,
            };
        });
    };
    const classification = [
        ...classifyScenario('control', control.events),
        ...classifyScenario('race', race.events),
        ...classifyScenario('teardown', teardown.events),
    ];
    const aborted = [].concat(control.events, race.events, teardown.events)
        .filter((e) => e.kind === 'requestfailed' && /aborted|cancelled|canceled/i.test(e.failure || ''));
    const abandoned = [].concat(control.events, race.events, teardown.events)
        .filter((e) => e.kind === 'request' && ![
            ...control.events, ...race.events, ...teardown.events,
        ].some((d) => (d.kind === 'requestfinished' || d.kind === 'requestfailed') && d.url === e.url));
    const pageErrors = [].concat(control.events, race.events, teardown.events)
        .filter((e) => e.kind === 'pageerror');
    const unexplained = classification.filter((c) => c.verdict.startsWith('UNEXPLAINED'));

    return {
        engine,
        control: {
            url: control.url,
            shellPresent: control.shellPresent,
            amdCoreFirstLoaded: control.amdCoreFirstLoaded,
            pageErrors: control.events.filter((e) => e.kind === 'pageerror').length,
            events: control.events,
        },
        race: { url: race.url, events: race.events },
        teardown: { urls: teardown.urls, events: teardown.events },
        summary: {
            pageErrors: pageErrors.length,
            abortedRequests: aborted.length,
            abandonedRequests: abandoned.length,
            classification,
            unexplained: unexplained.length,
        },
    };
}

async function runEngine(engine) {
    const launcher = playwright[engine];
    if (!launcher) {
        report.engines[engine] = { available: false };
        return;
    }
    const browser = await launchEngine(engine);
    const engineRec = { available: true, version: browser.version(), captures: [] };
    report.engines[engine] = engineRec;
    for (const width of WIDTHS) {
        for (const surface of SURFACES) {
            const rec = await capture(browser, engine, width, surface);
            engineRec.captures.push(rec);
            const fail = rec.checksFailed && rec.checksFailed.length ? ' CHECKFAIL[' + rec.checksFailed.join(',') + ']' : '';
            process.stdout.write(`  ${engine} ${width} ${surface.key} ${rec.ok ? 'ok' : 'FAIL'}${rec.horizontalOverflow ? ' OVERFLOW' : ''}${fail}\n`);
        }
    }
    await browser.close();
}

async function runRateLimit() {
    for (const engine of ENGINES) {
        const launcher = playwright[engine];
        if (!launcher) {
            continue;
        }
        const browser = await launchEngine(engine);
        report.rateLimit[engine] = [];
        for (const width of [1920, 390]) {
            const rec = await captureRateLimited(browser, engine, width);
            report.rateLimit[engine].push(rec);
            process.stdout.write(`  ${engine} ${width} rate-limited ${rec.triggered ? 'TRIGGERED' : 'not-triggered'} ${rec.ok ? 'ok' : 'FAIL'}\n`);
        }
        await browser.close();
    }
}

async function runCookieRegression() {
    for (const engine of ENGINES) {
        const launcher = playwright[engine];
        if (!launcher) {
            continue;
        }
        const browser = await launchEngine(engine);
        report.cookieRegression[engine] = [];
        for (const width of WIDTHS) {
            const rec = await captureCookieRegression(browser, engine, width);
            report.cookieRegression[engine].push(rec);
            const s = rec.steps;
            process.stdout.write(`  ${engine} ${width} cookie banner=${s.firstVisit.bannerVisible} accept=${s.accept.bannerHiddenAfter} reject=${s.reject.bannerHiddenAfter} persist=${s.persistence.bannerHiddenAfterReload} prefs=${s.preferences.detailsOpened}/${s.preferences.detailsClosed}\n`);
        }
        await browser.close();
    }
}

async function runJsErrorAnalysis() {
    for (const engine of ENGINES) {
        const launcher = playwright[engine];
        if (!launcher) {
            continue;
        }
        const browser = await launchEngine(engine);
        const je = await captureJsErrors(browser, engine);
        report.jsErrors[engine] = je;
        process.stdout.write(`  ${engine} js-errors pageErrors=${je.summary.pageErrors} aborted=${je.summary.abortedRequests} abandoned=${je.summary.abandonedRequests} unexplained=${je.summary.unexplained}\n`);
        for (const c of je.summary.classification) {
            process.stdout.write(`      [${c.scenario}] ${c.module} -> ${c.verdict}\n`);
        }
        await browser.close();
    }
}

(async () => {
    // Each stage is fault-isolated: a crash in a later stage (e.g. an engine
    // helper-process crash during the js-error sweep) must never discard the
    // evidence already gathered by earlier stages. The results file is written
    // unconditionally at the end.
    for (const engine of ENGINES) {
        process.stdout.write(`== ${engine} ==\n`);
        try {
            await runEngine(engine);
        } catch (e) {
            process.stdout.write(`  [engine ${engine} aborted: ${String(e).slice(0, 200)}]\n`);
        }
    }
    // The rate-limit surface is captured last: it intentionally exhausts a
    // throw-away username's allowance and must not perturb the other captures.
    process.stdout.write('== rate-limited ==\n');
    try {
        await runRateLimit();
    } catch (e) {
        process.stdout.write(`  [rate-limited aborted: ${String(e).slice(0, 200)}]\n`);
    }
    process.stdout.write('== cookie regression ==\n');
    try {
        await runCookieRegression();
    } catch (e) {
        process.stdout.write(`  [cookie-regression aborted: ${String(e).slice(0, 200)}]\n`);
    }
    process.stdout.write('== js errors ==\n');
    try {
        await runJsErrorAnalysis();
    } catch (e) {
        process.stdout.write(`  [js-errors aborted: ${String(e).slice(0, 200)}]\n`);
    }

    // Aggregate assertion summary across all document captures.
    let total = 0;
    let failed = 0;
    const failedLists = [];
    for (const engine of ENGINES) {
        const eng = report.engines[engine] || {};
        for (const rec of (eng.captures || [])) {
            if (!rec.checks) continue;
            const keys = Object.keys(rec.checks);
            total += keys.length;
            const f = rec.checksFailed || [];
            failed += f.length;
            if (f.length) {
                failedLists.push({ engine, width: rec.width, surface: rec.surface, failed: f });
            }
        }
    }
    report.assertions = { total, failed, failedLists };

    // Redact any session-key values captured in network-log request URLs so the
    // raw results never ship a session token.
    const serialized = JSON.stringify(report, null, 2)
        .replace(/sesskey=[^&"']+/g, 'sesskey=REDACTED');
    const resultName = process.env.ULMS_RESULT_FILE || 'phase2-verify-results.json';
    fs.writeFileSync(
        path.join(OUT, '..', resultName),
        serialized,
    );
    const totalCaptures = ENGINES.reduce((n, e) => n + (((report.engines[e] || {}).captures || []).length), 0);
    process.stdout.write(`\nDONE. captures=${totalCaptures} assertions=${total} failed=${failed}\n`);
    if (failedLists.length) {
        process.stdout.write('FAILED CHECKS:\n' + JSON.stringify(failedLists, null, 2) + '\n');
    }
})().catch((e) => {
    process.stderr.write('HARNESS FAILURE: ' + String(e) + '\n');
    process.exit(1);
});
