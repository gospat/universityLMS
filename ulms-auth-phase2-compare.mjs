// BELLSTECH LMS Authentication Phase 2 — CORRECTED side-by-side comparison boards.
//
// Pairs the LIVE Option D implementation (rendered Moodle pages captured by
// ulms-auth-phase2-verify.mjs) against the APPROVED design basis:
//   * Option A — the accepted split-screen shell base
//   * Option C — the portal-grid source for the unified sign-in
//
// Option D ("BELLSTECH Institutional Hybrid") is the approved composition and
// has no standalone prototype render, so the boards show the live implementation
// beside the prototype(s) it was approved from, annotated accordingly.
//
// Usage: node ulms-auth-phase2-compare.mjs
import fs from 'node:fs';
import path from 'node:path';
import puppeteer from 'puppeteer';

const ROOT = process.cwd();
const P2 = path.join(ROOT, 'ui-modernization-evidence', 'auth-phase-2');
const SHOTS = path.join(P2, 'screenshots', 'chromium');
const REVIEW = path.join(ROOT, 'ui-modernization-evidence', 'auth-design-review');
const CMP = path.join(P2, 'comparisons');
fs.mkdirSync(CMP, { recursive: true });

const CHROME = '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';

// live surface -> prototype page (same set of six mandated surfaces)
const MAP = [
    ['sign-in', 'unified-signin', 'Unified sign-in / portal selection'],
    ['student-login', 'student-login', 'Student portal login'],
    ['lecturer-login', 'lecturer-login', 'Lecturer portal login'],
    ['management-login', 'admin-login', 'Administrator portal login'],
    ['super-admin-login', 'superadmin-login', 'Super-administrator portal login'],
    ['password-reset', 'password-recovery', 'Password recovery / reset request'],
];
const VIEWS = [['desktop', 1440, '1440'], ['mobile', 390, '390']];

const browser = await puppeteer.launch({
    executablePath: CHROME, headless: 'new',
    args: ['--no-sandbox', '--disable-dev-shm-usage', '--hide-scrollbars', '--font-render-hinting=none'],
});
const ver = await browser.version();

const board = (label, cols, viewport) => `<!DOCTYPE html><html><head><meta charset="utf-8"><style>
  *{box-sizing:border-box}body{margin:0;background:#eef1f5;font-family:-apple-system,'Segoe UI',Roboto,Arial,sans-serif;color:#172b40}
  header{background:#123b60;color:#fff;padding:16px 24px}
  header h1{margin:0;font-size:16px;font-weight:700}
  header p{margin:4px 0 0;font-size:12px;color:#b9cee3}
  .grid{display:grid;grid-template-columns:repeat(${cols.length},1fr);gap:14px;padding:20px 24px}
  figure{margin:0;background:#fff;border:1px solid #dce3eb;border-radius:10px;overflow:hidden}
  figcaption{display:flex;flex-direction:column;gap:2px;padding:9px 11px;border-bottom:1px solid #e6ebf1}
  .tag{font-size:12px;font-weight:700}.ref .tag{color:#64748b}.live .tag{color:#0f4c81}
  figcaption small{font-size:10.5px;color:#64748b}
  .shot{background:#f7f9fb}
  .shot img{display:block;width:100%;height:auto}
</style></head><body>
<header><h1>${label} — ${viewport} · Live Option D implementation vs approved design basis</h1>
<p>Chromium ${ver} · left: approved reference (Option A shell base${cols.length > 2 ? ' + Option C portal grid' : ''}); right: LIVE rendered Moodle page on branch feature/ulms-auth-experience-redesign</p></header>
<div class="grid">${cols.join('')}</div></body></html>`;

const mkcol = (title, sub, href, cls) => `
  <figure class="col ${cls}">
    <figcaption><span class="tag">${title}</span><small>${sub}</small></figcaption>
    <div class="shot"><img src="${href}" alt="${title}"></div>
  </figure>`;

const rows = [];
for (const [surface, proto, label] of MAP) {
    for (const [vp, w, wdir] of VIEWS) {
        const liveRel = `../screenshots/chromium/${wdir}/${surface}.png`;
        if (!fs.existsSync(path.join(SHOTS, wdir, `${surface}.png`))) {
            console.log('SKIP missing live', surface, wdir); continue;
        }
        const aRel = `../../auth-design-review/02-option-a-split-screen/${proto}-${vp}.png`;
        const cRel = `../../auth-design-review/04-option-c-contemporary/${proto}-${vp}.png`;
        const cols = [mkcol('Approved reference — Option A', 'accepted split-screen shell base', aRel, 'ref')];
        if (surface === 'sign-in' && fs.existsSync(path.join(REVIEW, '04-option-c-contemporary', `${proto}-${vp}.png`))) {
            cols.push(mkcol('Approved reference — Option C', 'portal-grid source for Option D', cRel, 'ref'));
        }
        cols.push(mkcol('LIVE implementation — Option D', 'rendered Moodle page (actual implemented design)', liveRel, 'live'));

        const html = board(label, cols, `${vp} ${w}px`);
        const tmp = path.join(CMP, `_board-${surface}-${vp}.html`);
        fs.writeFileSync(tmp, html);
        const ctx = await browser.createBrowserContext();
        const p = await ctx.newPage();
        await p.setViewport({ width: cols.length > 2 ? 2000 : 1500, height: 1000, deviceScaleFactor: 1 });
        await p.goto('file://' + tmp, { waitUntil: 'networkidle0' });
        await new Promise((r) => setTimeout(r, 200));
        const out = `compare-${surface}-${vp}.png`;
        await p.screenshot({ path: path.join(CMP, out), fullPage: true });
        await ctx.close();
        fs.unlinkSync(tmp);
        rows.push({ surface, label, viewport: vp, width: w, file: `comparisons/${out}` });
        console.log('[OK]', out);
    }
}
await browser.close();
fs.writeFileSync(path.join(CMP, 'comparisons.json'), JSON.stringify({ generated: new Date().toISOString(), browser: ver, boards: rows }, null, 2));
console.log('BOARDS', rows.length);
