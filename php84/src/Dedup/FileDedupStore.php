<?php

declare(strict_types=1);

namespace DriftBottle\Dedup;

use DriftBottle\Domain\Bottle;
use DriftBottle\Domain\DedupWindow;
use RuntimeException;

/**
 * Upgraded 256-shard fixed-slot sparse hash table for sticky-routing mode:
 *   - Maximum 256 files total (shard_00.bin .. shard_ff.bin), zero per-user inode creation.
 *   - 4,096 slots/shard * 96 bytes/slot = 384 KiB logical size per shard (1,048,576 user capacity).
 *   - Slot layout: [0..3] int32 user_id | [4..89] 86B DedupWindow (ver==0 means empty) | [90..95] 6B pad.
 *   - Linear probing up to MAX_PROBES (8); evicts baseSlot if all 8 probe slots are occupied.
 */
final class FileDedupStore implements DedupStoreInterface
{
    public const int NUM_SHARDS = 256;
    public const int SLOTS_PER_SHARD = 4096;
    public const int SLOT_SIZE = 96;
    public const int MAX_PROBES = 8;
    private const int SHARD_BYTES = self::SLOTS_PER_SHARD * self::SLOT_SIZE;

    private readonly string $seenDir;

    public function __construct(string $cacheDir)
    {
        $this->seenDir = rtrim($cacheDir, '/') . '/seen';
        if (!is_dir($this->seenDir)) {
            @mkdir($this->seenDir, 0755, true);
        }
    }

    /**
     * @param callable(array<int, true>): list<Bottle> $sampler
     * @return list<Bottle>
     */
    public function sampleAndRecord(int $userId, callable $sampler): array
    {
        $h1 = crc32((string) $userId) & 0xFFFFFFFF;
        $shardIdx = $h1 & (self::NUM_SHARDS - 1);
        $h2 = crc32('s:' . $userId) & 0xFFFFFFFF;
        $baseSlot = $h2 & (self::SLOTS_PER_SHARD - 1);

        $path = sprintf('%s/shard_%02x.bin', $this->seenDir, $shardIdx);
        $fp = fopen($path, 'c+b');
        if ($fp === false) {
            throw new RuntimeException('Cannot open dedup shard: ' . $path);
        }
        if (!flock($fp, LOCK_EX)) {
            fclose($fp);
            throw new RuntimeException('Cannot lock dedup shard: ' . $path);
        }

        try {
            $stat = fstat($fp);
            if (!is_array($stat) || (int) $stat['size'] < self::SHARD_BYTES) {
                ftruncate($fp, self::SHARD_BYTES);
            }

            $chosenSlot = -1;
            $firstEmpty = -1;
            $current = DedupWindow::empty();

            for ($p = 0; $p < self::MAX_PROBES; $p++) {
                $slot = ($baseSlot + $p) & (self::SLOTS_PER_SHARD - 1);
                fseek($fp, $slot * self::SLOT_SIZE, SEEK_SET);
                $raw = fread($fp, self::SLOT_SIZE);
                if (!is_string($raw) || strlen($raw) < self::SLOT_SIZE) {
                    if ($firstEmpty < 0) {
                        $firstEmpty = $slot;
                    }
                    continue;
                }
                $hdr = unpack('luid/Nver', substr($raw, 0, 8));
                if (!is_array($hdr)) {
                    continue;
                }
                $ver = (int) $hdr['ver'];
                if ($ver === 0) {
                    if ($firstEmpty < 0) {
                        $firstEmpty = $slot;
                    }
                    continue;
                }
                if ((int) $hdr['uid'] === $userId) {
                    $chosenSlot = $slot;
                    $current = DedupWindow::decode(substr($raw, 4, DedupWindow::ENCODED_SIZE));
                    break;
                }
            }

            if ($chosenSlot < 0) {
                $chosenSlot = $firstEmpty >= 0 ? $firstEmpty : $baseSlot;
                $current = DedupWindow::empty();
            }

            $bottles = $sampler($current->excludeMap());
            if ($bottles !== []) {
                $ids = array_map(static fn (Bottle $b): int => $b->id, $bottles);
                $next = $current->advance($ids);
                $record = pack('la86a6', $userId, $next->encode(), '');
                fseek($fp, $chosenSlot * self::SLOT_SIZE, SEEK_SET);
                fwrite($fp, $record);
                fflush($fp);
            }
            return $bottles;
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }
}
