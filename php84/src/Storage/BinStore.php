<?php

declare(strict_types=1);

namespace DriftBottle\Storage;

use DriftBottle\Domain\Bottle;
use RuntimeException;

/**
 * Fixed 384-byte binary cache wire-compatible with the classic PHP 5 edition:
 *   [0..3]   uint32 LE id
 *   [4..7]   int32     sender_id
 *   [8..11]  int32     send_time
 *   [12..13] uint16 LE content_len (0xFFFF => >370B overflow, falls back to DB)
 *   [14..383] UTF-8 bytes NUL-padded
 */
final class BinStore
{
    public const int RECORD_SIZE = 384;
    public const int HEADER_SIZE = 14;
    public const int MAX_INLINE_CONTENT = 370;
    public const int FALLBACK_LEN = 65535;
    public const int META_SIZE = 16;
    private const int SYNC_BATCH = 20000;
    private const int WRITE_FLUSH_COUNT = 2000;

    public readonly string $binPath;
    private readonly string $metaPath;
    private readonly string $lockPath;
    private readonly float $syncIntervalSec;

    /** @var resource|null */
    private $readFp = null;
    private ?BinMeta $cachedMeta = null;

    public function __construct(string $cacheDir, int $syncIntervalMs = 200)
    {
        $dir = rtrim($cacheDir, '/');
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $this->binPath = $dir . '/bottles.bin';
        $this->metaPath = $dir . '/bottles.meta';
        $this->lockPath = $dir . '/bottles.sync.lock';
        $this->syncIntervalSec = max(0, $syncIntervalMs) / 1000.0;
    }

    public function __destruct()
    {
        $this->closeReader();
    }

    public function closeReader(): void
    {
        if (is_resource($this->readFp)) {
            fclose($this->readFp);
        }
        $this->readFp = null;
    }

    public function getMeta(): BinMeta
    {
        if (!is_file($this->metaPath)) {
            return new BinMeta(count: 0, maxId: 0, lastSync: 0.0);
        }
        $raw = @file_get_contents($this->metaPath);
        if (!is_string($raw) || strlen($raw) < self::META_SIZE) {
            return new BinMeta(count: 0, maxId: 0, lastSync: 0.0);
        }
        $u = unpack('Vcount/Vmax_id/dlast_sync', $raw);
        if (!is_array($u)) {
            return new BinMeta(count: 0, maxId: 0, lastSync: 0.0);
        }
        return new BinMeta(
            count: (int) $u['count'],
            maxId: (int) $u['max_id'],
            lastSync: (float) $u['last_sync'],
        );
    }

    public function getCount(): int
    {
        $this->cachedMeta ??= $this->getMeta();
        return $this->cachedMeta->count;
    }

    public function syncIfNeeded(Database $db): int
    {
        $hasMeta = is_file($this->metaPath);
        $meta = $this->getMeta();

        if ($hasMeta && $this->syncIntervalSec > 0 && $meta->ageSeconds < $this->syncIntervalSec) {
            $this->cachedMeta = $meta;
            return 0;
        }

        // Cold startup blocks so concurrent initial requests wait cleanly; steady state is non-blocking.
        return $this->runLockedSync($db, blocking: !$hasMeta);
    }

    public function syncAll(Database $db): int
    {
        return $this->runLockedSync($db, blocking: true);
    }

    private function runLockedSync(Database $db, bool $blocking): int
    {
        $lockFp = fopen($this->lockPath, 'c+');
        if ($lockFp === false) {
            throw new RuntimeException('Cannot open sync lock file: ' . $this->lockPath);
        }
        $flags = $blocking ? LOCK_EX : (LOCK_EX | LOCK_NB);
        if (!flock($lockFp, $flags)) {
            fclose($lockFp);
            $this->cachedMeta = $this->getMeta();
            return 0;
        }

        $added = 0;
        $binFp = null;
        try {
            $meta = $this->getMeta();
            if (!$blocking && is_file($this->metaPath) && $meta->ageSeconds < $this->syncIntervalSec) {
                $this->cachedMeta = $meta;
                return 0;
            }

            $count = $meta->count;
            $maxId = $meta->maxId;

            $binFp = fopen($this->binPath, 'c+b');
            if ($binFp === false) {
                throw new RuntimeException('Cannot open binfile: ' . $this->binPath);
            }
            if (fseek($binFp, $count * self::RECORD_SIZE, SEEK_SET) !== 0) {
                throw new RuntimeException('Failed to seek binfile offset');
            }

            while (true) {
                $rows = $db->fetchAfterId($maxId, self::SYNC_BATCH);
                $rowCount = count($rows);
                if ($rowCount === 0) {
                    break;
                }

                $buf = '';
                $bufItems = 0;
                foreach ($rows as $row) {
                    $id = (int) $row['id'];
                    if ($id <= $maxId) {
                        continue;
                    }
                    $sender = (int) $row['sender_id'];
                    $ts = (int) $row['send_time'];
                    $content = (string) $row['content'];
                    $len = strlen($content);
                    $buf .= ($len > self::MAX_INLINE_CONTENT)
                        ? pack('Vllva370', $id, $sender, $ts, self::FALLBACK_LEN, '')
                        : pack('Vllva370', $id, $sender, $ts, $len, $content);

                    $bufItems++;
                    $maxId = $id;
                    $count++;
                    $added++;

                    if ($bufItems >= self::WRITE_FLUSH_COUNT) {
                        $this->writeAll($binFp, $buf);
                        $buf = '';
                        $bufItems = 0;
                    }
                }
                if ($bufItems > 0) {
                    $this->writeAll($binFp, $buf);
                }
                if ($rowCount < self::SYNC_BATCH) {
                    break;
                }
            }

            if ($added > 0) {
                fflush($binFp);
            }
            $now = microtime(true);
            $this->writeMetaAtomic($count, $maxId, $now);
            $this->cachedMeta = new BinMeta(count: $count, maxId: $maxId, lastSync: $now);
        } finally {
            if (is_resource($binFp)) {
                fclose($binFp);
            }
            flock($lockFp, LOCK_UN);
            fclose($lockFp);
            $this->closeReader();
        }

        return $added;
    }

    /**
     * @param resource $fp
     */
    private function writeAll($fp, string $data): void
    {
        $total = strlen($data);
        $written = 0;
        while ($written < $total) {
            $n = fwrite($fp, substr($data, $written));
            if ($n === false || $n === 0) {
                throw new RuntimeException('Short write to binfile');
            }
            $written += $n;
        }
    }

    private function writeMetaAtomic(int $count, int $maxId, float $lastSyncTs): void
    {
        $packed = pack('VVd', $count, $maxId, $lastSyncTs);
        $tmpPath = $this->metaPath . '.tmp.' . getmypid() . '.' . random_int(1000, 999999);
        if (file_put_contents($tmpPath, $packed, LOCK_EX) !== self::META_SIZE) {
            @unlink($tmpPath);
            throw new RuntimeException('Failed to write temp meta file');
        }
        if (!rename($tmpPath, $this->metaPath)) {
            @unlink($tmpPath);
            throw new RuntimeException('Failed to rename temp meta file');
        }
    }

    public function readAt(int $rank): ?Bottle
    {
        if (!is_resource($this->readFp)) {
            if (!is_file($this->binPath)) {
                return null;
            }
            $fp = @fopen($this->binPath, 'rb');
            if ($fp === false) {
                return null;
            }
            $this->readFp = $fp;
        }

        if (fseek($this->readFp, $rank * self::RECORD_SIZE, SEEK_SET) !== 0) {
            return null;
        }
        $raw = fread($this->readFp, self::RECORD_SIZE);
        if (!is_string($raw) || strlen($raw) < self::RECORD_SIZE) {
            return null;
        }
        $u = unpack('Vid/lsender/ltime/vlen', $raw);
        if (!is_array($u)) {
            return null;
        }
        $len = (int) $u['len'];
        if ($len === self::FALLBACK_LEN) {
            return new Bottle(
                id: (int) $u['id'],
                senderId: (int) $u['sender'],
                sendTime: (int) $u['time'],
                content: '',
                needsFallback: true,
            );
        }
        return new Bottle(
            id: (int) $u['id'],
            senderId: (int) $u['sender'],
            sendTime: (int) $u['time'],
            content: substr($raw, self::HEADER_SIZE, min($len, self::MAX_INLINE_CONTENT)),
        );
    }
}
