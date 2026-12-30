package db

import (
	"context"
	"database/sql"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"time"

	_ "github.com/mattn/go-sqlite3"

	"driftbottle/internal/model"
)

const sqliteBatchTxSize = 50000

type SQLiteRepo struct {
	writeDB *sql.DB
	readDB  *sql.DB
	writeMu sync.Mutex
}

func OpenSQLite(path string) (*SQLiteRepo, error) {
	if path != ":memory:" && !strings.HasPrefix(path, "file:") {
		dir := filepath.Dir(path)
		if dir != "" && dir != "." {
			if err := os.MkdirAll(dir, 0o755); err != nil {
				return nil, fmt.Errorf("create sqlite dir: %w", err)
			}
		}
	}

	dsnBase := path
	sep := "?"
	if strings.Contains(dsnBase, "?") {
		sep = "&"
	}
	writeDSN := dsnBase + sep + "_journal_mode=WAL&_synchronous=NORMAL&_busy_timeout=10000&_cache_size=-65536&_temp_store=MEMORY&_txlock=immediate"
	readDSN := dsnBase + sep + "_journal_mode=WAL&_synchronous=NORMAL&_busy_timeout=10000&_cache_size=-65536&_temp_store=MEMORY"

	wdb, err := sql.Open("sqlite3", writeDSN)
	if err != nil {
		return nil, fmt.Errorf("open sqlite write db: %w", err)
	}
	wdb.SetMaxOpenConns(1)
	wdb.SetMaxIdleConns(1)

	rdb, err := sql.Open("sqlite3", readDSN)
	if err != nil {
		_ = wdb.Close()
		return nil, fmt.Errorf("open sqlite read db: %w", err)
	}
	rdb.SetMaxOpenConns(8)
	rdb.SetMaxIdleConns(8)

	repo := &SQLiteRepo{
		writeDB: wdb,
		readDB:  rdb,
	}
	if err := repo.applyPragmas(); err != nil {
		_ = repo.Close()
		return nil, err
	}
	return repo, nil
}

func (r *SQLiteRepo) applyPragmas() error {
	pragmas := []string{
		"PRAGMA busy_timeout=10000;",
		"PRAGMA journal_mode=WAL;",
		"PRAGMA synchronous=NORMAL;",
		"PRAGMA cache_size=-65536;",
		"PRAGMA temp_store=MEMORY;",
	}
	for _, p := range pragmas {
		var err error
		for attempt := 0; attempt < 20; attempt++ {
			if _, err = r.writeDB.Exec(p); err == nil {
				break
			}
			msg := strings.ToLower(err.Error())
			if !strings.Contains(msg, "locked") && !strings.Contains(msg, "busy") {
				return fmt.Errorf("exec %s: %w", p, err)
			}
			time.Sleep(50 * time.Millisecond)
		}
		if err != nil {
			return fmt.Errorf("exec %s: %w", p, err)
		}
	}
	return nil
}

func (r *SQLiteRepo) InitSchema(ctx context.Context) error {
	r.writeMu.Lock()
	defer r.writeMu.Unlock()

	stmts := []string{
		`CREATE TABLE IF NOT EXISTS bottle (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			sender_id INTEGER NOT NULL,
			content TEXT NOT NULL,
			send_time INTEGER NOT NULL
		);`,
		`CREATE TABLE IF NOT EXISTS user_recent (
			user_id INTEGER PRIMARY KEY,
			ver INTEGER NOT NULL,
			data BLOB NOT NULL
		);`,
	}
	for _, stmt := range stmts {
		if _, err := r.writeDB.ExecContext(ctx, stmt); err != nil {
			return fmt.Errorf("init sqlite schema: %w", err)
		}
	}
	return nil
}

func (r *SQLiteRepo) InsertOne(ctx context.Context, senderID int32, content string, sendTime int32) (uint32, error) {
	r.writeMu.Lock()
	defer r.writeMu.Unlock()

	res, err := r.writeDB.ExecContext(
		ctx,
		`INSERT INTO bottle(sender_id, content, send_time) VALUES (?, ?, ?)`,
		senderID, content, sendTime,
	)
	if err != nil {
		return 0, fmt.Errorf("insert bottle: %w", err)
	}
	id, err := res.LastInsertId()
	if err != nil {
		return 0, fmt.Errorf("last insert id: %w", err)
	}
	return uint32(id), nil
}

func (r *SQLiteRepo) BatchInsert(ctx context.Context, bottles []model.Bottle) (int64, error) {
	if len(bottles) == 0 {
		return 0, nil
	}
	r.writeMu.Lock()
	defer r.writeMu.Unlock()

	var inserted int64
	for start := 0; start < len(bottles); start += sqliteBatchTxSize {
		end := start + sqliteBatchTxSize
		if end > len(bottles) {
			end = len(bottles)
		}
		tx, err := r.writeDB.BeginTx(ctx, nil)
		if err != nil {
			return inserted, fmt.Errorf("begin batch tx: %w", err)
		}
		stmt, err := tx.PrepareContext(ctx, `INSERT INTO bottle(sender_id, content, send_time) VALUES (?, ?, ?)`)
		if err != nil {
			_ = tx.Rollback()
			return inserted, fmt.Errorf("prepare batch insert: %w", err)
		}
		for i := start; i < end; i++ {
			b := bottles[i]
			if _, err := stmt.ExecContext(ctx, b.SenderID, b.Content, b.SendTime); err != nil {
				_ = stmt.Close()
				_ = tx.Rollback()
				return inserted, fmt.Errorf("exec batch insert at %d: %w", i, err)
			}
		}
		if err := stmt.Close(); err != nil {
			_ = tx.Rollback()
			return inserted, fmt.Errorf("close batch stmt: %w", err)
		}
		if err := tx.Commit(); err != nil {
			return inserted, fmt.Errorf("commit batch tx: %w", err)
		}
		inserted += int64(end - start)
	}
	return inserted, nil
}

func (r *SQLiteRepo) FetchAfterID(ctx context.Context, lastID uint32, limit int) ([]model.Bottle, error) {
	if limit <= 0 {
		limit = 20000
	}
	rows, err := r.readDB.QueryContext(
		ctx,
		`SELECT id, sender_id, content, send_time FROM bottle WHERE id > ? ORDER BY id ASC LIMIT ?`,
		lastID, limit,
	)
	if err != nil {
		return nil, fmt.Errorf("fetch after id %d: %w", lastID, err)
	}
	defer rows.Close()

	capHint := limit
	if capHint > 20000 {
		capHint = 20000
	}
	out := make([]model.Bottle, 0, capHint)
	for rows.Next() {
		var b model.Bottle
		if err := rows.Scan(&b.ID, &b.SenderID, &b.Content, &b.SendTime); err != nil {
			return nil, fmt.Errorf("scan bottle: %w", err)
		}
		out = append(out, b)
	}
	if err := rows.Err(); err != nil {
		return nil, fmt.Errorf("rows err: %w", err)
	}
	return out, nil
}

func (r *SQLiteRepo) GetByIDs(ctx context.Context, ids []uint32) (map[uint32]model.Bottle, error) {
	out := make(map[uint32]model.Bottle, len(ids))
	if len(ids) == 0 {
		return out, nil
	}
	const chunk = 500
	for start := 0; start < len(ids); start += chunk {
		end := start + chunk
		if end > len(ids) {
			end = len(ids)
		}
		part := ids[start:end]
		var sb strings.Builder
		sb.WriteString(`SELECT id, sender_id, content, send_time FROM bottle WHERE id IN (`)
		args := make([]any, len(part))
		for i, id := range part {
			if i > 0 {
				sb.WriteByte(',')
			}
			sb.WriteByte('?')
			args[i] = id
		}
		sb.WriteByte(')')
		rows, err := r.readDB.QueryContext(ctx, sb.String(), args...)
		if err != nil {
			return nil, fmt.Errorf("get by ids: %w", err)
		}
		for rows.Next() {
			var b model.Bottle
			if err := rows.Scan(&b.ID, &b.SenderID, &b.Content, &b.SendTime); err != nil {
				_ = rows.Close()
				return nil, fmt.Errorf("scan get by ids: %w", err)
			}
			out[b.ID] = b
		}
		if err := rows.Err(); err != nil {
			_ = rows.Close()
			return nil, fmt.Errorf("rows err get by ids: %w", err)
		}
		_ = rows.Close()
	}
	return out, nil
}

func (r *SQLiteRepo) Count(ctx context.Context) (int64, error) {
	var n int64
	if err := r.readDB.QueryRowContext(ctx, `SELECT COUNT(*) FROM bottle`).Scan(&n); err != nil {
		return 0, fmt.Errorf("count bottles: %w", err)
	}
	return n, nil
}

func (r *SQLiteRepo) GetUserRecent(ctx context.Context, userID int32) (uint32, []byte, bool, error) {
	var ver uint32
	var data []byte
	err := r.readDB.QueryRowContext(
		ctx,
		`SELECT ver, data FROM user_recent WHERE user_id = ?`,
		userID,
	).Scan(&ver, &data)
	if errors.Is(err, sql.ErrNoRows) {
		return 0, nil, false, nil
	}
	if err != nil {
		return 0, nil, false, fmt.Errorf("get user recent: %w", err)
	}
	return ver, data, true, nil
}

func (r *SQLiteRepo) CASUserRecent(ctx context.Context, userID int32, expectedVer uint32, newVer uint32, data []byte) (bool, error) {
	r.writeMu.Lock()
	defer r.writeMu.Unlock()

	var (
		res sql.Result
		err error
	)
	if expectedVer == 0 {
		res, err = r.writeDB.ExecContext(
			ctx,
			`INSERT OR IGNORE INTO user_recent(user_id, ver, data) VALUES (?, ?, ?)`,
			userID, newVer, data,
		)
	} else {
		res, err = r.writeDB.ExecContext(
			ctx,
			`UPDATE user_recent SET ver = ?, data = ? WHERE user_id = ? AND ver = ?`,
			newVer, data, userID, expectedVer,
		)
	}
	if err != nil {
		return false, fmt.Errorf("cas user recent: %w", err)
	}
	affected, err := res.RowsAffected()
	if err != nil {
		return false, fmt.Errorf("rows affected: %w", err)
	}
	return affected > 0, nil
}

func (r *SQLiteRepo) Close() error {
	var err1, err2 error
	if r.readDB != nil {
		err1 = r.readDB.Close()
	}
	if r.writeDB != nil {
		err2 = r.writeDB.Close()
	}
	if err1 != nil {
		return err1
	}
	return err2
}
