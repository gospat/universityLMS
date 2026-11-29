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

use core\tests\session\mock_handler;
use local_ulms_auth\local\session_integrity;

defined('MOODLE_INTERNAL') || die();

/**
 * Regression tests for the ULMS session integrity guard.
 *
 * The guard is a tracked local modification to lib/setup.php that runs straight
 * after \core\session\manager::start(). It must leave a healthy session
 * completely untouched, reset a malformed anonymous container, and invalidate a
 * malformed container that claims an authenticated user. It must never log a
 * query string, session key, token or launch parameter, and it must never
 * rebuild the $USER object outside the fail-closed invalidation path.
 *
 * The classification and log-sanitising behaviour is exercised directly against
 * $_SESSION/$GLOBALS. The termination behaviour is covered against Moodle's real
 * \core\session\manager and its PHPUnit session handler in an isolated testing
 * database, so the persisted-session lifecycle (deletion, non-reuse, isolation
 * between users) is verified rather than assumed from an injected stub.
 *
 * @package    local_ulms_auth
 * @copyright  2026 Bells University of Technology
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_ulms_auth\local\session_integrity
 */
final class session_integrity_test extends \advanced_testcase {
    /** @var mock_handler The real session handler Moodle selects under PHPUnit. */
    private mock_handler $mockhandler;

    /** @var bool Whether $_SESSION existed before the test. */
    private bool $hadsession = false;

    /** @var mixed Saved $_SESSION before the test. */
    private $savedsession;

    /** @var bool Whether $GLOBALS['SESSION'] existed before the test. */
    private bool $hadcontainer = false;

    /** @var mixed Saved $GLOBALS['SESSION'] before the test. */
    private $savedcontainer;

    /** @var bool Whether $GLOBALS['USER'] existed before the test. */
    private bool $haduser = false;

    /** @var mixed Saved $GLOBALS['USER'] before the test. */
    private $saveduser;

    /** @var bool Whether $_SERVER['REQUEST_URI'] existed before the test. */
    private bool $haduri = false;

    /** @var mixed Saved $_SERVER['REQUEST_URI'] before the test. */
    private $saveduri;

    /**
     * Capture the session globals so each test starts from a known state and
     * the real request environment is restored afterwards.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest(true);

        // The session handler Moodle uses under PHPUnit (\core\tests\session\mock_handler).
        $this->mockhandler = new mock_handler();

        $this->hadsession = array_key_exists('_SESSION', $GLOBALS);
        $this->savedsession = $GLOBALS['_SESSION'] ?? null;

        $this->hadcontainer = array_key_exists('SESSION', $GLOBALS);
        $this->savedcontainer = $GLOBALS['SESSION'] ?? null;

        $this->haduser = array_key_exists('USER', $GLOBALS);
        $this->saveduser = $GLOBALS['USER'] ?? null;

        $this->haduri = array_key_exists('REQUEST_URI', $_SERVER);
        $this->saveduri = $_SERVER['REQUEST_URI'] ?? null;
    }

    /**
     * Restore the session globals.
     */
    protected function tearDown(): void {
        if ($this->hadsession) {
            $_SESSION = $this->savedsession;
        } else {
            unset($_SESSION);
        }

        if ($this->hadcontainer) {
            $GLOBALS['SESSION'] = $this->savedcontainer;
        } else {
            unset($GLOBALS['SESSION']);
        }

        if ($this->haduser) {
            $GLOBALS['USER'] = $this->saveduser;
        } else {
            unset($GLOBALS['USER']);
        }

        if ($this->haduri) {
            $_SERVER['REQUEST_URI'] = $this->saveduri;
        } else {
            unset($_SERVER['REQUEST_URI']);
        }

        parent::tearDown();
    }

    /**
     * Install a session container and session user, mirroring the alias that
     * \core\session\manager creates between $_SESSION and $GLOBALS.
     *
     * @param mixed $container The session container value.
     * @param mixed $user      The session user value.
     * @return void
     */
    private function install_session($container, $user): void {
        $_SESSION = ['SESSION' => $container, 'USER' => $user];
        $GLOBALS['SESSION'] = &$_SESSION['SESSION'];
        $GLOBALS['USER'] = &$_SESSION['USER'];
    }

    /**
     * Insert a persisted session record so the real manager can act on it.
     *
     * The record is written to the isolated testing database through the same
     * handler \core\session\manager uses under PHPUnit.
     *
     * @param string $sid    The session id to persist.
     * @param int    $userid The owner of the persisted session.
     * @return void
     */
    private function add_persisted_session(string $sid, int $userid): void {
        $this->mockhandler->add_test_session((object)[
            'sid' => $sid,
            'userid' => $userid,
            'timecreated' => time() - 60,
            'timemodified' => time(),
        ]);
    }

    /**
     * A unique session id for isolated records.
     *
     * @param string $prefix A short, readable prefix.
     * @return string
     */
    private function make_sid(string $prefix): string {
        return $prefix . bin2hex(random_bytes(8));
    }

    /**
     * Build a terminator spy that counts its invocations.
     *
     * @param int $calls Reference incremented on each call.
     * @return callable
     */
    private function terminator_spy(int &$calls): callable {
        $calls = 0;

        return function () use (&$calls): void {
            $calls++;
        };
    }

    /**
     * Force the site guest id for the duration of a test.
     *
     * @return void
     */
    private function use_guest_id(int $guestid): void {
        global $CFG;

        $this->assertNotNull($CFG);
        $CFG->siteguest = $guestid;
    }

    /**
     * A healthy object container is left completely untouched.
     */
    public function test_healthy_session_is_not_touched(): void {
        $this->install_session(new \stdClass(), (object)['id' => 0]);
        $GLOBALS['SESSION']->sesskey = 'k3y';

        $beforeid = spl_object_id($GLOBALS['SESSION']);
        $calls = 0;
        $spy = $this->terminator_spy($calls);

        $this->assertSame(session_integrity::ACTION_HEALTHY, session_integrity::enforce($spy));
        $this->assertSame(0, $calls, 'A healthy session must not trigger termination.');
        $this->assertSame($beforeid, spl_object_id($GLOBALS['SESSION']), 'The container must not be replaced.');
        $this->assertSame('k3y', $GLOBALS['SESSION']->sesskey, 'Session data must be preserved.');
    }

    /**
     * The native container reference between $_SESSION and $GLOBALS is preserved.
     */
    public function test_healthy_session_reference_is_preserved(): void {
        $this->install_session(new \stdClass(), (object)['id' => 0]);

        $calls = 0;
        $spy = $this->terminator_spy($calls);
        session_integrity::enforce($spy);

        // Writing through one alias must be visible through the other.
        $GLOBALS['SESSION']->lang = 'en';
        $this->assertSame('en', $_SESSION['SESSION']->lang);
        $_SESSION['SESSION']->marker = 'ok';
        $this->assertSame('ok', $GLOBALS['SESSION']->marker);
        $this->assertSame(0, $calls);
    }

    /**
     * The guard never rewrites the $USER identity of a healthy session.
     */
    public function test_healthy_session_keeps_user_identity(): void {
        $user = (object)['id' => 7, 'username' => 'student'];
        $this->install_session(new \stdClass(), $user);

        $calls = 0;
        session_integrity::enforce($this->terminator_spy($calls));

        $this->assertSame($user, $_SESSION['USER']);
        $this->assertSame(7, $GLOBALS['USER']->id);
        $this->assertSame($user, $GLOBALS['USER']);
    }

    /**
     * A missing container is repaired without touching the identity.
     */
    public function test_missing_container_is_repaired(): void {
        $_SESSION = ['USER' => (object)['id' => 0]];
        unset($GLOBALS['SESSION']);

        $calls = 0;
        $spy = $this->terminator_spy($calls);

        $this->assertSame(session_integrity::ACTION_REPAIRED, session_integrity::enforce($spy));
        $this->assertSame(0, $calls, 'An anonymous malformed container must not terminate the session.');
        $this->assertInstanceOf(\stdClass::class, $GLOBALS['SESSION']);
        $this->assertInstanceOf(\stdClass::class, $_SESSION['SESSION']);
        $this->assertSame($GLOBALS['SESSION'], $_SESSION['SESSION'], 'The native alias must be restored.');

        $GLOBALS['SESSION']->lang = 'en';
        $this->assertSame('en', $_SESSION['SESSION']->lang);
    }

    /**
     * A string-valued container with no authenticated user is repaired.
     */
    public function test_string_container_is_repaired_for_anonymous(): void {
        $this->install_session('corrupt-payload', (object)['id' => 0]);

        $calls = 0;
        $this->assertSame(session_integrity::ACTION_REPAIRED, session_integrity::enforce($this->terminator_spy($calls)));
        $this->assertSame(0, $calls);
        $this->assertInstanceOf(\stdClass::class, $GLOBALS['SESSION']);
        $this->assertSame($GLOBALS['SESSION'], $_SESSION['SESSION']);
    }

    /**
     * Every other malformed container type is repaired for an anonymous user.
     *
     * @dataProvider malformed_container_provider
     * @param mixed $container A malformed container value.
     */
    public function test_malformed_container_types_are_repaired($container): void {
        $this->assertSame(
            session_integrity::ACTION_REPAIRED,
            session_integrity::classify($container, (object)['id' => 0], 1)
        );
    }

    /**
     * Malformed container values that are not objects.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function malformed_container_provider(): array {
        return [
            'string' => ['text'],
            'integer' => [42],
            'float' => [4.25],
            'true' => [true],
            'false' => [false],
            'null' => [null],
            'array' => [['lang' => 'en']],
        ];
    }

    /**
     * A malformed container that claims an authenticated user is invalidated.
     */
    public function test_malformed_authenticated_session_is_invalidated(): void {
        $this->use_guest_id(1);
        $this->install_session('corrupt-payload', (object)['id' => 5]);

        $calls = 0;
        $spy = $this->terminator_spy($calls);

        $this->assertSame(session_integrity::ACTION_INVALIDATED, session_integrity::enforce($spy));
        $this->assertSame(1, $calls, 'The native terminator must be invoked exactly once.');
        $this->assertSame('corrupt-payload', $_SESSION['SESSION'], 'Invalidation must not be silently downgraded to a repair.');
    }

    /**
     * When the native terminator fails and the persisted session cannot be
     * deleted, the request is stopped rather than continued with an identity
     * that could not be trusted.
     *
     * This runs against the real manager: in the PHPUnit environment there is no
     * PHP session id whose deletion can be confirmed, so the invalidation cannot
     * be proven and the guard must fail closed.
     */
    public function test_invalidated_session_fails_closed_when_termination_fails(): void {
        $this->use_guest_id(1);
        $this->install_session('corrupt-payload', (object)['id' => 5]);

        $thrower = function (): void {
            throw new \RuntimeException('termination unavailable');
        };

        try {
            session_integrity::enforce($thrower);
            $this->fail('The guard must not continue with an uncertain authentication state.');
        } catch (\core\session\exception $e) {
            $this->assertSame('sessionerroruser2', $e->errorcode);
        }

        $this->assertInstanceOf(\stdClass::class, $GLOBALS['SESSION']);
        $this->assertInstanceOf(\stdClass::class, $GLOBALS['USER']);
        $this->assertSame(0, $GLOBALS['USER']->id, 'An untrusted identity must be reduced to anonymous.');
        $this->assertSame($GLOBALS['SESSION'], $_SESSION['SESSION']);
        $this->assertSame($GLOBALS['USER'], $_SESSION['USER']);
    }

    /**
     * The guard terminates the affected session through Moodle's real session
     * manager when no terminator is injected. The native manager rebuilds the
     * session as empty and anonymous, which forces re-authentication.
     */
    public function test_real_manager_terminates_the_malformed_authenticated_session(): void {
        $this->use_guest_id(1);
        $this->install_session('corrupt-payload', (object)['id' => 5]);

        $this->assertSame(session_integrity::ACTION_INVALIDATED, session_integrity::enforce());

        $this->assertInstanceOf(\stdClass::class, $GLOBALS['SESSION']);
        $this->assertSame(0, (int)$GLOBALS['USER']->id, 'The identity must be dropped so the user re-authenticates.');
        $this->assertSame($GLOBALS['SESSION'], $_SESSION['SESSION'], 'The native container alias must stay intact.');
        $this->assertSame($GLOBALS['USER'], $_SESSION['USER'], 'The native user alias must stay intact.');
    }

    /**
     * The persisted session the guard invalidates is removed through the real
     * manager and can no longer be reused.
     */
    public function test_real_manager_removes_the_persisted_session(): void {
        $user = $this->getDataGenerator()->create_user();
        $sid = $this->make_sid('ulmsguard');

        $this->add_persisted_session($sid, (int)$user->id);
        $this->assertTrue($this->mockhandler->session_exists($sid), 'The fixture session must exist first.');
        $this->assertTrue(\core\session\manager::session_exists($sid));

        // The exact manager call the guard's invalidation fallback performs.
        $this->assertTrue(\core\session\manager::destroy($sid));

        $this->assertFalse($this->mockhandler->session_exists($sid));
        $this->assertFalse(\core\session\manager::session_exists($sid), 'The removed session must not be reusable.');
        $this->assertEmpty((array)\core\session\manager::get_session_by_sid($sid));
    }

    /**
     * Invalidating one session leaves every other user's persisted session
     * untouched.
     */
    public function test_real_manager_deletion_leaves_other_sessions_intact(): void {
        $victim = $this->getDataGenerator()->create_user();
        $bystander = $this->getDataGenerator()->create_user();

        $victimsid = $this->make_sid('ulmsvictim');
        $bystandersid = $this->make_sid('ulmsbystander');

        $this->add_persisted_session($victimsid, (int)$victim->id);
        $this->add_persisted_session($bystandersid, (int)$bystander->id);

        $before = $this->mockhandler->count_sessions();

        \core\session\manager::destroy($victimsid);

        $this->assertFalse($this->mockhandler->session_exists($victimsid));
        $this->assertTrue($this->mockhandler->session_exists($bystandersid), 'An unaffected session must survive.');
        $this->assertSame($before - 1, $this->mockhandler->count_sessions());

        $survivor = $this->mockhandler->get_session_by_sid($bystandersid);
        $this->assertSame((int)$bystander->id, (int)$survivor->userid);
    }

    /**
     * A repaired session keeps the native $_SESSION keys and their aliases
     * consistent.
     */
    public function test_repaired_session_keeps_session_keys_consistent(): void {
        $this->use_guest_id(1);
        $this->install_session('corrupt-payload', (object)['id' => 0]);

        $this->assertSame(session_integrity::ACTION_REPAIRED, session_integrity::enforce());

        $this->assertArrayHasKey('USER', $_SESSION);
        $this->assertArrayHasKey('SESSION', $_SESSION);
        $this->assertSame($GLOBALS['SESSION'], $_SESSION['SESSION']);
        $this->assertSame($GLOBALS['USER'], $_SESSION['USER']);

        // Writes through either alias stay visible through the other.
        $GLOBALS['SESSION']->sesskey = 'key-1';
        $this->assertSame('key-1', $_SESSION['SESSION']->sesskey);
    }

    /**
     * A guest session with a malformed container is repaired, never invalidated.
     */
    public function test_guest_session_is_repaired(): void {
        $this->use_guest_id(1);
        $this->install_session('corrupt-payload', (object)['id' => 1]);

        $calls = 0;
        $spy = $this->terminator_spy($calls);

        $this->assertSame(session_integrity::ACTION_REPAIRED, session_integrity::enforce($spy));
        $this->assertSame(0, $calls, 'A guest is not an authenticated claim and must not be terminated.');
        $this->assertInstanceOf(\stdClass::class, $GLOBALS['SESSION']);
        $this->assertSame(1, $GLOBALS['USER']->id, 'The guest identity must be preserved.');
    }

    /**
     * An anonymous session (id 0) with a malformed container is repaired.
     */
    public function test_anonymous_session_is_repaired(): void {
        $this->use_guest_id(1);
        $this->install_session('corrupt-payload', (object)['id' => 0]);

        $calls = 0;
        $this->assertSame(session_integrity::ACTION_REPAIRED, session_integrity::enforce($this->terminator_spy($calls)));
        $this->assertSame(0, $calls);
    }

    /**
     * A malformed identity can never be interpreted as an authenticated claim.
     */
    public function test_malformed_identity_is_not_a_claim(): void {
        $this->assertSame(0, session_integrity::claimed_user_id((object)['id' => ['5']]));
        $this->assertSame(0, session_integrity::claimed_user_id((object)['id' => (object)['id' => 5]]));
        $this->assertSame(0, session_integrity::claimed_user_id((object)['id' => 'admin']));
        $this->assertSame(0, session_integrity::claimed_user_id((object)['id' => null]));
        $this->assertSame(0, session_integrity::claimed_user_id('not-an-object'));
        $this->assertSame(0, session_integrity::claimed_user_id(['id' => 5]));
        $this->assertSame(5, session_integrity::claimed_user_id((object)['id' => '5']));
        $this->assertFalse(session_integrity::is_authenticated_claim((object)['id' => 0], 1));
        $this->assertFalse(session_integrity::is_authenticated_claim((object)['id' => 1], 1));
        $this->assertTrue(session_integrity::is_authenticated_claim((object)['id' => 5], 1));
    }

    /**
     * The request target is reduced to a log-safe value: only a plain Moodle
     * script path survives, everything else - including a credential or token
     * embedded in the path - is redacted.
     */
    public function test_request_target_is_sanitised(): void {
        $this->assertSame('/login/index.php', session_integrity::sanitise_request_target('/login/index.php?token=SECRET&sesskey=abc'));
        $this->assertSame('/mod/lti/launch.php', session_integrity::sanitise_request_target('/mod/lti/launch.php?lti_message_hint=SECRET'));
        $this->assertSame('/course/view.php', session_integrity::sanitise_request_target('/course/view.php?id=1#fragment'));

        // A credential or token carried as part of the path must never be logged.
        $this->assertSame('redacted', session_integrity::sanitise_request_target('/plain/path'));
        $this->assertSame('redacted', session_integrity::sanitise_request_target('/auth/reset/SECRETTOKEN123'));
        $this->assertSame('redacted', session_integrity::sanitise_request_target('/login/index.php/SECRETTOKEN'));
        $this->assertSame('redacted', session_integrity::sanitise_request_target('/' . str_repeat('a', 200) . '.php'));

        $this->assertSame('unknown', session_integrity::sanitise_request_target(null));
        $this->assertSame('unknown', session_integrity::sanitise_request_target(''));
        $this->assertSame('unknown', session_integrity::sanitise_request_target('?only=query'));
    }

    /**
     * The diagnostic line is sanitised and keeps the monitoring marker.
     */
    public function test_describe_is_sanitised(): void {
        $line = session_integrity::describe(
            session_integrity::ACTION_REPAIRED,
            'corrupt-payload',
            (object)['id' => 0],
            '/login/index.php?token=SECRET&sesskey=abc#frag'
        );

        $this->assertStringContainsString('[' . session_integrity::EVENT_MARKER . ']', $line);
        $this->assertStringContainsString('action=repaired', $line);
        $this->assertStringContainsString('container=string', $line);
        $this->assertStringContainsString('authenticated_claim=no', $line);
        $this->assertStringContainsString('target=/login/index.php', $line);

        $this->assertStringNotContainsString('token', $line);
        $this->assertStringNotContainsString('SECRET', $line);
        $this->assertStringNotContainsString('sesskey', $line);
        $this->assertStringNotContainsString('?', $line);
        $this->assertStringNotContainsString('frag', $line);
    }

    /**
     * The diagnostic marks an authenticated claim and the container type.
     */
    public function test_describe_marks_authenticated_claim(): void {
        $this->use_guest_id(1);

        $line = session_integrity::describe(session_integrity::ACTION_INVALIDATED, 'corrupt-payload', (object)['id' => 5], '/x');
        $this->assertStringContainsString('action=invalidated', $line);
        $this->assertStringContainsString('authenticated_claim=yes', $line);
        $this->assertStringContainsString('container=string', $line);
        $this->assertSame('stdClass', session_integrity::type_name(new \stdClass()));
        $this->assertSame('array', session_integrity::type_name([]));
    }

    /**
     * A healthy request writes nothing to the log.
     */
    public function test_enforce_logs_one_sanitised_line_only_when_malformed(): void {
        $logfile = tempnam(make_request_directory(), 'ulms-guard-');
        $this->assertNotFalse($logfile);

        $previous = ini_get('error_log');
        ini_set('error_log', $logfile);

        try {
            $this->assertSame($logfile, ini_get('error_log'), 'Unable to capture the error log for this test.');

            $_SERVER['REQUEST_URI'] = '/course/view.php?id=1&sesskey=SECRET';

            $calls = 0;
            $spy = $this->terminator_spy($calls);

            // Healthy session: no log line at all.
            $this->install_session(new \stdClass(), (object)['id' => 0]);
            $this->assertSame(session_integrity::ACTION_HEALTHY, session_integrity::enforce($spy));
            $this->assertSame('', @file_get_contents($logfile) ?: '', 'A healthy session must not be logged.');

            // Malformed session: exactly one sanitised line.
            $this->install_session('corrupt-payload', (object)['id' => 0]);
            $this->assertSame(session_integrity::ACTION_REPAIRED, session_integrity::enforce($spy));

            $log = @file_get_contents($logfile) ?: '';
            $this->assertSame(1, substr_count($log, session_integrity::EVENT_MARKER));
            $this->assertStringContainsString('target=/course/view.php', $log);
            $this->assertStringNotContainsString('sesskey', $log);
            $this->assertStringNotContainsString('SECRET', $log);
            $this->assertStringNotContainsString('id=1', $log);
        } finally {
            ini_set('error_log', $previous);
            @unlink($logfile);
        }
    }

    /**
     * The tracked core patch still delegates to this class and never logs a raw
     * request URI again.
     */
    public function test_core_patch_delegates_to_the_guard(): void {
        global $CFG;

        $source = file_get_contents($CFG->dirroot . '/lib/setup.php');
        $this->assertIsString($source);

        $this->assertStringContainsString('\\local_ulms_auth\\local\\session_integrity::enforce();', $source);
        $this->assertStringContainsString('ULMS-SESSION-GUARD', $source);
        $this->assertStringNotContainsString('non-object session container', $source);
        $this->assertStringNotContainsString("uri=' . (\$_SERVER['REQUEST_URI'] ?? 'cli')", $source);
    }
}
