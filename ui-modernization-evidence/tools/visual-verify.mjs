#!/usr/bin/env node
/**
 * ULMS visual verification tooling (Phase Two / Session 20).
 *
 * Single entrypoint. Subcommand is process.argv[2]:
 *   capture    - login per role, dismiss consent once, screenshot every route
 *                (viewport desktop+mobile and full-page desktop+mobile).
 *   cookie     - anonymous + authenticated consent-panel states at 3 sizes.
 *   responsive - per-route overflow / layout measurements at 7 widths.
 *   dup        - sha256 of every PNG and duplicate grouping + reconciliation.
 *
 * Run from the repository root so `import puppeteer from 'puppeteer'` resolves
 * the repo's own node_modules. No dependencies are added to package.json.
 *
 * Captures use SYNTHETIC accounts/seeded demo data only.
 */
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { execSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import puppeteer from 'puppeteer';

const __filename = fileURLToPath(import.meta.url);
const TOOLS_DIR = path.dirname(__filename);
const EVIDENCE = path.resolve(TOOLS_DIR, '..');
const REPO = path.resolve(EVIDENCE, '..');
const AFTER_V2 = path.join(EVIDENCE, 'after-v2');
const ROWS_STATE = path.join(AFTER_V2, '.manifest-rows.json');

const BASE = process.env.ULMS_UI_BASE || 'http://127.0.0.1:8000';
const CHROME = process.env.ULMS_UI_CHROME
  || '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';

const COMMIT = (() => {
  try {
    return execSync('git rev-parse HEAD', { cwd: REPO }).toString().trim();
  } catch {
    return 'unknown';
  }
})();

const VIEWPORTS = {
  desktop: { width: 1440, height: 900 },
  mobile: { width: 390, height: 844 },
  narrow: { width: 320, height: 568 },
};
const RESPONSIVE_WIDTHS = [1920, 1440, 1280, 1024, 768, 390, 320];

// portal, page-key, path, expected body-class token (role shell)
const ROUTES = {
  student: [
    ['dashboard', '/student/'],
    ['courses', '/student/courses/'],
    ['catalog', '/student/catalog/'],
    ['assignments', '/student/assignments/'],
    ['quizzes', '/student/quizzes/'],
    ['exams', '/student/exams/'],
    ['grades', '/student/grades/'],
    ['progress', '/student/progress/'],
    ['timetable', '/student/timetable/'],
    ['attendance', '/student/attendance/'],
    ['announcements', '/student/announcements/'],
    ['messages', '/student/messages/'],
    ['profile', '/student/profile/'],
  ],
  lecturer: [
    ['dashboard', '/lecturer/'],
    ['courses', '/lecturer/courses/'],
    ['materials', '/lecturer/materials/'],
    ['assignments', '/lecturer/assignments/'],
    ['quizzes', '/lecturer/quizzes/'],
    ['exams', '/lecturer/exams/'],
    ['grades', '/lecturer/grades/'],
    ['students', '/lecturer/students/'],
    ['attendance', '/lecturer/attendance/'],
    ['schedule', '/lecturer/schedule/'],
    ['live', '/lecturer/live/'],
    ['announcements', '/lecturer/announcements/'],
    ['messages', '/lecturer/messages/'],
    ['profile', '/lecturer/profile/'],
  ],
  admin: [
    ['dashboard', '/management/'],
    ['users', '/management/users/'],
    ['users-create', '/management/users/create/'],
    ['users-provisioning', '/management/users/provisioning/'],
    ['users-bulk-upload', '/management/users/bulk-upload/'],
    ['academics', '/management/academics/'],
    ['academics-manage', '/management/academics/manage/?entity=faculties'],
    ['academics-levels', '/management/academics/levels/'],
    ['academics-import', '/management/academics/import/'],
    ['academics-course-mappings', '/management/academics/course-mappings/'],
    ['academics-reports', '/management/academics/reports/'],
    ['academics-schedule', '/management/academics/schedule/'],
    ['academics-attendance-audit', '/management/academics/attendance-audit/'],
    ['academics-lecturer-allocations', '/management/academics/lecturer-allocations/'],
    ['courses', '/management/courses/'],
    ['reports', '/management/reports/'],
    ['audit-logs', '/management/audit-logs/'],
    ['settings', '/management/settings/'],
    ['analytics', '/management/analytics/'],
  ],
  superadmin: [
    ['dashboard', '/super-admin/'],
    ['users', '/super-admin/users/'],
    ['administrators', '/super-admin/administrators/'],
    ['institution', '/super-admin/institution/'],
    ['integrations', '/super-admin/integrations/'],
    ['security', '/super-admin/security/'],
    ['settings', '/super-admin/settings/'],
    ['system', '/super-admin/system/'],
    ['reports', '/super-admin/reports/'],
    ['audit-logs', '/super-admin/audit-logs/'],
  ],
  public: [
    ['landing', '/sign-in/'],
    ['student-login', '/student/login/'],
    ['lecturer-login', '/lecturer/login/'],
    ['admin-login', '/management/login/'],
    ['superadmin-login', '/super-admin/login/'],
    ['password-reset', '/reset-password/'],
    ['activate', '/sign-in/activate/'],
  ],
};

const ROLE_LOGIN = {
  student: '/student/login/',
  lecturer: '/lecturer/login/',
  admin: '/management/login/',
  superadmin: '/super-admin/login/',
};

const ROLE_SHELL = {
  student: 'ulms-student-portal-page',
  lecturer: 'ulms-lecturer-portal-page',
  admin: 'ulms-administrator-portal-page',
  superadmin: 'ulms-superadmin-portal-page',
  public: null,
};

function creds(role) {
  const map = {
    student: ['ULMS_UI_STUDENT_USER', 'ULMS_UI_STUDENT_PASS', 'ui.student'],
    lecturer: ['ULMS_UI_LECTURER_USER', 'ULMS_UI_LECTURER_PASS', 'ui.lecturer'],
    admin: ['ULMS_UI_ADMIN_USER', 'ULMS_UI_ADMIN_PASS', 'ui.admin'],
    superadmin: ['ULMS_UI_SUPERADMIN_USER', 'ULMS_UI_SUPERADMIN_PASS', 'ui.superadmin'],
  };
  const [uk, pk, defUser] = map[role];
  return {
    user: process.env[uk] || defUser,
    pass: process.env[pk] || process.env.ULMS_UI_PASS || 'UlmsUI!2026',
  };
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

function sha256File(file) {
  return crypto.createHash('sha256').update(fs.readFileSync(file)).digest('hex');
}

function ensureDir(dir) {
  fs.mkdirSync(dir, { recursive: true });
}

async function launch() {
  return puppeteer.launch({
    headless: 'new',
    executablePath: CHROME,
    args: ['--no-sandbox', '--disable-dev-shm-usage', '--disable-gpu'],
    defaultViewport: null,
  });
}

async function newContext(browser) {
  if (typeof browser.createBrowserContext === 'function') {
    return browser.createBrowserContext();
  }
  return browser.createIncognitoBrowserContext();
}

function isErrorPage(title, h1) {
  const t = (title || '').toLowerCase();
  const h = (h1 || '').toLowerCase();
  return /page not found — ulms|access denied — ulms|something went wrong — ulms/.test(t)
    || /we couldn't find that page|you don't have permission to access this page|something went wrong on our end/.test(h);
}

async function bannerState(page) {
  return page.evaluate(() => {
    const b = document.getElementById('ulms-cookie-banner');
    if (!b) return { present: false, visible: false, rect: null };
    const cs = getComputedStyle(b);
    const r = b.getBoundingClientRect();
    const visible = cs.display !== 'none' && cs.visibility !== 'hidden' && r.height > 0;
    return {
      present: true,
      visible,
      rect: {
        x: Math.round(r.x), y: Math.round(r.y),
        width: Math.round(r.width), height: Math.round(r.height),
        right: Math.round(r.right), bottom: Math.round(r.bottom),
      },
    };
  });
}

async function collect(page) {
  return page.evaluate(() => {
    const de = document.documentElement;
    const banner = document.getElementById('ulms-cookie-banner');
    let bannerVisible = false;
    if (banner) {
      const cs = getComputedStyle(banner);
      const r = banner.getBoundingClientRect();
      bannerVisible = cs.display !== 'none' && cs.visibility !== 'hidden' && r.height > 0;
    }
    const h1 = document.querySelector('h1');
    const scrollWidth = de.scrollWidth;
    const clientWidth = de.clientWidth;
    return {
      title: document.title || '',
      h1: h1 ? h1.textContent.trim().replace(/\s+/g, ' ') : '',
      scrollWidth,
      clientWidth,
      overflowPx: Math.max(0, scrollWidth - clientWidth),
      bodyClass: document.body ? document.body.className : '',
      cookieBannerPresent: !!banner,
      cookieBannerVisible: bannerVisible,
    };
  });
}

/** Dismiss the consent panel using the real control (once per context). */
async function dismissConsentIfVisible(page) {
  const st = await bannerState(page);
  if (!st.present || !st.visible) return false;
  const btn = await page.$('#ulms-cc-acceptall');
  if (!btn) return false;
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'networkidle2' }).catch(() => {}),
    page.evaluate(() => document.querySelector('#ulms-cc-acceptall')?.click()),
  ]);
  await sleep(600);
  return true;
}

async function login(page, role, loginRoute) {
  const { user, pass } = creds(role);
  await page.goto(BASE + loginRoute, { waitUntil: 'networkidle2' }).catch(() => {});
  await sleep(300);
  await page.type('input[name="username"]', user);
  await page.type('input[name="password"]', pass);
  await page.evaluate(() => document.querySelector('#ulms-role-login-submit')?.click());
  await page.waitForNavigation({ waitUntil: 'networkidle2' }).catch(() => {});
  await sleep(800);
  const stillLogin = await page.$('input[name="username"]');
  if (stillLogin) throw new Error(`login failed for ${role}: username field still present`);
  return user;
}

async function clickAndSettle(page, selector) {
  const el = await page.$(selector);
  if (!el) return false;
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'networkidle2' }).catch(() => {}),
    page.evaluate((s) => document.querySelector(s)?.click(), selector),
  ]);
  await sleep(700);
  return true;
}

function nowIso() {
  return new Date().toISOString();
}

function writeCsv(file, rows) {
  const header = [
    'Portal', 'Page', 'State', 'Viewport', 'Kind', 'Route', 'Role', 'FinalUrl',
    'Status', 'PageTitle', 'H1', 'OverflowPx', 'CookieBannerVisible', 'File',
    'Sha256', 'CapturedAt', 'Commit',
  ];
  const esc = (v) => {
    const s = v === null || v === undefined ? '' : String(v);
    return /[",\n\r]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s;
  };
  const lines = [header.join(',')];
  for (const r of rows) lines.push(header.map((h) => esc(r[h])).join(','));
  fs.writeFileSync(file, lines.join('\n') + '\n');
}

function loadRows() {
  try {
    return JSON.parse(fs.readFileSync(ROWS_STATE, 'utf8'));
  } catch {
    return [];
  }
}

function saveRows(rows) {
  ensureDir(AFTER_V2);
  fs.writeFileSync(ROWS_STATE, JSON.stringify(rows, null, 2));
  writeCsv(path.join(EVIDENCE, 'manifest-v2.csv'), rows);
}

function relPath(abs) {
  return path.relative(EVIDENCE, abs).split(path.sep).join('/');
}

// ---------------------------------------------------------------------------
// capture
// ---------------------------------------------------------------------------
async function cmdCapture(roleFilter) {
  ensureDir(AFTER_V2);
  const browser = await launch();
  const rows = [];
  const detail = [];
  const roles = Object.keys(ROUTES).filter((r) => !roleFilter || r === roleFilter);

  for (const role of roles) {
    const ctx = await newContext(browser);
    const page = await ctx.newPage();
    page.setDefaultNavigationTimeout(60000);
    page.setDefaultTimeout(30000);
    await page.setViewport(VIEWPORTS.desktop);

    let loggedIn = false;
    if (role !== 'public') {
      try {
        await login(page, role, ROLE_LOGIN[role]);
        await dismissConsentIfVisible(page); // real control, once per context
        loggedIn = true;
      } catch (e) {
        console.error(`[capture] ${role} login error: ${e.message}`);
      }
    } else {
      // dismiss consent on the public landing page so ordinary shots are clean
      await page.goto(BASE + '/sign-in/', { waitUntil: 'networkidle2' }).catch(() => {});
      await dismissConsentIfVisible(page);
    }

    for (const [pageKey, route] of ROUTES[role]) {
      const portalDir = path.join(AFTER_V2, role);
      ensureDir(portalDir);
      let status = 0;
      let metrics = null;
      let failure = null;
      try {
        await page.setViewport(VIEWPORTS.desktop);
        const resp = await page.goto(BASE + route, { waitUntil: 'networkidle2' }).catch(async () => {
          return page.goto(BASE + route, { waitUntil: 'domcontentloaded' }).catch(() => null);
        });
        status = resp ? resp.status() : 0;
        await sleep(500);
        metrics = await collect(page);
        const finalUrl = page.url();
        const finalPath = new URL(finalUrl).pathname;
        const shellOk = ROLE_SHELL[role] ? metrics.bodyClass.includes(ROLE_SHELL[role]) : null;

        if (isErrorPage(metrics.title, metrics.h1)) {
          failure = `branded error page (title="${metrics.title}")`;
        } else if (status >= 400) {
          failure = `HTTP ${status}`;
        } else if (role !== 'public' && /(^\/sign-in\/?$|\/login\/?$)/.test(finalPath)
          && !finalPath.startsWith(route)) {
          failure = `redirected to ${finalPath}`;
        } else if (role !== 'public' && shellOk === false) {
          failure = `role shell mismatch (expected ${ROLE_SHELL[role]})`;
        }

        detail.push({
          portal: role,
          page: pageKey,
          route,
          status,
          finalUrl,
          title: metrics.title,
          h1: metrics.h1,
          overflowPx: metrics.overflowPx,
          bodyClass: metrics.bodyClass,
          roleShellOk: shellOk,
          cookieBannerVisible: metrics.cookieBannerVisible,
          failure,
        });

        if (failure) {
          console.error(`[capture] ${role}/${pageKey} FAILED: ${failure}`);
          rows.push(makeRow({
            portal: role, page: pageKey, state: 'populated', viewport: '', kind: 'viewport',
            route, roleName: roleName(role), finalUrl, status,
            title: metrics.title, h1: metrics.h1, overflowPx: metrics.overflowPx,
            cookieVisible: metrics.cookieBannerVisible, file: '', sha: '',
          }));
          continue;
        }

        // four shots: viewport desktop/mobile + full-page desktop/mobile
        const shots = [
          ['desktop', 'desktop', false],
          ['desktop', 'desktop', true],
          ['mobile', 'mobile', false],
          ['mobile', 'mobile', true],
        ];
        for (const [vpLabel, fileVp, full] of shots) {
          await page.setViewport(VIEWPORTS[vpLabel]);
          await sleep(300);
          const kind = full ? 'full-page' : 'viewport';
          const fname = `${pageKey}-${fileVp}${full ? '-full' : ''}.png`;
          const abs = path.join(portalDir, fname);
          await page.screenshot({ path: abs, fullPage: full });
          const sha = sha256File(abs);
          rows.push(makeRow({
            portal: role, page: pageKey, state: 'populated', viewport: fileVp, kind,
            route, roleName: roleName(role), finalUrl, status,
            title: metrics.title, h1: metrics.h1, overflowPx: metrics.overflowPx,
            cookieVisible: metrics.cookieBannerVisible, file: relPath(abs), sha,
          }));
        }
        console.log(`[capture] ${role}/${pageKey} ok (${status})`);
      } catch (e) {
        console.error(`[capture] ${role}/${pageKey} threw: ${e.message}`);
        rows.push(makeRow({
          portal: role, page: pageKey, state: 'populated', viewport: '', kind: 'viewport',
          route, roleName: roleName(role), finalUrl: page.url(), status,
          title: metrics?.title || '', h1: metrics?.h1 || '', overflowPx: metrics?.overflowPx ?? '',
          cookieVisible: false, file: '', sha: '',
        }));
      }
    }
    await ctx.close();
    console.log(`[capture] role ${role} done (loggedIn=${loggedIn})`);
  }

  await browser.close();
  saveRows(rows);
  fs.writeFileSync(path.join(EVIDENCE, 'capture-v2.json'), JSON.stringify({ commit: COMMIT, base: BASE, pages: detail }, null, 2));
  buildGallery();
  console.log(`[capture] wrote ${rows.length} manifest rows; ${rows.filter((r) => r.File).length} PNGs.`);
}

function roleName(role) { return role; }

function makeRow(o) {
  return {
    Portal: o.portal,
    Page: o.page,
    State: o.state,
    Viewport: o.viewport,
    Kind: o.kind,
    Route: o.route,
    Role: o.roleName,
    FinalUrl: o.finalUrl,
    Status: o.status,
    PageTitle: o.title,
    H1: o.h1,
    OverflowPx: o.overflowPx,
    CookieBannerVisible: o.cookieVisible ? 'true' : 'false',
    File: o.file,
    Sha256: o.sha,
    CapturedAt: nowIso(),
    Commit: COMMIT,
  };
}

// ---------------------------------------------------------------------------
// cookie
// ---------------------------------------------------------------------------
async function cmdCookie() {
  ensureDir(path.join(AFTER_V2, 'cookie'));
  const browser = await launch();
  const targets = [
    { name: 'signin', portal: 'public', page: 'landing', url: '/sign-in/', login: null },
    { name: 'student', portal: 'student', page: 'dashboard', url: '/student/', login: 'student' },
  ];
  const vps = [['desktop', 'desktop'], ['mobile', 'mobile'], ['narrow', 'narrow']];
  const rows = [];
  const records = [];

  for (const t of targets) {
    for (const [vpLabel] of vps) {
      const { width, height } = VIEWPORTS[vpLabel];

      // session 1: default -> accept -> reopen
      const ctx1 = await newContext(browser);
      const page1 = await ctx1.newPage();
      page1.setDefaultNavigationTimeout(60000);
      await page1.setViewport({ width, height });
      try {
        if (t.login) await login(page1, t.login, ROLE_LOGIN[t.login]);
        await page1.goto(BASE + t.url, { waitUntil: 'networkidle2' }).catch(() => {});
        await sleep(800);
        await cookieShot(page1, t, vpLabel, 'cookie-default', rows, records);
        await clickAndSettle(page1, '#ulms-cc-acceptall');
        await cookieShot(page1, t, vpLabel, 'cookie-accepted', rows, records);
        const reopen = await page1.$('[data-ulms-cc-reopen]');
        if (reopen) {
          await page1.evaluate(() => document.querySelector('[data-ulms-cc-reopen]')?.click());
          await sleep(500);
          await cookieShot(page1, t, vpLabel, 'cookie-reopened', rows, records);
        }
      } catch (e) {
        console.error(`[cookie] ${t.name}/${vpLabel} session1 error: ${e.message}`);
      }
      await ctx1.close();

      // session 2: fresh -> reject
      const ctx2 = await newContext(browser);
      const page2 = await ctx2.newPage();
      page2.setDefaultNavigationTimeout(60000);
      await page2.setViewport({ width, height });
      try {
        if (t.login) await login(page2, t.login, ROLE_LOGIN[t.login]);
        await page2.goto(BASE + t.url, { waitUntil: 'networkidle2' }).catch(() => {});
        await sleep(800);
        await clickAndSettle(page2, '#ulms-cc-reject');
        await cookieShot(page2, t, vpLabel, 'cookie-rejected', rows, records);
      } catch (e) {
        console.error(`[cookie] ${t.name}/${vpLabel} session2 error: ${e.message}`);
      }
      await ctx2.close();
    }
  }

  await browser.close();

  // merge cookie rows into manifest
  const existing = loadRows();
  const captureRows = existing.filter((r) => r.Kind !== 'cookie');
  const merged = [...captureRows, ...rows];
  saveRows(merged);

  fs.writeFileSync(path.join(EVIDENCE, 'cookie-v2.json'), JSON.stringify({
    commit: COMMIT, base: BASE, records,
  }, null, 2));
  buildGallery();
  console.log(`[cookie] wrote ${rows.length} cookie rows / ${records.length} records.`);
}

async function cookieShot(page, t, vpLabel, state, rows, records) {
  const { width, height } = VIEWPORTS[vpLabel];
  const st = await bannerState(page);
  const fullyInside = st.rect ? (st.rect.x >= 0 && st.rect.right <= width) : null;
  const fname = `${t.name}-${state}-${vpLabel}.png`;
  const abs = path.join(AFTER_V2, 'cookie', fname);
  await page.screenshot({ path: abs, fullPage: false });
  const sha = sha256File(abs);
  const m = await collect(page);
  rows.push(makeRow({
    portal: t.portal, page: t.name, state, viewport: vpLabel, kind: 'cookie',
    route: t.url, roleName: t.login || 'public', finalUrl: page.url(), status: 200,
    title: m.title, h1: m.h1, overflowPx: m.overflowPx, cookieVisible: st.visible,
    file: relPath(abs), sha,
  }));
  records.push({
    target: t.name, state, viewport: vpLabel, width, height,
    bannerPresent: st.present, bannerVisible: st.visible, rect: st.rect,
    fullyInsideViewport: fullyInside, scrollWidth: m.scrollWidth, clientWidth: m.clientWidth,
    overflowPx: m.overflowPx,
  });
}

// ---------------------------------------------------------------------------
// responsive
// ---------------------------------------------------------------------------
async function cmdResponsive(roleFilter) {
  const browser = await launch();
  const out = { commit: COMMIT, base: BASE, widths: RESPONSIVE_WIDTHS, generatedAt: nowIso(), results: [] };
  const roles = Object.keys(ROUTES).filter((r) => !roleFilter || r === roleFilter);

  for (const role of roles) {
    const ctx = await newContext(browser);
    const page = await ctx.newPage();
    page.setDefaultNavigationTimeout(60000);
    page.setDefaultTimeout(30000);
    await page.setViewport(VIEWPORTS.desktop);
    if (role !== 'public') {
      try {
        await login(page, role, ROLE_LOGIN[role]);
        await dismissConsentIfVisible(page);
      } catch (e) {
        console.error(`[responsive] ${role} login error: ${e.message}`);
      }
    } else {
      await page.goto(BASE + '/sign-in/', { waitUntil: 'networkidle2' }).catch(() => {});
      await dismissConsentIfVisible(page);
    }

    for (const [pageKey, route] of ROUTES[role]) {
      await page.setViewport(VIEWPORTS.desktop);
      await page.goto(BASE + route, { waitUntil: 'networkidle2' }).catch(() => {});
      await sleep(400);
      for (const w of RESPONSIVE_WIDTHS) {
        await page.setViewport({ width: w, height: 900 });
        await sleep(250);
        try {
          const m = await page.evaluate(() => {
            const de = document.documentElement;
            const iw = window.innerWidth;
            const scrollWidth = de.scrollWidth;
            const clientWidth = de.clientWidth;
            const overflowPx = Math.max(0, scrollWidth - clientWidth);
            const rectObj = (r) => ({
              x: Math.round(r.x), y: Math.round(r.y),
              width: Math.round(r.width), height: Math.round(r.height),
              right: Math.round(r.right), bottom: Math.round(r.bottom),
            });
            const offscreen = [];
            for (const el of document.querySelectorAll('body *')) {
              const tag = el.tagName.toLowerCase();
              if (tag === 'script' || tag === 'style' || tag === 'meta' || tag === 'link' || tag === 'head') continue;
              const r = el.getBoundingClientRect();
              if (r.width <= 0 || r.height <= 0) continue;
              const cs = getComputedStyle(el);
              if (cs.display === 'none' || cs.visibility === 'hidden') continue;
              if (r.right > iw + 1) {
                offscreen.push({
                  tag, id: el.id || '',
                  cls: (el.getAttribute('class') || '').slice(0, 90),
                  right: Math.round(r.right), width: Math.round(r.width),
                });
              }
            }
            const ph = document.querySelector('.ulms-page-header');
            const nav = document.querySelector('.ulms-portal-navbar');
            const fixed = [];
            for (const el of document.querySelectorAll('body *')) {
              const cs = getComputedStyle(el);
              if (cs.position === 'fixed') {
                const r = el.getBoundingClientRect();
                fixed.push({
                  tag: el.tagName.toLowerCase(), id: el.id || '',
                  cls: (el.getAttribute('class') || '').slice(0, 90),
                  rect: rectObj(r),
                });
              }
            }
            return {
              innerWidth: iw, scrollWidth, clientWidth, overflowPx,
              hasOverflow: overflowPx > 1,
              firstOffscreen: offscreen[0] || null,
              offscreenCount: offscreen.length,
              pageHeader: ph ? rectObj(ph.getBoundingClientRect()) : null,
              portalNavbarHeight: nav ? Math.round(nav.getBoundingClientRect().height) : null,
              fixedElements: fixed,
            };
          });
          out.results.push({ portal: role, page: pageKey, route, width: w, ...m });
        } catch (e) {
          out.results.push({ portal: role, page: pageKey, route, width: w, error: e.message });
        }
      }
      console.log(`[responsive] ${role}/${pageKey} measured`);
    }
    await ctx.close();
  }
  await browser.close();
  fs.writeFileSync(path.join(EVIDENCE, 'responsive-v2.json'), JSON.stringify(out, null, 2));
  const bad = out.results.filter((r) => r.hasOverflow);
  console.log(`[responsive] wrote responsive-v2.json (${out.results.length} measurements, ${bad.length} overflow).`);
}

// ---------------------------------------------------------------------------
// dup
// ---------------------------------------------------------------------------
function walkPngs(dir) {
  const acc = [];
  if (!fs.existsSync(dir)) return acc;
  const stack = [dir];
  while (stack.length) {
    const cur = stack.pop();
    for (const entry of fs.readdirSync(cur, { withFileTypes: true })) {
      const abs = path.join(cur, entry.name);
      if (entry.isDirectory()) stack.push(abs);
      else if (entry.isFile() && entry.name.toLowerCase().endsWith('.png')) acc.push(abs);
    }
  }
  return acc;
}

function cmdDup() {
  const scopes = {
    before: path.join(EVIDENCE, 'before'),
    after: path.join(EVIDENCE, 'after'),
    'after-v2': AFTER_V2,
  };
  const perScope = {};
  const all = [];
  for (const [name, dir] of Object.entries(scopes)) {
    const files = walkPngs(dir);
    perScope[name] = { files: files.length };
    for (const f of files) {
      all.push({ scope: name, abs: f, rel: relPath(f), sha: sha256File(f) });
    }
  }
  const hashToFiles = new Map();
  for (const e of all) {
    if (!hashToFiles.has(e.sha)) hashToFiles.set(e.sha, []);
    hashToFiles.get(e.sha).push(e.rel);
  }
  const groups = [];
  for (const [sha, files] of hashToFiles.entries()) {
    if (files.length > 1) groups.push({ sha256: sha, count: files.length, files });
  }
  groups.sort((a, b) => b.count - a.count);

  const totalFiles = all.length;
  const uniqueHashes = hashToFiles.size;
  const extra = totalFiles - uniqueHashes;

  // reconcile against the Phase One fact: before+after only = 479 / 360 / 119
  const phaseOne = all.filter((e) => e.scope === 'before' || e.scope === 'after');
  const p1Map = new Map();
  for (const e of phaseOne) {
    if (!p1Map.has(e.sha)) p1Map.set(e.sha, 0);
    p1Map.set(e.sha, p1Map.get(e.sha) + 1);
  }
  const phaseOneUnique = p1Map.size;
  const phaseOneExtra = phaseOne.length - phaseOneUnique;

  const out = {
    generatedAt: nowIso(),
    commit: COMMIT,
    scopes: perScope,
    totals: {
      allScopeFiles: totalFiles,
      allScopeUniqueHashes: uniqueHashes,
      allScopeExtra: extra,
      duplicateGroups: groups.length,
    },
    phaseOneReconciliation: {
      expected: { files: 479, unique: 360, extra: 119 },
      observed: { files: phaseOne.length, unique: phaseOneUnique, extra: phaseOneExtra },
      matches: phaseOne.length === 479 && phaseOneUnique === 360 && phaseOneExtra === 119,
    },
    groups,
  };
  fs.writeFileSync(path.join(EVIDENCE, 'duplicates-v2.json'), JSON.stringify(out, null, 2));
  console.log(`[dup] all-scope files=${totalFiles} unique=${uniqueHashes} extra=${extra} groups=${groups.length}`);
  console.log(`[dup] phase-one(before+after) files=${phaseOne.length} unique=${phaseOneUnique} extra=${phaseOneExtra} matches=${out.phaseOneReconciliation.matches}`);
}

// ---------------------------------------------------------------------------
// a11y  (§18 — automated accessibility scan via axe-core + targeted probes)
// ---------------------------------------------------------------------------
const AXE_SOURCE = (() => {
  const p = path.join(TOOLS_DIR, 'node_modules', 'axe-core', 'axe.min.js');
  return fs.existsSync(p) ? fs.readFileSync(p, 'utf8') : null;
})();

const AXE_TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'];
const A11Y_VIEWPORTS = { desktop: { width: 1440, height: 900 }, mobile: { width: 390, height: 844 } };

async function axeRun(page, context) {
  return page.evaluate(async (ctx, cfg) => {
    /* global axe */
    const opts = {
      resultTypes: ['violations'],
      runOnly: { type: 'tag', values: cfg.tags },
      reporter: 'v2',
    };
    const res = await (ctx ? axe.run(ctx, opts) : axe.run(opts));
    return {
      version: axe.version,
      violations: res.violations.map((v) => ({
        id: v.id,
        impact: v.impact,
        help: v.help,
        helpUrl: v.helpUrl,
        tags: v.tags,
        nodeCount: v.nodes.length,
        nodes: v.nodes.slice(0, 5).map((n) => ({
          target: Array.isArray(n.target) ? n.target.join(' ') : String(n.target),
          html: (n.html || '').slice(0, 240),
          failureSummary: (n.failureSummary || '').replace(/\s+/g, ' ').slice(0, 300),
        })),
      })),
    };
  }, context, { tags: AXE_TAGS });
}

/** Targeted probes axe does not cover cleanly: touch targets, headings, labels, focus. */
async function customA11yProbes(page) {
  return page.evaluate(() => {
    const vis = (el) => {
      const cs = getComputedStyle(el);
      if (cs.display === 'none' || cs.visibility === 'hidden' || Number(cs.opacity) === 0) return false;
      const r = el.getBoundingClientRect();
      return r.width > 0 && r.height > 0;
    };
    const name = (el) => {
      const al = el.getAttribute('aria-label');
      if (al && al.trim()) return true;
      const lb = el.getAttribute('aria-labelledby');
      if (lb && lb.split(/\s+/).some((id) => document.getElementById(id))) return true;
      if (el.id && document.querySelector(`label[for="${CSS.escape(el.id)}"]`)) return true;
      if (el.closest('label')) return true;
      const t = el.getAttribute('title');
      if (t && t.trim()) return true;
      if ((el.textContent || '').trim()) return true;
      const v = el.getAttribute('value');
      if (v && v.trim()) return true;
      if (el.getAttribute('type') === 'image' && el.getAttribute('alt')) return true;
      return false;
    };

    // --- touch targets (WCAG 2.2 SC 2.5.8, min 24x24 CSS px; spacing exception noted) ---
    const small = [];
    let targetCount = 0;
    for (const el of document.querySelectorAll(
      'a[href],button,input:not([type=hidden]):not([type=submit]):not([type=reset]),select,textarea,summary,[role="button"],[role="link"],[role="checkbox"],[role="tab"]',
    )) {
      if (!vis(el)) continue;
      targetCount += 1;
      const r = el.getBoundingClientRect();
      if (r.width < 24 || r.height < 24) {
        small.push({
          tag: el.tagName.toLowerCase(),
          id: el.id || '',
          cls: (el.getAttribute('class') || '').slice(0, 80),
          text: (el.textContent || '').trim().replace(/\s+/g, ' ').slice(0, 60),
          w: Math.round(r.width), h: Math.round(r.height),
        });
      }
      if (small.length >= 40) break;
    }

    // --- form control accessible names ---
    const unnamed = [];
    let formControlCount = 0;
    for (const el of document.querySelectorAll('input:not([type=hidden]),select,textarea')) {
      if (!vis(el)) continue;
      formControlCount += 1;
      if (!name(el)) {
        unnamed.push({
          tag: el.tagName.toLowerCase(), type: el.getAttribute('type') || '',
          id: el.id || '', name: el.getAttribute('name') || '',
          cls: (el.getAttribute('class') || '').slice(0, 80),
        });
      }
      if (unnamed.length >= 40) break;
    }

    // --- heading outline ---
    const headings = [];
    for (const el of document.querySelectorAll('h1,h2,h3,h4,h5,h6')) {
      if (!vis(el)) continue;
      headings.push({ level: Number(el.tagName[1]), text: (el.textContent || '').trim().replace(/\s+/g, ' ').slice(0, 80) });
    }
    const h1Count = headings.filter((h) => h.level === 1).length;
    const levelSkips = [];
    for (let i = 1; i < headings.length; i += 1) {
      if (headings[i].level - headings[i - 1].level > 1) {
        levelSkips.push({ from: headings[i - 1].level, to: headings[i].level, text: headings[i].text });
      }
    }

    // --- focus visibility probe (sample of up to 12 interactive elements) ---
    const focusProbe = [];
    const samples = [...document.querySelectorAll('a[href],button,input:not([type=hidden]),select,textarea,[tabindex]:not([tabindex="-1"])')]
      .filter(vis).slice(0, 12);
    for (const el of samples) {
      const before = getComputedStyle(el);
      const beforeKey = `${before.outlineStyle}|${before.outlineWidth}|${before.boxShadow}`;
      el.focus({ preventScroll: true });
      const after = getComputedStyle(el);
      const afterKey = `${after.outlineStyle}|${after.outlineWidth}|${after.boxShadow}`;
      focusProbe.push({
        tag: el.tagName.toLowerCase(),
        id: el.id || '',
        changed: beforeKey !== afterKey,
        outline: `${after.outlineStyle} ${after.outlineWidth} ${after.outlineColor}`,
        boxShadow: after.boxShadow === 'none' ? 'none' : 'present',
      });
    }
    const focusVisiblePass = focusProbe.filter((f) => f.changed).length;

    return {
      targetCount,
      smallTargets: small,
      smallTargetCount: small.length,
      formControlCount,
      unnamedControls: unnamed,
      unnamedControlCount: unnamed.length,
      h1Count,
      headingCount: headings.length,
      levelSkips,
      headings: headings.slice(0, 60),
      focusProbe,
      focusProbeSize: focusProbe.length,
      focusVisiblePass,
    };
  });
}

async function cmdA11y(roleFilter) {
  if (!AXE_SOURCE) {
    console.error('[a11y] axe-core not found at tools/node_modules/axe-core/axe.min.js — run: (cd tools && npm install)');
    process.exit(1);
  }
  const browser = await launch();
  const roles = Object.keys(ROUTES).filter((r) => !roleFilter || r === roleFilter);
  const out = { commit: COMMIT, base: BASE, generatedAt: nowIso(), axeTags: AXE_TAGS, axeVersion: null, routes: [], cookieBanner: null, summary: null };

  for (const role of roles) {
    const ctx = await newContext(browser);
    let page = await ctx.newPage();
    page.setDefaultNavigationTimeout(60000);
    page.setDefaultTimeout(60000);
    await page.evaluateOnNewDocument(AXE_SOURCE);
    await page.setViewport(A11Y_VIEWPORTS.desktop);
    if (role !== 'public') {
      try {
        await login(page, role, ROLE_LOGIN[role]);
      } catch (e) { console.error(`[a11y] ${role} login error: ${e.message}`); }
    }
    await dismissConsentIfVisible(page);

    for (const [pageKey, route] of ROUTES[role]) {
      // A renderer crash must not abort the whole scan: rebuild the page and
      // continue with the next route so one bad page cannot void the evidence.
      if (page.isClosed()) {
        try { await ctx.close(); } catch (e) { /* context may already be gone */ }
        page = await ctx.newPage();
        page.setDefaultNavigationTimeout(60000);
        page.setDefaultTimeout(60000);
        await page.evaluateOnNewDocument(AXE_SOURCE);
        if (role !== 'public') {
          try {
            await login(page, role, ROLE_LOGIN[role]);
          } catch (e) { console.error(`[a11y] ${role} re-login error: ${e.message}`); }
        }
      }
      try {
        await page.setViewport(A11Y_VIEWPORTS.desktop);
        await page.goto(BASE + route, { waitUntil: 'networkidle2' }).catch(() => {});
        await sleep(400);
      } catch (e) {
        console.error(`[a11y] ${role}/${pageKey} navigation error: ${e.message}`);
        out.routes.push({ portal: role, page: pageKey, route, viewport: 'navigation', error: e.message });
        continue;
      }
      for (const [vpLabel, vp] of Object.entries(A11Y_VIEWPORTS)) {
        try {
          await page.setViewport(vp);
          await sleep(250);
          const m = await collect(page);
          const axe = await axeRun(page, null);
          out.axeVersion = axe.version;
          const probes = vpLabel === 'desktop' ? await customA11yProbes(page) : null;
          out.routes.push({
            portal: role, page: pageKey, route, viewport: vpLabel, width: vp.width,
            title: m.title, h1: m.h1,
            violations: axe.violations,
            violationCount: axe.violations.length,
            seriousOrCritical: axe.violations.filter((v) => v.impact === 'serious' || v.impact === 'critical').length,
            probes,
          });
        } catch (e) {
          out.routes.push({ portal: role, page: pageKey, route, viewport: vpLabel, error: e.message });
        }
      }
      console.log(`[a11y] ${role}/${pageKey} scanned`);
    }
    await ctx.close();
  }

  // dedicated consent-panel scan (banner must be visible; fresh context)
  try {
    const ctx = await newContext(browser);
    const page = await ctx.newPage();
    await page.evaluateOnNewDocument(AXE_SOURCE);
    await page.setViewport(A11Y_VIEWPORTS.mobile);
    await page.goto(BASE + '/sign-in/', { waitUntil: 'networkidle2' }).catch(() => {});
    await sleep(800);
    const st = await bannerState(page);
    if (st.visible) {
      const axe = await axeRun(page, '#ulms-cookie-banner');
      const probes = await customA11yProbes(page);
      out.cookieBanner = {
        state: 'visible', axeVersion: axe.version,
        violations: axe.violations, violationCount: axe.violations.length,
        smallTargetCount: probes.smallTargetCount, smallTargets: probes.smallTargets,
        unnamedControlCount: probes.unnamedControlCount,
      };
    } else {
      out.cookieBanner = { state: 'not-visible', note: 'consent already stored in profile — scan skipped' };
    }
    await ctx.close();
  } catch (e) {
    out.cookieBanner = { error: e.message };
  }

  // aggregate by rule
  const byRule = new Map();
  for (const r of out.routes) {
    for (const v of (r.violations || [])) {
      const cur = byRule.get(v.id) || { id: v.id, impact: v.impact, help: v.help, helpUrl: v.helpUrl, tags: v.tags, occurrences: 0, pages: new Set() };
      cur.occurrences += v.nodeCount;
      cur.pages.add(`${r.portal}/${r.page}/${r.viewport}`);
      if (!cur.impact && v.impact) cur.impact = v.impact;
      byRule.set(v.id, cur);
    }
  }
  const rules = [...byRule.values()].map((r) => ({ ...r, pages: [...r.pages], pageCount: r.pages.size }))
    .sort((a, b) => {
      const rank = { critical: 0, serious: 1, moderate: 2, minor: 3, null: 4 };
      return (rank[a.impact] ?? 4) - (rank[b.impact] ?? 4) || b.occurrences - a.occurrences;
    });
  const smallTargetTotals = out.routes.reduce((n, r) => n + (r.probes?.smallTargetCount || 0), 0);
  const unnamedTotals = out.routes.reduce((n, r) => n + (r.probes?.unnamedControlCount || 0), 0);
  out.summary = {
    scannedRouteViewports: out.routes.length,
    pagesWithViolations: out.routes.filter((r) => r.violationCount > 0).length,
    totalViolationInstances: out.routes.reduce((n, r) => n + (r.violationCount || 0), 0),
    totalNodes: out.routes.reduce((n, r) => n + (r.violations || []).reduce((m, v) => m + v.nodeCount, 0), 0),
    seriousOrCriticalRouteViewports: out.routes.filter((r) => r.seriousOrCritical > 0).length,
    rules,
    smallTargetTotal: smallTargetTotals,
    unnamedControlTotal: unnamedTotals,
    focusProbe: {
      samples: out.routes.filter((r) => r.probes).reduce((n, r) => n + r.probes.focusProbeSize, 0),
      visibleFocusSignals: out.routes.filter((r) => r.probes).reduce((n, r) => n + r.probes.focusVisiblePass, 0),
    },
  };

  await browser.close();
  fs.writeFileSync(path.join(EVIDENCE, 'a11y-v2.json'), JSON.stringify(out, null, 2));
  fs.writeFileSync(path.join(EVIDENCE, 'a11y-summary.json'), JSON.stringify({
    generatedAt: out.generatedAt, commit: COMMIT, axeVersion: out.axeVersion, axeTags: AXE_TAGS,
    summary: out.summary,
  }, null, 2));
  console.log(`[a11y] scanned ${out.routes.length} route-viewports; ${out.summary.pagesWithViolations} with violations; ${out.summary.rules.length} distinct rules.`);
}

// ---------------------------------------------------------------------------
// deep-responsive  (§16 — per-element layout checks + zoom emulation)
// ---------------------------------------------------------------------------
const DEEP_WIDTHS = [1920, 1440, 1280, 1024, 768, 390, 320];
// Page-zoom emulation reduces the CSS layout width the same way browser zoom reflows.
const ZOOM_EMULATION = [
  { label: 'zoom150', width: 960, height: 900 },
  { label: 'zoom200', width: 720, height: 900 },
  { label: 'zoom250', width: 576, height: 900 },
];
// A representative subset for the heavier text-only-zoom probe (WCAG 1.4.4).
const TEXT_ZOOM_ROUTES = [
  ['student', 'dashboard', '/student/'],
  ['student', 'grades', '/student/grades/'],
  ['lecturer', 'courses', '/lecturer/courses/'],
  ['admin', 'dashboard', '/management/'],
  ['admin', 'users', '/management/users/'],
  ['admin', 'academics-manage', '/management/academics/manage/?entity=faculties'],
  ['admin', 'reports', '/management/reports/'],
  ['superadmin', 'system', '/super-admin/system/'],
  ['public', 'landing', '/sign-in/'],
];

async function deepMeasure(page) {
  return page.evaluate(() => {
    const de = document.documentElement;
    const iw = window.innerWidth;
    const rectObj = (r) => ({
      x: Math.round(r.x), y: Math.round(r.y),
      width: Math.round(r.width), height: Math.round(r.height),
      right: Math.round(r.right), bottom: Math.round(r.bottom),
    });
    const scrollableAncestor = (el) => {
      let p = el.parentElement;
      while (p && p !== document.documentElement) {
        const cs = getComputedStyle(p);
        if (/(auto|scroll)/.test(cs.overflowX) && p.scrollWidth > p.clientWidth + 1) return p;
        p = p.parentElement;
      }
      return null;
    };

    // off-screen elements, excluding ones legitimately inside a horizontal scroller
    const offscreen = [];
    for (const el of document.querySelectorAll('body *')) {
      const tag = el.tagName.toLowerCase();
      if (['script', 'style', 'meta', 'link', 'head', 'noscript'].includes(tag)) continue;
      const r = el.getBoundingClientRect();
      if (r.width <= 0 || r.height <= 0) continue;
      const cs = getComputedStyle(el);
      if (cs.display === 'none' || cs.visibility === 'hidden') continue;
      if (r.right > iw + 1) {
        const scroller = scrollableAncestor(el);
        offscreen.push({
          tag, id: el.id || '',
          cls: (el.getAttribute('class') || '').slice(0, 80),
          right: Math.round(r.right),
          insideScroller: scroller ? (scroller.getAttribute('class') || scroller.id || scroller.tagName).slice(0, 60) : null,
        });
      }
    }
    const offscreenUncontained = offscreen.filter((o) => !o.insideScroller);

    // clipped / truncated text (ellipsis or hidden overflow hiding content)
    const clipped = [];
    for (const el of document.querySelectorAll('body *')) {
      if (el.children.length > 0) continue; // leaf text nodes only
      const txt = (el.textContent || '').trim();
      if (!txt) continue;
      const cs = getComputedStyle(el);
      if (cs.display === 'none' || cs.visibility === 'hidden') continue;
      const hiddenX = cs.overflowX === 'hidden' || cs.overflowX === 'clip'
        || cs.textOverflow === 'ellipsis';
      if (hiddenX && el.scrollWidth > el.clientWidth + 2) {
        clipped.push({
          tag: el.tagName.toLowerCase(), id: el.id || '',
          cls: (el.getAttribute('class') || '').slice(0, 80),
          text: txt.replace(/\s+/g, ' ').slice(0, 70),
          scrollW: el.scrollWidth, clientW: el.clientWidth,
        });
      }
      if (clipped.length >= 25) break;
    }

    // fixed + sticky elements
    const fixed = [];
    const sticky = [];
    for (const el of document.querySelectorAll('body *')) {
      const cs = getComputedStyle(el);
      const r = el.getBoundingClientRect();
      if (cs.position === 'fixed' && r.width > 0 && r.height > 0) {
        fixed.push({ tag: el.tagName.toLowerCase(), id: el.id || '', cls: (el.getAttribute('class') || '').slice(0, 70), rect: rectObj(r) });
      } else if (cs.position === 'sticky' && r.width > 0 && r.height > 0) {
        sticky.push({ tag: el.tagName.toLowerCase(), id: el.id || '', cls: (el.getAttribute('class') || '').slice(0, 70), top: cs.top, rect: rectObj(r) });
      }
    }

    // table overflow containment
    const tables = [];
    for (const t of document.querySelectorAll('table')) {
      const r = t.getBoundingClientRect();
      if (r.width <= 0) continue;
      const scroller = scrollableAncestor(t);
      tables.push({
        w: Math.round(r.width), viewportW: iw,
        widerThanViewport: r.width > iw + 1,
        contained: !!scroller,
      });
    }

    const ph = document.querySelector('.ulms-page-header');
    const nav = document.querySelector('.ulms-portal-navbar');
    const main = document.querySelector('#region-main, .ulms-main, main');
    const scrollWidth = de.scrollWidth;
    const clientWidth = de.clientWidth;

    return {
      innerWidth: iw, scrollWidth, clientWidth,
      overflowPx: Math.max(0, scrollWidth - clientWidth),
      hasOverflow: scrollWidth - clientWidth > 1,
      offscreenCount: offscreen.length,
      offscreenUncontainedCount: offscreenUncontained.length,
      offscreenUncontained: offscreenUncontained.slice(0, 8),
      clippedTextCount: clipped.length,
      clippedText: clipped.slice(0, 10),
      fixed,
      sticky,
      tableCount: tables.length,
      tablesUncontainedOverflow: tables.filter((t) => t.widerThanViewport && !t.contained).length,
      pageHeader: ph ? rectObj(ph.getBoundingClientRect()) : null,
      portalNavbarHeight: nav ? Math.round(nav.getBoundingClientRect().height) : null,
      main: main ? rectObj(main.getBoundingClientRect()) : null,
    };
  });
}

async function cmdDeepResponsive(roleFilter) {
  const browser = await launch();
  const out = {
    commit: COMMIT, base: BASE, generatedAt: nowIso(),
    widths: DEEP_WIDTHS, zoomEmulation: ZOOM_EMULATION,
    results: [], zoomRelayout: [], textZoom: [],
  };
  const roles = Object.keys(ROUTES).filter((r) => !roleFilter || r === roleFilter);

  for (const role of roles) {
    const ctx = await newContext(browser);
    const page = await ctx.newPage();
    page.setDefaultNavigationTimeout(60000);
    page.setDefaultTimeout(60000);
    await page.setViewport(VIEWPORTS.desktop);
    if (role !== 'public') {
      try { await login(page, role, ROLE_LOGIN[role]); await dismissConsentIfVisible(page); }
      catch (e) { console.error(`[deep] ${role} login error: ${e.message}`); }
    } else {
      await page.goto(BASE + '/sign-in/', { waitUntil: 'networkidle2' }).catch(() => {});
      await dismissConsentIfVisible(page);
    }

    for (const [pageKey, route] of ROUTES[role]) {
      await page.setViewport(VIEWPORTS.desktop);
      await page.goto(BASE + route, { waitUntil: 'networkidle2' }).catch(() => {});
      await sleep(350);
      for (const w of DEEP_WIDTHS) {
        await page.setViewport({ width: w, height: 900 });
        await sleep(220);
        try {
          const m = await deepMeasure(page);
          out.results.push({ portal: role, page: pageKey, route, width: w, mode: 'native', ...m });
        } catch (e) { out.results.push({ portal: role, page: pageKey, route, width: w, mode: 'native', error: e.message }); }
      }
      // page-zoom reflow emulation at the desktop layout width 1440
      for (const z of ZOOM_EMULATION) {
        await page.setViewport({ width: z.width, height: z.height });
        await sleep(220);
        try {
          const m = await deepMeasure(page);
          out.zoomRelayout.push({ portal: role, page: pageKey, route, zoom: z.label, cssWidth: z.width, ...m });
        } catch (e) { out.zoomRelayout.push({ portal: role, page: pageKey, route, zoom: z.label, error: e.message }); }
      }
      console.log(`[deep] ${role}/${pageKey} measured`);
    }
    await ctx.close();
  }

  // text-only 200% zoom probe (WCAG 1.4.4) on a representative subset
  {
    const ctx = await newContext(browser);
    const page = await ctx.newPage();
    page.setDefaultNavigationTimeout(60000);
    const loggedRoles = new Set();
    for (const [role, pageKey, route] of TEXT_ZOOM_ROUTES) {
      try {
        if (role !== 'public' && !loggedRoles.has(role)) {
          await page.setViewport(VIEWPORTS.desktop);
          await login(page, role, ROLE_LOGIN[role]);
          await dismissConsentIfVisible(page);
          loggedRoles.add(role);
        }
        await page.setViewport(VIEWPORTS.desktop);
        await page.goto(BASE + route, { waitUntil: 'networkidle2' }).catch(() => {});
        await sleep(400);
        await page.evaluate(() => { document.documentElement.style.fontSize = '200%'; });
        await sleep(300);
        const m = await deepMeasure(page);
        out.textZoom.push({ portal: role, page: pageKey, route, zoom: 'text200', ...m });
      } catch (e) {
        out.textZoom.push({ portal: role, page: pageKey, route, zoom: 'text200', error: e.message });
      }
    }
    await ctx.close();
  }

  await browser.close();
  fs.writeFileSync(path.join(EVIDENCE, 'deep-responsive-v2.json'), JSON.stringify(out, null, 2));
  const bad = out.results.filter((r) => r.hasOverflow).length;
  const off = out.results.filter((r) => r.offscreenUncontainedCount > 0).length;
  const clip = out.results.filter((r) => r.clippedTextCount > 0).length;
  console.log(`[deep] native: ${out.results.length} measurements, ${bad} page-overflow, ${off} offscreen-uncontained, ${clip} clipped-text; zoom-relayout ${out.zoomRelayout.length}; text-zoom ${out.textZoom.length}.`);
}

// ---------------------------------------------------------------------------
// gallery
// ---------------------------------------------------------------------------
function escapeHtml(s) {
  return String(s || '').replace(/[&<>"']/g, (c) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
  }[c]));
}

function existsRel(rel) {
  return fs.existsSync(path.join(EVIDENCE, rel));
}

function imgTag(rel, alt) {
  if (!existsRel(rel)) return '<div class="missing">— no capture —</div>';
  return `<a href="${escapeHtml(rel)}" target="_blank"><img loading="lazy" src="${escapeHtml(rel)}" alt="${escapeHtml(alt)}"></a>`;
}

function buildGallery() {
  const portalOrder = ['student', 'lecturer', 'admin', 'superadmin', 'public'];
  const parts = [];
  parts.push('<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">');
  parts.push('<meta name="viewport" content="width=device-width, initial-scale=1">');
  parts.push('<title>ULMS UI Modernization — after-v2 evidence gallery</title>');
  parts.push(`<style>
  :root{--nav:#0f4c81;--ink:#0f172a;--mut:#64748b;--bd:#e2e8f0;--bg:#f8fafc}
  *{box-sizing:border-box}
  body{font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;margin:0;background:var(--bg);color:var(--ink)}
  header{background:linear-gradient(135deg,#0f4c81,#123c63);color:#fff;padding:28px 24px}
  header h1{margin:0 0 6px;font-size:22px}
  header p{margin:2px 0;color:#cbd5e1;font-size:13px}
  main{padding:20px 24px 60px}
  h2.portal{margin:34px 0 10px;font-size:18px;color:var(--nav);border-bottom:2px solid var(--bd);padding-bottom:6px}
  .page{background:#fff;border:1px solid var(--bd);border-radius:12px;padding:14px;margin:12px 0}
  .page h3{margin:0 0 2px;font-size:15px}
  .page .route{color:var(--mut);font-size:12px;margin-bottom:10px;font-family:ui-monospace,monospace}
  .grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}
  .col h4{margin:0 0 6px;font-size:12px;color:var(--mut);text-transform:uppercase;letter-spacing:.04em}
  .col img{width:100%;height:auto;border:1px solid var(--bd);border-radius:8px;display:block;background:#fff}
  .missing{color:#94a3b8;font-size:12px;padding:24px 0;text-align:center;border:1px dashed var(--bd);border-radius:8px}
  .cookie-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:14px}
  .cookie-grid figure{margin:0;background:#fff;border:1px solid var(--bd);border-radius:10px;padding:10px}
  .cookie-grid figcaption{font-size:12px;color:var(--mut);margin-top:6px}
  .cookie-grid img{width:100%;height:auto;border-radius:6px;display:block}
  </style></head><body>`);
  parts.push('<header><h1>ULMS UI Modernization — after-v2 evidence gallery</h1>');
  parts.push(`<p>Commit: <code>${escapeHtml(COMMIT)}</code> · Base: <code>${escapeHtml(BASE)}</code></p>`);
  parts.push('<p>Synthetic test accounts and seeded demo data only. Ordinary captures have the cookie consent panel dismissed via its real control.</p>');
  parts.push('</header><main>');

  for (const portal of portalOrder) {
    parts.push(`<h2 class="portal">${escapeHtml(portal)}</h2>`);
    for (const [pageKey, route] of ROUTES[portal]) {
      const beforeD = `before/${portal}/${pageKey}-desktop.png`;
      const beforeM = `before/${portal}/${pageKey}-mobile.png`;
      const afterD = `after-v2/${portal}/${pageKey}-desktop.png`;
      const afterM = `after-v2/${portal}/${pageKey}-mobile.png`;
      parts.push('<section class="page">');
      parts.push(`<h3>${escapeHtml(pageKey)}</h3>`);
      parts.push(`<div class="route">${escapeHtml(route)}</div>`);
      parts.push('<div class="grid">');
      parts.push(`<div class="col"><h4>Before — desktop</h4>${imgTag(beforeD, pageKey + ' before desktop')}</div>`);
      parts.push(`<div class="col"><h4>After-v2 — desktop</h4>${imgTag(afterD, pageKey + ' after desktop')}</div>`);
      parts.push(`<div class="col"><h4>Before — mobile</h4>${imgTag(beforeM, pageKey + ' before mobile')}</div>`);
      parts.push(`<div class="col"><h4>After-v2 — mobile</h4>${imgTag(afterM, pageKey + ' after mobile')}</div>`);
      parts.push('</div></section>');
    }
  }

  // cookie section
  parts.push('<h2 class="portal">cookie consent panel</h2>');
  const cookieDir = path.join(AFTER_V2, 'cookie');
  if (fs.existsSync(cookieDir)) {
    const files = fs.readdirSync(cookieDir).filter((f) => f.endsWith('.png')).sort();
    parts.push('<section class="page"><div class="cookie-grid">');
    for (const f of files) {
      parts.push(`<figure><a href="after-v2/cookie/${escapeHtml(f)}" target="_blank"><img loading="lazy" src="after-v2/cookie/${escapeHtml(f)}" alt="${escapeHtml(f)}"></a><figcaption>${escapeHtml(f)}</figcaption></figure>`);
    }
    parts.push('</div></section>');
  } else {
    parts.push('<p class="missing">Cookie captures not generated yet (run: node tools/visual-verify.mjs cookie)</p>');
  }

  parts.push('</main></body></html>');
  fs.writeFileSync(path.join(EVIDENCE, 'index-v2.html'), parts.join('\n'));
  console.log('[gallery] wrote index-v2.html');
}

// ---------------------------------------------------------------------------
// main
// ---------------------------------------------------------------------------
async function main() {
  const cmd = process.argv[2];
  const filter = process.argv[3];
  switch (cmd) {
    case 'capture': await cmdCapture(filter); break;
    case 'cookie': await cmdCookie(); break;
    case 'responsive': await cmdResponsive(filter); break;
    case 'dup': cmdDup(); break;
    case 'a11y': await cmdA11y(filter); break;
    case 'deep-responsive': await cmdDeepResponsive(filter); break;
    case 'gallery': buildGallery(); break;
    default:
      console.log('Usage: node tools/visual-verify.mjs <capture|cookie|responsive|deep-responsive|a11y|dup|gallery> [role]');
      process.exit(1);
  }
}

main().catch((e) => {
  console.error('FATAL:', e.stack || e.message);
  process.exit(1);
});
