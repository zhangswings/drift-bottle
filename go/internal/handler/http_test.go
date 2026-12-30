package handler

import (
	"context"
	"fmt"
	"net/http"
	"net/http/httptest"
	"path/filepath"
	"strings"
	"testing"

	"driftbottle/internal/db"
	"driftbottle/internal/dedup"
	"driftbottle/internal/model"
	"driftbottle/internal/store"
)

func TestHandlerEndToEndAndXSSEscape(t *testing.T) {
	ctx := context.Background()
	repo, err := db.OpenSQLite(filepath.Join(t.TempDir(), "http.db"))
	if err != nil {
		t.Fatalf("open sqlite: %v", err)
	}
	defer repo.Close()
	if err := repo.InitSchema(ctx); err != nil {
		t.Fatalf("init schema: %v", err)
	}

	rows := make([]model.Bottle, 40)
	for i := range rows {
		rows[i] = model.Bottle{
			SenderID: int32(i + 2),
			SendTime: int32(1700000000 + i),
			Content:  `<script>alert("x")</script>`,
		}
	}
	if _, err := repo.BatchInsert(ctx, rows); err != nil {
		t.Fatalf("batch insert: %v", err)
	}
	pool := store.NewMemPool(repo, 0)
	if _, err := pool.SyncAll(ctx); err != nil {
		t.Fatalf("sync all: %v", err)
	}
	srv := NewServer(repo, pool, dedup.NewMemoryStore(1024), "memory", "sqlite")

	req := httptest.NewRequest(http.MethodGet, "/bottles?userId=1", nil)
	rec := httptest.NewRecorder()
	srv.ServeHTTP(rec, req)

	if rec.Code != http.StatusOK {
		t.Fatalf("expected 200, got %d: %s", rec.Code, rec.Body.String())
	}
	body := rec.Body.String()
	if strings.Contains(body, "<script>") || !strings.Contains(body, "&lt;script&gt;") {
		t.Fatalf("XSS escaping failed: %s", body)
	}
	if got := strings.Count(body, `<li data-id="`); got != 10 {
		t.Fatalf("expected 10 bottles, got %d", got)
	}
	if rec.Header().Get("X-Server-Time-Ms") == "" {
		t.Fatalf("missing X-Server-Time-Ms header")
	}
}

func BenchmarkHandlerBottlesMemory(b *testing.B) {
	pool := store.NewMemPool(nil, 0)
	const batchSize = 50000
	for start := 0; start < 1000000; start += batchSize {
		rows := make([]model.Bottle, batchSize)
		for i := 0; i < batchSize; i++ {
			id := uint32(start + i + 1)
			rows[i] = model.Bottle{
				ID:       id,
				SenderID: int32(id%10000 + 1),
				SendTime: int32(1700000000 + id),
				Content:  "今天海边的风很轻，希望捡到这个瓶子的你一切顺利。",
			}
		}
		pool.AppendBatch(rows)
	}
	srv := NewServer(nil, pool, dedup.NewMemoryStore(20000), "memory", "sqlite")
	req := httptest.NewRequest(http.MethodGet, "/bottles?userId=42", nil)

	b.ReportAllocs()
	b.ResetTimer()
	for i := 0; i < b.N; i++ {
		rec := httptest.NewRecorder()
		srv.ServeHTTP(rec, req)
		if rec.Code != http.StatusOK {
			b.Fatalf("status=%d", rec.Code)
		}
	}
	_ = fmt.Sprintf("bench done")
}
