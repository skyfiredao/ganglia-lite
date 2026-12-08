#!/usr/bin/env bash
set -euo pipefail
umask 027

# Resolve script directory (symlink-safe)
SOURCE="${BASH_SOURCE[0]}"
while [ -L "$SOURCE" ]; do
  DIR="$(cd -P "$(dirname "$SOURCE")" && pwd)"
  SOURCE="$(readlink "$SOURCE")"
  [[ "$SOURCE" != /* ]] && SOURCE="$DIR/$SOURCE"
done
SCRIPT_DIR="$(cd -P "$(dirname "$SOURCE")" && pwd)"

# shellcheck source=ganglia-lite.conf
source "${GANGLIA_LITE_CONF:-${HOME}/.ganglia-lite.conf}"

if ! command -v rrdtool &>/dev/null; then
  echo "ERROR: rrdtool not found in PATH" >&2
  exit 1
fi

created=0
skipped=0

# create_rrd <path> <ds_type> <step> [summary]
create_rrd() {
  local path="$1"
  local ds_type="$2"
  local step="$3"
  local mode="${4:-}"

  if [ -f "$path" ]; then
    echo "exists: $path"
    skipped=$(( skipped + 1 ))
    return
  fi

  mkdir -p "$(dirname "$path")"

  local heartbeat=$(( 8 * step ))

  if [ "$mode" = "summary" ]; then
    rrdtool create "$path" \
      --step "$step" \
      "DS:sum:${ds_type}:${heartbeat}:U:U" \
      "DS:num:GAUGE:${heartbeat}:U:U" \
      "RRA:AVERAGE:0.5:1:5856" \
      "RRA:AVERAGE:0.5:4:20160" \
      "RRA:AVERAGE:0.5:40:52704"
  else
    rrdtool create "$path" \
      --step "$step" \
      "DS:sum:${ds_type}:${heartbeat}:U:U" \
      "RRA:AVERAGE:0.5:1:5856" \
      "RRA:AVERAGE:0.5:4:20160" \
      "RRA:AVERAGE:0.5:40:52704"
  fi

  echo "created: $path"
  created=$(( created + 1 ))
}

# Query metric_defs: name|rrd_ds_type
metrics=$(sqlite3 "$SQLITE_DB" "SELECT name, rrd_ds_type FROM metric_defs WHERE rrd_ds_type != '' ORDER BY name;")

# Query hosts: hostname|cluster
hosts=$(sqlite3 "$SQLITE_DB" "SELECT hostname, cluster FROM hosts WHERE enabled = 1;")

# Build per-host and per-cluster RRDs
declare -A clusters_seen

while IFS='|' read -r hostname cluster; do
  [ -z "$hostname" ] && continue

  clusters_seen["$cluster"]=1

  while IFS='|' read -r metric ds_type; do
    [ -z "$metric" ] && continue

    create_rrd "${RRD_DIR}/${cluster}/${hostname}/${metric}.rrd" \
      "$ds_type" "$COLLECT_INTERVAL"

  done <<< "$metrics"

done <<< "$hosts"

# Build cluster-level __SummaryInfo__ RRDs
for cluster in "${!clusters_seen[@]}"; do
  while IFS='|' read -r metric ds_type; do
    [ -z "$metric" ] && continue
    create_rrd "${RRD_DIR}/${cluster}/__SummaryInfo__/${metric}.rrd" \
      "$ds_type" "$COLLECT_INTERVAL" "summary"
  done <<< "$metrics"
done

# Build grid-level __SummaryInfo__ RRDs
while IFS='|' read -r metric ds_type; do
  [ -z "$metric" ] && continue
  create_rrd "${RRD_DIR}/__SummaryInfo__/${metric}.rrd" \
    "$ds_type" "$COLLECT_INTERVAL" "summary"
done <<< "$metrics"

echo ""
echo "Done. Created: ${created}  Skipped (already existed): ${skipped}"
