# BELLSTECH LMS — Release and Rollback Guide

Spec §21(6). Scope: the full change set on branch `feature/ulms-design-system-modernization`
— the Phase One implementation (`54ccefdec`), the Phase Two visual-review corrections
(`5f3577590`), the Phase Two test fix (`73a991508`), the documentation commits, and the
final release-candidate commit (exact SHA recorded in `05-testing-report.md` §5.1.2) —
on base `28253677f1692974799bbb2ac6633f94e58e4ac6` (`main`).

> **No production deployment has been performed, and none is performed by this work.**
> Deployment to production is the responsibility of the production administrator
> (spec §2, §16, §18). This guide describes how the change set *would* be released and
> rolled back if and when it is approved.

---

## 1. Change classification

| Property | Value |
|---|---|
| Layer | Presentation only — theme + portal dashboards/landing |
| Components touched | `theme_ulms_university` (version bump + shell templates + SCSS), `local_ulms_dashboard`, `local_ulms_academics`, `local_ulms_auth`, `local_ulms_privacy` |
| Database schema | **Unchanged** — no install/upgrade XML, no new tables or columns |
| Moodle core patches | **None added or modified** (the Phase Two landmark correction is made in the theme templates, not in core) |
| Auth / rate-limit / session / password policy | **Unchanged** (§11, §16) |
| New static assets | Design-system SCSS partials; self-hosted Inter (`fonts/inter-variable.woff2`, 48 KB) |
| New repository content | `ui-modernization-evidence/` (gallery, manifest, coverage matrix, reports — PNGs excluded) |
| Deployment steps | Code checkout → Moodle upgrade → cache purge → smoke test |

The change is **not** purely cosmetic at the code level, because it bumps the theme
plugin version and adds SCSS partials that the theme compiler must pick up. Both have
concrete operational consequences for rollback (below).

---

## 2. Why a plain `git revert` is not a sufficient rollback

Three properties of this change mean a code-only revert must be paired with Moodle-side
steps. Documenting them is a spec §21 requirement ("don't recommend simple Git rollback
if DB/plugin-version changes make it unsafe").

### 2.1 Theme plugin version bump

`theme/ulms_university/version.php` was changed across the branch — the Phase One
implementation raised it from the `main` baseline, and each subsequent correction pass
raised it again (the project's `YYYYMMDDNN` cache-bust pattern). The **final**
release-candidate value is:

```
-$plugin->version = 2026062200;   // main baseline
+$plugin->version = 2026120200;   // final release candidate
```

(Intermediate values on the way: `2026113001` in Phase One, `2026120102` before the
final-readiness pass.)

Moodle stores the installed component version in the `mdl_config_plugins` table and runs
an upgrade whenever the version on disk is **higher** than the stored value. After a
deploy of `2026120200`, the stored value becomes `2026120200`.

If you later roll the **code** back to `2026062200` (via `git checkout main` /
`git revert`), the stored version (`2026120200`) is now **ahead** of the code. Moodle
therefore does **not** treat the rollback as an upgrade, and — depending on how it is
reached — the theme can be left in an inconsistent state and caches will not be
rebuilt. A safe rollback must therefore either roll *forward* with a higher version, or
explicitly reset the stored version.

### 2.2 Compiled theme CSS cache

Moodle compiles the theme SCSS into `moodledata/localcache/theme/<revision>/…`. The
`<revision>` derives from the theme version and configuration. A code change does not by
itself regenerate that cache; the cache must be invalidated so the new (or restored)
CSS is compiled and served. A stale cache will keep serving the previous design and can
make a deploy look like it "did nothing".

### 2.3 Template, font and language caches

The dashboard shell template changed, a new font is served through Moodle's font handler
(`theme/font.php/…`), and evidence/lang content changed. The template, theme-font and
language caches are all affected and must be purged.

---

## 3. Pre-deployment checklist (operator)

Run before touching production:

- [ ] A verified restore point exists (database **and** `moodledata`), per institutional
      Backup & DR policy. Do not proceed on an unverified backup.
- [ ] The exact target commit SHA is agreed and recorded.
- [ ] The working tree of the target equals the intended SHA (`git rev-parse HEAD`).
- [ ] `composer.json` / `composer.lock` are unchanged by this change set (no dependency
      change is expected).
- [ ] A maintenance / low-traffic window is agreed, because cache purges force all
      clients to reload assets.
- [ ] The rollback path (§5) has been read and understood by the operator.

---

## 4. Deployment procedure (operator-run — not performed here)

1. **Fetch and check out** the approved commit on the production host
   (`/var/www/universityLMS`), on the `main` branch after the PR is reviewed and merged,
   or on a release tag cut from it.
2. **Run the Moodle upgrade** so the theme version bump is applied:
   `php admin/cli/upgrade.php --non-interactive`.
3. **Purge caches** so the recompiled CSS, templates and fonts are regenerated:
   `php admin/cli/purge_caches.php`.
   Do this in the agreed window: it logs every user out of live assets / forces reloads.
4. **Smoke-test** using §6 below.
5. **Record** the deployed SHA, the date/time and the operator.

---

## 5. Rollback procedure

Two safe options. Choose based on whether the production application must return to the
**exact** previous code, or only to the previous *behaviour*.

### Option A — Forward-version rollback (preferred)

Restore the previous code on a **new** commit and give the theme a version **higher**
than `2026120200`:

1. Revert the change set (`git revert` the deploy commit, or restore the previous tree).
2. In `theme/ulms_university/version.php`, set `$plugin->version` to a value **greater
   than 2026120200** (e.g. `2026120300`).
3. Deploy that commit, run `php admin/cli/upgrade.php --non-interactive`, then
   `php admin/cli/purge_caches.php`.

This keeps Moodle's stored version monotonic, so the rollback is applied as a normal
upgrade and the caches rebuild deterministically.

### Option B — Code rollback + stored-version reset

If the code must return to the previous tree unchanged:

1. Roll the code back to `28253677f` (or the previous deployed tag).
2. Reset the stored theme version so it is **not** ahead of the code — either:
   - raise `version.php` on the rolled-back tree above `2026120200` (**preferred**, no DB
     write), **or**
   - update `mdl_config_plugins.version` for `theme_ulms_university` back to the previous
     value (**requires a DB write — treat as a database change and back up first**).
3. Run `php admin/cli/purge_caches.php` to recompile from the restored SCSS.

### Never

- Do **not** `git push --force` to `main` (§2).
- Do **not** treat merging the feature-branch PR as the deployment itself — the PR is
  **not merged** by this work (§23), and merging does not run the Moodle upgrade or purge
  caches.
- Do **not** roll back by deleting compiled cache directories by hand while the site is
  live; use `purge_caches.php`.

---

## 6. Post-deployment / post-rollback verification

- The theme renders on the landing, login, dashboard and a core course page, with HTTP
  200 and no PHP errors in the web-server / Moodle logs.
- Login works for each role (`student`, `lecturer`, `manager`, super-admin).
- The compiled theme CSS revision has changed (confirms the cache rebuilt).
- Zero horizontal overflow at 1440px and 390px on a sample of pages, **and** no overflow
  across the full responsive matrix (1920/1440/1280/1024/768/390/320).
- The mobile dashboard quick-access cards render as a compact **two-column grid** on a
  phone (single column only below 320px), with the welcome heading still visible above
  the fold.
- Exactly **one** `role="main"` landmark exists per page; the nested/duplicate `<main>`
  element must **not** reappear (landmark fix, `docs/10-accessibility-report-v2.md` §2.5).
- Core Moodle forms are unaffected: open a course-edit page and confirm the TinyMCE editor
  is full width (the pre-existing `form > fieldset` grid hijack must **not** reappear —
  see the technical implementation report §2.1).
- `theme/ulms_university/tests/security_headers_test.php` still passes (§16 — must not be
  weakened).

---

## 7. Explicitly out of scope / not performed

- No production deployment, no production cache purge, no production database change.
- No merge to `main` and no PR merge (spec §23 — awaiting independent review and approval).
- No change to production `config.php`, Redis or DB credentials, Nginx config,
  environment variables, rate-limit policy, session security, database schema or academic
  business logic (§16).
