package store

import (
	"context"
	"fmt"
	"path/filepath"
	"sync"
	"testing"

	"driftbottle/internal/db"
	"driftbottle/internal/model"
)

func TestMemPoolConcurrentAppendAndRead(t *testing.T) {
	pool := NewMemPool(nil, 1024*1024)
	var wg sync.WaitGroup
	wg.Add(5)

	go func() {
		defer wg.Done()
		for b := 0; b < 20; b++ {
			batch := make([]model.Bottle, 256)
			for i := 0; i < len(batch); i++ {
				id := uint32(b*256 + i + 1)
				batch[i] = model.Bottle{
					ID:       id,
					SenderID: int32(i%50 + 1),
					SendTime: int32(1700000000 + id),
					Content:  fmt.Sprintf("msg-%d", id),
				}
			}
			pool.AppendBatch(batch)
		}
	}()

	for r := 0; r < 4; r++ {
		go func() {
			defer wg.Done()
			for i := 0; i < 2000; i++ {
				snap := pool.LoadSnapshot()
				n := snap.Total()
				if n == 0 {
					continue
				}
				slot, id, _, _ := snap.GetMetaByRank(n - 1)
				if id == 0 {
					t.Errorf("unexpected zero id")
				}
				if b, ok := snap.GetContentBySlot(slot); !ok || len(b) == 0 {
					t.Errorf("expected non-empty content for slot %d", slot)
				}
			}
		}()
	}
	wg.Wait()

	if got := pool.LoadSnapshot().Total(); got != 5120 {
		t.Fatalf("expected 5120 bottles, got %d", got)
	}
}

func TestMemPoolOutOfOrderSendTime(t *testing.T) {
	pool := NewMemPool(nil, 1024*1024)
	pool.AppendBatch([]model.Bottle{
		{ID: 1, SenderID: 1, SendTime: 300, Content: "newest"},
		{ID: 2, SenderID: 2, SendTime: 100, Content: "oldest"},
		{ID: 3, SenderID: 3, SendTime: 200, Content: "middle"},
	})
	snap := pool.LoadSnapshot()
	if snap.IsTimeOrdered() {
		t.Fatalf("expected isTimeOrdered=false")
	}
	_, id0, _, _ := snap.GetMetaByRank(0)
	_, id1, _, _ := snap.GetMetaByRank(1)
	_, id2, _, _ := snap.GetMetaByRank(2)
	if id0 != 2 || id1 != 3 || id2 != 1 {
		t.Fatalf("unexpected rank order: %d, %d, %d", id0, id1, id2)
	}
}

func TestMemPoolColdChunkEvictionFallback(t *testing.T) {
	ctx := context.Background()
	repo, err := db.OpenSQLite(filepath.Join(t.TempDir(), "cold.db"))
	if err != nil {
		t.Fatalf("open sqlite: %v", err)
	}
	defer repo.Close()
	if err := repo.InitSchema(ctx); err != nil {
		t.Fatalf("init schema: %v", err)
	}

	rows := make([]model.Bottle, chunkSize+10)
	for i := range rows {
		rows[i] = model.Bottle{
			SenderID: 10,
			SendTime: int32(1700000000 + i),
			Content:  fmt.Sprintf("payload-%04d", i),
		}
	}
	if _, err := repo.BatchInsert(ctx, rows); err != nil {
		t.Fatalf("batch insert: %v", err)
	}

	// Small budget forces first full chunk arena to be evicted.
	pool := NewMemPool(repo, 1024)
	if _, err := pool.SyncAll(ctx); err != nil {
		t.Fatalf("sync all: %v", err)
	}
	if pool.EvictedChunks() == 0 {
		t.Fatalf("expected at least 1 evicted chunk")
	}

	snap := pool.LoadSnapshot()
	out := make([][]byte, 2)
	if err := pool.ResolveContents(ctx, snap, []int{0, chunkSize}, out); err != nil {
		t.Fatalf("resolve contents: %v", err)
	}
	if string(out[0]) != "payload-0000" {
		t.Fatalf("cold fallback mismatch: got %q", string(out[0]))
	}
	if string(out[1]) != fmt.Sprintf("payload-%04d", chunkSize) {
		t.Fatalf("hot tail mismatch: got %q", string(out[1]))
	}
}
