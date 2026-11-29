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
            $state['count']++;
            $this->write_locked($handle, $state);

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
            if (isset($state['settled'][$owner])) {
                return [
                    'count' => $state['count'],
                    'ttl' => max(0, $state['start'] + $windowseconds - $now),
                    'applied' => false,
                ];
            }
            $state['count']++;
            $state['settled'][$owner] = $state['start'] + max(1, $windowseconds);
            $this->write_locked($handle, $state);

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
            $state['count']++;
            $state['owners'][$owner] = $state['start'] + max(1, $windowseconds);
            $this->write_locked($handle, $state);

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
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return ['count' => 0, 'ttl' => 0];
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return ['count' => 0, 'ttl' => 0];
        }
        $now = time();
        $start = (int)($data['start'] ?? $now);
        $count = (int)($data['count'] ?? 0);
        if (($now - $start) >= $windowseconds || $start > $now) {
            return ['count' => 0, 'ttl' => 0];
        }
        return [
            'count' => max(0, $count),
            'ttl' => max(0, $start + $windowseconds - $now),
        ];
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
            if ($state['count'] <= 0
                    || !isset($state['owners'][$owner])
                    || (int)$state['owners'][$owner] < $now) {
                // This request does not own a live reservation: it has already released it,
                // the reservation expired, or the slot belongs to another request.
                return true;
            }
            unset($state['owners'][$owner]);
            $state['count']--;
            $this->write_locked($handle, $state);
            return true;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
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
     * @param resource $handle
     * @param int $windowseconds
     * @param int $now
     * @return array{start:int,count:int,owners:array<string,int>,settled:array<string,int>}
     */
    private function read_locked($handle, int $windowseconds, int $now): array {
        rewind($handle);
        $raw = stream_get_contents($handle);
        $data = $raw !== false ? json_decode($raw, true) : null;
        if (!is_array($data)) {
            return ['start' => $now, 'count' => 0, 'owners' => [], 'settled' => []];
        }
        $start = (int)($data['start'] ?? $now);
        if (($now - $start) >= $windowseconds || $start > $now) {
            return ['start' => $now, 'count' => 0, 'owners' => [], 'settled' => []];
        }
        $owners = [];
        if (isset($data['owners']) && is_array($data['owners'])) {
            foreach ($data['owners'] as $token => $expiry) {
                if ((int)$expiry >= $now) {
                    $owners[(string)$token] = (int)$expiry;
                }
            }
        }
        $settled = [];
        if (isset($data['settled']) && is_array($data['settled'])) {
            foreach ($data['settled'] as $token => $expiry) {
                if ((int)$expiry >= $now) {
                    $settled[(string)$token] = (int)$expiry;
                }
            }
        }
        return [
            'start' => $start,
            'count' => max(0, (int)($data['count'] ?? 0)),
            'owners' => $owners,
            'settled' => $settled,
        ];
    }

    /**
     * Writes the counter state under the held lock.
     *
     * The owner and settled maps are only written when they hold at least one live entry,
     * so ordinary failure-ledger keys keep the compact `{start,count}` shape they have
     * always had and existing files remain readable.
     *
     * @param resource $handle
     * @param array{start:int,count:int,owners?:array<string,int>,settled?:array<string,int>} $state
     * @return void
     */
    private function write_locked($handle, array $state): void {
        $payload = ['start' => $state['start'], 'count' => $state['count']];
        if (!empty($state['owners']) && is_array($state['owners'])) {
            $payload['owners'] = $state['owners'];
        }
        if (!empty($state['settled']) && is_array($state['settled'])) {
            $payload['settled'] = $state['settled'];
        }
        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            return;
        }
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, $encoded);
        fflush($handle);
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
