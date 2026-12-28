<?php

declare(strict_types=1);

namespace Melodic\Cache;

class FileCache implements CacheInterface
{
    /** File extension used for cache entries so clear() only touches our files. */
    private const EXTENSION = '.cache';

    /** One set() in this many also sweeps expired entries. */
    private const PRUNE_ODDS = 1000;

    public function __construct(
        private readonly string $cacheDir
    ) {
        // 0700: the cache may hold serialized objects, which are deserialized on
        // read. A world-writable cache dir would let another local user plant a
        // crafted payload (object-injection), so the directory is kept private.
        if (!is_dir($this->cacheDir) && !mkdir($this->cacheDir, 0700, true) && !is_dir($this->cacheDir)) {
            throw new \RuntimeException("Unable to create cache directory: {$this->cacheDir}");
        }

        // An existing directory (the normal deploy case) may have been created
        // with looser permissions than mkdir() above would use — tighten it so
        // the guarantee holds regardless of who created the directory.
        clearstatcache(true, $this->cacheDir);
        $perms = fileperms($this->cacheDir);

        if ($perms !== false && ($perms & 0077) !== 0 && !chmod($this->cacheDir, 0700)) {
            throw new \RuntimeException("Unable to restrict cache directory permissions: {$this->cacheDir}");
        }
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $entry = $this->readEntry($this->path($key));

        if ($entry === null) {
            return $default;
        }

        return $entry['value'];
    }

    public function set(string $key, mixed $value, ?int $ttl = null): bool
    {
        // PSR-16 semantics: a non-positive TTL means "already expired" — store
        // nothing and clear any existing entry rather than writing a dead file.
        if ($ttl !== null && $ttl <= 0) {
            $this->delete($key);

            return true;
        }

        $entry = [
            'value' => $value,
            'expires' => $ttl !== null ? time() + $ttl : null,
        ];

        if (random_int(1, self::PRUNE_ODDS) === 1) {
            $this->prune();
        }

        return $this->writeAtomic($this->path($key), serialize($entry), $entry['expires']);
    }

    public function delete(string $key): bool
    {
        $path = $this->path($key);

        // Another process may delete the file between the check and the unlink.
        if (!is_file($path) || @unlink($path)) {
            return true;
        }

        clearstatcache(true, $path);

        return !file_exists($path);
    }

    public function has(string $key): bool
    {
        return $this->readEntry($this->path($key)) !== null;
    }

    /**
     * Delete expired entries, including those nobody reads again (such as one
     * rate-limit counter per client). set() does this occasionally; call it
     * from a scheduled job to keep request latency even.
     *
     * @return int Number of entries deleted.
     */
    public function prune(): int
    {
        $deleted = 0;

        foreach (glob($this->cacheDir . '/*' . self::EXTENSION) ?: [] as $file) {
            // An entry with a TTL carries its expiry as the file's mtime, so
            // live ones are skipped without being read.
            $mtime = @filemtime($file);

            if ($mtime === false || $mtime > time()) {
                continue;
            }

            $contents = @file_get_contents($file);
            $entry = $contents !== false ? @unserialize($contents, ['allowed_classes' => false]) : null;
            $expires = is_array($entry) ? ($entry['expires'] ?? null) : null;

            if (is_int($expires) && $expires <= time() && @unlink($file)) {
                $deleted++;
            }
        }

        return $deleted;
    }

    public function clear(): bool
    {
        $entries = glob($this->cacheDir . '/*' . self::EXTENSION);
        // Also sweep temp files orphaned by a crash between write and rename.
        $orphans = glob($this->cacheDir . '/*' . self::EXTENSION . '.*.tmp');

        if ($entries === false || $orphans === false) {
            return false;
        }

        foreach ([...$entries, ...$orphans] as $file) {
            @unlink($file);
        }

        return true;
    }

    /**
     * Read and validate a cache entry, returning null on a miss, an expired
     * entry, or a corrupt/partially-written file (which is also pruned).
     *
     * @return array{value: mixed, expires: int|null}|null
     */
    private function readEntry(string $path): ?array
    {
        if (!file_exists($path)) {
            return null;
        }

        $contents = @file_get_contents($path);

        if ($contents === false) {
            return null;
        }

        // Suppress notices: a corrupt or partially-written file is an expected
        // condition we handle below by treating the entry as a miss.
        $entry = @unserialize($contents);

        // Guard against a partially-written file or a corrupt payload: a valid
        // entry is always an array carrying both 'value' and 'expires'.
        if (!is_array($entry) || !array_key_exists('value', $entry) || !array_key_exists('expires', $entry)) {
            @unlink($path);

            return null;
        }

        if ($entry['expires'] !== null && $entry['expires'] <= time()) {
            @unlink($path);

            return null;
        }

        return $entry;
    }

    /**
     * Write the payload to a temp file then atomically rename it into place, so
     * a concurrent reader never observes a half-written cache file.
     */
    private function writeAtomic(string $path, string $contents, ?int $expires): bool
    {
        $tmp = $path . '.' . getmypid() . bin2hex(random_bytes(4)) . '.tmp';

        if (file_put_contents($tmp, $contents, LOCK_EX) === false) {
            return false;
        }

        // Entries are unserialized on read, so keep them owner-only: a
        // world-readable file could leak cached secrets, and loosening to
        // world-writable would enable object-injection via a planted payload.
        if (!chmod($tmp, 0600)) {
            @unlink($tmp);

            return false;
        }

        if ($expires !== null) {
            @touch($tmp, $expires);
        }

        if (!rename($tmp, $path)) {
            @unlink($tmp);

            return false;
        }

        return true;
    }

    private function path(string $key): string
    {
        return $this->cacheDir . '/' . md5($key) . self::EXTENSION;
    }
}
