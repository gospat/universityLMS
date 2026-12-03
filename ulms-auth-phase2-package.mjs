// Phase 2 evidence packaging: manifest, SHA-256 checksums and an HTML gallery.
//
// Consumes the machine-readable output of ulms-auth-phase2-verify.mjs and the
// PNGs it produced, then writes:
//   SCREENSHOT-MANIFEST.csv   one row per capture (per engine/width/surface)
//   CHECKSUMS-SHA256.txt      SHA-256 of every packaged file
//   index.html                grouped gallery
//
// Local development tooling only; it records no credentials, tokens or PII.

import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';

const PACK = process.argv[2]
    || path.join(process.cwd(), 'ui-modernization-evidence', 'auth-phase-2');
const SHOTS = path.join(PACK, 'screenshots');
const RESULTS = path.join(PACK, 'phase2-verify-results.json');

const results = JSON.parse(fs.readFileSync(RESULTS, 'utf8'));

const sha256 = (file) => crypto.createHash('sha256').update(fs.readFileSync(file)).digest('hex');
const bytes = (file) => fs.statSync(file).size;
const csv = (v) => {
    const s = (v === null || v === undefined) ? '' : String(v);
    return /[",\n]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s;
};

const widthHeight = (w) => {
    const h = w >= 1280 ? 900 : w >= 768 ? 1024 : w >= 390 ? 844 : 568;
    return [w, h];
};

const rows = [];
const add = (rec, engine, version, isRate) => {
    const rel = rec.screenshot;
    const abs = path.join(SHOTS, rel);
    if (!fs.existsSync(abs)) {
        return;
    }
    const p = rec.probe || {};
    const [vw, vh] = widthHeight(rec.width);
    const dups = Array.isArray(p.duplicateIds) ? p.duplicateIds.join('|') : '';
    const cspOk = typeof rec.csp === 'string' && rec.csp.includes('upgrade-insecure-requests');
    const singleH1 = p.h1Count === 1;
    const result = !rec.ok ? 'FAIL'
        : (isRate ? (rec.triggered ? 'PASS' : 'FAIL')
            : (rec.horizontalOverflow ? 'OVERFLOW' : 'PASS'));
    rows.push({
        surface: rec.surface,
        route: isRate ? '/student/login/ (14 forced attempts)' : '',
        engine,
        version,
        vw,
        vh,
        http: isRate ? rec.limitStatus : rec.documentStatus,
        csp: isRate
            ? (typeof rec.limitCsp === 'string' && rec.limitCsp.includes('upgrade-insecure-requests') ? 'yes' : 'no')
            : (cspOk ? 'yes' : 'no'),
        singleH1: singleH1 ? 'yes' : 'no',
        h1: p.h1 || '',
        shell: p.hasShell ? 'yes' : 'no',
        crest: p.crestCount ?? '',
        tiles: p.portalTiles ?? '',
        dups,
        overflow: rec.horizontalOverflow ? 'yes' : 'no',
        errors: (rec.pageErrors || []).length,
        result,
        file: rel,
        sha: sha256(abs),
        size: bytes(abs),
    });
};

for (const engine of Object.keys(results.engines)) {
    const e = results.engines[engine];
    if (!e.available) {
        continue;
    }
    for (const c of e.captures) {
        add(c, engine, e.version, false);
    }
}
for (const engine of Object.keys(results.rateLimit || {})) {
    const list = results.rateLimit[engine] || [];
    for (const c of list) {
        add(c, engine, results.engines[engine] ? results.engines[engine].version : '', true);
    }
}

const header = ['surface', 'route', 'engine', 'engine_version', 'viewport_px', 'viewport_h',
    'http_status', 'csp_present', 'single_h1', 'h1', 'has_shell', 'crest_count', 'portal_tiles',
    'duplicate_ids', 'horizontal_overflow', 'page_errors', 'result', 'file', 'sha256', 'bytes'];
const lines = [header.join(',')];
for (const r of rows) {
    lines.push([r.surface, r.route, r.engine, r.version, r.vw, r.vh, r.http, r.csp, r.singleH1,
        r.h1, r.shell, r.crest, r.tiles, r.dups, r.overflow, r.errors, r.result, r.file, r.sha, r.size]
        .map(csv).join(','));
}
fs.writeFileSync(path.join(PACK, 'SCREENSHOT-MANIFEST.csv'), lines.join('\n') + '\n');

// ---- HTML gallery ---------------------------------------------------------
const surfaces = [...new Set(rows.map((r) => r.surface))];
const engines = [...new Set(rows.map((r) => r.engine))];
const widths = results.widths;

const esc = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
const badge = (r) => {
    const col = r.result === 'PASS' ? '#15803d' : r.result === 'OVERFLOW' ? '#b45309' : '#b91c1c';
    return `<span style="color:#fff;background:${col};border-radius:6px;padding:1px 7px;font-size:11px">${r.result}</span>`;
};

let html = `<!doctype html><html lang="en"><head><meta charset="utf-8">
<title>BELLSTECH LMS — Auth Phase 2 evidence</title>
<style>
 body{font-family:ui-sans-serif,system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;margin:0;background:#f8fafc;color:#0f172a}
 header{background:#123b60;color:#fff;padding:28px 32px}
 header h1{margin:0 0 6px;font-size:22px}
 header p{margin:0;opacity:.9;font-size:13px}
 main{padding:24px 32px 64px}
 h2{font-size:17px;margin:28px 0 10px;border-bottom:1px solid #dce3eb;padding-bottom:6px}
 .grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:14px}
 figure{margin:0;background:#fff;border:1px solid #dce3eb;border-radius:10px;overflow:hidden}
 figure img{width:100%;display:block;background:#eef2f7;border-bottom:1px solid #eef2f7}
 figcaption{padding:8px 10px;font-size:12px;color:#475569}
 code{background:#eef2f7;border-radius:4px;padding:1px 5px;font-size:12px}
 table{border-collapse:collapse;font-size:12px;margin-top:8px}
 th,td{border:1px solid #dce3eb;padding:4px 8px;text-align:left}
</style></head><body>
<header><h1>BELLSTECH LMS — Authentication Experience Modernization (Phase 2)</h1>
<p>Option D — BELLSTECH Institutional Hybrid · generated ${esc(results.generated)} · base <code>${esc(results.base)}</code> · ${rows.length} captures across ${engines.length} engines and ${widths.length} viewports</p></header>
<main>`;

for (const engine of engines) {
    html += `<h2>${esc(engine)} (${esc(results.engines[engine].version || '')})</h2>`;
    for (const surface of surfaces) {
        const set = rows.filter((r) => r.engine === engine && r.surface === surface);
        if (!set.length) { continue; }
        html += `<h3 style="font-size:14px;margin:16px 0 6px">${esc(surface)} ${badge(set[0])}</h3><div class="grid">`;
        for (const r of set.slice().sort((a, b) => b.vw - a.vw)) {
            html += `<figure><img loading="lazy" src="screenshots/${esc(r.file)}" alt="${esc(surface)} ${r.vw}px">
<figcaption><code>${r.vw}×${r.vh}</code> ${badge(r)} HTTP ${esc(r.http)} · CSP ${esc(r.csp)} · h1×${r.singleH1 === 'yes' ? 1 : '?'} · overflow ${esc(r.overflow)}</figcaption></figure>`;
        }
        html += '</div>';
    }
}
const tc = (v) => rows.filter((r) => r.result === v).length;
html += `<h2>Summary</h2><table><tr><th>Result</th><th>Count</th></tr>
<tr><td>PASS</td><td>${tc('PASS')}</td></tr>
<tr><td>OVERFLOW</td><td>${tc('OVERFLOW')}</td></tr>
<tr><td>FAIL</td><td>${tc('FAIL')}</td></tr>
<tr><td>Total</td><td>${rows.length}</td></tr></table></main></body></html>`;
fs.writeFileSync(path.join(PACK, 'index.html'), html);

// ---- Checksums ------------------------------------------------------------
const walk = (dir, base = '') => {
    const out = [];
    for (const name of fs.readdirSync(dir)) {
        const abs = path.join(dir, name);
        const rel = base ? base + '/' + name : name;
        const st = fs.statSync(abs);
        if (st.isDirectory()) {
            out.push(...walk(abs, rel));
        } else if (rel !== 'CHECKSUMS-SHA256.txt') {
            out.push(rel);
        }
    }
    return out;
};
const files = walk(PACK).sort();
const sums = files.map((rel) => `${sha256(path.join(PACK, rel))}  ${rel}`);
fs.writeFileSync(path.join(PACK, 'CHECKSUMS-SHA256.txt'), sums.join('\n') + '\n');

process.stdout.write(`Packaged ${rows.length} manifest rows, ${files.length} checksummed files.\n`);
const bad = rows.filter((r) => r.result !== 'PASS');
if (bad.length) {
    process.stdout.write('Non-PASS rows:\n' + bad.map((r) => `  ${r.engine} ${r.vw} ${r.surface} ${r.result}`).join('\n') + '\n');
}
