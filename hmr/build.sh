#!/bin/sh
# Builds lyn-hmr for macOS, Linux and Windows (x64 and ARM) into bin/hmr/, with SHA-256 checksums.
#   hmr/build.sh [version]        e.g. hmr/build.sh v1.0.0
# Go cross-compiles without a C toolchain, so one machine builds them all.
set -eu

cd "$(dirname "$0")"
version="${1:-dev}"
out="../bin/hmr"
mkdir -p "$out"

for target in darwin/arm64 darwin/amd64 linux/amd64 linux/arm64 windows/amd64 windows/arm64; do
  os="${target%/*}"
  arch="${target#*/}"
  name="lyn-hmr-$os-$arch"
  [ "$os" = windows ] && name="$name.exe"
  echo "building $name"
  CGO_ENABLED=0 GOOS="$os" GOARCH="$arch" go build -trimpath -ldflags "-s -w -X main.version=$version" -o "$out/$name" .
done

cd "$out"
if command -v sha256sum >/dev/null 2>&1; then
  sha256sum lyn-hmr-* | grep -v checksums > lyn-hmr-checksums.txt
else
  shasum -a 256 lyn-hmr-* | grep -v checksums > lyn-hmr-checksums.txt
fi
cat lyn-hmr-checksums.txt
