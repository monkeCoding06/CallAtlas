<?php

declare(strict_types=1);

namespace CallAtlas;

use PDO;

/**
 * Fixed-window request counters shared by all PHP-FPM workers through one
 * SQLite file. Each client gets its own counter, its network (IPv6 /48, IPv4 /24)
 * a larger shared one, and all clients together a global one.
 *
 * The network tier exists because a single IPv6 allocation holds 65,536 /64s:
 * without it, one host rotating addresses could use up the global budget and
 * lock everyone out. A network over its budget is refused before any row is
 * stored, so it can't fill the table either.
 *
 * Privacy and bounds: clients are stored as a keyed hash of the address (IPv6
 * grouped by /64, since one host usually owns a whole /64), rows are deleted
 * once their window is over, and at most max_tracked_clients rows exist. When
 * that table is full, new clients are refused until the next window instead of
 * evicting existing counters, which an attacker could otherwise use to reset them.
 */
final class RateLimiter
{
    private const GLOBAL_KEY = 'global';

    /** @param array{client_requests: int, client_window: int, network_requests: int, global_requests: int, global_window: int, max_tracked_clients: int} $limits */
    private function __construct(
        private readonly PDO $db,
        private readonly string $file,
        private readonly array $limits,
        private readonly string $secret,
    ) {
    }

    /** @param array{client_requests: int, client_window: int, network_requests: int, global_requests: int, global_window: int, max_tracked_clients: int} $limits */
    public static function open(string $directory, array $limits): self
    {
        $file = $directory . '/limiter.sqlite';
        try {
            $db = self::connect($file);
        } catch (\PDOException $e) {
            if (!self::isCorrupt($e)) {
                throw $e;
            }
            self::discard($file);
            $db = self::connect($file);
        }
        return new self($db, $file, $limits, self::secret($directory));
    }

    private static function connect(string $file): PDO
    {
        $db = new PDO('sqlite:' . $file, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        // Counters are disposable: losing the last writes in a crash only resets a few minutes of limits.
        // Not WAL: every PHP request opens and closes its own connection, and closing the last
        // WAL connection checkpoints and deletes the WAL file, which made each request ~2x slower.
        $db->exec('PRAGMA busy_timeout = 250; PRAGMA synchronous = OFF; PRAGMA journal_mode = TRUNCATE;');
        // Always, not only for a new file: a worker killed between creating the file and the
        // table leaves an empty database behind, and every later request would fail.
        $db->exec('CREATE TABLE IF NOT EXISTS counter (key TEXT PRIMARY KEY, window_start INTEGER NOT NULL, hits INTEGER NOT NULL) WITHOUT ROWID');
        return $db;
    }

    /**
     * Counts one request. Returns null when it may proceed, otherwise the number
     * of seconds after which the client may retry.
     */
    public function hit(string $clientAddress, int $now): ?int
    {
        try {
            $this->db->exec('BEGIN IMMEDIATE');
        } catch (\PDOException $e) {
            if ($this->isBusy($e)) {
                // Lock contention means many workers are queuing on the limiter; shed load rather than wait.
                return 1;
            }
            throw $e;
        }
        try {
            $retryAfter = $this->count($clientAddress, $now);
            $this->db->exec('COMMIT');
            return $retryAfter;
        } catch (\Throwable $e) {
            try {
                $this->db->exec('ROLLBACK');
            } catch (\PDOException) {
                // SQLite may already have rolled back; the original error is the one worth reporting.
            }
            if ($e instanceof \PDOException && $this->isBusy($e)) {
                return 1;
            }
            if ($e instanceof \PDOException && self::isCorrupt($e)) {
                // Synchronous writes are off, so a host crash can corrupt the file. Start over
                // instead of failing open on every request until someone deletes it by hand.
                self::discard($this->file);
            }
            throw $e;
        }
    }

    /** Rows currently stored, for tests and monitoring. */
    public function trackedRows(): int
    {
        return (int) $this->db->query('SELECT COUNT(*) FROM counter')->fetchColumn();
    }

    private function count(string $clientAddress, int $now): ?int
    {
        $globalWindow = $now - $now % $this->limits['global_window'];
        $clientWindow = $now - $now % $this->limits['client_window'];

        $lastGlobalWindow = $this->db->query("SELECT window_start FROM counter WHERE key = '" . self::GLOBAL_KEY . "'")->fetchColumn();
        if ($lastGlobalWindow === false || (int) $lastGlobalWindow !== $globalWindow) {
            $expire = $this->db->prepare('DELETE FROM counter WHERE key <> ? AND window_start < ?');
            $expire->execute([self::GLOBAL_KEY, $clientWindow]);
        }

        $networkKey = $this->key('network', self::network($clientAddress));
        if ($this->hits($networkKey, $clientWindow) >= $this->limits['network_requests']) {
            return $clientWindow + $this->limits['client_window'] - $now;
        }

        $key = $this->key('client', self::client($clientAddress));
        $clientHits = $this->increment($key, $clientWindow);
        if ($clientHits === null) {
            $clients = $this->db->prepare('SELECT COUNT(*) FROM counter WHERE key <> ?');
            $clients->execute([self::GLOBAL_KEY]);
            if ((int) $clients->fetchColumn() >= $this->limits['max_tracked_clients']) {
                return $clientWindow + $this->limits['client_window'] - $now;
            }
            $this->insert($key, $clientWindow);
            $clientHits = 1;
        }
        if ($clientHits > $this->limits['client_requests']) {
            return $clientWindow + $this->limits['client_window'] - $now;
        }

        // Only requests a client was allowed to make count for its network and globally,
        // so one client hammering the API can't use up its neighbours' or everyone else's share.
        if ($this->increment($networkKey, $clientWindow) === null) {
            $this->insert($networkKey, $clientWindow);
        }
        $globalHits = $this->increment(self::GLOBAL_KEY, $globalWindow);
        if ($globalHits === null) {
            $this->insert(self::GLOBAL_KEY, $globalWindow);
            $globalHits = 1;
        }
        if ($globalHits > $this->limits['global_requests']) {
            return $globalWindow + $this->limits['global_window'] - $now;
        }
        return null;
    }

    private function increment(string $key, int $windowStart): ?int
    {
        $statement = $this->db->prepare(
            'UPDATE counter SET hits = CASE WHEN window_start = :window THEN hits + 1 ELSE 1 END, window_start = :window'
            . ' WHERE key = :key RETURNING hits',
        );
        $statement->execute(['window' => $windowStart, 'key' => $key]);
        $hits = $statement->fetchColumn();
        $statement->closeCursor();
        return $hits === false ? null : (int) $hits;
    }

    private function hits(string $key, int $windowStart): int
    {
        $statement = $this->db->prepare('SELECT hits FROM counter WHERE key = ? AND window_start = ?');
        $statement->execute([$key, $windowStart]);
        return (int) $statement->fetchColumn();
    }

    private function insert(string $key, int $windowStart): void
    {
        $this->db->prepare('INSERT INTO counter (key, window_start, hits) VALUES (?, ?, 1)')->execute([$key, $windowStart]);
    }

    private function key(string $tier, string $addressBytes): string
    {
        return substr(hash_hmac('sha256', "$tier:$addressBytes", $this->secret), 0, 32);
    }

    /** The /64 for IPv6, the full address for IPv4. */
    private static function client(string $address): string
    {
        $packed = self::pack($address);
        return strlen($packed) === 16 ? substr($packed, 0, 8) : $packed;
    }

    /** The /48 for IPv6 (a typical site allocation), the /24 for IPv4. */
    private static function network(string $address): string
    {
        $packed = self::pack($address);
        return strlen($packed) === 16 ? substr($packed, 0, 6) : substr($packed, 0, 3);
    }

    /** Packed address, with IPv4-mapped IPv6 reduced to IPv4. */
    private static function pack(string $address): string
    {
        $packed = @inet_pton($address);
        if ($packed === false) {
            return 'invalid';
        }
        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            return substr($packed, 12);
        }
        return $packed;
    }

    private function isBusy(\PDOException $e): bool
    {
        return str_contains($e->getMessage(), 'database is locked') || str_contains($e->getMessage(), 'database is busy');
    }

    /** SQLITE_CORRUPT (11) or SQLITE_NOTADB (26). */
    private static function isCorrupt(\PDOException $e): bool
    {
        return in_array($e->errorInfo[1] ?? null, [11, 26], true)
            || str_contains($e->getMessage(), 'malformed')
            || str_contains($e->getMessage(), 'not a database');
    }

    private static function discard(string $file): void
    {
        @unlink($file);
        @unlink($file . '-journal');
    }

    /** A per-installation key, so stored hashes can't be matched against a table of all IPv4 addresses elsewhere. */
    private static function secret(string $directory): string
    {
        $file = $directory . '/secret';
        $existing = @file_get_contents($file);
        if ($existing !== false && strlen($existing) === 64) {
            return $existing;
        }
        $secret = bin2hex(random_bytes(32));
        $temporary = $file . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($temporary, $secret) !== 64) {
            throw new \RuntimeException("Cannot write the rate limiter key in $directory.");
        }
        @chmod($temporary, 0600);
        // Two workers may race here; link() fails for the loser, which then reads the winner's key.
        if (@link($temporary, $file)) {
            @unlink($temporary);
            return $secret;
        }
        $existing = @file_get_contents($file);
        if ($existing !== false && strlen($existing) === 64) {
            @unlink($temporary);
            return $existing;
        }
        // A truncated or foreign key file would otherwise disable the limiter for good.
        if (!@rename($temporary, $file)) {
            @unlink($temporary);
            throw new \RuntimeException("Cannot replace the malformed rate limiter key in $directory.");
        }
        return $secret;
    }
}
