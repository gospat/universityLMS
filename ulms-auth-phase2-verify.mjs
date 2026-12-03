// ULMS Authentication Experience Modernization — Phase 2 (§10) evidence harness.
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
// (own cookie jar). No real credentials, session tokens or personal data are
// recorded. The probe reads only non-sensitive DOM metadata. The
// invalid-credential and rate-limit surfaces deliberately use throw-away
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
const ENGINES = ['chromium', 'firefox', 'webkit'];
// The bundled Firefox revision for this Playwright build may not be present in
// the local cache; when the default launch fails, fall back to an installed
// Playwright Firefox build on the same host.
const FIREFOX_EXE = process.env.ULMS_FIREFOX_EXE
    || '/Users/gloriousanjorin-adeboye/Library/Caches/ms-playwright/firefox-1572/firefox/Nightly.app/Contents/MacOS/firefox';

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
    { key: 'activation', url: '/sign-in/activate/' },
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
    notes: [],
};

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

function attach(page, sink) {
    page.on('pageerror', (e) => sink.pageErrors.push(String(e).slice(0, 300)));
    page.on('response', (r) => {
        if (r.request().resourceType() === 'document' && !sink.csp) {
            sink.csp = r.headers()['content-security-policy'] || null;
            sink.documentStatus = r.status();
            sink.documentUrl = r.url();
        }
    });
}

async function capture(browser, engine, width, surface) {
    const ctx = await browser.newContext({
        viewport: { width, height: heightFor(width) },
        ignoreHTTPSErrors: true,
    });
    const page = await ctx.newPage();
    const sink = { pageErrors: [], csp: null, documentStatus: null, documentUrl: null };
    attach(page, sink);
    const rel = path.join(engine, String(width), surface.key + '.png');
    const out = path.join(OUT, rel);
    const rec = { engine, width, surface: surface.key, screenshot: rel, ok: false };
    try {
        await page.goto(BASE + surface.url, { waitUntil: 'domcontentloaded', timeout: 30000 });
        if (surface.prepare) {
            await surface.prepare(page);
        }
        await sleep(250);
        rec.probe = await page.evaluate(PROBE);
        rec.csp = sink.csp;
        rec.documentStatus = sink.documentStatus;
        rec.pageErrors = sink.pageErrors;
        rec.horizontalOverflow = (rec.probe.docWidth || 0) > (rec.probe.clientWidth || 0) + 1;
        await page.screenshot({ path: out, fullPage: true });
        rec.ok = true;
    } catch (e) {
        rec.error = String(e).slice(0, 400);
    } finally {
        await ctx.close().catch(() => {});
    }
    return rec;
}

async function captureRateLimited(browser, engine, width) {
    const ctx = await browser.newContext({
        viewport: { width, height: heightFor(width) },
        ignoreHTTPSErrors: true,
    });
    const page = await ctx.newPage();
    const sink = { pageErrors: [], csp: null, documentStatus: null, documentUrl: null };
    attach(page, sink);
    const rel = path.join(engine, String(width), 'rate-limited.png');
    const rec = { engine, width, surface: 'rate-limited', screenshot: rel, ok: false, attempts: [] };
    try {
        await page.goto(BASE + '/student/login/', { waitUntil: 'domcontentloaded', timeout: 30000 });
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
                await page.goto(BASE + '/student/login/', { waitUntil: 'domcontentloaded', timeout: 30000 });
            }
        }
        await sleep(250);
        rec.probe = await page.evaluate(PROBE);
        rec.triggered = rec.attempts.some((a) => a.limited);
        rec.csp = sink.csp;
        rec.documentStatus = sink.documentStatus;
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
            process.stdout.write(`  ${engine} ${width} ${surface.key} ${rec.ok ? 'ok' : 'FAIL'}${rec.horizontalOverflow ? ' OVERFLOW' : ''}\n`);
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

(async () => {
    for (const engine of ENGINES) {
        process.stdout.write(`== ${engine} ==\n`);
        await runEngine(engine);
    }
    // The rate-limit surface is captured last: it intentionally exhausts a
    // throw-away username's allowance and must not perturb the other captures.
    process.stdout.write('== rate-limited ==\n');
    await runRateLimit();
    fs.writeFileSync(
        path.join(OUT, '..', 'phase2-verify-results.json'),
        JSON.stringify(report, null, 2),
    );
    const total = ENGINES.reduce((n, e) => n + ((report.engines[e].captures || []).length), 0);
    process.stdout.write(`\nDONE. captures=${total} rateLimit=${JSON.stringify(Object.fromEntries(ENGINES.map((e) => [e, (report.rateLimit[e] || []).map((r) => r.triggered)])))}\n`);
})().catch((e) => {
    process.stderr.write('HARNESS FAILURE: ' + String(e) + '\n');
    process.exit(1);
});
