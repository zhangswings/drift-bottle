package sampler

import (
	"testing"

	"driftbottle/internal/model"
	"driftbottle/internal/store"
)

func TestSampleRankMonotonicity(t *testing.T) {
	rng := newRNG(42)
	const (
		n       = 100000
		samples = 100000
	)
	var hits [3]int
	for i := 0; i < samples; i++ {
		r := sampleRank(n, &rng)
		age := n - 1 - r
		switch {
		case age < 1000:
			hits[0]++
		case age < 10000:
			hits[1]++
		default:
			hits[2]++
		}
	}
	p0 := float64(hits[0]) / float64(samples*1000)
	p1 := float64(hits[1]) / float64(samples*9000)
	p2 := float64(hits[2]) / float64(samples*90000)
	if !(p0 > p1 && p1 > p2) {
		t.Fatalf("expected strict monotonicity p0>p1>p2, got %.3e %.3e %.3e", p0, p1, p2)
	}
}

func TestSampleSkewedAndSmallDataset(t *testing.T) {
	pool := store.NewMemPool(nil, 1024*1024)
	rows := make([]model.Bottle, 1000)
	for i := 0; i < 990; i++ {
		rows[i] = model.Bottle{ID: uint32(i + 1), SenderID: 1, SendTime: int32(i + 1), Content: "self"}
	}
	for i := 990; i < 1000; i++ {
		rows[i] = model.Bottle{ID: uint32(i + 1), SenderID: int32(i + 2), SendTime: int32(i + 1), Content: "other"}
	}
	pool.AppendBatch(rows)
	snap := pool.LoadSnapshot()

	var slots [10]int
	var ids [10]uint32
	n := Sample(snap, 1, nil, 10, 99, slots[:], ids[:])
	if n != 10 {
		t.Fatalf("expected 10 bottles in 99%% self dataset, got %d", n)
	}
	for _, id := range ids[:n] {
		if id <= 990 {
			t.Fatalf("returned self bottle id=%d", id)
		}
	}
}

func BenchmarkSample1M(b *testing.B) {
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
				Content:  "x",
			}
		}
		pool.AppendBatch(rows)
	}
	snap := pool.LoadSnapshot()
	var slots [10]int
	var ids [10]uint32
	var exclude [20]uint32
	for i := range exclude {
		exclude[i] = uint32(999900 + i)
	}

	b.ReportAllocs()
	b.ResetTimer()
	for i := 0; i < b.N; i++ {
		n := Sample(snap, 42, exclude[:], 10, uint64(i+1), slots[:], ids[:])
		if n != 10 {
			b.Fatalf("expected 10, got %d", n)
		}
	}
}
