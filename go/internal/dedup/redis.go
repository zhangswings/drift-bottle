package dedup

import (
	"context"
	"fmt"
	"strconv"
	"time"

	"github.com/redis/go-redis/v9"
)

const (
	redisKeyPrefix = "b:seen:"
	redisTTL       = 24 * time.Hour
	casMaxRetries  = 8
)

var redisCASScript = redis.NewScript(`
local cur = redis.call('GET', KEYS[1])
local curVer = 0
if cur and #cur >= 4 then
	local b1, b2, b3, b4 = string.byte(cur, 1, 4)
	curVer = ((b1 * 256 + b2) * 256 + b3) * 256 + b4
end
local expected = tonumber(ARGV[1])
if curVer ~= expected then
	return 0
end
redis.call('SET', KEYS[1], ARGV[2], 'EX', tonumber(ARGV[3]))
return 1
`)

type RedisStore struct {
	client     *redis.Client
	ttlSeconds int
}

func NewRedisStore(addr string) (*RedisStore, error) {
	client := redis.NewClient(&redis.Options{
		Addr:         addr,
		PoolSize:     128,
		MinIdleConns: 16,
		DialTimeout:  2 * time.Second,
		ReadTimeout:  2 * time.Second,
		WriteTimeout: 2 * time.Second,
	})
	ctx, cancel := context.WithTimeout(context.Background(), 3*time.Second)
	defer cancel()
	if err := client.Ping(ctx).Err(); err != nil {
		_ = client.Close()
		return nil, fmt.Errorf("ping redis %s: %w", addr, err)
	}
	return &RedisStore{
		client:     client,
		ttlSeconds: int(redisTTL.Seconds()),
	}, nil
}

func (r *RedisStore) SampleAndRecord(ctx context.Context, userID int32, sampleFn func(exclude []uint32) ([]int, []uint32)) ([]int, []uint32, error) {
	key := redisKeyPrefix + strconv.FormatInt(int64(userID), 10)
	var exBuf [MaxBatchSize * 2]uint32

	for attempt := 0; attempt < casMaxRetries; attempt++ {
		raw, err := r.client.Get(ctx, key).Bytes()
		var cur WindowState
		if err == nil {
			cur = DecodeWindowState(raw)
		} else if err != redis.Nil {
			return nil, nil, fmt.Errorf("redis get %s: %w", key, err)
		}

		exLen := cur.ExcludeIDs(&exBuf)
		slots, ids := sampleFn(exBuf[:exLen])
		if len(ids) == 0 {
			return slots, ids, nil
		}

		next := cur.Advance(ids)
		encoded := next.Encode()
		res, err := redisCASScript.Run(ctx, r.client, []string{key}, cur.Ver, encoded[:], r.ttlSeconds).Int()
		if err != nil {
			return nil, nil, fmt.Errorf("redis cas %s: %w", key, err)
		}
		if res == 1 {
			return slots, ids, nil
		}
	}
	return nil, nil, ErrCASConflict
}

func (r *RedisStore) Close() error {
	if r.client != nil {
		return r.client.Close()
	}
	return nil
}
