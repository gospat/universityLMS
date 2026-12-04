// ULMS Authentication Phase 2 — keyboard-focus traversal diagnostic (corrective pass).
//
// Purpose: establish a REPRODUCIBLE explanation for the per-engine keyboard-focus
// row recorded in cookie-regression.csv. ulms-auth-phase2-verify.mjs records
// `keyboardFocus.reachedBannerControl` per engine; on this host Chromium and
// Firefox reach the consent-panel controls by Tab, while headless WebKit does not.
//
// This probe demonstrates why: it prints the activeElement after each of 14 Tab
// presses on /sign-in/ for Chromium and WebKit. If WebKit reports `BODY` for every
// step, Tab focus traversal is simply not performed by that headless engine build
// on this host — a browser-engine limitation, not a defect in the consent UI.
//
// Local development tooling only; it records no credentials, tokens or PII.
//
// Usage: ULMS_UI_BASE=https://127.0.0.1:8050 node ulms-auth-phase2-kbprobe.mjs
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const PW = process.env.ULMS_PW_PATH
    || '/Users/gloriousanjorin-adeboye/.npm/_npx/e41f203b7505f1fb/node_modules/playwright';
const playwright = require(PW);
const BASE = process.env.ULMS_UI_BASE || 'https://127.0.0.1:8050';

const seq = [];
for (const engine of ['chromium', 'webkit']) {
    const browser = await playwright[engine].launch({ headless: true });
    const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, ignoreHTTPSErrors: true });
    const page = await ctx.newPage();
    await page.goto(BASE + '/sign-in/', { waitUntil: 'domcontentloaded', timeout: 30000 });
    await new Promise((r) => setTimeout(r, 400));
    await page.click('body', { position: { x: 5, y: 5 } }).catch(() => {});
    const order = [];
    for (let i = 1; i <= 14; i++) {
        await page.keyboard.press('Tab');
        const el = await page.evaluate(() => {
            const a = document.activeElement;
            if (!a || a === document.body) return { tag: 'BODY', id: '' };
            return { tag: a.tagName, id: a.id || '', cls: (a.className || '').toString().slice(0, 30) };
        });
        order.push(`${i}:${el.tag}${el.id ? '#' + el.id : (el.cls ? '.' + el.cls : '')}`);
    }
    seq.push({ engine, version: browser.version(), order });
    await browser.close();
}
console.log(JSON.stringify(seq, null, 2));
