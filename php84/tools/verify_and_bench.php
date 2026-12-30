<?php

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');

require_once dirname(__DIR__) . '/src/Autoload.php';

use DriftBottle\Config\Config;
use DriftBottle\Config\DbDriver;
use DriftBottle\Config\DedupMode;
use DriftBottle\Config\ReadMode;
use DriftBottle\Dedup\DBDedupStore;
use DriftBottle\Dedup\FileDedupStore;
use DriftBottle\Domain\Bottle;
use DriftBottle\Domain\DedupWindow;
use DriftBottle\Sampling\Sampler;
use DriftBottle\Storage\BinMeta;
use DriftBottle\Storage\BinStore;
use DriftBottle\Storage\Database;

$opts = parseCliArgs($argv);
$mode = $opts['mode'] ?? 'unit';

match ($mode) {
    'unit' => runUnitTests(),
    'verify' => runVerify($opts),
    'bench' => runHttpBench($opts),
    'fcgi-bench' => runFcgiBench($opts),
    default => failAndExit('Unsupported --mode: ' . $mode),
};

/**
 * @param list<string> $argv
 * @return array<string, string>
 */
function parseCliArgs(array $argv): array
{
    $out = [];
    foreach (array_slice($argv, 1) as $arg) {
        if (str_starts_with($arg, '--')) {
            $eq = strpos($arg, '=');
            if ($eq !== false) {
                $out[substr($arg, 2, $eq - 2)] = substr($arg, $eq + 1);
            } else {
                $out[substr($arg, 2)] = '1';
            }
        }
    }
    return $out;
}

function failAndExit(string $msg): never
{
    fwrite(STDERR, 'FAIL: ' . $msg . "\n");
    exit(1);
}

function assertTrue(bool $cond, string $msg): void
{
    if (!$cond) {
        failAndExit($msg);
    }
}

function rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = scandir($dir);
    if (!is_array($items)) {
        return;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . '/' . $item;
        is_dir($path) ? rrmdir($path) : @unlink($path);
    }
    @rmdir($dir);
}

function runUnitTests(): void
{
    echo '=== PHP 8.4 MODERN UNIT TESTS (PHP ' . PHP_VERSION . ") ===\n";

    // 1. UTF-8 120-char validation
    assertTrue(Bottle::validateContent('') !== null, 'empty content should fail');
    $zh120 = str_repeat('海', 120);
    $zh121 = str_repeat('海', 121);
    $emoji120 = str_repeat("\xF0\x9F\x90\xB3", 120); // 480 bytes
    assertTrue(Bottle::validateContent($zh120) === null, '120 Chinese chars should pass');
    assertTrue(Bottle::validateContent($zh121) !== null, '121 Chinese chars should fail');
    assertTrue(Bottle::validateContent($emoji120) === null, '120 emojis (480 bytes) should pass');
    echo "  [1] UTF-8 120-char validation: PASS\n";

    // 2. DedupWindow 86B codec + rolling window
    $st = DedupWindow::empty()
        ->advance([1, 2, 3, 4, 5, 6, 7, 8, 9, 10])
        ->advance([11, 12, 13, 14, 15, 16, 17, 18, 19, 20]);
    $raw = $st->encode();
    assertTrue(strlen($raw) === 86, 'encoded DedupWindow must be 86 bytes');
    $dec = DedupWindow::decode($raw);
    assertTrue($dec->ver === 2, 'decoded ver should be 2');
    $ex = $dec->excludeMap();
    assertTrue(count($ex) === 20, 'exclude map must have 20 IDs');
    $st3 = $dec->advance([21, 22, 23, 24, 25, 26, 27, 28, 29, 30]);
    $ex3 = $st3->excludeMap();
    assertTrue(!isset($ex3[1]) && isset($ex3[11]) && isset($ex3[21]), 'rolling window should drop batch 1 and keep 2 & 3');
    echo "  [2] DedupWindow 86B codec & wire compat: PASS\n";

    // 3. Sampler (Xoshiro256StarStar) monotonicity
    $sampler = new Sampler();
    $hits = [0, 0, 0];
    $samples = 40000;
    for ($i = 0; $i < $samples; $i++) {
        $age = 99999 - $sampler->sampleRank(100000);
        if ($age < 1000) {
            $hits[0]++;
        } elseif ($age < 10000) {
            $hits[1]++;
        } else {
            $hits[2]++;
        }
    }
    $p0 = $hits[0] / ($samples * 1000.0);
    $p1 = $hits[1] / ($samples * 9000.0);
    $p2 = $hits[2] / ($samples * 90000.0);
    assertTrue($p0 > $p1 && $p1 > $p2, 'N=100k recency probability must strictly decrease');
    $smallOld = 0;
    $smallNew = 0;
    for ($i = 0; $i < 20000; $i++) {
        $sampler->sampleRank(1000) < 500 ? $smallOld++ : $smallNew++;
    }
    assertTrue($smallNew > $smallOld * 3, 'N=1k newest half should dominate oldest half');
    echo sprintf("  [3] Xoshiro256** Sampler monotonicity (N=100k: %.2e > %.2e > %.2e, N=1k=%.1fx): PASS\n",
        $p0, $p1, $p2, $smallNew / max(1, $smallOld));

    // 4. Temp SQLite integration
    $tmpDir = sys_get_temp_dir() . '/drift_php84_unit_' . getmypid() . '_' . random_int(1000, 99999);
    @mkdir($tmpDir, 0755, true);
    try {
        $db = new Database(DbDriver::Sqlite, $tmpDir . '/single.db');
        assertTrue($db->nativeClass() === 'Pdo\\Sqlite', 'expected Pdo\\Sqlite from PDO::connect, got ' . $db->nativeClass());
        $db->initSchema();

        $bs1 = new BinStore($tmpDir . '/node1', 0);
        $bs1->syncAll($db);
        assertTrue($bs1->getMeta()->isEmpty, 'empty BinMeta property hook should be true');
        assertTrue($sampler->sampleFromBinStore($bs1, $db, 1, [], 10) === [], 'empty DB should return 0 bottles');

        $now = time();
        $batch = [];
        for ($i = 0; $i < 990; $i++) {
            $batch[] = ['sender_id' => 1, 'send_time' => $now - 1000 + $i, 'content' => 'self-' . $i];
        }
        for ($i = 0; $i < 10; $i++) {
            $batch[] = [
                'sender_id' => 2 + $i,
                'send_time' => $now - 10 + $i,
                'content' => $i === 0 ? $emoji120 : ('other-' . $i),
            ];
        }
        $db->batchInsert($batch);
        assertTrue($bs1->syncAll($db) === 1000, 'expected 1000 synced bottles');

        $t0 = microtime(true);
        $skewed = $sampler->sampleFromBinStore($bs1, $db, 1, [], 10);
        $skewMs = (microtime(true) - $t0) * 1000.0;
        assertTrue(count($skewed) === 10, '99% self dataset should still find all 10 other bottles');
        assertTrue($skewMs < 50.0, '99% self sampling exceeded 50ms: ' . $skewMs);
        $foundEmoji = false;
        foreach ($skewed as $b) {
            assertTrue($b->senderId !== 1, 'self bottle returned in skewed dataset');
            if ($b->content === $emoji120) {
                $foundEmoji = true;
            }
        }
        assertTrue($foundEmoji, '480-byte emoji fallback from DB failed');
        echo sprintf("  [4] Edge cases (empty, 99%% self in %.2fms, 480B emoji DB fallback): PASS\n", $skewMs);

        // 5. <30 eligible [10,10,5,10] + fixed-slot FileDedupStore (<=256 files, userId=0 support)
        $db2 = new Database(DbDriver::Sqlite, $tmpDir . '/small.db');
        $db2->initSchema();
        $smallRows = [];
        for ($i = 0; $i < 25; $i++) {
            $smallRows[] = ['sender_id' => 100 + $i, 'send_time' => $now + $i, 'content' => 's-' . $i];
        }
        $db2->batchInsert($smallRows);
        $bsSmall = new BinStore($tmpDir . '/small_node', 0);
        $bsSmall->syncAll($db2);

        $fileDedup = new FileDedupStore($tmpDir . '/small_node');
        $dbDedup = new DBDedupStore($db2);
        foreach (['DBDedupStore' => [50, $dbDedup], 'FileDedupStore(user0)' => [0, $fileDedup], 'FileDedupStore(user51)' => [51, $fileDedup]] as $name => [$uid, $store]) {
            $prev1 = [];
            $prev2 = [];
            $counts = [];
            for ($r = 0; $r < 4; $r++) {
                $res = $store->sampleAndRecord($uid, fn (array $ex): array => $sampler->sampleFromBinStore($bsSmall, $db2, $uid, $ex, 10));
                $cur = [];
                foreach ($res as $b) {
                    assertTrue(!isset($cur[$b->id]), "{$name} page dup");
                    assertTrue(!isset($prev1[$b->id]), "{$name} prev1 dup");
                    assertTrue(!isset($prev2[$b->id]), "{$name} prev2 dup");
                    $cur[$b->id] = true;
                }
                $counts[] = count($res);
                $prev2 = $prev1;
                $prev1 = $cur;
            }
            assertTrue($counts === [10, 10, 5, 10], "{$name} expected [10,10,5,10], got " . json_encode($counts));
        }

        // Write 1,000 distinct users into FileDedupStore and verify shard count <= 256
        $manyDir = $tmpDir . '/many_shards';
        $manyStore = new FileDedupStore($manyDir);
        for ($u = 1; $u <= 1000; $u++) {
            $manyStore->sampleAndRecord($u, fn (array $ex): array => $sampler->sampleFromBinStore($bsSmall, $db2, $u, $ex, 10));
        }
        $shardFiles = glob($manyDir . '/seen/shard_*.bin') ?: [];
        assertTrue(count($shardFiles) > 0 && count($shardFiles) <= 256, 'expected <=256 shard files, got ' . count($shardFiles));

        // Cross-node sync check
        $bsNode2 = new BinStore($tmpDir . '/node2', 0);
        $bsNode2->syncAll($db);
        assertTrue($bsNode2->getCount() === 1000, 'node2 initial sync should load 1000');
        $newId = $db->insertOne(888, 'cross-node-php84', $now + 500);
        assertTrue($bsNode2->syncAll($db) === 1 && $bsNode2->getCount() === 1001, 'node2 incremental sync failed');
        $last = $bsNode2->readAt(1000);
        assertTrue($last !== null && $last->id === $newId && $last->content === 'cross-node-php84', 'node2 read mismatch');
        echo sprintf("  [5] <30 eligible [10,10,5,10] + fixed-slot shards (%d files for 1,000 users) + userId=0 + sync: PASS\n", count($shardFiles));

        // 6. PHP 8.4 features (asymmetric visibility, property hooks, enums) + fresh-DB entrypoint
        $cfg = new Config(
            dbDriver: DbDriver::Sqlite,
            dbDsn: $tmpDir . '/fresh.db',
            dbUser: '',
            dbPass: '',
            dbPersistent: false,
            readMode: ReadMode::BinFile,
            dedupMode: DedupMode::Database,
            cacheDir: $tmpDir . '/fresh_node',
            redisHost: '127.0.0.1',
            redisPort: 6379,
            syncIntervalMs: 250,
        );
        assertTrue(abs($cfg->syncIntervalSec - 0.25) < 0.0001, 'Config property hook mismatch');
        $meta = new BinMeta(count: 10, maxId: 10, lastSync: microtime(true) - 1.0);
        assertTrue(!$meta->isEmpty && $meta->ageSeconds >= 0.9, 'BinMeta property hook mismatch');

        $indexFile = dirname(__DIR__) . '/public/index.php';
        $envPrefix = 'DB_DRIVER=sqlite DB_DSN=' . escapeshellarg($tmpDir . '/fresh.db')
            . ' READ_MODE=binfile DEDUP_MODE=db CACHE_DIR=' . escapeshellarg($tmpDir . '/fresh_node')
            . ' SYNC_INTERVAL_MS=200';
        $statsOut = shell_exec($envPrefix . ' ' . escapeshellarg(PHP_BINARY) . ' -r '
            . escapeshellarg('$_SERVER["REQUEST_METHOD"]="GET"; $_SERVER["REQUEST_URI"]="/stats"; require ' . var_export($indexFile, true) . ';'));
        $statsArr = json_decode((string) $statsOut, true);
        assertTrue(is_array($statsArr) && $statsArr['edition'] === 'php84' && $statsArr['pdoClass'] === 'Pdo\\Sqlite' && (int) $statsArr['totalLoaded'] === 0,
            'fresh /stats failed: ' . (string) $statsOut);

        $bottlesOut = shell_exec($envPrefix . ' ' . escapeshellarg(PHP_BINARY) . ' -r '
            . escapeshellarg('$_SERVER["REQUEST_METHOD"]="GET"; $_SERVER["REQUEST_URI"]="/bottles?userId=1"; $_GET=["userId"=>"1"]; require ' . var_export($indexFile, true) . ';'));
        assertTrue(str_contains((string) $bottlesOut, 'userId=1'), 'fresh /bottles failed');
        echo "  [6] PHP 8.4 features (Pdo\\Sqlite, hooks, asymmetric visibility, enums) + fresh-DB init: PASS\n";
    } finally {
        rrmdir($tmpDir);
    }

    echo "  PASS: all PHP 8.4 unit tests passed!\n";
}

/**
 * @param list<string> $headers
 * @return array{error: ?string, status: int, headers: array<string, string>, body: string}
 */
function httpRequest(string $url, string $method = 'GET', string $body = '', array $headers = [], float $timeout = 10.0): array
{
    $parts = parse_url($url);
    $host = (string) ($parts['host'] ?? '127.0.0.1');
    $port = (int) ($parts['port'] ?? 80);
    $path = (string) ($parts['path'] ?? '/');
    if (isset($parts['query']) && $parts['query'] !== '') {
        $path .= '?' . $parts['query'];
    }

    $errno = 0;
    $errstr = '';
    $fp = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, $timeout);
    if ($fp === false) {
        return ['error' => 'connect failed: ' . $errstr, 'status' => 0, 'headers' => [], 'body' => ''];
    }
    stream_set_timeout($fp, (int) ceil($timeout));

    $req = "{$method} {$path} HTTP/1.1\r\nHost: {$host}:{$port}\r\n";
    foreach ($headers as $h) {
        $req .= $h . "\r\n";
    }
    if ($body !== '') {
        $req .= 'Content-Length: ' . strlen($body) . "\r\n";
    }
    $req .= "Connection: close\r\n\r\n{$body}";
    fwrite($fp, $req);

    $raw = stream_get_contents($fp);
    fclose($fp);
    if (!is_string($raw) || $raw === '') {
        return ['error' => 'empty response', 'status' => 0, 'headers' => [], 'body' => ''];
    }
    $sep = strpos($raw, "\r\n\r\n");
    if ($sep === false) {
        return ['error' => 'malformed HTTP response', 'status' => 0, 'headers' => [], 'body' => ''];
    }
    $lines = explode("\r\n", substr($raw, 0, $sep));
    $status = 0;
    if (preg_match('/HTTP\/\d\.\d\s+(\d+)/', $lines[0], $m)) {
        $status = (int) $m[1];
    }
    $respHeaders = [];
    foreach (array_slice($lines, 1) as $line) {
        $colon = strpos($line, ':');
        if ($colon !== false) {
            $respHeaders[strtolower(trim(substr($line, 0, $colon)))] = trim(substr($line, $colon + 1));
        }
    }
    return ['error' => null, 'status' => $status, 'headers' => $respHeaders, 'body' => substr($raw, $sep + 4)];
}

/**
 * @return list<array{id: int, sender: int, time: int}>
 */
function parseHTMLBottles(string $html): array
{
    $out = [];
    if (preg_match_all('/<li\s+data-id="(\d+)"\s+data-sender="(-?\d+)"\s+data-time="(-?\d+)"/', $html, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $m) {
            $out[] = ['id' => (int) $m[1], 'sender' => (int) $m[2], 'time' => (int) $m[3]];
        }
    }
    return $out;
}

/**
 * @param array<string, string> $opts
 * @return list<string>
 */
function parseTargets(array $opts): array
{
    $raw = $opts['targets'] ?? 'http://127.0.0.1:18081';
    $targets = array_values(array_filter(array_map(static fn (string $t): string => rtrim(trim($t), '/'), explode(',', $raw))));
    assertTrue($targets !== [], 'no targets specified');
    return $targets;
}

/**
 * @param array<string, string> $opts
 */
function runVerify(array $opts): void
{
    $targets = parseTargets($opts);
    $users = (int) ($opts['users'] ?? 10000);
    $verifyUsers = (int) ($opts['verify-users'] ?? 10);
    $verifyRounds = (int) ($opts['verify-rounds'] ?? 60);
    $distSamples = (int) ($opts['dist-samples'] ?? 20000);
    $tCount = count($targets);

    echo '=== PHP 8.4 VERIFY (targets=' . implode(',', $targets) . ") ===\n";

    $baseStats = null;
    foreach ($targets as $i => $t) {
        $res = httpRequest($t . '/stats');
        assertTrue($res['error'] === null && $res['status'] === 200, "stats failed on {$t}");
        $st = json_decode($res['body'], true);
        assertTrue(is_array($st), "invalid stats JSON on {$t}");
        echo sprintf(
            "  Node %d (%s): totalLoaded=%d maxID=%d edition=%s pdo=%s read=%s dedup=%s binMB=%.2f jit=%s memPeakMB=%.2f\n",
            $i, $t, $st['totalLoaded'], $st['maxID'], $st['edition'] ?? '?', $st['pdoClass'] ?? '?',
            $st['readMode'], $st['dedupMode'], $st['binSizeMB'], !empty($st['opcacheJitEnabled']) ? 'on' : 'off', $st['memoryPeakMB']
        );
        if ($baseStats === null) {
            $baseStats = $st;
        } else {
            assertTrue((int) $st['totalLoaded'] === (int) $baseStats['totalLoaded'], 'node totalLoaded mismatch');
        }
    }
    assertTrue((int) $baseStats['totalLoaded'] >= 30, 'need >= 30 bottles');

    $countErr = $selfErr = $pageDup = $win3Dup = $totalPages = 0;
    $maxServerMs = 0.0;
    for ($u = 1; $u <= $verifyUsers; $u++) {
        $prev1 = [];
        $prev2 = [];
        for ($r = 0; $r < $verifyRounds; $r++) {
            $target = $targets[($u + $r) % $tCount];
            $res = httpRequest("{$target}/bottles?userId={$u}");
            assertTrue($res['error'] === null && $res['status'] === 200, "verify fetch failed u={$u} r={$r}");
            if (isset($res['headers']['x-server-time-ms'])) {
                $maxServerMs = max($maxServerMs, (float) $res['headers']['x-server-time-ms']);
            }
            $bottles = parseHTMLBottles($res['body']);
            $totalPages++;
            if (count($bottles) !== 10) {
                $countErr++;
            }
            $cur = [];
            foreach ($bottles as $b) {
                if ($b['sender'] === $u) {
                    $selfErr++;
                }
                if (isset($cur[$b['id']])) {
                    $pageDup++;
                }
                if (isset($prev1[$b['id']]) || isset($prev2[$b['id']])) {
                    $win3Dup++;
                }
                $cur[$b['id']] = true;
            }
            $prev2 = $prev1;
            $prev1 = $cur;
        }
    }
    echo sprintf(
        "  [1] Sequential 3-round dedup (%d users x %d rounds = %d pages): countErr=%d selfErr=%d pageDup=%d win3Dup=%d maxServerMs=%.2f\n",
        $verifyUsers, $verifyRounds, $totalPages, $countErr, $selfErr, $pageDup, $win3Dup, $maxServerMs
    );
    assertTrue($countErr === 0 && $selfErr === 0 && $pageDup === 0 && $win3Dup === 0, 'functional invariant violated');

    $raceWorkers = 16;
    $raceUser = 999999;
    $tmpDir = sys_get_temp_dir() . '/drift_php84_race_' . getmypid();
    @mkdir($tmpDir, 0755, true);
    $pids = [];
    for ($i = 0; $i < $raceWorkers; $i++) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            $res = httpRequest($targets[$i % $tCount] . '/bottles?userId=' . $raceUser);
            $ok = false;
            if ($res['error'] === null && $res['status'] === 200) {
                $bottles = parseHTMLBottles($res['body']);
                if (count($bottles) === 10) {
                    $seen = [];
                    $ok = true;
                    foreach ($bottles as $b) {
                        if ($b['sender'] === $raceUser || isset($seen[$b['id']])) {
                            $ok = false;
                            break;
                        }
                        $seen[$b['id']] = true;
                    }
                }
            }
            file_put_contents($tmpDir . '/' . $i, $ok ? 'OK' : 'ERR');
            exit(0);
        }
        $pids[] = $pid;
    }
    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
    }
    $raceErrs = 0;
    for ($i = 0; $i < $raceWorkers; $i++) {
        if (@file_get_contents($tmpDir . '/' . $i) !== 'OK') {
            $raceErrs++;
        }
    }
    rrmdir($tmpDir);
    echo "  [2] Same-user concurrent burst ({$raceWorkers} parallel procs): errors={$raceErrs}\n";
    assertTrue($raceErrs === 0, 'same-user concurrency burst failed');

    $maxId = (int) $baseStats['maxID'];
    $totalN = (int) $baseStats['totalLoaded'];
    $tierHits = [0, 0, 0, 0];
    $tierSizes = [min(1000, $totalN), 0, 0, 0];
    if ($totalN > 1000) {
        $rem = $totalN - 1000;
        $tierSizes[1] = min(9000, $rem);
        $rem -= $tierSizes[1];
        $tierSizes[2] = min(90000, $rem);
        $tierSizes[3] = max(0, $rem - $tierSizes[2]);
    }
    $pagesNeeded = (int) ceil($distSamples / 10.0);
    $collected = 0;
    for ($p = 0; $p < $pagesNeeded; $p++) {
        $uid = 10000 + ($p % $users);
        $res = httpRequest($targets[$p % $tCount] . '/bottles?userId=' . $uid);
        assertTrue($res['error'] === null && $res['status'] === 200, 'dist request failed');
        foreach (parseHTMLBottles($res['body']) as $b) {
            $age = max(0, $maxId - $b['id']);
            $tier = match (true) {
                $age < 1000 => 0,
                $age < 10000 => 1,
                $age < 100000 => 2,
                default => 3,
            };
            $tierHits[$tier]++;
            $collected++;
        }
    }
    echo "  [3] Recency distribution ({$collected} impressions across {$totalN} bottles):\n";
    $labels = ['Tier 0 (newest 1k)', 'Tier 1 (1k..10k)', 'Tier 2 (10k..100k)', 'Tier 3 (100k..N)'];
    $prevProb = null;
    for ($i = 0; $i < 4; $i++) {
        if ($tierSizes[$i] === 0) {
            continue;
        }
        $share = ($tierHits[$i] / $collected) * 100.0;
        $perBottle = $tierHits[$i] / ($collected * (float) $tierSizes[$i]);
        echo sprintf("      %-20s size=%7d hits=%6d share=%5.2f%% per-bottle=%.3e\n",
            $labels[$i], $tierSizes[$i], $tierHits[$i], $share, $perBottle);
        if ($prevProb !== null && $perBottle >= $prevProb) {
            failAndExit("recency probability not strictly decreasing at tier {$i}");
        }
        $prevProb = $perBottle;
    }

    if ($tCount >= 2) {
        $payload = json_encode(['senderId' => 777777, 'content' => 'sync-probe-php84'], JSON_THROW_ON_ERROR);
        $post = httpRequest($targets[0] . '/api/bottles', 'POST', $payload, ['Content-Type: application/json']);
        assertTrue($post['error'] === null && $post['status'] === 201, 'sync probe POST failed');
        $created = json_decode($post['body'], true);
        $newId = (int) $created['id'];
        $start = microtime(true);
        $synced = false;
        while ((microtime(true) - $start) < 2.0) {
            $sr = httpRequest($targets[1] . '/stats');
            if ($sr['error'] === null && $sr['status'] === 200) {
                $st2 = json_decode($sr['body'], true);
                if (is_array($st2) && (int) $st2['maxID'] >= $newId) {
                    $syncMs = (int) round((microtime(true) - $start) * 1000.0);
                    echo "  [4] Cross-node sync: inserted id={$newId} on node0 -> visible on node1 in {$syncMs}ms\n";
                    $synced = true;
                    break;
                }
            }
            usleep(25000);
        }
        assertTrue($synced, "cross-node sync timeout for id={$newId}");
    }

    echo "  PASS: all PHP 8.4 distributed verification checks passed!\n";
}

function summarizeResults(string $tmpDir, int $workers, float $elapsed): void
{
    $totalOk = $totalErr = $totalNon200 = $totalBytes = 0;
    $clientLats = [];
    $serverLats = [];

    for ($i = 0; $i < $workers; $i++) {
        $file = "{$tmpDir}/w{$i}.json";
        if (!is_file($file)) {
            continue;
        }
        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data)) {
            continue;
        }
        $totalOk += (int) $data['ok'];
        $totalErr += (int) $data['err'];
        $totalNon200 += (int) $data['non200'];
        $totalBytes += (int) $data['bytes'];
        foreach ($data['clat'] as $v) {
            $clientLats[] = (float) $v;
        }
        foreach ($data['slat'] as $v) {
            $serverLats[] = (float) $v;
        }
    }
    rrmdir($tmpDir);

    sort($clientLats);
    sort($serverLats);
    $qps = $elapsed > 0 ? ($totalOk / $elapsed) : 0.0;
    $mbps = $elapsed > 0 ? ($totalBytes / (1024.0 * 1024.0) / $elapsed) : 0.0;

    $pct = static function (array $sorted, float $p): float {
        $c = count($sorted);
        return $c === 0 ? 0.0 : $sorted[(int) floor(($c - 1) * $p)];
    };
    $avg = static fn (array $arr): float => $arr === [] ? 0.0 : (array_sum($arr) / count($arr));

    echo sprintf("  Elapsed:  %.2fs\n", $elapsed);
    echo sprintf("  Requests: %d (errors=%d, non200=%d)\n", $totalOk, $totalErr, $totalNon200);
    echo sprintf("  QPS:      %.1f req/s (%.2f MB/s body)\n", $qps, $mbps);
    if ($clientLats !== []) {
        echo sprintf("  Client:   avg=%.2fms  p50=%.2fms  p90=%.2fms  p95=%.2fms  p99=%.2fms  max=%.2fms\n",
            $avg($clientLats), $pct($clientLats, 0.50), $pct($clientLats, 0.90),
            $pct($clientLats, 0.95), $pct($clientLats, 0.99), $clientLats[count($clientLats) - 1]);
    }
    if ($serverLats !== []) {
        echo sprintf("  Server:   avg=%.2fms  p50=%.2fms  p90=%.2fms  p95=%.2fms  p99=%.2fms  max=%.2fms  (X-Server-Time-Ms)\n",
            $avg($serverLats), $pct($serverLats, 0.50), $pct($serverLats, 0.90),
            $pct($serverLats, 0.95), $pct($serverLats, 0.99), $serverLats[count($serverLats) - 1]);
    }
}

/**
 * @param array<string, string> $opts
 */
function runHttpBench(array $opts): void
{
    $targets = parseTargets($opts);
    $workers = (int) ($opts['workers'] ?? 16);
    $duration = (float) ($opts['duration'] ?? 10.0);
    $users = (int) ($opts['users'] ?? 10000);
    $tCount = count($targets);

    echo '=== PHP 8.4 HTTP BENCH (targets=' . implode(',', $targets) . " workers={$workers} duration={$duration}s users={$users}) ===\n";

    $tmpDir = sys_get_temp_dir() . '/drift_php84_hb_' . getmypid() . '_' . random_int(1000, 9999);
    @mkdir($tmpDir, 0755, true);
    $startWall = microtime(true);
    $stopAt = $startWall + $duration;
    $pids = [];

    for ($w = 0; $w < $workers; $w++) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            $ok = $err = $non200 = $bytes = 0;
            $clat = $slat = [];
            $idx = $w % $tCount;
            while (microtime(true) < $stopAt) {
                $uid = random_int(1, $users);
                $url = "{$targets[$idx]}/bottles?userId={$uid}";
                $idx = ($idx + 1) % $tCount;
                $t0 = microtime(true);
                $res = httpRequest($url);
                $dt = (microtime(true) - $t0) * 1000.0;
                if ($res['error'] !== null) {
                    $err++;
                    continue;
                }
                if ($res['status'] !== 200) {
                    $non200++;
                    continue;
                }
                $ok++;
                $bytes += strlen($res['body']);
                $clat[] = $dt;
                if (isset($res['headers']['x-server-time-ms'])) {
                    $slat[] = (float) $res['headers']['x-server-time-ms'];
                }
            }
            file_put_contents("{$tmpDir}/w{$w}.json", json_encode(compact('ok', 'err', 'non200', 'bytes', 'clat', 'slat')));
            exit(0);
        }
        $pids[] = $pid;
    }
    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
    }
    summarizeResults($tmpDir, $workers, microtime(true) - $startWall);
}

function fcgiPacket(int $type, int $requestId, string $content): string
{
    $clen = strlen($content);
    $padLen = (8 - ($clen % 8)) % 8;
    $hdr = pack('CCnnCC', 1, $type, $requestId, $clen, $padLen, 0);
    return $padLen > 0 ? ($hdr . $content . str_repeat("\0", $padLen)) : ($hdr . $content);
}

function fcgiEncodeNV(string $name, string $value): string
{
    $nlen = strlen($name);
    $vlen = strlen($value);
    $out = $nlen < 128 ? pack('C', $nlen) : pack('N', $nlen | 0x80000000);
    $out .= $vlen < 128 ? pack('C', $vlen) : pack('N', $vlen | 0x80000000);
    return $out . $name . $value;
}

/**
 * @param resource $fp
 */
function fcgiReadExact($fp, int $len): string|false
{
    $buf = '';
    while (strlen($buf) < $len) {
        $chunk = fread($fp, $len - strlen($buf));
        if ($chunk === false || $chunk === '') {
            return false;
        }
        $buf .= $chunk;
    }
    return $buf;
}

/**
 * @return array{error: ?string, status: int, server_ms: ?float, bytes: int, valid: bool}
 */
function fcgiGet(string $addr, string $scriptFilename, int $userId, float $timeout = 10.0): array
{
    $target = (str_starts_with($addr, 'unix://') || str_starts_with($addr, 'tcp://')) ? $addr : ('tcp://' . $addr);
    $errno = 0;
    $errstr = '';
    $fp = @stream_socket_client($target, $errno, $errstr, $timeout);
    if ($fp === false) {
        return ['error' => 'fcgi connect: ' . $errstr, 'status' => 0, 'server_ms' => null, 'bytes' => 0, 'valid' => false];
    }
    stream_set_timeout($fp, (int) ceil($timeout));

    $qs = 'userId=' . $userId;
    $paramsArr = [
        'SCRIPT_FILENAME' => $scriptFilename,
        'SCRIPT_NAME' => '/index.php',
        'REQUEST_METHOD' => 'GET',
        'QUERY_STRING' => $qs,
        'REQUEST_URI' => '/bottles?' . $qs,
        'DOCUMENT_URI' => '/index.php',
        'SERVER_PROTOCOL' => 'HTTP/1.1',
        'GATEWAY_INTERFACE' => 'CGI/1.1',
        'SERVER_NAME' => '127.0.0.1',
        'SERVER_PORT' => '80',
        'REMOTE_ADDR' => '127.0.0.1',
    ];
    $paramsData = '';
    foreach ($paramsArr as $k => $v) {
        $paramsData .= fcgiEncodeNV($k, $v);
    }

    fwrite($fp, fcgiPacket(1, 1, pack('nC', 1, 0) . "\0\0\0\0\0")
        . fcgiPacket(4, 1, $paramsData)
        . fcgiPacket(4, 1, '')
        . fcgiPacket(5, 1, ''));

    $stdout = '';
    $stderr = '';
    while (true) {
        $hdr = fcgiReadExact($fp, 8);
        if ($hdr === false) {
            fclose($fp);
            return ['error' => 'fcgi unexpected EOF', 'status' => 0, 'server_ms' => null, 'bytes' => 0, 'valid' => false];
        }
        $u = unpack('Cver/Ctype/nrid/nclen/Cplen/Crsv', $hdr);
        $clen = (int) $u['clen'];
        $plen = (int) $u['plen'];
        $content = $clen > 0 ? fcgiReadExact($fp, $clen) : '';
        if ($content === false) {
            fclose($fp);
            return ['error' => 'fcgi truncated content', 'status' => 0, 'server_ms' => null, 'bytes' => 0, 'valid' => false];
        }
        if ($plen > 0) {
            fcgiReadExact($fp, $plen);
        }
        $type = (int) $u['type'];
        if ($type === 6) {
            $stdout .= $content;
        } elseif ($type === 7) {
            $stderr .= $content;
        } elseif ($type === 3) {
            break;
        }
    }
    fclose($fp);

    $sep = strpos($stdout, "\r\n\r\n");
    if ($sep === false) {
        return ['error' => 'fcgi bad CGI response: ' . substr($stderr . $stdout, 0, 120), 'status' => 0, 'server_ms' => null, 'bytes' => 0, 'valid' => false];
    }
    $head = substr($stdout, 0, $sep);
    $body = substr($stdout, $sep + 4);
    $status = 200;
    $serverMs = null;
    foreach (explode("\r\n", $head) as $line) {
        if (stripos($line, 'Status:') === 0 && preg_match('/Status:\s*(\d+)/i', $line, $m)) {
            $status = (int) $m[1];
        } elseif (stripos($line, 'X-Server-Time-Ms:') === 0) {
            $serverMs = (float) trim(substr($line, strlen('X-Server-Time-Ms:')));
        }
    }
    return [
        'error' => null,
        'status' => $status,
        'server_ms' => $serverMs,
        'bytes' => strlen($body),
        'valid' => str_contains($body, '<li data-id="'),
    ];
}

/**
 * @param array<string, string> $opts
 */
function runFcgiBench(array $opts): void
{
    $addr = $opts['fcgi-addr'] ?? '127.0.0.1:19001';
    $script = $opts['script'] ?? (dirname(__DIR__) . '/public/index.php');
    $workers = (int) ($opts['workers'] ?? 16);
    $duration = (float) ($opts['duration'] ?? 10.0);
    $users = (int) ($opts['users'] ?? 10000);

    echo "=== PHP 8.4 FASTCGI BENCH (addr={$addr} workers={$workers} duration={$duration}s users={$users}) ===\n";

    $smoke = fcgiGet($addr, $script, 42);
    if ($smoke['error'] !== null || $smoke['status'] !== 200 || !$smoke['valid']) {
        failAndExit('FastCGI smoke check failed: ' . json_encode($smoke));
    }
    for ($i = 0; $i < 20; $i++) {
        fcgiGet($addr, $script, random_int(1, $users));
    }

    $tmpDir = sys_get_temp_dir() . '/drift_php84_fb_' . getmypid() . '_' . random_int(1000, 9999);
    @mkdir($tmpDir, 0755, true);
    $startWall = microtime(true);
    $stopAt = $startWall + $duration;
    $pids = [];

    for ($w = 0; $w < $workers; $w++) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            $ok = $err = $non200 = $bytes = 0;
            $clat = $slat = [];
            while (microtime(true) < $stopAt) {
                $uid = random_int(1, $users);
                $t0 = microtime(true);
                $res = fcgiGet($addr, $script, $uid);
                $dt = (microtime(true) - $t0) * 1000.0;
                if ($res['error'] !== null || !$res['valid']) {
                    $err++;
                    continue;
                }
                if ($res['status'] !== 200) {
                    $non200++;
                    continue;
                }
                $ok++;
                $bytes += $res['bytes'];
                $clat[] = $dt;
                if ($res['server_ms'] !== null) {
                    $slat[] = $res['server_ms'];
                }
            }
            file_put_contents("{$tmpDir}/w{$w}.json", json_encode(compact('ok', 'err', 'non200', 'bytes', 'clat', 'slat')));
            exit(0);
        }
        $pids[] = $pid;
    }
    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
    }
    summarizeResults($tmpDir, $workers, microtime(true) - $startWall);
}
