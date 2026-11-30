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
 * Orchestrates the login rate limiter over a selectable counter store.
 *
 * The limiter resolves the real client address, derives hashed bucket keys and applies
 * the configured policy. Enforcement is deliberately split into two steps:
 *
 *   - `check()` is the pre-login **admission gate**. It atomically reserves one slot in
 *     both the combined bucket and the per-account bucket *before* any credential work
 *     happens, so a burst of simultaneous requests cannot all slip past the threshold
 *     and only record their failures afterwards: the attempt that crosses an allowance
 *     is denied at admission time. Reserving in the per-account bucket as well is what
 *     bounds simultaneous requests for a single account arriving from many addresses,
 *     without adding a separate lockout. The window is anchored to the first hit, so a
 *     request that is already being rejected can never extend its own restriction, and
 *     the advertised Retry-After is the genuine remaining lifetime of the restricting
 *     bucket. When the attempt is refused, the reservation it took is refunded, so a
 *     refused attempt never holds admission capacity and a single account cannot be kept
 *     restricted merely by being hammered — the account-lockout denial-of-service that
 *     the per-account bound must not introduce.
 *   - `record()` completes the reservation once the outcome is known: a genuine
 *     credential failure converts it into a recorded failure, a neutral outcome (a stale
 *     login token, an MFA redirect, a caught internal error) releases it so it is never
 *     counted against the account, and a success releases *its own* reservations and
 *     clears the account's failure ledgers while the shared per-IP abuse counter is
 *     preserved.
 *
 * The failure ledger and the reservation are separate keys, and a reservation is *owned*.
 * When `check()` takes a slot it stamps the request's own opaque owner token onto the
 * reservation, and only that token can hand the slot back, so `record()` releases exactly
 * the reservations this request took and nothing else. A recorded failure lives in the
 * ledger; an in-flight attempt lives in the reservation. A success therefore clears the
 * account ledger without wiping the reservations of other attempts that are still in
 * flight, `record()` can never consume or erase another request's recorded failure, and a
 * duplicate completion (or a completion after the reservation expired) is a harmless
 * no-op rather than a double decrement. Because the token is handed to the caller in the
 * result of `check()` and accepted back by `record()`, ownership survives the fact that
 * the facade builds a separate limiter for enforcement and for outcome recording. A
 * reservation that is never completed, and a reservation whose owner token is not
 * supplied, simply expires with the window it was created under.
 *
 * Shared-IP protection is progressive rather than absolute. The per-IP abuse bucket
 * detects distributed abuse but, in the default "detect" mode, crossing it only
 * tightens the per-account combined allowance; it does not block the address. This keeps
 * password-spraying and distributed attacks bounded without locking out unrelated
 * legitimate accounts that happen to share a campus NAT or an institutional egress
 * address. An explicit hard ceiling can be enabled for sites that want one.
 *
 * Redis is preferred. The bounded file store is used in two complementary roles:
 *
 *   - as a **live mirror**: while Redis is healthy, every hit, clear and release is also
 *     applied, best effort, to the file store, and every read takes the *stronger* of the
 *     two observations (higher count, then longer TTL). Because the mirror therefore
 *     already holds the counters, an active restriction cannot be bypassed when Redis
 *     fails mid-flight, and it also cannot be reset when Redis recovers carrying stale
 *     counters, because recovery is reconciled against the mirror on the next read;
 *   - as the **failover target**: if Redis cannot be reached, or if it connects but an
 *     individual operation fails at runtime (memory exhaustion under the production
 *     noeviction policy, a lost ACL permission, a read timeout, a dropped connection, an
 *     unexpected reply), the limiter hands the whole request over to the file store and
 *     re-runs the failed operation there, so no increment is dropped.
 *
 * Continuity therefore does not depend on Redis's own counters surviving an outage: the
 * mirror carries them, partial updates are completed on the fallback, and an
 * intermittent Redis outage changes *where* the count is kept, not *whether* it is kept.
 *
 * Only when no store is usable at all does the limiter enter degraded mode, and the
 * outcome there is governed by the configurable policy (fail open with a loud security
 * event, or fail closed) rather than by a silent default.
 *
 * @package    local_ulms_auth
 * @copyright  2026 Bells University of Technology
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class login_rate_limiter {
    /** @var rate_limit_policy */
    private rate_limit_policy $policy;
    /** @var counter_store|null */
    private ?counter_store $store;
    /** @var counter_store|null Prepared fallback, used when the primary fails at runtime. */
    private ?counter_store $fallbackstore = null;
    /** @var bool */
    private bool $storeresolved = false;
    /** @var bool Set when an operation could not be served by any store. */
    private bool $operationfailed = false;
    /** @var string */
    private string $clientip;
    /**
     * @var string|null Owner token issued by the most recent check() on this instance.
     *
     * This is the in-process handoff used when enforcement and outcome recording share a
     * limiter instance. The facade builds a separate limiter for the two steps, so it
     * carries the token explicitly through the result of check() and back into record();
     * this property is the same convenience for an instance that does both.
     */
    private ?string $lastowner = null;

    /**
     * Constructor.
     *
     * @param rate_limit_policy $policy Enforcement policy.
     * @param counter_store|null $store Explicit store (tests) or null to resolve from config.
     * @param string|null $clientip Explicit client address or null to resolve from the request.
     * @param counter_store|null $fallbackstore Explicit fallback store, or null to resolve from config.
     */
    public function __construct(
        rate_limit_policy $policy,
        ?counter_store $store = null,
        ?string $clientip = null,
        ?counter_store $fallbackstore = null
    ) {
        $this->policy = $policy;
        $this->store = $store;
        $this->storeresolved = $store !== null;
        $this->fallbackstore = $fallbackstore;
        $this->clientip = $clientip ?? client_ip::resolve();
    }

    /**
     * Builds a limiter from the plugin configuration.
     *
     * @return self
     */
    public static function instance(): self {
        return new self(rate_limit_policy::from_config());
    }

    /**
     * Returns the resolved client address.
     *
     * @return string
     */
    public function client_ip(): string {
        return $this->clientip;
    }

    /**
     * Returns the active policy.
     *
     * @return rate_limit_policy
     */
    public function policy(): rate_limit_policy {
        return $this->policy;
    }

    /**
     * Resolves the counter store, applying the configured backend and fallback.
     *
     * @return counter_store|null Null only when no store is usable (degraded mode).
     */
    public function store(): ?counter_store {
        if ($this->storeresolved) {
            return $this->store;
        }
        $this->storeresolved = true;
        $backend = $this->policy->backend();

        if ($backend !== rate_limit_policy::BACKEND_FILE) {
            $redis = $this->try_redis();
            if ($redis !== null) {
                $this->store = $redis;
                if ($this->policy->fallback_enabled() && $this->fallbackstore === null) {
                    // Prepared now, so a runtime failure can transition immediately
                    // without performing any further configuration work.
                    $this->fallbackstore = file_counter_store::from_config();
                    if (!$this->fallbackstore->is_available()) {
                        $this->fallbackstore = null;
                    }
                }
                return $this->store;
            }
            if ($backend === rate_limit_policy::BACKEND_REDIS && !$this->policy->fallback_enabled()) {
                $this->log('ratelimit_backend_unavailable', ['backend' => 'redis', 'fallback' => 'disabled']);
                return null;
            }
        }

        $file = file_counter_store::from_config();
        if ($file->is_available()) {
            $this->store = $file;
            if ($backend !== rate_limit_policy::BACKEND_FILE) {
                $this->log('ratelimit_backend_fallback', ['backend' => 'file']);
            }
            return $this->store;
        }

        $this->log('ratelimit_unavailable', ['backend' => $backend, 'reason' => (string)($file->last_failure() ?? 'unknown')]);
        return null;
    }

    /**
     * Attempts to build an available Redis store.
     *
     * @return redis_counter_store|null
     */
    private function try_redis(): ?redis_counter_store {
        if (!redis_counter_store::extension_loaded()) {
            $this->log('ratelimit_backend_unavailable', ['backend' => 'redis', 'reason' => 'extension_missing']);
            return null;
        }
        $redis = redis_counter_store::from_config();
        if (!$redis->is_available()) {
            $this->log('ratelimit_backend_unavailable', [
                'backend' => 'redis',
                'reason' => (string)($redis->last_failure() ?? 'unknown'),
                'category' => (string)($redis->last_failure_category() ?? 'unknown'),
            ]);
            return null;
        }
        return $redis;
    }

    /**
     * Runs a store operation, transitioning to the fallback when the primary fails.
     *
     * A null (read/write) or false (clear/release) result from a store that is not
     * already the fallback means the primary backend failed *at runtime*, which is
     * different from the initial connection failing. The same operation is then retried
     * on the fallback so the accounting is never lost, and a structured security event
     * records the transition with the driver's classified failure reason.
     *
     * @param string $method Store method name.
     * @param array<int, mixed> $arguments Method arguments.
     * @return mixed The operation result, or null when no store could serve it.
     */
    private function invoke(string $method, array $arguments): mixed {
        $store = $this->store();
        if ($store === null) {
            $this->operationfailed = true;
            return null;
        }
        $result = $store->{$method}(...$arguments);
        if (!$this->is_failure($method, $result)) {
            return $result;
        }

        $fallback = $this->fallbackstore;
        if ($fallback === null || $store === $fallback) {
            // No fallback can take over: the operation could not be served.
            $this->operationfailed = true;
            return $result;
        }

        $this->log('ratelimit_backend_degraded', [
            'from' => $store->name(),
            'to' => $fallback->name(),
            'operation' => $method,
            'reason' => (string)($store->last_failure() ?? 'operation_failed'),
            'category' => $store instanceof redis_counter_store
                ? (string)($store->last_failure_category() ?? 'unknown')
                : 'unknown',
        ]);

        $this->store = $fallback;
        if (!$fallback->is_available()) {
            $this->store = null;
            $this->operationfailed = true;
            return null;
        }

        $retried = $fallback->{$method}(...$arguments);
        if ($this->is_failure($method, $retried)) {
            // The fallback failed too, so the operation genuinely could not be served.
            $this->operationfailed = true;
        }
        return $retried;
    }

    /**
     * Reports whether a store result represents a runtime failure.
     *
     * `clear` and `release` report success as a boolean, so a `false` is the failure
     * signal; the read/write methods report success as a value, so a `null` is.
     *
     * @param string $method Store method name.
     * @param mixed $result Returned value.
     * @return bool
     */
    private function is_failure(string $method, mixed $result): bool {
        if ($method === 'clear' || $method === 'release') {
            return $result === false;
        }
        return $result === null;
    }

    /**
     * Returns the fallback store when it can act as a live mirror of the primary.
     *
     * The fallback is used as a mirror whenever it is distinct from the store that is
     * currently authoritative and is reachable. Once the primary has failed over, the
     * fallback *is* the authoritative store, so there is no separate mirror to maintain.
     *
     * @return counter_store|null
     */
    private function mirror(): ?counter_store {
        $fallback = $this->fallbackstore;
        if ($fallback === null || $fallback === $this->store) {
            return null;
        }
        if (!$fallback->is_available()) {
            return null;
        }
        return $fallback;
    }

    /**
     * Mirrors a recorded hit onto the standby store. Best effort by design.
     *
     * The authoritative store has already accounted for the attempt, so a mirror write
     * failure must never trigger a failover or place the request in degraded mode: it is
     * logged and the request continues.
     *
     * @param string $key Bucket key.
     * @param int $windowseconds Window length in seconds.
     * @return void
     */
    private function mirror_hit(string $key, int $windowseconds): void {
        $mirror = $this->mirror();
        if ($mirror === null) {
            return;
        }
        if ($mirror->hit($key, $windowseconds) === null) {
            $this->log('ratelimit_mirror_failed', [
                'backend' => $mirror->name(),
                'operation' => 'hit',
                'reason' => (string)($mirror->last_failure() ?? 'operation_failed'),
            ]);
        }
    }

    /**
     * Mirrors an owner-scoped, idempotent ledger charge onto the standby store.
     *
     * The charge is keyed by the owner token on the mirror too, so a duplicate completion
     * cannot charge the mirror twice even if the two stores are briefly out of step. As
     * with mirror_hit(), a mirror failure is logged but never triggers a failover or
     * degraded mode: the authoritative store has already accounted for the attempt.
     *
     * @param string $key Bucket key.
     * @param int $windowseconds Window length in seconds.
     * @param string $owner Owner token for this request.
     * @return void
     */
    private function mirror_hit_owned(string $key, int $windowseconds, string $owner): void {
        $mirror = $this->mirror();
        if ($mirror === null) {
            return;
        }
        if ($mirror->hit_owned($key, $windowseconds, $owner) === null) {
            $this->log('ratelimit_mirror_failed', [
                'backend' => $mirror->name(),
                'operation' => 'hit_owned',
                'reason' => (string)($mirror->last_failure() ?? 'operation_failed'),
            ]);
        }
    }

    /**
     * Mirrors a clear onto the standby store, so a successful sign-in resets both copies.
     *
     * @param string $key Bucket key.
     * @return void
     */
    private function mirror_clear(string $key): void {
        $mirror = $this->mirror();
        if ($mirror === null) {
            return;
        }
        if (!$mirror->clear($key)) {
            $this->log('ratelimit_mirror_failed', [
                'backend' => $mirror->name(),
                'operation' => 'clear',
                'reason' => (string)($mirror->last_failure() ?? 'operation_failed'),
            ]);
        }
    }

    /**
     * Mirrors an admission reservation onto the standby store. Best effort by design.
     *
     * The reservation is written with the same owner token on the mirror, so whichever
     * store becomes authoritative can honour the later owner-scoped release.
     *
     * @param string $key Reservation key.
     * @param string $owner Owner token for this request.
     * @param int $windowseconds Window length in seconds.
     * @return void
     */
    private function mirror_reserve(string $key, string $owner, int $windowseconds): void {
        $mirror = $this->mirror();
        if ($mirror === null) {
            return;
        }
        if ($mirror->reserve($key, $owner, $windowseconds) === null) {
            $this->log('ratelimit_mirror_failed', [
                'backend' => $mirror->name(),
                'operation' => 'reserve',
                'reason' => (string)($mirror->last_failure() ?? 'operation_failed'),
            ]);
        }
    }

    /**
     * Mirrors a reservation refund onto the standby store. Best effort by design.
     *
     * A mirror failure must never trigger a failover: the authoritative store has already
     * released the reservation, and a reservation that is not released on the mirror
     * simply expires with its window rather than restricting anyone. The refund is
     * owner-scoped, so it can only ever release the mirror copy of this request's own slot.
     *
     * @param string $key Reservation key.
     * @param int $windowseconds Window length in seconds.
     * @param string $owner Owner token for this request.
     * @return void
     */
    private function mirror_release(string $key, int $windowseconds, string $owner): void {
        $mirror = $this->mirror();
        if ($mirror === null) {
            return;
        }
        if (!$mirror->release($key, $windowseconds, $owner)) {
            $this->log('ratelimit_mirror_failed', [
                'backend' => $mirror->name(),
                'operation' => 'release',
                'reason' => (string)($mirror->last_failure() ?? 'operation_failed'),
            ]);
        }
    }

    /**
     * Reads the standby mirror without incrementing it. Best effort by design.
     *
     * @param string $key Bucket key.
     * @param int $windowseconds Window length in seconds.
     * @return array{count:int,ttl:int}|null Null when there is no usable mirror or it failed.
     */
    private function mirror_inspect(string $key, int $windowseconds): ?array {
        $mirror = $this->mirror();
        if ($mirror === null) {
            return null;
        }
        $result = $mirror->inspect($key, $windowseconds);
        if ($result === null) {
            $this->log('ratelimit_mirror_failed', [
                'backend' => $mirror->name(),
                'operation' => 'inspect',
                'reason' => (string)($mirror->last_failure() ?? 'operation_failed'),
            ]);
            return null;
        }
        return $result;
    }

    /**
     * Mirrors a settlement onto the standby store. Best effort by design.
     *
     * A settlement charges the ledger and refunds the request's own reservation in one
     * atomic step, so mirroring it keeps the standby copy of a recorded failure in step
     * without ever double-counting: the charge is owner-scoped and idempotent on the
     * mirror too, and the refund can only ever release the mirror copy of this request's
     * own slot. A mirror failure must never trigger a failover: the authoritative store
     * has already settled the attempt.
     *
     * @param string $ledgerkey Failure ledger key.
     * @param string $reservekey Reservation key.
     * @param int $windowseconds Window length in seconds.
     * @param string $owner Owner token for this request.
     * @return void
     */
    private function mirror_settle(string $ledgerkey, string $reservekey, int $windowseconds, string $owner): void {
        $mirror = $this->mirror();
        if ($mirror === null) {
            return;
        }
        if ($mirror->settle($ledgerkey, $reservekey, $windowseconds, $owner) === null) {
            $this->log('ratelimit_mirror_failed', [
                'backend' => $mirror->name(),
                'operation' => 'settle',
                'reason' => (string)($mirror->last_failure() ?? 'operation_failed'),
            ]);
        }
    }

    /**
     * Chooses the stronger of two counter observations (higher count, then longer TTL).
     *
     * This is what makes recovery safe: a Redis primary that comes back carrying stale
     * counters can never lower the effective count, because the mirror — which kept
     * counting during the outage — still holds the higher value and always wins.
     *
     * @param array{count:int,ttl:int}|null $a Authoritative observation.
     * @param array{count:int,ttl:int}|null $b Mirror observation.
     * @return array{count:int,ttl:int}|null
     */
    private function strongest(?array $a, ?array $b): ?array {
        if ($a === null) {
            return $b;
        }
        if ($b === null) {
            return $a;
        }
        if ((int)$b['count'] > (int)$a['count']) {
            return $b;
        }
        if ((int)$b['count'] === (int)$a['count'] && (int)$b['ttl'] > (int)$a['ttl']) {
            return $b;
        }
        return $a;
    }

    /**
     * Evaluates the policy for a login attempt and atomically reserves its admission slot.
     *
     * Both the combined bucket and the per-account bucket are reserved here, before any
     * credential work, so a burst of simultaneous requests — including one spread across
     * many addresses against a single account — cannot all pass the gate and only record
     * their failures afterwards: the reservation that crosses an allowance is refused at
     * admission time. Each bucket's effective pressure is its recorded failures plus its
     * in-flight reservations. That comparison and the reservation are performed in a
     * single atomic admission step, so simultaneous requests can never read a stale count
     * in the gap between another request's read and its increment and thereby overshoot
     * the allowance; a refused attempt leaves its store untouched. The result is then
     * reconciled against the standby mirror so a stale or recovered primary cannot
     * under-count an active restriction. Every window is anchored to its first hit, so a
     * request that is already being rejected can never extend its own restriction.
     *
     * @param string $identifier Normalised username or email.
     * @return array{blocked:bool,retry_after:int,bucket:string|null,challenged:bool,abuse_level:int,degraded:bool,owner:string|null}
     */
    public function check(string $identifier): array {
        $result = [
            'blocked' => false,
            'retry_after' => 0,
            'bucket' => null,
            'challenged' => false,
            'abuse_level' => 0,
            'degraded' => false,
            'owner' => null,
        ];
        if (!$this->policy->enabled()) {
            return $result;
        }
        $this->operationfailed = false;
        if ($this->store() === null) {
            return $this->degraded_result($identifier, $result);
        }

        // One owner token identifies this attempt for its whole lifetime. It is returned
        // to the caller so the outcome can be recorded on a different limiter instance,
        // and it is what entitles this attempt — and only this attempt — to hand back the
        // reservations it takes below.
        $owner = self::owner_token();
        $this->lastowner = $owner;
        $result['owner'] = $owner;

        $keys = $this->keys($identifier);
        $definitions = $this->policy->buckets();
        $states = [];
        $refunds = [];

        // The per-address abuse ledger is a pure observation: it holds no admission
        // reservation, so it is read — and reconciled against the standby mirror — before
        // anything is claimed. It is read first because an address that is already abusive
        // receives a tighter combined allowance below.
        $abusewindow = 0;
        foreach ($definitions as $definition) {
            if ($definition['name'] === 'abuseip') {
                $abusewindow = $definition['window'];
                break;
            }
        }
        $primaryabuse = $this->invoke('inspect', [$keys['abuseip'], $abusewindow]);
        $abuse = $this->strongest(
            is_array($primaryabuse) ? $primaryabuse : null,
            $this->mirror_inspect($keys['abuseip'], $abusewindow)
        );
        $abuselevel = is_array($abuse) ? (int)$abuse['count'] : 0;
        $ipmode = $this->policy->ip_mode();
        $elevated = ($ipmode !== rate_limit_policy::IP_MODE_OFF) && ($abuselevel >= $this->policy->abuse_ip_limit());
        $hardlimit = $this->policy->abuse_ip_hard_limit();

        $result['abuse_level'] = $abuselevel;
        $result['challenged'] = $elevated && $ipmode === rate_limit_policy::IP_MODE_DETECT;

        // Atomic admission. The combined and the per-account allowance are claimed in a
        // single conditional step: the reservation is taken only while the recorded
        // failures plus the in-flight reservations are still below the allowance, and the
        // store is left untouched when the attempt is refused. Performing the comparison
        // and the increment together is what makes a burst of simultaneous requests land
        // on exactly the permitted number of admissions — no request can read a stale
        // count in the gap between another request's read and its increment. Each
        // reservation taken here is remembered so it can be refunded if this attempt is
        // refused below: an attempt that never reaches the credential check must not hold
        // admission capacity.
        foreach ($definitions as $definition) {
            $name = $definition['name'];
            if (!isset($keys['reserve' . $name])) {
                continue;
            }
            $limit = $definition['limit'];
            if ($name === 'combo' && $elevated) {
                // Progressive protection: an address that is already generating abusive
                // volume gets a tighter per-account allowance instead of a blanket block.
                $limit = min($limit, $this->policy->progressive_combo_limit());
            }
            $decision = $this->invoke('admit', [
                $keys[$name],
                $keys['reserve' . $name],
                $owner,
                $definition['window'],
                $limit,
            ]);
            if (!is_array($decision)) {
                continue;
            }
            $admitted = !empty($decision['admitted']);
            if ($admitted) {
                // Mirror the reservation so it survives a backend transition mid-request.
                $this->mirror_reserve($keys['reserve' . $name], $owner, $definition['window']);
                $refunds[] = ['key' => $keys['reserve' . $name], 'window' => $definition['window']];
            }
            // The standby mirror is reconciled on top of the authoritative admission, so a
            // stale or recovered primary cannot under-count an active restriction.
            $mirrorledger = $this->mirror_inspect($keys[$name], $definition['window']);
            $mirrorreserve = $this->mirror_inspect($keys['reserve' . $name], $definition['window']);
            $states[$name] = [
                'admitted' => $admitted,
                'count' => (int)$decision['count'],
                'ttl' => (int)$decision['ttl'],
                'limit' => $limit,
                'mirrorpressure' => (is_array($mirrorledger) ? (int)$mirrorledger['count'] : 0)
                    + (is_array($mirrorreserve) ? (int)$mirrorreserve['count'] : 0),
                'mirrorttl' => max(
                    is_array($mirrorledger) ? (int)$mirrorledger['ttl'] : 0,
                    is_array($mirrorreserve) ? (int)$mirrorreserve['ttl'] : 0
                ),
            ];
        }

        // The primary can die mid-flight. If no store could serve the admission, or the
        // fallback also proved unusable, there is nothing left to evaluate against and
        // the request is handed to the degraded-mode policy rather than silently allowed.
        if ($this->store() === null || $this->operationfailed) {
            return $this->degraded_result($identifier, $result);
        }

        $longestttl = -1;
        $bucket = null;
        foreach ($definitions as $definition) {
            $name = $definition['name'];

            if ($name === 'abuseip') {
                if ($ipmode === rate_limit_policy::IP_MODE_OFF) {
                    continue;
                }
                $blocksaddress = ($ipmode === rate_limit_policy::IP_MODE_BLOCK)
                    || ($hardlimit > 0 && $abuselevel >= $hardlimit);
                if (!$blocksaddress) {
                    continue;
                }
                // The abuse bucket is a pure failure ledger with no admission
                // reservation, so it is crossed as soon as it reaches its limit.
                $crossed = $abuselevel >= $definition['limit'];
                $ttl = is_array($abuse) ? (int)$abuse['ttl'] : 0;
            } else {
                $state = $states[$name] ?? null;
                if (!is_array($state)) {
                    continue;
                }
                // The authoritative decision is the atomic admission, which already
                // includes this attempt's own reservation. The standby mirror is
                // reconciled on top so recovery cannot reset an active restriction; a
                // refusal already left the store untouched.
                $pressure = max($state['count'], $state['mirrorpressure']);
                $crossed = !$state['admitted'] || $pressure > $state['limit'];
                $ttl = max($state['ttl'], $state['mirrorttl']);
            }

            if ($crossed && $ttl > $longestttl) {
                $longestttl = $ttl;
                $bucket = $name;
            }
        }

        if ($bucket !== null) {
            // The attempt is refused, so the capacity it reserved must be handed back.
            // Without this, every refused request would keep holding a reservation: the
            // reservation counter would climb on each retry, and a single account could
            // be kept restricted simply by hammering it — the account-lockout
            // denial-of-service the per-account bound must not introduce. Refunding the
            // reservation leaves the failure ledger (the actual restriction) untouched.
            foreach ($refunds as $refund) {
                $this->invoke('release', [$refund['key'], $refund['window'], $owner]);
                $this->mirror_release($refund['key'], $refund['window'], $owner);
            }

            $result['blocked'] = true;
            $result['retry_after'] = $this->policy->clamp_retry(max(0, $longestttl));
            $result['bucket'] = $bucket;
            $result['challenged'] = false;
        }
        return $result;
    }

    /**
     * Applies the configured degraded-mode policy when no counter store is usable.
     *
     * The decision is never silent: whichever branch is taken, a structured
     * `ratelimit_degraded` event is emitted so the outage is visible to monitoring.
     *
     * @param string $identifier Normalised username or email.
     * @param array{blocked:bool,retry_after:int,bucket:string|null,challenged:bool,abuse_level:int,degraded:bool,owner:string|null} $result
     * @return array{blocked:bool,retry_after:int,bucket:string|null,challenged:bool,abuse_level:int,degraded:bool,owner:string|null}
     */
    private function degraded_result(string $identifier, array $result): array {
        $failopen = $this->policy->degraded_fail_open();
        $this->log('ratelimit_degraded', [
            'mode' => $this->policy->degraded_mode(),
            'action' => $failopen ? 'allow' : 'deny',
            'identifier_sha' => sha1($identifier !== '' ? $identifier : '__empty__'),
            'ip_sha' => sha1($this->clientip),
        ]);

        $result['degraded'] = true;
        if (!$failopen) {
            $result['blocked'] = true;
            $result['retry_after'] = $this->policy->clamp_retry($this->policy->minimum_retry());
            $result['bucket'] = 'degraded';
        }
        return $result;
    }

    /**
     * Completes the reservation taken by check() once the authentication outcome is known.
     *
     * The reservation taken for this attempt — and only this attempt — is resolved exactly
     * once, identified by the owner token returned from check(). The caller passes the
     * token back because the facade builds a separate limiter for enforcement and for
     * outcome recording; when the same instance handled both, the token is remembered and
     * may be omitted.
     *
     *   - a genuine credential FAILURE **converts** it into a recorded failure: the failure
     *     ledgers (`combo`, `account`, `abuseip`) are charged **at most once for this
     *     attempt** and this request's own reservation is refunded, so the effective
     *     pressure the gate sees is unchanged and the attempt is never counted twice. The
     *     charge itself is idempotent, keyed on this attempt's owner token, so a duplicate
     *     completion — a controller that records the same failure twice, a retried request,
     *     a replayed outcome — cannot inflate the ledgers. A *different* attempt carries a
     *     different token and is charged normally;
     *   - a NEUTRAL outcome (a stale login token, an MFA redirect, a caught internal
     *     error) **releases** this request's own reservation so it is never counted against
     *     the account, and deliberately never touches the failure ledger;
     *   - a SUCCESS **releases this request's own reservations and clears** the account's
     *     failure ledgers, while the shared per-IP abuse counter is preserved.
     *
     * The release is owner-scoped, so a concurrent success, failure or neutral request can
     * never consume, clear or release another request's reservation or recorded failure,
     * and the counter can never go negative. A completion that finds no live reservation of
     * its own — because it already completed, because the reservation expired, or because a
     * backend transition moved the accounting — is a harmless no-op. Every write goes
     * through invoke(), so a primary backend that starts failing mid-request hands the
     * accounting over to the fallback instead of dropping it, and each write is mirrored
     * onto the standby store so a later transition or recovery cannot lose the count.
     *
     * @param string $identifier Normalised username or email.
     * @param string $outcome One of login_outcome::SUCCESS|FAILURE|NEUTRAL.
     * @param string|null $owner Owner token returned by check() for this attempt.
     * @return void
     */
    public function record(string $identifier, string $outcome, ?string $owner = null): void {
        if (!$this->policy->enabled() || !login_outcome::is_valid($outcome)) {
            return;
        }
        $this->operationfailed = false;
        if ($this->store() === null) {
            // No reservation can be completed and no failure can be recorded. The
            // abandoned reservation simply expires with its window; the outage is
            // surfaced so it is never silent.
            $this->log('ratelimit_degraded', [
                'mode' => $this->policy->degraded_mode(),
                'action' => 'record_skipped',
                'outcome' => $outcome,
                'ip_sha' => sha1($this->clientip),
            ]);
            return;
        }

        if ($owner === null || $owner === '') {
            $owner = $this->lastowner;
        }

        $keys = $this->keys($identifier);

        if ($outcome === login_outcome::SUCCESS) {
            // A successful sign-in clears the account's own failure ledgers; the shared
            // per-IP abuse counter is deliberately preserved. The reservations, however,
            // are *not* cleared: only this request's own reservation is handed back, so a
            // sign-in cannot wipe the in-flight reservations of other requests for the
            // same account that have not yet completed.
            foreach (['account', 'combo'] as $name) {
                $this->invoke('clear', [$keys[$name]]);
                $this->mirror_clear($keys[$name]);
            }
            $this->release_own_reservations($keys, $owner);
            return;
        }

        if ($outcome === login_outcome::NEUTRAL) {
            // Neutral is not a credential failure. Refund this request's own admission
            // reservation so it is never counted against the account, without ever touching
            // the ledger or another request's reservation.
            $this->release_own_reservations($keys, $owner);
            if ($this->operationfailed) {
                $this->log('ratelimit_degraded', [
                    'mode' => $this->policy->degraded_mode(),
                    'action' => 'release_failed',
                    'outcome' => $outcome,
                    'ip_sha' => sha1($this->clientip),
                ]);
            }
            return;
        }

        // A genuine credential failure: convert this request's admission reservation into
        // a recorded failure. For the combined and per-account buckets the charge and the
        // refund of this request's own reservation happen together, in one atomic step, so
        // the effective pressure the gate observes — recorded failures plus in-flight
        // reservations — never transiently double-counts this attempt, and a legitimate
        // concurrent request is never wrongly refused while the charge and the release are
        // briefly out of step. The charge is owner-scoped and idempotent — a duplicate
        // completion of this same attempt cannot charge the ledger a second time — while a
        // *different* attempt (a different owner token) is always charged. The per-address
        // abuse bucket holds no reservation, so it is charged directly. Without an owner
        // token (an outcome recorded outside the admission flow) there is nothing to key
        // idempotency on and no reservation to refund, so every ledger is charged directly.
        $definitions = $this->policy->buckets();
        $ipmode = $this->policy->ip_mode();
        $ownerknown = ($owner !== null && $owner !== '');
        foreach ($definitions as $definition) {
            $name = $definition['name'];
            if ($name === 'abuseip' && $ipmode === rate_limit_policy::IP_MODE_OFF) {
                continue;
            }
            if ($ownerknown && isset($keys['reserve' . $name])) {
                $this->invoke('settle', [
                    $keys[$name],
                    $keys['reserve' . $name],
                    $definition['window'],
                    $owner,
                ]);
                $this->mirror_settle($keys[$name], $keys['reserve' . $name], $definition['window'], $owner);
                continue;
            }
            if ($ownerknown) {
                $this->invoke('hit_owned', [$keys[$name], $definition['window'], $owner]);
                $this->mirror_hit_owned($keys[$name], $definition['window'], $owner);
            } else {
                $this->invoke('hit', [$keys[$name], $definition['window']]);
                $this->mirror_hit($keys[$name], $definition['window']);
            }
        }

        if ($this->operationfailed) {
            // The attempt could not be accounted on any store. It is never silently
            // dropped: the failure is surfaced so the outage is visible to monitoring.
            $this->log('ratelimit_degraded', [
                'mode' => $this->policy->degraded_mode(),
                'action' => 'record_failed',
                'outcome' => $outcome,
                'ip_sha' => sha1($this->clientip),
            ]);
        }
    }

    /**
     * Refunds the reservations owned by one request, and only those.
     *
     * A reservation is released through the request's own owner token, so a store can only
     * ever decrement the counter for the slot that token took. Without a token there is
     * nothing this request may release, and the reservation is left to expire with its
     * window rather than risk touching a slot that belongs to someone else.
     *
     * @param array<string,string> $keys Bucket keys from keys().
     * @param string|null $owner Owner token for this attempt.
     * @return void
     */
    private function release_own_reservations(array $keys, ?string $owner): void {
        if ($owner === null || $owner === '') {
            return;
        }
        foreach ($this->policy->buckets() as $definition) {
            $reserve = 'reserve' . $definition['name'];
            if (!isset($keys[$reserve])) {
                continue;
            }
            $this->invoke('release', [$keys[$reserve], $definition['window'], $owner]);
            $this->mirror_release($keys[$reserve], $definition['window'], $owner);
        }
    }

    /**
     * Generates an opaque, unguessable owner token for one admission attempt.
     *
     * The token is what entitles a request to release the reservations it took, so it must
     * be unpredictable and unique per attempt. It is never derived from the identifier or
     * the address — those are shared by many attempts — and it is only ever used inside a
     * hashed marker key, never stored next to a plaintext identifier.
     *
     * @return string
     */
    private static function owner_token(): string {
        try {
            return bin2hex(random_bytes(16));
        } catch (\Throwable $exception) {
            // random_bytes() only throws when no CSPRNG is available. Fall back to a
            // still-unique value rather than failing admission: the token only has to be
            // unguessable enough that one request cannot name another request's slot.
            return sha1(uniqid((string)mt_rand(), true));
        }
    }

    /**
     * Builds the hashed bucket keys for an attempt. Plaintext is never stored.
     *
     * Each applicable bucket has two keys: the failure ledger (`combo`, `account`,
     * `abuseip`), written only when a credential failure is recorded, and the reservation
     * counter (`reserve…`), written at admission and refunded on the outcome. Keeping them
     * separate is what lets a neutral outcome be refunded without erasing a recorded
     * failure. The shared per-IP abuse bucket has no reservation.
     *
     * @param string $identifier Normalised username or email.
     * @return array{combo:string,account:string,abuseip:string,reservecombo:string,reserveaccount:string}
     */
    private function keys(string $identifier): array {
        $identifier = $identifier !== '' ? $identifier : '__empty__';
        $identsha = sha1($identifier);
        $ipsha = sha1($this->clientip);

        return [
            'combo' => 'combo:' . sha1($this->clientip . '|' . $identsha),
            'account' => 'account:' . $identsha,
            'abuseip' => 'abuseip:' . $ipsha,
            'reservecombo' => 'reserve:combo:' . sha1($this->clientip . '|' . $identsha),
            'reserveaccount' => 'reserve:account:' . $identsha,
        ];
    }

    /**
     * Emits a structured security event when logging is enabled.
     *
     * @param string $event Event name.
     * @param array $data Scrubbed event payload (no plaintext identifiers).
     * @return void
     */
    private function log(string $event, array $data = []): void {
        if (!$this->policy->security_logging_enabled()) {
            return;
        }
        if (function_exists('\local_ulms_auth_log_security_event')) {
            \local_ulms_auth_log_security_event($event, $data);
            return;
        }
        error_log('[ULMS_SECURITY] ' . json_encode(
            ['event' => $event, 'data' => $data],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        ));
    }
}
