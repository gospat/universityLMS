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

namespace local_ulms_auth\local\service\ratelimit;

defined('MOODLE_INTERNAL') || die();

/**
 * Storage contract for the login rate limiter counters.
 *
 * An implementation must guarantee that hit() is an atomic, race-free increment that
 * also guarantees expiry for the counter key, so that concurrent authentication
 * requests can never lose an update and a restriction can never become permanent.
 *
 * Note carefully the two distinct kinds of atomicity. The counter update is atomic in
 * every implementation. Admission is also atomic: the limiter separates a bucket into a
 * *failure ledger* (hit()/inspect()/clear()) and a *reservation* counter. At the
 * pre-login gate it reserves a slot with reserve() on the reservation key for both the
 * combined and the per-account bucket, before the credential is verified, so a burst of
 * simultaneous requests cannot all pass the gate and only record their failures
 * afterwards — the reservation that crosses the allowance is refused at admission time.
 * Each reservation is owned: reserve() records which request took the slot and the later
 * release() only ever hands back that request's own reservation. Ownership is what lets a
 * request complete without disturbing the reservations of other attempts that are still
 * in flight — a bare shared counter cannot tell them apart. Once the outcome is known the
 * reservation is released with release(): it becomes a recorded failure on a genuine
 * credential failure, is simply released for a neutral outcome, and on success the
 * request releases its own reservations and clears the account's failure ledgers. The
 * failure-ledger charge itself is owner-scoped and idempotent (hit_owned()): a duplicate
 * completion of the same attempt charges the ledger exactly once, while two different
 * attempts are each charged. Because a release only ever touches the reservation counter
 * through the owner's own record, a concurrent request can never consume, clear or release
 * another request's recorded failure or in-flight reservation. The shared per-IP abuse
 * bucket stays a pure failure ledger, read at the gate and written on the outcome; see the
 * README for the concurrency contract.
 *
 * All read/write methods return null (from hit()/hit_owned()/inspect()) or false (from
 * clear()/release()) on a storage failure, so the caller can fall back safely, and
 * last_failure() explains a runtime failure so the caller can distinguish a transient
 * outage (reconnect, timeout, memory pressure) from a permanent misconfiguration.
 * Implementations must never throw for an infrastructure failure.
 *
 * @package    local_ulms_auth
 * @copyright  2026 Bells University of Technology
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface counter_store {
    /**
     * Atomically increments a counter and guarantees it expires within the window.
     *
     * @param string $key Bucket key (already namespaced/hashed by the caller).
     * @param int $windowseconds Window length in seconds; the counter expires after it.
     * @return array{count:int,ttl:int}|null Null when the storage is unavailable.
     */
    public function hit(string $key, int $windowseconds): ?array;

    /**
     * Atomically increments a counter at most once per owner, and guarantees expiry.
     *
     * This is the idempotent counterpart of hit(), used when an authentication outcome is
     * recorded. A duplicate completion callback carrying the same owner token must charge
     * the failure ledger exactly once, while two different attempts must each be charged:
     * the owner claim and the increment therefore happen in a single atomic operation, so
     * an uncertain or repeated write can neither double-count nor lose an increment. The
     * owner record expires with the counter's own window, so a duplicate that arrives only
     * after that window elapsed starts a fresh charge rather than being permanently
     * suppressed. The record must not be the admission reservation marker; it is scoped to
     * the counter key and the owner token, so recording a failure can never release, or be
     * released by, an in-flight reservation.
     *
     * @param string $key Bucket key (already namespaced/hashed by the caller).
     * @param int $windowseconds Window length in seconds; the counter expires after it.
     * @param string $owner Opaque, unguessable per-request owner token.
     * @return array{count:int,ttl:int,applied:bool}|null Null when the storage is unavailable.
     */
    public function hit_owned(string $key, int $windowseconds, string $owner): ?array;

    /**
     * Returns the current counter value and remaining lifetime without incrementing it.
     *
     * The observation must be consistent: it must never report a value that was not
     * actually stored, and must never observe a counter part-way through being updated
     * by another process. An implementation that reads a counter while it is being
     * rewritten can under-report it, and an under-counted failure ledger lets an extra
     * request through the admission gate — the observation is part of the enforcement
     * decision, not a best-effort statistic, so a storage failure (rather than a
     * genuinely absent counter, which is zero) must be reported as null.
     *
     * @param string $key Bucket key (already namespaced/hashed by the caller).
     * @param int $windowseconds Window length in seconds.
     * @return array{count:int,ttl:int}|null Null when the storage is unavailable.
     */
    public function inspect(string $key, int $windowseconds): ?array;

    /**
     * Deletes a counter.
     *
     * @param string $key Bucket key.
     * @return bool True when the operation succeeded.
     */
    public function clear(string $key): bool;

    /**
     * Atomically reserves one admission slot owned by $owner and guarantees expiry.
     *
     * This is the pre-login counterpart to release(). It increments the shared reservation
     * counter (bounding concurrent attempts exactly like hit()) and, in the same atomic
     * operation, records that $owner holds one of those slots. That ownership record is
     * what makes the later release owner-scoped: only the request that took the slot can
     * hand it back. The reservation expires with its window, so an attempt that dies
     * between the gate and the outcome never leaks capacity.
     *
     * @param string $key Bucket key (already namespaced/hashed by the caller).
     * @param string $owner Opaque, unguessable per-request owner token.
     * @param int $windowseconds Window length in seconds; the reservation expires after it.
     * @return array{count:int,ttl:int}|null Null when the storage is unavailable.
     */
    public function reserve(string $key, string $owner, int $windowseconds): ?array;

    /**
     * Atomically releases one outstanding reservation owned by $owner, clamped at zero.
     *
     * This is the counterpart to the admission reservation taken by reserve() and is what
     * lets a neutral outcome be refunded, or a failure converted, without decrementing a
     * failure ledger. It is owner-scoped: the release only ever affects the reservation
     * that $owner created, so a request that completes — or that completes twice — can
     * never decrement a reservation belonging to a different in-flight attempt, and a
     * reservation whose window has already elapsed can never decrement a newer window's
     * counter. A reservation that no longer exists (already released, abandoned and
     * expired, or never taken) is a successful no-op.
     *
     * The decrement must be atomic (a compare-and-swap, not a read-modify-write in PHP) so
     * two concurrent releases cannot lose an update or drive the counter below zero, and
     * the key's remaining lifetime must be preserved so an abandoned reservation still
     * expires with the window it was created under.
     *
     * @param string $key Bucket key (already namespaced/hashed by the caller).
     * @param int $windowseconds Window length in seconds, used to detect an elapsed reservation.
     * @param string $owner The owner token that reserve() returned for this request.
     * @return bool True when the operation succeeded; false on a storage failure.
     */
    public function release(string $key, int $windowseconds, string $owner): bool;

    /**
     * Atomically decides admission and, when admitted, reserves one slot owned by $owner.
     *
     * This is the race-free form of the pre-login gate. The gate must refuse an attempt
     * exactly when the bucket it guards has already reached its allowance, and it must do
     * so without a window in which two concurrent requests can both observe a
     * below-allowance bucket and both proceed. Reading the failure ledger with inspect()
     * and then reserving with reserve() cannot provide that guarantee, because the two
     * operations are not atomic with respect to each other.
     *
     * The decision is therefore made inside one critical section that observes the
     * effective pressure of the bucket — the recorded failures plus the outstanding
     * reservations, including the one this call would create — and reserves a slot only
     * when that pressure is still below $limit. On admission the reservation is created
     * exactly as reserve() would create it and the returned count includes it. On refusal
     * the store must be left completely unchanged: no reservation is created, so a refused
     * request never consumes capacity and never has to be refunded.
     *
     * $reservekey is the reservation counter paired with the failure ledger $ledgerkey;
     * the two are separate keys so that converting a reservation into a recorded failure
     * (see settle()) never loses the failure record and refunding a reservation never
     * erases one.
     *
     * @param string $ledgerkey Failure-ledger key (already namespaced/hashed by the caller).
     * @param string $reservekey Reservation-counter key paired with $ledgerkey.
     * @param string $owner Opaque, unguessable per-request owner token.
     * @param int $windowseconds Window length in seconds; any reservation expires after it.
     * @param int $limit Allowance this bucket may reach before admission is refused.
     * @return array{admitted:bool,count:int,ttl:int}|null Null when the storage is unavailable.
     */
    public function admit(string $ledgerkey, string $reservekey, string $owner, int $windowseconds, int $limit): ?array;

    /**
     * Atomically converts this attempt's reservation into one recorded failure.
     *
     * Recording a failure must not pass through a state in which the attempt is counted
     * both as an outstanding reservation and as a recorded failure. Charging the failure
     * ledger and then releasing the reservation as two separate operations creates exactly
     * that window: a concurrent check() observes the doubled pressure and refuses an
     * attempt that should still have been admitted. This method performs the whole
     * conversion in one critical section — the ledger is charged and the owner's
     * reservation refunded together — so the bucket's effective pressure (ledger plus
     * outstanding reservations) is invariant across the call.
     *
     * The ledger charge is owner-scoped and idempotent, exactly like hit_owned(): a
     * duplicate completion of the same attempt charges the ledger at most once (applied is
     * false for the duplicate), while two different attempts are each charged. Refunding a
     * reservation that no longer exists — already released, abandoned and expired, or never
     * taken because the ownerless charge path was used — is a successful no-op.
     *
     * @param string $ledgerkey Failure-ledger key (already namespaced/hashed by the caller).
     * @param string $reservekey Reservation-counter key paired with $ledgerkey.
     * @param int $windowseconds Window length in seconds; the ledger expires after it.
     * @param string $owner Opaque, unguessable per-request owner token.
     * @return array{count:int,ttl:int,applied:bool}|null Null when the storage is unavailable.
     */
    public function settle(string $ledgerkey, string $reservekey, int $windowseconds, string $owner): ?array;

    /**
     * Reports whether the storage is reachable.
     *
     * @return bool
     */
    public function is_available(): bool;

    /**
     * Returns a short identifier for the storage backend, for logging.
     *
     * @return string
     */
    public function name(): string;

    /**
     * Returns the reason for the most recent runtime failure, for logging and triage.
     *
     * This is what lets the limiter decide that a connected backend has started failing
     * operations (memory exhaustion, permission error, timeout, lost connection,
     * malformed response) and hand over to the fallback store instead of silently
     * dropping every increment for the rest of the request.
     *
     * @return string|null Null when no failure has been observed.
     */
    public function last_failure(): ?string;
}
