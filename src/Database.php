<?php

class Database
{
    private $driver;
    private $pdo;

    public function __construct($driver, $dsn, $user = '', $pass = '', $persistent = false)
    {
        $this->driver = strtolower((string)$driver);
        $options = array(
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        );
        if ($persistent) {
            $options[PDO::ATTR_PERSISTENT] = true;
        }

        if ($this->driver === 'sqlite') {
            $path = (string)$dsn;
            if (strpos($path, 'sqlite:') === 0) {
                $path = substr($path, 7);
            }
            if ($path !== ':memory:') {
                $dir = dirname($path);
                if ($dir !== '' && $dir !== '.' && !is_dir($dir)) {
                    @mkdir($dir, 0755, true);
                }
            }
            $this->pdo = new PDO('sqlite:' . $path, null, null, $options);
            $this->pdo->exec('PRAGMA journal_mode=WAL;');
            $this->pdo->exec('PRAGMA synchronous=NORMAL;');
            $this->pdo->exec('PRAGMA busy_timeout=10000;');
            $this->pdo->exec('PRAGMA cache_size=-65536;');
            $this->pdo->exec('PRAGMA temp_store=MEMORY;');
        } elseif ($this->driver === 'mysql') {
            $options[PDO::ATTR_EMULATE_PREPARES] = false;
            $this->pdo = new PDO((string)$dsn, (string)$user, (string)$pass, $options);
        } else {
            throw new InvalidArgumentException('Unsupported DB driver: ' . $this->driver);
        }
    }

    public function getDriver()
    {
        return $this->driver;
    }

    public function initSchema()
    {
        if ($this->driver === 'sqlite') {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS bottle (' .
                'id INTEGER PRIMARY KEY AUTOINCREMENT,' .
                'sender_id INTEGER NOT NULL,' .
                'content TEXT NOT NULL,' .
                'send_time INTEGER NOT NULL)'
            );
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS user_recent (' .
                'user_id INTEGER PRIMARY KEY,' .
                'ver INTEGER NOT NULL,' .
                'data BLOB NOT NULL)'
            );
        } else {
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS bottle (' .
                'id INT UNSIGNED NOT NULL AUTO_INCREMENT,' .
                'sender_id INT NOT NULL,' .
                'content VARCHAR(120) NOT NULL,' .
                'send_time INT NOT NULL,' .
                'PRIMARY KEY (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS user_recent (' .
                'user_id INT NOT NULL,' .
                'ver INT UNSIGNED NOT NULL,' .
                'data VARBINARY(86) NOT NULL,' .
                'PRIMARY KEY (user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );
        }
    }

    public function insertOne($senderId, $content, $sendTime)
    {
        $maxTries = 10;
        for ($i = 0; $i < $maxTries; $i++) {
            try {
                $stmt = $this->pdo->prepare(
                    'INSERT INTO bottle (sender_id, content, send_time) VALUES (?, ?, ?)'
                );
                $stmt->execute(array((int)$senderId, (string)$content, (int)$sendTime));
                return (int)$this->pdo->lastInsertId();
            } catch (PDOException $e) {
                if ($this->isRetryableBusy($e) && $i < $maxTries - 1) {
                    usleep(mt_rand(500, 3000));
                    continue;
                }
                throw $e;
            }
        }
        return 0;
    }

    public function batchInsert($bottles)
    {
        $total = count($bottles);
        if ($total === 0) {
            return 0;
        }
        if ($this->driver === 'sqlite') {
            $txSize = 50000;
            $inserted = 0;
            for ($start = 0; $start < $total; $start += $txSize) {
                $end = $start + $txSize;
                if ($end > $total) {
                    $end = $total;
                }
                $this->pdo->beginTransaction();
                try {
                    $stmt = $this->pdo->prepare(
                        'INSERT INTO bottle (sender_id, content, send_time) VALUES (?, ?, ?)'
                    );
                    for ($i = $start; $i < $end; $i++) {
                        $b = $bottles[$i];
                        $stmt->execute(array((int)$b['sender_id'], (string)$b['content'], (int)$b['send_time']));
                    }
                    $this->pdo->commit();
                    $inserted += ($end - $start);
                } catch (Exception $e) {
                    if ($this->pdo->inTransaction()) {
                        $this->pdo->rollBack();
                    }
                    throw $e;
                }
            }
            return $inserted;
        }

        $batchSize = 2000;
        $inserted = 0;
        for ($start = 0; $start < $total; $start += $batchSize) {
            $end = $start + $batchSize;
            if ($end > $total) {
                $end = $total;
            }
            $placeholders = array();
            $params = array();
            for ($i = $start; $i < $end; $i++) {
                $b = $bottles[$i];
                $placeholders[] = '(?,?,?)';
                $params[] = (int)$b['sender_id'];
                $params[] = (string)$b['content'];
                $params[] = (int)$b['send_time'];
            }
            $sql = 'INSERT INTO bottle (sender_id, content, send_time) VALUES ' . implode(',', $placeholders);
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $inserted += ($end - $start);
        }
        return $inserted;
    }

    public function fetchAfterId($lastId, $limit)
    {
        $limit = (int)$limit;
        if ($limit <= 0) {
            $limit = 20000;
        }
        $stmt = $this->pdo->prepare(
            'SELECT id, sender_id, content, send_time FROM bottle WHERE id > ? ORDER BY id ASC LIMIT ?'
        );
        $stmt->bindValue(1, (int)$lastId, PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getByIds($ids)
    {
        $out = array();
        $clean = array();
        foreach ($ids as $id) {
            $clean[(int)$id] = (int)$id;
        }
        if (empty($clean)) {
            return $out;
        }
        $vals = array_values($clean);
        $chunks = array_chunk($vals, 500);
        foreach ($chunks as $part) {
            $ph = implode(',', array_fill(0, count($part), '?'));
            $stmt = $this->pdo->prepare(
                'SELECT id, sender_id, content, send_time FROM bottle WHERE id IN (' . $ph . ')'
            );
            $stmt->execute($part);
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $out[(int)$row['id']] = array(
                    'id' => (int)$row['id'],
                    'sender_id' => (int)$row['sender_id'],
                    'send_time' => (int)$row['send_time'],
                    'content' => (string)$row['content'],
                );
            }
        }
        return $out;
    }

    public function fetchRecentEligible($userId, $excludeMap, $limit)
    {
        $limit = (int)$limit;
        if ($limit <= 0) {
            return array();
        }
        $params = array((int)$userId);
        $sql = 'SELECT id, sender_id, content, send_time FROM bottle WHERE sender_id != ?';
        if (!empty($excludeMap)) {
            $exIds = array_keys($excludeMap);
            $ph = implode(',', array_fill(0, count($exIds), '?'));
            $sql .= ' AND id NOT IN (' . $ph . ')';
            foreach ($exIds as $eid) {
                $params[] = (int)$eid;
            }
        }
        $sql .= ' ORDER BY id DESC LIMIT ?';
        $params[] = $limit;

        $stmt = $this->pdo->prepare($sql);
        $pos = 1;
        foreach ($params as $v) {
            $stmt->bindValue($pos, (int)$v, PDO::PARAM_INT);
            $pos++;
        }
        $stmt->execute();
        $rows = array();
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $rows[] = array(
                'id' => (int)$row['id'],
                'sender_id' => (int)$row['sender_id'],
                'send_time' => (int)$row['send_time'],
                'content' => (string)$row['content'],
            );
        }
        return $rows;
    }

    public function getMaxId()
    {
        $stmt = $this->pdo->query('SELECT MAX(id) AS max_id FROM bottle');
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['max_id'] === null) {
            return 0;
        }
        return (int)$row['max_id'];
    }

    public function countBottles()
    {
        $stmt = $this->pdo->query('SELECT COUNT(*) AS cnt FROM bottle');
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['cnt'] === null) {
            return 0;
        }
        return (int)$row['cnt'];
    }

    public function getUserRecent($userId)
    {
        $maxTries = 10;
        for ($i = 0; $i < $maxTries; $i++) {
            try {
                $stmt = $this->pdo->prepare('SELECT ver, data FROM user_recent WHERE user_id = ?');
                $stmt->execute(array((int)$userId));
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$row) {
                    return null;
                }
                return array(
                    'ver' => (int)$row['ver'],
                    'data' => (string)$row['data'],
                );
            } catch (PDOException $e) {
                if ($this->isRetryableBusy($e) && $i < $maxTries - 1) {
                    usleep(mt_rand(500, 3000));
                    continue;
                }
                throw $e;
            }
        }
        return null;
    }

    public function casUserRecent($userId, $expectedVer, $newVer, $data)
    {
        $maxTries = 12;
        for ($i = 0; $i < $maxTries; $i++) {
            try {
                if ((int)$expectedVer === 0) {
                    if ($this->driver === 'sqlite') {
                        $sql = 'INSERT OR IGNORE INTO user_recent (user_id, ver, data) VALUES (?, ?, ?)';
                    } else {
                        $sql = 'INSERT IGNORE INTO user_recent (user_id, ver, data) VALUES (?, ?, ?)';
                    }
                    $stmt = $this->pdo->prepare($sql);
                    $stmt->bindValue(1, (int)$userId, PDO::PARAM_INT);
                    $stmt->bindValue(2, (int)$newVer, PDO::PARAM_INT);
                    $stmt->bindValue(3, (string)$data, PDO::PARAM_LOB);
                    $stmt->execute();
                    return $stmt->rowCount() > 0;
                }

                $stmt = $this->pdo->prepare(
                    'UPDATE user_recent SET ver = ?, data = ? WHERE user_id = ? AND ver = ?'
                );
                $stmt->bindValue(1, (int)$newVer, PDO::PARAM_INT);
                $stmt->bindValue(2, (string)$data, PDO::PARAM_LOB);
                $stmt->bindValue(3, (int)$userId, PDO::PARAM_INT);
                $stmt->bindValue(4, (int)$expectedVer, PDO::PARAM_INT);
                $stmt->execute();
                return $stmt->rowCount() > 0;
            } catch (PDOException $e) {
                if ($this->isRetryableBusy($e) && $i < $maxTries - 1) {
                    usleep(mt_rand(500, 3000));
                    continue;
                }
                throw $e;
            }
        }
        return false;
    }

    private function isRetryableBusy($e)
    {
        $msg = strtolower((string)$e->getMessage());
        return (strpos($msg, 'locked') !== false || strpos($msg, 'busy') !== false);
    }
}
