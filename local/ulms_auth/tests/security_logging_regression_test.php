<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace local_ulms_auth;

use local_ulms_auth\local\error\ulms_safe_error_handler;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/ulms_auth/lib.php');

/**
 * Regression tests for ULMS diagnostic logging, redaction and PHP error
 * suppression handling (audit finding F-A7).
 *
 * These tests assert that suppressed PHP diagnostics no longer produce custom
 * ULMS records, that unsuppressed diagnostics remain observable, that every
 * producer routes exception detail through the shared fail-closed redaction
 * mechanism, and that no synthetic secret reaches an emitted diagnostic. All
 * secrets used here are synthetic; no real credential is referenced.
 *
 * @package    local_ulms_auth
 * @copyright  2026 Bells University of Technology
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class security_logging_regression_test extends \advanced_testcase {

    /**
     * Redirects the PHP error log while a callback runs and returns the capture.
     *
     * @param callable $fn Callback whose diagnostics are captured.
     * @return string Captured log contents.
     */
    private function capture_log(callable $fn): string {
        $logfile = make_request_directory() . '/ulms-diagnostic.log';
        $previous = ini_get('error_log');
        ini_set('error_log', $logfile);
        try {
            $fn();
        } finally {
            ini_set('error_log', $previous);
        }
        return (string)@file_get_contents($logfile);
    }

    /**
     * Assertion 1 + 3: a suppressed warning produces no custom record, while an
     * unsuppressed warning of the same severity remains observable.
     */
    public function test_suppressed_warning_is_not_recorded_and_unsuppressed_is(): void {
        $previous = error_reporting();
        try {
            // Under @-suppression PHP still calls the handler, but
            // error_reporting() is reduced to the non-suppressible fatal mask.
            error_reporting(0);
            $suppressed = $this->capture_log(function (): void {
                $this->assertFalse(
                    ulms_safe_error_handler::handle_error(E_WARNING, 'QZSUPWARN_MARKER', __FILE__, __LINE__)
                );
            });
            $this->assertStringNotContainsString('QZSUPWARN_MARKER', $suppressed);

            error_reporting(E_ALL);
            $observable = $this->capture_log(function (): void {
                $this->assertTrue(
                    ulms_safe_error_handler::handle_error(E_WARNING, 'QZUNSUPWARN_MARKER', __FILE__, __LINE__)
                );
            });
            $this->assertStringContainsString('QZUNSUPWARN_MARKER', $observable);
        } finally {
            error_reporting($previous);
        }
    }

    /**
     * Assertion 2: masked severities are respected even without @-suppression.
     */
    public function test_masked_severities_are_respected(): void {
        $previous = error_reporting();
        try {
            error_reporting(E_ERROR);
            $log = $this->capture_log(function (): void {
                $this->assertFalse(
                    ulms_safe_error_handler::handle_error(E_WARNING, 'QZMASKED_WARN', __FILE__, __LINE__)
                );
                $this->assertFalse(
                    ulms_safe_error_handler::handle_error(E_NOTICE, 'QZMASKED_NOTE', __FILE__, __LINE__)
                );
            });
            $this->assertStringNotContainsString('QZMASKED_WARN', $log);
            $this->assertStringNotContainsString('QZMASKED_NOTE', $log);
        } finally {
            error_reporting($previous);
        }
    }

    /**
     * Assertion 4: nested sensitive keys and PI are redacted, benign context
     * and the non-reversible identifier hash are preserved.
     */
    public function test_nested_sensitive_context_is_sanitised(): void {
        $out = ulms_safe_error_handler::sanitize_diagnostic_context([
            'Password' => 'QZPWD',
            'nested' => [
                'API_TOKEN' => 'QZTOK',
                'email' => 'student@example.com',
                'safe' => 'keepme',
            ],
            'identifierhash' => sha1('student1'),
        ]);

        $this->assertSame('[REDACTED]', $out['Password']);
        $this->assertSame('[REDACTED]', $out['nested']['API_TOKEN']);
        $this->assertSame('[REDACTED]', $out['nested']['email']);
        $this->assertSame('keepme', $out['nested']['safe']);
        $this->assertSame(sha1('student1'), $out['identifierhash']);
        $this->assertSame('[resource]', ulms_safe_error_handler::sanitize_diagnostic_context(fopen('php://memory', 'r')));
    }

    /**
     * Assertion 5: synthetic secrets in free text (including known config and
     * environment values and embedded email addresses) are removed.
     */
    public function test_synthetic_secrets_in_free_text_are_removed(): void {
        global $CFG;

        $previousdbpass = $CFG->dbpass;
        $CFG->dbpass = 'QZDBPASS_9f2a';
        $_ENV['ULMS_TEST_KEY'] = 'QZENVKEY_abc';

        try {
            $out = ulms_safe_error_handler::scrub_string_secrets(
                'failed token=QZRAWSECRET_1 password=QZPWD_2 db=QZDBPASS_9f2a env=QZENVKEY_abc mail=student@example.com'
            );
            foreach (['QZRAWSECRET_1', 'QZPWD_2', 'QZDBPASS_9f2a', 'QZENVKEY_abc', 'student@example.com'] as $secret) {
                $this->assertStringNotContainsString($secret, $out);
            }
            $this->assertStringContainsString('[REDACTED]', $out);
        } finally {
            $CFG->dbpass = $previousdbpass;
            unset($_ENV['ULMS_TEST_KEY']);
        }
    }

    /**
     * Assertion 6: sensitive headers, cookies and bearer/session tokens are
     * excluded from free text.
     */
    public function test_sensitive_headers_cookies_and_tokens_are_excluded(): void {
        $out = ulms_safe_error_handler::scrub_string_secrets(
            "Authorization: Bearer QZBEARERTOKEN\nCookie: MDL_SSO=QZCOOKIE; sesskey=QZSESSKEY\nGET /x?sesskey=QZSESSKEY&token=QZQUERYTOK"
        );
        $this->assertStringNotContainsString('QZBEARERTOKEN', $out);
        $this->assertStringNotContainsString('QZCOOKIE', $out);
        $this->assertStringNotContainsString('QZSESSKEY', $out);
        $this->assertStringNotContainsString('QZQUERYTOK', $out);
    }

    /**
     * Assertion 7: the structured record is allow-listed and never contains an
     * environment array, the Moodle config object or request/session dumps.
     */
    public function test_diagnostic_record_omits_environment_and_config_dumps(): void {
        global $CFG;

        $method = new \ReflectionMethod(ulms_safe_error_handler::class, 'build_diagnostic_record');
        $method->setAccessible(true);
        $record = $method->invoke(
            null,
            'abc12345',
            'exception',
            'boom token=QZSECRET_1 db=' . ($CFG->dbpass ?? ''),
            new \RuntimeException('inner'),
            ['smtp_pass' => 'QZSMTP_2', 'safe' => 'ok']
        );

        $expected = ['errorid', 'time', 'severity', 'component', 'ex_class', 'ex_code', 'ex_file', 'ex_line', 'description', 'context', 'extra'];
        sort($expected);
        $keys = array_keys($record);
        sort($keys);
        $this->assertSame($expected, $keys);

        $json = (string)json_encode($record);
        foreach (['wwwroot', 'dbpass', 'HTTP_COOKIE', 'REQUEST_URI', 'sesskey', '$_ENV'] as $needle) {
            $this->assertStringNotContainsStringIgnoringCase($needle, $json);
        }

        $this->assertStringNotContainsString('QZSECRET_1', $record['description']);
        $this->assertSame('[REDACTED]', $record['extra']['smtp_pass']);
        $this->assertSame('ok', $record['extra']['safe']);

        $allowedcontext = ['sapi', 'script', 'method', 'path', 'query', 'userid', 'ip_sha'];
        foreach (array_keys($record['context']) as $key) {
            $this->assertContains($key, $allowedcontext, 'Unexpected operational context key: ' . $key);
        }
    }

    /**
     * Assertion 8: portal-service diagnostics are sanitised through the shared
     * emitter while the stable location identifier is preserved.
     */
    public function test_portal_error_diagnostics_are_sanitised(): void {
        $log = $this->capture_log(function (): void {
            ulms_safe_error_handler::log_portal_error(
                new \RuntimeException('Failed token=QZRAWSECRET_1 password=QZPWD_2 mail=student@example.com'),
                'schedule_service::probe',
                ['sessionid' => 7, 'smtp_pass' => 'QZSMTP_3', 'note' => 'ok']
            );
        });

        $this->assertStringContainsString('[ULMS_PORTAL_ERROR]', $log);
        $this->assertStringContainsString('schedule_service::probe', $log);
        $this->assertStringContainsString('[REDACTED]', $log);
        foreach (['QZRAWSECRET_1', 'QZPWD_2', 'QZSMTP_3', 'student@example.com'] as $secret) {
            $this->assertStringNotContainsString($secret, $log);
        }
    }

    /**
     * Assertion 10: when a payload cannot be serialised, the emitter fails
     * closed - the location is kept but the message is never disclosed raw.
     */
    public function test_sanitisation_failure_fails_closed(): void {
        $log = $this->capture_log(function (): void {
            ulms_safe_error_handler::log_portal_error(
                new \RuntimeException('QZSHOULD_NOT_APPEAR_RAW password=QZPWD_RAW'),
                'probe::failclosed',
                ['unencodable' => NAN]
            );
        });

        $this->assertStringContainsString('probe::failclosed', $log);
        $this->assertStringNotContainsString('QZSHOULD_NOT_APPEAR_RAW', $log);
        $this->assertStringNotContainsString('QZPWD_RAW', $log);
    }

    /**
     * Assertion 9 + 11: the theme renderer scrubs its diagnostics and the
     * user-facing error card never contains a stack trace or an internal path.
     */
    public function test_theme_error_diagnostics_are_scrubbed_and_hide_internals(): void {
        global $PAGE, $CFG;

        $this->resetAfterTest(false);
        // The CLI pagetype cannot resolve a theme renderer through the page
        // factory, so construct the ULMS renderer directly (same signature).
        $renderer = new \theme_ulms_university\output\core_renderer($PAGE, 'cli');
        $this->assertInstanceOf(
            \theme_ulms_university\output\core_renderer::class,
            $renderer,
            'The ULMS theme renderer must be available to verify theme diagnostics.'
        );

        $secret = 'QZTHEMESECRET_123';
        $message = 'SQL error near ' . $CFG->dirroot . "/lib/db.php\nStack trace:\n#0 /x.php(1): f()\ntoken=" . $secret;

        $html = '';
        // format_text() warms third-party libraries that emit PHP-version
        // deprecation notices; buffer and discard them so the assertion
        // output stays deterministic across PHP versions.
        $oblevel = ob_get_level();
        ob_start();
        try {
            $log = $this->capture_log(function () use ($renderer, $message, &$html): void {
                $html = $renderer->error_message($message);
            });
        } finally {
            while (ob_get_level() > $oblevel) {
                ob_end_clean();
            }
        }

        // The user-facing card must not disclose internals (F-A8 preserved).
        $this->assertStringNotContainsString('Stack trace', $html);
        $this->assertStringNotContainsString('<pre', $html);
        $this->assertStringNotContainsString($CFG->dirroot, $html);

        // The diagnostic log must carry a reference and be fully scrubbed (F-A6).
        $this->assertStringContainsString('[ULMS ERROR REF=', $log);
        $this->assertStringNotContainsString($secret, $log);
    }

    /**
     * Assertion 12: the shared scrubber preserves benign operational context
     * and the non-reversible identifier, so authentication logging is unaffected.
     */
    public function test_auth_logging_preserves_non_sensitive_context(): void {
        $scrubbed = local_ulms_auth_scrub_log_data([
            'event' => 'portal_login',
            'portal' => 'student',
            'identifierhash' => sha1('student1'),
            'password' => 'QZPWD_9',
        ]);

        $this->assertSame('portal_login', $scrubbed['event']);
        $this->assertSame('student', $scrubbed['portal']);
        $this->assertSame(sha1('student1'), $scrubbed['identifierhash']);
        $this->assertSame('[REDACTED]', $scrubbed['password']);
    }

    /**
     * Bootstrap, suppression and fatal paths exercised in an isolated PHP
     * subprocess, where the handler's real registration and shutdown/fatal
     * rendering can be observed outside the PHPUnit process.
     */
    public function test_bootstrap_suppression_and_fatal_paths_in_subprocess(): void {
        if (!function_exists('exec')) {
            $this->markTestSkipped('exec() is unavailable; subprocess verification cannot run.');
        }

        $fixture = __DIR__ . '/fixtures/ulms_safe_handler_probe.php';
        $log = make_request_directory() . '/safe_handler_fixture.log';

        $output = [];
        $code = 0;
        @exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($fixture) . ' suppression ' . escapeshellarg($log) . ' 2>&1', $output, $code);
        $captured = (string)@file_get_contents($log);
        $this->assertStringContainsString('QZFIXUNSUP', $captured);
        $this->assertStringNotContainsString('QZFIXSUP', $captured);
        $this->assertSame(0, $code);

        @unlink($log);
        $output = [];
        @exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($fixture) . ' fatal ' . escapeshellarg($log) . ' 2>&1', $output, $code);
        $rendered = implode("\n", $output);
        $this->assertNotSame(0, $code);
        $this->assertStringNotContainsString('QZFIXTOKEN_66', $rendered);
        $this->assertStringNotContainsString('QZFIXPWD_77', $rendered);
        $this->assertStringContainsString('fatal', $rendered);
    }

    /**
     * Regression: the handler's own path-shortening walk must terminate when no
     * ancestor directory is named "moodle" and CFG_DIRROOT_CONST is absent.
     *
     * The CI checkout (/home/runner/work/<repo>/<repo>) has no "moodle"
     * ancestor and the CI config template does not define CFG_DIRROOT_CONST, so
     * before the no-progress guard this walk reached the filesystem root and
     * looped forever, hanging the whole PHPUnit run instead of returning. The
     * subprocess fixture leaves the constant undefined so the condition is
     * reproduced deterministically on any host.
     */
    public function test_path_shortening_terminates_without_moodle_ancestor_or_constant(): void {
        if (!function_exists('exec')) {
            $this->markTestSkipped('exec() is unavailable; subprocess verification cannot run.');
        }

        $fixture = __DIR__ . '/fixtures/ulms_safe_handler_probe.php';
        $log = make_request_directory() . '/safe_handler_noroot.log';

        $output = [];
        $code = 0;
        @exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($fixture) . ' noroot ' . escapeshellarg($log) . ' 2>&1', $output, $code);
        $rendered = implode("\n", $output);

        $this->assertSame(0, $code, 'The handler must terminate without looping. Output: ' . $rendered);
        $this->assertStringContainsString('DONE-NOROOT', $rendered);
    }

    /**
     * Strengthened regression: the handler's directory-traversal walk must
     * terminate under every layout condition, not only the single "no moodle
     * ancestor" case.
     *
     * Each layout is generated and probed in an isolated subprocess that is
     * bounded by a hard timeout, so a regression that reintroduces the
     * no-progress walk fails the test instead of hanging the whole suite.
     */
    public function test_path_shortening_walk_terminates_under_all_layout_conditions(): void {
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open() is unavailable; bounded subprocess verification cannot run.');
        }

        $fixture = __DIR__ . '/fixtures/ulms_path_walk_probe.php';

        // 1. Checkout with no ancestor named "moodle" (e.g. the CI checkout).
        $this->assertWalkTerminates(
            $fixture,
            'nomoodle (no moodle ancestor, no CFG_DIRROOT_CONST)',
            ['nomoodle', '%BASE%/app/local/ulms_auth/classes/local/error/foo/bar.php'],
            ['/app/local/ulms_auth/classes/local/error/foo/bar.php'],
            ['[MOODLE_ROOT]']
        );

        // 2. Checkout with an ancestor named "moodle".
        $this->assertWalkTerminates(
            $fixture,
            'moodle (moodle ancestor present)',
            ['moodle', '%BASE%/moodle/local/ulms_auth/classes/local/error/foo/bar.php'],
            ['result=[MOODLE_ROOT]/local/ulms_auth/classes/local/error/foo/bar.php'],
            []
        );

        // 3. CFG_DIRROOT_CONST defined: the walk is not used, but must still return.
        $this->assertWalkTerminates(
            $fixture,
            'const (CFG_DIRROOT_CONST defined)',
            ['const', '%BASE%/pluginroot/local/ulms_auth/classes/local/error/foo/bar.php'],
            ['result=[MOODLE_ROOT]/local/ulms_auth/classes/local/error/foo/bar.php'],
            []
        );

        // 4. Filesystem root as the probe path (dirname('/') === '/').
        $this->assertWalkTerminates(
            $fixture,
            'filesystem root probe',
            ['nomoodle', '/'],
            ["result=/\n"],
            []
        );
    }

    /**
     * Regression: the walk must also terminate when it is reached from the
     * bootstrap, the exception handler and the shutdown handler, and it must
     * drain a non-removable output buffer without spinning.
     *
     * Bootstrap and exception run as CLI; shutdown emulates a web fatal with a
     * non-removable buffer open, so the registered shutdown handler must run its
     * guarded drain before rendering.
     */
    public function test_path_shortening_walk_terminates_in_bootstrap_cli_shutdown_and_exception_contexts(): void {
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open() is unavailable; bounded subprocess verification cannot run.');
        }

        $fixture = __DIR__ . '/fixtures/ulms_safe_handler_probe.php';
        $log = make_request_directory() . '/safe_handler_contexts.log';

        // [mode, expected exit code, required output marker].
        $cases = [
            'early bootstrap + CLI (noroot)' => ['noroot', 0, 'DONE-NOROOT'],
            'exception-handling context (exception)' => ['exception', 1, 'QZFIXEXC'],
            'shutdown context + non-removable buffer (shutdown)' => ['shutdown', 1, 'Something went wrong'],
        ];

        foreach ($cases as $label => $case) {
            $mode = $case[0];
            $expectedcode = $case[1];
            $marker = $case[2];
            $result = $this->run_bounded_subprocess([PHP_BINARY, $fixture, $mode, $log]);
            $this->assertFalse(
                $result['timedout'],
                'Context "' . $label . '" hung: the walk or the buffer drain failed to make progress. Output: ' . $result['out']
            );
            $this->assertSame(
                $expectedcode,
                $result['code'],
                'Context "' . $label . '" exited with an unexpected code. Output: ' . $result['out']
            );
            $this->assertStringContainsString($marker, $result['out'], 'Context "' . $label . '" marker.');
        }
    }

    /**
     * Regression: the corrected output-buffer drain must stop as soon as a
     * buffer cannot be closed, rather than spinning on a non-removable buffer.
     *
     * The probe is bounded and the caller applies a hard timeout, so a
     * regressed drain cannot hang the suite.
     */
    public function test_output_buffer_drain_is_bounded_in_subprocess(): void {
        if (!function_exists('proc_open')) {
            $this->markTestSkipped('proc_open() is unavailable; bounded subprocess verification cannot run.');
        }

        $fixture = __DIR__ . '/fixtures/ulms_ob_drain_probe.php';

        // A buffer opened without PHP_OUTPUT_HANDLER_REMOVABLE cannot be closed.
        $inspect = $this->run_bounded_subprocess([PHP_BINARY, $fixture, 'inspect']);
        $this->assertFalse($inspect['timedout'], 'Buffer inspection hung. Output: ' . $inspect['out']);
        $this->assertSame(0, $inspect['code']);
        $this->assertStringContainsString(
            'INSPECT level_before=1 ret=false level_after=1',
            $inspect['out'],
            'A non-removable buffer must not be closable.'
        );

        // The corrected drain recognises that and returns immediately.
        $guarded = $this->run_bounded_subprocess([PHP_BINARY, $fixture, 'guarded']);
        $this->assertFalse($guarded['timedout'], 'Guarded drain hung. Output: ' . $guarded['out']);
        $this->assertSame(0, $guarded['code']);
        $this->assertStringContainsString(
            'GUARDED progressed=0 level=1',
            $guarded['out'],
            'The guarded drain must break without spinning on the non-removable buffer.'
        );
    }

    /**
     * Runs the walk fixture for one layout and asserts bounded, clean termination.
     *
     * @param string $fixture Walk fixture path.
     * @param string $label Human-readable condition label.
     * @param string[] $args Fixture arguments.
     * @param string[] $mustcontain Substrings the output must contain.
     * @param string[] $mustnotcontain Substrings the output must not contain.
     * @return void
     */
    private function assertWalkTerminates(
        string $fixture,
        string $label,
        array $args,
        array $mustcontain,
        array $mustnotcontain
    ): void {
        $result = $this->run_bounded_subprocess(array_merge([PHP_BINARY, $fixture], $args));

        $this->assertFalse(
            $result['timedout'],
            'The path-shortening walk hung for condition "' . $label . '". Output: ' . $result['out']
        );
        $this->assertSame(
            0,
            $result['code'],
            'Condition "' . $label . '" must exit cleanly. Output: ' . $result['out']
        );
        $this->assertStringContainsString('WALK-OK ', $result['out'], 'Condition "' . $label . '" produced no result.');

        foreach ($mustcontain as $needle) {
            $this->assertStringContainsString($needle, $result['out'], 'Condition "' . $label . '" output.');
        }
        foreach ($mustnotcontain as $needle) {
            $this->assertStringNotContainsString($needle, $result['out'], 'Condition "' . $label . '" output.');
        }
    }

    /**
     * Runs a subprocess with a hard wall-clock timeout.
     *
     * The termination regressions must FAIL, not hang, if the walk or the buffer
     * drain ever regresses, so every subprocess is bounded. The poll loop always
     * sleeps and always honours a deadline, so the harness itself can never spin
     * (this introduces no unbounded loop).
     *
     * @param string[] $command Command and arguments (no shell is used).
     * @param int $timeout Seconds before the child is killed.
     * @return array{out:string,code:int,timedout:bool}
     */
    private function run_bounded_subprocess(array $command, int $timeout = 15): array {
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open($command, $descriptors, $pipes);
        if (!is_resource($proc)) {
            return ['out' => '', 'code' => -1, 'timedout' => false];
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $out = '';
        $exitcode = null;
        $deadline = microtime(true) + $timeout;

        // Bounded poll: the loop condition is the wall-clock deadline, so it can
        // never run unconditionally, and it always sleeps between checks.
        while (microtime(true) <= $deadline) {
            $out .= (string)stream_get_contents($pipes[1]);
            $out .= (string)stream_get_contents($pipes[2]);

            $status = proc_get_status($proc);
            if (!$status['running']) {
                $exitcode = (int)$status['exitcode'];
                break;
            }
            usleep(50000);
        }

        $timedout = ($exitcode === null);
        if ($timedout) {
            proc_terminate($proc, 9);
        }

        $out .= (string)stream_get_contents($pipes[1]);
        $out .= (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $closecode = proc_close($proc);

        return [
            'out' => $out,
            'code' => $exitcode ?? $closecode,
            'timedout' => $timedout,
        ];
    }
}
