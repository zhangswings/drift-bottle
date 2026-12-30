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
  <a href="./README.md">简体中文</a> · <strong>English</strong> · <a href="./php84/README.md">PHP 8.4 Edition</a> · <a href="./go/README.md">Go 1.24 Edition</a> · <a href="./docs/PROBLEM.md">Problem</a> · <a href="./docs/ARCHITECTURE.md">Architecture</a> · <a href="./docs/BENCHMARK.md">Benchmarks</a>
</p>

---

**Drift Bottle** showcases **three complete, wire-compatible implementations** of a classic high-concurrency system design challenge (1,000,000+ bottles, **single database**, multi-server distributed, 10 recency-biased random bottles per request, no self-authored bottles, no duplicates across 3 consecutive views, ≤ 50 ms, ≥ 200 QPS on 4C/4G):

| Edition | Path | Key Engineering | 1M Peak QPS | Server P50 | vs 200 QPS |
| :--- | :--- | :--- | ---: | ---: | ---: |
| **Classic PHP 5.3–8.4** | `/` | Zero extensions, 384B `BinStore`, 86B `DedupWindow` | **9,128.9** | `0.26ms` | **45.6×** |
| **Modern PHP 8.4** | [`php84/`](./php84/README.md) | `PDO::connect`, property hooks, asymmetric visibility, `Xoshiro256**`, 256-shard hash table, JIT+Preload | **7,748.8** (`file` 4w **+30%**) | `0.25ms` | **38.7×** |
| **Extreme Go 1.24** | [`go/`](./go/README.md) | Zero-GC chunked arena, `atomic.Pointer`, cache-line padded shards, `493.9 ns / 0 allocs` sampler | **`58,339.4`** (`db` 10,700) | **`3µs`** | **`291.7×`** |

---

## Highlights

* **9,128.9 QPS** (45.6× the 200 QPS baseline) with **0.17–0.26 ms** median server latency (`X-Server-Time-Ms`) on 1M rows under PHP-FPM 8.4.4 with OPcache
* **Zero-extension `BinStore`**: fixed **384-byte** local binary cache (`1,000,000 rows = 366.21 MiB` in OS Page Cache / `/dev/shm`), atomic `rename()` metadata swap, non-blocking `flock`, and automatic DB fallback for >370-byte UTF-8 payloads (e.g. 120 4-byte emojis)
* **$O(1)$ Recency-Biased Sampler**: 4 recency tiers (`30% / 25% / 25% / 20%`) + intra-tier `max(mt_rand, mt_rand)` order statistic ($f(x)=2x$) yielding a verified **1,370×** per-bottle probability ratio between newest and oldest tiers, plus deterministic fallback to prevent infinite loops on skewed data
* **86-byte Rolling Deduplication Window** with 3 swappable backends:
  * `DEDUP_MODE=db` — strict single-DB zero-Redis stateless CAS (`user_recent`)
  * `DEDUP_MODE=file` — 256-shard `flock` files for Nginx `hash $arg_userId consistent`
  * `DEDUP_MODE=redis` — pure PHP 5 TCP RESP client + Lua CAS (no `phpredis` needed)
* **Strictly compatible with PHP 5.3–8.4**: CI tests real **PHP 5.6, 7.4, and 8.4** via GitHub Actions

---

## Benchmark Summary (1,000,000 Rows)

<p align="center">
  <img src="./docs/assets/benchmark.svg" alt="1M Bottles PHP-FPM Benchmark" width="100%" />
</p>

> Local runtime benchmarks ran on **PHP 8.4.4 / PHP-FPM** (OPcache enabled, single SQLite WAL DB); real **PHP 5.6** throughput is typically 1/3–1/2 of PHP 8.4 while still far exceeding 200 QPS. Full methodology, ApacheBench HTTP numbers, and dual-node verification logs are documented in [docs/BENCHMARK.md](./docs/BENCHMARK.md).

---

## Quick Start

```bash
git clone https://github.com/zhangswings/drift-bottle.git
cd drift-bottle

make lint && make test
make serve
make seed COUNT=1000000
curl "http://127.0.0.1:18081/bottles?userId=42"
make verify
```

Or launch a real **two-node PHP 5.6 + Nginx + single MySQL 5.7** cluster with Docker:

```bash
cd deploy && docker compose up --build
```

---

## License

[MIT](./LICENSE) © 2026 zhangswings
