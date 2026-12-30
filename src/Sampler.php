<?php

class Sampler
{
    const MAX_ATTEMPTS = 128;

    /**
     * Returns a rank in [0, $n - 1], where larger rank means newer bottle.
     * Newer bottles strictly have higher per-item probability across tiers and inside each tier.
     */
    public static function sampleRank($n)
    {
        $n = (int)$n;
        if ($n <= 1) {
            return 0;
        }
        if ($n <= 2000) {
            $a = mt_rand(0, $n - 1);
            $b = mt_rand(0, $n - 1);
            $c = mt_rand(0, $n - 1);
            if ($b > $a) {
                $a = $b;
            }
            if ($c > $a) {
                $a = $c;
            }
            return $a;
        }

        // 4 recency tiers from newest ($n - 1) to oldest (0):
        // Tier 0: newest 1,000 (weight 30)
        // Tier 1: next 9,000 (weight 25)
        // Tier 2: next 90,000 (weight 25)
        // Tier 3: remaining older (weight 20)
        $tiers = array();
        $totalW = 0;

        $lo0 = $n - 1000;
        if ($lo0 < 0) {
            $lo0 = 0;
        }
        $tiers[] = array('lo' => $lo0, 'hi' => $n - 1, 'w' => 30);
        $totalW += 30;

        if ($lo0 > 0) {
            $hi1 = $lo0 - 1;
            $lo1 = $n - 10000;
            if ($lo1 < 0) {
                $lo1 = 0;
            }
            $tiers[] = array('lo' => $lo1, 'hi' => $hi1, 'w' => 25);
            $totalW += 25;

            if ($lo1 > 0) {
                $hi2 = $lo1 - 1;
                $lo2 = $n - 100000;
                if ($lo2 < 0) {
                    $lo2 = 0;
                }
                $tiers[] = array('lo' => $lo2, 'hi' => $hi2, 'w' => 25);
                $totalW += 25;

                if ($lo2 > 0) {
                    $tiers[] = array('lo' => 0, 'hi' => $lo2 - 1, 'w' => 20);
                    $totalW += 20;
                }
            }
        }

        $pick = mt_rand(0, $totalW - 1);
        $chosen = $tiers[0];
        $tc = count($tiers);
        for ($i = 0; $i < $tc; $i++) {
            if ($pick < $tiers[$i]['w']) {
                $chosen = $tiers[$i];
                break;
            }
            $pick -= $tiers[$i]['w'];
        }

        $len = $chosen['hi'] - $chosen['lo'] + 1;
        if ($len <= 1) {
            return $chosen['lo'];
        }
        $a = mt_rand(0, $len - 1);
        $b = mt_rand(0, $len - 1);
        if ($b > $a) {
            $a = $b;
        }
        return $chosen['lo'] + $a;
    }

    public static function sampleFromBinStore($binStore, $db, $userId, $excludeMap, $want = 10)
    {
        $n = (int)$binStore->getCount();
        $want = (int)$want;
        $userId = (int)$userId;
        if ($n <= 0 || $want <= 0) {
            return array();
        }

        $results = array();
        $picked = array();
        $fallbackIds = array();
        $got = 0;

        for ($attempt = 0; $attempt < self::MAX_ATTEMPTS && $got < $want; $attempt++) {
            $rank = self::sampleRank($n);
            $rec = $binStore->readAt($rank);
            if ($rec === null) {
                continue;
            }
            $id = (int)$rec['id'];
            if ((int)$rec['sender_id'] === $userId) {
                continue;
            }
            if (isset($excludeMap[$id]) || isset($picked[$id])) {
                continue;
            }
            $picked[$id] = true;
            if (!empty($rec['fallback'])) {
                $fallbackIds[] = $id;
            }
            $results[] = $rec;
            $got++;
        }

        // Deterministic newest-to-oldest fallback prevents infinite loops on skewed datasets.
        if ($got < $want) {
            for ($rank = $n - 1; $rank >= 0 && $got < $want; $rank--) {
                $rec = $binStore->readAt($rank);
                if ($rec === null) {
                    continue;
                }
                $id = (int)$rec['id'];
                if ((int)$rec['sender_id'] === $userId) {
                    continue;
                }
                if (isset($excludeMap[$id]) || isset($picked[$id])) {
                    continue;
                }
                $picked[$id] = true;
                if (!empty($rec['fallback'])) {
                    $fallbackIds[] = $id;
                }
                $results[] = $rec;
                $got++;
            }
        }

        if (!empty($fallbackIds) && $db !== null) {
            $fetched = $db->getByIds($fallbackIds);
            $rc = count($results);
            for ($i = 0; $i < $rc; $i++) {
                if (!empty($results[$i]['fallback'])) {
                    $id = (int)$results[$i]['id'];
                    $results[$i]['content'] = isset($fetched[$id]) ? $fetched[$id]['content'] : '';
                }
            }
        }

        return $results;
    }

    public static function sampleFromDB($db, $userId, $excludeMap, $want = 10, $cacheDir = '')
    {
        $userId = (int)$userId;
        $want = (int)$want;
        $maxId = self::getCachedMaxId($db, $cacheDir);
        if ($maxId <= 0 || $want <= 0) {
            return array();
        }

        $results = array();
        $picked = array();
        $got = 0;

        for ($round = 0; $round < 3 && $got < $want; $round++) {
            $candidateIds = array();
            $candidateSet = array();
            $targetBatch = 18;
            $tries = 0;
            while (count($candidateIds) < $targetBatch && $tries < 120) {
                $tries++;
                $cid = self::sampleRank($maxId) + 1;
                if (isset($excludeMap[$cid]) || isset($picked[$cid]) || isset($candidateSet[$cid])) {
                    continue;
                }
                $candidateSet[$cid] = true;
                $candidateIds[] = $cid;
            }
            if (empty($candidateIds)) {
                break;
            }
            $rows = $db->getByIds($candidateIds);
            foreach ($candidateIds as $cid) {
                if (!isset($rows[$cid])) {
                    continue;
                }
                $row = $rows[$cid];
                if ((int)$row['sender_id'] === $userId) {
                    continue;
                }
                $picked[$cid] = true;
                $results[] = $row;
                $got++;
                if ($got >= $want) {
                    break;
                }
            }
        }

        if ($got < $want) {
            $combinedExclude = $excludeMap;
            foreach ($picked as $pid => $flag) {
                $combinedExclude[$pid] = true;
            }
            $fallback = $db->fetchRecentEligible($userId, $combinedExclude, $want - $got);
            foreach ($fallback as $row) {
                $results[] = $row;
                $got++;
            }
        }

        return $results;
    }

    private static function getCachedMaxId($db, $cacheDir)
    {
        if ($cacheDir !== '') {
            if (!is_dir($cacheDir)) {
                @mkdir($cacheDir, 0755, true);
            }
            $metaFile = rtrim($cacheDir, '/') . '/maxid.meta';
            if (file_exists($metaFile)) {
                $raw = @file_get_contents($metaFile);
                if ($raw !== false && strlen($raw) >= 12) {
                    $u = unpack('Vmax_id/dts', $raw);
                    if ($u && (microtime(true) - (float)$u['ts']) < 0.2) {
                        return (int)$u['max_id'];
                    }
                }
            }
            $maxId = (int)$db->getMaxId();
            $tmp = $metaFile . '.tmp.' . getmypid() . '.' . mt_rand(1000, 999999);
            if (@file_put_contents($tmp, pack('Vd', $maxId, microtime(true)), LOCK_EX) === 12) {
                @rename($tmp, $metaFile);
            } else {
                @unlink($tmp);
            }
            return $maxId;
        }
        return (int)$db->getMaxId();
    }
}
