#!/usr/bin/env sh
# Builds the Go plugin host into plugins/host-go/bin/wag-plugin-host, a static
# binary for this machine, or for GOOS/GOARCH when they're set. Uses Go when
# it's installed, and the official Go image in Docker when it isn't.
#
#   plugins/host-go/build.sh
#   GOOS=linux GOARCH=arm64 plugins/host-go/build.sh   # Laravel Cloud
set -eu

cd "$(dirname "$0")"
out="bin/wag-plugin-host${GOOS:+-$GOOS}${GOARCH:+-$GOARCH}"
build="CGO_ENABLED=0 GOOS=${GOOS:-} GOARCH=${GOARCH:-} go build -trimpath -ldflags='-s -w' -o $out ."

if command -v go >/dev/null 2>&1; then
    sh -c "$build"
else
    docker run --rm -v "$PWD":/src -w /src \
        -e GOOS="${GOOS:-$(uname -s | tr '[:upper:]' '[:lower:]')}" \
        -e GOARCH="${GOARCH:-$(uname -m | sed 's/x86_64/amd64/;s/aarch64/arm64/')}" \
        public.ecr.aws/docker/library/golang:1.26 sh -c "$build"
fi

echo "Built plugins/host-go/$out"
