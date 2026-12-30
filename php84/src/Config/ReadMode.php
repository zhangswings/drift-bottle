<?php

declare(strict_types=1);

namespace DriftBottle\Config;

enum ReadMode: string
{
    case BinFile = 'binfile';
    case Database = 'db';
}
