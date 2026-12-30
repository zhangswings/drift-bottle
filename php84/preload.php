<?php

declare(strict_types=1);

/**
 * OPcache preload script for PHP 8.4 PHP-FPM production deployments.
 * Compiles files in strict dependency order so workers start hot with zero stat/compile overhead.
 */

$src = __DIR__ . '/src';

$files = [
    $src . '/Autoload.php',
    $src . '/Config/DbDriver.php',
    $src . '/Config/ReadMode.php',
    $src . '/Config/DedupMode.php',
    $src . '/Config/Config.php',
    $src . '/Domain/Bottle.php',
    $src . '/Domain/DedupWindow.php',
    $src . '/Storage/BinMeta.php',
    $src . '/Storage/Database.php',
    $src . '/Storage/BinStore.php',
    $src . '/Sampling/Sampler.php',
    $src . '/Dedup/DedupStoreInterface.php',
    $src . '/Dedup/FileDedupStore.php',
    $src . '/Dedup/DBDedupStore.php',
    $src . '/Dedup/RedisDedupStore.php',
    $src . '/Http/App.php',
];

foreach ($files as $file) {
    if (is_file($file)) {
        opcache_compile_file($file);
    }
}
