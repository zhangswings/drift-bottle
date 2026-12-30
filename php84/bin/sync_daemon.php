<?php

declare(strict_types=1);

/**
 * Optional PHP 8.4 CLI background sync daemon for decoupling DB incremental pulls
 * from PHP-FPM workers in production.
 *
 * Usage:
 *   DB_DRIVER=mysql DB_DSN=... CACHE_DIR=/dev/shm/driftbottle php php84/bin/sync_daemon.php --interval-ms=200
 */

error_reporting(E_ALL);
@set_time_limit(0);

require_once dirname(__DIR__) . '/src/Autoload.php';

use DriftBottle\Config\Config;
use DriftBottle\Storage\BinStore;
use DriftBottle\Storage\Database;

$intervalMs = 200;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--interval-ms=')) {
        $intervalMs = (int) substr($arg, strlen('--interval-ms='));
    }
}
$intervalMs = max(20, $intervalMs);

$config = Config::fromEnv();
$db = new Database(
    driver: $config->dbDriver,
    dsn: $config->dbDsn,
    user: $config->dbUser,
    pass: $config->dbPass,
    persistent: false,
);
$db->initSchema();

$binStore = new BinStore($config->cacheDir, 0);
$running = true;

if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, static function () use (&$running): void {
        $running = false;
    });
    pcntl_signal(SIGINT, static function () use (&$running): void {
        $running = false;
    });
}

echo "[sync_daemon:php84] started driver={$config->dbDriver->value} cache={$config->cacheDir} intervalMs={$intervalMs}\n";

while ($running) {
    $t0 = microtime(true);
    try {
        $added = $binStore->syncAll($db);
        if ($added > 0) {
            $meta = $binStore->getMeta();
            $costMs = sprintf('%.1f', (microtime(true) - $t0) * 1000.0);
            echo "[sync_daemon:php84] synced +{$added} total={$meta->count} maxID={$meta->maxId} costMs={$costMs}\n";
        }
    } catch (Throwable $e) {
        fwrite(STDERR, "[sync_daemon:php84] error: {$e->getMessage()}\n");
    }
    usleep($intervalMs * 1000);
}

echo "[sync_daemon:php84] stopped cleanly\n";
