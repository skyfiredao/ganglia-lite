#!/usr/bin/env bash
# ganglia-lite Docker launcher
# Usage: ./docker/docker_run.sh [--port PORT] [--data-dir DIR] [--name NAME]
#
# Starts the PHP web frontend in a trafex/php-nginx container.
# PHP calls rrdtool directly at request time to generate PNG graphs.
# web/ is mounted read-only; DATA_DIR is read-write (rrdtool reads RRDs).

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
PROJECT_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"

CONTAINER_NAME="ganglia-lite-web"
HOST_PORT="8080"
DATA_DIR="${HOME}/ganglia-lite"
IMAGE="ganglia-lite-web"

IMAGE_EXISTS=$(docker images -q "$IMAGE" 2>/dev/null)
if [[ -z "$IMAGE_EXISTS" ]]; then
    echo "Error: image '$IMAGE' not found. Run docker_build.sh first." >&2
    exit 1
fi

usage() {
    cat <<EOF
Usage: $(basename "$0") [OPTIONS]

Options:
  --port PORT       Host port to expose (default: $HOST_PORT)
  --data-dir DIR    ganglia-lite data directory (default: $DATA_DIR)
  --name NAME       Container name (default: $CONTAINER_NAME)
  --image IMAGE     Docker image (default: $IMAGE)
  -h, --help        Show this help

Example:
  $(basename "$0") --port 9090 --data-dir /data/ganglia-lite
EOF
    exit 0
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --port)   HOST_PORT="$2"; shift 2 ;;
        --data-dir) DATA_DIR="$2"; shift 2 ;;
        --name)   CONTAINER_NAME="$2"; shift 2 ;;
        --image)  IMAGE="$2"; shift 2 ;;
        -h|--help) usage ;;
        *) echo "Unknown option: $1" >&2; usage ;;
    esac
done

if [[ ! -d "$PROJECT_DIR/web" ]]; then
    echo "Error: web/ directory not found at $PROJECT_DIR/web" >&2
    exit 1
fi

if [[ ! -d "$PROJECT_DIR/conf" ]]; then
    echo "Error: conf/ directory not found at $PROJECT_DIR/conf" >&2
    exit 1
fi

if [[ ! -d "$DATA_DIR" ]]; then
    echo "Warning: data directory $DATA_DIR does not exist yet" >&2
    echo "  The container will start but data access will fail until the directory is created." >&2
fi

if docker ps -a --format '{{.Names}}' | grep -qx "$CONTAINER_NAME"; then
    echo "Stopping existing container: $CONTAINER_NAME"
    docker rm -f "$CONTAINER_NAME" >/dev/null 2>&1
fi

echo "Starting $CONTAINER_NAME on port $HOST_PORT..."
docker run --rm --name "$CONTAINER_NAME" \
    --user "$(id -u):$(id -g)" \
    -p "${HOST_PORT}:8080" \
    -v "${PROJECT_DIR}/web:/var/www/html:ro" \
    -v "${PROJECT_DIR}/conf/nginx.conf:/etc/nginx/conf.d/default.conf:ro" \
    -v "${DATA_DIR}:/var/lib/ganglia-lite" \
    "$IMAGE"

echo "Container started: $CONTAINER_NAME"
echo "  URL: http://localhost:${HOST_PORT}/"
echo "  Logs: docker logs -f $CONTAINER_NAME"
