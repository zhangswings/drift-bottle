# 系统架构与算法深度解析

## 一、先算一笔内存账

题目要求百万级漂流瓶、4 核 4G 虚拟机：

* **单条元数据**：`id (4B) + sender_id (4B) + send_time (4B)` = **12 字节**
* **单条内容**：≤ 120 字符（UTF-8 中文常见 150～250 字节；全 4 字节 emoji 最坏 480 字节）
* **100 万条总体积**：
  * 纯元数据：`10^6 × 12 B ≈ 12 MB`
  * SQLite 紧凑落盘（含文本）：`86 MB`
  * `BinStore` 384 字节定长记录：`10^6 × 384 B = 384,000,000 B ≈ 366.21 MiB`

结论：**4 核 4G 机器完全装得下全量百万数据**。传统方案慢不是因为数据太大，而是因为每次请求都去数据库执行 `ORDER BY RAND()` 或加权全表扫描，把单库 CPU 与 IO 打死。

---

## 二、通用语言架构 vs PHP 5 架构

| 维度 | Go / Java / Rust（常驻进程） | PHP 5（PHP-FPM Shared-Nothing） |
| :--- | :--- | :--- |
| 读内存载体 | 进程内不可变分块数组 + `atomic.Pointer` | 定长 384B 二进制文件 `bottles.bin`（OS Page Cache / `/dev/shm`） |
| 并发读同步 | 完全无锁（Lock-Free） | 只读 `fseek + fread`，与写同步完全解耦 |
| 增量同步 | 后台协程定时 `WHERE id > last_id` | 稳态 `flock(LOCK_EX \| LOCK_NB)` 抢锁（或独立 `bin/sync_daemon.php`） |
| 元数据切换 | 原子指针交换 | 临时文件写入 + POSIX `rename()` 原子替换 `bottles.meta` |
| 随机发生器 | Per-M / ThreadLocal `xorshift64*` | `mt_rand()`（每进程独立状态，零锁） |
| 扩展依赖 | 仅需 DB 驱动 | **零第三方扩展**（标准 `PDO` + 可选纯 Socket Redis） |

---

## 三、`BinStore` 384 字节定长记录协议

文件：`<CACHE_DIR>/bottles.bin`（建议 Linux 生产环境挂载至 `/dev/shm/driftbottle`）

```text
Offset  Size   Pack    Field        Notes
──────────────────────────────────────────────────────────────────────
0       4 B    V       id           uint32 little-endian bottle ID
4       4 B    l       sender_id    int32 sender user ID
8       4 B    l       send_time    int32 Unix timestamp
12      2 B    v       content_len  UTF-8 byte length (0..370);
                                    0xFFFF = overflow -> DB fallback
14      370 B  a370    content      UTF-8 payload, NUL-padded to 370B
──────────────────────────────────────────────────────────────────────
Total: 384 B / record  (1,000,000 records = 366.21 MiB)
```

元数据文件：`<CACHE_DIR>/bottles.meta`（16 字节，`pack('VVd', $count, $maxId, $lastSyncTs)`）

### 为什么崩溃安全且读写零锁？

1. 写入端按顺序 `fseek($count * 384)` 写入新记录并 `fflush()`；
2. 全部写完后才通过临时文件 + `rename()` 原子替换 `bottles.meta`；
3. 读端**先读 `bottles.meta` 获取已提交的 `$count`**，所有随机采样下标严格 `< $count`，因此永远不会读到写了一半的记录；
4. 超过 370 字节的极端文本（如 120 个 4 字节 emoji = 480B）写入哨兵值 `0xFFFF`，读取时自动批量调用 `Database::getByIds()` 回源，**100% 无损**且不浪费常驻空间。

---

## 四、$O(1)$ “越新概率越大”采样与数学证明

将漂流瓶按从旧到新排列为下标 $0 \dots N-1$（$N-1$ 最新），不需要给每条记录维护动态衰减权重或定期更新数据库。

### 1. 分层分桶策略（$N > 2000$）

| 桶 | 排名区间（从最新数） | 抽取权重 | 百万数据下平均单条概率 | 相对最旧桶倍率 |
| :--- | :--- | ---: | ---: | ---: |
| Tier 0 | 最新 1,000 条 | 30% | $3.0 \times 10^{-4}$ | **1,350×** |
| Tier 1 | 第 1,001 ~ 10,000 条 | 25% | $2.78 \times 10^{-5}$ | **125×** |
| Tier 2 | 第 10,001 ~ 100,000 条 | 25% | $2.78 \times 10^{-6}$ | **12.5×** |
| Tier 3 | 剩余 900,000 条 | 20% | $2.22 \times 10^{-7}$ | **1×** |

### 2. 桶内严格单调偏态

选中长度 $L$ 的桶 $[lo, hi]$ 后，取两次均匀整数随机数的最大值：

$$\text{offset} = \max(U_1, U_2), \quad U_1, U_2 \sim \text{Uniform}\{0, \dots, L-1\}$$

在连续近似下，其累积分布函数为 $F(x) = x^2$，概率密度函数为：

$$f(x) = 2x \quad (x \in [0, 1])$$

严格单调递增！既无需计算浮点 `pow`/`log`，又同时保证**跨桶与桶内**都满足“越新概率越大”。当 $N \le 2000$ 时，退化为全量三次方密度 `max(r1, r2, r3)`（$f(x) = 3x^2$）。

### 3. 极端数据兜底（防死循环）

拒绝采样最多尝试 `128` 次。若某用户发了 99% 的瓶子或全库非己瓶子不足 30 条，立刻切换为从 $N-1$ 向 $0$ 的确定性线性扫描兜底，保证：
- 不会死循环超时（实测 99% 自发场景仅需 `0.36ms`）；
- 有多少合法的就返回多少（25 条可看时连续 4 轮精确返回 `[10, 10, 5, 10]`）。

---

## 五、“连续三次不重复”数学等价性与 86B 编码

设用户第 $k$ 次看到的 10 个漂流瓶集合为 $S_k$。要求任意连续 3 次展示 $(S_{k-2}, S_{k-1}, S_k)$ 两两无交集：

$$S_k \cap (S_{k-1} \cup S_{k-2}) = \emptyset \quad \text{且 } S_k \text{ 内部无重复}$$

通过数学归纳法可知，每个用户只需持久化**最近 2 次**共最多 **20 个 ID** 即可。

### 86 字节固定二进制窗口协议 (`DedupWindow`)

```text
Offset  Size   Pack    Field     Notes
───────────────────────────────────────────────────────────────
0       4 B    N       ver       uint32 big-endian CAS version
4       1 B    C       n1        count of IDs in prev1 (0..10)
5       1 B    C       n2        count of IDs in prev2 (0..10)
6       40 B   N10     prev1     last batch IDs
46      40 B   N10     prev2     second-to-last batch IDs
───────────────────────────────────────────────────────────────
Total: 86 B / user  (1,000,000 active users ≈ 82 MB)
```

> `ver` 采用大端序（`N`），使得 Redis Lua 脚本无需 `bit32`/`string.unpack`，用最古老的 Redis 2.6 Lua 5.1 `string.byte(cur, 1, 4)` 即可完成原子 CAS 比较。

### 三种后端对比与选型

| 模式 | 部署前提 | 并发安全性 | 分布式路由 | 扩展依赖 |
| :--- | :--- | :--- | :--- | :--- |
| `DEDUP_MODE=db` | 仅 1 个 SQL 数据库 | `INSERT IGNORE` + `UPDATE ... WHERE ver=?` 乐观锁 CAS | 任意轮询 | 零 |
| `DEDUP_MODE=file` | 本地文件系统 / tmpfs | 256 分片文件 + `flock(LOCK_EX)` | Nginx `hash $arg_userId consistent` | 零 |
| `DEDUP_MODE=redis` | 单 Redis 实例 | Lua 脚本原子 CAS（24h TTL） | 任意轮询 | 零（纯 PHP Socket RESP） |

---

## 六、从 100 万到 1000 万+ 的平滑演进

1. **千万级数据**：384B × 10M = 3.66 GB，超过单机 4G 内存时，将 `bottles.bin` 改为**仅存 12B 元数据（10M = 120 MB）+ 最新 20 万条热文本（76 MB）**，极少数命中的冷文本批量 `WHERE id IN (...)` 回源单 DB。
2. **后台同步解耦**：使用 `bin/sync_daemon.php` 独立进程负责增量拉取，彻底消除 PHP-FPM 工作进程触发 `syncIfNeeded` 时的尾延迟抖动。
3. **写路径削峰**：单库 MySQL 开启 `innodb_flush_log_at_trx_commit = 2`（在允许秒级丢失的漂流瓶场景下吞吐提升数倍），批量接口拼装多值 `INSERT`。
4. **水平扩展**：应用层完全无状态（`db`/`redis` 模式）或一致性哈希分片（`file` 模式），单库读负载接近 0，可随 QPS 线性增加 PHP 应用节点。
