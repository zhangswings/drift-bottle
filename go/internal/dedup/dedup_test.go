package dedup

import (
	"context"
	"path/filepath"
	"sync"
	"testing"

	"driftbottle/internal/db"
)

func TestWindowStateCodecAndRollingWindow(t *testing.T) {
	var st WindowState
	st = st.Advance([]uint32{1, 2, 3, 4, 5, 6, 7, 8, 9, 10})
	st = st.Advance([]uint32{11, 12, 13, 14, 15, 16, 17, 18, 19, 20})
	enc := st.Encode()
	if len(enc) != EncodedSize {
		t.Fatalf("expected %d bytes, got %d", EncodedSize, len(enc))
	}
	dec := DecodeWindowState(enc[:])
	if dec.Ver != 2 {
		t.Fatalf("expected ver=2, got %d", dec.Ver)
	}
	var exBuf [20]uint32
	n := dec.ExcludeIDs(&exBuf)
	if n != 20 {
		t.Fatalf("expected 20 excluded IDs, got %d", n)
	}
	st3 := dec.Advance([]uint32{21, 22, 23, 24, 25, 26, 27, 28, 29, 30})
	n3 := st3.ExcludeIDs(&exBuf)
	if n3 != 20 {
		t.Fatalf("expected 20 excluded IDs after roll, got %d", n3)
	}
	for _, id := range exBuf[:n3] {
		if id <= 10 {
			t.Fatalf("batch 1 id=%d should have been evicted", id)
		}
	}
}

func TestMemoryStoreConcurrentSameUser(t *testing.T) {
	ms := NewMemoryStore(1024)
	ctx := context.Background()
	var wg sync.WaitGroup
	wg.Add(16)
	for i := 0; i < 16; i++ {
		go func(worker int) {
			defer wg.Done()
			for r := 0; r < 100; r++ {
				base := uint32(worker*10000 + r*10 + 1)
				ids := []uint32{base, base + 1, base + 2}
				if _, _, err := ms.SampleAndRecord(ctx, 42, func(exclude []uint32) ([]int, []uint32) {
					return []int{0, 1, 2}, ids
				}); err != nil {
					t.Errorf("SampleAndRecord err: %v", err)
				}
			}
		}(i)
	}
	wg.Wait()
}

func TestDBRecentStoreRollingWindow(t *testing.T) {
	ctx := context.Background()
	repo, err := db.OpenSQLite(filepath.Join(t.TempDir(), "recent.db"))
	if err != nil {
		t.Fatalf("open sqlite: %v", err)
	}
	defer repo.Close()
	if err := repo.InitSchema(ctx); err != nil {
		t.Fatalf("init schema: %v", err)
	}
	store := NewDBRecentStore(repo)

	for round := 0; round < 3; round++ {
		want := uint32(round*10 + 1)
		_, _, err := store.SampleAndRecord(ctx, 7, func(exclude []uint32) ([]int, []uint32) {
			if round == 0 && len(exclude) != 0 {
				t.Errorf("round 0 expected 0 exclude, got %d", len(exclude))
			}
			if round == 1 && len(exclude) != 1 {
				t.Errorf("round 1 expected 1 exclude, got %d", len(exclude))
			}
			if round == 2 && len(exclude) != 2 {
				t.Errorf("round 2 expected 2 exclude, got %d", len(exclude))
			}
			return []int{round}, []uint32{want}
		})
		if err != nil {
			t.Fatalf("round %d error: %v", round, err)
		}
	}

	// 4th round must exclude round 1 (11) and round 2 (21), NOT round 0 (1).
	_, _, err = store.SampleAndRecord(ctx, 7, func(exclude []uint32) ([]int, []uint32) {
		if len(exclude) != 2 {
			t.Fatalf("round 3 expected 2 exclude, got %d", len(exclude))
		}
		for _, id := range exclude {
			if id == 1 {
				t.Fatalf("round 0 id=1 should have rolled out")
			}
		}
		return []int{3}, []uint32{31}
	})
	if err != nil {
		t.Fatalf("round 3 error: %v", err)
	}
}
