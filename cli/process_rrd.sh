#!/usr/bin/env bash
set -uo pipefail
umask 077

SOURCE="${BASH_SOURCE[0]}"
while [ -L "$SOURCE" ]; do
    DIR="$(cd -P "$(dirname "$SOURCE")" && pwd)"
    SOURCE="$(readlink "$SOURCE")"
    [[ "$SOURCE" != /* ]] && SOURCE="$DIR/$SOURCE"
done
SCRIPT_DIR="$(cd -P "$(dirname "$SOURCE")" && pwd)"

source "${GANGLIA_LITE_CONF:-${HOME}/.ganglia-lite.conf}"

LOCK_FILE="/dev/shm/.ganglia-lite-rrd-${CLUSTER_NAME:-default}.lock"
exec 8>"$LOCK_FILE"
if ! flock -n 8; then
    echo "WARN: another process_rrd instance is running, exiting" >&2
    exit 0
fi

if ! command -v rrdtool >/dev/null 2>&1; then
    echo "ERROR: rrdtool not found in PATH" >&2
    exit 1
fi

if ! command -v sqlite3 >/dev/null 2>&1; then
    echo "ERROR: sqlite3 not found in PATH" >&2
    exit 1
fi

if [[ -z "${SQLITE_DB:-}" || ! -f "$SQLITE_DB" ]]; then
    echo "ERROR: SQLITE_DB not found: ${SQLITE_DB:-}" >&2
    exit 1
fi

if [[ -z "${RRD_DIR:-}" ]]; then
    echo "ERROR: RRD_DIR is not set" >&2
    exit 1
fi

if [[ -z "${CLUSTER_NAME:-}" ]]; then
    echo "ERROR: CLUSTER_NAME is not set" >&2
    exit 1
fi

COLLECT_INTERVAL="${COLLECT_INTERVAL:-15}"
if [[ ! "$COLLECT_INTERVAL" =~ ^[0-9]+$ || "$COLLECT_INTERVAL" -le 0 ]]; then
    echo "ERROR: COLLECT_INTERVAL must be a positive integer (got: $COLLECT_INTERVAL)" >&2
    exit 1
fi

NOW="$(date +%s)"
START_TS="$NOW"

sanitize_name() {
    local s="${1:-}"
    s="${s//[^A-Za-z0-9._-]/_}"
    printf "%s" "$s"
}

is_number() {
    [[ "${1:-}" =~ ^-?[0-9]+([.][0-9]+)?$ ]]
}

sql_escape() {
    local s="${1:-}"
    s=${s//\'/\'\'}
    printf "%s" "$s"
}

create_rrd() {
    local path="$1"
    local ds_type="$2"
    local step="$3"
    local mode="${4:-}"

    [[ -f "$path" ]] && return 0
    mkdir -p "$(dirname "$path")"
    local heartbeat=$(( 8 * step ))

    if [[ "$mode" == "summary" ]]; then
        rrdtool create "$path" \
            --step "$step" \
            "DS:sum:${ds_type}:${heartbeat}:U:U" \
            "DS:num:GAUGE:${heartbeat}:U:U" \
            "RRA:AVERAGE:0.5:1:5856" \
            "RRA:AVERAGE:0.5:4:20160" \
            "RRA:AVERAGE:0.5:40:52704" || {
                echo "WARN: failed to create summary RRD: $path" >&2
                return 1
            }
    else
        rrdtool create "$path" \
            --step "$step" \
            "DS:sum:${ds_type}:${heartbeat}:U:U" \
            "RRA:AVERAGE:0.5:1:5856" \
            "RRA:AVERAGE:0.5:4:20160" \
            "RRA:AVERAGE:0.5:40:52704" || {
                echo "WARN: failed to create RRD: $path" >&2
                return 1
            }
    fi
}

declare -A metric_type_map=()
declare -A metric_ds_map=()
while IFS='|' read -r m_name m_type m_ds; do
    [[ -z "$m_name" ]] && continue
    metric_type_map["$m_name"]="$m_type"
    metric_ds_map["$m_name"]="$m_ds"
done < <(sqlite3 "$SQLITE_DB" "SELECT name, type, rrd_ds_type FROM metric_defs;")

host_rrds=0
summary_rrds=0

while IFS='|' read -r hostname cluster metric value ts; do
    [[ -z "$hostname" || -z "$cluster" || -z "$metric" ]] && continue
    [[ -z "$value" ]] && continue
    if ! is_number "$value"; then
        echo "WARN: non-numeric value skipped host=$hostname metric=$metric value=$value" >&2
        continue
    fi

    ds_type="${metric_ds_map[$metric]:-GAUGE}"
    rrd_path="${RRD_DIR}/$(sanitize_name "$cluster")/$(sanitize_name "$hostname")/$(sanitize_name "$metric").rrd"

    if ! create_rrd "$rrd_path" "$ds_type" "$COLLECT_INTERVAL"; then
        continue
    fi

    if rrdtool update "$rrd_path" "N:${value}" >/dev/null 2>&1; then
        host_rrds=$(( host_rrds + 1 ))
    else
        echo "WARN: failed to update host RRD: $rrd_path value=$value" >&2
    fi
done < <(sqlite3 "$SQLITE_DB" "
SELECT h.hostname, h.cluster, mv.metric, mv.value, mv.ts
FROM metric_values mv
JOIN hosts h ON mv.host = h.hostname
WHERE h.status = 'up'
  AND mv.metric IN (SELECT name FROM metric_defs WHERE rrd_ds_type != '' AND type != 'string')
ORDER BY h.hostname, mv.metric;
")

cluster_name_escaped="$(sql_escape "$CLUSTER_NAME")"
while IFS='|' read -r cluster metric sum_value num_hosts; do
    [[ -z "$cluster" || -z "$metric" ]] && continue
    [[ -z "$sum_value" || -z "$num_hosts" ]] && continue

    if ! is_number "$sum_value" || ! is_number "$num_hosts"; then
        echo "WARN: invalid summary row skipped cluster=$cluster metric=$metric sum=$sum_value num=$num_hosts" >&2
        continue
    fi

    ds_type="${metric_ds_map[$metric]:-GAUGE}"
    cluster_rrd="${RRD_DIR}/$(sanitize_name "$cluster")/__SummaryInfo__/$(sanitize_name "$metric").rrd"
    grid_rrd="${RRD_DIR}/__SummaryInfo__/$(sanitize_name "$metric").rrd"

    create_ok=1
    if ! create_rrd "$cluster_rrd" "$ds_type" "$COLLECT_INTERVAL" "summary"; then
        create_ok=0
    fi
    if ! create_rrd "$grid_rrd" "$ds_type" "$COLLECT_INTERVAL" "summary"; then
        create_ok=0
    fi
    [[ "$create_ok" -eq 1 ]] || continue

    if rrdtool update "$cluster_rrd" "N:${sum_value}:${num_hosts}" >/dev/null 2>&1; then
        summary_rrds=$(( summary_rrds + 1 ))
    else
        echo "WARN: failed to update cluster summary RRD: $cluster_rrd sum=$sum_value num=$num_hosts" >&2
    fi

    if rrdtool update "$grid_rrd" "N:${sum_value}:${num_hosts}" >/dev/null 2>&1; then
        summary_rrds=$(( summary_rrds + 1 ))
    else
        echo "WARN: failed to update grid summary RRD: $grid_rrd sum=$sum_value num=$num_hosts" >&2
    fi
done < <(sqlite3 "$SQLITE_DB" "SELECT cluster, metric, sum_value, num_hosts FROM cluster_summary WHERE cluster='${cluster_name_escaped}';")

END_TS="$(date +%s)"
DURATION=$(( END_TS - START_TS ))
printf 'process_rrd cycle host_rrds=%s summary_rrds=%s duration=%ss\n' "$host_rrds" "$summary_rrds" "$DURATION"
