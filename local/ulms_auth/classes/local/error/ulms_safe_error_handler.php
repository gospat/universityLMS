<?php
namespace local_ulms_auth\local\error;

defined('MOODLE_INTERNAL') || die();

final class ulms_safe_error_handler {

    private const SECRET_KEY_PATTERN = '/(PASSWORD|SECRET|TOKEN|KEY|PRIVATE|PASS|SMTP_|AUTH|OAUTH|DATABASE|CREDENTIAL|BEARER|COOKIE|SESSION|SALT|NONCE|APITOKEN|ACCESSTOKEN|REFRESHTOKEN|CLIENTSECRET|CLIENT_ID|CLIENT_SECRET|DBPASS|DB_USER|DB_PASSWORD|DBPASSWD|APPLICATION_KEY|APPLICATION_SECRET|CONSUMER_KEY|CONSUMER_SECRET)/i';

    /**
     * Keys that carry personally identifiable information. Redacted by key name
     * in addition to the credential pattern, so a payload cannot leak PI simply
     * because the key is not itself a credential.
     */
    private const PI_KEY_PATTERN = '/(email|e[_-]?mail|idnumber|id[_-]?number|phone|telephone|mobile|address|ssn|passport|dateofbirth|date[_-]?of[_-]?birth|dob)/i';

    /** Maximum recursion depth honoured while sanitising a diagnostic payload. */
    private const MAX_SCRUB_DEPTH = 12;

    private const REDACTED = '[REDACTED]';

    private const FATAL_ERROR_TYPES = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR];

    private static bool $registered = false;

    public static function register(): void {
        if (self::$registered) {
            return;
        }
        self::$registered = true;

        set_exception_handler([self::class, 'handle_exception']);
        set_error_handler([self::class, 'handle_error'], E_ALL | E_STRICT);
        register_shutdown_function([self::class, 'shutdown_handler_catch_fatal']);
    }

    public static function emit_http_response(int $httpcode, string $logmsg = '', ?string $errorid = null): void {
        if (self::is_cli_context()) {
            fwrite(STDERR, "ULMS HTTP " . $httpcode . ": " . ($logmsg !== '' ? self::scrub_string_secrets($logmsg) : 'no details') . PHP_EOL);
            exit(1);
        }
        $id = $errorid ?? self::generate_error_id();
        if ($logmsg !== '') {
            @error_log('[ULMS-HTTP-' . $httpcode . '-' . $id . '] ' . self::scrub_string_secrets($logmsg));
        }
        if (self::is_ajax_request()) {
            self::render_json_and_exit($id, $httpcode);
            return;
        }
        self::render_branded_page_and_exit($httpcode, $id, null);
    }

    private static function is_cli_context(): bool {
        return defined('CLI_SCRIPT') && CLI_SCRIPT;
    }

    private static function is_ajax_request(): bool {
        if (defined('AJAX_SCRIPT') && AJAX_SCRIPT) {
            return true;
        }
        $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
        if (stripos($accept, 'application/json') !== false) {
            return true;
        }
        $xhr = $_SERVER['HTTP_X_REQUESTED_WITH'] ?? '';
        if (strtolower($xhr) === 'xmlhttprequest') {
            return true;
        }
        return false;
    }

    private static function is_visual_dev_mode(): bool {
        return defined('ULMS_SAFE_HANDLER_VISUAL') && ULMS_SAFE_HANDLER_VISUAL;
    }

    private static function generate_error_id(): string {
        return substr(bin2hex(random_bytes(5)), 0, 8);
    }

    /**
     * Returns whether a payload key names a credential or personally identifiable data.
     *
     * @param string $key Payload key.
     * @return bool
     */
    private static function is_sensitive_key(string $key): bool {
        return (bool)preg_match(self::SECRET_KEY_PATTERN, $key)
            || (bool)preg_match(self::PI_KEY_PATTERN, $key);
    }

    public static function scrub_secrets(mixed &$data, int $depth = 0): void {
        if ($depth > self::MAX_SCRUB_DEPTH) {
            $data = self::REDACTED;
            return;
        }
        if (is_array($data)) {
            foreach ($data as $key => &$value) {
                if (is_string($key) && self::is_sensitive_key($key)) {
                    $data[$key] = self::REDACTED;
                } else {
                    self::scrub_secrets($value, $depth + 1);
                }
            }
            unset($value);
            return;
        }
        if (is_object($data)) {
            $arr = (array)$data;
            self::scrub_secrets($arr, $depth + 1);
            if (!is_array($arr)) {
                $data = self::REDACTED;
                return;
            }
            foreach (array_keys($arr) as $k) {
                if (str_starts_with($k, "\x00")) {
                    $realkey = substr($k, strrpos($k, "\x00") + 1);
                } else {
                    $realkey = $k;
                }
                if (self::is_sensitive_key($realkey) && property_exists($data, $realkey)) {
                    try {
                        $rf = new \ReflectionProperty($data, $realkey);
                        if (!$rf->isPublic()) {
                            $rf->setAccessible(true);
                        }
                        $rf->setValue($data, self::REDACTED);
                    } catch (\Throwable $_e) {
                        $data->$realkey = self::REDACTED;
                    }
                }
            }
            return;
        }
    }

    /**
     * Removes credentials and personal data from free text before it is written anywhere.
     *
     * Two passes are applied: known secret values (environment and configured
     * database/SMTP credentials) are substituted first, then structural
     * credentials embedded in the text (query-string parameters, form values,
     * Authorization/Bearer tokens and cookie headers) are redacted by pattern.
     * The second pass matters because an exception message is free text and can
     * embed a credential that was never a named key and never a known value.
     *
     * @param string $text Input text.
     * @return string Text with credentials and personal data redacted.
     */
    public static function scrub_string_secrets(string $text): string {
        try {
            $text = self::redact_known_secret_values($text);
            return self::redact_embedded_credentials($text);
        } catch (\Throwable $_) {
            // Never fail open: if scrubbing cannot complete, disclose nothing.
            return self::REDACTED;
        }
    }

    private static function redact_known_secret_values(string $text): string {
        $secrets = self::collect_known_secret_values();
        if (empty($secrets)) {
            return $text;
        }
        foreach ($secrets as $secret) {
            if ($secret === '' || $secret === '0') {
                continue;
            }
            if (strlen($secret) < 4) {
                continue;
            }
            $text = str_replace($secret, self::REDACTED, $text);
        }
        return $text;
    }

    /**
     * Redacts structural credentials embedded in free text.
     *
     * @param string $text Input text.
     * @return string Text with embedded credentials redacted.
     */
    private static function redact_embedded_credentials(string $text): string {
        $patterns = [
            // Query-string / form parameters that normally carry a credential.
            '/((?:[?&;]|\b)(?:password|passwd|pwd|token|access[_-]?token|refresh[_-]?token|id[_-]?token|sesskey|session[_-]?id|sid|auth|api[_-]?key|apikey|client[_-]?secret|secret|code|key)=)[^&\s"\']+/i',
            // Authorization header (Basic/Bearer/Digest ...).
            '/(authorization\s*:\s*)(?:basic|bearer|digest)?\s*\S+/i',
            // Bearer token anywhere.
            '/(bearer\s+)[A-Za-z0-9\-._~+\/]+=*/i',
            // Cookie and Set-Cookie headers.
            '/((?:set-)?cookie\s*:\s*).*/i',
        ];
        foreach ($patterns as $pattern) {
            $result = preg_replace($pattern, '${1}' . self::REDACTED, $text);
            if ($result !== null) {
                $text = $result;
            }
        }
        // Email addresses are personal data and can appear in free text without
        // a credential-style key, so they are redacted unconditionally.
        $result = preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', self::REDACTED, $text);
        if ($result !== null) {
            $text = $result;
        }
        return $text;
    }

    /**
     * Returns a fully sanitised deep copy of a diagnostic payload.
     *
     * Sanitisation happens before serialisation so that a producer can pass raw
     * context without any credential or personal data reaching the output. The
     * traversal is bounded and cycle-safe, and it never fails open: if the
     * structure cannot be processed the value is replaced with the redaction
     * marker rather than being emitted raw.
     *
     * @param mixed $data Payload to sanitise.
     * @return mixed Sanitised copy.
     */
    public static function sanitize_diagnostic_context(mixed $data): mixed {
        try {
            return self::sanitize_diagnostic_value($data, 0);
        } catch (\Throwable $_) {
            return self::REDACTED;
        }
    }

    private static function sanitize_diagnostic_value(mixed $data, int $depth): mixed {
        if ($depth > self::MAX_SCRUB_DEPTH) {
            return self::REDACTED;
        }
        if (is_string($data)) {
            return self::scrub_string_secrets($data);
        }
        if (is_array($data)) {
            $out = [];
            foreach ($data as $key => $value) {
                if (is_string($key) && self::is_sensitive_key($key)) {
                    $out[$key] = self::REDACTED;
                } else {
                    $out[$key] = self::sanitize_diagnostic_value($value, $depth + 1);
                }
            }
            return $out;
        }
        if (is_object($data)) {
            $out = [];
            foreach ((array)$data as $rawkey => $value) {
                $rawkey = (string)$rawkey;
                $key = str_contains($rawkey, "\x00") ? substr($rawkey, strrpos($rawkey, "\x00") + 1) : $rawkey;
                if (self::is_sensitive_key($key)) {
                    $out[$key] = self::REDACTED;
                } else {
                    $out[$key] = self::sanitize_diagnostic_value($value, $depth + 1);
                }
            }
            return $out;
        }
        if (is_resource($data)) {
            return '[resource]';
        }
        return $data;
    }

    /**
     * Emits a sanitised [ULMS_PORTAL_ERROR] operational diagnostic record.
     *
     * Producers that can run before (or without) the dashboard logging helper
     * route their failure payload here so exception details are sanitised by
     * the same shared redaction mechanism instead of being written raw. The
     * stable $location identifier is always preserved for correlation, and the
     * function never fails open: if the payload cannot be sanitised the message
     * is replaced rather than disclosed.
     *
     * @param \Throwable $exception Failure being reported.
     * @param string $location Stable component identifier for correlation.
     * @param array $extradata Additional non-sensitive operational context.
     * @return void
     */
    public static function log_portal_error(\Throwable $exception, string $location, array $extradata = []): void {
        try {
            $payload = [
                'location' => $location,
                'type' => get_class($exception),
                'code' => $exception->getCode(),
                'line' => $exception->getLine(),
                'file' => $exception->getFile(),
                'message' => $exception->getMessage(),
                'extra' => $extradata,
            ];
            $payload = self::sanitize_diagnostic_context($payload);
            $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($json === false) {
                $json = '{"location":"' . $location . '","message":"' . self::REDACTED . '"}';
            }
            error_log('[ULMS_PORTAL_ERROR] ' . $json);
        } catch (\Throwable $_) {
            @error_log('[ULMS_PORTAL_ERROR] {"location":"' . $location . '","message":"' . self::REDACTED . '"}');
        }
    }

    private static function collect_known_secret_values(): array {
        $out = [];

        $sources = [];
        if (isset($_ENV) && is_array($_ENV)) {
            $sources[] = $_ENV;
        }
        if (isset($_SERVER) && is_array($_SERVER)) {
            $sources[] = $_SERVER;
        }
        if (function_exists('getenv')) {
            $environment = getenv();
            if (is_array($environment)) {
                $sources[] = $environment;
            }
        }
        foreach ($sources as $source) {
            foreach ($source as $k => $v) {
                if (is_string($k) && is_string($v) && preg_match(self::SECRET_KEY_PATTERN, $k)) {
                    $out[] = $v;
                }
            }
        }

        global $CFG;
        if (isset($CFG) && is_object($CFG)) {
            foreach (['dbpass', 'smtppass'] as $property) {
                if (isset($CFG->$property) && is_string($CFG->$property)) {
                    $out[] = $CFG->$property;
                }
            }
            if (isset($CFG->forced_plugin_settings) && is_array($CFG->forced_plugin_settings)) {
                self::collect_secret_values_from_config($CFG->forced_plugin_settings, $out);
            }
        }

        return array_values(array_unique(array_filter($out, 'is_string')));
    }

    private static function collect_secret_values_from_config(array $config, array &$out, int $depth = 0): void {
        if ($depth > 6) {
            return;
        }
        foreach ($config as $key => $value) {
            if (is_array($value)) {
                self::collect_secret_values_from_config($value, $out, $depth + 1);
            } elseif (is_string($key) && is_string($value) && preg_match(self::SECRET_KEY_PATTERN, $key)) {
                $out[] = $value;
            }
        }
    }

    private static function write_full_details_to_log(string $errorid, string $level, string $message, ?\Throwable $ex = null, array $extra = []): void {
        try {
            $record = self::build_diagnostic_record($errorid, $level, $message, $ex, $extra);

            $logline = '[ULMS-ERR-' . $errorid . '] ' . strtoupper($level) . ': ' . $record['description']
                . ' | COMPONENT=' . ($record['component'] ?? 'unknown')
                . ' | CLASS=' . ($record['ex_class'] ?? 'none')
                . ' | CODE=' . ($record['ex_code'] ?? '0')
                . ' | FILE=' . ($record['ex_file'] ?? '?')
                . ':' . ($record['ex_line'] ?? '0');
            error_log($logline);

            $json = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($json === false) {
                $json = '{"errorid":"' . $errorid . '","note":"structured record could not be encoded"}';
            }
            error_log('[ULMS-ERR-' . $errorid . '-FULL] ' . $json);
        } catch (\Throwable $_) {
            @error_log('[ULMS-ERR-' . $errorid . '-FALLBACK] ' . strtoupper($level) . ': ' . self::scrub_string_secrets($message));
        }
    }

    /**
     * Builds the minimal, allow-listed diagnostic record written for an error.
     *
     * The record deliberately excludes environment arrays, the Moodle config
     * object, request bodies, cookies and session contents. Only an identifier,
     * a classification, a sanitised description and strictly necessary
     * operational context are included; `$extra` is sanitised before it is
     * serialised because callers may pass arbitrary context.
     *
     * @param string $errorid Correlation id.
     * @param string $level Severity label.
     * @param string $message Free-text description (sanitised before output).
     * @param \Throwable|null $ex Optional exception.
     * @param array $extra Optional caller context (sanitised before output).
     * @return array
     */
    private static function build_diagnostic_record(string $errorid, string $level, string $message, ?\Throwable $ex, array $extra): array {
        return [
            'errorid' => $errorid,
            'time' => date('c'),
            'severity' => $level,
            'component' => self::derive_component($ex ? $ex->getFile() : null),
            'ex_class' => $ex ? get_class($ex) : null,
            'ex_code' => $ex ? (int)$ex->getCode() : null,
            'ex_file' => $ex ? self::shorten_path($ex->getFile()) : null,
            'ex_line' => $ex ? $ex->getLine() : null,
            'description' => self::scrub_string_secrets($message),
            'context' => self::build_operational_context(),
            'extra' => self::sanitize_diagnostic_context($extra),
        ];
    }

    /**
     * Returns strictly necessary, non-sensitive operational context.
     *
     * @return array
     */
    private static function build_operational_context(): array {
        $context = ['sapi' => PHP_SAPI];

        if (self::is_cli_context()) {
            $argv = $_SERVER['argv'] ?? [];
            if (is_array($argv) && isset($argv[0]) && is_string($argv[0])) {
                $context['script'] = basename($argv[0]);
            } elseif (isset($_SERVER['SCRIPT_NAME']) && is_string($_SERVER['SCRIPT_NAME'])) {
                $context['script'] = basename($_SERVER['SCRIPT_NAME']);
            }
            return $context;
        }

        if (isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD'])) {
            $context['method'] = $_SERVER['REQUEST_METHOD'];
        }
        $uri = $_SERVER['REQUEST_URI'] ?? '';
        if (is_string($uri) && $uri !== '') {
            $parts = explode('?', $uri, 2);
            $context['path'] = self::scrub_string_secrets($parts[0]);
            if (isset($parts[1]) && $parts[1] !== '') {
                $context['query'] = self::scrub_string_secrets($parts[1]);
            }
        }
        $context['userid'] = (isset($GLOBALS['USER']) && is_object($GLOBALS['USER']) && isset($GLOBALS['USER']->id))
            ? (int)$GLOBALS['USER']->id
            : 0;
        if (function_exists('getremoteaddr')) {
            try {
                $ip = getremoteaddr();
                if (is_string($ip) && $ip !== '') {
                    // Stored hashed: correlates requests without recording the address.
                    $context['ip_sha'] = substr(hash('sha256', 'ulms-diagnostic|' . $ip), 0, 16);
                }
            } catch (\Throwable $_) {
                // IP is optional context; a failure here must not affect logging.
            }
        }
        return $context;
    }

    /**
     * Derives a component name (e.g. `local/ulms_auth`) from a source file path.
     *
     * @param string|null $file Absolute source path.
     * @return string|null
     */
    private static function derive_component(?string $file): ?string {
        if (!is_string($file) || $file === '') {
            return null;
        }
        $root = defined('CFG_DIRROOT_CONST') ? rtrim(CFG_DIRROOT_CONST, '/') : '';
        if ($root !== '' && str_starts_with($file, $root . '/')) {
            $segments = explode('/', substr($file, strlen($root) + 1));
            $pluginroots = ['local', 'theme', 'mod', 'blocks', 'auth', 'enrol', 'filter', 'report', 'tool', 'question', 'message', 'repository', 'portfolio', 'grade', 'availability', 'backup'];
            if (count($segments) >= 2 && in_array($segments[0], $pluginroots, true)) {
                return $segments[0] . '/' . $segments[1];
            }
            return $segments[0];
        }
        return basename($file);
    }

    private static function sanitize_stack_for_web(?\Throwable $ex, int $maxframes = 24): array {
        $frames = [];
        if (!$ex) {
            return $frames;
        }
        foreach ($ex->getTrace() as $i => $f) {
            if ($i >= $maxframes) {
                break;
            }
            $file = $f['file'] ?? '(unknown)';
            $line = $f['line'] ?? 0;
            $func = $f['function'] ?? '(closure)';
            $class = $f['class'] ?? '';
            $type = $f['type'] ?? '';
            $sig = ($class ? $class . $type : '') . $func . '()';
            $file = self::shorten_path($file);
            $frames[] = ['#'.$i, $sig, $file . ':' . $line];
        }
        return $frames;
    }

    private static function shorten_path(string $p): string {
        if (defined('CFG_DIRROOT_CONST')) {
            $root = CFG_DIRROOT_CONST;
        } else {
            // Walk up from this file looking for the Moodle root. The walk must
            // terminate even when no ancestor is named "moodle" (for example the
            // CI checkout /home/runner/work/<repo>/<repo>). Without a no-progress
            // guard, dirname('/') returns '/' forever and the error handler loops
            // indefinitely instead of rendering.
            $root = __DIR__;
            while (basename($root) !== 'moodle') {
                $parent = dirname($root);
                if ($parent === $root || $parent === '' || $parent === '.') {
                    $root = '';
                    break;
                }
                $root = $parent;
            }
        }
        if ($root !== '' && $root !== '/' && str_starts_with($p, $root)) {
            return '[MOODLE_ROOT]' . substr($p, strlen($root));
        }
        $home = $_SERVER['HOME'] ?? '';
        if (is_string($home) && $home !== '' && str_starts_with($p, $home)) {
            return '[HOME]' . substr($p, strlen($home));
        }
        return $p;
    }

    public static function handle_exception(\Throwable $e): void {
        self::render_and_exit($e);
    }

    public static function handle_error(int $errno, string $errstr, string $errfile, int $errline): bool {
        $fatals = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR];
        if (in_array($errno, $fatals, true)) {
            $wrapped = new \ErrorException($errstr, 0, $errno, $errfile, $errline);
            self::render_and_exit($wrapped);
            return true;
        }

        // Respect PHP error suppression (@), severity masks and the effective
        // error_reporting() level before emitting any custom diagnostic record.
        // PHP still invokes a user error handler for @-suppressed diagnostics:
        // under suppression error_reporting() is reduced to the non-suppressible
        // fatal mask, so this check is false for suppressed warnings/notices and
        // no ULMS diagnostic is produced. Unsuppressed errors remain observable,
        // and genuine errors are never discarded while reporting is enabled.
        if (!(error_reporting() & $errno)) {
            return false;
        }

        $severity = match ($errno) {
            E_WARNING, E_CORE_WARNING, E_COMPILE_WARNING, E_USER_WARNING => 'warning',
            E_NOTICE, E_USER_NOTICE => 'notice',
            E_STRICT => 'strict',
            E_DEPRECATED, E_USER_DEPRECATED => 'deprecated',
            default => 'info',
        };
        $mini = "[PHP-" . strtoupper($severity) . "] " . self::shorten_path($errfile) . ":$errline " . self::scrub_string_secrets($errstr);
        @error_log($mini);
        return true;
    }

    public static function shutdown_handler_catch_fatal(): void {
        $err = error_get_last();
        if ($err === null) {
            return;
        }
        if (!in_array($err['type'], self::FATAL_ERROR_TYPES, true)) {
            return;
        }
        if (self::is_cli_context()) {
            return;
        }
        while (ob_get_level() > 0) {
            // Guard against a non-removable buffer spinning this loop forever;
            // mirrors lib/setup.php "Prevent infinite loop when buffer can not be closed".
            if (!@ob_end_clean()) {
                break;
            }
        }
        $wrapped = new \ErrorException($err['message'], 0, $err['type'], $err['file'], $err['line']);
        self::render_and_exit($wrapped, true);
    }

    private static function render_and_exit(\Throwable $ex, bool $fromshutdown = false): void {
        global $DB;
        try {
            if (isset($DB) && is_object($DB) && method_exists($DB, 'set_debug')) {
                $DB->set_debug(0);
            }
        } catch (\Throwable $_) {
        }
        try {
            if (function_exists('abort_all_db_transactions')) {
                @abort_all_db_transactions();
            }
        } catch (\Throwable $_) {
        }

        if (self::is_cli_context()) {
            self::render_cli_and_exit($ex);
            return;
        }

        $errorid = self::generate_error_id();
        self::write_full_details_to_log($errorid, 'exception', $ex->getMessage(), $ex, [
            'fromshutdown' => $fromshutdown,
        ]);

        if (self::is_ajax_request()) {
            self::render_json_and_exit($errorid, 500);
            return;
        }

        $httpcode = self::http_code_for_exception($ex);
        self::render_branded_page_and_exit($httpcode, $errorid, $ex);
    }

    private static function extract_user_message(\Throwable $ex): string {
        if ($ex instanceof \moodle_exception) {
            try {
                $main = $ex->getMessage();
                return $main ?: 'A system error occurred.';
            } catch (\Throwable $_e) {
                return 'A system error occurred.';
            }
        }
        return 'A system error occurred. Please retry.';
    }

    private static function http_code_for_exception(\Throwable $ex): int {
        if ($ex instanceof \required_capability_exception) {
            return 403;
        }
        if ($ex instanceof \moodle_exception) {
            $ec = strtolower((string)($ex->errorcode ?? ''));
            if (str_contains($ec, 'notfound') || str_contains($ec, 'missing') || str_contains($ec, 'invalidroute')) {
                return 404;
            }
            if (str_contains($ec, 'requirelogin') || str_contains($ec, 'nopermission') || str_contains($ec, 'accessdenied')) {
                return 403;
            }
        }
        return 500;
    }

    private static function render_cli_and_exit(\Throwable $e): void {
        $errid = self::generate_error_id();
        self::write_full_details_to_log($errid, 'exception', $e->getMessage(), $e, ['sapi' => PHP_SAPI]);
        fwrite(STDERR, "ULMS Error [$errid]: " . self::scrub_string_secrets($e->getMessage()) . PHP_EOL);
        fwrite(STDERR, "  in " . self::shorten_path($e->getFile()) . ":" . $e->getLine() . PHP_EOL);
        $trace = self::sanitize_stack_for_web($e, 50);
        foreach ($trace as $f) {
            fwrite(STDERR, "  " . $f[0] . " " . $f[1] . " @ " . $f[2] . PHP_EOL);
        }
        exit(1);
    }

    private static function render_json_and_exit(string $errorid, int $httpcode): void {
        @header_remove('Content-Length');
        @http_response_code($httpcode);
        @header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'error' => true,
            'message' => 'A system error occurred. Please retry.',
            'ref' => $errorid,
        ], JSON_UNESCAPED_SLASHES);
        exit(1);
    }

    /**
     * Resolve institution branding values with extreme safety: use config.php
     * cascade helpers when they are available (normal flow), otherwise fall
     * back to neutral compile-time defaults so the error handler continues to
     * function even if triggered before Moodle/config.php bootstraps.
     *
     * @return array{name:string,short:string,footer:string}
     */
    private static function resolve_branding(): array {
        $generic_name = 'Your University';
        if (function_exists('ulms_institution_cascade')) {
            $name = ulms_institution_cascade('NAME', [
                'ULMS_DEFAULT_SUPPORT_NAME',
                'SMTP_SUPPORT_NAME',
                'RESEND_FROM_NAME',
            ], $generic_name);
        } else {
            $name = (string)(($_ENV['INSTITUTION_NAME'] ?? getenv('INSTITUTION_NAME')) ?: $generic_name);
        }
        if (function_exists('ulms_env')) {
            $short_override = (string)ulms_env('INSTITUTION_SHORT_CODE', '');
            $footer_override = (string)ulms_env('INSTITUTION_FOOTER', '');
        } else {
            $short_override = (string)(($_ENV['INSTITUTION_SHORT_CODE'] ?? getenv('INSTITUTION_SHORT_CODE')) ?: '');
            $footer_override = (string)(($_ENV['INSTITUTION_FOOTER'] ?? getenv('INSTITUTION_FOOTER')) ?: '');
        }
        if ($short_override !== '') {
            $short = $short_override;
        } elseif (function_exists('ulms_institution_short_code')) {
            $short = ulms_institution_short_code($name);
        } else {
            $words = preg_split('/\s+/', trim($name), -1, PREG_SPLIT_NO_EMPTY);
            $s = '';
            foreach ((array)$words as $w) {
                $c = mb_substr($w, 0, 1);
                if (preg_match('/[A-Za-z0-9]/', $c)) {
                    $s .= strtoupper($c);
                }
                if (mb_strlen($s) >= 4) {
                    break;
                }
            }
            $short = $s !== '' ? $s : 'ULMS';
        }
        if ($footer_override !== '') {
            $footer = $footer_override;
        } else {
            $footer = '© ' . $name . ' — All rights reserved. ULMS Platform.';
        }
        return [
            'name'   => $name,
            'short'  => $short,
            'footer' => $footer,
        ];
    }

    private static function render_branded_page_and_exit(int $httpcode, string $errorid, ?\Throwable $ex): void {
        while (ob_get_level() > 0) {
            // Guard against a non-removable buffer spinning this loop forever;
            // mirrors lib/setup.php "Prevent infinite loop when buffer can not be closed".
            if (!@ob_end_clean()) {
                break;
            }
        }
        $branding = self::resolve_branding();
        $brand_name_html = htmlspecialchars($branding['name'], ENT_QUOTES, 'UTF-8');
        $brand_short_html = htmlspecialchars($branding['short'], ENT_QUOTES, 'UTF-8');
        $brand_footer_html = htmlspecialchars($branding['footer'], ENT_QUOTES, 'UTF-8');
        @header_remove('Content-Length');
        @http_response_code($httpcode);
        @header('Content-Type: text/html; charset=utf-8');
        @header('X-Content-Type-Options: nosniff');
        @header('X-Frame-Options: DENY');
        @header('Referrer-Policy: no-referrer');

        $brandnavy = '#0f4c81';
        $brandnavydark = '#0a3a63';
        $muted = '#64748b';
        $border = '#e2e8f0';

        if ($httpcode === 404) {
            $title = 'Page not found';
            $emoji = '🔍';
            $headline = 'We couldn\'t find that page';
            $subhead = 'The page you are looking for may have been moved, renamed, or it never existed.';
        } elseif ($httpcode === 403) {
            $title = 'Access denied';
            $emoji = '🔒';
            $headline = 'You don\'t have permission to access this page';
            $subhead = 'If you believe this is a mistake, please contact your administrator or the ULMS support team.';
        } else {
            $title = 'Something went wrong';
            $emoji = '🛠️';
            $headline = 'Something went wrong on our end';
            $subhead = 'Our team has been notified. If the issue persists please contact support and reference the error ID below.';
        }

        $devstack = '';
        if (self::is_visual_dev_mode() && $ex !== null) {
            $frames = self::sanitize_stack_for_web($ex, 40);
            $rows = '';
            foreach ($frames as $f) {
                $rows .= '<tr><td style="padding:8px 12px;border-bottom:1px solid ' . $border . ';color:#334155;white-space:nowrap">' . htmlspecialchars($f[0]) . '</td>'
                    . '<td style="padding:8px 12px;border-bottom:1px solid ' . $border . ';color:#0f172a;font-family:ui-monospace,monospace;font-size:13px">' . htmlspecialchars($f[1]) . '</td>'
                    . '<td style="padding:8px 12px;border-bottom:1px solid ' . $border . ';color:' . $muted . ';font-family:ui-monospace,monospace;font-size:13px">' . htmlspecialchars($f[2]) . '</td></tr>';
            }
            $exmsg = htmlspecialchars(self::scrub_string_secrets($ex->getMessage()));
            $exfile = htmlspecialchars(self::shorten_path($ex->getFile()) . ':' . $ex->getLine());
            $exclass = htmlspecialchars(get_class($ex));
            $devstack = <<<HTML
<div style="margin-top:40px;text-align:left">
  <div style="display:flex;align-items:center;gap:8px;margin-bottom:12px">
    <span style="font-family:ui-monospace,monospace;font-size:11px;letter-spacing:.08em;background:#f1f5f9;color:$brandnavy;padding:4px 10px;border-radius:999px;font-weight:600;text-transform:uppercase">Local Dev Only — Sanitized Stack</span>
    <span style="font-family:ui-monospace,monospace;color:$muted;font-size:12px">No globals, no secrets, no env dump.</span>
  </div>
  <div style="background:#f8fafc;border:1px solid $border;border-radius:8px;padding:16px;margin-bottom:12px">
    <div style="font-weight:600;color:#0f172a;font-family:ui-monospace,monospace;font-size:13px;margin-bottom:6px">$exclass</div>
    <div style="color:#1e293b;font-size:14px;line-height:1.5;margin-bottom:6px">$exmsg</div>
    <div style="font-family:ui-monospace,monospace;color:$muted;font-size:12px">$exfile</div>
  </div>
  <div style="background:#ffffff;border:1px solid $border;border-radius:8px;overflow:auto;max-height:520px">
    <table style="width:100%;border-collapse:collapse;font-size:13px">
      <thead>
        <tr style="background:#f1f5f9">
          <th style="padding:10px 12px;text-align:left;font-size:11px;letter-spacing:.04em;color:$muted;text-transform:uppercase;font-weight:600;position:sticky;top:0;background:#f1f5f9">#</th>
          <th style="padding:10px 12px;text-align:left;font-size:11px;letter-spacing:.04em;color:$muted;text-transform:uppercase;font-weight:600;position:sticky;top:0;background:#f1f5f9">Call</th>
          <th style="padding:10px 12px;text-align:left;font-size:11px;letter-spacing:.04em;color:$muted;text-transform:uppercase;font-weight:600;position:sticky;top:0;background:#f1f5f9">Location</th>
        </tr>
      </thead>
      <tbody>$rows</tbody>
    </table>
  </div>
</div>
HTML;
        }

        $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>$title — ULMS</title>
<style>
  *{box-sizing:border-box}
  body{margin:0;padding:0;font-family:ui-sans-serif,system-ui,-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;color:#0f172a;background:#f8fafc;-webkit-font-smoothing:antialiased}
  .wrap{min-height:100vh;display:flex;flex-direction:column}
  .hd{background:$brandnavy;color:#fff;padding:16px 24px;box-shadow:0 1px 0 rgba(0,0,0,.04)}
  .hd-in{max-width:1100px;margin:0 auto;display:flex;align-items:center;gap:12px}
  .logo{width:32px;height:32px;border-radius:8px;background:rgba(255,255,255,.14);display:flex;align-items:center;justify-content:center;font-weight:800;font-size:14px;letter-spacing:.02em;color:#fff}
  .brand{font-weight:700;font-size:16px;letter-spacing:.01em}
  .brand small{display:block;font-weight:400;font-size:11px;opacity:.75;letter-spacing:.1em;text-transform:uppercase;margin-top:2px}
  .mn{flex:1;display:flex;align-items:center;justify-content:center;padding:48px 24px}
  .card{max-width:640px;width:100%;background:#fff;border:1px solid $border;border-radius:12px;padding:40px 32px;text-align:center;box-shadow:0 1px 2px rgba(15,23,42,.04)}
  .emo{font-size:44px;line-height:1;margin-bottom:16px}
  .code{display:inline-block;font-family:ui-monospace,monospace;font-size:12px;letter-spacing:.12em;background:$brandnavy;color:#fff;padding:6px 14px;border-radius:999px;font-weight:700;margin-bottom:16px;text-transform:uppercase}
  h1{font-size:28px;margin:0 0 12px;line-height:1.2;font-weight:700;color:#0f172a}
  p.sub{margin:0 0 24px;color:$muted;font-size:15px;line-height:1.6}
  .ref{background:#f1f5f9;border:1px solid $border;border-radius:8px;padding:16px;margin:20px 0 28px;display:inline-block;text-align:left}
  .ref .lbl{font-size:11px;letter-spacing:.1em;text-transform:uppercase;color:$muted;font-weight:600;margin-bottom:6px}
  .ref .val{font-family:ui-monospace,monospace;font-size:18px;font-weight:700;color:$brandnavydark;letter-spacing:.08em}
  .actions{display:flex;gap:12px;justify-content:center;flex-wrap:wrap}
  .btn{display:inline-flex;align-items:center;justify-content:center;padding:10px 18px;border-radius:8px;font-weight:600;font-size:14px;text-decoration:none;line-height:1;transition:none;border:1px solid transparent}
  .btn-primary{background:$brandnavy;color:#fff;border-color:$brandnavy}
  .btn-primary:hover{background:$brandnavydark}
  .btn-ghost{background:#fff;color:$brandnavy;border-color:$border}
  .btn-ghost:hover{background:#f1f5f9}
  .ft{padding:24px;text-align:center;color:$muted;font-size:12px;border-top:1px solid $border;background:#fff}
  @media(max-width:480px){
    .card{padding:28px 20px}
    h1{font-size:22px}
    .hd{padding:14px 18px}
    .mn{padding:32px 18px}
  }
</style>
</head>
<body>
<div class="wrap">
  <header class="hd">
    <div class="hd-inner" style="display:flex;align-items:center;gap:12px;max-width:1100px;margin:0 auto">
      <div class="logo" aria-hidden="true">{$brand_short_html}</div>
      <div class="brand"><a href="/" style="color:inherit;text-decoration:none" aria-label="Return to {$brand_name_html} homepage">{$brand_name_html}<small>Learning Management System</small></a></div>
    </div>
  </header>
  <main class="mn">
    <section class="card" role="alert" aria-live="assertive">
      <div class="emo" aria-hidden="true">$emoji</div>
      <div class="code">HTTP $httpcode</div>
      <h1>$headline</h1>
      <p class="sub">$subhead</p>
      <div class="ref" aria-label="Error reference">
        <div class="lbl">Error Reference ID</div>
        <div class="val" id="errid">$errorid</div>
      </div>
      <div class="actions">
        <a class="btn btn-primary" href="/" aria-label="Return to ULMS homepage">Return to dashboard</a>
        <button type="button" class="btn btn-ghost" onclick="(function(){const i=document.getElementById('errid');const n=document.createElement('textarea');n.value=i.textContent;document.body.appendChild(n);n.select();document.execCommand('copy');document.body.removeChild(n);const b=event.target;const o=b.textContent;b.textContent='Copied!';setTimeout(function(){b.textContent=o},1400)})()">Copy reference ID</button>
      </div>
      $devstack
    </section>
  </main>
  <footer class="ft">{$brand_footer_html}</footer>
</div>
</body>
</html>
HTML;
        echo $html;
        exit(1);
    }
}
