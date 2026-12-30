<?php

declare(strict_types=1);

namespace DriftBottle\Dedup;

use DriftBottle\Domain\Bottle;
use DriftBottle\Domain\DedupWindow;
use RuntimeException;

/**
 * Pure PHP 8.4 TCP RESP client (zero phpredis extension needed) using SCRIPT LOAD + EVALSHA.
 */
final class RedisDedupStore implements DedupStoreInterface
{
    private const int TTL_SECONDS = 86400;
    private const int MAX_RETRIES = 8;
    private const string CAS_SCRIPT = <<<'LUA'
local cur = redis.call('GET', KEYS[1])
local curVer = 0
if cur and #cur >= 4 then
  local b1, b2, b3, b4 = string.byte(cur, 1, 4)
  curVer = ((b1 * 256 + b2) * 256 + b3) * 256 + b4
end
if curVer ~= tonumber(ARGV[1]) then return 0 end
redis.call('SET', KEYS[1], ARGV[2], 'EX', tonumber(ARGV[3]))
return 1
LUA;

    /** @var resource|null */
    private $sock = null;
    private ?string $scriptSha = null;

    public function __construct(
        private readonly string $host = '127.0.0.1',
        private readonly int $port = 6379,
    ) {}

    /**
     * @param callable(array<int, true>): list<Bottle> $sampler
     * @return list<Bottle>
     */
    public function sampleAndRecord(int $userId, callable $sampler): array
    {
        $key = 'b:seen:' . $userId;

        for ($attempt = 0; $attempt < self::MAX_RETRIES; $attempt++) {
            $raw = $this->command(['GET', $key]);
            $state = (is_string($raw) && strlen($raw) >= DedupWindow::ENCODED_SIZE)
                ? DedupWindow::decode($raw)
                : DedupWindow::empty();

            $bottles = $sampler($state->excludeMap());
            if ($bottles === []) {
                return [];
            }

            $ids = array_map(static fn (Bottle $b): int => $b->id, $bottles);
            $next = $state->advance($ids);
            $res = $this->evalCas($key, $state->ver, $next->encode());
            if ((int) $res === 1) {
                return $bottles;
            }
        }

        throw new RuntimeException("Redis dedup CAS conflict after max retries for userId={$userId}");
    }

    private function evalCas(string $key, int $expectedVer, string $encoded): mixed
    {
        $this->scriptSha ??= (string) $this->command(['SCRIPT', 'LOAD', self::CAS_SCRIPT]);
        try {
            return $this->command([
                'EVALSHA',
                $this->scriptSha,
                '1',
                $key,
                (string) $expectedVer,
                $encoded,
                (string) self::TTL_SECONDS,
            ]);
        } catch (RuntimeException $e) {
            if (str_contains($e->getMessage(), 'NOSCRIPT')) {
                $this->scriptSha = (string) $this->command(['SCRIPT', 'LOAD', self::CAS_SCRIPT]);
                return $this->command([
                    'EVALSHA',
                    $this->scriptSha,
                    '1',
                    $key,
                    (string) $expectedVer,
                    $encoded,
                    (string) self::TTL_SECONDS,
                ]);
            }
            throw $e;
        }
    }

    private function connect(): void
    {
        if (is_resource($this->sock) && !feof($this->sock)) {
            return;
        }
        $errno = 0;
        $errstr = '';
        $sock = @stream_socket_client(
            "tcp://{$this->host}:{$this->port}",
            $errno,
            $errstr,
            2.0,
            STREAM_CLIENT_CONNECT | STREAM_CLIENT_PERSISTENT,
        );
        if ($sock === false) {
            throw new RuntimeException("Redis connect failed: {$errstr} ({$errno})");
        }
        stream_set_timeout($sock, 2);
        $this->sock = $sock;
    }

    /**
     * @param list<string> $args
     */
    private function command(array $args): mixed
    {
        $this->connect();
        $payload = '*' . count($args) . "\r\n";
        foreach ($args as $arg) {
            $payload .= '$' . strlen($arg) . "\r\n" . $arg . "\r\n";
        }
        $len = strlen($payload);
        $written = 0;
        while ($written < $len) {
            $n = @fwrite($this->sock, substr($payload, $written));
            if ($n === false || $n === 0) {
                $this->sock = null;
                throw new RuntimeException('Redis write failed');
            }
            $written += $n;
        }
        return $this->readResp();
    }

    private function readResp(): mixed
    {
        $line = fgets($this->sock);
        if ($line === false) {
            $this->sock = null;
            throw new RuntimeException('Redis read failed');
        }
        $prefix = $line[0];
        $trimmed = rtrim(substr($line, 1), "\r\n");

        return match ($prefix) {
            '+' => $trimmed,
            ':' => (int) $trimmed,
            '-' => throw new RuntimeException('Redis error: ' . $trimmed),
            '$' => $this->readBulk((int) $trimmed),
            '*' => $this->readArray((int) $trimmed),
            default => throw new RuntimeException('Unexpected Redis RESP prefix: ' . $prefix),
        };
    }

    private function readBulk(int $size): ?string
    {
        if ($size < 0) {
            return null;
        }
        $data = '';
        $need = $size + 2;
        while (strlen($data) < $need) {
            $chunk = fread($this->sock, $need - strlen($data));
            if ($chunk === false || $chunk === '') {
                $this->sock = null;
                throw new RuntimeException('Redis truncated bulk reply');
            }
            $data .= $chunk;
        }
        return substr($data, 0, $size);
    }

    /**
     * @return list<mixed>|null
     */
    private function readArray(int $count): ?array
    {
        if ($count < 0) {
            return null;
        }
        $arr = [];
        for ($i = 0; $i < $count; $i++) {
            $arr[] = $this->readResp();
        }
        return $arr;
    }
}
