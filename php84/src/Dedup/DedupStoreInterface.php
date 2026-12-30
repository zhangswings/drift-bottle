<?php

declare(strict_types=1);

namespace DriftBottle\Dedup;

use DriftBottle\Domain\Bottle;

interface DedupStoreInterface
{
    /**
     * @param callable(array<int, true>): list<Bottle> $sampler
     * @return list<Bottle>
     */
    public function sampleAndRecord(int $userId, callable $sampler): array;
}
