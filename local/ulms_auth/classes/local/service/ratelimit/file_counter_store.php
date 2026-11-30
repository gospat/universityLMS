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
 * File-based counter store used as a bounded fallback when Redis is unavailable.
 *
 * The original implementation performed a lockless read-modify-write via rename, which
 * could lose updates under concurrency. This implementation serialises every update
 * with an exclusive advisory lock (flock) and guarantees expiry through a stored window
 * start, so a restriction can never become permanent. The directory is periodically
 * pruned so counters cannot grow without bound.
 *
 * Admission reservations are owned: reserve() increments the shared reservation counter
 * and, under the same lock, records the requesting request's opaque owner token in an
 * owner map, while release() decrements the counter only after it has confirmed that the
 * request's own reservation is still present and unexpired. A duplicate completion, a
 * completion after the window expired, and a completion by a request whose slot is held
 * by someone else are all successful no-ops, so one request can never consume or release
 * another request's reservation.
 *
 * @package    local_ulms_auth
 * @copyright  2026 Bells University of Technology
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class file_counter_store implements counter_store {
    /** Fallback directory beneath the dataroot cache. */
    private const SUBDIR = 'ulms_login_rl';

    /** Counters older than this many seconds are pruned. */
    private const PRUNE_AGE = 86400;

    /** Hard ceiling on stored counter files, enforced by age-based pruning. */
    private const MAX_FILES = 20000;

    /** @var string|null */
    private ?string $dir;

    /**
     * Constructor.
     *
     * @param string|null $dir Explicit directory, or null to derive from the dataroot.
     */
    public function __construct(?string $dir = null) {
        $this->dir = $dir ?? self::resolve_dir();
    }

    /**
     * Builds an instance from the dataroot.
     *
     * @return self
     */
    public static function from_config(): self {
        return new self();
    }

    /**
     * Resolves and prepares the counter directory.
     *
     * @return string|null
     */
    private static function resolve_dir(): ?string {
        global $CFG;
        $base = rtrim((string)($CFG->dataroot ?? ''), '/\\');
        if ($base === '') {
            return null;
        }
        $dir = $base . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . self::SUBDIR;
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        if (!is_dir($dir) || !is_writable($dir)) {
            return null;
        }
        return $dir;
    }

    /**
     * Returns the file path for a logical key.
     *
     * @param string $key
     * @return string|null
     */
    private function path(string $key): ?string {
        if ($this->dir === null) {
            return null;
        }
        return $this->dir . DIRECTORY_SEPARATOR . sha1($key) . '.json';
    }

    /**
     * Atomically increments a counter under an exclusive lock.
     *
     * @param string $key
     * @param int $windowseconds
     * @return array{count:int,ttl:int}|null
     */
    public function hit(string $key, int $windowseconds): ?array {
        $path = $this->path($key);
        if ($path === null) {
            return null;
        }
        $handle = @fopen($path, 'c+');
        if ($handle === false) {
            return null;
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                return null;
            }
            $now = time();
            $state = $this->read_locked($handle, $windowseconds, $now);
            if ($state === null) {
                return null;
            }
            $state['count']++;
            if (!$this->write_locked($handle, $state)) {
                return null;
            }

            return [
                'count' => $state['count'],
                'ttl' => max(0, $state['start'] + $windowseconds - $now),
            ];
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Atomically increments a counter at most once per owner under an exclusive lock.
     *
     * This is the idempotent counterpart of hit(), used when an authentication outcome is
     * recorded: a duplicate completion carrying the same owner token finds its settled
     * record still present and is a no-op, so the failure ledger is charged exactly once
     * per attempt while two different attempts are each charged. The owner claim and the
     * increment happen in the same locked read-modify-write, so an uncertain or repeated
     * write can neither double-count nor lose an increment. The settled record expires with
     * the counter's own window, so a duplicate that arrives only after the window elapsed
     * starts a fresh charge in the new window.
     *
     * @param string $key
     * @param int $windowseconds
     * @param string $owner Owner token for this attempt.
     * @return array{count:int,ttl:int,applied:bool}|null
     */
    public function hit_owned(string $key, int $windowseconds, string $owner): ?array {
        $path = $this->path($key);
        if ($path === null) {
            return null;
        }
        $handle = @fopen($path, 'c+');
        if ($handle === false) {
            return null;
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                return null;
            }
            $now = time();
            $state = $this->read_locked($handle, $windowseconds, $now);
            if ($state === null) {
                return null;
            }
            if (isset($state['settled'][$owner])) {
                return [
                    'count' => $state['count'],
                    'ttl' => max(0, $state['start'] + $windowseconds - $now),
                    'applied' => false,
                ];
            }
            $state['count']++;
            $state['settled'][$owner] = $state['start'] + max(1, $windowseconds);
            if (!$this->write_locked($handle, $state)) {
                return null;
            }

            return [
                'count' => $state['count'],
                'ttl' => max(0, $state['start'] + $windowseconds - $now),
                'applied' => true,
            ];
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Atomically reserves one admission slot owned by $owner under an exclusive lock.
     *
     * This is the pre-login counterpart to release(). It increments the shared reservation
     * counter (bounding concurrent attempts exactly like hit()) and, in the same locked
     * read-modify-write, records $owner's reservation with an expiry equal to the window,
     * so the later release can be scoped to this request alone. An abandoned reservation
     * expires with its window and never leaks capacity.
     *
     * @param string $key
     * @param string $owner Opaque, unguessable per-request owner token.
     * @param int $windowseconds
     * @return array{count:int,ttl:int}|null
     */
    public function reserve(string $key, string $owner, int $windowseconds): ?array {
        $path = $this->path($key);
        if ($path === null) {
            return null;
        }
        $handle = @fopen($path, 'c+');
        if ($handle === false) {
            return null;
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                return null;
            }
            $now = time();
            $state = $this->read_locked($handle, $windowseconds, $now);
            if ($state === null) {
                return null;
            }
            $state['count']++;
            $state['owners'][$owner] = $state['start'] + max(1, $windowseconds);
            if (!$this->write_locked($handle, $state)) {
                return null;
            }

            return [
                'count' => $state['count'],
                'ttl' => max(0, $state['start'] + $windowseconds - $now),
            ];
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Reads the current value and remaining lifetime without incrementing.
     *
     * The read is a single lock-free `file_get_contents()`, so the admission gate never
     * queues behind a writer. A writer rewrites the counter under its exclusive lock, so
     * a lock-free read can in principle catch the file part-way through that rewrite and
     * fail to decode. That is not an empty bucket, and it must never be reported as one:
     * under-counting the ledger is what lets a request through the gate that the
     * allowance should have refused. A decode failure is therefore re-read under the
     * writer's lock — a lock-free read can catch a rewrite in progress, a locked one
     * cannot — and only a counter that still will not decode with the lock held, which is
     * a genuine storage fault rather than an in-flight write, is reported as null so the
     * caller fails over instead of enforcing against a bucket of unknown state.
     *
     * @param string $key
     * @param int $windowseconds
     * @return array{count:int,ttl:int}|null
     */
    public function inspect(string $key, int $windowseconds): ?array {
        $path = $this->path($key);
        if ($path === null) {
            return null;
        }
        if (!is_file($path)) {
            return ['count' => 0, 'ttl' => 0];
        }
        $data = $this->read_settled($path);
        if ($data === false) {
            return ['count' => 0, 'ttl' => 0];
        }
        if (!is_array($data)
                || !isset($data['start']) || !is_int($data['start'])
                || !isset($data['count']) || !is_int($data['count']) || $data['count'] < 0) {
            // Unreadable, undecodable, or not a structure this store wrote. That is never an
            // empty bucket, so the caller fails over instead of lifting a restriction.
            return null;
        }
        $now = time();
        $start = $data['start'];
        $count = $data['count'];
        if (($now - $start) >= $windowseconds || $start > $now) {
            return ['count' => 0, 'ttl' => 0];
        }
        return [
            'count' => $count,
            'ttl' => max(0, $start + $windowseconds - $now),
        ];
    }

    /**
     * Reads a published counter, settling a lock-free torn read under the writer's lock.
     *
     * The fast path is the single lock-free read, so the ordinary case pays nothing for
     * this consistency. Only a payload that does not decode is re-read while holding the
     * shared lock the writer takes exclusively: the writer cannot be mid-rewrite while its
     * lock is held, so the second read is settled. This resolves the torn read rather than
     * treating it as an empty counter, and does not delay the writer on any other path.
     *
     * A file that exists but holds no payload is an initialised-but-unused counter, not a
     * fault: admit() and settle() open both the ledger and its reservation for locking,
     * which creates an empty file for whichever counter they do not write on this call.
     * Under the held lock such an empty payload can never be a torn write — the writer
     * rewrites under the exclusive lock, so the shared lock above excludes a mid-rewrite
     * reader — and it is therefore reported as "no counter state" (false) so the caller
     * reads it as an empty bucket. Only a non-empty payload that still will not decode
     * with the lock held, which is genuine corruption, is reported as null. A file that
     * exists but cannot be opened at all is likewise a storage fault, never an empty
     * bucket, so an unreadable counter cannot silently lift a restriction.
     *
     * @param string $path Published counter file.
     * @return array<string,mixed>|false|null Decoded counter state, false when no counter
     *         state exists, or null when it cannot be read consistently.
     */
    private function read_settled(string $path): array|false|null {
        $raw = @file_get_contents($path);
        if ($raw !== false && trim($raw) !== '') {
            $data = json_decode($raw, true);
            if (is_array($data)) {
                return $data;
            }
        }
        $handle = @fopen($path, 'r');
        if ($handle === false) {
            // A file that was present when the caller checked but cannot be opened now is an
            // inaccessible counter, not an empty one; only a file that has genuinely
            // disappeared in the meantime is reported as no counter state.
            return is_file($path) ? null : false;
        }
        try {
            if (!flock($handle, LOCK_SH)) {
                return null;
            }
            rewind($handle);
            $raw = stream_get_contents($handle);
            if ($raw === false) {
                return null;
            }
            if (trim($raw) === '') {
                return false;
            }
            $data = json_decode($raw, true);
            return is_array($data) ? $data : null;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Deletes a counter.
     *
     * @param string $key
     * @return bool
     */
    public function clear(string $key): bool {
        $path = $this->path($key);
        if ($path === null) {
            return false;
        }
        if (is_file($path)) {
            @unlink($path);
        }
        return true;
    }

    /**
     * Releases one owned admission reservation under an exclusive lock, clamped at zero.
     *
     * The read-modify-write happens entirely under flock(), so two concurrent releases
     * cannot lose an update or drive the counter negative. The release is scoped to
     * $owner: the counter is decremented only when the request's own reservation is still
     * present and unexpired. A request that has already released, whose reservation has
     * expired, or whose reservation belongs to another in-flight request finds no live
     * record of its own and is a successful no-op — it can never touch the failure ledger,
     * which is a separate key, and can never consume another request's slot.
     *
     * @param string $key
     * @param int $windowseconds
     * @param string $owner Owner token that reserved the slot.
     * @return bool
     */
    public function release(string $key, int $windowseconds, string $owner): bool {
        $path = $this->path($key);
        if ($path === null) {
            return false;
        }
        if (!is_file($path)) {
            return true;
        }
        $handle = @fopen($path, 'c+');
        if ($handle === false) {
            return false;
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                return false;
            }
            $now = time();
            $state = $this->read_locked($handle, $windowseconds, $now);
            if ($state === null) {
                return false;
            }
            if ($state['count'] <= 0
                    || !isset($state['owners'][$owner])
                    || (int)$state['owners'][$owner] < $now) {
                // This request does not own a live reservation: it has already released it,
                // the reservation expired, or the slot belongs to another request.
                return true;
            }
            unset($state['owners'][$owner]);
            $state['count']--;
            return $this->write_locked($handle, $state);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Atomically decides admission and reserves one slot on admission, under one lock.
     *
     * The failure ledger and the reservation counter live in separate files, so both are
     * opened and locked before either is read; the decision therefore observes the
     * bucket's true pressure — recorded failures plus outstanding reservations, including
     * the slot this call would create — with no window in which a concurrent caller can
     * change it. Admission is granted only while that pressure is below $limit, matching
     * the gate's `pressure > limit` rule exactly. On refusal nothing is written, so a
     * refused request never consumes capacity and never needs refunding.
     *
     * @param string $ledgerkey
     * @param string $reservekey
     * @param string $owner
     * @param int $windowseconds
     * @param int $limit
     * @return array{admitted:bool,count:int,ttl:int}|null
     */
    public function admit(string $ledgerkey, string $reservekey, string $owner, int $windowseconds, int $limit): ?array {
        $ledgerpath = $this->path($ledgerkey);
        $reservepath = $this->path($reservekey);
        if ($ledgerpath === null || $reservepath === null) {
            return null;
        }
        $handles = $this->lock_paths([$ledgerpath, $reservepath]);
        if ($handles === null) {
            return null;
        }
        try {
            $now = time();
            $ledger = $this->read_locked($handles[$ledgerpath], $windowseconds, $now);
            $reserve = $this->read_locked($handles[$reservepath], $windowseconds, $now);
            if ($ledger === null || $reserve === null) {
                return null;
            }
            $pressure = $ledger['count'] + $reserve['count'];
            $ttl = max(
                max(0, $ledger['start'] + $windowseconds - $now),
                max(0, $reserve['start'] + $windowseconds - $now)
            );
            if ($pressure >= $limit) {
                return ['admitted' => false, 'count' => $pressure, 'ttl' => $ttl];
            }
            $reserve['count']++;
            $reserve['owners'][$owner] = $reserve['start'] + max(1, $windowseconds);
            if (!$this->write_locked($handles[$reservepath], $reserve)) {
                // The reservation was not recorded, so the attempt was not admitted.
                return null;
            }

            return ['admitted' => true, 'count' => $pressure + 1, 'ttl' => $ttl];
        } finally {
            $this->unlock_paths($handles);
        }
    }

    /**
     * Atomically converts this attempt's reservation into one recorded failure.
     *
     * The ledger is charged and the owner's reservation refunded in the same critical
     * section, so the bucket's effective pressure never doubles transiently: a concurrent
     * gate observes either the reservation or the recorded failure, never both. The charge
     * is owner-scoped and idempotent through the settled map, exactly like hit_owned();
     * refunding a reservation that no longer exists is a successful no-op.
     *
     * @param string $ledgerkey
     * @param string $reservekey
     * @param int $windowseconds
     * @param string $owner
     * @return array{count:int,ttl:int,applied:bool}|null
     */
    public function settle(string $ledgerkey, string $reservekey, int $windowseconds, string $owner): ?array {
        $ledgerpath = $this->path($ledgerkey);
        $reservepath = $this->path($reservekey);
        if ($ledgerpath === null || $reservepath === null) {
            return null;
        }
        $handles = $this->lock_paths([$ledgerpath, $reservepath]);
        if ($handles === null) {
            return null;
        }
        try {
            $now = time();
            $ledger = $this->read_locked($handles[$ledgerpath], $windowseconds, $now);
            $reserve = $this->read_locked($handles[$reservepath], $windowseconds, $now);
            if ($ledger === null || $reserve === null) {
                return null;
            }
            $applied = false;
            if (!isset($ledger['settled'][$owner])) {
                $ledger['count']++;
                $ledger['settled'][$owner] = $ledger['start'] + max(1, $windowseconds);
                // The charge is written before the refund: if it cannot be recorded, the
                // accounting is left unchanged and the caller fails over, so a reported
                // settlement always corresponds to a persisted charge. Writing the charge
                // first also means any partial failure leaves the bucket over-counted
                // rather than under-counted, which fails closed at the gate.
                if (!$this->write_locked($handles[$ledgerpath], $ledger)) {
                    return null;
                }
                $applied = true;
            }
            if ($reserve['count'] > 0
                    && isset($reserve['owners'][$owner])
                    && (int)$reserve['owners'][$owner] >= $now) {
                unset($reserve['owners'][$owner]);
                $reserve['count']--;
                if (!$this->write_locked($handles[$reservepath], $reserve)) {
                    // The charge is persisted but the refund is not. The reservation expires
                    // with its window, so no accounting is lost; reporting failure lets the
                    // caller fail over rather than claim a clean settlement.
                    return null;
                }
            }

            return [
                'count' => $ledger['count'],
                'ttl' => max(0, $ledger['start'] + $windowseconds - $now),
                'applied' => $applied,
            ];
        } finally {
            $this->unlock_paths($handles);
        }
    }

    /**
     * Reports availability of the fallback directory.
     *
     * @return bool
     */
    public function is_available(): bool {
        return $this->dir !== null;
    }

    /**
     * Backend identifier.
     *
     * @return string
     */
    public function name(): string {
        return 'file';
    }

    /**
     * The file store never withholds a runtime failure reason.
     *
     * A missing or unwritable directory is reported once, synthetically, so the limiter
     * can log the same triage contract it uses for Redis. Individual file operations
     * that fail are already surfaced to the caller as a null/false return.
     *
     * @return string|null
     */
    public function last_failure(): ?string {
        return $this->dir === null ? 'directory_unavailable' : null;
    }

    /**
     * Reads the counter state under the held lock, resetting an expired window.
     *
     * The owner map records which request holds each admission reservation, keyed by the
     * request's opaque owner token and holding the instant that reservation expires. The
     * settled map records which requests have already charged this counter, so a duplicate
     * completion is an idempotent no-op. Both are keyed by the request's opaque token and
     * pruned as they are read so a long-lived key cannot accumulate stale entries, and both
     * are reset together with the window, so a reservation or a charge taken in an earlier
     * window can never affect a newer one.
     *
     * The read runs under the writer's exclusive lock, so a payload that fails to decode
     * here cannot be a rewrite caught mid-flight: it is genuine corruption. A counter file
     * that holds no payload at all is a valid, initialised-but-unused counter and reads as
     * an empty bucket, but anything else that is not a structure this store wrote — data
     * that will not decode, a non-integer or negative start/count, or a non-array owner or
     * settled map — is a storage fault and is reported as null. Silently reading corruption
     * as an empty bucket is precisely what would let a request through the gate that the
     * allowance should have refused, so the caller fails over instead.
     *
     * @param resource $handle
     * @param int $windowseconds
     * @param int $now
     * @return array{start:int,count:int,owners:array<string,int>,settled:array<string,int>}|null
     */
    private function read_locked($handle, int $windowseconds, int $now): ?array {
        rewind($handle);
        $raw = stream_get_contents($handle);
        if ($raw === false) {
            return null;
        }
        $empty = ['start' => $now, 'count' => 0, 'owners' => [], 'settled' => []];
        if (trim($raw) === '') {
            return $empty;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return null;
        }
        if (!isset($data['start']) || !is_int($data['start'])
                || !isset($data['count']) || !is_int($data['count']) || $data['count'] < 0) {
            return null;
        }
        if (($now - $data['start']) >= $windowseconds || $data['start'] > $now) {
            return $empty;
        }
        if ((isset($data['owners']) && !$this->is_expiry_map($data['owners']))
                || (isset($data['settled']) && !$this->is_expiry_map($data['settled']))) {
            return null;
        }
        $owners = [];
        foreach (($data['owners'] ?? []) as $token => $expiry) {
            if ($expiry >= $now) {
                $owners[(string)$token] = $expiry;
            }
        }
        $settled = [];
        foreach (($data['settled'] ?? []) as $token => $expiry) {
            if ($expiry >= $now) {
                $settled[(string)$token] = $expiry;
            }
        }
        return [
            'start' => $data['start'],
            'count' => $data['count'],
            'owners' => $owners,
            'settled' => $settled,
        ];
    }

    /**
     * Reports whether a decoded owner or settled map holds only integer expiry values.
     *
     * The map is written as `token => expiry` with integer expiries; any other shape is not
     * a structure this store produced, so it is corruption rather than an empty map.
     *
     * @param mixed $map
     * @return bool
     */
    private function is_expiry_map(mixed $map): bool {
        if (!is_array($map)) {
            return false;
        }
        foreach ($map as $expiry) {
            if (!is_int($expiry)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Writes the counter state under the held lock, reporting whether it was persisted.
     *
     * The owner and settled maps are only written when they hold at least one live entry,
     * so ordinary failure-ledger keys keep the compact `{start,count}` shape they have
     * always had and existing files remain readable.
     *
     * Every step that can fail is checked, because a write that did not land must never be
     * reported as one that did: an encoding failure, a refused truncation, a short or
     * failed write, and a refused flush all mean the counter was not persisted. A caller
     * that treated such a write as successful would report an admission whose reservation
     * was never recorded, or lose a charge silently, so the failure is returned and the
     * caller fails over instead.
     *
     * @param resource $handle
     * @param array{start:int,count:int,owners?:array<string,int>,settled?:array<string,int>} $state
     * @return bool True when the state was fully written and flushed.
     */
    private function write_locked($handle, array $state): bool {
        $payload = ['start' => $state['start'], 'count' => $state['count']];
        if (!empty($state['owners']) && is_array($state['owners'])) {
            $payload['owners'] = $state['owners'];
        }
        if (!empty($state['settled']) && is_array($state['settled'])) {
            $payload['settled'] = $state['settled'];
        }
        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            return false;
        }
        if (!@ftruncate($handle, 0)) {
            return false;
        }
        if (!rewind($handle)) {
            return false;
        }
        if (@fwrite($handle, $encoded) !== strlen($encoded)) {
            return false;
        }
        return @fflush($handle) !== false;
    }

    /**
     * Opens and exclusively locks several counter files in a stable order.
     *
     * admit() and settle() must update a failure ledger and its paired reservation counter
     * under one critical section. Locking them in an arbitrary order would let two callers
     * that touch the same pair in opposite orders deadlock, so the paths are sorted and
     * de-duplicated (they are already distinct keys, but the sort makes the order total)
     * before any lock is taken. Any failure while acquiring releases what was already held,
     * so a partial acquisition never leaves a lock behind.
     *
     * @param string[] $paths
     * @return array<string,resource>|null Map of path to open handle, or null on failure.
     */
    private function lock_paths(array $paths): ?array {
        $paths = array_values(array_unique($paths));
        sort($paths, SORT_STRING);
        $handles = [];
        foreach ($paths as $path) {
            $handle = @fopen($path, 'c+');
            if ($handle === false || !flock($handle, LOCK_EX)) {
                if ($handle !== false) {
                    fclose($handle);
                }
                $this->unlock_paths($handles);
                return null;
            }
            $handles[$path] = $handle;
        }
        return $handles;
    }

    /**
     * Unlocks and closes handles acquired by lock_paths().
     *
     * @param array<string,resource> $handles
     * @return void
     */
    private function unlock_paths(array $handles): void {
        foreach ($handles as $handle) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Removes stale counters so the fallback directory cannot grow without bound.
     *
     * @return void
     */
    public function prune(): void {
        if ($this->dir === null) {
            return;
        }
        $cutoff = time() - self::PRUNE_AGE;
        $files = @glob($this->dir . DIRECTORY_SEPARATOR . '*.json');
        if (!is_array($files)) {
            return;
        }
        $count = count($files);
        foreach ($files as $index => $file) {
            $mtime = @filemtime($file);
            if ($mtime !== false && $mtime < $cutoff) {
                @unlink($file);
                continue;
            }
            // Hard ceiling: when over the limit, drop the oldest beyond the cutoff.
            if ($count > self::MAX_FILES && $index < ($count - self::MAX_FILES)) {
                @unlink($file);
            }
        }
    }
}
