<?php

declare(strict_types=1);

namespace DriftBottle\Domain;

/**
 * Immutable 86-byte rolling 2-batch window (wire-compatible with classic PHP 5 edition):
 *   [0..3]   uint32 BE ver
 *   [4]      uint8     n1
 *   [5]      uint8     n2
 *   [6..45]  10 * uint32 BE prev1
 *   [46..85] 10 * uint32 BE prev2
 */
final readonly class DedupWindow
{
    public const int MAX_BATCH = 10;
    public const int ENCODED_SIZE = 86;

    /**
     * @param list<int> $prev1
     * @param list<int> $prev2
     */
    public function __construct(
        public int $ver,
        public array $prev1,
        public array $prev2,
    ) {}

    public static function empty(): self
    {
        return new self(ver: 0, prev1: [], prev2: []);
    }

    public static function decode(string $raw): self
    {
        if (strlen($raw) < self::ENCODED_SIZE) {
            return self::empty();
        }
        $hdr = unpack('Nver/Cn1/Cn2', substr($raw, 0, 6));
        if (!is_array($hdr)) {
            return self::empty();
        }
        $n1 = min(self::MAX_BATCH, (int) $hdr['n1']);
        $n2 = min(self::MAX_BATCH, (int) $hdr['n2']);

        $p1Raw = unpack('N10', substr($raw, 6, 40));
        $p2Raw = unpack('N10', substr($raw, 46, 40));
        $prev1 = [];
        $prev2 = [];
        if (is_array($p1Raw)) {
            for ($i = 1; $i <= $n1; $i++) {
                $prev1[] = (int) $p1Raw[$i];
            }
        }
        if (is_array($p2Raw)) {
            for ($i = 1; $i <= $n2; $i++) {
                $prev2[] = (int) $p2Raw[$i];
            }
        }
        return new self(ver: (int) $hdr['ver'], prev1: $prev1, prev2: $prev2);
    }

    public function encode(): string
    {
        $n1 = min(self::MAX_BATCH, count($this->prev1));
        $n2 = min(self::MAX_BATCH, count($this->prev2));

        $out = pack('NCC', $this->ver, $n1, $n2);
        for ($i = 0; $i < self::MAX_BATCH; $i++) {
            $out .= pack('N', $i < $n1 ? $this->prev1[$i] : 0);
        }
        for ($i = 0; $i < self::MAX_BATCH; $i++) {
            $out .= pack('N', $i < $n2 ? $this->prev2[$i] : 0);
        }
        return $out;
    }

    /**
     * @return array<int, true>
     */
    public function excludeMap(): array
    {
        $map = [];
        foreach ($this->prev1 as $id) {
            $map[$id] = true;
        }
        foreach ($this->prev2 as $id) {
            $map[$id] = true;
        }
        return $map;
    }

    /**
     * @param list<int> $currentIds
     */
    public function advance(array $currentIds): self
    {
        $nextPrev1 = array_slice(array_values($currentIds), 0, self::MAX_BATCH);
        return new self(
            ver: $this->ver + 1,
            prev1: $nextPrev1,
            prev2: $this->prev1,
        );
    }
}
