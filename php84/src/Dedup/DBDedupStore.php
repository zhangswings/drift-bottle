<?php

declare(strict_types=1);

namespace DriftBottle\Dedup;

use DriftBottle\Domain\Bottle;
use DriftBottle\Domain\DedupWindow;
use DriftBottle\Storage\Database;
use RuntimeException;

final class DBDedupStore implements DedupStoreInterface
{
    public function __construct(
        private readonly Database $db,
        private readonly int $maxRetries = 12,
    ) {}

    /**
     * @param callable(array<int, true>): list<Bottle> $sampler
     * @return list<Bottle>
     */
    public function sampleAndRecord(int $userId, callable $sampler): array
    {
        for ($attempt = 0; $attempt < $this->maxRetries; $attempt++) {
            $row = $this->db->getUserRecent($userId);
            if ($row !== null) {
                $decoded = DedupWindow::decode($row['data']);
                $state = new DedupWindow(
                    ver: $row['ver'],
                    prev1: $decoded->prev1,
                    prev2: $decoded->prev2,
                );
            } else {
                $state = DedupWindow::empty();
            }

            $bottles = $sampler($state->excludeMap());
            if ($bottles === []) {
                return [];
            }

            $ids = array_map(static fn (Bottle $b): int => $b->id, $bottles);
            $next = $state->advance($ids);
            if ($this->db->casUserRecent($userId, $state->ver, $next->ver, $next->encode())) {
                return $bottles;
            }
            usleep(random_int(300, 2000));
        }

        throw new RuntimeException("DB dedup CAS conflict after max retries for userId={$userId}");
    }
}
