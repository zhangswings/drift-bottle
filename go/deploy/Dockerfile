FROM golang:1.24-alpine AS builder

RUN apk add --no-cache gcc musl-dev sqlite-dev
WORKDIR /src
COPY go/go.mod ./
RUN go mod download
COPY go/ ./
RUN go mod tidy && CGO_ENABLED=1 go build -ldflags="-s -w" -o /out/server ./cmd/server && CGO_ENABLED=1 go build -ldflags="-s -w" -o /out/bench ./cmd/bench

FROM alpine:3.20
RUN apk add --no-cache ca-certificates sqlite-libs
COPY --from=builder /out/server /usr/local/bin/drift-server
COPY --from=builder /out/bench /usr/local/bin/drift-bench
ENV GOMAXPROCS=4 GOMEMLIMIT=3500MiB
EXPOSE 8080
ENTRYPOINT ["/usr/local/bin/drift-server"]
