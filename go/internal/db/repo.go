package db

import (
	"context"

	"driftbottle/internal/model"
)

type Repository interface {
	InitSchema(ctx context.Context) error
	InsertOne(ctx context.Context, senderID int32, content string, sendTime int32) (uint32, error)
	BatchInsert(ctx context.Context, bottles []model.Bottle) (int64, error)
	FetchAfterID(ctx context.Context, lastID uint32, limit int) ([]model.Bottle, error)
	GetByIDs(ctx context.Context, ids []uint32) (map[uint32]model.Bottle, error)
	Count(ctx context.Context) (int64, error)
	GetUserRecent(ctx context.Context, userID int32) (ver uint32, data []byte, found bool, err error)
	CASUserRecent(ctx context.Context, userID int32, expectedVer uint32, newVer uint32, data []byte) (bool, error)
	Close() error
}
