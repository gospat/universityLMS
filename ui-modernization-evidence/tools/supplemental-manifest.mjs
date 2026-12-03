#!/usr/bin/env node
/**
 * ULMS supplemental evidence manifest (review item 5).
 *
 * The Phase Two manifest (`after-v2/manifest-v2.csv` / `.manifest-rows.json`)
 * covers 276 portal screenshots. Independent archive inspection confirmed a
 * further 47 PNGs that are NOT recorded there:
 *
 *   after-v2/cross-browser     16  (firefox + webkit, desktop + mobile)
 *   after-v2/native            13  (native Moodle surfaces, 1440x900)
 *   after-v2/native-workflows  18  (interactive exam/assignment flows, 1440)
 *
 * This script builds a SEPARATE supplemental manifest that records, for each of
 * those historical captures: the application commit, browser, viewport, final
 * URL, role, timestamp and SHA-256 checksum, joined against the provenance JSON
 * that produced them. Historical captures are attributed to the commit that was
 * actually deployed when they were taken (0656c68f2), NOT to any later commit.
 *
 * It reads only existing artefacts; it does not touch the application, the
 * server, authentication, sessions, CSP or the database.
 *
 * Usage:  node ui-modernization-evidence/tools/supplemental-manifest.mjs
 */
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { fileURLToPath } from 'node:url';

const __filename = fileURLToPath(import.meta.url);
const TOOLS_DIR = path.dirname(__filename);
const EVIDENCE = path.resolve(TOOLS_DIR, '..');
const AFTER_V2 = path.join(EVIDENCE, 'after-v2');

// Historical captures were taken against this commit (last application-code
// commit before the docs-only reconciliation commits that followed).
const HISTORICAL_COMMIT = '0656c68f2c14be875ebff2a9d2cb116aec326b89';

const HEADER = [
  'Portal', 'Page', 'State', 'Viewport', 'Kind', 'Browser', 'Route', 'Role',
  'FinalUrl', 'Status', 'PageTitle', 'H1', 'OverflowPx', 'CookieBannerVisible',
  'File', 'Sha256', 'CapturedAt', 'Commit',
];

const readJson = (p) => JSON.parse(fs.readFileSync(p, 'utf8'));
const sha256File = (p) => crypto.createHash('sha256').update(fs.readFileSync(p)).digest('hex');

function statTimes(abs) {
  const st = fs.statSync(abs);
  return { mtime: st.mtime.toISOString(), size: st.size };
}

// Recursively collect every node in the exam report that carries role+label+url.
function collectLabelledNodes(node, sink) {
  if (Array.isArray(node)) {
    for (const n of node) collectLabelledNodes(n, sink);
  } else if (node && typeof node === 'object') {
    if (node.label && (node.finalUrl || node.url)) {
      const role = node.role || null;
      if (role) {
        const key = `${role}|${node.label}`;
        if (!sink.has(key)) sink.set(key, node);
      }
    }
    for (const v of Object.values(node)) collectLabelledNodes(v, sink);
  }
}

const rel = (abs) => path.relative(EVIDENCE, abs).split(path.sep).join('/');

function row(o) {
  return {
    Portal: o.portal,
    Page: o.page,
    State: 'populated',
    Viewport: o.viewport,
    Kind: 'viewport',
    Browser: o.browser,
    Route: o.route || '',
    Role: o.role,
    FinalUrl: o.finalUrl || '',
    Status: o.status ?? '',
    PageTitle: o.pageTitle || '',
    H1: o.h1 || '',
    OverflowPx: o.overflowPx ?? '',
    CookieBannerVisible: 'false',
    File: o.file,
    Sha256: o.sha,
    CapturedAt: o.capturedAt,
    Commit: HISTORICAL_COMMIT,
  };
}

function writeCsv(file, rows) {
  const esc = (v) => {
    const s = v === null || v === undefined ? '' : String(v);
    return /[",\n\r]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s;
  };
  const lines = [HEADER.join(',')];
  for (const r of rows) lines.push(HEADER.map((h) => esc(r[h])).join(','));
  fs.writeFileSync(file, lines.join('\n') + '\n');
}

const rows = [];

// --- cross-browser (16) ------------------------------------------------------
function buildCrossBrowser() {
  const dir = path.join(AFTER_V2, 'cross-browser');
  const report = readJson(path.join(dir, 'cross-browser-v2.json'));
  for (const eng of report.engines) {
    for (const [vp, vpData] of Object.entries(eng.viewports)) {
      for (const r of vpData.rows) {
        const abs = path.join(dir, `${eng.engine}-${vp}-${r.page}.png`);
        if (!fs.existsSync(abs)) continue;
        const t = statTimes(abs);
        rows.push(row({
          portal: 'cross-browser',
          page: `${eng.engine}-${vp}-${r.page}`,
          viewport: vp === 'desktop' ? '1440' : '390',
          browser: `${eng.engine} ${eng.version}`,
          route: r.url,
          role: 'student',
          finalUrl: r.finalUrl,
          status: r.status,
          h1: r.h1,
          overflowPx: r.overflowPx,
          file: rel(abs),
          sha: sha256File(abs),
          capturedAt: t.mtime,
        }));
      }
    }
  }
}

// --- native (13) -------------------------------------------------------------
function buildNative() {
  const dir = path.join(AFTER_V2, 'native');
  const probeFile = path.join(dir, 'probe-source.json');
  const probe = readJson(fs.existsSync(probeFile) ? probeFile : '/tmp/native-moodle-probe.out.json');
  for (const p of probe) {
    const abs = path.join(dir, p.screenshot);
    if (!fs.existsSync(abs)) continue;
    const t = statTimes(abs);
    rows.push(row({
      portal: 'native',
      page: p.screenshot.replace(/\.png$/, ''),
      viewport: '1440',
      browser: 'chromium (puppeteer, Chrome channel)',
      route: p.route,
      role: p.role,
      finalUrl: `http://127.0.0.1:8000${p.route}`,
      status: p.httpStatus,
      pageTitle: p.title,
      h1: p.h1,
      overflowPx: '',
      file: rel(abs),
      sha: sha256File(abs),
      capturedAt: t.mtime,
    }));
  }
}

// --- native-workflows (18) ---------------------------------------------------
const WORKFLOW_FILES = [
  ['exam-lecturer-gradebook.png', 'lecturer', 'gradebook'],
  ['exam-lecturer-participants.png', 'lecturer', 'participants'],
  ['exam-lecturer-assignment_settings.png', 'lecturer', 'assignment-settings'],
  ['exam-lecturer-assignment_graded.png', 'lecturer', 'assignment-graded'],
  ['exam-lecturer-assignment_grade.png', 'lecturer', 'assignment-grade'],
  ['exam-lecturer-assignment_grading.png', 'lecturer', 'assignment-grading'],
  ['exam-lecturer-quiz_edit.png', 'lecturer', 'quiz-edit'],
  ['exam-lecturer-quiz_report_grading.png', 'lecturer', 'quiz-report-grading'],
  ['exam-lecturer-quiz_report_overview.png', 'lecturer', 'quiz-report-overview'],
  ['exam-lecturer-course.png', 'lecturer', 'course'],
  ['exam-student-assignment-upload.png', 'student', 'assignment-upload'],
  ['exam-student-assignment_edit.png', 'student', 'assignment-edit'],
  ['exam-student-assignment_submit.png', 'student', 'assignment-submit'],
  ['exam-student-quiz-review.png', 'student', 'quiz-review'],
  ['exam-student-quiz-summary.png', 'student', 'quiz-summary'],
  ['exam-student-quiz-attempt.png', 'student', 'quiz-attempt'],
  ['exam-student-quiz_view.png', 'student', 'quiz-view'],
  ['exam-student-course.png', 'student', 'course'],
];

function buildWorkflows() {
  const dir = path.join(AFTER_V2, 'native-workflows');
  const report = readJson(path.join(dir, 'exam-check-report.json'));
  const sink = new Map();
  collectLabelledNodes(report, sink);
  for (const [file, role, label] of WORKFLOW_FILES) {
    const abs = path.join(dir, file);
    if (!fs.existsSync(abs)) continue;
    const node = sink.get(`${role}|${label}`) || {};
    const t = statTimes(abs);
    let route = node.url || '';
    if (!route && node.finalUrl) {
      try { route = new URL(node.finalUrl).pathname + new URL(node.finalUrl).search; } catch { /* keep '' */ }
    }
    rows.push(row({
      portal: 'native-workflow',
      page: file.replace(/\.png$/, ''),
      viewport: '1440',
      browser: 'chromium (puppeteer, Chrome channel)',
      route,
      role,
      finalUrl: node.finalUrl || '',
      status: node.status ?? '',
      h1: node.h1 || '',
      overflowPx: '',
      file: rel(abs),
      sha: sha256File(abs),
      capturedAt: t.mtime,
    }));
  }
}

buildCrossBrowser();
buildNative();
buildWorkflows();

rows.sort((a, b) => a.File.localeCompare(b.File));

const outJson = path.join(AFTER_V2, 'manifest-supplemental.json');
const outCsv = path.join(AFTER_V2, 'manifest-supplemental.csv');
fs.writeFileSync(outJson, JSON.stringify(rows, null, 2));
writeCsv(outCsv, rows);

const byPortal = rows.reduce((m, r) => (m[r.Portal] = (m[r.Portal] || 0) + 1, m), {});
console.log(`[supplemental] rows=${rows.length}`);
console.log(`[supplemental] byPortal=${JSON.stringify(byPortal)}`);
console.log(`[supplemental] wrote ${rel(outJson)} and ${rel(outCsv)}`);
