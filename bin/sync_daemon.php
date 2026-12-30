<?php

/**
 * Optional CLI background sync daemon for decoupling DB incremental pulls
 * from PHP-FPM request workers in production.
 *
 * Usage:
 *   DB_DRIVER=mysql DB_DSN=... CACHE_DIR=/dev/shm/driftbottle php bin/sync_daemon.php --interval-ms=200
 */

error_reporting(E_ALL);
@set_time_limit(0);

$rootDir = dirname(dirname(__FILE__));
$srcDir = $rootDir . '/src';
require_once $srcDir . '/Config.php';
require_once $srcDir . '/Database.php';
require_once $srcDir . '/BinStore.php';

$intervalMs = 200;
$argcLocal = count($argv);
for ($i = 1; $i < $argcLocal; $i++) {
    $arg = (string)$argv[$i];
    if (strpos($arg, '--interval-ms=') === 0) {
        $intervalMs = (int)substr($arg, strlen('--interval-ms='));
    }
}
if ($intervalMs < 20) {
    $intervalMs = 20;
}

$config = Config::fromEnv();
$db = new Database(
    $config->dbDriver,
    $config->dbDsn,
    $config->dbUser,
    $config->dbPass,
    false
);
$db->initSchema();

$binStore = new BinStore($config->cacheDir, 0);
$running = true;

if (function_exists('pcntl_signal')) {
    if (function_exists('pcntl_async_signals')) {
        pcntl_async_signals(true);
    } else {
        declare(ticks = 1);
    }
    pcntl_signal(SIGTERM, function () use (&$running) {
        $running = false;
    });
    pcntl_signal(SIGINT, function () use (&$running) {
        $running = false;
    });
}

echo '[sync_daemon] started driver=' . $config->dbDriver
    . ' cache=' . $config->cacheDir
    . ' intervalMs=' . $intervalMs . "\n";

while ($running) {
    $t0 = microtime(true);
    try {
        $added = $binStore->syncAll($db);
        if ($added > 0) {
            $meta = $binStore->getMeta();
            echo '[sync_daemon] synced +' . $added
                . ' total=' . $meta['count']
                . ' maxID=' . $meta['max_id']
                . ' costMs=' . sprintf('%.1f', (microtime(true) - $t0) * 1000.0) . "\n";
        }
    } catch (Exception $e) {
        fwrite(STDERR, '[sync_daemon] error: ' . $e->getMessage() . "\n");
    }
    usleep($intervalMs * 1000);
}

echo "[sync_daemon] stopped cleanly\n";
