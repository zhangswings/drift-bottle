<?php

class BinStore
{
    const RECORD_SIZE = 384;
    const HEADER_SIZE = 14;
    const MAX_INLINE_CONTENT = 370;
    const FALLBACK_LEN = 65535;
    const META_SIZE = 16;
    const SYNC_BATCH = 20000;
    const WRITE_FLUSH_COUNT = 2000;

    private $cacheDir;
    private $binPath;
    private $metaPath;
    private $lockPath;
    private $syncIntervalSec;
    private $readFp = null;
    private $cachedMeta = null;

    public function __construct($cacheDir, $syncIntervalMs = 200)
    {
        $this->cacheDir = rtrim((string)$cacheDir, '/');
        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0755, true);
        }
        $this->binPath = $this->cacheDir . '/bottles.bin';
        $this->metaPath = $this->cacheDir . '/bottles.meta';
        $this->lockPath = $this->cacheDir . '/bottles.sync.lock';
        $this->syncIntervalSec = ((float)$syncIntervalMs) / 1000.0;
    }

    public function __destruct()
    {
        $this->closeReader();
    }

    public function closeReader()
    {
        if (is_resource($this->readFp)) {
            fclose($this->readFp);
        }
        $this->readFp = null;
    }

    public function getBinPath()
    {
        return $this->binPath;
    }

    public function getMeta()
    {
        if (!file_exists($this->metaPath)) {
            return array('count' => 0, 'max_id' => 0, 'last_sync' => 0.0);
        }
        $raw = @file_get_contents($this->metaPath);
        if ($raw === false || strlen($raw) < self::META_SIZE) {
            return array('count' => 0, 'max_id' => 0, 'last_sync' => 0.0);
        }
        $u = unpack('Vcount/Vmax_id/dlast_sync', $raw);
        if (!$u) {
            return array('count' => 0, 'max_id' => 0, 'last_sync' => 0.0);
        }
        return array(
            'count' => (int)$u['count'],
            'max_id' => (int)$u['max_id'],
            'last_sync' => (float)$u['last_sync'],
        );
    }

    public function loadMetaForRequest()
    {
        $this->cachedMeta = $this->getMeta();
        return $this->cachedMeta;
    }

    public function getCount()
    {
        if ($this->cachedMeta === null) {
            $this->cachedMeta = $this->getMeta();
        }
        return (int)$this->cachedMeta['count'];
    }

    public function syncIfNeeded($db)
    {
        $meta = $this->getMeta();
        $now = microtime(true);
        $hasMeta = file_exists($this->metaPath);

        if ($hasMeta && $this->syncIntervalSec > 0 && ($now - $meta['last_sync']) < $this->syncIntervalSec) {
            $this->cachedMeta = $meta;
            return 0;
        }

        // Cold startup (no meta yet): block on lock so first concurrent requests don't observe empty cache.
        // Steady state: non-blocking lock so only one worker syncs while others keep serving reads lock-free.
        $blocking = !$hasMeta;
        return $this->runLockedSync($db, $blocking);
    }

    public function syncAll($db)
    {
        return $this->runLockedSync($db, true);
    }

    private function runLockedSync($db, $blocking)
    {
        $lockFp = fopen($this->lockPath, 'c+');
        if (!$lockFp) {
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
            $count = (int)$meta['count'];
            $maxId = (int)$meta['max_id'];
            $now = microtime(true);

            // Re-check inside lock for non-blocking/raced waiters.
            if (!$blocking && file_exists($this->metaPath) && ($now - $meta['last_sync']) < $this->syncIntervalSec) {
                $this->cachedMeta = $meta;
                flock($lockFp, LOCK_UN);
                fclose($lockFp);
                return 0;
            }

            $binFp = fopen($this->binPath, 'c+b');
            if (!$binFp) {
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
                for ($i = 0; $i < $rowCount; $i++) {
                    $row = $rows[$i];
                    $id = (int)$row['id'];
                    if ($id <= $maxId) {
                        continue;
                    }
                    $sender = (int)$row['sender_id'];
                    $ts = (int)$row['send_time'];
                    $content = (string)$row['content'];
                    $len = strlen($content);
                    if ($len > self::MAX_INLINE_CONTENT) {
                        $rec = pack('Vllva370', $id, $sender, $ts, self::FALLBACK_LEN, '');
                    } else {
                        $rec = pack('Vllva370', $id, $sender, $ts, $len, $content);
                    }
                    $buf .= $rec;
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
            fclose($binFp);
            $binFp = null;

            $this->writeMetaAtomic($count, $maxId, microtime(true));
            $this->cachedMeta = array('count' => $count, 'max_id' => $maxId, 'last_sync' => microtime(true));
        } catch (Exception $e) {
            if (is_resource($binFp)) {
                fclose($binFp);
            }
            flock($lockFp, LOCK_UN);
            fclose($lockFp);
            throw $e;
        }

        flock($lockFp, LOCK_UN);
        fclose($lockFp);
        // Reset reader handle so subsequent reads observe updated file size cleanly.
        $this->closeReader();
        return $added;
    }

    private function writeAll($fp, $data)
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

    private function writeMetaAtomic($count, $maxId, $lastSyncTs)
    {
        $packed = pack('VVd', (int)$count, (int)$maxId, (float)$lastSyncTs);
        $tmpPath = $this->metaPath . '.tmp.' . getmypid() . '.' . mt_rand(1000, 999999);
        if (file_put_contents($tmpPath, $packed, LOCK_EX) !== self::META_SIZE) {
            @unlink($tmpPath);
            throw new RuntimeException('Failed to write temp meta file');
        }
        if (!rename($tmpPath, $this->metaPath)) {
            @unlink($tmpPath);
            throw new RuntimeException('Failed to rename temp meta file');
        }
    }

    public function readAt($rank)
    {
        if (!is_resource($this->readFp)) {
            if (!file_exists($this->binPath)) {
                return null;
            }
            $fp = @fopen($this->binPath, 'rb');
            if (!$fp) {
                return null;
            }
            $this->readFp = $fp;
        }
        $offset = (int)$rank * self::RECORD_SIZE;
        if (fseek($this->readFp, $offset, SEEK_SET) !== 0) {
            return null;
        }
        $raw = fread($this->readFp, self::RECORD_SIZE);
        if ($raw === false || strlen($raw) < self::RECORD_SIZE) {
            return null;
        }
        $u = unpack('Vid/lsender/ltime/vlen', $raw);
        if (!$u) {
            return null;
        }
        $len = (int)$u['len'];
        if ($len === self::FALLBACK_LEN) {
            return array(
                'id' => (int)$u['id'],
                'sender_id' => (int)$u['sender'],
                'send_time' => (int)$u['time'],
                'content' => null,
                'fallback' => true,
            );
        }
        if ($len > self::MAX_INLINE_CONTENT) {
            $len = self::MAX_INLINE_CONTENT;
        }
        return array(
            'id' => (int)$u['id'],
            'sender_id' => (int)$u['sender'],
            'send_time' => (int)$u['time'],
            'content' => substr($raw, self::HEADER_SIZE, $len),
            'fallback' => false,
        );
    }
}
