<?php

declare(strict_types=1);

namespace DriftBottle\Config;

final class Config
{
    public float $syncIntervalSec {
        get => $this->syncIntervalMs / 1000.0;
    }

    public string $schemaMarkerPath {
        get => rtrim($this->cacheDir, '/') . '/.schema_ready';
    }

    public function __construct(
        public private(set) DbDriver $dbDriver,
        public private(set) string $dbDsn,
        public private(set) string $dbUser,
        public private(set) string $dbPass,
        public private(set) bool $dbPersistent,
        public private(set) ReadMode $readMode,
        public private(set) DedupMode $dedupMode,
        public private(set) string $cacheDir,
        public private(set) string $redisHost,
        public private(set) int $redisPort,
        public private(set) int $syncIntervalMs,
    ) {
        $this->cacheDir = rtrim($cacheDir, '/');
        if ($this->syncIntervalMs < 0) {
            $this->syncIntervalMs = 0;
        }
    }

    public static function fromEnv(): self
    {
        $baseDir = dirname(__DIR__, 3);
        $defaultSqlite = $baseDir . '/data/bottles.db';

        return new self(
            dbDriver: DbDriver::from(strtolower(self::envStr('DB_DRIVER', 'sqlite'))),
            dbDsn: self::envStr('DB_DSN', $defaultSqlite),
            dbUser: self::envStr('DB_USER', ''),
            dbPass: self::envStr('DB_PASS', ''),
            dbPersistent: self::envBool('DB_PERSISTENT', false),
            readMode: ReadMode::from(strtolower(self::envStr('READ_MODE', 'binfile'))),
            dedupMode: DedupMode::from(strtolower(self::envStr('DEDUP_MODE', 'db'))),
            cacheDir: self::envStr('CACHE_DIR', $baseDir . '/data/node1'),
            redisHost: self::envStr('REDIS_HOST', '127.0.0.1'),
            redisPort: (int) self::envStr('REDIS_PORT', '6379'),
            syncIntervalMs: (int) self::envStr('SYNC_INTERVAL_MS', '200'),
        );
    }

    private static function envStr(string $name, string $default): string
    {
        $val = getenv($name);
        if ($val !== false && $val !== '') {
            return $val;
        }
        $srv = $_SERVER[$name] ?? null;
        if (is_string($srv) && $srv !== '') {
            return $srv;
        }
        return $default;
    }

    private static function envBool(string $name, bool $default): bool
    {
        $val = strtolower(self::envStr($name, $default ? '1' : '0'));
        return match ($val) {
            '1', 'true', 'yes', 'on' => true,
            default => false,
        };
    }
}
