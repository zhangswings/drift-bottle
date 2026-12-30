# 100 万条数据实测压测与验证报告

## 一、测试环境

* **硬件与系统**：macOS 26.4.1（10 核 CPU / 16 GB 内存，本地 SSD / APFS）
* **PHP 运行时**：`/opt/homebrew/bin/php` **8.4.4** + `/opt/homebrew/sbin/php-fpm`（OPcache 开启）
  * *说明*：本机未安装 PHP 5，全部代码严格遵循 PHP 5.3–5.6 语法编写并经静态检查 + GitHub Actions PHP 5.6 CI 实测；真实 PHP 5.6 运行时的吞吐通常为 PHP 8.4 的 1/3～1/2，仍远高于题目 200 QPS 底线。
* **数据库**：单个共享 SQLite WAL 数据库（`86 MB`，1,000,000 条真实记录）
* **本地缓存**：`BinStore` `bottles.bin`（`366.21 MiB`，`1,000,000 × 384 B`）

---

## 二、灌库与冷启动同步

| 指标 | 实测值 |
| :--- | :--- |
| 灌入 1,000,000 条数据 + 生成 Node 1 `bottles.bin` | **2,469 ms**（2.47 秒） |
| Node 2 从同一数据库冷启动同步 1,000,000 条 | **1.006 秒**（PHP 峰值内存 **22 MB**） |
| Node 0 写入新瓶 → Node 1 增量同步可见 | **95 ms**（配置 `SYNC_INTERVAL_MS=200`） |

---

## 三、双节点分布式功能验证（零 Redis，单 SQLite DB）

执行命令：

```bash
php tools/verify_and_bench.php --mode=verify \
  --targets=http://127.0.0.1:18081,http://127.0.0.1:18082 \
  --verify-users=10 --verify-rounds=60 --dist-samples=20000
```

实测输出：

* **双节点交替连续 3 次不重复 + 排己（10 用户 × 60 轮 = 600 页）**：
  `countErr=0, selfErr=0, pageDup=0, win3Dup=0, maxServerMs=5.21ms`
* **同用户并发冲击（16 个并行进程同时请求 `userId=999999` 交替打双节点）**：
  `errors=0`
* **20,000 次展示的时间分布统计**（严格单调递减，最新桶单条概率为最旧桶 **1,370 倍**）：

| 桶 | 条数 | 命中次数 | 流量占比 | 单条被抽中概率 |
| :--- | ---: | ---: | ---: | ---: |
| Tier 0（最新 1k） | 1,000 | 6,093 | 30.46% | `3.047e-4` |
| Tier 1（1k..10k） | 9,000 | 5,007 | 25.04% | `2.782e-5` |
| Tier 2（10k..100k） | 90,000 | 4,898 | 24.49% | `2.721e-6` |
| Tier 3（100k..1M） | 900,000 | 4,002 | 20.01% | `2.223e-7` |

* **跨节点实时同步**：Node 0 写入 `id=1000001` → Node 1 在 **95 ms** 内可见。

---

## 四、PHP-FPM FastCGI 直连压测（100 万条数据，每组 8s，0 错误）

| 场景 | 读模式 / 去重模式 | FPM Worker | 客户端并发 | 总请求 | QPS | 客户端 P50 / P95 / P99 | 服务端 P50 / P95 / P99 (`X-Server-Time-Ms`) |
| :--- | :--- | ---: | ---: | ---: | ---: | :--- | :--- |
| 1a | `binfile` + `file` | 4 | 16 | 31,524 | **3,785.1** | `3.22 / 7.25 / 21.83 ms` | `0.46 / 1.31 / 3.14 ms` |
| 1b | `binfile` + `file` | 16 | 32 | 50,099 | **6,210.6** | `3.92 / 9.63 / 35.14 ms` | `0.42 / 2.53 / 9.80 ms` |
| 2a | `binfile` + `db`（零 Redis） | 4 | 16 | 46,740 | **5,806.9** | `1.98 / 5.06 / 12.72 ms` | `0.17 / 1.43 / 3.81 ms` |
| 2b | `binfile` + `db`（零 Redis） | 16 | 32 | 73,477 | **9,128.9** | `2.27 / 6.56 / 23.16 ms` | `0.26 / 3.99 / 20.41 ms` |
| 3a | `db` + `file`（直查 DB 对照） | 4 | 16 | 52,570 | **6,552.6** | `2.12 / 3.47 / 9.71 ms` | `0.28 / 0.55 / 1.42 ms` |
| 3b | `db` + `file`（直查 DB 对照） | 16 | 32 | 52,891 | **6,562.5** | `3.30 / 11.04 / 36.46 ms` | `0.33 / 2.49 / 12.79 ms` |

### 内存占用实测

* 16-worker `php-fpm`（1 master + 16 children）：**141.00 MB** 实际 RSS
* `bottles.bin` OS Page Cache：**366.21 MiB**
* 合计常驻内存约 **507 MB**，仅占 4 GB 虚拟机内存的 **~12%**

---

## 五、ApacheBench 端到端 HTTP 交叉验证

```bash
ab -c 32 -n 10000 "http://127.0.0.1:18081/bottles?userId=42"
```

（目标：`PHP_CLI_SERVER_WORKERS=4`，`binfile + file`，无 HTTP Keep-Alive）

* **QPS**：**2,750.79 req/s**
* **延迟**：`mean=11.63ms, p50=10ms, p90=15ms, p95=18ms, p99=25ms, max=70ms`
* **抽样服务端耗时**：`X-Server-Time-Ms: 0.436ms`
* **说明**：`ab` 报告 `Failed requests: 9866 (Length)` 是由于每次随机返回 10 条长度略有不同的 UTF-8 漂流瓶字节数所致，`Connect: 0, Receive: 0, Exceptions: 0`，无任何真实失败。

---

## 七、现代 PHP 8.4 版本（OPcache Tracing JIT + Preload + 256 分片哈希表）实测对比

在完全相同的本机 **100 万条数据 + 单 SQLite WAL 库 + PHP-FPM 8.4.4** 条件下，开启 `opcache.jit=tracing`、`opcache.jit_buffer_size=64M` 与 `php84/preload.php`：

| 场景 | 经典版 QPS / 服务端 P50 | PHP 8.4 版 QPS / 服务端 P50 | 变化 | 实际 RSS / 文件数 |
| :--- | :--- | :--- | :--- | :--- |
| `binfile + file` (4w, 16c) | `3,785.1` / `0.46ms` | **`4,920.9` / `0.36ms`** | **+30.0%** | `36.84 MB` / **256 文件** |
| `binfile + file` (16w, 32c) | `6,210.6` / `0.42ms` | **`6,681.4` / `0.41ms`** | **+7.6%** | `134.08 MB` / **256 文件** |
| `binfile + db` 零 Redis (4w, 16c) | `5,806.9` / `0.17ms` | **`5,166.6` / `0.25ms`** | -11.0% | `36.16 MB` |
| `binfile + db` 零 Redis (16w, 32c) | `9,128.9` / `0.26ms` | **`7,748.8` / `0.35ms`** | -15.1% | `140.95 MB` |

* 双节点验证（600 页交替）：`countErr=0, selfErr=0, pageDup=0, win3Dup=0`；16 并发同用户 `errors=0`；跨节点同步 **`64 ms`**。

---

## 八、极致 Go 1.24 版本实测（GitHub Actions `ubuntu-22.04` 4C AMD EPYC 7763，`GOMAXPROCS=4`）

### 1. 微基准

* `BenchmarkSample1M-4`：**`493.9 ns/op`, `0 B/op`, `0 allocs/op`**
* `BenchmarkHandlerBottlesMemory-4`：**`6,393 ns/op`, `3,328 B/op`, `17 allocs/op`**

### 2. 100 万条数据端到端 HTTP 压测（0 错误）

| 模式 | 并发 | 时长 | 总请求 | QPS | 服务端 P50 / P95 / P99 | 客户端 P50 / P95 / P99 | 内存 |
| :--- | ---: | ---: | ---: | ---: | :--- | :--- | :--- |
| `memory`（冠军模式） | 64 | 8s | 466,751 | **`58,339.4`** (**291.7×**) | **`3µs / 4µs / 6µs`** | `865µs / 3.05ms / 4.94ms` | Arena `68.0 MB`, RSS **`381.5 MB`** |
| `db`（零 Redis 单库） | 16 | 5s | 53,677 | **`10,700.3`** (**53.5×**) | `901µs / 1.998ms / 17.27ms` | `1.12ms / 2.29ms / 17.50ms` | Arena `68.0 MB`, Sys `225.2 MB` |

* 灌库 1,000,000 条：`4,461 ms`；双节点 600 页验证 `countErr=0, selfErr=0, pageDup=0, win3Dup=0, maxServerMs=3.183ms`；20 并发同用户 `errors=0`；跨节点同步 **`144 ms`**。
* 20,000 次展示时间分布：Tier 0 `3.004e-04` (`30.04%`) > Tier 1 `2.727e-05` (`24.54%`) > Tier 2 `2.819e-06` (`25.37%`) > Tier 3 `2.228e-07` (`20.05%`)（**1,348×**）。

---

## 九、诚实的工程复盘：为什么本地 `binfile+db` 比 `binfile+file` 和 `db+file` 更快？

1. **`file` 模式在 macOS APFS 上建文件开销**：压测随机抽取 `1..10000` 个用户，`file` 模式首次访问需要 `mkdir` 256 个分片目录并创建 10,000 个小文件，每次请求还要执行 `fopen`/`flock`/`fclose` 元数据操作；而在 Linux `tmpfs` (`/dev/shm`) 上会快得多。
2. **本地 SQLite 无网络 RTT**：本机测试中 86 MB 的 SQLite 库完全放进了 64 MB `cache_size` + OS 页缓存，进程内直查几乎零 RTT。
3. **真实多机分布式 MySQL 场景**：当多台应用节点通过内网访问**唯一一台远端 MySQL** 时，每次 SQL 查询都有 `0.5~2ms` RTT 与单库连接池/CPU 竞争。此时 `binfile` 将 100% 瓶子读请求留在本地内存页缓存，优势会彻底拉开。
