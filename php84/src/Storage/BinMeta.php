<?php

declare(strict_types=1);

namespace DriftBottle\Storage;

final class BinMeta
{
    public float $ageSeconds {
        get => max(0.0, microtime(true) - $this->lastSync);
    }

    public bool $isEmpty {
        get => $this->count <= 0;
    }

    public function __construct(
        public private(set) int $count,
        public private(set) int $maxId,
        public private(set) float $lastSync,
    ) {}
}
