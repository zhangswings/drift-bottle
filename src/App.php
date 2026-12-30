<?php

class App
{
    const DISPLAY_COUNT = 10;
    const MAX_CONTENT_CHARS = 120;

    private $config;
    private $db;
    private $binStore;
    private $dedupStore;
    private $schemaMarker;

    private static $sampleContents = array(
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
    );

    public function __construct($config)
    {
        $this->config = $config;
        $this->db = new Database(
            $config->dbDriver,
            $config->dbDsn,
            $config->dbUser,
            $config->dbPass,
            $config->dbPersistent
        );
        $this->binStore = new BinStore($config->cacheDir, $config->syncIntervalMs);
        $this->schemaMarker = rtrim((string)$config->cacheDir, '/') . '/.schema_ready';

        if ($config->dedupMode === 'file') {
            $this->dedupStore = new FileDedupStore($config->cacheDir);
        } elseif ($config->dedupMode === 'db') {
            $this->dedupStore = new DBDedupStore($this->db);
        } elseif ($config->dedupMode === 'redis') {
            $this->dedupStore = new RedisDedupStore($config->redisHost, $config->redisPort);
        } else {
            throw new InvalidArgumentException('Unsupported DEDUP_MODE: ' . $config->dedupMode);
        }
    }

    public static function validateContent($content)
    {
        $content = (string)$content;
        if (function_exists('mb_strlen')) {
            $len = mb_strlen($content, 'UTF-8');
        } else {
            $len = preg_match_all('/./us', $content, $m);
        }
        if ($len === false || $len < 1) {
            return 'content must not be empty';
        }
        if ($len > self::MAX_CONTENT_CHARS) {
            return 'content exceeds 120 characters';
        }
        return null;
    }

    public function dispatch()
    {
        $startTime = microtime(true);
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string)$_SERVER['REQUEST_METHOD']) : 'GET';
        $path = $this->resolvePath();

        try {
            if ($path === '/' || $path === '/bottles' || $path === '/bottles.php') {
                if ($method !== 'GET' && $method !== 'HEAD') {
                    $this->sendText(405, 'method not allowed');
                    return;
                }
                $this->handleBottles($startTime);
                return;
            }
            if ($path === '/api/bottles' || $path === '/send.php') {
                if ($method !== 'POST') {
                    $this->sendText(405, 'method not allowed');
                    return;
                }
                $this->handleCreateBottle();
                return;
            }
            if ($path === '/api/bottles/mock' || $path === '/mock.php') {
                if ($method !== 'POST') {
                    $this->sendText(405, 'method not allowed');
                    return;
                }
                $this->handleMockBottles();
                return;
            }
            if ($path === '/stats' || $path === '/healthz') {
                $this->handleStats();
                return;
            }
            $this->sendText(404, 'not found');
        } catch (Exception $e) {
            $this->sendText(500, 'internal error: ' . $e->getMessage());
        }
    }

    private function resolvePath()
    {
        if (isset($_SERVER['DRIFT_ROUTE']) && $_SERVER['DRIFT_ROUTE'] !== '') {
            return (string)$_SERVER['DRIFT_ROUTE'];
        }
        $uri = isset($_SERVER['REQUEST_URI']) ? (string)$_SERVER['REQUEST_URI'] : '/';
        $qpos = strpos($uri, '?');
        if ($qpos !== false) {
            $uri = substr($uri, 0, $qpos);
        }
        if ($uri === '') {
            return '/';
        }
        return $uri;
    }

    private function ensureSchema()
    {
        if (file_exists($this->schemaMarker)) {
            return;
        }
        $dir = dirname($this->schemaMarker);
        if ($dir !== '' && $dir !== '.' && !is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $this->db->initSchema();
        @file_put_contents($this->schemaMarker, '1', LOCK_EX);
    }

    private function sendStatus($status)
    {
        $code = (int)$status;
        if (function_exists('http_response_code')) {
            http_response_code($code);
            return;
        }
        $reasons = array(
            200 => 'OK',
            201 => 'Created',
            400 => 'Bad Request',
            404 => 'Not Found',
            405 => 'Method Not Allowed',
            500 => 'Internal Server Error',
        );
        $reason = isset($reasons[$code]) ? $reasons[$code] : 'Status';
        header('HTTP/1.1 ' . $code . ' ' . $reason, true, $code);
    }

    private function handleBottles($startTime)
    {
        if (!isset($_GET['userId']) || $_GET['userId'] === '' || !preg_match('/^-?\d+$/', (string)$_GET['userId'])) {
            $this->sendText(400, 'missing or invalid query param: userId');
            return;
        }
        $userId = (int)$_GET['userId'];

        $readMode = $this->config->readMode;
        if ($readMode === 'binfile') {
            if (!file_exists($this->binStore->getBinPath()) || !file_exists($this->schemaMarker)) {
                $this->ensureSchema();
            }
            $this->binStore->syncIfNeeded($this->db);
        } else {
            $this->ensureSchema();
        }

        $binStore = $this->binStore;
        $db = $this->db;
        $cacheDir = $this->config->cacheDir;

        $bottles = $this->dedupStore->sampleAndRecord($userId, function ($excludeMap) use ($readMode, $binStore, $db, $cacheDir, $userId) {
            if ($readMode === 'binfile') {
                return Sampler::sampleFromBinStore($binStore, $db, $userId, $excludeMap, App::DISPLAY_COUNT);
            }
            return Sampler::sampleFromDB($db, $userId, $excludeMap, App::DISPLAY_COUNT, $cacheDir);
        });

        $format = isset($_GET['format']) ? (string)$_GET['format'] : '';
        $elapsedMs = (microtime(true) - $startTime) * 1000.0;

        if ($format === 'json') {
            $out = array();
            foreach ($bottles as $b) {
                $out[] = array(
                    'id' => (int)$b['id'],
                    'senderId' => (int)$b['sender_id'],
                    'sendTime' => (int)$b['send_time'],
                    'content' => (string)$b['content'],
                );
            }
            $body = json_encode($out);
            header('X-Server-Time-Ms: ' . sprintf('%.3f', $elapsedMs));
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Length: ' . strlen($body));
            echo $body;
            return;
        }

        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>漂流瓶</title></head><body><h3>userId='
            . $userId . '</h3><ul>';
        foreach ($bottles as $b) {
            $id = (int)$b['id'];
            $sender = (int)$b['sender_id'];
            $ts = (int)$b['send_time'];
            $content = htmlspecialchars((string)$b['content'], ENT_QUOTES, 'UTF-8');
            $html .= '<li data-id="' . $id . '" data-sender="' . $sender . '" data-time="' . $ts
                . '">sender=' . $sender . ' | time=' . $ts . ' | ' . $content . '</li>';
        }
        $html .= '</ul></body></html>';

        header('X-Server-Time-Ms: ' . sprintf('%.3f', $elapsedMs));
        header('Content-Type: text/html; charset=utf-8');
        header('Content-Length: ' . strlen($html));
        echo $html;
    }

    private function readJsonOrForm()
    {
        $data = array();
        $ct = isset($_SERVER['CONTENT_TYPE']) ? (string)$_SERVER['CONTENT_TYPE'] : '';
        $raw = file_get_contents('php://input');
        if (strpos($ct, 'application/json') !== false || ($raw !== false && $raw !== '' && $raw[0] === '{')) {
            $decoded = json_decode((string)$raw, true);
            if (is_array($decoded)) {
                $data = $decoded;
            }
        }
        foreach ($_POST as $k => $v) {
            if (!isset($data[$k])) {
                $data[$k] = $v;
            }
        }
        foreach ($_GET as $k => $v) {
            if (!isset($data[$k])) {
                $data[$k] = $v;
            }
        }
        return $data;
    }

    private function handleCreateBottle()
    {
        $this->ensureSchema();
        $in = $this->readJsonOrForm();

        if (!isset($in['senderId']) || !preg_match('/^-?\d+$/', (string)$in['senderId'])) {
            $this->sendText(400, 'invalid or missing senderId');
            return;
        }
        $senderId = (int)$in['senderId'];
        $content = isset($in['content']) ? (string)$in['content'] : '';
        $err = self::validateContent($content);
        if ($err !== null) {
            $this->sendText(400, $err);
            return;
        }
        $sendTime = isset($in['sendTime']) && (int)$in['sendTime'] !== 0 ? (int)$in['sendTime'] : time();

        $id = $this->db->insertOne($senderId, $content, $sendTime);
        if ($this->config->readMode === 'binfile') {
            $this->binStore->syncAll($this->db);
        }

        $this->sendJson(201, array(
            'id' => (int)$id,
            'senderId' => $senderId,
            'sendTime' => $sendTime,
            'content' => $content,
        ));
    }

    private function handleMockBottles()
    {
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');

        $this->ensureSchema();
        $in = $this->readJsonOrForm();

        $count = isset($in['count']) ? (int)$in['count'] : 1000;
        $users = isset($in['users']) ? (int)$in['users'] : 10000;
        $spanSeconds = isset($in['spanSeconds']) ? (int)$in['spanSeconds'] : (30 * 86400);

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
        $now = time();
        $baseTime = $now - $spanSeconds;
        $tplCount = count(self::$sampleContents);
        $chunkSize = 50000;
        $inserted = 0;

        $buf = array();
        for ($i = 0; $i < $count; $i++) {
            $ts = $baseTime + (int)(($i * $spanSeconds) / $count);
            $sender = mt_rand(1, $users);
            $tpl = self::$sampleContents[mt_rand(0, $tplCount - 1)];
            $buf[] = array(
                'sender_id' => $sender,
                'send_time' => $ts,
                'content' => '#' . ($i + 1) . ' ' . $tpl,
            );
            if (count($buf) >= $chunkSize || $i === $count - 1) {
                $inserted += $this->db->batchInsert($buf);
                $buf = array();
            }
        }

        $totalLoaded = 0;
        $maxId = 0;
        if ($this->config->readMode === 'binfile') {
            $this->binStore->syncAll($this->db);
            $meta = $this->binStore->getMeta();
            $totalLoaded = (int)$meta['count'];
            $maxId = (int)$meta['max_id'];
        } else {
            $totalLoaded = $this->db->countBottles();
            $maxId = $this->db->getMaxId();
        }

        $elapsedMs = (int)round((microtime(true) - $start) * 1000.0);
        $this->sendJson(200, array(
            'inserted' => $inserted,
            'elapsedMs' => $elapsedMs,
            'totalLoaded' => $totalLoaded,
            'maxID' => $maxId,
        ));
    }

    private function handleStats()
    {
        $this->ensureSchema();
        if ($this->config->readMode === 'binfile') {
            $this->binStore->syncIfNeeded($this->db);
            $meta = $this->binStore->getMeta();
            $totalLoaded = (int)$meta['count'];
            $maxId = (int)$meta['max_id'];
            $binSizeMB = file_exists($this->binStore->getBinPath())
                ? round(filesize($this->binStore->getBinPath()) / (1024 * 1024), 2)
                : 0.0;
        } else {
            $totalLoaded = $this->db->countBottles();
            $maxId = $this->db->getMaxId();
            $binSizeMB = 0.0;
        }

        $this->sendJson(200, array(
            'totalLoaded' => $totalLoaded,
            'maxID' => $maxId,
            'readMode' => $this->config->readMode,
            'dedupMode' => $this->config->dedupMode,
            'dbDriver' => $this->config->dbDriver,
            'binSizeMB' => $binSizeMB,
            'phpVersion' => PHP_VERSION,
            'memoryUsageMB' => round(memory_get_usage(true) / (1024 * 1024), 2),
            'memoryPeakMB' => round(memory_get_peak_usage(true) / (1024 * 1024), 2),
        ));
    }

    private function sendJson($status, $payload)
    {
        $body = json_encode($payload);
        $this->sendStatus($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Length: ' . strlen($body));
        echo $body;
    }

    private function sendText($status, $text)
    {
        $body = (string)$text;
        $this->sendStatus($status);
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Length: ' . strlen($body));
        echo $body;
    }
}
