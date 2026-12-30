<?php

declare(strict_types=1);

namespace DriftBottle\Sampling;

use DriftBottle\Domain\Bottle;
use DriftBottle\Storage\BinStore;
use DriftBottle\Storage\Database;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

final class Sampler
{
    public const int MAX_ATTEMPTS = 128;

    private readonly Randomizer $rng;

    public function __construct(?Randomizer $rng = null)
    {
        $this->rng = $rng ?? new Randomizer(new Xoshiro256StarStar());
    }

    /**
     * Returns a rank in [0, $n - 1], where larger rank means newer bottle.
     * Newer bottles strictly have higher per-item probability both across tiers and within each tier.
     */
    public function sampleRank(int $n): int
    {
        if ($n <= 1) {
            return 0;
        }
        if ($n <= 2000) {
            $max = $n - 1;
            return max(
                $this->rng->getInt(0, $max),
                $this->rng->getInt(0, $max),
                $this->rng->getInt(0, $max),
            );
        }

        // 4 recency tiers from newest ($n - 1) to oldest (0):
        // Tier 0: newest 1,000 (weight 30)
        // Tier 1: next 9,000 (weight 25)
        // Tier 2: next 90,000 (weight 25)
        // Tier 3: remaining older (weight 20)
        $tiers = [];
        $totalW = 0;

        $lo0 = max(0, $n - 1000);
        $tiers[] = [$lo0, $n - 1, 30];
        $totalW += 30;

        if ($lo0 > 0) {
            $lo1 = max(0, $n - 10000);
            $tiers[] = [$lo1, $lo0 - 1, 25];
            $totalW += 25;

            if ($lo1 > 0) {
                $lo2 = max(0, $n - 100000);
                $tiers[] = [$lo2, $lo1 - 1, 25];
                $totalW += 25;

                if ($lo2 > 0) {
                    $tiers[] = [0, $lo2 - 1, 20];
                    $totalW += 20;
                }
            }
        }

        $pick = $this->rng->getInt(0, $totalW - 1);
        [$lo, $hi] = $tiers[0];
        foreach ($tiers as [$tLo, $tHi, $w]) {
            if ($pick < $w) {
                $lo = $tLo;
                $hi = $tHi;
                break;
            }
            $pick -= $w;
        }

        $len = $hi - $lo + 1;
        if ($len <= 1) {
            return $lo;
        }
        $maxOff = $len - 1;
        return $lo + max(
            $this->rng->getInt(0, $maxOff),
            $this->rng->getInt(0, $maxOff),
        );
    }

    /**
     * @param array<int, true> $excludeMap
     * @return list<Bottle>
     */
    public function sampleFromBinStore(
        BinStore $binStore,
        ?Database $db,
        int $userId,
        array $excludeMap,
        int $want = 10,
    ): array {
        $n = $binStore->getCount();
        if ($n <= 0 || $want <= 0) {
            return [];
        }

        $results = [];
        $picked = [];
        $fallbackIds = [];
        $got = 0;

        for ($attempt = 0; $attempt < self::MAX_ATTEMPTS && $got < $want; $attempt++) {
            $bottle = $binStore->readAt($this->sampleRank($n));
            if ($bottle === null || $bottle->senderId === $userId) {
                continue;
            }
            if (isset($excludeMap[$bottle->id]) || isset($picked[$bottle->id])) {
                continue;
            }
            $picked[$bottle->id] = true;
            if ($bottle->needsFallback) {
                $fallbackIds[] = $bottle->id;
            }
            $results[] = $bottle;
            $got++;
        }

        // Deterministic newest-to-oldest fallback prevents infinite loops on skewed datasets.
        if ($got < $want) {
            for ($rank = $n - 1; $rank >= 0 && $got < $want; $rank--) {
                $bottle = $binStore->readAt($rank);
                if ($bottle === null || $bottle->senderId === $userId) {
                    continue;
                }
                if (isset($excludeMap[$bottle->id]) || isset($picked[$bottle->id])) {
                    continue;
                }
                $picked[$bottle->id] = true;
                if ($bottle->needsFallback) {
                    $fallbackIds[] = $bottle->id;
                }
                $results[] = $bottle;
                $got++;
            }
        }

        if ($fallbackIds !== [] && $db !== null) {
            $fetched = $db->getByIds($fallbackIds);
            foreach ($results as $i => $bottle) {
                if ($bottle->needsFallback) {
                    $results[$i] = $fetched[$bottle->id] ?? new Bottle(
                        id: $bottle->id,
                        senderId: $bottle->senderId,
                        sendTime: $bottle->sendTime,
                        content: '',
                    );
                }
            }
        }

        return $results;
    }

    /**
     * @param array<int, true> $excludeMap
     * @return list<Bottle>
     */
    public function sampleFromDB(
        Database $db,
        int $userId,
        array $excludeMap,
        int $want = 10,
        string $cacheDir = '',
    ): array {
        $maxId = $this->getCachedMaxId($db, $cacheDir);
        if ($maxId <= 0 || $want <= 0) {
            return [];
        }

        $results = [];
        $picked = [];
        $got = 0;

        for ($round = 0; $round < 3 && $got < $want; $round++) {
            $candidateIds = [];
            $candidateSet = [];
            $tries = 0;
            while (count($candidateIds) < 18 && $tries < 120) {
                $tries++;
                $cid = $this->sampleRank($maxId) + 1;
                if (isset($excludeMap[$cid]) || isset($picked[$cid]) || isset($candidateSet[$cid])) {
                    continue;
                }
                $candidateSet[$cid] = true;
                $candidateIds[] = $cid;
            }
            if ($candidateIds === []) {
                break;
            }
            $rows = $db->getByIds($candidateIds);
            foreach ($candidateIds as $cid) {
                $bottle = $rows[$cid] ?? null;
                if ($bottle === null || $bottle->senderId === $userId) {
                    continue;
                }
                $picked[$cid] = true;
                $results[] = $bottle;
                $got++;
                if ($got >= $want) {
                    break;
                }
            }
        }

        if ($got < $want) {
            $combined = $excludeMap + $picked;
            foreach ($db->fetchRecentEligible($userId, $combined, $want - $got) as $bottle) {
                $results[] = $bottle;
            }
        }

        return $results;
    }

    private function getCachedMaxId(Database $db, string $cacheDir): int
    {
        if ($cacheDir !== '') {
            if (!is_dir($cacheDir)) {
                @mkdir($cacheDir, 0755, true);
            }
            $metaFile = rtrim($cacheDir, '/') . '/maxid.meta';
            if (is_file($metaFile)) {
                $raw = @file_get_contents($metaFile);
                if (is_string($raw) && strlen($raw) >= 12) {
                    $u = unpack('Vmax_id/dts', $raw);
                    if (is_array($u) && (microtime(true) - (float) $u['ts']) < 0.2) {
                        return (int) $u['max_id'];
                    }
                }
            }
            $maxId = $db->getMaxId();
            $tmp = $metaFile . '.tmp.' . getmypid() . '.' . random_int(1000, 999999);
            if (@file_put_contents($tmp, pack('Vd', $maxId, microtime(true)), LOCK_EX) === 12) {
                @rename($tmp, $metaFile);
            } else {
                @unlink($tmp);
            }
            return $maxId;
        }
        return $db->getMaxId();
    }
}
