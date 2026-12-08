#!/usr/bin/env bash
# Build the ganglia-lite web frontend Docker image.
# Usage: ./docker/docker_build.sh

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
IMAGE="ganglia-lite-web"

if docker images -q "$IMAGE" 2>/dev/null | grep -q .; then
    echo "Removing old image: $IMAGE"
    docker rmi -f "$IMAGE" >/dev/null 2>&1 || true
fi

echo "Building image: $IMAGE"
docker build --no-cache -t "$IMAGE" "$SCRIPT_DIR"
echo "Done: $IMAGE"
