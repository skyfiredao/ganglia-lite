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

LOCK_FILE="/dev/shm/.ganglia-lite-db-${CLUSTER_NAME:-default}.lock"
exec 8>"$LOCK_FILE"
if ! flock -n 8; then
    echo "WARN: another process_db instance is running, exiting" >&2
    exit 0
fi

NOW="$(date +%s)"
START_TS="$NOW"

: "${COLLECT_INTERVAL:=15}"
: "${OFFLINE_THRESHOLD:=3}"
: "${BACKUP_INTERVAL:=86400}"
: "${BACKUP_LOCK:=/dev/shm/.ganglia-lite-backup-lock}"

if ! command -v sqlite3 >/dev/null 2>&1; then
    echo "ERROR: sqlite3 not found in PATH" >&2
    exit 1
fi

if [[ ! -f "${SQLITE_DB:-}" ]]; then
    echo "ERROR: SQLITE_DB not found: ${SQLITE_DB:-}" >&2
    exit 1
fi

if [[ -z "${SPOOL_DIR:-}" || ! -d "$SPOOL_DIR" ]]; then
    echo "ERROR: SPOOL_DIR directory not found: ${SPOOL_DIR:-}" >&2
    exit 1
fi

sql_escape() {
    local s="${1:-}"
    s=${s//\'/\'\'}
    printf "%s" "$s"
}

is_number() {
    [[ "${1:-}" =~ ^-?[0-9]+([.][0-9]+)?$ ]]
}

exec_sql_write() {
    local sql="$1"
    sqlite3 "$SQLITE_DB" "PRAGMA cache_size=-8000; BEGIN IMMEDIATE; ${sql} COMMIT;"
}

cpu_counter_keys=(cpu_user_jiffies cpu_nice_jiffies cpu_system_jiffies cpu_idle_jiffies cpu_wio_jiffies cpu_steal_jiffies cpu_sintr_jiffies)
declare -A cpu_rate_metric=([cpu_user_jiffies]=cpu_user [cpu_nice_jiffies]=cpu_nice [cpu_system_jiffies]=cpu_system [cpu_idle_jiffies]=cpu_idle [cpu_wio_jiffies]=cpu_wio [cpu_steal_jiffies]=cpu_steal [cpu_sintr_jiffies]=cpu_sintr)
declare -A net_rate_metric=([net_bytes_in]=bytes_in [net_bytes_out]=bytes_out [net_pkts_in]=pkts_in [net_pkts_out]=pkts_out)

declare -A ip_to_hostname=()
declare -A ip_to_display=()
for host_entry in "${HOSTS[@]:-}"; do
    [[ -z "$host_entry" ]] && continue
    host_name="${host_entry%%:*}"
    host_ip="${host_entry#*:}"
    [[ -z "$host_name" || -z "$host_ip" || "$host_name" == "$host_ip" ]] && continue
    ip_to_hostname["$host_ip"]="$host_ip"
    ip_to_display["$host_ip"]="$host_name"
done

seed_sql="INSERT OR IGNORE INTO clusters (name) VALUES ('$(sql_escape "$CLUSTER_NAME")');"
for host_entry in "${HOSTS[@]:-}"; do
    [[ -z "$host_entry" ]] && continue
    host_name="${host_entry%%:*}"
    host_ip="${host_entry#*:}"
    [[ -z "$host_name" || -z "$host_ip" || "$host_name" == "$host_ip" ]] && continue
    esc_ip="$(sql_escape "$host_ip")"
    esc_display="$(sql_escape "$host_name")"
    esc_c="$(sql_escape "$CLUSTER_NAME")"
    seed_sql+="INSERT INTO hosts (hostname, cluster, ip, display_name, enabled) VALUES ('${esc_ip}','${esc_c}','${esc_ip}','${esc_display}',1) ON CONFLICT(hostname,cluster) DO UPDATE SET ip=excluded.ip, display_name=excluded.display_name, enabled=1;"
done
if ! exec_sql_write "$seed_sql"; then
    echo "ERROR: failed to seed hosts/clusters" >&2
    exit 1
fi

processed=0
batches=0

build_host_failure_sql() {
    local hostname="$1"
    local esc_h esc_c
    esc_h="$(sql_escape "$hostname")"
    esc_c="$(sql_escape "$CLUSTER_NAME")"
    printf "%s" "UPDATE hosts SET fail_count = fail_count + 1 WHERE hostname='${esc_h}' AND cluster='${esc_c}';UPDATE hosts SET status='down' WHERE hostname='${esc_h}' AND cluster='${esc_c}' AND fail_count >= ${OFFLINE_THRESHOLD};"
}

build_host_success_sql() {
    local hostname="$1"
    local sample_ts="$2"
    local os_name="$3"
    local os_release="$4"
    local machine_type="$5"
    local cpu_num="$6"
    local boot_time="$7"
    local esc_h esc_c
    esc_h="$(sql_escape "$hostname")"
    esc_c="$(sql_escape "$CLUSTER_NAME")"
    printf "%s" "UPDATE hosts SET status='up', fail_count=0, last_seen=${sample_ts}, os_name='${os_name}', os_release='${os_release}', machine_type='${machine_type}', cpu_num=${cpu_num}, boot_time=${boot_time} WHERE hostname='${esc_h}' AND cluster='${esc_c}';"
}

process_done_file() {
    local file="$1"
    local sample_ts="$2"
    local ip="$3"
    local hostname="$4"
    local esc_h

    esc_h="$(sql_escape "$hostname")"

    if [[ ! -s "$file" ]]; then
        build_host_failure_sql "$hostname"
        return
    fi

    local -A probe=()
    local line key val
    while IFS= read -r line || [[ -n "$line" ]]; do
        [[ -z "$line" ]] && continue
        [[ "$line" != *=* ]] && continue
        key="${line%%=*}"
        val="${line#*=}"
        [[ -z "$key" ]] && continue
        probe["$key"]="$val"
    done < "$file"

    if (( ${#probe[@]} == 0 )); then
        build_host_failure_sql "$hostname"
        return
    fi

    local -A prev_ts_map=()
    local -A prev_val_map=()
    while IFS='|' read -r m ts value; do
        [[ -z "$m" ]] && continue
        prev_ts_map["$m"]="${ts:-0}"
        prev_val_map["$m"]="${value:-0}"
    done < <(sqlite3 "$SQLITE_DB" "SELECT metric, ts, value FROM counters WHERE host='${esc_h}';")

    local -A metric_values=()

    local total_delta=0
    local cpu_has_prev=1
    local -A cpu_delta_map=()
    local ck cur prev pts cur_i prev_i delta

    for ck in "${cpu_counter_keys[@]}"; do
        cur="${probe[$ck]:-}"
        if ! is_number "$cur"; then
            cpu_has_prev=0
            continue
        fi

        prev="${prev_val_map[$ck]:-}"
        pts="${prev_ts_map[$ck]:-0}"
        if ! is_number "$prev" || (( pts <= 0 )); then
            cpu_has_prev=0
            continue
        fi

        cur_i="${cur%.*}"
        prev_i="${prev%.*}"
        delta=$(( cur_i - prev_i ))
        if (( delta < 0 )); then
            cpu_has_prev=0
            continue
        fi

        cpu_delta_map["$ck"]="$delta"
        total_delta=$(( total_delta + delta ))
    done

    if (( cpu_has_prev == 1 && total_delta > 0 )); then
        local d pct
        for ck in "${cpu_counter_keys[@]}"; do
            d="${cpu_delta_map[$ck]:-0}"
            pct="$(awk -v d="$d" -v t="$total_delta" 'BEGIN{printf "%.6f", (d/t)*100}')"
            metric_values["${cpu_rate_metric[$ck]}"]="$pct"
        done
    fi

    local raw_metric rate time_delta
    for raw_metric in "${!net_rate_metric[@]}"; do
        cur="${probe[$raw_metric]:-}"
        [[ -z "$cur" ]] && continue
        is_number "$cur" || continue

        prev="${prev_val_map[$raw_metric]:-0}"
        pts="${prev_ts_map[$raw_metric]:-0}"
        time_delta=$(( sample_ts - pts ))

        rate="0"
        cur_i="${cur%.*}"
        prev_i="${prev%.*}"
        if is_number "$prev" && (( pts > 0 )) && (( time_delta > 0 )); then
            if (( cur_i >= prev_i )); then
                rate="$(awk -v c="$cur" -v p="$prev" -v td="$time_delta" 'BEGIN{printf "%.6f", (c-p)/td}')"
            fi
        fi

        metric_values["${net_rate_metric[$raw_metric]}"]="$rate"
    done

    for key in "${!probe[@]}"; do
        case "$key" in
            cpu_*_jiffies|net_bytes_in|net_bytes_out|net_pkts_in|net_pkts_out)
                continue
                ;;
        esac
        metric_values["$key"]="${probe[$key]}"
    done

    local os_name os_release machine_type cpu_num boot_time
    os_name="$(sql_escape "${probe[os_name]:-}")"
    os_release="$(sql_escape "${probe[os_release]:-}")"
    machine_type="$(sql_escape "${probe[machine_type]:-}")"
    cpu_num="${probe[cpu_num]:-0}"
    boot_time="${probe[boottime]:-0}"
    is_number "$cpu_num" || cpu_num=0
    is_number "$boot_time" || boot_time=0

    build_host_success_sql "$hostname" "$sample_ts" "$os_name" "$os_release" "$machine_type" "$cpu_num" "$boot_time"

    local prev_ts prev_val
    for ck in "${cpu_counter_keys[@]}"; do
        cur="${probe[$ck]:-}"
        is_number "$cur" || continue
        prev_ts="${prev_ts_map[$ck]:-0}"
        prev_val="${prev_val_map[$ck]:-0}"
        is_number "$prev_ts" || prev_ts=0
        is_number "$prev_val" || prev_val=0
        printf "%s" "INSERT OR REPLACE INTO counters (host, metric, ts, value, prev_ts, prev_value) VALUES ('${esc_h}', '$(sql_escape "$ck")', ${sample_ts}, ${cur}, ${prev_ts}, ${prev_val});"
    done

    for raw_metric in "${!net_rate_metric[@]}"; do
        cur="${probe[$raw_metric]:-}"
        is_number "$cur" || continue
        prev_ts="${prev_ts_map[$raw_metric]:-0}"
        prev_val="${prev_val_map[$raw_metric]:-0}"
        is_number "$prev_ts" || prev_ts=0
        is_number "$prev_val" || prev_val=0
        printf "%s" "INSERT OR REPLACE INTO counters (host, metric, ts, value, prev_ts, prev_value) VALUES ('${esc_h}', '$(sql_escape "$raw_metric")', ${sample_ts}, ${cur}, ${prev_ts}, ${prev_val});"
    done

    local metric value esc_metric esc_value
    for metric in "${!metric_values[@]}"; do
        value="${metric_values[$metric]}"
        esc_metric="$(sql_escape "$metric")"
        esc_value="$(sql_escape "$value")"
        printf "%s" "INSERT OR REPLACE INTO metric_values (host, metric, value, ts) VALUES ('${esc_h}', '${esc_metric}', '${esc_value}', ${sample_ts});"
    done
}

flush_batch() {
    local batch_ts="$1"
    shift
    local files=("$@")
    local batch_sql="$CURRENT_BATCH_SQL"

    [[ -z "$batch_ts" ]] && return
    (( ${#files[@]} == 0 )) && return

    if exec_sql_write "$batch_sql"; then
        local f
        for f in "${files[@]}"; do
            rm -f "$f"
        done
        processed=$(( processed + ${#files[@]} ))
        batches=$(( batches + 1 ))
    else
        echo "WARN: SQL batch write failed for ts=${batch_ts}; retaining ${#files[@]} .done files for retry" >&2
    fi
}

CURRENT_BATCH_TS=""
CURRENT_BATCH_SQL=""
declare -a CURRENT_BATCH_FILES=()

shopt -s nullglob
spool_files=("$SPOOL_DIR"/*.done)
declare -a sorted_done_files=()
if (( ${#spool_files[@]} > 0 )); then
    mapfile -t sorted_done_files < <(printf '%s\n' "${spool_files[@]}" | sort -V)
fi

for file in "${sorted_done_files[@]}"; do
    [[ -f "$file" ]] || continue

    base="${file##*/}"
    base="${base%.done}"
    sample_ts="${base%%_*}"
    ip="${base#*_}"

    if [[ "$base" != *_* || ! "$sample_ts" =~ ^[0-9]+$ || -z "$ip" ]]; then
        echo "WARN: invalid done filename, skipping: ${file}" >&2
        continue
    fi

    if [[ -z "$CURRENT_BATCH_TS" ]]; then
        CURRENT_BATCH_TS="$sample_ts"
    fi

    if [[ "$sample_ts" != "$CURRENT_BATCH_TS" ]]; then
        flush_batch "$CURRENT_BATCH_TS" "${CURRENT_BATCH_FILES[@]}"
        CURRENT_BATCH_TS="$sample_ts"
        CURRENT_BATCH_SQL=""
        CURRENT_BATCH_FILES=()
    fi

    CURRENT_BATCH_FILES+=("$file")

    hostname="${ip_to_hostname[$ip]:-}"
    if [[ -z "$hostname" ]]; then
        echo "WARN: no hostname found for ip=${ip}, skipping ${file}" >&2
        continue
    fi

    CURRENT_BATCH_SQL+="$(process_done_file "$file" "$sample_ts" "$ip" "$hostname")"
done

flush_batch "$CURRENT_BATCH_TS" "${CURRENT_BATCH_FILES[@]}"

summary_sql="INSERT OR REPLACE INTO cluster_summary (cluster, metric, sum_value, num_hosts, avg_value, ts)
SELECT '$(sql_escape "$CLUSTER_NAME")', metric,
  SUM(CAST(value AS REAL)),
  COUNT(*),
  AVG(CAST(value AS REAL)),
  ${NOW}
FROM metric_values
WHERE host IN (SELECT hostname FROM hosts WHERE cluster='$(sql_escape "$CLUSTER_NAME")' AND status='up')
  AND metric IN (SELECT name FROM metric_defs WHERE rrd_ds_type != '' AND type != 'string')
GROUP BY metric;"

if ! exec_sql_write "$summary_sql"; then
    echo "WARN: failed to update cluster_summary" >&2
fi

BACKUP_FLOCK="${BACKUP_LOCK}.flock"
(
    flock -n 9 || exit 0
    need_backup=0
    if [[ -f "$BACKUP_LOCK" ]]; then
        last_backup="$(cat "$BACKUP_LOCK" 2>/dev/null || printf '0')"
        is_number "$last_backup" || last_backup=0
        if (( NOW - last_backup >= BACKUP_INTERVAL )); then
            need_backup=1
        fi
    else
        need_backup=1
    fi

    if (( need_backup )); then
        if "${SCRIPT_DIR}/backup_db.sh"; then
            printf '%s\n' "$NOW" > "$BACKUP_LOCK"
        else
            echo "WARN: backup_db.sh failed" >&2
        fi
    fi
) 9>"$BACKUP_FLOCK"

END_TS="$(date +%s)"
DURATION=$(( END_TS - START_TS ))
echo "process_db cycle=${NOW} processed=${processed} batches=${batches} duration=${DURATION}s"
