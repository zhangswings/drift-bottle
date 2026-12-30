package db

import (
	"context"
	"database/sql"
	"errors"
	"fmt"
	"strings"
	"time"

	_ "github.com/go-sql-driver/mysql"

	"driftbottle/internal/model"
)

const mysqlBatchSize = 2000

type MySQLRepo struct {
	db *sql.DB
}

func OpenMySQL(dsn string) (*MySQLRepo, error) {
	db, err := sql.Open("mysql", dsn)
	if err != nil {
		return nil, fmt.Errorf("open mysql: %w", err)
	}
	db.SetMaxOpenConns(64)
	db.SetMaxIdleConns(32)
	db.SetConnMaxLifetime(5 * time.Minute)
	return &MySQLRepo{db: db}, nil
}

func (r *MySQLRepo) InitSchema(ctx context.Context) error {
	stmts := []string{
		`CREATE TABLE IF NOT EXISTS bottle (
			id INT UNSIGNED NOT NULL AUTO_INCREMENT,
			sender_id INT NOT NULL,
			content VARCHAR(120) NOT NULL,
			send_time INT NOT NULL,
			PRIMARY KEY (id)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;`,
		`CREATE TABLE IF NOT EXISTS user_recent (
			user_id INT NOT NULL,
			ver INT UNSIGNED NOT NULL,
			data VARBINARY(86) NOT NULL,
			PRIMARY KEY (user_id)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;`,
	}
	for _, stmt := range stmts {
		if _, err := r.db.ExecContext(ctx, stmt); err != nil {
			return fmt.Errorf("init mysql schema: %w", err)
		}
	}
	return nil
}

func (r *MySQLRepo) InsertOne(ctx context.Context, senderID int32, content string, sendTime int32) (uint32, error) {
	res, err := r.db.ExecContext(
		ctx,
		`INSERT INTO bottle (sender_id, content, send_time) VALUES (?, ?, ?)`,
		senderID, content, sendTime,
	)
	if err != nil {
		return 0, fmt.Errorf("mysql insert bottle: %w", err)
	}
	id, err := res.LastInsertId()
	if err != nil {
		return 0, fmt.Errorf("mysql last insert id: %w", err)
	}
	return uint32(id), nil
}

func (r *MySQLRepo) BatchInsert(ctx context.Context, bottles []model.Bottle) (int64, error) {
	if len(bottles) == 0 {
		return 0, nil
	}
	var inserted int64
	for start := 0; start < len(bottles); start += mysqlBatchSize {
		end := start + mysqlBatchSize
		if end > len(bottles) {
			end = len(bottles)
		}
		part := bottles[start:end]
		var sb strings.Builder
		sb.WriteString(`INSERT INTO bottle (sender_id, content, send_time) VALUES `)
		args := make([]any, 0, len(part)*3)
		for i, b := range part {
			if i > 0 {
				sb.WriteByte(',')
			}
			sb.WriteString(`(?,?,?)`)
			args = append(args, b.SenderID, b.Content, b.SendTime)
		}
		if _, err := r.db.ExecContext(ctx, sb.String(), args...); err != nil {
			return inserted, fmt.Errorf("mysql batch insert at %d: %w", start, err)
		}
		inserted += int64(len(part))
	}
	return inserted, nil
}

func (r *MySQLRepo) FetchAfterID(ctx context.Context, lastID uint32, limit int) ([]model.Bottle, error) {
	if limit <= 0 {
		limit = 20000
	}
	rows, err := r.db.QueryContext(
		ctx,
		`SELECT id, sender_id, content, send_time FROM bottle WHERE id > ? ORDER BY id ASC LIMIT ?`,
		lastID, limit,
	)
	if err != nil {
		return nil, fmt.Errorf("mysql fetch after id %d: %w", lastID, err)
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
			return nil, fmt.Errorf("mysql scan bottle: %w", err)
		}
		out = append(out, b)
	}
	if err := rows.Err(); err != nil {
		return nil, fmt.Errorf("mysql rows err: %w", err)
	}
	return out, nil
}

func (r *MySQLRepo) GetByIDs(ctx context.Context, ids []uint32) (map[uint32]model.Bottle, error) {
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
		rows, err := r.db.QueryContext(ctx, sb.String(), args...)
		if err != nil {
			return nil, fmt.Errorf("mysql get by ids: %w", err)
		}
		for rows.Next() {
			var b model.Bottle
			if err := rows.Scan(&b.ID, &b.SenderID, &b.Content, &b.SendTime); err != nil {
				_ = rows.Close()
				return nil, fmt.Errorf("mysql scan get by ids: %w", err)
			}
			out[b.ID] = b
		}
		if err := rows.Err(); err != nil {
			_ = rows.Close()
			return nil, fmt.Errorf("mysql rows err get by ids: %w", err)
		}
		_ = rows.Close()
	}
	return out, nil
}

func (r *MySQLRepo) Count(ctx context.Context) (int64, error) {
	var n int64
	if err := r.db.QueryRowContext(ctx, `SELECT COUNT(*) FROM bottle`).Scan(&n); err != nil {
		return 0, fmt.Errorf("mysql count bottles: %w", err)
	}
	return n, nil
}

func (r *MySQLRepo) GetUserRecent(ctx context.Context, userID int32) (uint32, []byte, bool, error) {
	var ver uint32
	var data []byte
	err := r.db.QueryRowContext(
		ctx,
		`SELECT ver, data FROM user_recent WHERE user_id = ?`,
		userID,
	).Scan(&ver, &data)
	if errors.Is(err, sql.ErrNoRows) {
		return 0, nil, false, nil
	}
	if err != nil {
		return 0, nil, false, fmt.Errorf("mysql get user recent: %w", err)
	}
	return ver, data, true, nil
}

func (r *MySQLRepo) CASUserRecent(ctx context.Context, userID int32, expectedVer uint32, newVer uint32, data []byte) (bool, error) {
	var (
		res sql.Result
		err error
	)
	if expectedVer == 0 {
		res, err = r.db.ExecContext(
			ctx,
			`INSERT IGNORE INTO user_recent (user_id, ver, data) VALUES (?, ?, ?)`,
			userID, newVer, data,
		)
	} else {
		res, err = r.db.ExecContext(
			ctx,
			`UPDATE user_recent SET ver = ?, data = ? WHERE user_id = ? AND ver = ?`,
			newVer, data, userID, expectedVer,
		)
	}
	if err != nil {
		return false, fmt.Errorf("mysql cas user recent: %w", err)
	}
	affected, err := res.RowsAffected()
	if err != nil {
		return false, fmt.Errorf("mysql rows affected: %w", err)
	}
	return affected > 0, nil
}

func (r *MySQLRepo) Close() error {
	if r.db != nil {
		return r.db.Close()
	}
	return nil
}
