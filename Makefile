PHP ?= php
GO ?= go
PORT ?= 18081
COUNT ?= 1000000
USERS ?= 10000
TARGETS ?= http://127.0.0.1:$(PORT)
DB_DSN ?= $(PWD)/data/bottles.db
CACHE_DIR ?= $(PWD)/data/node1
DEDUP_MODE ?= db
READ_MODE ?= binfile

.PHONY: help lint test serve seed verify bench clean lint-php84 test-php84 serve-php84 verify-php84 bench-php84 test-go build-go

help:
	@echo "Drift Bottle (PHP 5 / PHP 8.4 / Go) Makefile targets:"
	@echo "  make lint         - PHP 5.3-8.4 classic syntax & compatibility check"
	@echo "  make test         - PHP 5.3-8.4 classic unit tests"
	@echo "  make serve        - Start classic PHP server (4 workers)"
	@echo "  make seed         - Seed COUNT bottles (default: 1000000)"
	@echo "  make verify       - Verify classic edition invariants & distribution"
	@echo "  make bench        - Run classic HTTP multi-process benchmark"
	@echo "  make lint-php84   - Lint modern PHP 8.4 edition (php84/)"
	@echo "  make test-php84   - Run modern PHP 8.4 unit tests"
	@echo "  make serve-php84  - Start modern PHP 8.4 server (4 workers)"
	@echo "  make verify-php84 - Verify modern PHP 8.4 invariants & distribution"
	@echo "  make bench-php84  - Run modern PHP 8.4 HTTP benchmark"
	@echo "  make test-go      - Run Go vet + -race unit tests (go/)"
	@echo "  make build-go     - Build Go server & bench binaries (go/bin/)"
	@echo "  make clean        - Remove local data/ directory"

lint:
	@set -e; \
	for f in src/*.php public/*.php tools/*.php bin/*.php; do \
		$(PHP) -l "$$f"; \
	done
	@if grep -rnE '\?\?|declare\(strict_types|random_int\(|str_starts_with\(|str_contains\(|\bfinally\b|\bThrowable\b|mysql_connect|mysql_query' src/ public/ tools/ bin/; then \
		echo "FAIL: found PHP 7/8-only or deprecated mysql_* construct"; exit 1; \
	else \
		echo "OK: zero forbidden PHP 7/8 or deprecated mysql_* constructs"; \
	fi
	@if grep -rnE '(return|=|\(|,)\s*\[' src/ public/ tools/ bin/; then \
		echo "FAIL: found PHP 5.4+ short array syntax"; exit 1; \
	else \
		echo "OK: zero short arrays (PHP 5.3 compatible)"; \
	fi

test:
	$(PHP) tools/verify_and_bench.php --mode=unit

serve:
	mkdir -p $(CACHE_DIR)
	DB_DRIVER=sqlite DB_DSN=$(DB_DSN) READ_MODE=$(READ_MODE) DEDUP_MODE=$(DEDUP_MODE) \
		CACHE_DIR=$(CACHE_DIR) SYNC_INTERVAL_MS=200 PHP_CLI_SERVER_WORKERS=4 \
		$(PHP) -S 127.0.0.1:$(PORT) -t public public/index.php

seed:
	curl -s -X POST "http://127.0.0.1:$(PORT)/api/bottles/mock?count=$(COUNT)&users=$(USERS)" && echo ""

verify:
	$(PHP) tools/verify_and_bench.php --mode=verify --targets=$(TARGETS) --verify-users=10 --verify-rounds=60 --dist-samples=20000

bench:
	$(PHP) tools/verify_and_bench.php --mode=bench --targets=$(TARGETS) --workers=16 --duration=10 --users=$(USERS)

lint-php84:
	@set -e; \
	for f in $$(find php84 -name '*.php' | sort); do \
		$(PHP) -l "$$f"; \
	done

test-php84:
	$(PHP) php84/tools/verify_and_bench.php --mode=unit

serve-php84:
	mkdir -p $(CACHE_DIR)
	DB_DRIVER=sqlite DB_DSN=$(DB_DSN) READ_MODE=$(READ_MODE) DEDUP_MODE=$(DEDUP_MODE) \
		CACHE_DIR=$(CACHE_DIR) SYNC_INTERVAL_MS=200 PHP_CLI_SERVER_WORKERS=4 \
		$(PHP) -S 127.0.0.1:$(PORT) -t php84/public php84/public/index.php

verify-php84:
	$(PHP) php84/tools/verify_and_bench.php --mode=verify --targets=$(TARGETS) --verify-users=10 --verify-rounds=60 --dist-samples=20000

bench-php84:
	$(PHP) php84/tools/verify_and_bench.php --mode=bench --targets=$(TARGETS) --workers=16 --duration=10 --users=$(USERS)

test-go:
	cd go && $(GO) mod tidy && $(GO) vet ./... && $(GO) test -race -v ./...

build-go:
	cd go && $(GO) build -o bin/server ./cmd/server && $(GO) build -o bin/bench ./cmd/bench

clean:
	rm -rf data
