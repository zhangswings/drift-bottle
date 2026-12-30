<?php

declare(strict_types=1);

namespace DriftBottle\Config;

enum DedupMode: string
{
    case File = 'file';
    case Database = 'db';
    case Redis = 'redis';
}
