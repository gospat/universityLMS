<?php
///////////////////////////////////////////////////////////////////////////
// Moodle configuration file (ULMS wrapper variant)
// Boot order:
//   1. Load ULMS root .env into $_ENV + $_SERVER via simple parser
//   2. Define helper ulms_env(string $key, $default = null) used by
//      local_ulms_kortext adapter + factory for tiered overrides.
//   3. Populate $CFG for standard Moodle 4.x boot
///////////////////////////////////////////////////////////////////////////

@ini_set('display_errors', '0');
@ini_set('display_startup_errors', '0');
@ini_set('html_errors', '0');
@ini_set('log_errors', '1');

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    @ob_start();
}

function ulms_emergency_shutdown_fallback(): void {
    if (PHP_SAPI === 'cli') {
        if (ob_get_level() > 0) {
            @ob_end_flush();
        }
        return;
    }
    $err = error_get_last();
    if ($err === null) {
        if (ob_get_level() > 0) {
            @ob_end_flush();
        }
        return;
    }
    $fatals = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR];
    if (!in_array($err['type'], $fatals, true)) {
        if (ob_get_level() > 0) {
            @ob_end_flush();
        }
        return;
    }
    while (ob_get_level() > 0) {
        // Forward-progress escape: a buffer started without PHP_OUTPUT_HANDLER_REMOVABLE
        // can never be closed, so @ob_end_clean() returns false and ob_get_level() never
        // falls. Without this guard the drain spins forever and loses a PHP-FPM worker.
        // This mirrors the canonical idiom in lib/setup.php ("Prevent infinite loop when
        // buffer can not be closed"). @ob_end_clean() returns false exactly when no
        // progress is possible, so an explicit level comparison would be redundant.
        if (!@ob_end_clean()) {
            break;
        }
    }
    @header_remove('Content-Length');
    @http_response_code(500);
    @header('Content-Type: text/html; charset=utf-8');
    @header('X-Content-Type-Options: nosniff');
    @header('X-Frame-Options: DENY');
    $errorid = substr(bin2hex(random_bytes(5)), 0, 8);
    $secrets = [];
    if (isset($_ENV) && is_array($_ENV)) {
        foreach ($_ENV as $k => $v) {
            if (is_string($k) && preg_match('/(PASSWORD|SECRET|TOKEN|KEY|PRIVATE|PASS|SMTP_|AUTH|OAUTH|DATABASE|CREDENTIAL|BEARER|COOKIE|SESSION|SALT|NONCE)/i', $k) && is_string($v) && strlen($v) >= 4) {
                $secrets[] = $v;
            }
        }
    }
    $msg = 'A critical system error occurred during bootstrap. Our team has been notified.';
    $logmsg = '[ULMS-EMERGENCY-' . $errorid . '] FATAL during bootstrap: ' . str_replace($secrets, '[REDACTED]', $err['message']) . ' in ' . $err['file'] . ':' . $err['line'];
    @error_log($logmsg);
    $navy = '#0f4c81';
    $navydark = '#0a3a63';
    $muted = '#64748b';
    $border = '#e2e8f0';
    echo <<<HTML
<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>System Error — ULMS</title>
<style>*{box-sizing:border-box}body{margin:0;padding:0;font-family:ui-sans-serif,system-ui,-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;color:#0f172a;background:#f8fafc}.wrap{min-height:100vh;display:flex;flex-direction:column}.hd{background:$navy;color:#fff;padding:16px 24px}.hd-in{max-width:1100px;margin:0 auto;display:flex;align-items:center;gap:12px}.logo{width:32px;height:32px;border-radius:8px;background:rgba(255,255,255,.14);display:flex;align-items:center;justify-content:center;font-weight:800;font-size:14px;color:#fff}.brand{font-weight:700;font-size:16px}.brand small{display:block;font-weight:400;font-size:11px;opacity:.75;letter-spacing:.1em;text-transform:uppercase;margin-top:2px}.mn{flex:1;display:flex;align-items:center;justify-content:center;padding:48px 24px}.card{max-width:640px;width:100%;background:#fff;border:1px solid $border;border-radius:12px;padding:40px 32px;text-align:center}.emo{font-size:44px;line-height:1;margin-bottom:16px}.code{display:inline-block;font-family:ui-monospace,monospace;font-size:12px;letter-spacing:.12em;background:$navy;color:#fff;padding:6px 14px;border-radius:999px;font-weight:700;margin-bottom:16px;text-transform:uppercase}h1{font-size:28px;margin:0 0 12px;line-height:1.2;font-weight:700}p.sub{margin:0 0 24px;color:$muted;font-size:15px;line-height:1.6}.ref{background:#f1f5f9;border:1px solid $border;border-radius:8px;padding:16px;margin:20px 0 28px;display:inline-block;text-align:left}.ref .lbl{font-size:11px;letter-spacing:.1em;text-transform:uppercase;color:$muted;font-weight:600;margin-bottom:6px}.ref .val{font-family:ui-monospace,monospace;font-size:18px;font-weight:700;color:$navydark;letter-spacing:.08em}.btn{display:inline-flex;align-items:center;justify-content:center;padding:10px 18px;border-radius:8px;font-weight:600;font-size:14px;text-decoration:none;background:$navy;color:#fff;border:1px solid $navy}.btn:hover{background:$navydark}.ft{padding:24px;text-align:center;color:$muted;font-size:12px;border-top:1px solid $border;background:#fff}</style></head>
<body><div class="wrap"><header class="hd"><div class="hd-in"><div class="logo" aria-hidden="true">BT</div><div class="brand">BELLS TECH UNIVERSITY<small>Learning Management System</small></div></div></header><main class="mn"><section class="card" role="alert" aria-live="assertive"><div class="emo" aria-hidden="true">🛠️</div><div class="code">HTTP 500</div><h1>Something went wrong on our end</h1><p class="sub">$msg</p><div class="ref"><div class="lbl">Error Reference ID</div><div class="val">$errorid</div></div><a class="btn" href="/">Return to dashboard</a></section></main><footer class="ft">© BELLS TECH UNIVERSITY — All rights reserved. ULMS Platform.</footer></div></body></html>
HTML;
    exit(1);
}
register_shutdown_function('ulms_emergency_shutdown_fallback');

unset($CFG);
global $CFG;
$CFG = new stdClass();

///////////////////////////////////////////////////////////////////////////
// ULMS root .env loader (no composer dependency — simple parse)
// Searches: <moodle_root>/../.env first; falls back to <moodle_root>/.env
///////////////////////////////////////////////////////////////////////////

/**
 * Resolves the absolute ULMS .env file path.
 *
 * @return string
 */
function ulms_env_path(): string {
    $candidates = [
        dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env',
        __DIR__ . DIRECTORY_SEPARATOR . '.env',
    ];
    foreach ($candidates as $p) {
        if (is_file($p) && is_readable($p)) {
            return $p;
        }
    }
    return $candidates[0];
}

/**
 * Simple .env parser — populates $_ENV, $_SERVER, and getenv() using
 * putenv for lines matching KEY=VALUE (no export, no nested quotes,
 * comments #, inline comments after whitespace # stripped).
 *
 * @return void
 */
function ulms_load_env(): void {
    $path = ulms_env_path();
    if (!is_file($path) || !is_readable($path)) {
        return;
    }
    $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return;
    }
    foreach ($lines as $raw) {
        $line = trim($raw);
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        $eq = strpos($line, '=');
        if ($eq === false || $eq === 0) {
            continue;
        }
        $key   = trim(substr($line, 0, $eq));
        $value = trim(substr($line, $eq + 1));
        if ($value === '') {
            $value = '';
        } else {
            $first = $value[0];
            $last  = $value[strlen($value) - 1];
            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                $value = substr($value, 1, -1);
            } else {
                $hash = strpos($value, ' #');
                if ($hash !== false) {
                    $value = rtrim(substr($value, 0, $hash));
                }
            }
        }
        // Production-safety rule (12-factor):
        //   * CLI/server-side env vars ALWAYS win over .env file values.
        //     If the runtime env already has a NON-EMPTY value (set by
        //     Docker, k8s, systemd, shell export, CI runner, etc.), keep
        //     it; do NOT clobber it with whatever is in .env. This is
        //     standard for secret injection pipelines that never land on
        //     disk.
        $existingEnv = array_key_exists($key, $_ENV) ? (string)$_ENV[$key] : '';
        $existingGenv = (string)getenv($key);
        if ($existingEnv !== '' || $existingGenv !== '') {
            continue;
        }
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
        @putenv($key . '=' . $value);
    }
}

ulms_load_env();

/**
 * Reads a key from ULMS environment in order: $_ENV -> getenv -> $default.
 *
 * @param string $key
 * @param mixed $default
 * @return mixed
 */
function ulms_env(string $key, $default = null) {
    if (array_key_exists($key, $_ENV) && $_ENV[$key] !== '') {
        return $_ENV[$key];
    }
    $v = getenv($key);
    if (is_string($v) && $v !== '') {
        return $v;
    }
    return $default;
}

/**
 * Institution-branded value cascade: INSTITUTION_* override -> legacy env -> generic placeholder.
 *
 * Guarantees backwards-compatible behaviour for existing Bells deployments that
 * only define the legacy ULMS_DEFAULT_* / SMTP_* / RESEND_* names, while allowing
 * new institutions to set the single INSTITUTION_* block without touching legacy vars.
 *
 * Priority (highest -> lowest):
 *   1. $_ENV / getenv("INSTITUTION_{$key}")          (new portable override)
 *   2. first non-empty entry from $legacy_keys list  (Bells-compat names)
 *   3. $generic_placeholder                          (neutral fallback)
 *
 * @param string $key           INSTITUTION_ suffix to check, e.g. 'NAME' -> INSTITUTION_NAME
 * @param array  $legacy_keys   Ordered list of legacy env variable names to try (first non-empty wins)
 * @param string $generic_placeholder Final compile-time fallback when neither source is set
 * @param string $institution_key_prefix Prefix used for the override key (default 'INSTITUTION_')
 * @return string
 */
function ulms_institution_cascade(string $key, array $legacy_keys, string $generic_placeholder, string $institution_key_prefix = 'INSTITUTION_'): string {
    $override = (string)ulms_env($institution_key_prefix . $key, '');
    if ($override !== '') {
        return $override;
    }
    foreach ($legacy_keys as $legacy) {
        $candidate = (string)ulms_env($legacy, '');
        if ($candidate !== '') {
            return $candidate;
        }
    }
    return $generic_placeholder;
}

/**
 * Short-code fallback: first letter of each whitespace-separated word of the
 * institution name (up to 4 letters), else 'ULMS'.  Used for the mini logo in
 * ULMS-auth branded error / 429 / 404 pages.  NEVER hardcodes 'BT'.
 *
 * @param string $institution_name
 * @return string
 */
function ulms_institution_short_code(string $institution_name): string {
    $name = trim($institution_name);
    if ($name === '') {
        return 'ULMS';
    }
    $words = preg_split('/\s+/', $name, -1, PREG_SPLIT_NO_EMPTY);
    $code = '';
    foreach ($words as $w) {
        $ch = mb_substr($w, 0, 1);
        if (preg_match('/[A-Za-z0-9]/', $ch)) {
            $code .= strtoupper($ch);
        }
        if (mb_strlen($code) >= 4) {
            break;
        }
    }
    return $code !== '' ? $code : 'ULMS';
}

///////////////////////////////////////////////////////////////////////////
// 1. DATABASE SETUP — populated from ULMS root .env
///////////////////////////////////////////////////////////////////////////

$CFG->dbtype    = ulms_env('DB_TYPE', 'mysqli');
$CFG->dblibrary = 'native';
$CFG->dbhost    = ulms_env('DB_HOST', '127.0.0.1');
$CFG->dbname    = ulms_env('DB_NAME', 'ulms');
// PRODUCTION SAFETY: NEVER use the MySQL root account as the application
// DB user.  Always create a dedicated least-privilege account (by convention
// `ulms_rw`) with only the Moodle-required grants on a dedicated database:
//   CREATE DATABASE ulms CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
//   CREATE USER 'ulms_rw'@'%' IDENTIFIED BY '…';
//   GRANT SELECT,INSERT,UPDATE,DELETE,CREATE,ALTER,DROP,INDEX,CREATE TEMPORARY TABLES,LOCK TABLES,CREATE VIEW,SHOW VIEW,TRIGGER,EXECUTE ON ulms.* TO 'ulms_rw'@'%';
//   FLUSH PRIVILEGES;
// The default `ulms_rw` value here is deliberately safe — any .env that
// still references `root` will trigger a PRC-level warning so the override
// is visible during deployment verification.
$CFG->dbuser    = ulms_env('DB_USER', 'ulms_rw');
$CFG->dbpass    = ulms_env('DB_PASSWORD', '');
// Password value handling: if your password contains special characters
// (`#`, `$`, space, `!`, quotes, shell metacharacters) wrap the entire
// value in DOUBLE QUOTES in the .env file so the simple parser treats it
// literally.  Example:
//   DB_PASSWORD="Ab#9z!'pR x$$q*M9"
// NEVER leave passwords unquoted when they contain ` # ` because the parser
// treats whitespace-then-# as an inline-comment marker.
$CFG->prefix    = 'mdl_';
$db_ssl_mode    = (string)ulms_env('DB_SSL_MODE', '');
if ($db_ssl_mode !== '') {
    // Whitelist must match exactly the set supported by Moodle 4.5 native MySQLi
    // driver, see lib/dml/mysqli_native_moodle_database.php $sslmodes.  We mirror
    // that whitelist here so bad values fail fast and loudly at config boot
    // instead of surfacing as cryptic dml_connection_exception errors during
    // the DB driver's real_connect() call.
    $DB_SSL_MODES_ALLOWED = ['require', 'verify-full'];
    $db_ssl_mode = strtolower(trim($db_ssl_mode));
    if (!in_array($db_ssl_mode, $DB_SSL_MODES_ALLOWED, true)) {
        $allowed = implode(', ', $DB_SSL_MODES_ALLOWED);
        $err  = "[ULMS-CONFIG] Invalid DB_SSL_MODE value: '$db_ssl_mode'. ";
        $err .= "Allowed values: $allowed.  ";
        $err .= "Set DB_SSL_MODE=verify-full for DigitalOcean Managed MySQL TLS.";
        error_log($err);
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, str_replace(['[', ']'], ['', ''], $err) . PHP_EOL);
            exit(2);
        }
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        die($err . PHP_EOL);
    }
}
$CFG->dboptions = [
    'dbpersist'           => false,
    'dbsocket'            => false,
    'dbport'              => (string)ulms_env('DB_PORT', ''),
    'dbhandlesoptions'    => false,
    'dbcollation'         => 'utf8mb4_unicode_ci',
    'dbschema'            => '',
    'dbtransactions'      => null,
    'fetchbuffersize'     => 100000,
    'clientcompress'      => false,
    'connecttimeout'      => null,
    'logall'              => false,
    'logslow'             => 0,
];
if ($db_ssl_mode !== '') {
    // Only set ->dboptions['ssl'] when explicitly configured.  An absent key
    // means "use plain TCP / whatever the driver defaults to" so local/dev
    // environments without TLS don't regress.
    $CFG->dboptions['ssl'] = $db_ssl_mode;
}

///////////////////////////////////////////////////////////////////////////
// 2. WEB SITE LOCATION
///////////////////////////////////////////////////////////////////////////

$CFG->wwwroot   = rtrim((string)ulms_env('WWWROOT', (string)ulms_env('APP_URL', 'https://lms.youruniversity.edu.ng')), '/');
if ($CFG->wwwroot === '' || strpos($CFG->wwwroot, 'http') !== 0) {
    $CFG->wwwroot = 'https://lms.youruniversity.edu.ng';
}
$appenv_local = in_array(strtolower((string)ulms_env('APP_ENV', 'production')), ['local', 'dev', 'development', 'testing'], true);
if ($appenv_local) {
    if (strpos($CFG->wwwroot, 'https://') === 0) {
        $CFG->wwwroot = preg_replace('#^https://#', 'http://', $CFG->wwwroot);
    }
    $CFG->sslproxy = false;
    $CFG->sslproxy_ssloffload = false;
    unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO'], $_SERVER['HTTP_X_FORWARDED_SSL'], $_SERVER['HTTP_FRONT_END_HTTPS']);
} else {
    $app_env_prod = in_array(strtolower((string)ulms_env('APP_ENV', 'production')), ['production', 'staging', 'prod'], true);
    $behind_proxy = in_array(strtolower((string)ulms_env('TRUSTED_PROXY', 'cloudflare')), ['cloudflare', '1', 'true', 'yes', 'on', 'nginx'], true);
    if ($app_env_prod && $behind_proxy) {
        $CFG->sslproxy = true;
        $CFG->sslproxy_ssloffload = true;
        $CFG->reverseproxy = true;
        $trusted_raw = (string)ulms_env('TRUSTED_PROXY_IPS', '173.245.48.0/20,103.21.244.0/22,103.22.200.0/22,103.31.4.0/22,141.101.64.0/18,108.162.192.0/18,190.93.240.0/20,188.114.96.0/20,197.234.240.0/22,198.41.128.0/17,162.158.0.0/15,104.16.0.0/13,104.24.0.0/14,172.64.0.0/13,131.0.72.0/22,2400:cb00::/32,2606:4700::/32,2803:f800::/32,2405:b500::/32,2405:8100::/32,2a06:98c0::/29,2c0f:f248::/32');
        if ($trusted_raw !== '') {
            $trusted = array_values(array_filter(array_map('trim', explode(',', $trusted_raw))));
            if (!empty($trusted)) {
                $CFG->trustedproxy = $trusted;
            }
        }
        if (isset($_SERVER['HTTP_CF_CONNECTING_IP']) && filter_var($_SERVER['HTTP_CF_CONNECTING_IP'], FILTER_VALIDATE_IP) !== false) {
            $_SERVER['REMOTE_ADDR'] = $_SERVER['HTTP_CF_CONNECTING_IP'];
        } elseif (isset($_SERVER['HTTP_X_FORWARDED_FOR']) && is_string($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $first = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0];
            $first = trim($first);
            if (filter_var($first, FILTER_VALIDATE_IP) !== false) {
                $_SERVER['REMOTE_ADDR'] = $first;
            }
        }
    } else {
        $CFG->sslproxy = false;
        $CFG->reverseproxy = false;
    }
}
$CFG->dataroot  = (string)ulms_env('MOODLE_DATA_PATH', $appenv_local ? (dirname(__DIR__) . '/moodledata-local') : '/var/lib/moodledata');
if ($appenv_local) {
    $candidate_outside = '/tmp/ulms-moodledata-outside';
    if (is_dir($candidate_outside) && is_writable($candidate_outside) && file_exists($candidate_outside . '/.htaccess')) {
        $CFG->dataroot = $candidate_outside;
    }
}
$CFG->directorypermissions = 02770;
$CFG->filepermissions = 0640;
$CFG->umaskpermissions = 0027;

///////////////////////////////////////////////////////////////////////////
// 3. PHP / ERRORS + ULMS LOG FILE
///////////////////////////////////////////////////////////////////////////

$CFG->debug_developer_use_pretty_exceptions = 0;

$debug = (string)ulms_env('APP_DEBUG', '0');
$display = (string)ulms_env('ULMS_WEB_DEBUG_DISPLAY', '0');
$moodle_cli_mode = (defined('MOODLE_CLI_MODE') && MOODLE_CLI_MODE);
$legacy_cli_mode = (defined('CLI_SCRIPT') && CLI_SCRIPT);
$running_via_cli = $moodle_cli_mode || $legacy_cli_mode || PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg';
if ($running_via_cli) {
    $debug = (string)ulms_env('APP_DEBUG_CLI', (string)ulms_env('ULMS_CLI_DEBUG', '0'));
}
if (in_array(strtolower($debug), ['1', 'true', 'yes', 'on'], true)) {
    @error_reporting(E_ALL);
    $CFG->debug = 38911;
    $CFG->debugdisplay = $running_via_cli ? 1 : 0;
    @ini_set('display_errors', $running_via_cli ? '1' : '0');
    @ini_set('log_errors', '1');
} else {
    @error_reporting(0);
    $CFG->debug = 0;
    $CFG->debugdisplay = 0;
    @ini_set('display_errors', '0');
}

if (empty($CFG->smtphosts)) {
    $CFG->smtphosts = 'localhost:25';
}

@ini_set('display_errors', '0');
@ini_set('display_startup_errors', '0');
@ini_set('html_errors', '0');

$appenv = strtolower((string)ulms_env('APP_ENV', 'local'));
$is_secure_request = (!$appenv_local) && (function_exists('is_https') ? is_https() : ((isset($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off') || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')));
@ini_set('session.cookie_httponly', '1');
@ini_set('session.cookie_samesite', 'Lax');
@ini_set('session.use_only_cookies', '1');
@ini_set('session.use_strict_mode', '1');
if ($is_secure_request || !in_array($appenv, ['local', 'dev', 'development', 'testing'], true)) {
    @ini_set('session.cookie_secure', '1');
    if (!in_array($appenv, ['local', 'dev', 'development'], true)) {
        @ini_set('session.cookie_samesite', 'Strict');
    }
}
if (!isset($CFG->cookie_options) || !is_array($CFG->cookie_options)) {
    $CFG->cookie_options = [];
}
$CFG->cookie_options['httponly'] = true;
$CFG->cookie_options['samesite'] = $is_secure_request ? 'Strict' : 'Lax';
if ($is_secure_request || !in_array($appenv, ['local', 'dev', 'development', 'testing'], true)) {
    $CFG->cookie_options['secure'] = true;
}

if (in_array(strtolower($display), ['1', 'true', 'yes', 'on'], true)) {
    @define('ULMS_SAFE_HANDLER_VISUAL', true);
} else {
    @define('ULMS_SAFE_HANDLER_VISUAL', false);
}
$logfile = (string)ulms_env('ULMS_LOG_FILE', '');
if ($logfile !== '') {
    $logdir = dirname($logfile);
    if (!is_dir($logdir)) {
        @mkdir($logdir, 0777, true);
    }
    @ini_set('error_log', $logfile);
}

///////////////////////////////////////////////////////////////////////////
// 4. RESEND + SMTP (mail transports)
///////////////////////////////////////////////////////////////////////////

$mail_transport = strtolower(trim((string)ulms_env('ULMS_MAIL_TRANSPORT', 'mail')));
$CFG->ulmsmailtransport = ($mail_transport === 'resend') ? 'resend' : 'moodle';
if ($mail_transport === 'resend') {
    $resend_api_key = (string)ulms_env('RESEND_API_KEY', '');
    $resend_from_email = trim((string)ulms_env('RESEND_FROM_EMAIL', 'no-reply@example.com'));
    $resend_from_name  = trim((string)ulms_env('RESEND_FROM_NAME', (string)ulms_env('SMTP_SUPPORT_NAME', 'ULMS Support')));
    $resend_reply_to   = trim((string)ulms_env('ULMS_REPLY_TO', ''));

    // —— ULMS custom Resend API transport (password reset, welcome, provisioning, manual pw reset) ——
    $CFG->resendapikey    = $resend_api_key;
    $CFG->resendfromemail = $resend_from_email !== '' ? $resend_from_email : (string)ulms_env('SMTP_NO_REPLY', '');
    $CFG->resendfromname  = $resend_from_name;
    $CFG->ulmsreplyto     = $resend_reply_to;

    // —— Moodle globals used throughout email_to_user() + support/user-facing pages ——
    $CFG->noreplyaddress   = $CFG->resendfromemail;
    $CFG->supportemail     = trim((string)ulms_env('SMTP_SUPPORT_EMAIL', $CFG->noreplyaddress));
    $CFG->supportname      = $CFG->resendfromname;
    $CFG->emailonlyreplytoname = $resend_reply_to;

    // —— Legacy Moodle SMTP fallback (enrol course welcome, expiry, core pw reset confirmation) ——
    // Resend's SMTP gateway: host smtp.resend.com port 587, user "resend", pass = the API key.
    $CFG->smtphosts = 'smtp.resend.com:587';
    $CFG->smtpuser  = 'resend';
    $CFG->smtppass  = $resend_api_key;
    $CFG->smtpsecure = 'tls';
    $CFG->smtpport   = '587';
} else {
    $CFG->smtphosts = (string)ulms_env('SMTP_HOSTS', '');
    $CFG->smtpuser = (string)ulms_env('SMTP_USER', '');
    $CFG->smtppass = (string)ulms_env('SMTP_PASS', '');
    $CFG->smtpsecure = (string)ulms_env('SMTP_SECURE', 'tls');
    $CFG->smtpport = (string)ulms_env('SMTP_PORT', '587');
    $CFG->noreplyaddress = (string)ulms_env('SMTP_NO_REPLY', '');
    $CFG->supportemail = (string)ulms_env('SMTP_SUPPORT_EMAIL', '');
    $CFG->supportname = (string)ulms_env('SMTP_SUPPORT_NAME', 'ULMS Support');
    $CFG->emailonlyreplytoname = (string)ulms_env('ULMS_REPLY_TO', '');
}

///////////////////////////////////////////////////////////////////////////
// 5. MISC DEFAULTS
///////////////////////////////////////////////////////////////////////////

$CFG->admin = (string)ulms_env('MOODLE_ADMIN', 'admin');
$CFG->preventexecpath = true;
$CFG->curlsecurity = true;
$CFG->themerevcache = 0;
$CFG->lang = 'en';
$CFG->siteidentifier = 'ulms-' . md5(__DIR__ . '|' . $CFG->dbhost . '|' . $CFG->dbname);
$CFG->slasharguments = true;
$CFG->allowthemechangeonurl = false;
$CFG->passwordsaltmain = 'f18bf9b05c517c8198a3ffe21b51f40a89746c30';
$CFG->passwordsaltalt1 = '5ca7cd475ee6969fd6b1d793978be1d7c6ab9a4ae6';
$CFG->passwordpolicy = 1;
$CFG->disableupdatenotifications = true;
$CFG->noemailever = in_array(strtolower((string)ulms_env('APP_ENV', 'local')), ['local', 'dev', 'development', 'testing'], true);
if ($CFG->noemailever && PHP_SAPI === 'cli' && strtolower((string)ulms_env('ULMS_FORCE_EMAIL', '0')) === '1') {
    $CFG->noemailever = false;
}
$CFG->cronclionly = false;
$CFG->pathtophp = PHP_BINARY;
$CFG->branch = 405;
$CFG->release = '4.5+ (ULMS)';

///////////////////////////////////////////////////////////////////////////
// 6. MOODLE BOOT
///////////////////////////////////////////////////////////////////////////

define('CFG_DIRROOT_CONST', __DIR__);

$CFG_vendor_autoload = __DIR__ . '/vendor/autoload.php';
if (is_file($CFG_vendor_autoload) && is_readable($CFG_vendor_autoload)) {
    require_once($CFG_vendor_autoload);
}
unset($CFG_vendor_autoload);

require_once(__DIR__ . '/lib/setup.php');

///////////////////////////////////////////////////////////////////////////
// 7. ULMS INSTITUTIONAL BRANDING OVERRIDES (post setup.php — runs after
// mdl_config is loaded so DB values can be overridden by env).  Wrapped
// in a defensive try/catch so any undefined-property edge case can never
// break the bootstrap (the default site names are an acceptable fallback).
///////////////////////////////////////////////////////////////////////////

try {
    $ULMS_GET = static function (string $key, $default = '') {
        global $CFG;
        if (is_array($CFG)) {
            return $CFG[$key] ?? $default;
        }
        if (is_object($CFG)) {
            if (property_exists($CFG, $key) || isset($CFG->{$key})) {
                return $CFG->{$key};
            }
            // Magic CFG access: trigger default via isset/read only if supported.
            $val = $CFG->{$key} ?? null;
            return $val ?? $default;
        }
        return $default;
    };
    $ULMS_SET = static function (string $key, $value): void {
        global $CFG;
        if (is_array($CFG)) {
            $CFG[$key] = $value;
        } elseif (is_object($CFG)) {
            $CFG->{$key} = $value;
        }
    };
    $ULMS_MATCHES_DEFAULT = static function ($value): bool {
        $value = (string)$value;
        if ($value === '') {
            return true;
        }
        if (stripos($value, 'ULMS') === 0) {
            return true;
        }
        if (stripos($value, 'your university') !== false) {
            return true;
        }
        return false;
    };

    $ULMS_INST_NAME = trim((string)ulms_institution_cascade(
        'NAME',
        ['BELLS_INSTITUTION_NAME', 'ULMS_SITENAME'],
        'BELLS UNIVERSITY OF TECHNOLOGY'
    ));
    if ($ULMS_INST_NAME !== '') {
        if ($ULMS_MATCHES_DEFAULT($ULMS_GET('sitename'))) {
            $ULMS_SET('sitename', $ULMS_INST_NAME);
        }
        if ($ULMS_MATCHES_DEFAULT($ULMS_GET('fullname'))) {
            $ULMS_SET('fullname', $ULMS_INST_NAME);
        }
    }
    $ULMS_INST_SHORT = trim((string)ulms_institution_cascade(
        'SHORT_NAME',
        ['BELLS_INSTITUTION_SHORT', 'ULMS_SHORTNAME'],
        ulms_institution_short_code($ULMS_INST_NAME)
    ));
    if ($ULMS_INST_SHORT !== '' && $ULMS_MATCHES_DEFAULT($ULMS_GET('shortname'))) {
        $ULMS_SET('shortname', $ULMS_INST_SHORT);
    }
    unset($ULMS_GET, $ULMS_SET, $ULMS_MATCHES_DEFAULT, $ULMS_INST_NAME, $ULMS_INST_SHORT);
} catch (\Throwable $e) {
    @error_log('[ULMS-BRANDING-OVERRIDE-SKIP] ' . $e->getMessage());
}

///////////////////////////////////////////////////////////////////////////
// 8. ULMS SAFE ERROR HANDLER INSTALLATION (FINAL LAYER — overrides any moodle
// default handlers. Executes AFTER setup.php so psr-4 autoloader is live.
///////////////////////////////////////////////////////////////////////////

if (!(defined('PHPUNIT_TEST') && PHPUNIT_TEST) && !(defined('BEHAT_TEST') && BEHAT_TEST)) {
    try {
        require_once(__DIR__ . '/local/ulms_auth/classes/local/error/ulms_safe_error_handler.php');
        \local_ulms_auth\local\error\ulms_safe_error_handler::register();
    } catch (\Throwable $e) {
        @error_log('[ULMS-HANDLER-INSTALL-FAIL] ' . $e->getMessage());
    }
}
