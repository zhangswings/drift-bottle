package store

import (
	"container/list"
	"context"
	"sort"
	"sync"
	"sync/atomic"
	"time"

	"driftbottle/internal/db"
	"driftbottle/internal/model"
)

const (
	chunkSize       = 4096
	chunkShift      = 12
	chunkMask       = chunkSize - 1
	coldLRUCapacity = 16384
	syncBatchLimit  = 20000
)

// bottleChunk stores up to 4096 bottles in flat primitive arrays with a single contiguous
// UTF-8 byte arena for content (zero per-bottle string pointers for minimal GC overhead).
type bottleChunk struct {
	ids     [chunkSize]uint32
	senders [chunkSize]int32
	times   [chunkSize]int32
	count   int
	arena   []byte
	offsets [chunkSize + 1]uint32
}

func (c *bottleChunk) clone() *bottleChunk {
	cp := *c
	if len(c.arena) > 0 {
		cp.arena = make([]byte, len(c.arena))
		copy(cp.arena, c.arena)
	}
	return &cp
}

func (c *bottleChunk) metaOnly() *bottleChunk {
	return &bottleChunk{
		ids:     c.ids,
		senders: c.senders,
		times:   c.times,
		count:   c.count,
	}
}

func (c *bottleChunk) appendItem(b model.Bottle) {
	i := c.count
	c.ids[i] = b.ID
	c.senders[i] = b.SenderID
	c.times[i] = b.SendTime
	c.arena = append(c.arena, b.Content...)
	c.offsets[i+1] = uint32(len(c.arena))
	c.count = i + 1
}

// Snapshot is an immutable point-in-time view of all loaded bottles.
// Concurrent readers access it completely lock-free via atomic.Pointer.
type Snapshot struct {
	chunks        []*bottleChunk
	tail          *bottleChunk
	total         int
	maxID         uint32
	maxTime       int32
	isTimeOrdered bool
	rankOrder     []uint32
}

func (s *Snapshot) Total() int {
	if s == nil {
		return 0
	}
	return s.total
}

func (s *Snapshot) MaxID() uint32 {
	if s == nil {
		return 0
	}
	return s.maxID
}

func (s *Snapshot) IsTimeOrdered() bool {
	if s == nil {
		return true
	}
	return s.isTimeOrdered
}

func (s *Snapshot) chunkAndOffset(slot int) (*bottleChunk, int) {
	ci := slot >> chunkShift
	off := slot & chunkMask
	if ci < len(s.chunks) {
		return s.chunks[ci], off
	}
	return s.tail, off
}

func (s *Snapshot) GetMetaByRank(rank int) (slot int, id uint32, senderID int32, sendTime int32) {
	if s.isTimeOrdered {
		slot = rank
	} else {
		slot = int(s.rankOrder[rank])
	}
	c, off := s.chunkAndOffset(slot)
	return slot, c.ids[off], c.senders[off], c.times[off]
}

func (s *Snapshot) GetMetaBySlot(slot int) (id uint32, senderID int32, sendTime int32) {
	c, off := s.chunkAndOffset(slot)
	return c.ids[off], c.senders[off], c.times[off]
}

func (s *Snapshot) GetContentBySlot(slot int) ([]byte, bool) {
	c, off := s.chunkAndOffset(slot)
	if c.arena == nil {
		return nil, false
	}
	return c.arena[c.offsets[off]:c.offsets[off+1]], true
}

type lruEntry struct {
	id      uint32
	content string
}

type coldLRU struct {
	mu    sync.Mutex
	cap   int
	ll    *list.List
	items map[uint32]*list.Element
}

func newColdLRU(capacity int) *coldLRU {
	return &coldLRU{
		cap:   capacity,
		ll:    list.New(),
		items: make(map[uint32]*list.Element, capacity/4),
	}
}

func (l *coldLRU) get(id uint32) (string, bool) {
	l.mu.Lock()
	defer l.mu.Unlock()
	if el, ok := l.items[id]; ok {
		l.ll.MoveToFront(el)
		return el.Value.(*lruEntry).content, true
	}
	return "", false
}

func (l *coldLRU) put(id uint32, content string) {
	l.mu.Lock()
	defer l.mu.Unlock()
	if el, ok := l.items[id]; ok {
		el.Value.(*lruEntry).content = content
		l.ll.MoveToFront(el)
		return
	}
	if l.ll.Len() >= l.cap {
		if back := l.ll.Back(); back != nil {
			l.ll.Remove(back)
			delete(l.items, back.Value.(*lruEntry).id)
		}
	}
	l.items[id] = l.ll.PushFront(&lruEntry{id: id, content: content})
}

type MemPool struct {
	repo              db.Repository
	maxContentBytes   int64
	snap              atomic.Pointer[Snapshot]
	writeMu           sync.Mutex
	contentStartChunk int
	activeArenaBytes  int64
	lru               *coldLRU
}

func NewMemPool(repo db.Repository, maxContentBytes int64) *MemPool {
	p := &MemPool{
		repo:            repo,
		maxContentBytes: maxContentBytes,
		lru:             newColdLRU(coldLRUCapacity),
	}
	p.snap.Store(&Snapshot{isTimeOrdered: true})
	return p
}

func (p *MemPool) LoadSnapshot() *Snapshot {
	return p.snap.Load()
}

func (p *MemPool) AppendBatch(bottles []model.Bottle) int {
	if len(bottles) == 0 {
		return 0
	}
	p.writeMu.Lock()
	defer p.writeMu.Unlock()

	cur := p.snap.Load()
	chunks := make([]*bottleChunk, len(cur.chunks))
	copy(chunks, cur.chunks)

	var tail *bottleChunk
	if cur.tail != nil {
		tail = cur.tail.clone()
	}

	maxID := cur.maxID
	maxTime := cur.maxTime
	total := cur.total
	ordered := cur.isTimeOrdered
	added := 0
	var addedArena int64

	for _, b := range bottles {
		if b.ID <= maxID {
			continue
		}
		if total > 0 && b.SendTime < maxTime {
			ordered = false
		}
		if total == 0 || b.SendTime > maxTime {
			maxTime = b.SendTime
		}
		if tail == nil {
			tail = &bottleChunk{}
		}
		tail.appendItem(b)
		addedArena += int64(len(b.Content))
		if tail.count == chunkSize {
			chunks = append(chunks, tail)
			tail = nil
		}
		maxID = b.ID
		total++
		added++
	}

	if added == 0 {
		return 0
	}

	p.activeArenaBytes += addedArena
	if p.maxContentBytes > 0 {
		for p.activeArenaBytes > p.maxContentBytes && p.contentStartChunk < len(chunks) {
			old := chunks[p.contentStartChunk]
			if len(old.arena) > 0 {
				p.activeArenaBytes -= int64(len(old.arena))
				chunks[p.contentStartChunk] = old.metaOnly()
			}
			p.contentStartChunk++
		}
	}

	next := &Snapshot{
		chunks:        chunks,
		tail:          tail,
		total:         total,
		maxID:         maxID,
		maxTime:       maxTime,
		isTimeOrdered: ordered,
	}
	if !ordered {
		next.rankOrder = buildRankOrder(next)
	}
	p.snap.Store(next)
	return added
}

func buildRankOrder(s *Snapshot) []uint32 {
	order := make([]uint32, s.total)
	for i := 0; i < s.total; i++ {
		order[i] = uint32(i)
	}
	sort.Slice(order, func(i, j int) bool {
		ci, oi := s.chunkAndOffset(int(order[i]))
		cj, oj := s.chunkAndOffset(int(order[j]))
		if ci.times[oi] != cj.times[oj] {
			return ci.times[oi] < cj.times[oj]
		}
		return ci.ids[oi] < cj.ids[oj]
	})
	return order
}

func (p *MemPool) SyncAll(ctx context.Context) (int, error) {
	totalAdded := 0
	for {
		lastID := p.LoadSnapshot().MaxID()
		batch, err := p.repo.FetchAfterID(ctx, lastID, syncBatchLimit)
		if err != nil {
			return totalAdded, err
		}
		if len(batch) == 0 {
			break
		}
		totalAdded += p.AppendBatch(batch)
		if len(batch) < syncBatchLimit {
			break
		}
	}
	return totalAdded, nil
}

func (p *MemPool) StartBackgroundSync(ctx context.Context, interval time.Duration) {
	if interval <= 0 {
		interval = 150 * time.Millisecond
	}
	go func() {
		ticker := time.NewTicker(interval)
		defer ticker.Stop()
		for {
			select {
			case <-ctx.Done():
				return
			case <-ticker.C:
				_, _ = p.SyncAll(ctx)
			}
		}
	}()
}

func (p *MemPool) ResolveContents(ctx context.Context, snap *Snapshot, slots []int, out [][]byte) error {
	var missingIDs []uint32
	var missingPos []int
	for i, slot := range slots {
		if b, ok := snap.GetContentBySlot(slot); ok {
			out[i] = b
			continue
		}
		id, _, _ := snap.GetMetaBySlot(slot)
		if cached, ok := p.lru.get(id); ok {
			out[i] = []byte(cached)
			continue
		}
		missingIDs = append(missingIDs, id)
		missingPos = append(missingPos, i)
	}
	if len(missingIDs) == 0 {
		return nil
	}
	fetched, err := p.repo.GetByIDs(ctx, missingIDs)
	if err != nil {
		return err
	}
	for k, id := range missingIDs {
		if b, ok := fetched[id]; ok {
			p.lru.put(id, b.Content)
			out[missingPos[k]] = []byte(b.Content)
		}
	}
	return nil
}

func (p *MemPool) ActiveArenaBytes() int64 {
	p.writeMu.Lock()
	defer p.writeMu.Unlock()
	return p.activeArenaBytes
}

func (p *MemPool) EvictedChunks() int {
	p.writeMu.Lock()
	defer p.writeMu.Unlock()
	return p.contentStartChunk
}
