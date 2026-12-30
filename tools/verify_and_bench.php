<?php

error_reporting(E_ALL);
ini_set('display_errors', '1');

$rootDir = dirname(dirname(__FILE__));
$srcDir = $rootDir . '/src';
require_once $srcDir . '/Config.php';
require_once $srcDir . '/Database.php';
require_once $srcDir . '/BinStore.php';
require_once $srcDir . '/DedupWindow.php';
require_once $srcDir . '/DedupStore.php';
require_once $srcDir . '/Sampler.php';
require_once $srcDir . '/App.php';

$opts = parseCliArgs($argv);
$mode = isset($opts['mode']) ? $opts['mode'] : 'unit';

if ($mode === 'unit') {
    runUnitTests();
} elseif ($mode === 'verify') {
    runVerify($opts);
} elseif ($mode === 'bench') {
    runHttpBench($opts);
} elseif ($mode === 'fcgi-bench') {
    runFcgiBench($opts);
} else {
    failAndExit('Unsupported --mode: ' . $mode);
}

function parseCliArgs($argv)
{
    $out = array();
    $cnt = count($argv);
    for ($i = 1; $i < $cnt; $i++) {
        $arg = (string)$argv[$i];
        if (strpos($arg, '--') === 0) {
            $eq = strpos($arg, '=');
            if ($eq !== false) {
                $k = substr($arg, 2, $eq - 2);
                $v = substr($arg, $eq + 1);
                $out[$k] = $v;
            } else {
                $out[substr($arg, 2)] = '1';
            }
        }
    }
    return $out;
}

function failAndExit($msg)
{
    fwrite(STDERR, 'FAIL: ' . $msg . "\n");
    exit(1);
}

function assertTrue($cond, $msg)
{
    if (!$cond) {
        failAndExit($msg);
    }
}

function rrmdir($dir)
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
        if (is_dir($path)) {
            rrmdir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

function runUnitTests()
{
    echo "=== UNIT TESTS (PHP " . PHP_VERSION . ") ===\n";

    // 1. UTF-8 120-char validation
    assertTrue(App::validateContent('') !== null, 'empty content should fail');
    $zh120 = str_repeat('海', 120);
    $zh121 = str_repeat('海', 121);
    $emoji120 = str_repeat("\xF0\x9F\x90\xB3", 120); // 120 whale emojis = 480 bytes
    assertTrue(App::validateContent($zh120) === null, '120 Chinese chars should pass');
    assertTrue(App::validateContent($zh121) !== null, '121 Chinese chars should fail');
    assertTrue(App::validateContent($emoji120) === null, '120 emojis (480 bytes) should pass');
    echo "  [1] UTF-8 120-char validation: PASS\n";

    // 2. DedupWindow 86-byte encode/decode and rolling 3-round exclusion
    $st = DedupWindow::emptyState();
    $st = DedupWindow::advance($st, array(1, 2, 3, 4, 5, 6, 7, 8, 9, 10));
    $st = DedupWindow::advance($st, array(11, 12, 13, 14, 15, 16, 17, 18, 19, 20));
    $raw = DedupWindow::encode($st);
    assertTrue(strlen($raw) === 86, 'encoded DedupWindow must be 86 bytes, got ' . strlen($raw));
    $dec = DedupWindow::decode($raw);
    assertTrue($dec['ver'] === 2, 'decoded ver should be 2');
    $ex = DedupWindow::getExcludeMap($dec);
    assertTrue(count($ex) === 20, 'exclude map must have 20 IDs');
    for ($i = 1; $i <= 20; $i++) {
        assertTrue(isset($ex[$i]), 'missing excluded id ' . $i);
    }
    $st3 = DedupWindow::advance($dec, array(21, 22, 23, 24, 25, 26, 27, 28, 29, 30));
    $ex3 = DedupWindow::getExcludeMap($st3);
    assertTrue(!isset($ex3[1]) && isset($ex3[11]) && isset($ex3[21]), 'rolling window should drop batch 1 and keep 2 & 3');
    echo "  [2] DedupWindow 86B codec & rolling window: PASS\n";

    // 3. Sampler recency monotonicity (N=100000 and N=1000)
    $hits = array(0, 0, 0, 0);
    $samples = 40000;
    for ($i = 0; $i < $samples; $i++) {
        $r = Sampler::sampleRank(100000);
        $age = 99999 - $r;
        if ($age < 1000) {
            $hits[0]++;
        } elseif ($age < 10000) {
            $hits[1]++;
        } elseif ($age < 100000) {
            $hits[2]++;
        } else {
            $hits[3]++;
        }
    }
    $p0 = $hits[0] / ($samples * 1000.0);
    $p1 = $hits[1] / ($samples * 9000.0);
    $p2 = $hits[2] / ($samples * 90000.0);
    assertTrue($p0 > $p1 && $p1 > $p2, 'N=100000 recency probabilities must strictly decrease');

    $smallOld = 0;
    $smallNew = 0;
    for ($i = 0; $i < 20000; $i++) {
        $r = Sampler::sampleRank(1000);
        if ($r < 500) {
            $smallOld++;
        } else {
            $smallNew++;
        }
    }
    assertTrue($smallNew > $smallOld * 3, 'N=1000 newest half should vastly outweigh oldest half');
    echo sprintf("  [3] Sampler monotonicity (N=100k: %.2e > %.2e > %.2e, N=1k new/old=%.1fx): PASS\n",
        $p0, $p1, $p2, $smallNew / max(1, $smallOld));

    // 4. Temp SQLite integration: empty DB, >370B emoji fallback, 99% self-authored, <30 eligible, cross-node sync, FileDedupStore + DBDedupStore
    $tmpDir = sys_get_temp_dir() . '/drift_php5_unit_' . getmypid() . '_' . mt_rand(1000, 99999);
    @mkdir($tmpDir, 0755, true);
    try {
        $dbPath = $tmpDir . '/single.db';
        $db = new Database('sqlite', $dbPath);
        $db->initSchema();

        // Empty DB
        $bs1 = new BinStore($tmpDir . '/node1', 0);
        $bs1->syncAll($db);
        $emptyRes = Sampler::sampleFromBinStore($bs1, $db, 1, array(), 10);
        assertTrue(count($emptyRes) === 0, 'empty DB should return 0 bottles');

        // Emoji >370B fallback + 99% self-authored (user 1 sends 990, others send 10)
        $batch = array();
        $now = time();
        for ($i = 0; $i < 990; $i++) {
            $batch[] = array('sender_id' => 1, 'send_time' => $now - 1000 + $i, 'content' => 'self-' . $i);
        }
        for ($i = 0; $i < 10; $i++) {
            $batch[] = array(
                'sender_id' => 2 + $i,
                'send_time' => $now - 10 + $i,
                'content' => ($i === 0) ? $emoji120 : ('other-' . $i),
            );
        }
        $db->batchInsert($batch);
        $added = $bs1->syncAll($db);
        assertTrue($added === 1000, 'expected 1000 synced bottles, got ' . $added);

        $t0 = microtime(true);
        $skewed = Sampler::sampleFromBinStore($bs1, $db, 1, array(), 10);
        $skewMs = (microtime(true) - $t0) * 1000.0;
        assertTrue(count($skewed) === 10, '99% self dataset should still find all 10 other bottles');
        assertTrue($skewMs < 50.0, '99% self sampling took too long: ' . $skewMs . 'ms');
        $foundEmoji = false;
        foreach ($skewed as $b) {
            assertTrue((int)$b['sender_id'] !== 1, 'self bottle returned in skewed dataset');
            if ($b['content'] === $emoji120) {
                $foundEmoji = true;
            }
        }
        assertTrue($foundEmoji, '480-byte emoji bottle fallback from DB failed');
        echo sprintf("  [4] Edge cases (empty, 99%% self in %.2fms, 480B emoji DB fallback): PASS\n", $skewMs);

        // <30 eligible bottles (25 total eligible for user 50)
        $db2Path = $tmpDir . '/small.db';
        $db2 = new Database('sqlite', $db2Path);
        $db2->initSchema();
        $smallRows = array();
        for ($i = 0; $i < 25; $i++) {
            $smallRows[] = array('sender_id' => 100 + $i, 'send_time' => $now + $i, 'content' => 's-' . $i);
        }
        $db2->batchInsert($smallRows);
        $bsSmall = new BinStore($tmpDir . '/small_node', 0);
        $bsSmall->syncAll($db2);
        $dbDedup = new DBDedupStore($db2);
        $fileDedup = new FileDedupStore($tmpDir . '/small_node');

        foreach (array('DBDedupStore' => $dbDedup, 'FileDedupStore' => $fileDedup) as $name => $store) {
            $uid = ($name === 'DBDedupStore') ? 50 : 51;
            $prev1 = array();
            $prev2 = array();
            $counts = array();
            for ($r = 0; $r < 4; $r++) {
                $res = $store->sampleAndRecord($uid, function ($excludeMap) use ($bsSmall, $db2, $uid) {
                    return Sampler::sampleFromBinStore($bsSmall, $db2, $uid, $excludeMap, 10);
                });
                $cur = array();
                foreach ($res as $b) {
                    $id = (int)$b['id'];
                    assertTrue(!isset($cur[$id]), $name . ' page dup');
                    assertTrue(!isset($prev1[$id]), $name . ' prev1 dup');
                    assertTrue(!isset($prev2[$id]), $name . ' prev2 dup');
                    $cur[$id] = true;
                }
                $counts[] = count($res);
                $prev2 = $prev1;
                $prev1 = $cur;
            }
            assertTrue($counts === array(10, 10, 5, 10), $name . ' expected [10,10,5,10], got ' . json_encode($counts));
        }

        // Cross-node sync check
        $bsNode2 = new BinStore($tmpDir . '/node2', 0);
        $bsNode2->syncAll($db);
        assertTrue($bsNode2->getCount() === 1000, 'node2 initial sync should load 1000');
        $newId = $db->insertOne(888, 'cross-node-hello', $now + 500);
        $added2 = $bsNode2->syncAll($db);
        assertTrue($added2 === 1 && $bsNode2->getCount() === 1001, 'node2 incremental sync should pick up new bottle');
        $lastRec = $bsNode2->readAt(1000);
        assertTrue((int)$lastRec['id'] === $newId && $lastRec['content'] === 'cross-node-hello', 'node2 read new bottle mismatch');
        echo "  [5] <30 eligible [10,10,5,10] (DB & File dedup) + cross-node sync: PASS\n";

        // Fresh-DB App auto-schema initialization check via real public/index.php (no prior mock seeding)
        $indexFile = dirname(dirname(__FILE__)) . '/public/index.php';
        $phpBin = (defined('PHP_BINARY') && PHP_BINARY !== '') ? PHP_BINARY : 'php';
        $freshDb = $tmpDir . '/fresh.db';
        $freshNode = $tmpDir . '/fresh_node';
        $envPrefix = 'DB_DRIVER=sqlite DB_DSN=' . escapeshellarg($freshDb)
            . ' READ_MODE=binfile DEDUP_MODE=db CACHE_DIR=' . escapeshellarg($freshNode)
            . ' SYNC_INTERVAL_MS=200';

        $statsOut = shell_exec($envPrefix . ' ' . escapeshellarg($phpBin) . ' -r '
            . escapeshellarg('$_SERVER["REQUEST_METHOD"]="GET"; $_SERVER["REQUEST_URI"]="/stats"; require ' . var_export($indexFile, true) . ';'));
        $statsArr = json_decode((string)$statsOut, true);
        assertTrue(is_array($statsArr) && (int)$statsArr['totalLoaded'] === 0 && (int)$statsArr['maxID'] === 0,
            'fresh /stats should initialize schema and return totalLoaded=0, got: ' . (string)$statsOut);

        $bottlesOut = shell_exec($envPrefix . ' ' . escapeshellarg($phpBin) . ' -r '
            . escapeshellarg('$_SERVER["REQUEST_METHOD"]="GET"; $_SERVER["REQUEST_URI"]="/bottles?userId=1"; $_GET=array("userId"=>"1"); require ' . var_export($indexFile, true) . ';'));
        assertTrue(strpos((string)$bottlesOut, 'userId=1') !== false, 'fresh /bottles should return valid empty HTML');
        echo "  [6] Fresh-DB App auto-schema init (/stats & /bottles): PASS\n";
    } catch (Exception $e) {
        rrmdir($tmpDir);
        throw $e;
    }
    rrmdir($tmpDir);
    echo "  PASS: all unit tests passed!\n";
}

function httpRequest($url, $method = 'GET', $body = '', $headers = array(), $timeout = 10.0)
{
    $parts = parse_url($url);
    $host = isset($parts['host']) ? $parts['host'] : '127.0.0.1';
    $port = isset($parts['port']) ? (int)$parts['port'] : 80;
    $path = isset($parts['path']) ? $parts['path'] : '/';
    if (isset($parts['query']) && $parts['query'] !== '') {
        $path .= '?' . $parts['query'];
    }

    $errno = 0;
    $errstr = '';
    $fp = @stream_socket_client('tcp://' . $host . ':' . $port, $errno, $errstr, $timeout);
    if (!$fp) {
        return array('error' => 'connect failed: ' . $errstr, 'status' => 0, 'headers' => array(), 'body' => '');
    }
    stream_set_timeout($fp, (int)ceil($timeout));

    $req = $method . ' ' . $path . " HTTP/1.1\r\n";
    $req .= 'Host: ' . $host . ':' . $port . "\r\n";
    foreach ($headers as $h) {
        $req .= $h . "\r\n";
    }
    if ($body !== '') {
        $req .= 'Content-Length: ' . strlen($body) . "\r\n";
    }
    $req .= "Connection: close\r\n\r\n" . $body;
    fwrite($fp, $req);

    $raw = stream_get_contents($fp);
    fclose($fp);
    if ($raw === false || $raw === '') {
        return array('error' => 'empty response', 'status' => 0, 'headers' => array(), 'body' => '');
    }
    $sep = strpos($raw, "\r\n\r\n");
    if ($sep === false) {
        return array('error' => 'malformed HTTP response', 'status' => 0, 'headers' => array(), 'body' => '');
    }
    $head = substr($raw, 0, $sep);
    $respBody = substr($raw, $sep + 4);
    $lines = explode("\r\n", $head);
    $status = 0;
    if (preg_match('/HTTP\/\d\.\d\s+(\d+)/', $lines[0], $m)) {
        $status = (int)$m[1];
    }
    $respHeaders = array();
    $lineCount = count($lines);
    for ($i = 1; $i < $lineCount; $i++) {
        $colon = strpos($lines[$i], ':');
        if ($colon !== false) {
            $k = strtolower(trim(substr($lines[$i], 0, $colon)));
            $v = trim(substr($lines[$i], $colon + 1));
            $respHeaders[$k] = $v;
        }
    }
    return array('error' => null, 'status' => $status, 'headers' => $respHeaders, 'body' => $respBody);
}

function parseHTMLBottles($html)
{
    $out = array();
    if (preg_match_all('/<li\s+data-id="(\d+)"\s+data-sender="(-?\d+)"\s+data-time="(-?\d+)"/', $html, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $m) {
            $out[] = array(
                'id' => (int)$m[1],
                'sender' => (int)$m[2],
                'time' => (int)$m[3],
            );
        }
    }
    return $out;
}

function parseTargets($opts)
{
    $raw = isset($opts['targets']) ? $opts['targets'] : 'http://127.0.0.1:18081';
    $targets = array();
    foreach (explode(',', $raw) as $t) {
        $t = rtrim(trim($t), '/');
        if ($t !== '') {
            $targets[] = $t;
        }
    }
    assertTrue(!empty($targets), 'no targets specified');
    return $targets;
}

function runVerify($opts)
{
    $targets = parseTargets($opts);
    $users = isset($opts['users']) ? (int)$opts['users'] : 10000;
    $verifyUsers = isset($opts['verify-users']) ? (int)$opts['verify-users'] : 10;
    $verifyRounds = isset($opts['verify-rounds']) ? (int)$opts['verify-rounds'] : 60;
    $distSamples = isset($opts['dist-samples']) ? (int)$opts['dist-samples'] : 20000;

    echo "=== VERIFY (targets=" . implode(',', $targets) . ") ===\n";

    // 1. /stats check across all nodes
    $baseStats = null;
    foreach ($targets as $i => $t) {
        $res = httpRequest($t . '/stats');
        assertTrue($res['error'] === null && $res['status'] === 200, 'stats failed on ' . $t);
        $st = json_decode($res['body'], true);
        assertTrue(is_array($st), 'invalid stats JSON on ' . $t);
        echo sprintf(
            "  Node %d (%s): totalLoaded=%d maxID=%d read=%s dedup=%s db=%s binMB=%.2f php=%s memPeakMB=%.2f\n",
            $i, $t, $st['totalLoaded'], $st['maxID'], $st['readMode'], $st['dedupMode'],
            $st['dbDriver'], $st['binSizeMB'], $st['phpVersion'], $st['memoryPeakMB']
        );
        if ($baseStats === null) {
            $baseStats = $st;
        } else {
            assertTrue((int)$st['totalLoaded'] === (int)$baseStats['totalLoaded'], 'node totalLoaded mismatch');
        }
    }
    assertTrue((int)$baseStats['totalLoaded'] >= 30, 'need >= 30 bottles to verify');

    // 2. Sequential 3-round dedup + no-self alternating across nodes
    $countErr = 0;
    $selfErr = 0;
    $pageDup = 0;
    $win3Dup = 0;
    $totalPages = 0;
    $maxServerMs = 0.0;
    $tCount = count($targets);

    for ($u = 1; $u <= $verifyUsers; $u++) {
        $prev1 = array();
        $prev2 = array();
        for ($r = 0; $r < $verifyRounds; $r++) {
            $target = $targets[($u + $r) % $tCount];
            $res = httpRequest($target . '/bottles?userId=' . $u);
            if ($res['error'] !== null || $res['status'] !== 200) {
                failAndExit("verify request failed u=$u r=$r target=$target status={$res['status']} err={$res['error']} body={$res['body']}");
            }
            if (isset($res['headers']['x-server-time-ms'])) {
                $ms = (float)$res['headers']['x-server-time-ms'];
                if ($ms > $maxServerMs) {
                    $maxServerMs = $ms;
                }
            }
            $bottles = parseHTMLBottles($res['body']);
            $totalPages++;
            if (count($bottles) !== 10) {
                $countErr++;
            }
            $cur = array();
            foreach ($bottles as $b) {
                $id = (int)$b['id'];
                if ((int)$b['sender'] === $u) {
                    $selfErr++;
                }
                if (isset($cur[$id])) {
                    $pageDup++;
                }
                if (isset($prev1[$id]) || isset($prev2[$id])) {
                    $win3Dup++;
                }
                $cur[$id] = true;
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

    // 3. Same-user concurrent burst across alternating servers
    $raceWorkers = 16;
    $raceUser = 999999;
    $tmpDir = sys_get_temp_dir() . '/drift_race_' . getmypid();
    @mkdir($tmpDir, 0755, true);
    $pids = array();
    for ($i = 0; $i < $raceWorkers; $i++) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            $target = $targets[$i % $tCount];
            $res = httpRequest($target . '/bottles?userId=' . $raceUser);
            $ok = 0;
            if ($res['error'] === null && $res['status'] === 200) {
                $bottles = parseHTMLBottles($res['body']);
                if (count($bottles) === 10) {
                    $seen = array();
                    $valid = true;
                    foreach ($bottles as $b) {
                        if ((int)$b['sender'] === $raceUser || isset($seen[(int)$b['id']])) {
                            $valid = false;
                            break;
                        }
                        $seen[(int)$b['id']] = true;
                    }
                    if ($valid) {
                        $ok = 1;
                    }
                }
            }
            file_put_contents($tmpDir . '/' . $i, $ok ? 'OK' : ('ERR:' . $res['status'] . ':' . $res['error'] . ':' . substr($res['body'], 0, 120)));
            exit(0);
        }
        $pids[] = $pid;
    }
    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
    }
    $raceErrs = 0;
    for ($i = 0; $i < $raceWorkers; $i++) {
        $v = @file_get_contents($tmpDir . '/' . $i);
        if ($v !== 'OK') {
            $raceErrs++;
            echo "      race worker $i failed: $v\n";
        }
    }
    rrmdir($tmpDir);
    echo "  [2] Same-user concurrent burst ($raceWorkers parallel procs): errors=$raceErrs\n";
    assertTrue($raceErrs === 0, 'same-user concurrency burst failed');

    // 4. Statistical recency distribution
    $maxId = (int)$baseStats['maxID'];
    $totalN = (int)$baseStats['totalLoaded'];
    $tierHits = array(0, 0, 0, 0);
    $tierSizes = array(0, 0, 0, 0);
    if ($totalN <= 1000) {
        $tierSizes[0] = $totalN;
    } else {
        $tierSizes[0] = 1000;
        $rem = $totalN - 1000;
        if ($rem <= 9000) {
            $tierSizes[1] = $rem;
        } else {
            $tierSizes[1] = 9000;
            $rem -= 9000;
            if ($rem <= 90000) {
                $tierSizes[2] = $rem;
            } else {
                $tierSizes[2] = 90000;
                $tierSizes[3] = $rem - 90000;
            }
        }
    }

    $pagesNeeded = (int)ceil($distSamples / 10.0);
    $collected = 0;
    for ($p = 0; $p < $pagesNeeded; $p++) {
        $uid = 10000 + ($p % $users);
        $target = $targets[$p % $tCount];
        $res = httpRequest($target . '/bottles?userId=' . $uid);
        assertTrue($res['error'] === null && $res['status'] === 200, 'dist request failed');
        $bottles = parseHTMLBottles($res['body']);
        foreach ($bottles as $b) {
            $age = $maxId - (int)$b['id'];
            if ($age < 0) {
                $age = 0;
            }
            if ($age < 1000) {
                $tierHits[0]++;
            } elseif ($age < 10000) {
                $tierHits[1]++;
            } elseif ($age < 100000) {
                $tierHits[2]++;
            } else {
                $tierHits[3]++;
            }
            $collected++;
        }
    }
    echo "  [3] Recency distribution ($collected impressions across $totalN bottles):\n";
    $labels = array('Tier 0 (newest 1k)', 'Tier 1 (1k..10k)', 'Tier 2 (10k..100k)', 'Tier 3 (100k..N)');
    $prevProb = 0.0;
    $hasPrev = false;
    for ($i = 0; $i < 4; $i++) {
        if ($tierSizes[$i] === 0) {
            continue;
        }
        $share = ($tierHits[$i] / $collected) * 100.0;
        $perBottle = $tierHits[$i] / ((float)$collected * (float)$tierSizes[$i]);
        echo sprintf("      %-20s size=%7d hits=%6d share=%5.2f%% per-bottle=%.3e\n",
            $labels[$i], $tierSizes[$i], $tierHits[$i], $share, $perBottle);
        if ($hasPrev && $perBottle >= $prevProb) {
            failAndExit('recency probability not strictly decreasing at tier ' . $i);
        }
        $prevProb = $perBottle;
        $hasPrev = true;
    }

    // 5. Cross-node realtime sync check
    if ($tCount >= 2) {
        $payload = json_encode(array('senderId' => 777777, 'content' => 'sync-probe-php5'));
        $post = httpRequest($targets[0] . '/api/bottles', 'POST', $payload, array('Content-Type: application/json'));
        assertTrue($post['error'] === null && $post['status'] === 201, 'sync probe POST failed: ' . $post['status'] . ' ' . $post['body']);
        $created = json_decode($post['body'], true);
        $newId = (int)$created['id'];

        $start = microtime(true);
        $synced = false;
        while ((microtime(true) - $start) < 2.0) {
            $sr = httpRequest($targets[1] . '/stats');
            if ($sr['error'] === null && $sr['status'] === 200) {
                $st2 = json_decode($sr['body'], true);
                if (is_array($st2) && (int)$st2['maxID'] >= $newId) {
                    $syncMs = (int)round((microtime(true) - $start) * 1000.0);
                    echo "  [4] Cross-node sync: inserted id=$newId on node0 -> visible on node1 in {$syncMs}ms\n";
                    $synced = true;
                    break;
                }
            }
            usleep(25000);
        }
        assertTrue($synced, 'cross-node sync timeout for id=' . $newId);
    }

    echo "  PASS: all functional, concurrency, statistical, and sync checks passed!\n";
}

function summarizeResults($label, $tmpDir, $workers, $elapsed)
{
    $totalOk = 0;
    $totalErr = 0;
    $totalNon200 = 0;
    $totalBytes = 0;
    $clientLats = array();
    $serverLats = array();

    for ($i = 0; $i < $workers; $i++) {
        $file = $tmpDir . '/w' . $i . '.json';
        if (!file_exists($file)) {
            continue;
        }
        $data = json_decode(file_get_contents($file), true);
        if (!is_array($data)) {
            continue;
        }
        $totalOk += (int)$data['ok'];
        $totalErr += (int)$data['err'];
        $totalNon200 += (int)$data['non200'];
        $totalBytes += (int)$data['bytes'];
        foreach ($data['clat'] as $v) {
            $clientLats[] = (float)$v;
        }
        foreach ($data['slat'] as $v) {
            $serverLats[] = (float)$v;
        }
    }
    rrmdir($tmpDir);

    sort($clientLats);
    sort($serverLats);
    $qps = $elapsed > 0 ? ($totalOk / $elapsed) : 0.0;
    $mbps = $elapsed > 0 ? ($totalBytes / (1024.0 * 1024.0) / $elapsed) : 0.0;

    echo sprintf("  Elapsed:  %.2fs\n", $elapsed);
    echo sprintf("  Requests: %d (errors=%d, non200=%d)\n", $totalOk, $totalErr, $totalNon200);
    echo sprintf("  QPS:      %.1f req/s (%.2f MB/s body)\n", $qps, $mbps);
    if (!empty($clientLats)) {
        echo sprintf(
            "  Client:   avg=%.2fms  p50=%.2fms  p90=%.2fms  p95=%.2fms  p99=%.2fms  max=%.2fms\n",
            avgArr($clientLats), pctArr($clientLats, 0.50), pctArr($clientLats, 0.90),
            pctArr($clientLats, 0.95), pctArr($clientLats, 0.99), $clientLats[count($clientLats) - 1]
        );
    }
    if (!empty($serverLats)) {
        echo sprintf(
            "  Server:   avg=%.2fms  p50=%.2fms  p90=%.2fms  p95=%.2fms  p99=%.2fms  max=%.2fms  (X-Server-Time-Ms)\n",
            avgArr($serverLats), pctArr($serverLats, 0.50), pctArr($serverLats, 0.90),
            pctArr($serverLats, 0.95), pctArr($serverLats, 0.99), $serverLats[count($serverLats) - 1]
        );
    }
}

function avgArr($arr)
{
    $c = count($arr);
    if ($c === 0) {
        return 0.0;
    }
    return array_sum($arr) / $c;
}

function pctArr($sorted, $p)
{
    $c = count($sorted);
    if ($c === 0) {
        return 0.0;
    }
    $idx = (int)floor(($c - 1) * $p);
    return $sorted[$idx];
}

function runHttpBench($opts)
{
    $targets = parseTargets($opts);
    $workers = isset($opts['workers']) ? (int)$opts['workers'] : 16;
    $duration = isset($opts['duration']) ? (float)$opts['duration'] : 10.0;
    $users = isset($opts['users']) ? (int)$opts['users'] : 10000;

    echo "=== HTTP BENCH (targets=" . implode(',', $targets) . " workers=$workers duration={$duration}s users=$users) ===\n";

    $tmpDir = sys_get_temp_dir() . '/drift_hbench_' . getmypid() . '_' . mt_rand(1000, 9999);
    @mkdir($tmpDir, 0755, true);

    $tCount = count($targets);
    $startWall = microtime(true);
    $stopAt = $startWall + $duration;
    $pids = array();

    for ($w = 0; $w < $workers; $w++) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            mt_srand((int)(microtime(true) * 1000000) ^ ($w * 7919) ^ getmypid());
            $ok = 0;
            $err = 0;
            $non200 = 0;
            $bytes = 0;
            $clat = array();
            $slat = array();
            $idx = $w % $tCount;

            while (microtime(true) < $stopAt) {
                $uid = mt_rand(1, $users);
                $url = $targets[$idx] . '/bottles?userId=' . $uid;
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
                    $slat[] = (float)$res['headers']['x-server-time-ms'];
                }
            }
            file_put_contents($tmpDir . '/w' . $w . '.json', json_encode(array(
                'ok' => $ok,
                'err' => $err,
                'non200' => $non200,
                'bytes' => $bytes,
                'clat' => $clat,
                'slat' => $slat,
            )));
            exit(0);
        }
        $pids[] = $pid;
    }
    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
    }
    $elapsed = microtime(true) - $startWall;
    summarizeResults('HTTP BENCH', $tmpDir, $workers, $elapsed);
}

// --- Pure PHP 5 FastCGI binary protocol client ---

function fcgiPacket($type, $requestId, $content)
{
    $clen = strlen($content);
    $padLen = (8 - ($clen % 8)) % 8;
    $header = pack('CCnnCC', 1, (int)$type, (int)$requestId, $clen, $padLen, 0);
    if ($padLen > 0) {
        return $header . $content . str_repeat("\0", $padLen);
    }
    return $header . $content;
}

function fcgiEncodeNV($name, $value)
{
    $nlen = strlen($name);
    $vlen = strlen($value);
    $out = '';
    if ($nlen < 128) {
        $out .= pack('C', $nlen);
    } else {
        $out .= pack('N', $nlen | 0x80000000);
    }
    if ($vlen < 128) {
        $out .= pack('C', $vlen);
    } else {
        $out .= pack('N', $vlen | 0x80000000);
    }
    return $out . $name . $value;
}

function fcgiReadExact($fp, $len)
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

function fcgiGet($addr, $scriptFilename, $userId, $timeout = 10.0)
{
    $target = (strpos($addr, 'unix://') === 0 || strpos($addr, 'tcp://') === 0)
        ? $addr
        : ('tcp://' . $addr);
    $errno = 0;
    $errstr = '';
    $fp = @stream_socket_client($target, $errno, $errstr, $timeout);
    if (!$fp) {
        return array('error' => 'fcgi connect: ' . $errstr, 'status' => 0, 'server_ms' => null, 'bytes' => 0, 'valid' => false);
    }
    stream_set_timeout($fp, (int)ceil($timeout));

    $reqId = 1;
    $beginBody = pack('nC', 1, 0) . "\0\0\0\0\0"; // FCGI_RESPONDER, flags=0
    $qs = 'userId=' . (int)$userId;
    $paramsArr = array(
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
    );
    $paramsData = '';
    foreach ($paramsArr as $k => $v) {
        $paramsData .= fcgiEncodeNV($k, $v);
    }

    $packet = fcgiPacket(1, $reqId, $beginBody)
        . fcgiPacket(4, $reqId, $paramsData)
        . fcgiPacket(4, $reqId, '')
        . fcgiPacket(5, $reqId, '');
    fwrite($fp, $packet);

    $stdout = '';
    $stderr = '';
    while (true) {
        $hdr = fcgiReadExact($fp, 8);
        if ($hdr === false) {
            fclose($fp);
            return array('error' => 'fcgi unexpected EOF', 'status' => 0, 'server_ms' => null, 'bytes' => 0, 'valid' => false);
        }
        $u = unpack('Cver/Ctype/nrid/nclen/Cplen/Crsv', $hdr);
        $clen = (int)$u['clen'];
        $plen = (int)$u['plen'];
        $content = ($clen > 0) ? fcgiReadExact($fp, $clen) : '';
        if ($content === false) {
            fclose($fp);
            return array('error' => 'fcgi truncated content', 'status' => 0, 'server_ms' => null, 'bytes' => 0, 'valid' => false);
        }
        if ($plen > 0) {
            fcgiReadExact($fp, $plen);
        }
        $type = (int)$u['type'];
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
        return array('error' => 'fcgi bad CGI response: ' . substr($stderr . $stdout, 0, 120), 'status' => 0, 'server_ms' => null, 'bytes' => 0, 'valid' => false);
    }
    $head = substr($stdout, 0, $sep);
    $body = substr($stdout, $sep + 4);
    $status = 200;
    $serverMs = null;
    foreach (explode("\r\n", $head) as $line) {
        if (stripos($line, 'Status:') === 0) {
            if (preg_match('/Status:\s*(\d+)/i', $line, $m)) {
                $status = (int)$m[1];
            }
        } elseif (stripos($line, 'X-Server-Time-Ms:') === 0) {
            $serverMs = (float)trim(substr($line, strlen('X-Server-Time-Ms:')));
        }
    }
    $valid = (strpos($body, '<li data-id="') !== false);
    return array(
        'error' => null,
        'status' => $status,
        'server_ms' => $serverMs,
        'bytes' => strlen($body),
        'valid' => $valid,
    );
}

function runFcgiBench($opts)
{
    $addr = isset($opts['fcgi-addr']) ? $opts['fcgi-addr'] : '127.0.0.1:19001';
    $script = isset($opts['script']) ? $opts['script'] : (dirname(dirname(__FILE__)) . '/public/index.php');
    $workers = isset($opts['workers']) ? (int)$opts['workers'] : 16;
    $duration = isset($opts['duration']) ? (float)$opts['duration'] : 10.0;
    $users = isset($opts['users']) ? (int)$opts['users'] : 10000;

    echo "=== FASTCGI BENCH (addr=$addr workers=$workers duration={$duration}s users=$users) ===\n";

    // Quick smoke request before forking
    $smoke = fcgiGet($addr, $script, 42);
    if ($smoke['error'] !== null || $smoke['status'] !== 200 || !$smoke['valid']) {
        failAndExit('FastCGI smoke check failed: ' . json_encode($smoke));
    }

    // Short warmup
    for ($i = 0; $i < 20; $i++) {
        fcgiGet($addr, $script, mt_rand(1, $users));
    }

    $tmpDir = sys_get_temp_dir() . '/drift_fbench_' . getmypid() . '_' . mt_rand(1000, 9999);
    @mkdir($tmpDir, 0755, true);

    $startWall = microtime(true);
    $stopAt = $startWall + $duration;
    $pids = array();

    for ($w = 0; $w < $workers; $w++) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            mt_srand((int)(microtime(true) * 1000000) ^ ($w * 7919) ^ getmypid());
            $ok = 0;
            $err = 0;
            $non200 = 0;
            $bytes = 0;
            $clat = array();
            $slat = array();

            while (microtime(true) < $stopAt) {
                $uid = mt_rand(1, $users);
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
                $bytes += (int)$res['bytes'];
                $clat[] = $dt;
                if ($res['server_ms'] !== null) {
                    $slat[] = (float)$res['server_ms'];
                }
            }
            file_put_contents($tmpDir . '/w' . $w . '.json', json_encode(array(
                'ok' => $ok,
                'err' => $err,
                'non200' => $non200,
                'bytes' => $bytes,
                'clat' => $clat,
                'slat' => $slat,
            )));
            exit(0);
        }
        $pids[] = $pid;
    }
    foreach ($pids as $pid) {
        pcntl_waitpid($pid, $status);
    }
    $elapsed = microtime(true) - $startWall;
    summarizeResults('FASTCGI BENCH', $tmpDir, $workers, $elapsed);
}
