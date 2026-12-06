# ULMS Deployment Permissions and Ownership Runbook
## Bells University of Technology — `/var/www/universityLMS`

**Finding reference:** F-D4 (deployment permission model).
**Status:** Authoritative for file ownership and permissions. Where any other
runbook in this repository (`01-DEPLOY-AND-ROLLBACK.md`, `ULMS_DEPLOYMENT_SYNC.md`,
`deploy/README.md`) states a different ownership model, **this document is
authoritative** and the other statement is superseded.

> **Scope and safety notice.** This runbook defines the **corrected ownership
> model** and a **read-only pre-upgrade verification gate**. Every verification
> command below is **read-only** (`stat`, `find -maxdepth`, `namei -l`, `test`,
> `id`, `getfacl`). The narrowly targeted remediation examples are provided for
> planning only. **Do not execute any remediation command on production** without
> an approved change window and a verified backup. This document exists to be
> *checked against* production, not executed against it.

---

## 1. Corrected Ownership Model (supersedes the audit's proposal)

The initial audit proposed making the web service account (`www-data`) the owner
of the application source "so it can read the files". **That model is wrong.**
Moodle only needs to *read* application source at runtime; it does not need to
*own* it. Making the web service account the owner conflates two different
responsibilities and removes the ability to distinguish "who may deploy" from
"who may serve".

The correct model separates **deployment write access** from **runtime read
access**:

| Account | Role | Responsibility |
|--------|------|----------------|
| `bells-lms` | Deployment account | Owns the application source and performs all Git checkout / composer / deploy operations |
| `www-data` | Web service account (PHP-FPM) | Reads application source, writes only to Moodle application data |

| Path | Owner:Group | Mode | Purpose |
|------|-------------|------|---------|
| `/var/www/universityLMS` | `bells-lms:www-data` | dirs `0755`, files `0644` | **Application source** (runtime source files + runtime directories) |
| `/var/www/universityLMS/config.php` | `bells-lms:www-data` | `0640` | **Production configuration** (Moodle bootstrap) |
| production `.env` (e.g. `/var/www/.env`) | `bells-lms:www-data` | `0640` | **Production configuration** (secrets) |
| `/var/lib/moodledata` | `www-data:www-data` | `0750` | **Moodle writable application data** (dataroot, outside webroot) |
| `/var/backups/ulms` | `bells-lms:www-data` (or `root:root`) | `0700` | **Private backup directory** |
| `/var/backups/ulms/*.sql.gz`, `config.php.*` | as above | `0600` | **Private backup files** |

**Rationale for `bells-lms:www-data`** — the group is `www-data` so the PHP-FPM
worker can *read* source; the owner is `bells-lms` so only the deployment account
can *write* it. `www-data` is deliberately **not** the owner, so that a
compromised web process cannot rewrite the application code it serves.

**Group semantics** — because source is group-readable by `www-data`, directories
are `0755` and files are `0644`. `0640`/`0750` are used only for the sensitive
files (config / `.env`) and the dataroot, which must not be world-readable.

---

## 2. Categories That Must Be Distinguished

Do not apply one blanket rule to all of these. Each has a different owner, mode
and write authority.

| # | Category | Location (reference) | Owner:Group | Mode | Who writes |
|---|----------|----------------------|-------------|------|-----------|
| 1 | **Runtime source files** | `$APP_DIR/**/*.php` | `bells-lms:www-data` | `0644` | `bells-lms` (deploy only) |
| 2 | **Runtime directories** | `$APP_DIR/**` (dirs) | `bells-lms:www-data` | `0755` | `bells-lms` (deploy only) |
| 3 | **Moodle writable application data** | `/var/lib/moodledata` | `www-data:www-data` | `0750` | `www-data` |
| 4 | **Private backup directories** | `/var/backups/ulms` | `bells-lms:www-data` / `root:root` | `0700` | backup process only |
| 5 | **Private backup files** | `/var/backups/ulms/*.sql.gz`, `config.php.*` | as above | `0600` | backup process only |
| 6 | **Development evidence** | outside `$APP_DIR` (e.g. `/tmp/…`, worktree) | deploy operator | `0700` | deploy operator |
| 7 | **Verification harnesses** | outside `$APP_DIR` (e.g. `/tmp/…`) | deploy operator | `0700` | deploy operator |
| 8 | **Production configuration** | `$APP_DIR/config.php`, `.env` | `bells-lms:www-data` | `0640` | `bells-lms` (manual, never by checkout) |

- **Development evidence** and **verification harnesses** (screenshots, matrices,
  browser harnesses, PHPUnit caches) must be generated **outside** the application
  path so they are never web-served and never committed to the application tree.
- **Production configuration** (`config.php`, `.env`) is locally modified and must
  never be overwritten by a Git checkout or a deploy helper.

---

## 3. Prohibited Operations

These are **never** acceptable, on any environment, and are explicitly excluded
from the remediation guidance in §5:

- ❌ `chmod -R 777 …` (or any recursive world-writable permission).
- ❌ `chown -R www-data:www-data /var/www/universityLMS` (or any recursive chown
  of application source to the web service account).
- ❌ Applying the **backup umask** (`0027` / `0077`) to Git checkout or deploy
  operations. A restrictive umask produces files that `www-data` cannot read and
  causes blank pages / 500s after deploy.
- ❌ Recursively `chown`-ing the dataroot or source as a "fix" for a single
  mis-permissioned file; always target the specific path.
- ❌ Running deploy operations as `www-data` (e.g. `sudo -u www-data git …`). Deploy
  runs as `bells-lms`.

> **Umask separation.** The nightly backup script sets `umask 0027` (§12.4 of
> `ULMS_DEPLOYMENT_SYNC.md`) because its outputs are private backups. That umask
> must **not** leak into a deploy shell. Deploy shells should run with the ordinary
> account umask (`0022` → `0755` dirs / `0644` files) or explicitly `umask 0022`
> before any Git/composer operation, then verify per §4.

---

## 4. Mandatory Pre-Upgrade Permission Gate (8 Items)

Run this **read-only gate after deploy and before leaving maintenance mode**, and
again before any Moodle upgrade. Record each result on the deployment ticket. If
any item fails, do **not** proceed; apply the narrowly targeted remediation in §5
and re-check.

```bash
# Set once (read-only; no secrets on the command line).
export APP_DIR="/var/www/universityLMS"
export DATA_DIR="/var/lib/moodledata"
export BACKUP_DIR="/var/backups/ulms"
export ENV_FILE="/var/www/.env"      # adjust if the production .env lives elsewhere
```

| # | Item | Read-only verification | Pass criteria |
|---|------|------------------------|---------------|
| 1 | **Deployment account owns source** | `stat -c '%U:%G %n' "$APP_DIR"` | owner `bells-lms`, group `www-data` |
| 2 | **Web service can read source** | `sudo -u www-data test -r "$APP_DIR/index.php" && echo READABLE` and `sudo -u www-data namei -l "$APP_DIR/index.php" \| tail -1` | `READABLE`; no `x`-traversal failure on any parent dir |
| 3 | **No world-writable source** | `find "$APP_DIR" -xdev \( -perm -o+w -o -perm -g+w \) -not -path '*/\(cache\|localcache\|temp\)/*' -print -quit` | no output |
| 4 | **Moodle data ownership** | `stat -c '%U:%G %a %n' "$DATA_DIR"` | `www-data:www-data`, mode `0750` |
| 5 | **Moodle data outside webroot** | `case "$DATA_DIR" in "$APP_DIR"*) echo INSIDE;; *) echo OUTSIDE;; esac` | `OUTSIDE` |
| 6 | **Private backup directory** | `stat -c '%a %n' "$BACKUP_DIR"` | mode `0700` |
| 7 | **Private backup files** | `find "$BACKUP_DIR" -maxdepth 1 -type f -not -perm 0600 -print -quit` | no output (all files `0600`) |
| 8 | **Production configuration** | `stat -c '%U:%G %a %n' "$APP_DIR/config.php" "$ENV_FILE"` | `bells-lms:www-data`, mode `0640`; not world-readable |

Record the full block for audit:

```bash
{
  echo "== item 1 =="; stat -c '%U:%G %n' "$APP_DIR"
  echo "== item 2 =="; sudo -u www-data test -r "$APP_DIR/index.php" && echo READABLE || echo NOT_READABLE
  echo "== item 3 =="; find "$APP_DIR" -xdev \( -perm -o+w -o -perm -g+w \) -not -path '*/cache/*' -not -path '*/localcache/*' -not -path '*/temp/*' -print -quit
  echo "== item 4 =="; stat -c '%U:%G %a %n' "$DATA_DIR"
  echo "== item 5 =="; case "$DATA_DIR" in "$APP_DIR"*) echo INSIDE;; *) echo OUTSIDE;; esac
  echo "== item 6 =="; stat -c '%a %n' "$BACKUP_DIR"
  echo "== item 7 =="; find "$BACKUP_DIR" -maxdepth 1 -type f -not -perm 0600 -print -quit
  echo "== item 8 =="; stat -c '%U:%G %a %n' "$APP_DIR/config.php" "$ENV_FILE"
} | tee /var/backups/ulms/permission-gate-$(date +%Y%m%d-%H%M%S).txt
```

---

## 5. Narrowly Targeted Remediation Examples

Use the **specific path** that failed the gate. Do **not** run recursive chown /
chmod across the whole tree. Examples assume the corrected model in §1.

**Item 1/8 — source or config owned `www-data` instead of `bells-lms`:**

```bash
# Targeted: only the specific file / top-level directory (non-recursive).
sudo chown bells-lms:www-data "$APP_DIR"
sudo chown bells-lms:www-data "$APP_DIR/config.php" "$ENV_FILE"
sudo chmod 0640 "$APP_DIR/config.php" "$ENV_FILE"
```

**Item 2 — a source file or directory not readable by `www-data`:**

```bash
# Targeted: fix only the offending path reported by `namei -l`.
sudo chown bells-lms:www-data "$APP_DIR/<subpath>"
sudo chmod 0644 "$APP_DIR/<subpath>"          # files
sudo chmod 0755 "$APP_DIR/<subpath>"          # directories
```

**Item 3 — world/group-writable file:**

```bash
sudo chmod g-w,o-w "$APP_DIR/<file-reported-by-find>"
```

**Item 4/5 — dataroot ownership or exposure:**

```bash
sudo chown -R www-data:www-data "$DATA_DIR"     # dataroot only (category 3)
sudo chmod 0750 "$DATA_DIR"
```

**Item 6/7 — backup directory or files too permissive:**

```bash
sudo chmod 0700 "$BACKUP_DIR"
sudo find "$BACKUP_DIR" -maxdepth 1 -type f -exec chmod 0600 {} \;
```

After any remediation, **re-run §4** and confirm all 8 items pass before leaving
maintenance mode.

---

## 6. Deploy-Time Permission Checklist

When performing a deploy (§2 of `01-DEPLOY-AND-ROLLBACK.md`):

1. Run Asset/Git operations as **`bells-lms`**, with umask `0022`.
2. After `git checkout` / `git merge --ff-only` / `composer install`, verify the
   working tree is still `bells-lms:www-data` (§4 items 1–3).
3. Re-assert `config.php` and `.env` as `0640` (§4 item 8).
4. Do **not** run `chown -R www-data:www-data` on the application tree.
5. Purge caches and reset OPcache as `www-data`; confirm the site returns
   HTTP 200 and stylesheets/assets are served.

---

## 7. Evidence Destinations

| Artifact | Destination | Mode |
|----------|-------------|------|
| Pre-upgrade gate output | `/var/backups/ulms/permission-gate-<stamp>.txt` | `0600` |
| Deploy-time screenshot / harness output | outside `$APP_DIR` (operator host) | operator-only |
| This runbook | repository (`scripts/DEPLOYMENT_RUNBOOKS/`) | tracked, `0644` |

Development evidence and verification harnesses must never be written under
`$APP_DIR`, never web-served, and never committed to the repository.
