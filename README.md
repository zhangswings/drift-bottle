<p align="center">
  <img src="./docs/assets/banner.svg" alt="Drift Bottle PHP 5 High-Concurrency Solution" width="100%" />
</p>

<p align="center">
  <a href="https://github.com/zhangswings/drift-bottle/actions/workflows/ci.yml"><img src="https://github.com/zhangswings/drift-bottle/actions/workflows/ci.yml/badge.svg" alt="CI" /></a>
  <img src="https://img.shields.io/badge/PHP-5.3%20--%208.4-777bb4?logo=php&logoColor=white" alt="PHP 5.3 - 8.4" />
  <img src="https://img.shields.io/badge/PHP%208.4-JIT%20%2B%20Preload-8b5cf6?logo=php&logoColor=white" alt="PHP 8.4 JIT" />
  <img src="https://img.shields.io/badge/Go-1.24%20%7C%2058%2C339%20QPS-00add8?logo=go&logoColor=white" alt="Go 1.24" />
  <img src="https://img.shields.io/badge/Dataset-1M%20Rows%20Verified-0ea5e9" alt="1M Rows Verified" />
  <img src="https://img.shields.io/badge/License-MIT-f59e0b" alt="MIT License" />
</p>

<p align="center">
  <strong>简体中文</strong> · <a href="./README.en.md">English</a> · <a href="./php84/README.md">PHP 8.4 现代版</a> · <a href="./go/README.md">Go 1.24 极致版</a> · <a href="./docs/PROBLEM.md">完整原题</a> · <a href="./docs/ARCHITECTURE.md">架构与证明</a> · <a href="./docs/BENCHMARK.md">百万数据压测报告</a>
</p>

---

> **一道看似简单、实则直击高并发系统设计灵魂的经典面试/竞赛题**：
> 给定 **4 核 4G** 虚拟机、**百万级漂流瓶**、**只有一个数据库**、还要**支持多服务器分布式部署**。
>
> 本仓库一次性给出 **三个技术时代的完整 Production 级实现**（共享同一套 DB Schema、86B 滚动窗口协议与 HTTP 接口），全部通过 **100 万条数据验证与 GitHub Actions CI**：
>
> | 版本 | 目录 | 特色 | 1M 数据实测最高 QPS | 服务端 P50 | 倍率 (vs 200) |
> | :--- | :--- | :--- | ---: | ---: | ---: |
> | **经典 PHP 5 版** | `/`（根目录） | PHP 5.3–8.4 零扩展、`BinStore` 384B 二进制缓存 | **9,128.9** | `0.26ms` | **45.6×** |
> | **现代 PHP 8.4 版** | [`php84/`](./php84/README.md) | `PDO::connect`、属性钩子、非对称可见性、`Xoshiro256**`、256 分片哈希表、JIT+Preload | **7,748.8** (`file` 4w **+30%**) | `0.25ms` | **38.7×** |
> | **极致 Go 1.24 版** | [`go/`](./go/README.md) | 零 GC 分块内存池、`atomic.Pointer`、Cache-Line 对齐分片、0 allocs/op 采样 | **`58,339.4`** (`db` 10,700) | **`3µs`** | **`291.7×`** |

---

## 目录

- [一、完整原题](#一完整原题)
- [二、核心破题思路](#二核心破题思路)
- [三、系统架构](#三系统架构)
- [四、四大核心算法与工程设计](#四四大核心算法与工程设计)
- [五、100 万条数据实测压测报告](#五100-万条数据实测压测报告)
- [六、5 分钟快速上手](#六5-分钟快速上手)
- [七、生产环境部署](#七生产环境部署)
- [八、面试与竞赛 6 大避坑清单](#八面试与竞赛-6-大避坑清单)
- [九、文档与贡献](#九文档与贡献)

---

## 一、完整原题

### 功能描述
1. 一个漂流瓶包括三项内容：发送者 id（`int`），内容（文本格式，120 字符以内），发送时间（`int`）
2. 用户可以随时发送新的漂流瓶
3. 用户有一个查看漂流瓶的页面，每次打开页面就随机收到其他用户发送的 10 个漂流瓶，用户每次刷新会得到一批新的漂流瓶
4. 用户每次看到的漂流瓶都是随机的，同时越新发送的漂流瓶有越大的几率被其他用户随机到

### 实现要求
1. 不需要注册登录流程，直接在 url 上以 `userId=xxx` 来区分用户
2. 实现一个接口可以一次性模拟不同用户发送若干个漂流瓶，用于添加测试数据
3. 实现一个查看用户收到的漂流瓶的页面，页面上随机展示 10 个漂流瓶：
   - a) 每个漂流瓶的内容包括：发送者（显示 id），内容，发送时间，只需要展示出来数据就行
   - b) 展示的漂流瓶不能有自己发的
   - c) 同一个用户连续三次展示漂流瓶不能有重复的

### 性能要求
1. 展示漂流瓶的页面每次服务器运行时间不超过 **50ms**
2. 给定 **4 核 4G** 的虚拟机每秒可以执行展示页面的请求不少于 **200 次**
3. 漂流瓶总数量支持**百万级别**，**且只有一个数据库** *(原题手写补充条件)*
4. 代码需要支持**多服务器分布式部署**

### 输赢规则
在实现功能和达到性能要求的情况下，**执行效率越高，支持并发越高的方案获胜**。

> 完整需求拆解与验收矩阵见 [docs/PROBLEM.md](./docs/PROBLEM.md)。

---

## 二、核心破题思路

1. **先算内存账**：100 万条元数据（`id + sender_id + send_time`）仅 **12 MB**；包含文本的定长二进制文件仅 **366.21 MiB**。4 核 4G 机器完全放得下。
2. **彻底抛弃 `ORDER BY RAND()` 与每次查库**：百万数据下全表随机排序必超时，加上手写补充的 **“且只有一个数据库”**，分库分表无效——唯一解法是**单库只做持久化 + 批量写 + 增量同步，读路径彻底本地化**。
3. **攻克 PHP 5 的最大限制**：PHP-FPM 是无常驻共享内存的 **Shared-Nothing** 模型，也没有预装 `phpredis` / `swoole` / `apcu`。本方案用 **384 字节定长二进制文件 `BinStore`** 把百万数据放进 OS Page Cache（或 Linux `/dev/shm`），用 `fseek + fread` 替代 SQL 读，实现**零扩展、零反序列化、读写零锁**。

---

## 三、系统架构

```mermaid
flowchart TB
    Client["Client / ab / Browser<br/>GET /bottles?userId=123"] --> LB["Load Balancer (Nginx)<br/>Round-Robin (db/redis) or hash $arg_userId consistent (file)"]
    LB --> N1["App Node 1 (PHP-FPM)<br/>BinStore: bottles.bin (366 MiB)<br/>OS Page Cache / /dev/shm"]
    LB --> N2["App Node N (PHP-FPM)<br/>BinStore: bottles.bin (366 MiB)<br/>OS Page Cache / /dev/shm"]

    N1 -->|"GET / CAS 86B window<br/>(DEDUP_MODE=db|redis)"| State[("Dedup State<br/>Single DB user_recent<br/>or Redis Lua CAS")]
    N2 -->|"GET / CAS 86B window<br/>(DEDUP_MODE=db|redis)"| State

    N1 -.->|"Incremental Sync<br/>WHERE id > last_id<br/>flock(LOCK_EX | LOCK_NB)"| DB[("Single Database<br/>MySQL / SQLite WAL")]
    N2 -.->|"Incremental Sync<br/>WHERE id > last_id"| DB
    Sync["Optional CLI Daemon<br/>bin/sync_daemon.php"] -.->|"Decoupled Sync"| DB
```

### 两个关键二进制协议

| 文件 / 协议 | 单条大小 | 字节布局 | 设计目的 |
| :--- | ---: | :--- | :--- |
| `BinStore` (`bottles.bin`) | **384 B** | `V id` (4B) + `l sender_id` (4B) + `l send_time` (4B) + `v content_len` (2B) + `a370 content` | 超 370B（如 120 个 4B emoji）写 `0xFFFF` 自动回源 DB，100% 无损 |
| `DedupWindow` | **86 B** | `N ver` (4B 大端序) + `C n1` (1B) + `C n2` (1B) + `N10 prev1` (40B) + `N10 prev2` (40B) | 大端 `ver` 让 Redis 2.6+ Lua 5.1 无需任何扩展即可做原子 CAS |

> 完整协议与崩溃安全性证明见 [docs/ARCHITECTURE.md](./docs/ARCHITECTURE.md)。

---

## 四、四大核心算法与工程设计

1. **$O(1)$ 越新概率越大采样 (`src/Sampler.php`)**
   - 将记录按新旧分为 4 桶（最新 1k / 1k–10k / 10k–100k / 更旧），抽取权重 `30% / 25% / 25% / 20%`。
   - 桶内取 `max(mt_rand, mt_rand)`（概率密度 $f(x)=2x$），跨桶与桶内均严格递增，零 `pow`/`log` 浮点开销。
   - **极端兜底**：拒绝采样最多 128 次，若仍不足 10 条则从新到旧确定性扫描，杜绝“99% 都是自己发的”导致死循环。
2. **连续 3 次不重复数学建模 (`src/DedupWindow.php`)**
   - 第 $k$ 次结果只需与前两次集合 $S_{k-1} \cup S_{k-2}$（最多 20 个 ID）无交集，即可严格保证任意连续 3 次两两不重复。
3. **三种可切换的去重后端 (`src/DedupStore.php`)**
   - `DEDUP_MODE=db`（严格单库零 Redis 无状态分布式）：`user_recent` 表主键点查 + 乐观锁 CAS。
   - `DEDUP_MODE=file`（配合 Nginx `hash $arg_userId consistent`）：256 分片文件 + `flock(LOCK_EX)`。
   - `DEDUP_MODE=redis`（零 `phpredis` 扩展）：纯 PHP 5 `stream_socket_client` RESP 客户端 + Lua CAS。
4. **严格 PHP 5.3–8.4 兼容 + 零扩展依赖**
   - 全部源码禁用 `[]` 短数组、标量/返回值类型声明、`??`、`declare(strict_types=1)`、`random_int`、`finally`、`Throwable`、`mysql_*`，仅依赖标准 `PDO`。

---

## 五、100 万条数据实测压测报告

<p align="center">
  <img src="./docs/assets/benchmark.svg" alt="1M Bottles PHP-FPM Benchmark" width="100%" />
</p>

> **透明说明**：本地无 PHP 5 二进制，压测运行于本机 **PHP 8.4.4 / PHP-FPM（OPcache 开启）+ 单 SQLite WAL 库（86 MB）**；仓库 [GitHub Actions CI](https://github.com/zhangswings/drift-bottle/actions/workflows/ci.yml) 会额外在真实 **PHP 5.6 / 7.4 / 8.4** 矩阵上跑通语法、兼容性检查与全部单元测试。

### 1. 三版核心压测一览（1,000,000 条真实数据，0 错误）

| 版本与模式 | 硬件 / 运行时 | 并发 / Worker | QPS | 服务端 P50 / P95 / P99 | 内存 |
| :--- | :--- | ---: | ---: | :--- | :--- |
| **Go 1.24 `memory` 冠军** | Linux 4C AMD EPYC (`GOMAXPROCS=4`) | 64 conc | **`58,339.4`** (**291.7×**) | **`3µs / 4µs / 6µs`** | Arena `68 MB`, RSS **`381.5 MB`** |
| **Go 1.24 `db` 零 Redis** | Linux 4C AMD EPYC (`GOMAXPROCS=4`) | 16 conc | **`10,700.3`** (**53.5×**) | `901µs / 1.998ms / 17.27ms` | Arena `68 MB`, Sys `225.2 MB` |
| **Classic PHP `binfile + db`** | macOS 10C / PHP-FPM 8.4.4 | 16w / 32c | **9,128.9** (**45.6×**) | `0.26 / 3.99 / 20.41 ms` | RSS `141 MB` + Bin `366 MiB` |
| **PHP 8.4 JIT `binfile + db`** | macOS 10C / PHP-FPM 8.4.4 + JIT | 16w / 32c | **7,748.8** (**38.7×**) | `0.35 / 4.24 / 20.55 ms` | RSS `141 MB` + Bin `366 MiB` |
| **PHP 8.4 JIT `binfile + file`** | macOS 10C / PHP-FPM 8.4.4 + JIT | 4w / 16c | **4,920.9** (**+30.0%** vs 经典) | `0.36 / 0.99 / 1.85 ms` | RSS `36.8 MB` (**256 分片文件**) |
| **Classic PHP `binfile + file`** | macOS 10C / PHP-FPM 8.4.4 | 4w / 16c | **3,785.1** (**18.9×**) | `0.46 / 1.31 / 3.14 ms` | 每用户 1 文件（10,000 文件） |

> Go 微基准：`BenchmarkSample1M-4` **`493.9 ns/op`, `0 B/op`, `0 allocs/op`**；`BenchmarkHandlerBottlesMemory-4` **`6,393 ns/op`**。

### 2. PHP 经典版 PHP-FPM FastCGI 明细（1,000,000 条，每组 8s，0 错误）

| 场景 | 读 / 去重模式 | Worker | 并发 | QPS | 客户端 P50 / P95 / P99 | 服务端 P50 / P95 / P99 |
| :--- | :--- | ---: | ---: | ---: | :--- | :--- |
| 1a | `binfile` + `file` | 4 | 16 | **3,785.1** | `3.22 / 7.25 / 21.83 ms` | `0.46 / 1.31 / 3.14 ms` |
| 1b | `binfile` + `file` | 16 | 32 | **6,210.6** | `3.92 / 9.63 / 35.14 ms` | `0.42 / 2.53 / 9.80 ms` |
| 2a | `binfile` + `db`（零 Redis） | 4 | 16 | **5,806.9** | `1.98 / 5.06 / 12.72 ms` | `0.17 / 1.43 / 3.81 ms` |
| 2b | `binfile` + `db`（零 Redis） | 16 | 32 | **9,128.9** | `2.27 / 6.56 / 23.16 ms` | `0.26 / 3.99 / 20.41 ms` |
| 3a | `db` + `file`（直查对照） | 4 | 16 | **6,552.6** | `2.12 / 3.47 / 9.71 ms` | `0.28 / 0.55 / 1.42 ms` |
| 3b | `db` + `file`（直查对照） | 16 | 32 | **6,562.5** | `3.30 / 11.04 / 36.46 ms` | `0.33 / 2.49 / 12.79 ms` |

* **16-worker RSS**：`141.00 MB`（加上 `bottles.bin` 366.21 MiB OS Page Cache 合计约 **507 MB**，远低于 4 GB）
* **灌库 & 同步**：灌入 1M 条仅 **2.47s**；Node 2 冷同步 1M 条仅 **1.01s**；跨节点增量同步 **95ms**
* **ApacheBench HTTP 端到端**（`ab -c 32 -n 10000`，`PHP_CLI_SERVER_WORKERS=4`，无 Keep-Alive）：**2,750.79 QPS**，P50 `10ms`，P95 `18ms`，P99 `25ms`

### 2. 双节点分布式验证（20,000 次展示时间分布）

| 桶 | 条数 | 命中次数 | 占比 | 单条概率 |
| :--- | ---: | ---: | ---: | ---: |
| Tier 0（最新 1k） | 1,000 | 6,093 | 30.46% | **`3.047e-4`** |
| Tier 1（1k..10k） | 9,000 | 5,007 | 25.04% | `2.782e-5` |
| Tier 2（10k..100k） | 90,000 | 4,898 | 24.49% | `2.721e-6` |
| Tier 3（100k..1M） | 900,000 | 4,002 | 20.01% | `2.223e-7` |

* 10 用户 × 60 轮双节点交替请求（600 页）：`countErr=0, selfErr=0, pageDup=0, win3Dup=0, maxServerMs=5.21ms`
* 16 并发同用户轰炸双节点：`errors=0`

> 完整数据、本地 SQLite vs 远端 MySQL RTT 分析与 APFS 文件锁复盘见 [docs/BENCHMARK.md](./docs/BENCHMARK.md)。

---

## 六、5 分钟快速上手

```bash
git clone https://github.com/zhangswings/drift-bottle.git
cd drift-bottle

# 1. 语法检查 + PHP 5 兼容性扫描 + 全套单元测试
make lint && make test

# 2. 启动单节点（默认 SQLite + binfile + db 零 Redis 模式）
make serve

# 3. 灌入 1,000,000 条测试数据（约 2.5 秒）
make seed COUNT=1000000

# 4. 访问页面或 JSON
curl "http://127.0.0.1:18081/bottles?userId=42"
curl "http://127.0.0.1:18081/bottles?userId=42&format=json"
curl "http://127.0.0.1:18081/stats"

# 5. 一键运行功能验证与压测
make verify
make bench
```

### 一键体验真实 PHP 5.6 + Nginx + 单 MySQL 双节点集群

```bash
cd deploy && docker compose up --build
```

---

## 七、生产环境部署

* **Nginx 轮询（`DEDUP_MODE=db` 或 `DEDUP_MODE=redis`）**：[deploy/nginx-stateless.conf](./deploy/nginx-stateless.conf)
* **Nginx 一致性哈希（`DEDUP_MODE=file`）**：[deploy/nginx-sticky.conf](./deploy/nginx-sticky.conf)
* **4 核 4G PHP-FPM 调优配置**：[deploy/php-fpm.conf](./deploy/php-fpm.conf)
* **可选独立同步守护进程**：`php bin/sync_daemon.php --interval-ms=200`
* **MySQL 建表脚本**：[migrations/schema_mysql.sql](./migrations/schema_mysql.sql)

### API 一览

| 方法与路径 | 兼容别名 | 说明 |
| :--- | :--- | :--- |
| `GET /bottles?userId=123` | `/bottles.php` | 随机返回 10 个漂流瓶 HTML（加 `&format=json` 输出 JSON） |
| `POST /api/bottles` | `/send.php` | 发送单个漂流瓶（JSON：`{"senderId":1,"content":"hi"}`） |
| `POST /api/bottles/mock?count=1000000&users=10000` | `/mock.php` | 批量造测试数据并同步至本地缓存 |
| `GET /stats` / `GET /healthz` | — | 查看数据量、最大 ID、内存与模式信息 |

---

## 八、面试与竞赛 6 大避坑清单

1. **禁止用 Cookie / Session 存历史记录**：评测脚本通常只传 `?userId=xxx`，不会回传 Cookie。
2. **禁止单机内存存去重却不解决多机路由**：轮询打到不同节点会立刻出现重复。
3. **禁止每次查库 `ORDER BY RAND()`**：百万级数据下单次查询即超过 50ms。
4. **必须给拒绝采样加次数上限与兜底扫描**：防极端数据（99% 自己发 / 可看总数 < 30）死循环。
5. **警惕 4 字节 emoji 截断**：UTF-8 120 字符最坏占 480 字节，必须按字符数校验（`mb_strlen`）并处理超长回源。
6. **避免盲目堆砌重量级框架**：题目只需展示数据，直接输出最简转义 HTML + 关闭无用同步 Access Log 可大幅提升 QPS。

---

## 九、文档与贡献

* [docs/PROBLEM.md](./docs/PROBLEM.md) — 完整原题、验收矩阵与隐藏约束分析
* [docs/ARCHITECTURE.md](./docs/ARCHITECTURE.md) — 架构、384B/86B 协议与数学证明
* [docs/BENCHMARK.md](./docs/BENCHMARK.md) — 100 万条数据完整压测与分析
* [CONTRIBUTING.md](./CONTRIBUTING.md) · [CHANGELOG.md](./CHANGELOG.md) · [LICENSE (MIT)](./LICENSE)

如果这个项目帮到了你的面试、竞赛或架构设计，欢迎点一个 **Star** ⭐
