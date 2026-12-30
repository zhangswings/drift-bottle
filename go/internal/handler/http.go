package handler

import (
	"encoding/json"
	"fmt"
	"io"
	"math/rand/v2"
	"net/http"
	"runtime"
	"strconv"
	"strings"
	"sync"
	"time"

	"driftbottle/internal/db"
	"driftbottle/internal/dedup"
	"driftbottle/internal/model"
	"driftbottle/internal/sampler"
	"driftbottle/internal/store"
)

const displayCount = 10

var sampleContents = [...]string{
	"今天海边的风很轻，希望捡到这个瓶子的你一切顺利。",
	"Hello from across the sea! Wishing you a peaceful day.",
	"刚加完班抬头看到月亮很圆，把这份好运分享给陌生人。",
	"A quiet evening, a warm cup of tea, and a tiny message in a bottle.",
	"如果最近觉得累了，记得好好吃顿饭、早点睡一觉。",
	"Life is short; send more kind words out into the world.",
	"在火车上听着歌写下这句话，不知道它会被谁看到。",
	"Somewhere out there, someone is cheering for you right now.",
	"周末准备去爬山看日出，提前把山顶的风寄给你。",
	"Sometimes a small coincidence can brighten the whole week.",
	"刚读完一本很喜欢的书，合上封面的瞬间有点舍不得。",
	"Keep curiosity alive and stay gentle with yourself.",
	"下雨天最适合听雨声发呆，愿你那边也有好心情。",
	"Sending good vibes from a busy little city corner.",
	"试着学一道新菜竟然成功了，成就感拉满的一天！",
	"May your code compile on the first try and your latency stay low.",
}

type Server struct {
	repo      db.Repository
	pool      *store.MemPool
	dedup     dedup.Store
	dedupMode string
	dbDriver  string
	bufPool   sync.Pool
	mux       *http.ServeMux
}

func NewServer(repo db.Repository, pool *store.MemPool, dedupStore dedup.Store, dedupMode, dbDriver string) *Server {
	s := &Server{
		repo:      repo,
		pool:      pool,
		dedup:     dedupStore,
		dedupMode: dedupMode,
		dbDriver:  dbDriver,
		bufPool: sync.Pool{
			New: func() any {
				b := make([]byte, 0, 4096)
				return &b
			},
		},
		mux: http.NewServeMux(),
	}
	s.mux.HandleFunc("/", s.handleBottles)
	s.mux.HandleFunc("/bottles", s.handleBottles)
	s.mux.HandleFunc("/bottles.php", s.handleBottles)
	s.mux.HandleFunc("/api/bottles", s.handleCreateBottle)
	s.mux.HandleFunc("/send.php", s.handleCreateBottle)
	s.mux.HandleFunc("/api/bottles/mock", s.handleMockBottles)
	s.mux.HandleFunc("/mock.php", s.handleMockBottles)
	s.mux.HandleFunc("/stats", s.handleStats)
	s.mux.HandleFunc("/healthz", s.handleStats)
	return s
}

func (s *Server) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	s.mux.ServeHTTP(w, r)
}

func queryParam(rawQuery, key string) (string, bool) {
	for rawQuery != "" {
		var part string
		if i := strings.IndexByte(rawQuery, '&'); i >= 0 {
			part = rawQuery[:i]
			rawQuery = rawQuery[i+1:]
		} else {
			part = rawQuery
			rawQuery = ""
		}
		if len(part) > len(key) && part[len(key)] == '=' && part[:len(key)] == key {
			return part[len(key)+1:], true
		}
	}
	return "", false
}

func (s *Server) handleBottles(w http.ResponseWriter, r *http.Request) {
	t0 := time.Now()
	if r.URL.Path != "/" && r.URL.Path != "/bottles" && r.URL.Path != "/bottles.php" {
		http.NotFound(w, r)
		return
	}
	if r.Method != http.MethodGet && r.Method != http.MethodHead {
		http.Error(w, "method not allowed", http.StatusMethodNotAllowed)
		return
	}

	rawUID, ok := queryParam(r.URL.RawQuery, "userId")
	if !ok || rawUID == "" {
		http.Error(w, "missing required query param: userId", http.StatusBadRequest)
		return
	}
	uid64, err := strconv.ParseInt(rawUID, 10, 32)
	if err != nil {
		http.Error(w, "invalid userId", http.StatusBadRequest)
		return
	}
	userID := int32(uid64)

	snap := s.pool.LoadSnapshot()
	var slotBuf [displayCount]int
	var idBuf [displayCount]uint32

	slots, _, err := s.dedup.SampleAndRecord(r.Context(), userID, func(exclude []uint32) ([]int, []uint32) {
		n := sampler.Sample(snap, userID, exclude, displayCount, rand.Uint64(), slotBuf[:], idBuf[:])
		return slotBuf[:n], idBuf[:n]
	})
	if err != nil {
		http.Error(w, "sampling error: "+err.Error(), http.StatusInternalServerError)
		return
	}

	var contentBuf [displayCount][]byte
	if len(slots) > 0 {
		if err := s.pool.ResolveContents(r.Context(), snap, slots, contentBuf[:len(slots)]); err != nil {
			http.Error(w, "load content error: "+err.Error(), http.StatusInternalServerError)
			return
		}
	}

	var msBuf [24]byte
	elapsedMs := float64(time.Since(t0).Nanoseconds()) / 1e6
	w.Header().Set("X-Server-Time-Ms", string(strconv.AppendFloat(msBuf[:0], elapsedMs, 'f', 3, 64)))

	format, _ := queryParam(r.URL.RawQuery, "format")
	if format == "json" {
		resp := make([]model.Bottle, len(slots))
		for i, slot := range slots {
			id, senderID, sendTime := snap.GetMetaBySlot(slot)
			resp[i] = model.Bottle{
				ID:       id,
				SenderID: senderID,
				SendTime: sendTime,
				Content:  string(contentBuf[i]),
			}
		}
		w.Header().Set("Content-Type", "application/json; charset=utf-8")
		_ = json.NewEncoder(w).Encode(resp)
		return
	}

	bufPtr := s.bufPool.Get().(*[]byte)
	b := (*bufPtr)[:0]
	b = append(b, `<!DOCTYPE html><html><head><meta charset="utf-8"><title>漂流瓶</title></head><body><h3>userId=`...)
	b = strconv.AppendInt(b, int64(userID), 10)
	b = append(b, `</h3><ul>`...)

	for i, slot := range slots {
		id, senderID, sendTime := snap.GetMetaBySlot(slot)
		b = append(b, `<li data-id="`...)
		b = strconv.AppendUint(b, uint64(id), 10)
		b = append(b, `" data-sender="`...)
		b = strconv.AppendInt(b, int64(senderID), 10)
		b = append(b, `" data-time="`...)
		b = strconv.AppendInt(b, int64(sendTime), 10)
		b = append(b, `">sender=`...)
		b = strconv.AppendInt(b, int64(senderID), 10)
		b = append(b, ` | time=`...)
		b = strconv.AppendInt(b, int64(sendTime), 10)
		b = append(b, ` | `...)
		b = appendEscapedHTML(b, contentBuf[i])
		b = append(b, `</li>`...)
	}
	b = append(b, `</ul></body></html>`...)

	var lenBuf [20]byte
	w.Header().Set("Content-Type", "text/html; charset=utf-8")
	w.Header().Set("Content-Length", string(strconv.AppendInt(lenBuf[:0], int64(len(b)), 10)))
	_, _ = w.Write(b)

	*bufPtr = b
	s.bufPool.Put(bufPtr)
}

func appendEscapedHTML(dst, src []byte) []byte {
	last := 0
	for i := 0; i < len(src); i++ {
		var esc string
		switch src[i] {
		case '&':
			esc = "&amp;"
		case '<':
			esc = "&lt;"
		case '>':
			esc = "&gt;"
		case '"':
			esc = "&quot;"
		case '\'':
			esc = "&#39;"
		default:
			continue
		}
		dst = append(dst, src[last:i]...)
		dst = append(dst, esc...)
		last = i + 1
	}
	if last < len(src) {
		dst = append(dst, src[last:]...)
	}
	return dst
}

type createBottleRequest struct {
	SenderID int32  `json:"senderId"`
	Content  string `json:"content"`
	SendTime int32  `json:"sendTime"`
}

func (s *Server) handleCreateBottle(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		http.Error(w, "method not allowed", http.StatusMethodNotAllowed)
		return
	}

	var req createBottleRequest
	ct := r.Header.Get("Content-Type")
	if strings.Contains(ct, "application/json") || (r.ContentLength > 0 && !strings.Contains(ct, "form")) {
		if err := json.NewDecoder(io.LimitReader(r.Body, 4096)).Decode(&req); err != nil {
			http.Error(w, "invalid json body: "+err.Error(), http.StatusBadRequest)
			return
		}
	} else {
		q := r.URL.Query()
		if v := q.Get("senderId"); v != "" {
			parsed, err := strconv.ParseInt(v, 10, 32)
			if err != nil {
				http.Error(w, "invalid senderId", http.StatusBadRequest)
				return
			}
			req.SenderID = int32(parsed)
		} else if v := r.FormValue("senderId"); v != "" {
			parsed, err := strconv.ParseInt(v, 10, 32)
			if err != nil {
				http.Error(w, "invalid senderId", http.StatusBadRequest)
				return
			}
			req.SenderID = int32(parsed)
		}
		if v := q.Get("content"); v != "" {
			req.Content = v
		} else {
			req.Content = r.FormValue("content")
		}
		if v := q.Get("sendTime"); v != "" {
			parsed, err := strconv.ParseInt(v, 10, 32)
			if err != nil {
				http.Error(w, "invalid sendTime", http.StatusBadRequest)
				return
			}
			req.SendTime = int32(parsed)
		}
	}

	if err := model.ValidateContent(req.Content); err != nil {
		http.Error(w, err.Error(), http.StatusBadRequest)
		return
	}
	if req.SendTime == 0 {
		req.SendTime = int32(time.Now().Unix())
	}

	id, err := s.repo.InsertOne(r.Context(), req.SenderID, req.Content, req.SendTime)
	if err != nil {
		http.Error(w, "insert error: "+err.Error(), http.StatusInternalServerError)
		return
	}
	_, _ = s.pool.SyncAll(r.Context())

	w.Header().Set("Content-Type", "application/json; charset=utf-8")
	w.WriteHeader(http.StatusCreated)
	_ = json.NewEncoder(w).Encode(model.Bottle{
		ID:       id,
		SenderID: req.SenderID,
		SendTime: req.SendTime,
		Content:  req.Content,
	})
}

type mockRequest struct {
	Count       int   `json:"count"`
	Users       int   `json:"users"`
	SpanSeconds int64 `json:"spanSeconds"`
}

func (s *Server) handleMockBottles(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		http.Error(w, "method not allowed", http.StatusMethodNotAllowed)
		return
	}

	req := mockRequest{
		Count:       1000,
		Users:       10000,
		SpanSeconds: 30 * 86400,
	}
	if r.ContentLength > 0 && strings.Contains(r.Header.Get("Content-Type"), "application/json") {
		_ = json.NewDecoder(io.LimitReader(r.Body, 4096)).Decode(&req)
	}
	q := r.URL.Query()
	if v := q.Get("count"); v != "" {
		if n, err := strconv.Atoi(v); err == nil {
			req.Count = n
		}
	}
	if v := q.Get("users"); v != "" {
		if n, err := strconv.Atoi(v); err == nil {
			req.Users = n
		}
	}
	if v := q.Get("spanSeconds"); v != "" {
		if n, err := strconv.ParseInt(v, 10, 64); err == nil {
			req.SpanSeconds = n
		}
	}
	if req.Count <= 0 {
		http.Error(w, "count must be > 0", http.StatusBadRequest)
		return
	}
	if req.Users <= 0 {
		req.Users = 10000
	}
	if req.SpanSeconds <= 0 {
		req.SpanSeconds = 30 * 86400
	}

	start := time.Now()
	baseTime := start.Unix() - req.SpanSeconds
	const chunkLen = 50000
	var totalInserted int64
	bufCap := req.Count
	if bufCap > chunkLen {
		bufCap = chunkLen
	}
	buf := make([]model.Bottle, 0, bufCap)
	rng := rand.New(rand.NewPCG(uint64(start.UnixNano()), uint64(req.Count)))

	for i := 0; i < req.Count; i++ {
		ts := baseTime + (int64(i)*req.SpanSeconds)/int64(req.Count)
		sender := int32(rng.IntN(req.Users) + 1)
		tpl := sampleContents[rng.IntN(len(sampleContents))]
		buf = append(buf, model.Bottle{
			SenderID: sender,
			SendTime: int32(ts),
			Content:  fmt.Sprintf("#%d %s", i+1, tpl),
		})
		if len(buf) == chunkLen || i == req.Count-1 {
			n, err := s.repo.BatchInsert(r.Context(), buf)
			if err != nil {
				http.Error(w, "batch insert error: "+err.Error(), http.StatusInternalServerError)
				return
			}
			totalInserted += n
			buf = buf[:0]
		}
	}

	if _, err := s.pool.SyncAll(r.Context()); err != nil {
		http.Error(w, "sync mempool error: "+err.Error(), http.StatusInternalServerError)
		return
	}
	snap := s.pool.LoadSnapshot()

	w.Header().Set("Content-Type", "application/json; charset=utf-8")
	_ = json.NewEncoder(w).Encode(map[string]any{
		"inserted":    totalInserted,
		"elapsedMs":   time.Since(start).Milliseconds(),
		"totalLoaded": snap.Total(),
		"maxID":       snap.MaxID(),
	})
}

func (s *Server) handleStats(w http.ResponseWriter, _ *http.Request) {
	var ms runtime.MemStats
	runtime.ReadMemStats(&ms)
	snap := s.pool.LoadSnapshot()

	w.Header().Set("Content-Type", "application/json; charset=utf-8")
	_ = json.NewEncoder(w).Encode(map[string]any{
		"edition":       "go",
		"totalLoaded":   snap.Total(),
		"maxID":         snap.MaxID(),
		"isTimeOrdered": snap.IsTimeOrdered(),
		"dedupMode":     s.dedupMode,
		"dbDriver":      s.dbDriver,
		"activeArenaMB": float64(s.pool.ActiveArenaBytes()) / (1024 * 1024),
		"evictedChunks": s.pool.EvictedChunks(),
		"allocMB":       float64(ms.Alloc) / (1024 * 1024),
		"heapInuseMB":   float64(ms.HeapInuse) / (1024 * 1024),
		"sysMB":         float64(ms.Sys) / (1024 * 1024),
		"numGC":         ms.NumGC,
		"gomaxprocs":    runtime.GOMAXPROCS(0),
	})
}
