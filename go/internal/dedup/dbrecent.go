package dedup

import (
	"context"
	"fmt"
	"math/rand/v2"
	"time"

	"driftbottle/internal/db"
)

const dbCASMaxRetries = 12

type DBRecentStore struct {
	repo db.Repository
}

func NewDBRecentStore(repo db.Repository) *DBRecentStore {
	return &DBRecentStore{repo: repo}
}

func (d *DBRecentStore) SampleAndRecord(ctx context.Context, userID int32, sampleFn func(exclude []uint32) ([]int, []uint32)) ([]int, []uint32, error) {
	var exBuf [MaxBatchSize * 2]uint32

	for attempt := 0; attempt < dbCASMaxRetries; attempt++ {
		ver, raw, found, err := d.repo.GetUserRecent(ctx, userID)
		if err != nil {
			return nil, nil, fmt.Errorf("db get user recent: %w", err)
		}
		var cur WindowState
		if found {
			cur = DecodeWindowState(raw)
			cur.Ver = ver
		}

		exLen := cur.ExcludeIDs(&exBuf)
		slots, ids := sampleFn(exBuf[:exLen])
		if len(ids) == 0 {
			return slots, ids, nil
		}

		next := cur.Advance(ids)
		encoded := next.Encode()
		ok, err := d.repo.CASUserRecent(ctx, userID, cur.Ver, next.Ver, encoded[:])
		if err != nil {
			return nil, nil, fmt.Errorf("db cas user recent: %w", err)
		}
		if ok {
			return slots, ids, nil
		}
		time.Sleep(time.Duration(300+rand.IntN(1700)) * time.Microsecond)
	}
	return nil, nil, ErrCASConflict
}

func (d *DBRecentStore) Close() error {
	return nil
}
