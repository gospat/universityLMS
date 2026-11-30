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

use local_ulms_auth\local\service\ratelimit\counter_store;
use local_ulms_auth\local\service\ratelimit\file_counter_store;
use local_ulms_auth\local\service\ratelimit\login_outcome;
use local_ulms_auth\local\service\ratelimit\login_rate_limiter;
use local_ulms_auth\local\service\ratelimit\rate_limit_policy;

defined('MOODLE_INTERNAL') || die();

/**
 * Behavioural tests for the login rate limiter using an isolated file store.
 *
 * @package    local_ulms_auth
 * @copyright  2026 Bells University of Technology
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_ulms_auth\local\service\ratelimit\login_rate_limiter
 * @covers     \local_ulms_auth\local\service\ratelimit\rate_limit_policy
 */
final class ratelimit_limiter_test extends \advanced_testcase {
    /**
     * Builds a limiter backed by a fresh isolated file store.
     *
     * @param rate_limit_policy $policy
     * @param string $ip
     * @return login_rate_limiter
     */
    private function limiter(rate_limit_policy $policy, string $ip = '198.51.100.10'): login_rate_limiter {
        return new login_rate_limiter($policy, new file_counter_store(make_request_directory()), $ip);
    }

    public function test_default_policy_matches_documented_thresholds(): void {
        $this->resetAfterTest(true);

        $policy = rate_limit_policy::from_config();
        $buckets = $policy->buckets();

        $this->assertSame(['combo', 'account', 'abuseip'], array_column($buckets, 'name'));
        $this->assertSame(5, $buckets[0]['limit']);
        $this->assertSame(180, $buckets[0]['window']);
        $this->assertSame(10, $buckets[1]['limit']);
        $this->assertSame(900, $buckets[1]['window']);
        $this->assertSame(300, $buckets[2]['limit']);
        $this->assertSame(300, $buckets[2]['window']);

        // Shared-IP handling defaults to progressive detection, not a blanket block, and
        // the degraded backend mode defaults to keeping sign-in available.
        $this->assertSame(rate_limit_policy::IP_MODE_DETECT, $policy->ip_mode());
        $this->assertSame(2, $policy->progressive_combo_limit());
        $this->assertSame(0, $policy->abuse_ip_hard_limit());
        $this->assertSame(rate_limit_policy::DEGRADED_FAILOPEN, $policy->degraded_mode());
        $this->assertTrue($policy->degraded_fail_open());
    }

    public function test_repeated_failures_block_the_combined_bucket(): void {
        $policy = new rate_limit_policy(true, 'file', true, true, 3, 180, 10, 900, 300, 300, 1, 900);
        $limiter = $this->limiter($policy);

        // Each genuine attempt passes the admission gate and is then recorded as a
        // failure. The combined allowance is the number of attempts that may proceed, so
        // exactly three attempts are admitted and the fourth is refused at the gate.
        for ($i = 0; $i < 3; $i++) {
            $this->assertFalse(
                $limiter->check('student1')['blocked'],
                'Attempt ' . ($i + 1) . ' must be admitted while within the allowance.'
            );
            $limiter->record('student1', login_outcome::FAILURE);
        }

        $result = $limiter->check('student1');
        $this->assertTrue($result['blocked']);
        $this->assertSame('combo', $result['bucket']);
        $this->assertGreaterThanOrEqual(1, $result['retry_after']);
    }

    public function test_success_clears_account_counters(): void {
        $policy = new rate_limit_policy(true, 'file', true, true, 99, 180, 3, 900, 300, 300, 1, 900);
        $limiter = $this->limiter($policy);

        $limiter->record('student1', login_outcome::FAILURE);
        $limiter->record('student1', login_outcome::FAILURE);
        $this->assertFalse($limiter->check('student1')['blocked']);

        $limiter->record('student1', login_outcome::SUCCESS);
        $limiter->record('student1', login_outcome::FAILURE);
        $limiter->record('student1', login_outcome::FAILURE);

        $this->assertFalse($limiter->check('student1')['blocked']);
    }

    public function test_success_does_not_reset_ip_abuse_counter(): void {
        // Shared-IP handling defaults to "detect", so crossing the abuse limit tightens
        // the allowance instead of blocking the address.
        $policy = new rate_limit_policy(true, 'file', true, true, 99, 180, 99, 900, 3, 300, 1, 900);
        $limiter = $this->limiter($policy, '203.0.113.50');

        $limiter->record('a', login_outcome::FAILURE);
        $limiter->record('b', login_outcome::FAILURE);
        $limiter->record('c', login_outcome::FAILURE);
        $this->assertTrue($limiter->check('d')['challenged']);

        $limiter->record('a', login_outcome::SUCCESS);

        $result = $limiter->check('d');
        $this->assertSame(3, $result['abuse_level'], 'A success must not reset the shared per-IP abuse counter.');
        $this->assertTrue($result['challenged']);
        $this->assertFalse($result['blocked']);
    }

    public function test_one_account_does_not_block_unrelated_accounts(): void {
        $policy = new rate_limit_policy(true, 'file', true, true, 3, 180, 10, 900, 300, 300, 1, 900);
        $limiter = $this->limiter($policy, '203.0.113.60');

        for ($i = 0; $i < 3; $i++) {
            $limiter->check('victim');
            $limiter->record('victim', login_outcome::FAILURE);
        }

        $this->assertTrue($limiter->check('victim')['blocked']);
        $this->assertFalse($limiter->check('someoneelse')['blocked']);
    }

    public function test_blocked_requests_do_not_extend_the_restriction(): void {
        $policy = new rate_limit_policy(true, 'file', true, true, 1, 120, 10, 900, 300, 300, 1, 900);
        $limiter = $this->limiter($policy);

        // Reserve the single permitted attempt and fail it; every attempt afterwards is
        // refused at the gate.
        $this->assertFalse($limiter->check('student1')['blocked']);
        $limiter->record('student1', login_outcome::FAILURE);
        $first = $limiter->check('student1');
        $this->assertTrue($first['blocked']);

        for ($i = 0; $i < 5; $i++) {
            $again = $limiter->check('student1');
            $this->assertTrue($again['blocked']);
            $this->assertLessThanOrEqual($first['retry_after'], $again['retry_after']);
        }
    }

    public function test_retry_after_reflects_actual_expiry(): void {
        $policy = new rate_limit_policy(true, 'file', true, true, 1, 90, 10, 900, 300, 300, 1, 900);
        $limiter = $this->limiter($policy);

        // The window is anchored to the first admitted attempt, so the remaining
        // lifetime advertised once the allowance is crossed is the whole window.
        $this->assertFalse($limiter->check('student1')['blocked']);
        $limiter->record('student1', login_outcome::FAILURE);
        $result = $limiter->check('student1');

        $this->assertTrue($result['blocked']);
        $this->assertGreaterThanOrEqual(85, $result['retry_after']);
        $this->assertLessThanOrEqual(90, $result['retry_after']);
    }

    public function test_neutral_outcome_does_not_change_counters(): void {
        $policy = new rate_limit_policy(true, 'file', true, true, 1, 180, 10, 900, 300, 300, 1, 900);
        $limiter = $this->limiter($policy);

        // The allowance is a single attempt. Each neutral attempt passes the gate first —
        // taking a reservation — and is then released. If a neutral outcome were charged
        // against the account (the defect this guards against), the reservation would
        // accumulate and the second pass through the gate would be refused.
        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse(
                $limiter->check('student1')['blocked'],
                'Attempt ' . ($i + 1) . ' must still be admitted: a neutral outcome is not a failure.'
            );
            $limiter->record('student1', login_outcome::NEUTRAL);
        }

        $this->assertFalse($limiter->check('student1')['blocked']);
    }

    public function test_refused_attempts_refund_their_admission_reservation(): void {
        // Allowance of one. Once the single permitted attempt has failed, every further
        // attempt is refused at the gate. A refused attempt must hand back the capacity it
        // reserved, otherwise hammering the gate would keep the reservation — and with it
        // the refusal — alive, which is exactly the account-lockout denial-of-service the
        // per-account bound must not introduce.
        $policy = new rate_limit_policy(true, 'file', true, true, 1, 120, 10, 900, 300, 300, 1, 900);
        $store = new file_counter_store(make_request_directory());
        $limiter = new login_rate_limiter($policy, $store, '198.51.100.20');

        $this->assertFalse($limiter->check('student1')['blocked']);
        $limiter->record('student1', login_outcome::FAILURE);

        for ($i = 0; $i < 20; $i++) {
            $this->assertTrue($limiter->check('student1')['blocked']);
        }

        // The reservation counter must be empty after so many refusals; only the single
        // recorded failure remains. The key derivation mirrors login_rate_limiter::keys().
        $identsha = sha1('student1');
        $reservecombo = $store->inspect('reserve:combo:' . sha1('198.51.100.20' . '|' . $identsha), 120);
        $reserveaccount = $store->inspect('reserve:account:' . $identsha, 900);
        $this->assertSame(0, $reservecombo['count'], 'A refused attempt must not leave a reservation behind.');
        $this->assertSame(0, $reserveaccount['count'], 'A refused attempt must not leave an account reservation behind.');

        $combo = $store->inspect('combo:' . sha1('198.51.100.20' . '|' . $identsha), 120);
        $this->assertSame(1, $combo['count'], 'The single recorded failure must still stand.');
    }

    public function test_undecodable_counter_data_fails_over_instead_of_reading_as_empty(): void {
        // A lock-free read can catch a counter file part-way through a rewrite and fail to
        // decode it. That is not an empty bucket: reporting it as zero is exactly what lets
        // a request through the gate that the allowance should have refused. A payload that
        // still will not decode when re-read under the writer's lock is a genuine storage
        // fault, so it must be surfaced as null and the caller must fail over rather than
        // enforce against a bucket of unknown state.
        $dir = make_request_directory();
        $store = new file_counter_store($dir);

        // A missing counter is genuinely an empty bucket.
        $this->assertSame(0, $store->inspect('absent', 120)['count']);

        // A valid counter is read back as written.
        $store->hit('valid', 120);
        $this->assertSame(1, $store->inspect('valid', 120)['count']);

        // Overwrite a counter with an undecodable payload.
        $path = $dir . DIRECTORY_SEPARATOR . sha1('broken') . '.json';
        file_put_contents($path, '{"start":');
        $this->assertNull(
            $store->inspect('broken', 120),
            'Unreadable counter data must fail over, never be reported as an empty bucket.'
        );
    }

    public function test_settlement_converts_a_reservation_into_one_charge_atomically(): void {
        // The gate reserves a slot; recording a genuine failure must convert that
        // reservation into exactly one recorded failure. If the charge and the refund
        // happened in separate steps, a concurrent gate could observe both at once and
        // under-admit — the second defect this guards against. The conversion is one
        // critical section, so the bucket's effective pressure (ledger + reserved) never
        // transiently doubles: exactly one unit of pressure exists throughout.
        $dir = make_request_directory();
        $store = new file_counter_store($dir);

        $admission = $store->admit('ledger', 'reserve', 'owner-a', 120, 5);
        $this->assertTrue($admission['admitted']);
        $this->assertSame(0, $store->inspect('ledger', 120)['count']);
        $this->assertSame(1, $store->inspect('reserve', 120)['count'], 'The reservation is the only pressure so far.');

        $settled = $store->settle('ledger', 'reserve', 120, 'owner-a');
        $this->assertTrue($settled['applied']);
        $this->assertSame(1, $store->inspect('ledger', 120)['count'], 'The failure must now be recorded.');
        $this->assertSame(0, $store->inspect('reserve', 120)['count'], 'The reservation must be refunded as it is charged.');

        // A duplicate completion is idempotent: the ledger is never charged twice.
        $again = $store->settle('ledger', 'reserve', 120, 'owner-a');
        $this->assertFalse($again['applied']);
        $this->assertSame(1, $store->inspect('ledger', 120)['count'], 'A duplicate completion must not double charge.');
    }

    public function test_settlement_refunds_only_the_owners_own_reservation(): void {
        // Two requests hold a reservation on the same bucket. Settling one must charge the
        // ledger and refund only that request's own slot, leaving the other request's
        // reservation untouched so it still holds its capacity.
        $dir = make_request_directory();
        $store = new file_counter_store($dir);

        $this->assertTrue($store->admit('ledger', 'reserve', 'owner-a', 120, 5)['admitted']);
        $this->assertTrue($store->admit('ledger', 'reserve', 'owner-b', 120, 5)['admitted']);
        $this->assertSame(2, $store->inspect('reserve', 120)['count']);

        $store->settle('ledger', 'reserve', 120, 'owner-a');
        $this->assertSame(1, $store->inspect('ledger', 120)['count']);
        $this->assertSame(
            1,
            $store->inspect('reserve', 120)['count'],
            'Settling one request must not refund another request\'s reservation.'
        );

        // The surviving reservation is still owned by its own request and can be released.
        $this->assertTrue($store->release('reserve', 120, 'owner-b'));
        $this->assertSame(0, $store->inspect('reserve', 120)['count']);
    }

    public function test_malformed_counter_data_fails_admission_and_settlement(): void {
        // admit() and settle() read both the failure ledger and its paired reservation in
        // one critical section. Counter data that will not decode, or that is not a
        // structure this store wrote, is a storage fault and never an empty bucket:
        // admitting against it would let through an attempt the allowance should have
        // refused, and settling against it could lose a recorded charge.
        $dir = make_request_directory();
        $store = new file_counter_store($dir);

        // An undecodable ledger fails admission.
        file_put_contents($dir . DIRECTORY_SEPARATOR . sha1('ledger') . '.json', '{"start":');
        $this->assertNull(
            $store->admit('ledger', 'reserve', 'owner-a', 120, 5),
            'An undecodable ledger must fail admission, never admit against a corrupt counter.'
        );

        // An undecodable reservation fails admission too.
        file_put_contents($dir . DIRECTORY_SEPARATOR . sha1('reserve') . '.json', 'not-json');
        $this->assertNull(
            $store->admit('ledger2', 'reserve', 'owner-a', 120, 5),
            'An undecodable reservation counter must fail admission.'
        );

        // An undecodable ledger fails settlement.
        file_put_contents($dir . DIRECTORY_SEPARATOR . sha1('ledger3') . '.json', '{"start":');
        $this->assertNull(
            $store->settle('ledger3', 'reserve3', 120, 'owner-a'),
            'An undecodable ledger must fail settlement rather than be read as empty.'
        );

        // A decodable payload that is not a structure this store wrote fails both reads and
        // settlement instead of being coerced to a valid zero counter.
        $invalid = json_encode(['start' => time(), 'count' => 'lots']);
        file_put_contents($dir . DIRECTORY_SEPARATOR . sha1('badstruct') . '.json', $invalid);
        $this->assertNull(
            $store->inspect('badstruct', 120),
            'A structurally invalid counter must not be read as an empty bucket.'
        );
        $this->assertNull(
            $store->settle('badstruct', 'reserve4', 120, 'owner-a'),
            'A structurally invalid ledger must fail settlement.'
        );
    }

    public function test_unreadable_counter_file_is_a_storage_fault(): void {
        // A counter file that exists but cannot be opened or read is inaccessible, not
        // missing. Reporting it as an empty bucket would silently lift the restriction it
        // holds, so it is surfaced as a storage fault so the caller can fail over.
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            $this->markTestSkipped('File permission checks are bypassed for the root user.');
        }

        $dir = make_request_directory();
        $store = new file_counter_store($dir);
        $this->assertSame(1, $store->hit('secret', 120)['count']);

        $path = $dir . DIRECTORY_SEPARATOR . sha1('secret') . '.json';
        $this->assertTrue(chmod($path, 0000), 'The counter file must be made unreadable for this test.');
        try {
            $this->assertNull(
                $store->inspect('secret', 120),
                'An unreadable counter must be a storage fault, never an empty bucket.'
            );
            $this->assertNull(
                $store->admit('secret', 'secretreserve', 'owner-a', 120, 5),
                'Admission must fail when its ledger cannot be read.'
            );
            $this->assertNull(
                $store->settle('secret', 'secretreserve', 120, 'owner-a'),
                'Settlement must fail when its ledger cannot be read.'
            );
        } finally {
            chmod($path, 0644);
        }
    }

    public function test_a_counter_write_that_cannot_be_persisted_is_a_storage_fault(): void {
        // A counter state that cannot be encoded — here an owner token that is not valid
        // UTF-8 — must be reported as a failed write and never silently dropped. Reporting
        // an admission whose reservation was not recorded would let an attempt through with
        // no accounting at all, and a lost settlement would under-count the ledger.
        $store = new file_counter_store(make_request_directory());
        $unencodable = "\xB1\x31";

        $this->assertNull(
            $store->hit_owned('ledger', 120, $unencodable),
            'A charge that cannot be persisted must not be reported as recorded.'
        );
        $this->assertNull(
            $store->reserve('reserve', $unencodable, 120),
            'A reservation that cannot be persisted must not be reported as taken.'
        );
        $this->assertNull(
            $store->admit('ledger', 'reserve', $unencodable, 120, 5),
            'Admission must never be reported as successful when its reservation was not recorded.'
        );
        $this->assertNull(
            $store->settle('ledger', 'reserve', 120, $unencodable),
            'A settlement that cannot record its charge must fail rather than lose it.'
        );
    }

    public function test_initialised_empty_counter_reads_as_zero(): void {
        // admit() and settle() open both the ledger and its reservation for locking, which
        // creates an empty file for whichever counter they do not write on this call. An
        // empty-but-existing counter is a valid, initialised, unused counter and reads as
        // zero — never as a storage fault.
        $dir = make_request_directory();
        $store = new file_counter_store($dir);
        file_put_contents($dir . DIRECTORY_SEPARATOR . sha1('ledger') . '.json', '');

        $this->assertSame(
            ['count' => 0, 'ttl' => 0],
            $store->inspect('ledger', 120),
            'An initialised-but-unwritten counter is an empty bucket, not a storage fault.'
        );

        $admission = $store->admit('ledger', 'reserve', 'owner-a', 120, 5);
        $this->assertTrue($admission['admitted']);
        $this->assertSame(1, $store->inspect('reserve', 120)['count']);
        $this->assertSame(0, $store->inspect('ledger', 120)['count']);
    }

    public function test_atomic_admission_bounds_concurrency_and_scopes_ownership(): void {
        // The atomic admission must still bound concurrent admissions exactly at the limit
        // and still scope each reservation to its own owner: a refused attempt leaves no
        // reservation behind, and settling one owner refunds only that owner's slot.
        $store = new file_counter_store(make_request_directory());
        $window = 120;
        $limit = 3;

        $owners = [];
        for ($i = 0; $i < $limit; $i++) {
            $owner = 'owner-' . $i;
            $result = $store->admit('ledger', 'reserve', $owner, $window, $limit);
            $this->assertTrue($result['admitted'], 'Attempt ' . ($i + 1) . ' must be within the limit.');
            $owners[] = $owner;
        }
        $this->assertSame($limit, $store->inspect('reserve', $window)['count']);

        // The next attempt is refused and consumes no capacity.
        $refused = $store->admit('ledger', 'reserve', 'owner-refused', $window, $limit);
        $this->assertFalse($refused['admitted']);
        $this->assertSame(
            $limit,
            $store->inspect('reserve', $window)['count'],
            'A refused attempt must not leave a reservation behind.'
        );

        // Settling one owner charges the ledger once and refunds only that owner's slot.
        $this->assertTrue($store->settle('ledger', 'reserve', $window, $owners[0])['applied']);
        $this->assertSame(1, $store->inspect('ledger', $window)['count']);
        $this->assertSame(
            $limit - 1,
            $store->inspect('reserve', $window)['count'],
            'Only the settling owner\'s reservation is refunded.'
        );
    }

    public function test_a_corrupt_primary_counter_fails_over_without_lifting_the_restriction(): void {
        // A counter file that has become corrupt on the authoritative backend is a storage
        // fault, not an empty bucket. The request must fail over to the standby mirror,
        // which still proves the active restriction, rather than lift it. This is the
        // end-to-end consequence of read_locked() surfacing corruption as null.
        $primarydir = make_request_directory();
        $primary = new file_counter_store($primarydir);
        $fallback = new file_counter_store(make_request_directory());
        $policy = new rate_limit_policy(
            true,
            'redis',
            true,
            true,
            1,
            180,
            99,
            900,
            99,
            300,
            1,
            900,
            rate_limit_policy::IP_MODE_OFF
        );
        $ip = '203.0.113.96';
        $identsha = sha1('student1');

        // While the primary is healthy, one failure trips the combined allowance, and the
        // charge is mirrored onto the standby.
        $limiter = new login_rate_limiter($policy, $primary, $ip, $fallback);
        $owner = $limiter->check('student1')['owner'];
        $this->assertIsString($owner);
        $limiter->record('student1', login_outcome::FAILURE, $owner);

        // The primary's combined-bucket ledger becomes corrupt.
        $combokey = 'combo:' . sha1($ip . '|' . $identsha);
        file_put_contents($primarydir . DIRECTORY_SEPARATOR . sha1($combokey) . '.json', '{"start":');

        // A new attempt must not be admitted: the corrupt primary fails over to the mirror,
        // which still proves the active restriction.
        $next = new login_rate_limiter($policy, $primary, $ip, $fallback);
        $result = $next->check('student1');
        $this->assertTrue($result['blocked'], 'A corrupted counter must fail over, never lift an active restriction.');
        $this->assertSame('combo', $result['bucket']);
        $this->assertFalse($result['degraded'], 'A healthy standby must serve the request without degrading.');
    }

    public function test_invalid_outcome_is_ignored(): void {
        // An unrecognised outcome must never be mistaken for a credential failure. The
        // attempt takes a reservation at the gate; because the outcome is unknown the
        // limiter neither charges the failure ledger nor guesses, so no failure is
        // recorded — the abandoned reservation simply expires with its window.
        $policy = new rate_limit_policy(true, 'file', true, true, 1, 180, 10, 900, 300, 300, 1, 900);
        $store = new file_counter_store(make_request_directory());
        $limiter = new login_rate_limiter($policy, $store, '198.51.100.30');

        $this->assertFalse($limiter->check('student1')['blocked']);
        $limiter->record('student1', 'something-else');

        // The failure ledger is untouched: an unknown outcome is not a failure.
        $identsha = sha1('student1');
        $this->assertSame(0, $store->inspect('combo:' . sha1('198.51.100.30' . '|' . $identsha), 180)['count']);
        $this->assertSame(0, $store->inspect('account:' . $identsha, 900)['count']);
    }

    public function test_disabled_policy_never_blocks(): void {
        $policy = new rate_limit_policy(false, 'file', true, true, 1, 180, 1, 900, 1, 300, 1, 900);
        $limiter = $this->limiter($policy);

        for ($i = 0; $i < 10; $i++) {
            $limiter->record('student1', login_outcome::FAILURE);
        }

        $this->assertFalse($limiter->check('student1')['blocked']);
    }

    public function test_distributed_attempts_are_caught_by_the_account_bucket(): void {
        $policy = new rate_limit_policy(true, 'file', true, true, 5, 180, 4, 900, 300, 300, 1, 900);

        // Every address in the spray shares one counter store, exactly as the
        // backend's shared storage would. The per-IP buckets stay isolated
        // (combo keys include the IP, abuseip is per-IP) while the per-account
        // bucket is deliberately shared, so a distributed attack against a
        // single account must still trip the account threshold.
        $store = new file_counter_store(make_request_directory());
        $addresses = ['198.51.100.1', '198.51.100.2', '198.51.100.3', '198.51.100.4'];

        foreach ($addresses as $ip) {
            $limiter = new login_rate_limiter($policy, $store, $ip);
            // No single address reaches the combo limit (5) on its own.
            $this->assertFalse($limiter->check('target')['blocked']);
            $limiter->record('target', login_outcome::FAILURE);
        }

        // A fifth address is blocked purely on the per-account counter.
        $attacker = new login_rate_limiter($policy, $store, '198.51.100.5');
        $result = $attacker->check('target');
        $this->assertTrue($result['blocked']);
        $this->assertSame('account', $result['bucket']);

        // The restriction is account-scoped: an unrelated account from the
        // same fifth address is not caught up in the lockout.
        $this->assertFalse($attacker->check('unrelated')['blocked']);
    }

    public function test_ip_abuse_threshold_does_not_block_unrelated_legitimate_accounts(): void {
        // A shared campus/NAT address accumulates failures on several different accounts
        // until the per-IP abuse limit is crossed. Unrelated legitimate accounts sharing
        // that address must still be able to authenticate.
        $policy = new rate_limit_policy(true, 'file', true, true, 5, 180, 10, 900, 4, 300, 1, 900);
        $limiter = $this->limiter($policy, '203.0.113.70');

        foreach (['spray1', 'spray2', 'spray3', 'spray4'] as $account) {
            $limiter->record($account, login_outcome::FAILURE);
        }

        $result = $limiter->check('legitimate_student');
        $this->assertFalse($result['blocked'], 'A shared address must not block an unrelated account.');
        $this->assertTrue($result['challenged'], 'The address is flagged as abusive.');
        $this->assertGreaterThanOrEqual(4, $result['abuse_level']);

        // The legitimate user can complete a sign-in: a success clears their own counters.
        $limiter->record('legitimate_student', login_outcome::SUCCESS);
        $this->assertFalse($limiter->check('legitimate_student')['blocked']);
    }

    public function test_progressive_protection_tightens_the_allowance_for_an_abusive_address(): void {
        $policy = new rate_limit_policy(
            true,
            'file',
            true,
            true,
            5,
            180,
            99,
            900,
            3,
            300,
            1,
            900,
            rate_limit_policy::IP_MODE_DETECT,
            2
        );
        $limiter = $this->limiter($policy, '203.0.113.71');

        // Push the address over the per-IP abuse limit.
        $limiter->record('a', login_outcome::FAILURE);
        $limiter->record('b', login_outcome::FAILURE);
        $limiter->record('c', login_outcome::FAILURE);
        $this->assertTrue($limiter->check('d')['challenged']);

        // A single account on that address now gets the tightened allowance (2), not the
        // full combined allowance (5): two attempts are admitted, the third is refused.
        $this->assertFalse($limiter->check('target')['blocked']);
        $limiter->record('target', login_outcome::FAILURE);
        $this->assertFalse($limiter->check('target')['blocked']);
        $limiter->record('target', login_outcome::FAILURE);

        $result = $limiter->check('target');
        $this->assertTrue($result['blocked']);
        $this->assertSame('combo', $result['bucket']);
    }

    public function test_legacy_block_mode_still_blocks_the_whole_address(): void {
        $policy = new rate_limit_policy(
            true,
            'file',
            true,
            true,
            99,
            180,
            99,
            900,
            3,
            300,
            1,
            900,
            rate_limit_policy::IP_MODE_BLOCK
        );
        $limiter = $this->limiter($policy, '203.0.113.74');

        $limiter->record('a', login_outcome::FAILURE);
        $limiter->record('b', login_outcome::FAILURE);
        $limiter->record('c', login_outcome::FAILURE);

        $result = $limiter->check('d');
        $this->assertTrue($result['blocked'], 'The legacy block mode must preserve the blanket address block.');
        $this->assertSame('abuseip', $result['bucket']);
    }

    public function test_abuse_hard_limit_blocks_only_when_explicitly_enabled(): void {
        $policy = new rate_limit_policy(
            true,
            'file',
            true,
            true,
            99,
            180,
            99,
            900,
            3,
            300,
            1,
            900,
            rate_limit_policy::IP_MODE_DETECT,
            2,
            6
        );
        $limiter = $this->limiter($policy, '203.0.113.72');

        for ($i = 0; $i < 6; $i++) {
            $limiter->record('acct' . $i, login_outcome::FAILURE);
        }

        $result = $limiter->check('someone');
        $this->assertTrue($result['blocked']);
        $this->assertSame('abuseip', $result['bucket']);
    }

    public function test_ip_mode_off_ignores_the_abuse_bucket(): void {
        $policy = new rate_limit_policy(
            true,
            'file',
            true,
            true,
            99,
            180,
            99,
            900,
            2,
            300,
            1,
            900,
            rate_limit_policy::IP_MODE_OFF
        );
        $limiter = $this->limiter($policy, '203.0.113.73');

        for ($i = 0; $i < 5; $i++) {
            $limiter->record('acct' . $i, login_outcome::FAILURE);
        }

        $result = $limiter->check('someone');
        $this->assertFalse($result['blocked']);
        $this->assertSame(0, $result['abuse_level'], 'The off mode must not accumulate per-IP abuse at all.');
    }

    public function test_runtime_store_failure_transitions_to_the_fallback(): void {
        $policy = new rate_limit_policy(
            true,
            'redis',
            true,
            true,
            99,
            180,
            3,
            900,
            99,
            300,
            1,
            900,
            rate_limit_policy::IP_MODE_OFF
        );
        $primary = new ratelimit_toggle_store(new file_counter_store(make_request_directory()));
        $fallback = new file_counter_store(make_request_directory());
        $limiter = new login_rate_limiter($policy, $primary, '203.0.113.80', $fallback);

        // The backend connected successfully, but every operation now fails at runtime.
        $primary->broken = true;

        // No increment may be dropped: each failure is replayed on the fallback.
        $limiter->record('student1', login_outcome::FAILURE);
        $this->assertFalse($limiter->check('student1')['blocked']);
        $limiter->record('student1', login_outcome::FAILURE);
        $this->assertFalse($limiter->check('student1')['blocked']);
        $limiter->record('student1', login_outcome::FAILURE);

        $result = $limiter->check('student1');
        $this->assertTrue($result['blocked'], 'All three increments must have landed on the fallback.');
        $this->assertSame('account', $result['bucket']);
        $this->assertSame('simulated_runtime_failure', $primary->last_failure());
    }

    public function test_active_restriction_survives_a_backend_transition_and_recovery(): void {
        $policy = new rate_limit_policy(
            true,
            'redis',
            true,
            true,
            1,
            180,
            99,
            900,
            99,
            300,
            1,
            900,
            rate_limit_policy::IP_MODE_OFF
        );
        $primary = new ratelimit_toggle_store(new file_counter_store(make_request_directory()));
        $fallback = new file_counter_store(make_request_directory());

        // While the primary is healthy, an account trips the combined allowance.
        $healthy = new login_rate_limiter($policy, $primary, '203.0.113.85', $fallback);
        $this->assertFalse($healthy->check('student1')['blocked'], 'The first attempt is admitted.');
        $this->assertTrue($healthy->check('student1')['blocked'], 'The second attempt trips the allowance.');
        $healthy->record('student1', login_outcome::FAILURE);

        // The primary now fails at runtime (OOM / NOPERM / timeout). The restriction must
        // not be bypassed by inducing the failure: the standby mirror already holds it.
        $primary->broken = true;
        $degraded = new login_rate_limiter($policy, $primary, '203.0.113.85', $fallback);
        $this->assertTrue(
            $degraded->check('student1')['blocked'],
            'A live restriction must survive the transition to the fallback store.'
        );

        // The primary recovers, but its counter is behind the standby mirror. Recovery
        // must not be able to reset the restriction: the stronger observation wins.
        $primary->broken = false;
        $recovered = new login_rate_limiter($policy, $primary, '203.0.113.85', $fallback);
        $this->assertTrue(
            $recovered->check('student1')['blocked'],
            'Recovery must not reset an active restriction; the stronger observation wins.'
        );
    }

    public function test_intermittent_primary_failures_are_completed_on_the_mirror(): void {
        $policy = new rate_limit_policy(
            true,
            'redis',
            true,
            true,
            99,
            180,
            3,
            900,
            99,
            300,
            1,
            900,
            rate_limit_policy::IP_MODE_OFF
        );
        $primary = new ratelimit_toggle_store(new file_counter_store(make_request_directory()));
        $fallback = new file_counter_store(make_request_directory());
        $ip = '203.0.113.86';

        // Request 1 — the primary is healthy, so the failure is written to both stores.
        $limiter = new login_rate_limiter($policy, $primary, $ip, $fallback);
        $this->assertFalse($limiter->check('student1')['blocked']);
        $limiter->record('student1', login_outcome::FAILURE);

        // Request 2 — the primary times out mid-operation. The failure must still be
        // accounted, so it is completed on the standby mirror.
        $primary->broken = true;
        $limiter = new login_rate_limiter($policy, $primary, $ip, $fallback);
        $this->assertFalse($limiter->check('student1')['blocked']);
        $limiter->record('student1', login_outcome::FAILURE);

        // Request 3 — the primary has recovered but is behind. A third failure crosses the
        // account allowance, which the mirror proves even though the primary alone does not.
        $primary->broken = false;
        $limiter = new login_rate_limiter($policy, $primary, $ip, $fallback);
        $limiter->record('student1', login_outcome::FAILURE);

        $result = $limiter->check('student1');
        $this->assertTrue($result['blocked'], 'An intermittent failure must not be able to reset the count.');
        $this->assertSame('account', $result['bucket']);
    }

    public function test_fail_open_degraded_mode_allows_sign_in_but_reports_it(): void {
        $policy = new rate_limit_policy(
            true,
            'redis',
            false,
            true,
            3,
            180,
            10,
            900,
            300,
            300,
            1,
            900,
            rate_limit_policy::IP_MODE_DETECT,
            2,
            0,
            rate_limit_policy::DEGRADED_FAILOPEN
        );
        $primary = new ratelimit_toggle_store(new file_counter_store(make_request_directory()));
        $primary->broken = true;
        $limiter = new login_rate_limiter($policy, $primary, '203.0.113.90');

        $result = $limiter->check('student1');
        $this->assertTrue($result['degraded']);
        $this->assertFalse($result['blocked'], 'Fail-open must not create a system-wide sign-in outage.');
        $this->assertSame(0, $result['retry_after']);
    }

    public function test_fail_closed_degraded_mode_denies_sign_in_with_a_bounded_retry(): void {
        $policy = new rate_limit_policy(
            true,
            'redis',
            false,
            true,
            3,
            180,
            10,
            900,
            300,
            300,
            15,
            900,
            rate_limit_policy::IP_MODE_DETECT,
            2,
            0,
            rate_limit_policy::DEGRADED_FAILCLOSED
        );
        $primary = new ratelimit_toggle_store(new file_counter_store(make_request_directory()));
        $primary->broken = true;
        $limiter = new login_rate_limiter($policy, $primary, '203.0.113.91');

        $result = $limiter->check('student1');
        $this->assertTrue($result['degraded']);
        $this->assertTrue($result['blocked']);
        $this->assertSame('degraded', $result['bucket']);
        $this->assertSame(15, $result['retry_after'], 'Fail-closed must advertise the clamped minimum retry.');
    }

    public function test_failure_of_both_backends_enters_degraded_mode(): void {
        $policy = new rate_limit_policy(
            true,
            'redis',
            true,
            true,
            3,
            180,
            10,
            900,
            300,
            300,
            15,
            900,
            rate_limit_policy::IP_MODE_DETECT,
            2,
            0,
            rate_limit_policy::DEGRADED_FAILCLOSED
        );
        $primary = new ratelimit_toggle_store(new file_counter_store(make_request_directory()));
        $primary->broken = true;
        $fallback = new ratelimit_toggle_store(new file_counter_store(make_request_directory()));
        $fallback->broken = true;
        $limiter = new login_rate_limiter($policy, $primary, '203.0.113.92', $fallback);

        $result = $limiter->check('student1');
        $this->assertTrue($result['degraded']);
        $this->assertTrue($result['blocked']);
        $this->assertSame('degraded', $result['bucket']);
    }

    public function test_success_releases_only_its_own_reservation_while_others_are_in_flight(): void {
        // The allowance is ample, so two simultaneous attempts are both admitted and each
        // holds its own reservation. A sign-in for one of them must hand back only that
        // request's own slot: the reservations of requests still in flight must survive.
        $policy = new rate_limit_policy(true, 'file', true, true, 10, 120, 10, 900, 300, 300, 1, 900);
        $store = new file_counter_store(make_request_directory());
        $ip = '198.51.100.40';

        // Two independent requests for the same account arrive together. Each carries its
        // own owner token, exactly as the facade hands one back per enforce_pre_login().
        $requesta = new login_rate_limiter($policy, $store, $ip);
        $requestb = new login_rate_limiter($policy, $store, $ip);
        $ownera = $requesta->check('student1')['owner'];
        $ownerb = $requestb->check('student1')['owner'];
        $this->assertIsString($ownera);
        $this->assertIsString($ownerb);
        $this->assertNotSame($ownera, $ownerb, 'Each attempt must carry its own owner token.');

        // Both buckets now hold two reservations. The key derivation mirrors
        // login_rate_limiter::keys().
        $identsha = sha1('student1');
        $reservecombo = 'reserve:combo:' . sha1($ip . '|' . $identsha);
        $reserveaccount = 'reserve:account:' . $identsha;
        $this->assertSame(2, $store->inspect($reservecombo, 120)['count']);
        $this->assertSame(2, $store->inspect($reserveaccount, 900)['count']);

        // Request A signs in. It releases only its own reservation in each bucket; the
        // still-in-flight request B keeps its slot.
        $requesta->record('student1', login_outcome::SUCCESS, $ownera);
        $this->assertSame(1, $store->inspect($reservecombo, 120)['count'], 'A sign-in must not release another request\'s reservation.');
        $this->assertSame(1, $store->inspect($reserveaccount, 900)['count']);

        // Request B then completes and hands back its own slot.
        $requestb->record('student1', login_outcome::FAILURE, $ownerb);
        $this->assertSame(0, $store->inspect($reservecombo, 120)['count']);
        $this->assertSame(0, $store->inspect($reserveaccount, 900)['count']);
    }

    public function test_duplicate_completion_cannot_release_another_reservation(): void {
        $policy = new rate_limit_policy(true, 'file', true, true, 10, 120, 10, 900, 300, 300, 1, 900);
        $store = new file_counter_store(make_request_directory());
        $ip = '198.51.100.41';

        $requesta = new login_rate_limiter($policy, $store, $ip);
        $requestb = new login_rate_limiter($policy, $store, $ip);
        $ownera = $requesta->check('student1')['owner'];
        $requestb->check('student1');

        $identsha = sha1('student1');
        $reservecombo = 'reserve:combo:' . sha1($ip . '|' . $identsha);
        $reserveaccount = 'reserve:account:' . $identsha;
        $this->assertSame(2, $store->inspect($reservecombo, 120)['count']);
        $this->assertSame(2, $store->inspect($reserveaccount, 900)['count']);

        // Request A completes and then completes again — a duplicated outcome callback.
        // The second completion finds no live reservation of its own and is a no-op, so it
        // can never consume request B's still-held slot.
        $requesta->record('student1', login_outcome::SUCCESS, $ownera);
        $requesta->record('student1', login_outcome::SUCCESS, $ownera);
        $this->assertSame(1, $store->inspect($reservecombo, 120)['count']);
        $this->assertSame(1, $store->inspect($reserveaccount, 900)['count']);
    }

    public function test_completion_after_reservation_expiration_cannot_release_a_newer_window(): void {
        // A reservation taken in an earlier window must never be able to decrement a
        // reservation taken in a newer one. The owner record expires with the reservation's
        // own window, so a late completion finds nothing of its own to release. A bucket's
        // window is fixed by policy, so both attempts use the same window here.
        $store = new file_counter_store(make_request_directory());
        $key = 'reserve:combo:expired';
        $staleowner = 'stale-owner-token';
        $freshowner = 'fresh-owner-token';
        $window = 2;

        // A reservation in a short window, then left to lapse.
        $this->assertIsArray($store->reserve($key, $staleowner, $window));
        sleep($window + 1);

        // A new window opens: the counter and the owner map roll over, and a new request
        // takes the only live reservation.
        $this->assertIsArray($store->reserve($key, $freshowner, $window));
        $this->assertSame(1, $store->inspect($key, $window)['count']);

        // The stale completion is a harmless no-op — it cannot free the newer window's slot.
        $this->assertTrue($store->release($key, $window, $staleowner));
        $this->assertSame(1, $store->inspect($key, $window)['count'], 'An expired reservation must not release a newer window\'s slot.');

        // The live reservation can still be released by its own request.
        $this->assertTrue($store->release($key, $window, $freshowner));
        $this->assertSame(0, $store->inspect($key, $window)['count']);
    }

    public function test_duplicate_failure_completion_charges_the_ledger_once(): void {
        // A controller may record the same credential failure more than once — a retried
        // callback, a replayed outcome, a duplicated completion. The failure ledger must be
        // charged exactly once for that attempt: charging it again would let a single wrong
        // password lock an account out faster than the policy allows.
        $policy = new rate_limit_policy(true, 'file', true, true, 10, 120, 10, 900, 300, 300, 1, 900);
        $store = new file_counter_store(make_request_directory());
        $ip = '198.51.100.44';

        $limiters = [];
        $owners = [];
        for ($i = 0; $i < 2; $i++) {
            $limiter = new login_rate_limiter($policy, $store, $ip);
            $owners[$i] = $limiter->check('student1')['owner'];
            $limiters[$i] = $limiter;
        }

        $identsha = sha1('student1');
        $combokey = 'combo:' . sha1($ip . '|' . $identsha);
        $accountkey = 'account:' . $identsha;

        // The first attempt is completed three times. Only the first completion is charged.
        $limiters[0]->record('student1', login_outcome::FAILURE, $owners[0]);
        $limiters[0]->record('student1', login_outcome::FAILURE, $owners[0]);
        $limiters[0]->record('student1', login_outcome::FAILURE, $owners[0]);
        $this->assertSame(1, $store->inspect($combokey, 120)['count'], 'A duplicate completion must not inflate the combined ledger.');
        $this->assertSame(1, $store->inspect($accountkey, 900)['count'], 'A duplicate completion must not inflate the account ledger.');

        // A genuinely different attempt — a different owner token — is still charged, so
        // idempotency never turns into an under-count.
        $limiters[1]->record('student1', login_outcome::FAILURE, $owners[1]);
        $this->assertSame(2, $store->inspect($combokey, 120)['count']);
        $this->assertSame(2, $store->inspect($accountkey, 900)['count']);
    }

    public function test_duplicate_failure_completion_is_idempotent_on_the_mirror(): void {
        // The idempotency record is written to the standby mirror with the same owner token,
        // so a duplicate completion cannot double-charge whichever store later becomes
        // authoritative.
        $policy = new rate_limit_policy(true, 'redis', true, true, 10, 120, 10, 900, 300, 300, 1, 900);
        $primary = new file_counter_store(make_request_directory());
        $mirror = new file_counter_store(make_request_directory());
        $ip = '198.51.100.45';

        $limiter = new login_rate_limiter($policy, $primary, $ip, $mirror);
        $owner = $limiter->check('student1')['owner'];
        $this->assertIsString($owner);

        $identsha = sha1('student1');
        $combokey = 'combo:' . sha1($ip . '|' . $identsha);

        $limiter->record('student1', login_outcome::FAILURE, $owner);
        $limiter->record('student1', login_outcome::FAILURE, $owner);

        $this->assertSame(1, $primary->inspect($combokey, 120)['count'], 'The authoritative ledger must be charged once.');
        $this->assertSame(1, $mirror->inspect($combokey, 120)['count'], 'The mirror must be charged once, and not again on a duplicate.');
    }

    public function test_owned_failure_charge_is_idempotent_and_expires_with_the_window(): void {
        // The idempotency record is written with the counter's own window and reset with it,
        // so it suppresses a duplicate within the window but never permanently swallows a
        // genuinely delayed completion arriving in a later window.
        $store = new file_counter_store(make_request_directory());
        $key = 'combo:owned-expiry';
        $owner = 'owner-token-a';
        $window = 2;

        $first = $store->hit_owned($key, $window, $owner);
        $this->assertSame(1, $first['count']);
        $this->assertTrue($first['applied']);

        // A duplicate within the window is a no-op.
        $duplicate = $store->hit_owned($key, $window, $owner);
        $this->assertSame(1, $duplicate['count']);
        $this->assertFalse($duplicate['applied'], 'A duplicate charge within the window must be a no-op.');
        $this->assertSame(1, $store->inspect($key, $window)['count']);

        // A different owner is always charged.
        $other = $store->hit_owned($key, $window, 'owner-token-b');
        $this->assertSame(2, $other['count']);
        $this->assertTrue($other['applied']);

        // After the window elapses the record is gone, so the same owner charges afresh
        // rather than being permanently suppressed by a stale idempotency record.
        sleep($window + 1);
        $fresh = $store->hit_owned($key, $window, $owner);
        $this->assertSame(1, $fresh['count'], 'A completion in a new window must charge afresh.');
        $this->assertTrue($fresh['applied']);
    }

    public function test_concurrent_success_failure_and_neutral_outcomes_are_isolated(): void {
        $policy = new rate_limit_policy(true, 'file', true, true, 10, 120, 10, 900, 300, 300, 1, 900);
        $store = new file_counter_store(make_request_directory());
        $ip = '198.51.100.42';

        // Three requests for the same account are admitted together, each with its own
        // owner token, before any outcome is known.
        $requests = [];
        $owners = [];
        for ($i = 0; $i < 3; $i++) {
            $limiter = new login_rate_limiter($policy, $store, $ip);
            $owners[$i] = $limiter->check('student1')['owner'];
            $requests[$i] = $limiter;
        }

        $identsha = sha1('student1');
        $reservecombo = 'reserve:combo:' . sha1($ip . '|' . $identsha);
        $reserveaccount = 'reserve:account:' . $identsha;
        $combokey = 'combo:' . sha1($ip . '|' . $identsha);
        $accountkey = 'account:' . $identsha;
        $this->assertSame(3, $store->inspect($reservecombo, 120)['count']);
        $this->assertSame(3, $store->inspect($reserveaccount, 900)['count']);

        // One failure and one neutral outcome complete while the third request is still in
        // flight. Only the failure is charged; the neutral outcome charges nothing.
        $requests[0]->record('student1', login_outcome::FAILURE, $owners[0]);
        $requests[1]->record('student1', login_outcome::NEUTRAL, $owners[1]);
        $this->assertSame(1, $store->inspect($combokey, 120)['count'], 'Exactly one failure must be recorded.');
        $this->assertSame(1, $store->inspect($accountkey, 900)['count']);

        // The successful request then completes: it clears the account's failure ledgers
        // and releases only its own reservation.
        $requests[2]->record('student1', login_outcome::SUCCESS, $owners[2]);
        $this->assertSame(0, $store->inspect($combokey, 120)['count']);
        $this->assertSame(0, $store->inspect($accountkey, 900)['count']);
        $this->assertSame(0, $store->inspect($reservecombo, 120)['count']);
        $this->assertSame(0, $store->inspect($reserveaccount, 900)['count']);
    }

    public function test_reservation_ownership_survives_a_backend_transition(): void {
        // A Redis primary that fails mid-request hands the accounting to the file fallback.
        // The reservation taken at admission was mirrored with its owner token, so the
        // release after the transition must still free exactly that request's own slot on
        // the fallback — never a concurrent request's slot.
        $policy = new rate_limit_policy(
            true,
            'redis',
            true,
            true,
            10,
            120,
            10,
            900,
            300,
            300,
            1,
            900
        );
        $ip = '198.51.100.43';
        $primaryinner = new file_counter_store(make_request_directory());
        $fallbackinner = new file_counter_store(make_request_directory());
        $primary = new ratelimit_toggle_store($primaryinner);
        $fallback = new ratelimit_toggle_store($fallbackinner);

        // Two requests are admitted while the primary is healthy; both the primary and the
        // mirrored fallback record each attempt's reservation and owner token.
        $requesta = new login_rate_limiter($policy, $primary, $ip, $fallback);
        $requestb = new login_rate_limiter($policy, $primary, $ip, $fallback);
        $ownera = $requesta->check('student1')['owner'];
        $ownerb = $requestb->check('student1')['owner'];

        $identsha = sha1('student1');
        $reservecombo = 'reserve:combo:' . sha1($ip . '|' . $identsha);
        $reserveaccount = 'reserve:account:' . $identsha;
        $this->assertSame(2, $primaryinner->inspect($reservecombo, 120)['count']);
        $this->assertSame(
            2,
            $fallbackinner->inspect($reservecombo, 120)['count'],
            'The reservation must be mirrored onto the fallback with its owner token.'
        );

        // The primary now fails at runtime.
        $primary->broken = true;

        // Request A completes. Its release cannot be served by the primary, so it transitions
        // to the fallback and frees only its own mirrored reservation there.
        $requesta->record('student1', login_outcome::SUCCESS, $ownera);
        $this->assertSame(
            1,
            $fallbackinner->inspect($reservecombo, 120)['count'],
            'A transition must release only the completing request\'s own reservation.'
        );
        $this->assertSame(1, $fallbackinner->inspect($reserveaccount, 900)['count']);

        // Request B, still in flight, then completes on the now-authoritative fallback and
        // frees the last slot.
        $requestb->record('student1', login_outcome::FAILURE, $ownerb);
        $this->assertSame(0, $fallbackinner->inspect($reservecombo, 120)['count']);
        $this->assertSame(0, $fallbackinner->inspect($reserveaccount, 900)['count']);
    }
}

/**
 * A counter store whose operations fail at runtime, to exercise the fallback transition.
 *
 * It wraps a real store so that, while healthy, it behaves exactly like a working
 * backend. Setting {@see ratelimit_toggle_store::$broken} simulates the failure modes
 * that a live Redis can exhibit after a successful connection: out-of-memory under the
 * noeviction policy, a revoked ACL permission, a read timeout or a dropped connection.
 *
 * @package    local_ulms_auth
 * @copyright  2026 Bells University of Technology
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class ratelimit_toggle_store implements counter_store {
    /** @var bool When true, every operation reports a runtime failure. */
    public bool $broken = false;

    /** @var counter_store */
    private counter_store $inner;

    /**
     * Constructor.
     *
     * @param counter_store $inner Backing store used while healthy.
     */
    public function __construct(counter_store $inner) {
        $this->inner = $inner;
    }

    /**
     * Increments a counter, or reports a runtime failure when broken.
     *
     * @param string $key
     * @param int $windowseconds
     * @return array{count:int,ttl:int}|null
     */
    public function hit(string $key, int $windowseconds): ?array {
        return $this->broken ? null : $this->inner->hit($key, $windowseconds);
    }

    /**
     * Increments a counter at most once per owner, or reports a runtime failure when broken.
     *
     * @param string $key
     * @param int $windowseconds
     * @param string $owner
     * @return array{count:int,ttl:int,applied:bool}|null
     */
    public function hit_owned(string $key, int $windowseconds, string $owner): ?array {
        return $this->broken ? null : $this->inner->hit_owned($key, $windowseconds, $owner);
    }

    /**
     * Reads a counter, or reports a runtime failure when broken.
     *
     * @param string $key
     * @param int $windowseconds
     * @return array{count:int,ttl:int}|null
     */
    public function inspect(string $key, int $windowseconds): ?array {
        return $this->broken ? null : $this->inner->inspect($key, $windowseconds);
    }

    /**
     * Clears a counter, or reports a runtime failure when broken.
     *
     * @param string $key
     * @return bool
     */
    public function clear(string $key): bool {
        return $this->broken ? false : $this->inner->clear($key);
    }

    /**
     * Reserves admission, or reports a runtime failure when broken.
     *
     * @param string $key
     * @param string $owner
     * @param int $windowseconds
     * @return array{count:int,ttl:int}|null
     */
    public function reserve(string $key, string $owner, int $windowseconds): ?array {
        return $this->broken ? null : $this->inner->reserve($key, $owner, $windowseconds);
    }

    /**
     * Releases a reservation, or reports a runtime failure when broken.
     *
     * @param string $key
     * @param int $windowseconds
     * @param string $owner
     * @return bool
     */
    public function release(string $key, int $windowseconds, string $owner): bool {
        return $this->broken ? false : $this->inner->release($key, $windowseconds, $owner);
    }

    /**
     * Atomically admits an attempt, or reports a runtime failure when broken.
     *
     * @param string $ledgerkey
     * @param string $reservekey
     * @param string $owner
     * @param int $windowseconds
     * @param int $limit
     * @return array{admitted:bool,count:int,ttl:int}|null
     */
    public function admit(string $ledgerkey, string $reservekey, string $owner, int $windowseconds, int $limit): ?array {
        return $this->broken
            ? null
            : $this->inner->admit($ledgerkey, $reservekey, $owner, $windowseconds, $limit);
    }

    /**
     * Atomically settles an attempt, or reports a runtime failure when broken.
     *
     * @param string $ledgerkey
     * @param string $reservekey
     * @param int $windowseconds
     * @param string $owner
     * @return array{count:int,ttl:int,applied:bool}|null
     */
    public function settle(string $ledgerkey, string $reservekey, int $windowseconds, string $owner): ?array {
        return $this->broken
            ? null
            : $this->inner->settle($ledgerkey, $reservekey, $windowseconds, $owner);
    }

    /**
     * The simulated backend is always considered connected.
     *
     * @return bool
     */
    public function is_available(): bool {
        return true;
    }

    /**
     * Backend identifier.
     *
     * @return string
     */
    public function name(): string {
        return 'toggle';
    }

    /**
     * The simulated runtime failure reason.
     *
     * @return string|null
     */
    public function last_failure(): ?string {
        return $this->broken ? 'simulated_runtime_failure' : null;
    }
}
