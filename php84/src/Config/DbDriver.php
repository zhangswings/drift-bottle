<?php

declare(strict_types=1);

namespace DriftBottle\Config;

enum DbDriver: string
{
    case Sqlite = 'sqlite';
    case Mysql = 'mysql';
}
