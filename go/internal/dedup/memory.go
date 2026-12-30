package dedup

import (
	"context"
	"sync"
)

const numMemoryShards = 256

// memoryShard is cache-line padded to eliminate CPU false sharing across hot shards.
type memoryShard struct {
	mu    sync.Mutex
	items map[int32]WindowState
	ring  []int32
	head  int
	cap   int
	_     [64]byte
}

func (s *memoryShard) set(userID int32, st WindowState) {
	if _, exists := s.items[userID]; exists {
		s.items[userID] = st
		return
	}
	if s.cap > 0 && len(s.items) >= s.cap {
		evict := s.ring[s.head]
		delete(s.items, evict)
		s.ring[s.head] = userID
		s.head++
		if s.head == s.cap {
			s.head = 0
		}
		s.items[userID] = st
		return
	}
	if s.cap > 0 {
		s.ring = append(s.ring, userID)
	}
	s.items[userID] = st
}

// MemoryStore is a cache-line-padded 256-shard lock-striped bounded map.
// WindowState contains only primitive value types so Go GC avoids scanning values.
type MemoryStore struct {
	shards [numMemoryShards]memoryShard
}

func NewMemoryStore(maxUsers int) *MemoryStore {
	if maxUsers <= 0 {
		maxUsers = 1000000
	}
	perShard := (maxUsers + numMemoryShards - 1) / numMemoryShards
	if perShard < 16 {
		perShard = 16
	}
	initCap := perShard
	if initCap > 1024 {
		initCap = 1024
	}
	ms := &MemoryStore{}
	for i := range ms.shards {
		ms.shards[i] = memoryShard{
			items: make(map[int32]WindowState, initCap),
			ring:  make([]int32, 0, initCap),
			cap:   perShard,
		}
	}
	return ms
}

func shardIndex(userID int32) uint32 {
	h := uint32(userID) * 2654435761
	return h >> 24
}

func (m *MemoryStore) SampleAndRecord(_ context.Context, userID int32, sampleFn func(exclude []uint32) ([]int, []uint32)) ([]int, []uint32, error) {
	sh := &m.shards[shardIndex(userID)]
	var exBuf [MaxBatchSize * 2]uint32

	sh.mu.Lock()
	cur := sh.items[userID]
	exLen := cur.ExcludeIDs(&exBuf)
	slots, ids := sampleFn(exBuf[:exLen])
	if len(ids) > 0 {
		sh.set(userID, cur.Advance(ids))
	}
	sh.mu.Unlock()

	return slots, ids, nil
}

func (m *MemoryStore) Close() error {
	return nil
}
