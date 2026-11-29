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

namespace local_ulms_auth\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Repairs the Moodle session container when a stale or partially deserialised
 * session payload leaves it as a scalar instead of a stdClass object.
 *
 * Core writes $SESSION->lang during bootstrap (lib/setup.php) and fatals with
 * `Attempt to assign property "lang" on string` as soon as the container is not
 * an object. This class classifies the container immediately after
 * \core\session\manager::start() and applies the smallest safe response:
 *
 *  - healthy     : the container is already an object. Nothing is changed and
 *                  no reference is reassigned, so Moodle's native alias between
 *                  $GLOBALS['SESSION'] and $_SESSION['SESSION'] is left intact.
 *  - repaired    : the container is malformed and carries no authenticated
 *                  identity (missing, guest or anonymous). It is replaced with
 *                  an empty stdClass and the native alias is restored.
 *  - invalidated : the container is malformed but the payload claims an
 *                  authenticated user. The identity cannot be trusted, so the
 *                  session is terminated through Moodle's own session manager
 *                  and the request continues as an anonymous guest, forcing
 *                  re-authentication. If that native termination cannot
 *                  complete, the previous persisted session is deleted through
 *                  the same manager; if even that cannot be confirmed the
 *                  request is aborted rather than continued with an uncertain
 *                  authentication state.
 *
 * Only the session *container* is ever considered. The $USER object is never
 * rebuilt or repaired: the sole exception is the fail-closed invalidation path,
 * which reduces an untrusted identity to anonymous when the native termination
 * cannot complete. This class deliberately reads no query string, cookie, token,
 * launch parameter or credential; the only session value it reads is the current
 * session id that Moodle's own manager needs to delete the persisted record, and
 * it depends on Moodle only through $CFG and \core\session\manager so that it can
 * be unit tested without a live session or a database.
 *
 * @package    local_ulms_auth
 * @copyright  2026 Bells University of Technology
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class session_integrity {
    /** Marker written to the error log; used for operational monitoring. */
    public const EVENT_MARKER = 'ULMS-SESSION-GUARD';

    /** The session container is already a valid object. */
    public const ACTION_HEALTHY = 'healthy';

    /** The container was malformed with no authenticated identity and was reset. */
    public const ACTION_REPAIRED = 'repaired';

    /** The container was malformed with a claimed identity; the session was terminated. */
    public const ACTION_INVALIDATED = 'invalidated';

    /**
     * Classify a session container value against a claimed identity.
     *
     * @param mixed $container The value of the session container ($_SESSION['SESSION']).
     * @param mixed $user      The value of the session user ($_SESSION['USER']).
     * @param int   $guestid   The site guest user id, excluded from the authenticated claim.
     * @return string One of the ACTION_* constants.
     */
    public static function classify($container, $user, int $guestid = 0): string {
        if (is_object($container)) {
            return self::ACTION_HEALTHY;
        }

        return self::is_authenticated_claim($user, $guestid)
            ? self::ACTION_INVALIDATED
            : self::ACTION_REPAIRED;
    }

    /**
     * The user id claimed by the session payload, or 0 when none is claimed.
     *
     * Only a scalar numeric id is accepted. An array or object id is treated as
     * no claim at all, so malformed data can never be interpreted as an identity.
     *
     * @param mixed $user The value of the session user.
     * @return int
     */
    public static function claimed_user_id($user): int {
        if (!is_object($user) || !isset($user->id)) {
            return 0;
        }

        $id = $user->id;
        if (is_int($id) || is_float($id) || (is_string($id) && is_numeric($id))) {
            return (int)$id;
        }

        return 0;
    }

    /**
     * Whether the payload claims an authenticated (non-guest, non-anonymous) user.
     *
     * @param mixed $user    The value of the session user.
     * @param int   $guestid The site guest user id.
     * @return bool
     */
    public static function is_authenticated_claim($user, int $guestid = 0): bool {
        $id = self::claimed_user_id($user);
        if ($id <= 0) {
            return false;
        }

        return $guestid <= 0 || $id !== $guestid;
    }

    /**
     * The site guest user id, or 0 when it is not yet available.
     *
     * @return int
     */
    public static function guest_id(): int {
        global $CFG;

        return isset($CFG->siteguest) ? (int)$CFG->siteguest : 0;
    }

    /**
     * Read the live session globals, apply the required action and return it.
     *
     * A healthy session is never touched. A malformed anonymous container is
     * replaced with an empty one. A malformed container that claims an
     * authenticated user is terminated through Moodle's session manager. Every
     * non-healthy outcome is logged with the ULMS-SESSION-GUARD marker, and the
     * request target is reduced to a log-safe value so that no query string,
     * session key, token, launch parameter or credential carried in the path can
     * ever reach the log.
     *
     * @param callable|null $terminator Session terminator, injectable for testing.
     *                                  Defaults to \core\session\manager::terminate_current().
     * @return string The action that was applied.
     */
    public static function enforce(?callable $terminator = null): string {
        $session = $GLOBALS['_SESSION'] ?? null;
        $container = (is_array($session) && array_key_exists('SESSION', $session))
            ? $session['SESSION']
            : ($GLOBALS['SESSION'] ?? null);
        $user = (is_array($session) && array_key_exists('USER', $session))
            ? $session['USER']
            : ($GLOBALS['USER'] ?? null);

        $action = self::classify($container, $user, self::guest_id());
        if ($action === self::ACTION_HEALTHY) {
            return $action;
        }

        error_log(self::describe($action, $container, $user, $_SERVER['REQUEST_URI'] ?? null));

        if ($action === self::ACTION_INVALIDATED) {
            self::terminate($terminator);
            return $action;
        }

        self::install_empty_container();

        return $action;
    }

    /**
     * A sanitised one-line diagnostic for the error log.
     *
     * The output never contains the query string, cookies, session ids,
     * authentication tokens, LTI launch parameters or passwords; only the
     * applied action, the container's type, whether an identity was claimed and
     * the log-safe request target are recorded.
     *
     * @param string      $action     The applied action.
     * @param mixed       $container  The raw container value (only its type is logged).
     * @param mixed       $user       The raw session user (only the claim is logged).
     * @param string|null $requesturi Raw request URI, reduced to a log-safe target.
     * @return string
     */
    public static function describe(string $action, $container, $user, ?string $requesturi = null): string {
        return '[' . self::EVENT_MARKER . '] action=' . $action
            . ' container=' . self::type_name($container)
            . ' authenticated_claim=' . (self::is_authenticated_claim($user, self::guest_id()) ? 'yes' : 'no')
            . ' target=' . self::sanitise_request_target($requesturi);
    }

    /**
     * Reduce a request URI to a value that is safe to write to a log.
     *
     * The query string and fragment are always dropped. A secret can also be
     * carried in the path itself - for example a token or an authorisation code
     * used as a URL segment - so the path is only recorded when it is a plain
     * Moodle script path: every segment a short, simple identifier and the last
     * segment a .php file. Anything else, which is where an embedded credential
     * or token is most likely to appear, becomes the literal "redacted". The log
     * line can therefore never contain a secret, whatever a caller passes.
     *
     * @param string|null $requesturi Raw request URI.
     * @return string The log-safe target, or "unknown"/"redacted".
     */
    public static function sanitise_request_target(?string $requesturi): string {
        if ($requesturi === null || $requesturi === '') {
            return 'unknown';
        }

        $path = parse_url($requesturi, PHP_URL_PATH);
        if (!is_string($path) || $path === '' || $path[0] !== '/') {
            return 'unknown';
        }

        // Belt and braces: nothing after a query or fragment delimiter may survive.
        $path = substr($path, 0, strcspn($path, "?#"));

        if ($path === '' || strlen($path) > 100) {
            return 'redacted';
        }

        if (!preg_match('#^/(?:[A-Za-z0-9_.-]{1,20}/)*[A-Za-z0-9_]{1,20}\.php$#', $path)) {
            return 'redacted';
        }

        return $path;
    }

    /**
     * A log-safe type name for an arbitrary value.
     *
     * @param mixed $value Any value.
     * @return string
     */
    public static function type_name($value): string {
        return is_object($value) ? get_class($value) : gettype($value);
    }

    /**
     * Terminate the current session so the previous persisted record can never
     * be reused, then continue as an anonymous guest that must re-authenticate.
     *
     * Moodle's own \core\session\manager::terminate_current() runs first; it
     * regenerates the session id, deletes the persisted record and rebuilds an
     * empty session. If that call does not complete, the previous persisted
     * record is deleted directly through the same manager - the exact step
     * terminate_current() performs for that purpose. If even that cannot be
     * confirmed, the request is stopped rather than allowed to continue with an
     * uncertain authentication state.
     *
     * The fallback is part of invalidation, not of repair: it never attempts to
     * rebuild the $USER object, it only removes an identity that could not be
     * trusted.
     *
     * @param callable|null $terminator Session terminator, injectable for testing.
     * @return void
     */
    private static function terminate(?callable $terminator): void {
        $terminator = $terminator ?? [\core\session\manager::class, 'terminate_current'];

        // The id of the session that must not survive this request, captured
        // before the terminator runs so a partial failure cannot make the
        // fallback delete the wrong record.
        $previoussid = session_id();

        try {
            $terminator();
            return;
        } catch (\Throwable $e) {
            // The native terminator did not complete. Fall through to the direct
            // deletion of the persisted session below.
        }

        if (self::invalidate_persisted_session($previoussid)) {
            \core\session\manager::init_empty_session();
            return;
        }

        self::fail_closed();
    }

    /**
     * Delete the persisted session through Moodle's own session manager.
     *
     * This mirrors the record-removal step \core\session\manager::terminate_current()
     * performs: regenerate the session id when the session is active, then ask
     * the manager to destroy the given id. It is only the fallback for the case
     * where terminate_current() itself could not run. The manager reports true
     * once no record with that id remains, so a true result proves the previous
     * session cannot be reused.
     *
     * @param mixed $previoussid The session id captured before termination was attempted.
     * @return bool True only when the manager confirmed the deletion.
     */
    private static function invalidate_persisted_session($previoussid): bool {
        try {
            if (!is_string($previoussid) || $previoussid === '') {
                // Without the id of the session that was current when
                // invalidation started there is no record whose deletion can be
                // confirmed, so the invalidation is not proven.
                return false;
            }

            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
            }

            return \core\session\manager::destroy($previoussid) === true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Stop the request after reducing the in-memory identity to anonymous.
     *
     * Reached only when the previous persisted session could neither be
     * terminated nor deleted. Continuing would use an identity that cannot be
     * trusted, so a \core\session\exception is raised for Moodle's own handler -
     * the same exception Moodle raises on an unrecoverable session error. The
     * identity is reduced to anonymous first so nothing downstream can read the
     * untrusted claim.
     *
     * @return void
     * @throws \core\session\exception Always.
     */
    private static function fail_closed(): void {
        self::install_empty_container();
        $GLOBALS['USER'] = new \stdClass();
        $GLOBALS['USER']->id = 0;
        if (is_array($GLOBALS['_SESSION'] ?? null)) {
            $_SESSION['USER'] =& $GLOBALS['USER'];
        }

        throw new \core\session\exception('sessionerroruser2', 'error');
    }

    /**
     * Replace the container with an empty stdClass and restore Moodle's native
     * alias between $GLOBALS['SESSION'] and $_SESSION['SESSION'].
     *
     * @return void
     */
    private static function install_empty_container(): void {
        $GLOBALS['SESSION'] = new \stdClass();
        if (is_array($GLOBALS['_SESSION'] ?? null)) {
            $_SESSION['SESSION'] =& $GLOBALS['SESSION'];
        }
    }
}
