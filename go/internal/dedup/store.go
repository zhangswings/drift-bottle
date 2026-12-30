package dedup

import (
	"context"
	"encoding/binary"
	"errors"
)

const (
	MaxBatchSize = 10
	EncodedSize  = 4 + 1 + 1 + MaxBatchSize*4 + MaxBatchSize*4 // 86 bytes (wire-compatible with PHP editions)
)

var ErrCASConflict = errors.New("dedup CAS conflict after max retries")

type WindowState struct {
	Ver   uint32
	N1    uint8
	N2    uint8
	Prev1 [MaxBatchSize]uint32
	Prev2 [MaxBatchSize]uint32
}

func (w WindowState) ExcludeIDs(buf *[MaxBatchSize * 2]uint32) int {
	n := 0
	for i := uint8(0); i < w.N1 && i < MaxBatchSize; i++ {
		buf[n] = w.Prev1[i]
		n++
	}
	for i := uint8(0); i < w.N2 && i < MaxBatchSize; i++ {
		buf[n] = w.Prev2[i]
		n++
	}
	return n
}

func (w WindowState) Advance(current []uint32) WindowState {
	next := WindowState{
		Ver:   w.Ver + 1,
		N2:    w.N1,
		Prev2: w.Prev1,
	}
	n := len(current)
	if n > MaxBatchSize {
		n = MaxBatchSize
	}
	next.N1 = uint8(n)
	for i := 0; i < n; i++ {
		next.Prev1[i] = current[i]
	}
	return next
}

func (w WindowState) Encode() [EncodedSize]byte {
	var b [EncodedSize]byte
	binary.BigEndian.PutUint32(b[0:4], w.Ver)
	b[4] = w.N1
	b[5] = w.N2
	off := 6
	for i := 0; i < MaxBatchSize; i++ {
		binary.BigEndian.PutUint32(b[off:off+4], w.Prev1[i])
		off += 4
	}
	for i := 0; i < MaxBatchSize; i++ {
		binary.BigEndian.PutUint32(b[off:off+4], w.Prev2[i])
		off += 4
	}
	return b
}

func DecodeWindowState(b []byte) WindowState {
	var w WindowState
	if len(b) < EncodedSize {
		return w
	}
	w.Ver = binary.BigEndian.Uint32(b[0:4])
	w.N1 = b[4]
	w.N2 = b[5]
	if w.N1 > MaxBatchSize {
		w.N1 = MaxBatchSize
	}
	if w.N2 > MaxBatchSize {
		w.N2 = MaxBatchSize
	}
	off := 6
	for i := 0; i < MaxBatchSize; i++ {
		w.Prev1[i] = binary.BigEndian.Uint32(b[off : off+4])
		off += 4
	}
	for i := 0; i < MaxBatchSize; i++ {
		w.Prev2[i] = binary.BigEndian.Uint32(b[off : off+4])
		off += 4
	}
	return w
}

type Store interface {
	SampleAndRecord(ctx context.Context, userID int32, sampleFn func(exclude []uint32) (slots []int, ids []uint32)) (slots []int, ids []uint32, err error)
	Close() error
}
