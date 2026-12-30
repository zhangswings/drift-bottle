<?php

declare(strict_types=1);

namespace DriftBottle\Http;

use DriftBottle\Config\Config;
use DriftBottle\Config\DedupMode;
use DriftBottle\Config\ReadMode;
use DriftBottle\Dedup\DBDedupStore;
use DriftBottle\Dedup\DedupStoreInterface;
use DriftBottle\Dedup\FileDedupStore;
use DriftBottle\Dedup\RedisDedupStore;
use DriftBottle\Domain\Bottle;
use DriftBottle\Sampling\Sampler;
use DriftBottle\Storage\BinStore;
use DriftBottle\Storage\Database;
use Throwable;

final class App
{
    public const int DISPLAY_COUNT = 10;

    /** @var list<string> */
    private const array SAMPLE_CONTENTS = [
        '今天海边的风很轻，希望捡到这个瓶子的你一切顺利。',
        'Hello from across the sea! Wishing you a peaceful day.',
        '刚加完班抬头看到月亮很圆，把这份好运分享给陌生人。',
        'A quiet evening, a warm cup of tea, and a tiny message in a bottle.',
        '如果最近觉得累了，记得好好吃顿饭、早点睡一觉。',
        'Life is short; send more kind words out into the world.',
        '在火车上听着歌写下这句话，不知道它会被谁看到。',
        'Somewhere out there, someone is cheering for you right now.',
        '周末准备去爬山看日出，提前把山顶的风寄给你。',
        'Sometimes a small coincidence can brighten the whole week.',
        '刚读完一本很喜欢的书，合上封面的瞬间有点舍不得。',
        'Keep curiosity alive and stay gentle with yourself.',
        '下雨天最适合听雨声发呆，愿你那边也有好心情。',
        'Sending good vibes from a busy little city corner.',
        '试着学一道新菜竟然成功了，成就感拉满的一天！',
        'May your code run smoothly and your latency stay low.',
    ];

    private readonly Database $db;
    private readonly BinStore $binStore;
    private readonly DedupStoreInterface $dedupStore;
    private readonly Sampler $sampler;

    public function __construct(private readonly Config $config)
    {
        $this->db = new Database(
            driver: $config->dbDriver,
            dsn: $config->dbDsn,
            user: $config->dbUser,
            pass: $config->dbPass,
            persistent: $config->dbPersistent,
        );
        $this->binStore = new BinStore($config->cacheDir, $config->syncIntervalMs);
        $this->sampler = new Sampler();
        $this->dedupStore = match ($config->dedupMode) {
            DedupMode::File => new FileDedupStore($config->cacheDir),
            DedupMode::Database => new DBDedupStore($this->db),
            DedupMode::Redis => new RedisDedupStore($config->redisHost, $config->redisPort),
        };
    }

    public function dispatch(): void
    {
        $startTime = microtime(true);
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $path = $this->resolvePath();

        try {
            match ($path) {
                '/', '/bottles', '/bottles.php' => $this->guardMethod($method, ['GET', 'HEAD'])
                    ? $this->handleBottles($startTime)
                    : $this->sendText(405, 'method not allowed'),
                '/api/bottles', '/send.php' => $this->guardMethod($method, ['POST'])
                    ? $this->handleCreateBottle()
                    : $this->sendText(405, 'method not allowed'),
                '/api/bottles/mock', '/mock.php' => $this->guardMethod($method, ['POST'])
                    ? $this->handleMockBottles()
                    : $this->sendText(405, 'method not allowed'),
                '/stats', '/healthz' => $this->handleStats(),
                default => $this->sendText(404, 'not found'),
            };
        } catch (Throwable $e) {
            $this->sendText(500, 'internal error: ' . $e->getMessage());
        }
    }

    /**
     * @param list<string> $allowed
     */
    private function guardMethod(string $method, array $allowed): bool
    {
        return in_array($method, $allowed, true);
    }

    private function resolvePath(): string
    {
        $override = $_SERVER['DRIFT_ROUTE'] ?? '';
        if (is_string($override) && $override !== '') {
            return $override;
        }
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $qpos = strpos($uri, '?');
        if ($qpos !== false) {
            $uri = substr($uri, 0, $qpos);
        }
        return $uri === '' ? '/' : $uri;
    }

    private function ensureSchema(): void
    {
        $marker = $this->config->schemaMarkerPath;
        if (is_file($marker)) {
            return;
        }
        $dir = dirname($marker);
        if ($dir !== '' && $dir !== '.' && !is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $this->db->initSchema();
        @file_put_contents($marker, '1', LOCK_EX);
    }

    private function handleBottles(float $startTime): void
    {
        $rawUid = (string) ($_GET['userId'] ?? '');
        if ($rawUid === '' || !preg_match('/^-?\d+$/', $rawUid)) {
            $this->sendText(400, 'missing or invalid query param: userId');
            return;
        }
        $userId = (int) $rawUid;

        if ($this->config->readMode === ReadMode::BinFile) {
            if (!is_file($this->binStore->binPath) || !is_file($this->config->schemaMarkerPath)) {
                $this->ensureSchema();
            }
            $this->binStore->syncIfNeeded($this->db);
        } else {
            $this->ensureSchema();
        }

        $bottles = $this->dedupStore->sampleAndRecord(
            $userId,
            fn (array $excludeMap): array => $this->config->readMode === ReadMode::BinFile
                ? $this->sampler->sampleFromBinStore($this->binStore, $this->db, $userId, $excludeMap, self::DISPLAY_COUNT)
                : $this->sampler->sampleFromDB($this->db, $userId, $excludeMap, self::DISPLAY_COUNT, $this->config->cacheDir),
        );

        $elapsedMs = (microtime(true) - $startTime) * 1000.0;
        $format = (string) ($_GET['format'] ?? '');

        if ($format === 'json') {
            $body = json_encode(
                array_map(static fn (Bottle $b): array => $b->toArray(), $bottles),
                JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            );
            header('X-Server-Time-Ms: ' . sprintf('%.3f', $elapsedMs));
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Length: ' . strlen($body));
            echo $body;
            return;
        }

        $html = "<!DOCTYPE html><html><head><meta charset=\"utf-8\"><title>漂流瓶</title></head><body><h3>userId={$userId}</h3><ul>";
        foreach ($bottles as $b) {
            $content = htmlspecialchars($b->content, ENT_QUOTES, 'UTF-8');
            $html .= "<li data-id=\"{$b->id}\" data-sender=\"{$b->senderId}\" data-time=\"{$b->sendTime}\">"
                . "sender={$b->senderId} | time={$b->sendTime} | {$content}</li>";
        }
        $html .= '</ul></body></html>';

        header('X-Server-Time-Ms: ' . sprintf('%.3f', $elapsedMs));
        header('Content-Type: text/html; charset=utf-8');
        header('Content-Length: ' . strlen($html));
        echo $html;
    }

    /**
     * @return array<string, mixed>
     */
    private function readJsonOrForm(): array
    {
        $data = [];
        $ct = (string) ($_SERVER['CONTENT_TYPE'] ?? '');
        $raw = file_get_contents('php://input');
        if (str_contains($ct, 'application/json') || (is_string($raw) && $raw !== '' && $raw[0] === '{')) {
            $decoded = json_decode((string) $raw, true);
            if (is_array($decoded)) {
                $data = $decoded;
            }
        }
        foreach ($_POST as $k => $v) {
            $data[$k] ??= $v;
        }
        foreach ($_GET as $k => $v) {
            $data[$k] ??= $v;
        }
        return $data;
    }

    private function handleCreateBottle(): void
    {
        $this->ensureSchema();
        $in = $this->readJsonOrForm();

        $rawSender = (string) ($in['senderId'] ?? '');
        if ($rawSender === '' || !preg_match('/^-?\d+$/', $rawSender)) {
            $this->sendText(400, 'invalid or missing senderId');
            return;
        }
        $senderId = (int) $rawSender;
        $content = (string) ($in['content'] ?? '');
        $err = Bottle::validateContent($content);
        if ($err !== null) {
            $this->sendText(400, $err);
            return;
        }
        $sendTime = isset($in['sendTime']) && (int) $in['sendTime'] !== 0 ? (int) $in['sendTime'] : time();

        $id = $this->db->insertOne($senderId, $content, $sendTime);
        if ($this->config->readMode === ReadMode::BinFile) {
            $this->binStore->syncAll($this->db);
        }

        $this->sendJson(201, [
            'id' => $id,
            'senderId' => $senderId,
            'sendTime' => $sendTime,
            'content' => $content,
        ]);
    }

    private function handleMockBottles(): void
    {
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');

        $this->ensureSchema();
        $in = $this->readJsonOrForm();

        $count = (int) ($in['count'] ?? 1000);
        $users = (int) ($in['users'] ?? 10000);
        $spanSeconds = (int) ($in['spanSeconds'] ?? (30 * 86400));

        if ($count <= 0) {
            $this->sendText(400, 'count must be > 0');
            return;
        }
        if ($users <= 0) {
            $users = 10000;
        }
        if ($spanSeconds <= 0) {
            $spanSeconds = 30 * 86400;
        }

        $start = microtime(true);
        $baseTime = time() - $spanSeconds;
        $tplCount = count(self::SAMPLE_CONTENTS);
        $chunkSize = 50000;
        $inserted = 0;
        $buf = [];

        for ($i = 0; $i < $count; $i++) {
            $ts = $baseTime + intdiv($i * $spanSeconds, $count);
            $sender = mt_rand(1, $users);
            $tpl = self::SAMPLE_CONTENTS[mt_rand(0, $tplCount - 1)];
            $buf[] = [
                'sender_id' => $sender,
                'send_time' => $ts,
                'content' => '#' . ($i + 1) . ' ' . $tpl,
            ];
            if (count($buf) >= $chunkSize || $i === $count - 1) {
                $inserted += $this->db->batchInsert($buf);
                $buf = [];
            }
        }

        if ($this->config->readMode === ReadMode::BinFile) {
            $this->binStore->syncAll($this->db);
            $meta = $this->binStore->getMeta();
            $totalLoaded = $meta->count;
            $maxId = $meta->maxId;
        } else {
            $totalLoaded = $this->db->countBottles();
            $maxId = $this->db->getMaxId();
        }

        $this->sendJson(200, [
            'inserted' => $inserted,
            'elapsedMs' => (int) round((microtime(true) - $start) * 1000.0),
            'totalLoaded' => $totalLoaded,
            'maxID' => $maxId,
        ]);
    }

    private function handleStats(): void
    {
        $this->ensureSchema();
        if ($this->config->readMode === ReadMode::BinFile) {
            $this->binStore->syncIfNeeded($this->db);
            $meta = $this->binStore->getMeta();
            $totalLoaded = $meta->count;
            $maxId = $meta->maxId;
            $binSizeMB = is_file($this->binStore->binPath)
                ? round(filesize($this->binStore->binPath) / (1024 * 1024), 2)
                : 0.0;
        } else {
            $totalLoaded = $this->db->countBottles();
            $maxId = $this->db->getMaxId();
            $binSizeMB = 0.0;
        }

        $jitEnabled = false;
        if (function_exists('opcache_get_status')) {
            $status = @opcache_get_status(false);
            $jitEnabled = is_array($status) && !empty($status['jit']['enabled']) && !empty($status['jit']['on']);
        }

        $this->sendJson(200, [
            'edition' => 'php84',
            'totalLoaded' => $totalLoaded,
            'maxID' => $maxId,
            'readMode' => $this->config->readMode->value,
            'dedupMode' => $this->config->dedupMode->value,
            'dbDriver' => $this->config->dbDriver->value,
            'pdoClass' => $this->db->nativeClass(),
            'binSizeMB' => $binSizeMB,
            'phpVersion' => PHP_VERSION,
            'opcacheJitEnabled' => $jitEnabled,
            'memoryUsageMB' => round(memory_get_usage(true) / (1024 * 1024), 2),
            'memoryPeakMB' => round(memory_get_peak_usage(true) / (1024 * 1024), 2),
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function sendJson(int $status, array $payload): void
    {
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Length: ' . strlen($body));
        echo $body;
    }

    private function sendText(int $status, string $text): void
    {
        http_response_code($status);
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Length: ' . strlen($text));
        echo $text;
    }
}
