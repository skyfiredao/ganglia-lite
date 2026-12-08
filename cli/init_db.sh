#!/usr/bin/env bash
set -euo pipefail
umask 077

sql_escape() {
    local s="${1:-}"
    s=${s//\'/\'\'}
    printf "%s" "$s"
}

# Resolve SCRIPT_DIR, following symlinks
SOURCE="${BASH_SOURCE[0]}"
while [ -L "$SOURCE" ]; do
    DIR="$(cd -P "$(dirname "$SOURCE")" && pwd)"
    SOURCE="$(readlink "$SOURCE")"
    [[ "$SOURCE" != /* ]] && SOURCE="$DIR/$SOURCE"
done
SCRIPT_DIR="$(cd -P "$(dirname "$SOURCE")" && pwd)"

# Source config
CONFIG_FILE="${GANGLIA_LITE_CONF:-${HOME}/.ganglia-lite.conf}"
if [[ ! -f "$CONFIG_FILE" ]]; then
    echo "ERROR: Config file not found: $CONFIG_FILE" >&2
    exit 1
fi
# shellcheck source=/dev/null
source "$CONFIG_FILE"

# Validate schema file
SCHEMA_FILE="${SCRIPT_DIR}/../sql/schema.sql"
if [[ ! -f "$SCHEMA_FILE" ]]; then
    echo "ERROR: Schema file not found: $SCHEMA_FILE" >&2
    exit 1
fi

# Create necessary directories
mkdir -p "$(dirname "$SQLITE_DB")"
mkdir -p "$RRD_DIR"
mkdir -p "$BACKUP_DIR"

echo "Initializing database: $SQLITE_DB"

# Remove existing database to ensure clean schema (SQLite is expendable —
# one collection cycle repopulates all data; RRD history is unaffected)
if [[ -f "$SQLITE_DB" ]]; then
    rm -f "$SQLITE_DB" "${SQLITE_DB}-wal" "${SQLITE_DB}-shm"
    echo "Existing database removed."
fi

# Import schema
sqlite3 "$SQLITE_DB" < "$SCHEMA_FILE" > /dev/null
echo "Schema imported."

# Insert default metric definitions
sqlite3 "$SQLITE_DB" <<'EOF'
-- CPU metrics
INSERT OR IGNORE INTO metric_defs (name, title, units, type, slope, rrd_ds_type, group_name) VALUES
  ('cpu_user',   'CPU User',             '%', 'gauge', 'both', 'GAUGE', 'cpu'),
  ('cpu_nice',   'CPU Nice',             '%', 'gauge', 'both', 'GAUGE', 'cpu'),
  ('cpu_system', 'CPU System',           '%', 'gauge', 'both', 'GAUGE', 'cpu'),
  ('cpu_idle',   'CPU Idle',             '%', 'gauge', 'both', 'GAUGE', 'cpu'),
  ('cpu_wio',    'CPU Wait IO',          '%', 'gauge', 'both', 'GAUGE', 'cpu'),
  ('cpu_steal',  'CPU Steal',            '%', 'gauge', 'both', 'GAUGE', 'cpu'),
  ('cpu_sintr',  'CPU Soft Interrupt',   '%', 'gauge', 'both', 'GAUGE', 'cpu');

-- Memory metrics
INSERT OR IGNORE INTO metric_defs (name, title, units, type, slope, rrd_ds_type, group_name) VALUES
  ('mem_total',     'Memory Total',     'KB', 'gauge', 'both', 'GAUGE', 'memory'),
  ('mem_free',      'Memory Free',      'KB', 'gauge', 'both', 'GAUGE', 'memory'),
  ('mem_cached',    'Memory Cached',    'KB', 'gauge', 'both', 'GAUGE', 'memory'),
  ('mem_buffers',   'Memory Buffers',   'KB', 'gauge', 'both', 'GAUGE', 'memory'),
  ('mem_available', 'Memory Available', 'KB', 'gauge', 'both', 'GAUGE', 'memory'),
  ('mem_shared',    'Memory Shared',    'KB', 'gauge', 'both', 'GAUGE', 'memory'),
  ('swap_total',    'Swap Total',       'KB', 'gauge', 'both', 'GAUGE', 'memory'),
  ('swap_free',     'Swap Free',        'KB', 'gauge', 'both', 'GAUGE', 'memory');

-- Load metrics
INSERT OR IGNORE INTO metric_defs (name, title, units, type, slope, rrd_ds_type, group_name) VALUES
  ('load_one',     'One Minute Load Average',     ' ', 'gauge', 'both', 'GAUGE', 'load'),
  ('load_five',    'Five Minute Load Average',    ' ', 'gauge', 'both', 'GAUGE', 'load'),
  ('load_fifteen', 'Fifteen Minute Load Average', ' ', 'gauge', 'both', 'GAUGE', 'load');

-- Disk metrics
INSERT OR IGNORE INTO metric_defs (name, title, units, type, slope, rrd_ds_type, group_name) VALUES
  ('disk_total',    'Total Disk Space',        'GB', 'gauge', 'both', 'GAUGE', 'disk'),
  ('disk_free',     'Disk Space Available',    'GB', 'gauge', 'both', 'GAUGE', 'disk'),
  ('part_max_used', 'Maximum Disk Utilization', '%', 'gauge', 'both', 'GAUGE', 'disk');

-- Network metrics
INSERT OR IGNORE INTO metric_defs (name, title, units, type, slope, rrd_ds_type, group_name) VALUES
  ('bytes_in',  'Bytes In',   'bytes/sec',   'gauge', 'both', 'GAUGE', 'network'),
  ('bytes_out', 'Bytes Out',  'bytes/sec',   'gauge', 'both', 'GAUGE', 'network'),
  ('pkts_in',   'Packets In', 'packets/sec', 'gauge', 'both', 'GAUGE', 'network'),
  ('pkts_out',  'Packets Out','packets/sec', 'gauge', 'both', 'GAUGE', 'network');

-- Process metrics
INSERT OR IGNORE INTO metric_defs (name, title, units, type, slope, rrd_ds_type, group_name) VALUES
  ('proc_run',   'Running Processes', ' ', 'gauge', 'both', 'GAUGE', 'process'),
  ('proc_total', 'Total Processes',   ' ', 'gauge', 'both', 'GAUGE', 'process');

-- System metrics
INSERT OR IGNORE INTO metric_defs (name, title, units, type, slope, rrd_ds_type, group_name) VALUES
  ('boottime',     'Boot Time',    's',    'gauge',  'zero', 'GAUGE', 'system'),
  ('os_name',      'OS Name',      '',     'string', 'zero', '',      'system'),
  ('os_release',   'OS Release',   '',     'string', 'zero', '',      'system'),
  ('machine_type', 'Machine Type', '',     'string', 'zero', '',      'system'),
  ('cpu_num',      'CPU Count',    'CPUs', 'gauge',  'zero', 'GAUGE', 'system');
EOF
echo "Default metric definitions inserted."

# Custom metric examples (uncomment to enable):
#
# sqlite3 "$SQLITE_DB" "INSERT OR IGNORE INTO metric_defs
#   (name, title, units, type, slope, group_name, rrd_ds_type, collect_cmd) VALUES
#   ('gpu_temp', 'GPU Temperature', '°C', 'gauge', 'both', 'gpu', 'GAUGE',
#    'nvidia-smi --query-gpu=temperature.gpu --format=csv,noheader,nounits');"
#
# sqlite3 "$SQLITE_DB" "INSERT OR IGNORE INTO metric_defs
#   (name, title, units, type, slope, group_name, rrd_ds_type, collect_cmd) VALUES
#   ('docker_containers', 'Running Containers', ' ', 'gauge', 'both', 'docker', 'GAUGE',
#    'docker ps -q 2>/dev/null | wc -l');"
#
# sqlite3 "$SQLITE_DB" "INSERT OR IGNORE INTO metric_defs
#   (name, title, units, type, slope, group_name, rrd_ds_type, collect_cmd) VALUES
#   ('tcp_established', 'TCP Established', ' ', 'gauge', 'both', 'network', 'GAUGE',
#    'ss -t state established 2>/dev/null | tail -n +2 | wc -l');"

# Insert cluster from config
sqlite3 "$SQLITE_DB" "INSERT OR IGNORE INTO clusters (name) VALUES ('$(sql_escape "$CLUSTER_NAME")');"
echo "Cluster '${CLUSTER_NAME}' ensured."

# Insert hosts from HOSTS array (format: "hostname:ip")
host_count=0
for entry in "${HOSTS[@]}"; do
    IFS=':' read -r display_name ip <<< "$entry"
    if [[ -z "$display_name" || -z "$ip" ]]; then
        echo "WARNING: Skipping malformed HOSTS entry: '$entry'" >&2
        continue
    fi
    sqlite3 "$SQLITE_DB" \
        "INSERT OR IGNORE INTO hosts (hostname, cluster, ip, display_name) VALUES ('$(sql_escape "$ip")', '$(sql_escape "$CLUSTER_NAME")', '$(sql_escape "$ip")', '$(sql_escape "$display_name")');"
    (( host_count++ )) || true
done
echo "Hosts inserted/verified: ${host_count}"

# Summary
table_count=$(sqlite3 "$SQLITE_DB" "SELECT count(*) FROM sqlite_master WHERE type='table';")
metric_count=$(sqlite3 "$SQLITE_DB" "SELECT count(*) FROM metric_defs;")
db_host_count=$(sqlite3 "$SQLITE_DB" "SELECT count(*) FROM hosts;")

echo ""
echo "=== Database Initialization Summary ==="
echo "  Database:    $SQLITE_DB"
echo "  Tables:      ${table_count}"
echo "  Metric defs: ${metric_count}"
echo "  Hosts:       ${db_host_count}"
echo "======================================="
