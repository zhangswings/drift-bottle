<?php

declare(strict_types=1);

namespace DriftBottle\Storage;

use DriftBottle\Config\DbDriver;
use DriftBottle\Domain\Bottle;
use PDO;
use PDOException;

final class Database
{
    private readonly PDO $pdo;

    public function __construct(
        public readonly DbDriver $driver,
        string $dsn,
        string $user = '',
        string $pass = '',
        bool $persistent = false,
    ) {
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ];
        if ($persistent) {
            $options[PDO::ATTR_PERSISTENT] = true;
        }

        if ($this->driver === DbDriver::Sqlite) {
            $path = str_starts_with($dsn, 'sqlite:') ? substr($dsn, 7) : $dsn;
            if ($path !== ':memory:') {
                $dir = dirname($path);
                if ($dir !== '' && $dir !== '.' && !is_dir($dir)) {
                    @mkdir($dir, 0755, true);
                }
            }
            $this->pdo = PDO::connect('sqlite:' . $path, null, null, $options);
            $this->pdo->exec('PRAGMA journal_mode=WAL;');
            $this->pdo->exec('PRAGMA synchronous=NORMAL;');
            $this->pdo->exec('PRAGMA busy_timeout=10000;');
            $this->pdo->exec('PRAGMA cache_size=-65536;');
            $this->pdo->exec('PRAGMA temp_store=MEMORY;');
        } else {
            $options[PDO::ATTR_EMULATE_PREPARES] = false;
            $this->pdo = PDO::connect($dsn, $user, $pass, $options);
        }
    }

    public function nativeClass(): string
    {
        return $this->pdo::class;
    }

    public function initSchema(): void
    {
        if ($this->driver === DbDriver::Sqlite) {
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
            return;
        }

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

    public function insertOne(int $senderId, string $content, int $sendTime): int
    {
        $maxTries = 10;
        for ($i = 0; $i < $maxTries; $i++) {
            try {
                $stmt = $this->pdo->prepare(
                    'INSERT INTO bottle (sender_id, content, send_time) VALUES (?, ?, ?)'
                );
                $stmt->execute([$senderId, $content, $sendTime]);
                return (int) $this->pdo->lastInsertId();
            } catch (PDOException $e) {
                if ($this->isRetryableBusy($e) && $i < $maxTries - 1) {
                    usleep(random_int(500, 3000));
                    continue;
                }
                throw $e;
            }
        }
        return 0;
    }

    /**
     * @param list<array{sender_id: int, content: string, send_time: int}> $bottles
     */
    public function batchInsert(array $bottles): int
    {
        $total = count($bottles);
        if ($total === 0) {
            return 0;
        }

        if ($this->driver === DbDriver::Sqlite) {
            $txSize = 50000;
            $inserted = 0;
            for ($start = 0; $start < $total; $start += $txSize) {
                $end = min($total, $start + $txSize);
                $this->pdo->beginTransaction();
                try {
                    $stmt = $this->pdo->prepare(
                        'INSERT INTO bottle (sender_id, content, send_time) VALUES (?, ?, ?)'
                    );
                    for ($i = $start; $i < $end; $i++) {
                        $b = $bottles[$i];
                        $stmt->execute([$b['sender_id'], $b['content'], $b['send_time']]);
                    }
                    $this->pdo->commit();
                    $inserted += ($end - $start);
                } catch (\Throwable $e) {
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
            $end = min($total, $start + $batchSize);
            $placeholders = [];
            $params = [];
            for ($i = $start; $i < $end; $i++) {
                $b = $bottles[$i];
                $placeholders[] = '(?,?,?)';
                $params[] = $b['sender_id'];
                $params[] = $b['content'];
                $params[] = $b['send_time'];
            }
            $sql = 'INSERT INTO bottle (sender_id, content, send_time) VALUES ' . implode(',', $placeholders);
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $inserted += ($end - $start);
        }
        return $inserted;
    }

    /**
     * @return list<array{id: int|string, sender_id: int|string, content: string, send_time: int|string}>
     */
    public function fetchAfterId(int $lastId, int $limit = 20000): array
    {
        if ($limit <= 0) {
            $limit = 20000;
        }
        $stmt = $this->pdo->prepare(
            'SELECT id, sender_id, content, send_time FROM bottle WHERE id > ? ORDER BY id ASC LIMIT ?'
        );
        $stmt->bindValue(1, $lastId, PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();
        /** @var list<array{id: int|string, sender_id: int|string, content: string, send_time: int|string}> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param list<int> $ids
     * @return array<int, Bottle>
     */
    public function getByIds(array $ids): array
    {
        $out = [];
        $unique = array_values(array_unique(array_map('intval', $ids)));
        if ($unique === []) {
            return $out;
        }

        foreach (array_chunk($unique, 500) as $part) {
            $ph = implode(',', array_fill(0, count($part), '?'));
            $stmt = $this->pdo->prepare(
                "SELECT id, sender_id, content, send_time FROM bottle WHERE id IN ({$ph})"
            );
            $stmt->execute($part);
            while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                $id = (int) $row['id'];
                $out[$id] = new Bottle(
                    id: $id,
                    senderId: (int) $row['sender_id'],
                    sendTime: (int) $row['send_time'],
                    content: (string) $row['content'],
                );
            }
        }
        return $out;
    }

    /**
     * @param array<int, true> $excludeMap
     * @return list<Bottle>
     */
    public function fetchRecentEligible(int $userId, array $excludeMap, int $limit): array
    {
        if ($limit <= 0) {
            return [];
        }
        $params = [$userId];
        $sql = 'SELECT id, sender_id, content, send_time FROM bottle WHERE sender_id != ?';
        if ($excludeMap !== []) {
            $exIds = array_keys($excludeMap);
            $ph = implode(',', array_fill(0, count($exIds), '?'));
            $sql .= " AND id NOT IN ({$ph})";
            foreach ($exIds as $eid) {
                $params[] = (int) $eid;
            }
        }
        $sql .= ' ORDER BY id DESC LIMIT ?';
        $params[] = $limit;

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $idx => $val) {
            $stmt->bindValue($idx + 1, $val, PDO::PARAM_INT);
        }
        $stmt->execute();

        $rows = [];
        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $rows[] = new Bottle(
                id: (int) $row['id'],
                senderId: (int) $row['sender_id'],
                sendTime: (int) $row['send_time'],
                content: (string) $row['content'],
            );
        }
        return $rows;
    }

    public function getMaxId(): int
    {
        $row = $this->pdo->query('SELECT MAX(id) AS max_id FROM bottle')->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || $row['max_id'] === null) {
            return 0;
        }
        return (int) $row['max_id'];
    }

    public function countBottles(): int
    {
        $row = $this->pdo->query('SELECT COUNT(*) AS cnt FROM bottle')->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || $row['cnt'] === null) {
            return 0;
        }
        return (int) $row['cnt'];
    }

    /**
     * @return array{ver: int, data: string}|null
     */
    public function getUserRecent(int $userId): ?array
    {
        $maxTries = 10;
        for ($i = 0; $i < $maxTries; $i++) {
            try {
                $stmt = $this->pdo->prepare('SELECT ver, data FROM user_recent WHERE user_id = ?');
                $stmt->execute([$userId]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!is_array($row)) {
                    return null;
                }
                return [
                    'ver' => (int) $row['ver'],
                    'data' => (string) $row['data'],
                ];
            } catch (PDOException $e) {
                if ($this->isRetryableBusy($e) && $i < $maxTries - 1) {
                    usleep(random_int(500, 3000));
                    continue;
                }
                throw $e;
            }
        }
        return null;
    }

    public function casUserRecent(int $userId, int $expectedVer, int $newVer, string $data): bool
    {
        $maxTries = 12;
        for ($i = 0; $i < $maxTries; $i++) {
            try {
                if ($expectedVer === 0) {
                    $sql = match ($this->driver) {
                        DbDriver::Sqlite => 'INSERT OR IGNORE INTO user_recent (user_id, ver, data) VALUES (?, ?, ?)',
                        DbDriver::Mysql => 'INSERT IGNORE INTO user_recent (user_id, ver, data) VALUES (?, ?, ?)',
                    };
                    $stmt = $this->pdo->prepare($sql);
                    $stmt->bindValue(1, $userId, PDO::PARAM_INT);
                    $stmt->bindValue(2, $newVer, PDO::PARAM_INT);
                    $stmt->bindValue(3, $data, PDO::PARAM_LOB);
                    $stmt->execute();
                    return $stmt->rowCount() > 0;
                }

                $stmt = $this->pdo->prepare(
                    'UPDATE user_recent SET ver = ?, data = ? WHERE user_id = ? AND ver = ?'
                );
                $stmt->bindValue(1, $newVer, PDO::PARAM_INT);
                $stmt->bindValue(2, $data, PDO::PARAM_LOB);
                $stmt->bindValue(3, $userId, PDO::PARAM_INT);
                $stmt->bindValue(4, $expectedVer, PDO::PARAM_INT);
                $stmt->execute();
                return $stmt->rowCount() > 0;
            } catch (PDOException $e) {
                if ($this->isRetryableBusy($e) && $i < $maxTries - 1) {
                    usleep(random_int(500, 3000));
                    continue;
                }
                throw $e;
            }
        }
        return false;
    }

    private function isRetryableBusy(PDOException $e): bool
    {
        $msg = strtolower($e->getMessage());
        return str_contains($msg, 'locked') || str_contains($msg, 'busy');
    }
}
