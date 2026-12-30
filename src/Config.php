<?php

class Config
{
    public $dbDriver;
    public $dbDsn;
    public $dbUser;
    public $dbPass;
    public $dbPersistent;
    public $readMode;
    public $dedupMode;
    public $cacheDir;
    public $redisHost;
    public $redisPort;
    public $syncIntervalMs;

    public static function fromEnv()
    {
        $cfg = new Config();
        $baseDir = dirname(dirname(__FILE__));

        $cfg->dbDriver = self::envStr('DB_DRIVER', 'sqlite');
        $defaultSqlite = $baseDir . '/data/bottles.db';
        $cfg->dbDsn = self::envStr('DB_DSN', $defaultSqlite);
        $cfg->dbUser = self::envStr('DB_USER', '');
        $cfg->dbPass = self::envStr('DB_PASS', '');
        $cfg->dbPersistent = self::envBool('DB_PERSISTENT', false);
        $cfg->readMode = self::envStr('READ_MODE', 'binfile');
        $cfg->dedupMode = self::envStr('DEDUP_MODE', 'file');
        $cfg->cacheDir = self::envStr('CACHE_DIR', $baseDir . '/data/node1');
        $cfg->redisHost = self::envStr('REDIS_HOST', '127.0.0.1');
        $cfg->redisPort = (int)self::envStr('REDIS_PORT', '6379');
        $cfg->syncIntervalMs = (int)self::envStr('SYNC_INTERVAL_MS', '200');
        if ($cfg->syncIntervalMs < 0) {
            $cfg->syncIntervalMs = 0;
        }
        return $cfg;
    }

    private static function envStr($name, $default)
    {
        $val = getenv($name);
        if ($val === false || $val === '') {
            if (isset($_SERVER[$name]) && $_SERVER[$name] !== '') {
                return (string)$_SERVER[$name];
            }
            return $default;
        }
        return (string)$val;
    }

    private static function envBool($name, $default)
    {
        $val = strtolower(self::envStr($name, $default ? '1' : '0'));
        return ($val === '1' || $val === 'true' || $val === 'yes');
    }
}
