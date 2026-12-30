<?php

interface DedupStoreInterface
{
    public function sampleAndRecord($userId, $samplerCallback);
}

/**
 * Champion mode for sticky routing (Nginx: hash $arg_userId consistent).
 * 256 sharded subdirectories holding 86-byte rolling window files guarded by flock(LOCK_EX).
 */
class FileDedupStore implements DedupStoreInterface
{
    private $seenDir;

    public function __construct($cacheDir)
    {
        $this->seenDir = rtrim((string)$cacheDir, '/') . '/seen';
        if (!is_dir($this->seenDir)) {
            @mkdir($this->seenDir, 0755, true);
        }
    }

    public function sampleAndRecord($userId, $samplerCallback)
    {
        $userId = (int)$userId;
        $shard = sprintf('%02x', crc32((string)$userId) & 0xff);
        $dir = $this->seenDir . '/' . $shard;
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $path = $dir . '/' . $userId . '.bin';

        $fp = fopen($path, 'c+b');
        if (!$fp) {
            throw new RuntimeException('Cannot open dedup file: ' . $path);
        }
        if (!flock($fp, LOCK_EX)) {
            fclose($fp);
            throw new RuntimeException('Cannot lock dedup file: ' . $path);
        }

        try {
            $raw = fread($fp, DedupWindow::ENCODED_SIZE);
            $state = ($raw !== false && strlen($raw) >= DedupWindow::ENCODED_SIZE)
                ? DedupWindow::decode($raw)
                : DedupWindow::emptyState();
            $excludeMap = DedupWindow::getExcludeMap($state);

            $bottles = call_user_func($samplerCallback, $excludeMap);
            $ids = array();
            foreach ($bottles as $b) {
                $ids[] = (int)$b['id'];
            }
            if (!empty($ids)) {
                $next = DedupWindow::advance($state, $ids);
                $encoded = DedupWindow::encode($next);
                rewind($fp);
                fwrite($fp, $encoded);
                fflush($fp);
            }
        } catch (Exception $e) {
            flock($fp, LOCK_UN);
            fclose($fp);
            throw $e;
        }

        flock($fp, LOCK_UN);
        fclose($fp);
        return $bottles;
    }
}

/**
 * Strict zero-Redis stateless distributed mode backed by single SQL database user_recent table.
 */
class DBDedupStore implements DedupStoreInterface
{
    private $db;
    private $maxRetries;

    public function __construct($db, $maxRetries = 12)
    {
        $this->db = $db;
        $this->maxRetries = (int)$maxRetries;
    }

    public function sampleAndRecord($userId, $samplerCallback)
    {
        $userId = (int)$userId;
        for ($attempt = 0; $attempt < $this->maxRetries; $attempt++) {
            $row = $this->db->getUserRecent($userId);
            if ($row !== null) {
                $state = DedupWindow::decode($row['data']);
                $state['ver'] = (int)$row['ver'];
            } else {
                $state = DedupWindow::emptyState();
            }
            $excludeMap = DedupWindow::getExcludeMap($state);

            $bottles = call_user_func($samplerCallback, $excludeMap);
            $ids = array();
            foreach ($bottles as $b) {
                $ids[] = (int)$b['id'];
            }
            if (empty($ids)) {
                return $bottles;
            }

            $next = DedupWindow::advance($state, $ids);
            $encoded = DedupWindow::encode($next);
            if ($this->db->casUserRecent($userId, (int)$state['ver'], (int)$next['ver'], $encoded)) {
                return $bottles;
            }
            usleep(mt_rand(300, 2000));
        }
        throw new RuntimeException('DB dedup CAS conflict after max retries for userId=' . $userId);
    }
}

/**
 * Pure PHP 5 Redis RESP client (zero phpredis extension needed) using Lua CAS.
 */
class RedisDedupStore implements DedupStoreInterface
{
    const TTL_SECONDS = 86400;
    const MAX_RETRIES = 8;
    const CAS_SCRIPT = "local cur = redis.call('GET', KEYS[1])\nlocal curVer = 0\nif cur and #cur >= 4 then\nlocal b1, b2, b3, b4 = string.byte(cur, 1, 4)\ncurVer = ((b1 * 256 + b2) * 256 + b3) * 256 + b4\nend\nif curVer ~= tonumber(ARGV[1]) then return 0 end\nredis.call('SET', KEYS[1], ARGV[2], 'EX', tonumber(ARGV[3]))\nreturn 1";

    private $host;
    private $port;
    private $sock = null;

    public function __construct($host = '127.0.0.1', $port = 6379)
    {
        $this->host = (string)$host;
        $this->port = (int)$port;
    }

    public function sampleAndRecord($userId, $samplerCallback)
    {
        $userId = (int)$userId;
        $key = 'b:seen:' . $userId;

        for ($attempt = 0; $attempt < self::MAX_RETRIES; $attempt++) {
            $raw = $this->command(array('GET', $key));
            $state = ($raw !== null && strlen($raw) >= DedupWindow::ENCODED_SIZE)
                ? DedupWindow::decode($raw)
                : DedupWindow::emptyState();
            $excludeMap = DedupWindow::getExcludeMap($state);

            $bottles = call_user_func($samplerCallback, $excludeMap);
            $ids = array();
            foreach ($bottles as $b) {
                $ids[] = (int)$b['id'];
            }
            if (empty($ids)) {
                return $bottles;
            }

            $next = DedupWindow::advance($state, $ids);
            $encoded = DedupWindow::encode($next);
            $res = $this->command(array(
                'EVAL',
                self::CAS_SCRIPT,
                '1',
                $key,
                (string)((int)$state['ver']),
                $encoded,
                (string)self::TTL_SECONDS,
            ));
            if ((int)$res === 1) {
                return $bottles;
            }
        }
        throw new RuntimeException('Redis dedup CAS conflict after max retries for userId=' . $userId);
    }

    private function connect()
    {
        if (is_resource($this->sock) && !feof($this->sock)) {
            return;
        }
        $errno = 0;
        $errstr = '';
        $sock = @stream_socket_client(
            'tcp://' . $this->host . ':' . $this->port,
            $errno,
            $errstr,
            2.0,
            STREAM_CLIENT_CONNECT | STREAM_CLIENT_PERSISTENT
        );
        if (!$sock) {
            throw new RuntimeException('Redis connect failed: ' . $errstr . ' (' . $errno . ')');
        }
        stream_set_timeout($sock, 2);
        $this->sock = $sock;
    }

    private function command($args)
    {
        $this->connect();
        $payload = '*' . count($args) . "\r\n";
        foreach ($args as $arg) {
            $s = (string)$arg;
            $payload .= '$' . strlen($s) . "\r\n" . $s . "\r\n";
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

    private function readResp()
    {
        $line = fgets($this->sock);
        if ($line === false) {
            $this->sock = null;
            throw new RuntimeException('Redis read failed');
        }
        $prefix = $line[0];
        $rest = substr($line, 1);
        $trimmed = rtrim($rest, "\r\n");

        if ($prefix === '+') {
            return $trimmed;
        }
        if ($prefix === ':') {
            return (int)$trimmed;
        }
        if ($prefix === '-') {
            throw new RuntimeException('Redis error: ' . $trimmed);
        }
        if ($prefix === '$') {
            $size = (int)$trimmed;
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
        if ($prefix === '*') {
            $count = (int)$trimmed;
            if ($count < 0) {
                return null;
            }
            $arr = array();
            for ($i = 0; $i < $count; $i++) {
                $arr[] = $this->readResp();
            }
            return $arr;
        }
        throw new RuntimeException('Unexpected Redis RESP prefix: ' . $prefix);
    }
}
