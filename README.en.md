<p align="center">
  <img src="./docs/assets/banner.svg" alt="Drift Bottle PHP 5 High-Concurrency Solution" width="100%" />
</p>

<p align="center">
  <a href="https://github.com/zhangswings/drift-bottle/actions/workflows/ci.yml"><img src="https://github.com/zhangswings/drift-bottle/actions/workflows/ci.yml/badge.svg" alt="CI" /></a>
  <img src="https://img.shields.io/badge/PHP-5.3%20--%208.4-777bb4?logo=php&logoColor=white" alt="PHP 5.3 - 8.4" />
  <img src="https://img.shields.io/badge/Extensions-Zero%20Required-10b981" alt="Zero Extensions" />
  <img src="https://img.shields.io/badge/Dataset-1M%20Rows%20Verified-0ea5e9" alt="1M Rows Verified" />
  <img src="https://img.shields.io/badge/License-MIT-f59e0b" alt="MIT License" />
</p>

<p align="center">
  <a href="./README.md">简体中文</a> · <strong>English</strong> · <a href="./docs/PROBLEM.md">Problem Statement</a> · <a href="./docs/ARCHITECTURE.md">Architecture & Proofs</a> · <a href="./docs/BENCHMARK.md">Benchmarks</a>
</p>

---

**Drift Bottle** is a complete system design solution and zero-extension **PHP 5.3–8.4** implementation for a classic high-concurrency backend challenge:

* **1,000,000+ drift bottles** stored in **a single database** (no sharding, no read replicas)
* Multi-server **distributed deployment**
* Each request returns **10 random bottles** from other users (`userId=xxx` via URL, no login/cookies)
* **Newer bottles** must have a strictly **higher probability** of being drawn
* **No duplicates** across any **3 consecutive views** per user
* **≤ 50 ms** server time, **≥ 200 QPS** on a 4-core / 4 GB VM — *highest throughput wins*
* Real-world twist: **PHP 5 only, zero extra extensions allowed**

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
