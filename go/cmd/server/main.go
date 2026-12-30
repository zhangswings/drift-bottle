package main

import (
	"context"
	"flag"
	"log"
	"net/http"
	"os"
	"os/signal"
	"syscall"
	"time"

	"driftbottle/internal/db"
	"driftbottle/internal/dedup"
	"driftbottle/internal/handler"
	"driftbottle/internal/store"
)

func main() {
	var (
		addr           = flag.String("addr", ":8080", "HTTP listen address")
		dbDriver       = flag.String("db-driver", "sqlite", "Database driver: sqlite | mysql")
		dbDSN          = flag.String("db-dsn", "./data/bottles.db", "Database DSN or SQLite file path")
		dedupMode      = flag.String("dedup-mode", "memory", "Dedup mode: memory | redis | db")
		redisAddr      = flag.String("redis-addr", "127.0.0.1:6379", "Redis address (used when --dedup-mode=redis)")
		syncInterval   = flag.Duration("sync-interval", 150*time.Millisecond, "Background DB incremental sync interval")
		maxContentMB   = flag.Int64("max-content-mb", 1024, "Max in-memory content arena size in MB before cold eviction")
		maxMemoryUsers = flag.Int("max-memory-users", 1000000, "Max tracked users in memory dedup mode")
	)
	flag.Parse()

	var (
		repo db.Repository
		err  error
	)
	switch *dbDriver {
	case "sqlite":
		repo, err = db.OpenSQLite(*dbDSN)
	case "mysql":
		repo, err = db.OpenMySQL(*dbDSN)
	default:
		log.Fatalf("unsupported --db-driver: %s (expected sqlite or mysql)", *dbDriver)
	}
	if err != nil {
		log.Fatalf("open db failed: %v", err)
	}
	defer func() {
		_ = repo.Close()
	}()

	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()

	if err := repo.InitSchema(ctx); err != nil {
		log.Fatalf("init schema failed: %v", err)
	}

	var dedupStore dedup.Store
	switch *dedupMode {
	case "memory":
		dedupStore = dedup.NewMemoryStore(*maxMemoryUsers)
	case "redis":
		dedupStore, err = dedup.NewRedisStore(*redisAddr)
	case "db":
		dedupStore = dedup.NewDBRecentStore(repo)
	default:
		log.Fatalf("unsupported --dedup-mode: %s (expected memory, redis, or db)", *dedupMode)
	}
	if err != nil {
		log.Fatalf("init dedup store failed: %v", err)
	}
	defer func() {
		_ = dedupStore.Close()
	}()

	pool := store.NewMemPool(repo, *maxContentMB*1024*1024)
	loadStart := time.Now()
	loaded, err := pool.SyncAll(ctx)
	if err != nil {
		log.Fatalf("initial sync failed: %v", err)
	}
	log.Printf("loaded %d bottles from %s in %v (dedup=%s, addr=%s)", loaded, *dbDriver, time.Since(loadStart), *dedupMode, *addr)

	pool.StartBackgroundSync(ctx, *syncInterval)

	srv := &http.Server{
		Addr:              *addr,
		Handler:           handler.NewServer(repo, pool, dedupStore, *dedupMode, *dbDriver),
		ReadHeaderTimeout: 5 * time.Second,
		IdleTimeout:       60 * time.Second,
	}

	errCh := make(chan error, 1)
	go func() {
		if err := srv.ListenAndServe(); err != nil && err != http.ErrServerClosed {
			errCh <- err
		}
	}()

	sigCh := make(chan os.Signal, 1)
	signal.Notify(sigCh, syscall.SIGINT, syscall.SIGTERM)

	select {
	case err := <-errCh:
		log.Fatalf("http server error: %v", err)
	case sig := <-sigCh:
		log.Printf("shutting down on signal %s", sig)
		cancel()
		shutCtx, shutCancel := context.WithTimeout(context.Background(), 5*time.Second)
		defer shutCancel()
		_ = srv.Shutdown(shutCtx)
	}
}
