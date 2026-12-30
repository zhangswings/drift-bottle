package sampler

import (
	"driftbottle/internal/store"
)

const maxAttempts = 128

type xorshift64 struct {
	state uint64
}

func newRNG(seed uint64) xorshift64 {
	if seed == 0 {
		seed = 0x9e3779b97f4a7c15
	}
	return xorshift64{state: seed}
}

func (r *xorshift64) next() uint64 {
	x := r.state
	x ^= x >> 12
	x ^= x << 25
	x ^= x >> 27
	r.state = x
	return x * 2685821657736338717
}

func (r *xorshift64) intn(n int) int {
	if n <= 1 {
		return 0
	}
	return int(r.next() % uint64(n))
}

func containsUint32(list []uint32, target uint32) bool {
	for i := 0; i < len(list); i++ {
		if list[i] == target {
			return true
		}
	}
	return false
}

// sampleRank returns a rank in [0, n-1] where larger rank means newer bottle.
func sampleRank(n int, r *xorshift64) int {
	if n <= 1 {
		return 0
	}
	if n <= 2000 {
		a := r.intn(n)
		b := r.intn(n)
		c := r.intn(n)
		if b > a {
			a = b
		}
		if c > a {
			a = c
		}
		return a
	}

	type tier struct {
		lo int
		hi int
		w  int
	}
	var tiers [4]tier
	tc := 0
	totalW := 0

	lo0 := n - 1000
	if lo0 < 0 {
		lo0 = 0
	}
	tiers[tc] = tier{lo: lo0, hi: n - 1, w: 30}
	totalW += 30
	tc++

	if lo0 > 0 {
		hi1 := lo0 - 1
		lo1 := n - 10000
		if lo1 < 0 {
			lo1 = 0
		}
		tiers[tc] = tier{lo: lo1, hi: hi1, w: 25}
		totalW += 25
		tc++

		if lo1 > 0 {
			hi2 := lo1 - 1
			lo2 := n - 100000
			if lo2 < 0 {
				lo2 = 0
			}
			tiers[tc] = tier{lo: lo2, hi: hi2, w: 25}
			totalW += 25
			tc++

			if lo2 > 0 {
				tiers[tc] = tier{lo: 0, hi: lo2 - 1, w: 20}
				totalW += 20
				tc++
			}
		}
	}

	pick := r.intn(totalW)
	chosen := tiers[0]
	for i := 0; i < tc; i++ {
		if pick < tiers[i].w {
			chosen = tiers[i]
			break
		}
		pick -= tiers[i].w
	}

	length := chosen.hi - chosen.lo + 1
	if length <= 1 {
		return chosen.lo
	}
	a := r.intn(length)
	b := r.intn(length)
	if b > a {
		a = b
	}
	return chosen.lo + a
}

// Sample selects up to `want` unique bottles not sent by `userID` and not in `exclude`.
// Zero heap allocations; caller supplies outSlots and outIDs with len >= want.
func Sample(snap *store.Snapshot, userID int32, exclude []uint32, want int, seed uint64, outSlots []int, outIDs []uint32) int {
	n := snap.Total()
	if n == 0 || want <= 0 {
		return 0
	}
	if want > len(outSlots) {
		want = len(outSlots)
	}
	if want > len(outIDs) {
		want = len(outIDs)
	}

	rng := newRNG(seed)
	got := 0

	for attempt := 0; attempt < maxAttempts && got < want; attempt++ {
		rank := sampleRank(n, &rng)
		slot, id, senderID, _ := snap.GetMetaByRank(rank)
		if senderID == userID {
			continue
		}
		if containsUint32(exclude, id) || containsUint32(outIDs[:got], id) {
			continue
		}
		outSlots[got] = slot
		outIDs[got] = id
		got++
	}

	if got < want {
		for rank := n - 1; rank >= 0 && got < want; rank-- {
			slot, id, senderID, _ := snap.GetMetaByRank(rank)
			if senderID == userID {
				continue
			}
			if containsUint32(exclude, id) || containsUint32(outIDs[:got], id) {
				continue
			}
			outSlots[got] = slot
			outIDs[got] = id
			got++
		}
	}

	return got
}
