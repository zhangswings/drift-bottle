<?php

class DedupWindow
{
    const MAX_BATCH = 10;
    const ENCODED_SIZE = 86; // 4B ver + 1B n1 + 1B n2 + 40B prev1 + 40B prev2

    public static function emptyState()
    {
        return array(
            'ver' => 0,
            'prev1' => array(),
            'prev2' => array(),
        );
    }

    public static function decode($raw)
    {
        $raw = (string)$raw;
        if (strlen($raw) < self::ENCODED_SIZE) {
            return self::emptyState();
        }
        $hdr = unpack('Nver/Cn1/Cn2', substr($raw, 0, 6));
        if (!$hdr) {
            return self::emptyState();
        }
        $n1 = (int)$hdr['n1'];
        $n2 = (int)$hdr['n2'];
        if ($n1 > self::MAX_BATCH) {
            $n1 = self::MAX_BATCH;
        }
        if ($n2 > self::MAX_BATCH) {
            $n2 = self::MAX_BATCH;
        }

        $prev1 = array();
        $p1 = unpack('N10', substr($raw, 6, 40));
        for ($i = 1; $i <= $n1; $i++) {
            $prev1[] = (int)$p1[$i];
        }

        $prev2 = array();
        $p2 = unpack('N10', substr($raw, 46, 40));
        for ($i = 1; $i <= $n2; $i++) {
            $prev2[] = (int)$p2[$i];
        }

        return array(
            'ver' => (int)$hdr['ver'],
            'prev1' => $prev1,
            'prev2' => $prev2,
        );
    }

    public static function encode($state)
    {
        $prev1 = isset($state['prev1']) ? array_values($state['prev1']) : array();
        $prev2 = isset($state['prev2']) ? array_values($state['prev2']) : array();
        $n1 = count($prev1);
        $n2 = count($prev2);
        if ($n1 > self::MAX_BATCH) {
            $n1 = self::MAX_BATCH;
        }
        if ($n2 > self::MAX_BATCH) {
            $n2 = self::MAX_BATCH;
        }

        $out = pack('NCC', (int)$state['ver'], $n1, $n2);
        for ($i = 0; $i < self::MAX_BATCH; $i++) {
            $out .= pack('N', $i < $n1 ? (int)$prev1[$i] : 0);
        }
        for ($i = 0; $i < self::MAX_BATCH; $i++) {
            $out .= pack('N', $i < $n2 ? (int)$prev2[$i] : 0);
        }
        return $out;
    }

    public static function getExcludeMap($state)
    {
        $map = array();
        if (isset($state['prev1'])) {
            foreach ($state['prev1'] as $id) {
                $map[(int)$id] = true;
            }
        }
        if (isset($state['prev2'])) {
            foreach ($state['prev2'] as $id) {
                $map[(int)$id] = true;
            }
        }
        return $map;
    }

    public static function advance($state, $currentIds)
    {
        $nextPrev1 = array();
        $count = count($currentIds);
        if ($count > self::MAX_BATCH) {
            $count = self::MAX_BATCH;
        }
        for ($i = 0; $i < $count; $i++) {
            $nextPrev1[] = (int)$currentIds[$i];
        }
        return array(
            'ver' => ((int)$state['ver']) + 1,
            'prev1' => $nextPrev1,
            'prev2' => isset($state['prev1']) ? array_values($state['prev1']) : array(),
        );
    }
}
