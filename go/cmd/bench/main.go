package main

import (
	"bytes"
	"encoding/json"
	"flag"
	"fmt"
	"io"
	"math/rand/v2"
	"net/http"
	"os"
	"sort"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"time"
)

type parsedBottle struct {
	id     uint32
	sender int32
	ts     int32
}

type statsResp struct {
	Edition       string  `json:"edition"`
	TotalLoaded   int     `json:"totalLoaded"`
	MaxID         uint32  `json:"maxID"`
	IsTimeOrdered bool    `json:"isTimeOrdered"`
	DedupMode     string  `json:"dedupMode"`
	DBDriver      string  `json:"dbDriver"`
	ActiveArenaMB float64 `json:"activeArenaMB"`
	EvictedChunks int     `json:"evictedChunks"`
	AllocMB       float64 `json:"allocMB"`
	HeapInuseMB   float64 `json:"heapInuseMB"`
	SysMB         float64 `json:"sysMB"`
	NumGC         uint32  `json:"numGC"`
	GOMAXPROCS    int     `json:"gomaxprocs"`
}

func main() {
	var (
		mode         = flag.String("mode", "all", "Mode: verify | bench | all")
		targetsRaw   = flag.String("targets", "http://127.0.0.1:8080", "Comma-separated base URLs")
		concurrency  = flag.Int("concurrency", 64, "Benchmark concurrency")
		duration     = flag.Duration("duration", 10*time.Second, "Benchmark duration")
		users        = flag.Int("users", 10000, "User ID range [1, users]")
		verifyUsers  = flag.Int("verify-users", 20, "Number of users to verify sequential 3-round dedup")
		verifyRounds = flag.Int("verify-rounds", 200, "Sequential requests per verified user")
		distSamples  = flag.Int("dist-samples", 50000, "Bottle impressions to sample for recency check")
	)
	flag.Parse()

	var targets []string
	for _, t := range strings.Split(*targetsRaw, ",") {
		t = strings.TrimSpace(strings.TrimRight(t, "/"))
		if t != "" {
			targets = append(targets, t)
		}
	}
	if len(targets) == 0 {
		fatalf("no targets specified")
	}

	client := &http.Client{
		Timeout: 10 * time.Second,
		Transport: &http.Transport{
			MaxIdleConns:        *concurrency * 4,
			MaxIdleConnsPerHost: *concurrency * 2,
			IdleConnTimeout:     90 * time.Second,
			DisableCompression:  true,
		},
	}

	switch *mode {
	case "verify":
		runVerify(client, targets, *users, *verifyUsers, *verifyRounds, *distSamples)
	case "bench":
		runBench(client, targets, *concurrency, *duration, *users)
	case "all":
		runVerify(client, targets, *users, *verifyUsers, *verifyRounds, *distSamples)
		runBench(client, targets, *concurrency, *duration, *users)
	default:
		fatalf("unsupported --mode: %s", *mode)
	}
}

func fatalf(format string, args ...any) {
	fmt.Fprintf(os.Stderr, "FAIL: "+format+"\n", args...)
	os.Exit(1)
}

func fetchStats(client *http.Client, target string) (statsResp, error) {
	var s statsResp
	resp, err := client.Get(target + "/stats")
	if err != nil {
		return s, err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return s, fmt.Errorf("status %d", resp.StatusCode)
	}
	return s, json.NewDecoder(resp.Body).Decode(&s)
}

func fetchBottles(client *http.Client, target string, userID int) ([]parsedBottle, float64, error) {
	resp, err := client.Get(fmt.Sprintf("%s/bottles?userId=%d", target, userID))
	if err != nil {
		return nil, 0, err
	}
	defer resp.Body.Close()
	body, err := io.ReadAll(resp.Body)
	if err != nil {
		return nil, 0, err
	}
	if resp.StatusCode != http.StatusOK {
		return nil, 0, fmt.Errorf("status %d: %s", resp.StatusCode, string(body))
	}
	sms, _ := strconv.ParseFloat(resp.Header.Get("X-Server-Time-Ms"), 64)
	bottles, err := parseHTMLBottles(body)
	return bottles, sms, err
}

func parseHTMLBottles(body []byte) ([]parsedBottle, error) {
	out := make([]parsedBottle, 0, 10)
	s := string(body)
	for {
		idx := strings.Index(s, `<li data-id="`)
		if idx < 0 {
			break
		}
		s = s[idx+len(`<li data-id="`):]
		endID := strings.IndexByte(s, '"')
		if endID < 0 {
			return nil, fmt.Errorf("malformed data-id")
		}
		id, err := strconv.ParseUint(s[:endID], 10, 32)
		if err != nil {
			return nil, err
		}
		s = s[endID+1:]

		sIdx := strings.Index(s, `data-sender="`)
		if sIdx < 0 {
			return nil, fmt.Errorf("missing data-sender")
		}
		s = s[sIdx+len(`data-sender="`):]
		endSender := strings.IndexByte(s, '"')
		if endSender < 0 {
			return nil, fmt.Errorf("malformed data-sender")
		}
		sender, err := strconv.ParseInt(s[:endSender], 10, 32)
		if err != nil {
			return nil, err
		}
		s = s[endSender+1:]

		tIdx := strings.Index(s, `data-time="`)
		if tIdx < 0 {
			return nil, fmt.Errorf("missing data-time")
		}
		s = s[tIdx+len(`data-time="`):]
		endTime := strings.IndexByte(s, '"')
		if endTime < 0 {
			return nil, fmt.Errorf("malformed data-time")
		}
		ts, err := strconv.ParseInt(s[:endTime], 10, 32)
		if err != nil {
			return nil, err
		}
		s = s[endTime+1:]

		out = append(out, parsedBottle{id: uint32(id), sender: int32(sender), ts: int32(ts)})
	}
	return out, nil
}

func runVerify(client *http.Client, targets []string, users, verifyUsers, verifyRounds, distSamples int) {
	fmt.Printf("=== GO VERIFY (targets=%v) ===\n", targets)

	var baseStats statsResp
	for i, t := range targets {
		st, err := fetchStats(client, t)
		if err != nil {
			fatalf("fetch /stats on %s: %v", t, err)
		}
		fmt.Printf("  Node %d (%s): totalLoaded=%d maxID=%d dedup=%s db=%s arenaMB=%.1f allocMB=%.1f sysMB=%.1f numGC=%d gomaxprocs=%d\n",
			i, t, st.TotalLoaded, st.MaxID, st.DedupMode, st.DBDriver, st.ActiveArenaMB, st.AllocMB, st.SysMB, st.NumGC, st.GOMAXPROCS)
		if i == 0 {
			baseStats = st
		} else if st.TotalLoaded != baseStats.TotalLoaded {
			fatalf("node count mismatch: node0=%d node%d=%d", baseStats.TotalLoaded, i, st.TotalLoaded)
		}
	}
	if baseStats.TotalLoaded < 30 {
		fatalf("need at least 30 bottles to verify, got %d", baseStats.TotalLoaded)
	}

	selfViolations, pageDupViolations, windowDupViolations, countViolations, totalPages := 0, 0, 0, 0, 0
	maxServerMs := 0.0
	for u := 1; u <= verifyUsers; u++ {
		var prev1, prev2 map[uint32]struct{}
		for r := 0; r < verifyRounds; r++ {
			target := targets[(u+r)%len(targets)]
			bottles, sms, err := fetchBottles(client, target, u)
			if err != nil {
				fatalf("verify fetch user=%d round=%d target=%s: %v", u, r, target, err)
			}
			if sms > maxServerMs {
				maxServerMs = sms
			}
			totalPages++
			if len(bottles) != 10 {
				countViolations++
			}
			cur := make(map[uint32]struct{}, len(bottles))
			for _, b := range bottles {
				if b.sender == int32(u) {
					selfViolations++
				}
				if _, dup := cur[b.id]; dup {
					pageDupViolations++
				}
				if prev1 != nil {
					if _, dup := prev1[b.id]; dup {
						windowDupViolations++
					}
				}
				if prev2 != nil {
					if _, dup := prev2[b.id]; dup {
						windowDupViolations++
					}
				}
				cur[b.id] = struct{}{}
			}
			prev2 = prev1
			prev1 = cur
		}
	}
	fmt.Printf("  [1] Sequential 3-round dedup (%d users x %d rounds = %d pages): countErr=%d selfErr=%d pageDup=%d win3Dup=%d maxServerMs=%.3f\n",
		verifyUsers, verifyRounds, totalPages, countViolations, selfViolations, pageDupViolations, windowDupViolations, maxServerMs)
	if countViolations > 0 || selfViolations > 0 || pageDupViolations > 0 || windowDupViolations > 0 {
		fatalf("functional invariant violated")
	}

	const raceUser = 999999
	const raceWorkers = 20
	var raceErrs atomic.Int64
	var wg sync.WaitGroup
	wg.Add(raceWorkers)
	for i := 0; i < raceWorkers; i++ {
		go func(i int) {
			defer wg.Done()
			bottles, _, err := fetchBottles(client, targets[i%len(targets)], raceUser)
			if err != nil || len(bottles) != 10 {
				raceErrs.Add(1)
				return
			}
			seen := make(map[uint32]struct{}, 10)
			for _, b := range bottles {
				if b.sender == raceUser {
					raceErrs.Add(1)
					return
				}
				if _, dup := seen[b.id]; dup {
					raceErrs.Add(1)
					return
				}
				seen[b.id] = struct{}{}
			}
		}(i)
	}
	wg.Wait()
	fmt.Printf("  [2] Same-user concurrent burst (%d reqs): errors=%d\n", raceWorkers, raceErrs.Load())
	if raceErrs.Load() > 0 {
		fatalf("same-user concurrency check failed")
	}

	maxID := baseStats.MaxID
	totalN := uint64(baseStats.TotalLoaded)
	pagesNeeded := (distSamples + 9) / 10
	var tierHits, tierSizes [4]int64
	if totalN <= 1000 {
		tierSizes[0] = int64(totalN)
	} else {
		tierSizes[0] = 1000
		rem := int64(totalN) - 1000
		if rem <= 9000 {
			tierSizes[1] = rem
		} else {
			tierSizes[1] = 9000
			rem -= 9000
			if rem <= 90000 {
				tierSizes[2] = rem
			} else {
				tierSizes[2] = 90000
				tierSizes[3] = rem - 90000
			}
		}
	}

	collected := 0
	for p := 0; p < pagesNeeded; p++ {
		bottles, _, err := fetchBottles(client, targets[p%len(targets)], 10000+(p%users))
		if err != nil {
			fatalf("dist fetch page=%d: %v", p, err)
		}
		for _, b := range bottles {
			age := int64(maxID) - int64(b.id)
			if age < 0 {
				age = 0
			}
			switch {
			case age < 1000:
				tierHits[0]++
			case age < 10000:
				tierHits[1]++
			case age < 100000:
				tierHits[2]++
			default:
				tierHits[3]++
			}
			collected++
		}
	}

	fmt.Printf("  [3] Recency distribution (%d impressions across %d bottles):\n", collected, totalN)
	labels := [4]string{"Tier 0 (newest 1k)", "Tier 1 (1k..10k)", "Tier 2 (10k..100k)", "Tier 3 (100k..N)"}
	prevProb := 0.0
	hasPrev := false
	for i := 0; i < 4; i++ {
		if tierSizes[i] == 0 {
			continue
		}
		share := float64(tierHits[i]) / float64(collected) * 100
		perBottleProb := float64(tierHits[i]) / (float64(collected) * float64(tierSizes[i]))
		fmt.Printf("      %-20s size=%7d hits=%6d share=%5.2f%% per-bottle=%.3e\n",
			labels[i], tierSizes[i], tierHits[i], share, perBottleProb)
		if hasPrev && perBottleProb >= prevProb {
			fatalf("recency probability not strictly decreasing: tier%d=%.3e >= tier%d=%.3e",
				i, perBottleProb, i-1, prevProb)
		}
		prevProb = perBottleProb
		hasPrev = true
	}

	if len(targets) >= 2 {
		payload := []byte(`{"senderId":777777,"content":"sync-probe-go"}`)
		req, _ := http.NewRequest(http.MethodPost, targets[0]+"/api/bottles", bytes.NewReader(payload))
		req.Header.Set("Content-Type", "application/json")
		resp, err := client.Do(req)
		if err != nil {
			fatalf("sync probe POST: %v", err)
		}
		body, _ := io.ReadAll(resp.Body)
		_ = resp.Body.Close()
		if resp.StatusCode != http.StatusCreated {
			fatalf("sync probe POST status=%d body=%s", resp.StatusCode, string(body))
		}
		var created struct {
			ID uint32 `json:"id"`
		}
		if err := json.Unmarshal(body, &created); err != nil {
			fatalf("sync probe unmarshal: %v", err)
		}
		start := time.Now()
		synced := false
		for time.Since(start) < 2*time.Second {
			if st, err := fetchStats(client, targets[1]); err == nil && st.MaxID >= created.ID {
				fmt.Printf("  [4] Cross-node sync: inserted id=%d on node0 -> visible on node1 in %v\n",
					created.ID, time.Since(start).Round(time.Millisecond))
				synced = true
				break
			}
			time.Sleep(20 * time.Millisecond)
		}
		if !synced {
			fatalf("cross-node sync timeout for id=%d", created.ID)
		}
	}

	fmt.Println("  PASS: all Go functional, concurrency, statistical, and sync checks passed!")
}

func runBench(client *http.Client, targets []string, concurrency int, duration time.Duration, users int) {
	fmt.Printf("=== GO BENCH (targets=%v concurrency=%d duration=%v users=%d) ===\n",
		targets, concurrency, duration, users)

	warmEnd := time.Now().Add(500 * time.Millisecond)
	var warmWG sync.WaitGroup
	warmCount := concurrency
	if warmCount > 16 {
		warmCount = 16
	}
	warmWG.Add(warmCount)
	for i := 0; i < warmCount; i++ {
		go func(id int) {
			defer warmWG.Done()
			rng := rand.New(rand.NewPCG(uint64(id+1), 0xdeadbeef))
			for time.Now().Before(warmEnd) {
				resp, err := client.Get(fmt.Sprintf("%s/bottles?userId=%d", targets[id%len(targets)], rng.IntN(users)+1))
				if err == nil {
					_, _ = io.Copy(io.Discard, resp.Body)
					_ = resp.Body.Close()
				}
			}
		}(i)
	}
	warmWG.Wait()

	var totalReqs, totalErrors, non200, totalBytes atomic.Int64
	latBuckets := make([][]int64, concurrency)
	srvBuckets := make([][]int64, concurrency)
	for i := range latBuckets {
		latBuckets[i] = make([]int64, 0, 8192)
		srvBuckets[i] = make([]int64, 0, 8192)
	}

	stopAt := time.Now().Add(duration)
	start := time.Now()
	var wg sync.WaitGroup
	wg.Add(concurrency)
	for i := 0; i < concurrency; i++ {
		go func(workerID int) {
			defer wg.Done()
			rng := rand.New(rand.NewPCG(uint64(workerID+101), uint64(start.UnixNano())))
			localLats := latBuckets[workerID]
			localSrv := srvBuckets[workerID]
			tLen := len(targets)
			idx := workerID % tLen

			for time.Now().Before(stopAt) {
				url := targets[idx] + "/bottles?userId=" + strconv.Itoa(rng.IntN(users)+1)
				idx++
				if idx == tLen {
					idx = 0
				}
				t0 := time.Now()
				resp, err := client.Get(url)
				if err != nil {
					totalErrors.Add(1)
					continue
				}
				n, readErr := io.Copy(io.Discard, resp.Body)
				_ = resp.Body.Close()
				dt := time.Since(t0).Nanoseconds()
				if readErr != nil {
					totalErrors.Add(1)
					continue
				}
				if resp.StatusCode != http.StatusOK {
					non200.Add(1)
					continue
				}
				totalReqs.Add(1)
				totalBytes.Add(n)
				localLats = append(localLats, dt)
				if sms, err := strconv.ParseFloat(resp.Header.Get("X-Server-Time-Ms"), 64); err == nil {
					localSrv = append(localSrv, int64(sms*1e6))
				}
			}
			latBuckets[workerID] = localLats
			srvBuckets[workerID] = localSrv
		}(i)
	}
	wg.Wait()
	elapsed := time.Since(start)

	printLatency := func(label string, buckets [][]int64) {
		totalSamples := 0
		for _, b := range buckets {
			totalSamples += len(b)
		}
		if totalSamples == 0 {
			return
		}
		all := make([]int64, 0, totalSamples)
		var sum int64
		for _, b := range buckets {
			all = append(all, b...)
			for _, v := range b {
				sum += v
			}
		}
		sort.Slice(all, func(i, j int) bool { return all[i] < all[j] })
		pct := func(p float64) time.Duration {
			return time.Duration(all[int(float64(len(all)-1)*p)])
		}
		avg := time.Duration(sum / int64(len(all)))
		maxLat := time.Duration(all[len(all)-1])
		fmt.Printf("  %-8s  avg=%v  p50=%v  p90=%v  p95=%v  p99=%v  p99.9=%v  max=%v\n",
			label,
			avg.Round(time.Microsecond),
			pct(0.50).Round(time.Microsecond),
			pct(0.90).Round(time.Microsecond),
			pct(0.95).Round(time.Microsecond),
			pct(0.99).Round(time.Microsecond),
			pct(0.999).Round(time.Microsecond),
			maxLat.Round(time.Microsecond),
		)
	}

	reqs := totalReqs.Load()
	qps := float64(reqs) / elapsed.Seconds()
	mbps := float64(totalBytes.Load()) / (1024 * 1024) / elapsed.Seconds()

	fmt.Printf("  Elapsed:  %v\n", elapsed.Round(time.Millisecond))
	fmt.Printf("  Requests: %d (errors=%d, non200=%d)\n", reqs, totalErrors.Load(), non200.Load())
	fmt.Printf("  QPS:      %.1f req/s (%.2f MB/s body)\n", qps, mbps)
	printLatency("Client:", latBuckets)
	printLatency("Server:", srvBuckets)

	for i, t := range targets {
		if st, err := fetchStats(client, t); err == nil {
			fmt.Printf("  Node %d stats: totalLoaded=%d arenaMB=%.1f allocMB=%.1f heapInuseMB=%.1f sysMB=%.1f numGC=%d gomaxprocs=%d\n",
				i, st.TotalLoaded, st.ActiveArenaMB, st.AllocMB, st.HeapInuseMB, st.SysMB, st.NumGC, st.GOMAXPROCS)
		}
	}
}
