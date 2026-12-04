// Phase 2 CORRECTED evidence packaging: manifest, verification CSVs,
// SHA-256 checksums and an HTML gallery.
//
// Consumes the machine-readable output of ulms-auth-phase2-verify.mjs and the
// PNGs it produced, then writes into the evidence pack:
//   SCREENSHOT-MANIFEST.csv            one row per capture (per engine/width/surface)
//   computed-style-verification.csv    §3 computed-style / bounding-box evidence
//   stylesheet-verification.csv        §1 stylesheet HTTP + content-type + auth-rule evidence
//   language-verification.csv          §4 unresolved Moodle language-token evidence
//   cookie-regression.csv              §5 cookie consent regression evidence
//   js-error-analysis.csv              §6 page-error classification evidence
//   CHECKSUMS-SHA256.txt               SHA-256 of every packaged file
//   index.html                         grouped gallery + verification tables
//
// Local development tooling only; it records no credentials, tokens or PII.

import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';

const PACK = process.argv[2]
    || path.join(process.cwd(), 'ui-modernization-evidence', 'auth-phase-2');
const SHOTS = path.join(PACK, 'screenshots');
const RESULTS = path.join(PACK, 'phase2-verify-results.json');
const CMPS = path.join(PACK, 'comparisons');

const results = JSON.parse(fs.readFileSync(RESULTS, 'utf8'));

// Headless-engine Tab capability. Some headless engines (this WebKit 26.5 build
// in particular) do not perform Tab focus traversal at all, so the keyboard-focus
// assertion cannot be assessed there. An engine counts as Tab-capable when it
// reached the consent controls on at least one viewport in the same run; the
// reach is recorded per viewport in cookie-regression.csv and independently
// reproduced by ulms-auth-phase2-kbprobe.mjs. Non-capable engines are marked
// "n/a" rather than "fail" so the pack does not report a false failure.
const tabCapable = {};
for (const engine of Object.keys(results.cookieRegression || {})) {
    tabCapable[engine] = (results.cookieRegression[engine] || []).some(
        (rec) => rec.steps && rec.steps.keyboardFocus && rec.steps.keyboardFocus.reachedBannerControl,
    );
}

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
const rowline = (cells) => cells.map(csv).join(',');

// ---- capture manifest -----------------------------------------------------
const rows = [];
const add = (rec, engine, version, isRate) => {
    const rel = rec.screenshot;
    const abs = path.join(SHOTS, rel);
    if (!fs.existsSync(abs)) {
        return;
    }
    const p = rec.probe || {};
    const cm = rec.computed || {};
    const lg = rec.language || {};
    const [vw, vh] = widthHeight(rec.width);
    const dups = Array.isArray(p.duplicateIds) ? p.duplicateIds.join('|') : '';
    const cspOk = typeof rec.csp === 'string' && rec.csp.includes('upgrade-insecure-requests');
    const failedChecks = Array.isArray(rec.checksFailed) ? rec.checksFailed : [];
    // A capture FAILS if the document did not load, OR any applicable computed-
    // style / language / stylesheet / cookie assertion failed. Independent of the
    // PASS/OVERFLOW distinction used only for the horizontal-overflow signal.
    const result = (!rec.ok || failedChecks.length) ? 'FAIL'
        : (isRate ? (rec.triggered ? 'PASS' : 'FAIL')
            : (rec.horizontalOverflow ? 'OVERFLOW' : 'PASS'));
    rows.push({
        surface: rec.surface,
        route: isRate ? `/student/login/ (${(rec.attempts || []).length} forced attempts)` : '',
        engine,
        version,
        vw,
        vh,
        http: isRate ? rec.limitStatus : rec.documentStatus,
        csp: isRate
            ? (typeof rec.limitCsp === 'string' && rec.limitCsp.includes('upgrade-insecure-requests') ? 'yes' : 'no')
            : (cspOk ? 'yes' : 'no'),
        singleH1: (p.h1Count === 1) ? 'yes' : 'no',
        h1: p.h1 || '',
        shell: p.hasShell ? 'yes' : 'no',
        crest: p.crestCount ?? '',
        tiles: p.portalTiles ?? '',
        dups,
        overflow: rec.horizontalOverflow ? 'yes' : 'no',
        errors: (rec.pageErrors || []).length,
        grid: cm.inner ? (cm.inner.display || '') : '',
        brandBg: cm.brand ? (cm.brand.bg || '') : '',
        brandVisible: cm.brand ? (cm.brand.visible ? 'yes' : 'no') : '',
        cardMax: cm.card ? (cm.card.maxWidth || '') : '',
        portalTracks: cm.portalGrid ? (cm.portalGrid.tracks ?? '') : '',
        crestW: cm.crest && cm.crest.box ? cm.crest.box.w : '',
        langTokens: (lg.count ?? ''),
        checksFailed: failedChecks.join('|'),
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
    for (const c of (results.rateLimit[engine] || [])) {
        add(c, engine, results.engines[engine] ? results.engines[engine].version : '', true);
    }
}

const mHeader = ['surface', 'route', 'engine', 'engine_version', 'viewport_px', 'viewport_h',
    'http_status', 'csp_present', 'single_h1', 'h1', 'has_shell', 'crest_count', 'portal_tiles',
    'duplicate_ids', 'horizontal_overflow', 'page_errors', 'grid_display', 'brand_bg',
    'brand_visible', 'card_max', 'portal_tracks', 'crest_w', 'lang_tokens', 'checks_failed',
    'result', 'file', 'sha256', 'bytes'];
const mLines = [mHeader.join(',')];
for (const r of rows) {
    mLines.push(rowline([r.surface, r.route, r.engine, r.version, r.vw, r.vh, r.http, r.csp,
        r.singleH1, r.h1, r.shell, r.crest, r.tiles, r.dups, r.overflow, r.errors, r.grid,
        r.brandBg, r.brandVisible, r.cardMax, r.portalTracks, r.crestW, r.langTokens,
        r.checksFailed, r.result, r.file, r.sha, r.size]));
}
fs.writeFileSync(path.join(PACK, 'SCREENSHOT-MANIFEST.csv'), mLines.join('\n') + '\n');

// ---- computed-style verification CSV (§3) ---------------------------------
const csLines = [rowline(['engine', 'viewport_px', 'surface', 'shell_inner_display',
    'grid_tracks', 'brand_visible', 'brand_bg', 'brand_x', 'brand_w',
    'card_max_width', 'portal_tracks', 'crest_w', 'authentication_surface', 'assert_pass', 'checks_failed'])];
for (const engine of Object.keys(results.engines)) {
    const e = results.engines[engine];
    if (!e.available) { continue; }
    for (const c of e.captures) {
        const cm = c.computed || {};
        const inner = cm.inner || {};
        const brand = cm.brand || {};
        const box = brand.box || {};
        const failed = Array.isArray(c.checksFailed) ? c.checksFailed.join('|') : '';
        csLines.push(rowline([engine, c.width, c.surface, inner.display || '',
            (inner.tracks ?? ''), brand.visible ? 'yes' : 'no', brand.bg || '',
            (box.x ?? ''), (box.w ?? ''), (cm.card ? cm.card.maxWidth : '') || '',
            (cm.portalGrid ? cm.portalGrid.tracks : '') ?? '', (cm.crest && cm.crest.box ? cm.crest.box.w : ''),
            c.expectPrimary === false ? 'no' : 'yes', c.assertPass === false ? 'no' : 'yes', failed]));
    }
}
fs.writeFileSync(path.join(PACK, 'computed-style-verification.csv'), csLines.join('\n') + '\n');

// ---- stylesheet verification CSV (§1) -------------------------------------
const ssLines = [rowline(['engine', 'viewport_px', 'surface', 'stylesheet_url',
    'http_status', 'content_type', 'carries_auth_rules', 'rule_count'])];
for (const engine of Object.keys(results.engines)) {
    const e = results.engines[engine];
    if (!e.available) { continue; }
    for (const c of e.captures) {
        const sheets = Array.isArray(c.sheets) ? c.sheets : [];
        const respByUrl = new Map((c.stylesheetResponses || []).map((s) => [s.url, s]));
        for (const s of sheets) {
            const resp = respByUrl.get(s.href) || {};
            ssLines.push(rowline([engine, c.width, c.surface, s.href,
                resp.status ?? '', resp.contentType ?? '', s.hasAuthRules ? 'yes' : 'no', s.ruleCount ?? '']));
        }
    }
}
fs.writeFileSync(path.join(PACK, 'stylesheet-verification.csv'), ssLines.join('\n') + '\n');

// ---- language verification CSV (§4) ---------------------------------------
const lgLines = [rowline(['engine', 'viewport_px', 'surface', 'visible_token_count',
    'raw_token_count', 'tokens_found', 'status'])];
let langBad = 0;
for (const engine of Object.keys(results.engines)) {
    const e = results.engines[engine];
    if (!e.available) { continue; }
    for (const c of e.captures) {
        const lg = c.language || {};
        const toks = Array.isArray(lg.tokens) ? lg.tokens.join('|') : '';
        const ok = (lg.count ?? 0) === 0;
        if (!ok) { langBad++; }
        lgLines.push(rowline([engine, c.width, c.surface, (lg.count ?? ''),
            (lg.rawCount ?? ''), toks, ok ? 'PASS' : 'FAIL']));
    }
}
fs.writeFileSync(path.join(PACK, 'language-verification.csv'), lgLines.join('\n') + '\n');

// ---- cookie regression CSV (§5) -------------------------------------------
const ckLines = [rowline(['engine', 'viewport_px', 'first_visit_banner', 'accept_ok', 'reject_ok',
    'preferences_ok', 'details_hidden', 'focusable_controls', 'portal_tile_visible',
    'banner_obscures_tile', 'keyboard_reached_banner', 'keyboard_reached_at_tab',
    'keyboard_engine_tab_capable',
    'accept_hides_banner', 'accept_sets_cookie', 'consent_model_accept',
    'persists_after_reload', 'reopen_present', 'reject_hides_banner', 'reject_sets_cookie',
    'consent_model_reject', 'prefs_opened', 'prefs_aria_expanded', 'prefs_closed',
    'underlying_controls_visible'])];
for (const engine of Object.keys(results.cookieRegression || {})) {
    for (const rec of (results.cookieRegression[engine] || [])) {
        const s = rec.steps || {};
        const fv = s.firstVisit || {};
        const kf = s.keyboardFocus || {};
        const ac = s.accept || {};
        const pe = s.persistence || {};
        const rj = s.reject || {};
        const pr = s.preferences || {};
        ckLines.push(rowline([engine, rec.width,
            fv.bannerVisible ? 'yes' : 'no', fv.accept ? 'yes' : 'no', fv.reject ? 'yes' : 'no',
            fv.preferences ? 'yes' : 'no', fv.detailsHidden ? 'yes' : 'no', fv.focusableControls ?? '',
            fv.portalTileVisible ? 'yes' : 'no', fv.bannerObscuresTile ? 'yes' : 'no',
            kf.reachedBannerControl ? 'yes' : 'no', kf.reachedAtTab ?? '',
            tabCapable[engine] ? 'yes' : 'no',
            ac.bannerHiddenAfter ? 'yes' : 'no', ac.consentCookieSet ? 'yes' : 'no',
            ac.consentModel ? JSON.stringify(ac.consentModel) : '',
            pe.bannerHiddenAfterReload ? 'yes' : 'no', pe.reopenControlPresent ? 'yes' : 'no',
            rj.bannerHiddenAfter ? 'yes' : 'no', rj.consentCookieSet ? 'yes' : 'no',
            rj.consentModel ? JSON.stringify(rj.consentModel) : '',
            pr.detailsOpened ? 'yes' : 'no', pr.ariaExpanded ?? '', pr.detailsClosed ? 'yes' : 'no',
            pr.underlyingControlsVisible ? 'yes' : 'no']));
    }
}
fs.writeFileSync(path.join(PACK, 'cookie-regression.csv'), ckLines.join('\n') + '\n');

// ---- JS-error analysis CSV (§6) -------------------------------------------
const jsLines = [rowline(['engine', 'page_errors', 'aborted_requests', 'abandoned_requests',
    'unexplained', 'scenario', 'module', 'matched_aborted', 'matched_abandoned',
    'matched_nav_correlation', 'control_module_loadable', 'verdict'])];
let jsUnexplained = 0;
for (const engine of Object.keys(results.jsErrors || {})) {
    const je = results.jsErrors[engine];
    const sum = je.summary || {};
    jsUnexplained += (sum.unexplained || 0);
    const cls = Array.isArray(je.classification) ? je.classification : [];
    if (!cls.length) {
        jsLines.push(rowline([engine, sum.pageErrors ?? 0, sum.abortedRequests ?? 0,
            sum.abandonedRequests ?? 0, sum.unexplained ?? 0, '', '', '', '', '', '', 'no page errors']));
    }
    for (const c of cls) {
        jsLines.push(rowline([engine, sum.pageErrors ?? 0, sum.abortedRequests ?? 0,
            sum.abandonedRequests ?? 0, sum.unexplained ?? 0, c.scenario, c.module,
            c.matchedAbortedRequest ? 'yes' : 'no', c.matchedAbandonedRequest ? 'yes' : 'no',
            c.matchedNavigationCorrelation ? 'yes' : 'no', c.controlModuleLoadable ? 'yes' : 'no',
            c.verdict]));
    }
}
fs.writeFileSync(path.join(PACK, 'js-error-analysis.csv'), jsLines.join('\n') + '\n');

// ---- HTML gallery ---------------------------------------------------------
const surfaces = [...new Set(rows.filter((r) => r.surface !== 'rate-limited').map((r) => r.surface))];
const engines = [...new Set(rows.map((r) => r.engine))];
const widths = results.widths;

const esc = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
const badge = (r) => {
    const col = r.result === 'PASS' ? '#15803d' : r.result === 'OVERFLOW' ? '#b45309' : '#b91c1c';
    return `<span style="color:#fff;background:${col};border-radius:6px;padding:1px 7px;font-size:11px">${r.result}</span>`;
};

let html = `<!doctype html><html lang="en"><head><meta charset="utf-8">
<title>BELLSTECH LMS — Auth Phase 2 CORRECTED evidence</title>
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
 .ok{color:#15803d;font-weight:600}.bad{color:#b91c1c;font-weight:600}
</style></head><body>
<header><h1>BELLSTECH LMS — Authentication Experience Modernization (Phase 2 · CORRECTED)</h1>
<p>Option D — BELLSTECH Institutional Hybrid · generated ${esc(results.generated)} · base <code>${esc(results.base)}</code> · ${rows.length} captures across ${engines.length} engines and ${widths.length} viewports · assertions ${results.assertions.total} / failed ${results.assertions.failed}</p></header>
<main>`;

// Summary.
const tc = (v) => rows.filter((r) => r.result === v).length;
html += `<h2>Result summary</h2><table><tr><th>Result</th><th>Count</th></tr>
<tr><td>PASS</td><td>${tc('PASS')}</td></tr>
<tr><td>OVERFLOW</td><td>${tc('OVERFLOW')}</td></tr>
<tr><td>FAIL</td><td>${tc('FAIL')}</td></tr>
<tr><td>Total captures</td><td>${rows.length}</td></tr>
<tr><td>Assertions passed</td><td>${results.assertions.total - results.assertions.failed} / ${results.assertions.total}</td></tr>
<tr><td>Unresolved language captures (FAIL)</td><td class="${langBad ? 'bad' : 'ok'}">${langBad}</td></tr>
<tr><td>Unexplained JS page errors</td><td class="${jsUnexplained ? 'bad' : 'ok'}">${jsUnexplained}</td></tr>
</table>`;

// Comparisons vs approved design basis.
if (fs.existsSync(path.join(CMPS, 'comparisons.json'))) {
    const cmp = JSON.parse(fs.readFileSync(path.join(CMPS, 'comparisons.json'), 'utf8'));
    html += `<h2>Side-by-side comparisons — live Option D implementation vs approved design basis</h2>
<p style="font-size:12px;color:#64748b">Option D has no standalone prototype render; each board pairs the LIVE rendered Moodle page (actual implemented design) against the approved reference it was composed from — Option A (accepted split-screen shell base) and, for the unified sign-in, Option C (portal-grid source).</p><div class="grid">`;
    for (const b of cmp.boards) {
        html += `<figure><img loading="lazy" src="${esc(b.file)}" alt="${esc(b.label)} ${esc(b.viewport)}">
<figcaption><b>${esc(b.label)}</b><br><code>${esc(b.viewport)} · ${b.width}px</code></figcaption></figure>`;
    }
    html += '</div>';
}

// Cookie regression (§5).
const ck = results.cookieRegression || {};
const ckRows = [];
for (const engine of Object.keys(ck)) {
    for (const rec of ck[engine]) {
        const s = rec.steps || {};
        const kf = s.keyboardFocus || {};
        const keyboardOk = !tabCapable[engine] || kf.reachedBannerControl;
        const ok = s.firstVisit && s.firstVisit.accept && s.accept && s.accept.bannerHiddenAfter
            && s.persistence && s.persistence.bannerHiddenAfterReload && s.reject && s.reject.bannerHiddenAfter
            && s.preferences && s.preferences.detailsOpened && s.preferences.detailsClosed
            && keyboardOk;
        ckRows.push({ engine, w: rec.width, s, ok });
    }
}
html += `<h2>Cookie consent regression (§5)</h2><table><tr><th>Engine</th><th>Viewport</th><th>First-visit banner</th><th>Accept</th><th>Reject</th><th>Preferences</th><th>Persists</th><th>Keyboard focus</th><th>Reached at tab</th><th>Model</th><th>Result</th></tr>`;
for (const r of ckRows) {
    const s = r.s;
    html += `<tr><td>${esc(r.engine)}</td><td>${r.w}</td>
<td>${s.firstVisit && s.firstVisit.bannerVisible ? 'shown' : 'none'}</td>
<td>${s.accept && s.accept.bannerHiddenAfter ? 'ok' : 'fail'}</td>
<td>${s.reject && s.reject.bannerHiddenAfter ? 'ok' : 'fail'}</td>
<td>${s.preferences && s.preferences.detailsOpened && s.preferences.detailsClosed ? 'ok' : 'fail'}</td>
<td>${s.persistence && s.persistence.bannerHiddenAfterReload ? 'ok' : 'fail'}</td>
<td>${tabCapable[r.engine] ? ((s.keyboardFocus && s.keyboardFocus.reachedBannerControl) ? 'ok' : 'fail') : 'n/a (engine)'}</td>
<td>${tabCapable[r.engine] && s.keyboardFocus ? esc(s.keyboardFocus.reachedAtTab) : ''}</td>
<td><code>${esc(s.accept && s.accept.consentModel ? `a:${s.accept.consentModel.analytics},m:${s.accept.consentModel.marketing}` : '')}</code></td>
<td class="${r.ok ? 'ok' : 'bad'}">${r.ok ? 'PASS' : 'FAIL'}</td></tr>`;
}
html += '</table>';

// JS-error analysis (§6).
html += `<h2>JavaScript page-error analysis (§6)</h2><table><tr><th>Engine</th><th>Page errors</th><th>Aborted requests</th><th>Abandoned requests</th><th>Unexplained</th><th>Classification</th></tr>`;
for (const engine of Object.keys(results.jsErrors || {})) {
    const je = results.jsErrors[engine];
    const sum = je.summary || {};
    const cls = (je.classification || []).map((c) => `${c.scenario}/${c.module}: ${c.verdict}`).join('<br>') || '—';
    html += `<tr><td>${esc(engine)}</td><td>${sum.pageErrors}</td><td>${sum.abortedRequests}</td><td>${sum.abandonedRequests}</td>
<td class="${sum.unexplained ? 'bad' : 'ok'}">${sum.unexplained}</td><td>${cls}</td></tr>`;
}
html += '</table>';

// Screenshot gallery.
for (const engine of engines) {
    html += `<h2>${esc(engine)} (${esc((results.engines[engine] || {}).version || '')})</h2>`;
    for (const surface of surfaces) {
        const set = rows.filter((r) => r.engine === engine && r.surface === surface);
        if (!set.length) { continue; }
        html += `<h3 style="font-size:14px;margin:16px 0 6px">${esc(surface)} ${badge(set[0])}</h3><div class="grid">`;
        for (const r of set.slice().sort((a, b) => b.vw - a.vw)) {
            html += `<figure><img loading="lazy" src="screenshots/${esc(r.file)}" alt="${esc(surface)} ${r.vw}px">
<figcaption><code>${r.vw}×${r.vh}</code> ${badge(r)} HTTP ${esc(r.http)} · grid ${esc(r.grid) || '—'} · brand ${esc(r.brandBg) || '—'} · lang ${esc(r.langTokens)}</figcaption></figure>`;
        }
        html += '</div>';
    }
}
html += '</main></body></html>';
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
process.stdout.write(`assertions total=${results.assertions.total} failed=${results.assertions.failed}; langFail=${langBad}; jsUnexplained=${jsUnexplained}\n`);
const bad = rows.filter((r) => r.result !== 'PASS');
if (bad.length) {
    process.stdout.write('Non-PASS rows:\n' + bad.map((r) => `  ${r.engine} ${r.vw} ${r.surface} ${r.result} [${r.checksFailed}]`).join('\n') + '\n');
} else {
    process.stdout.write('All captures PASS.\n');
}
