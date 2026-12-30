# 漂流瓶 — 极致 Go 版本 (`go/`)

针对题目输赢规则 **“执行效率越高、支持并发越高的方案获胜”** 打造的极限性能 Go 1.24 实现。与 PHP 经典版 / PHP 8.4 版共享完全一致的 **SQL Schema、86 字节大端 `DedupWindow` 协议与 HTTP 接口**。

## 极限优化点

1. **零 GC 压力无锁分块内存引擎 (`internal/store/mempool.go`)**
   - 每 4096 条一个不可变 `bottleChunk`：扁平原始数组存 `id / sender_id / send_time`，连续字节切片 `arena []byte` 存内容（无百万级 `string` 指针，GC 扫描成本趋近于 0）。
   - 读线程通过 `atomic.Pointer[Snapshot]` 完全无锁读取；若出现乱序 `send_time` 自动维护按 `(send_time ASC, id ASC)` 排序的 `rankOrder`。
   - 超 `--max-content-mb` 时自动释放最旧分块 `arena`，冷数据透明走 LRU + 单库主键 `WHERE id IN (...)` 回源。
2. **零堆分配采样器 (`internal/sampler/sampler.go`)**
   - 栈上 `xorshift64*` PRNG + 栈上定长数组线性去重（0 map 分配，`testing.B` 验证 `0 allocs/op`）。
   - 4 桶分层（`30% / 25% / 25% / 20%`）+ 桶内 `max(u1, u2)`，128 次拒绝采样后从新到旧确定性兜底扫描。
3. **Cache-Line 对齐的 256 分片内存去重 (`internal/dedup/memory.go`)**
   - 每个分片末尾填充 `_ [64]byte` 消除多核 CPU 伪共享（False Sharing）；`WindowState` 为纯值类型，GC 无需扫描值对象。
   - 同时支持 `redis`（`go-redis/v9` 连接池 + Lua CAS）和 `db`（严格零 Redis 单库乐观锁 CAS）。
4. **零分配 HTTP 渲染 (`internal/handler/http.go`)**
   - 手写零分配 `queryParam()`、`sync.Pool` 复用 `*[]byte`（4 KiB 预分配）、单遍字节级 XSS 转义、`strconv.Append*` 直接拼接输出。

## 构建与运行

```bash
cd go
go mod tidy
go test -race -v ./...
go build -o bin/server ./cmd/server
go build -o bin/bench ./cmd/bench

# 冠军模式：4 核 4G 限制 + 本地无锁分片内存去重（配合 Nginx hash $arg_userId consistent）
GOMAXPROCS=4 GOMEMLIMIT=3500MiB ./bin/server \
  --addr=:18081 --db-driver=sqlite --db-dsn=./data/bottles.db --dedup-mode=memory

# 无状态分布式模式：共享单库 + Redis Lua CAS
GOMAXPROCS=4 GOMEMLIMIT=3500MiB ./bin/server \
  --addr=:18081 --db-driver=sqlite --db-dsn=./data/bottles.db --dedup-mode=redis --redis-addr=127.0.0.1:6379

# 严格零 Redis 单库模式
GOMAXPROCS=4 GOMEMLIMIT=3500MiB ./bin/server \
  --addr=:18081 --db-driver=sqlite --db-dsn=./data/bottles.db --dedup-mode=db

# 灌入 100 万条测试数据 & 压测
curl -s -X POST "http://127.0.0.1:18081/api/bottles/mock?count=1000000&users=10000"
./bin/bench --mode=verify --targets=http://127.0.0.1:18081
./bin/bench --mode=bench --targets=http://127.0.0.1:18081 --concurrency=64 --duration=8s --users=10000
```

## 100 万条数据实测成绩（GitHub Actions 4C AMD EPYC 7763，`GOMAXPROCS=4`）

### 微基准 (`go test -bench=. -benchmem`)

| 基准 | 耗时 | 内存分配 | 说明 |
| :--- | :--- | :--- | :--- |
| `BenchmarkSample1M-4` | **`493.9 ns/op`** | **`0 B/op`, `0 allocs/op`** | 100 万条数据单次抽取 10 个（排己 + 20 ID 去重） |
| `BenchmarkHandlerBottlesMemory-4` | **`6,393 ns/op`** | `3,328 B/op`, `17 allocs/op` | 完整 HTTP Handler 渲染（含 `httptest.ResponseRecorder`） |

### 端到端 HTTP 压测（1,000,000 条真实数据，0 错误）

| 模式 | 并发 | 时长 | QPS | 服务端 `X-Server-Time-Ms` (P50/P95/P99) | 客户端 (P50/P95/P99) | 内存 |
| :--- | ---: | ---: | ---: | :--- | :--- | :--- |
| `memory`（冠军模式） | 64 | 8s | **`58,339.4`** (**291.7×**) | **`3µs / 4µs / 6µs`** | `865µs / 3.05ms / 4.94ms` | Arena `68 MB`, RSS **`381.5 MB`** |
| `db`（零 Redis 单库） | 16 | 5s | **`10,700.3`** (**53.5×**) | `901µs / 1.998ms / 17.27ms` | `1.12ms / 2.29ms / 17.50ms` | Arena `68 MB`, Sys `225.2 MB` |

### 双节点分布式验证（零 Redis，共享单 SQLite 库）

* 600 页交替请求：`countErr=0, selfErr=0, pageDup=0, win3Dup=0, maxServerMs=3.183ms`
* 20 并发同用户冲击：`errors=0`
* 20,000 次展示时间分布：Tier 0 `3.004e-04` > Tier 1 `2.727e-05` > Tier 2 `2.819e-06` > Tier 3 `2.228e-07`（**1,348×**）
* 跨节点实时同步：`id=1000001` 写入 Node 0 → Node 1 在 **144ms** 内可见
