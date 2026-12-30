# 漂流瓶 — 现代 PHP 8.4 版本 (`php84/`)

在保持根目录 [PHP 5.3–8.4 经典兼容版](../README.md) 零改动的前提下，用现代 **PHP 8.4** 习惯用法重写的独立版本：**零 Composer 依赖、零第三方 C 扩展**，与经典版 `bottles.bin`（384B）和 `DedupWindow`（86B）二进制协议 100% 互通。

## 相对经典 PHP 5 版的核心升级

| 维度 | 经典 PHP 5 版 (根目录) | 现代 PHP 8.4 版 (`php84/`) |
| :--- | :--- | :--- |
| 类型与语言特性 | PHP 5.3 语法、数组 DTO | `strict_types=1`、PSR-4、`enum`、`readonly`、`match`、`PDO::connect()`（返回 `Pdo\Sqlite`/`Pdo\Mysql`）、**非对称可见性 (`public private(set)`)**、**属性钩子 (`property hooks`)** |
| 随机数引擎 | `mt_rand()` | `Random\Randomizer` + **`Xoshiro256StarStar`** |
| 本地去重存储 (`file`) | 每用户 1 个文件（1 万用户 = 1 万个文件） | **256 分片定长稀疏哈希表**（`shard_00.bin`..`shard_ff.bin`，`4096 × 96B`，线性探测 8 次，最多 **256 个文件**，支持 `userId=0`） |
| Redis Lua 调用 | 每次 `EVAL` 传脚本正文 | **`SCRIPT LOAD` + `EVALSHA`** 缓存（遇 `NOSCRIPT` 自动重载） |
| OPcache 运行时调优 | 基础 OPcache | **`opcache.jit=tracing` + `64M JIT` + `preload.php` 预加载** |

## 100 万条数据实测对比（PHP-FPM 8.4.4，每组 8s，0 错误）

| 场景 | 经典版 QPS / 服务端 P50 | PHP 8.4 版 (JIT+Preload) QPS / 服务端 P50 | 说明 |
| :--- | :--- | :--- | :--- |
| `binfile + file` (4w, 16 并发) | `3,785.1` / `0.46ms` | **`4,920.9` / `0.36ms` (+30.0%)** | 256 分片哈希表消除大量小文件创建开销 |
| `binfile + file` (16w, 32 并发) | `6,210.6` / `0.42ms` | **`6,681.4` / `0.41ms` (+7.6%)** | 仅 256 个分片文件，总 RSS `134.08 MB` |
| `binfile + db` 零 Redis (4w, 16 并发) | `5,806.9` / `0.17ms` | **`5,166.6` / `0.25ms`** | 16w RSS `140.95 MB` |
| `binfile + db` 零 Redis (16w, 32 并发) | `9,128.9` / `0.26ms` | **`7,748.8` / `0.35ms`** | DTO + `Xoshiro256**` 略增 IO 绑定下 CPU 分配 |

> 完整双节点验证（600 页交替 `win3Dup=0, selfErr=0`、16 并发同用户 `errors=0`、20,000 次时间分布严格单调递减、跨节点实时同步 `64ms`）均已通过。

## 快速上手

```bash
# 从仓库根目录执行
make lint-php84
make test-php84
make serve-php84
make seed COUNT=1000000
make verify-php84
```

### 一键启动真实 PHP 8.4 (JIT + Preload) + Nginx + MySQL 8.0 双节点集群

```bash
cd php84/deploy && docker compose up --build
```
