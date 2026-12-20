#!/bin/bash
set -euo pipefail
cd "$(dirname "$0")/gateway"
export GOCACHE="$PWD/../.tooling/go-cache" GOPATH="$PWD/../.tooling/go-path" CGO_ENABLED=0
go_bin="$PWD/../.tooling/go/bin/go"
[[ -x $go_bin ]] || go_bin=go
"$go_bin" test -count=1 ./...
"$go_bin" vet ./...
GOOS=linux GOARCH=arm64 "$go_bin" build -trimpath -ldflags '-s -w' -o ../.tooling/gateway-arm64 .
