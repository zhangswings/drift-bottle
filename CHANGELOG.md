# Changelog

All notable changes to this project will be documented in this file.

## [1.1.0] - 2026-12-30

### Added
- **Modern PHP 8.4 Edition (`php84/`)**: strict types, PSR-4 autoloading, enums (`DbDriver`, `ReadMode`, `DedupMode`), `readonly` value objects (`Bottle`, `DedupWindow`), PHP 8.4 asymmetric visibility (`public private(set)`), property hooks (`Config`, `BinMeta`), `PDO::connect()` (`Pdo\Sqlite`/`Pdo\Mysql`), `Random\Engine\Xoshiro256StarStar`, `SCRIPT LOAD` + `EVALSHA` Redis client, OPcache Tracing JIT + `preload.php`, Docker Compose (PHP 8.4 + Nginx + MySQL 8.0), and upgraded 256-shard fixed-slot sparse hash table `FileDedupStore` (max 256 files total, +30.0% QPS at 4 workers over classic per-user files).
- **Extreme Go Edition (`go/`)**: zero-GC lock-free chunked immutable arena (`atomic.Pointer[Snapshot]`, out-of-order `send_time` sorting, cold-chunk LRU fallback), zero-alloc stack `xorshift64*` sampler, cache-line-padded 256-shard `MemoryStore`, Redis Lua CAS store, zero-Redis single-DB CAS store, zero-alloc HTTP renderer (`sync.Pool` `*[]byte`), comprehensive `-race` tests & microbenchmarks, and multi-stage Dockerfile/Docker Compose.
- Expanded `Makefile` (`lint-php84`, `test-php84`, `serve-php84`, `verify-php84`, `bench-php84`, `test-go`, `build-go`) and GitHub Actions CI (`php5-classic` 5.6/7.4/8.4, `php84-modern` 8.4, `go-extreme` 1.24 with real 1M-row dual-node verify & HTTP benchmarks).

### Verified 1M-Row Benchmark Highlights
- **Go 1.24 (`memory` champion, 4C AMD EPYC 7763)**: **58,339.4 QPS** (291.7× baseline), server P50 **3 µs**, RSS **381.5 MB**; `BenchmarkSample1M-4`: `493.9 ns/op, 0 allocs/op`.
- **Go 1.24 (`db` zero-Redis, 4C)**: **10,700.3 QPS** (53.5× baseline), server P50 `901 µs`.
- **Modern PHP 8.4 (OPcache Tracing JIT + Preload, PHP-FPM)**: `binfile + file` (4w) **4,920.9 QPS** (**+30.0%** over classic per-user files, capped at **256 shard files**), `binfile + db` (16w) **7,748.8 QPS**.

## [1.0.0] - 2026-12-30

### Added
- Complete PHP 5.3–8.4 compatible, zero-extension Drift Bottle solution backed by a single SQL database (SQLite WAL / MySQL).
- `BinStore`: fixed 384-byte local binary cache (`1M rows = 366.21 MiB`), atomic `rename()` metadata swap, non-blocking `flock` incremental sync, and transparent DB fallback for >370-byte UTF-8 payloads.
- `Sampler`: $O(1)$ 4-tier recency-biased sampler with intra-tier `max(mt_rand, mt_rand)` order statistic and deterministic newest-to-oldest fallback for skewed datasets.
- `DedupWindow` (86-byte rolling 2-batch window) and 3 swappable backends: `db` (zero-Redis single-DB CAS), `file` (256-shard `flock` for sticky routing), and `redis` (pure PHP 5 TCP RESP client + Lua CAS).
- Optional decoupled CLI background sync daemon (`bin/sync_daemon.php`).
- Automatic fresh-database schema initialization (`ensureSchema`) and PHP 5.3-safe `sendStatus()` helper.
- Comprehensive multi-process verification & benchmarking tool (`tools/verify_and_bench.php`) including pure-PHP FastCGI client.
- Flagship bilingual documentation (`README.md`, `README.en.md`), deep-dive guides (`docs/PROBLEM.md`, `docs/ARCHITECTURE.md`, `docs/BENCHMARK.md`), SVG banner & benchmark chart.
- Production deployment suite (`deploy/nginx-sticky.conf`, `deploy/nginx-stateless.conf`, `deploy/php-fpm.conf`, `deploy/Dockerfile.php56`, `deploy/docker-compose.yml`), `Makefile`, and GitHub Actions CI matrix across PHP 5.6 / 7.4 / 8.4.
