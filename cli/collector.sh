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

NOW="$(date +%s)"
START_TS="$NOW"

if (( COLLECT_INTERVAL < 10 )); then
    echo "ERROR: COLLECT_INTERVAL must be >= 10 (got: ${COLLECT_INTERVAL})" >&2
    exit 1
fi

if ! command -v sqlite3 >/dev/null 2>&1; then
    echo "ERROR: sqlite3 not found in PATH" >&2
    exit 1
fi

if [[ ! -f "$SQLITE_DB" ]]; then
    echo "ERROR: SQLITE_DB not found: $SQLITE_DB" >&2
    echo "Hint: initialize it first: ${SCRIPT_DIR}/init_db.sh" >&2
    exit 1
fi

mkdir -p "$SPOOL_DIR"
mkdir -p "$SSH_CONTROL_DIR"

# Build custom metrics script fragment from metric_defs.collect_cmd
CUSTOM_CMDS_SCRIPT=""
while IFS='|' read -r m_name m_cmd; do
    [[ -z "$m_name" || -z "$m_cmd" ]] && continue
    CUSTOM_CMDS_SCRIPT+="_v=\$($m_cmd 2>/dev/null) && [ -n \"\$_v\" ] && echo \"${m_name}=\$_v\""$'\n'
done < <(sqlite3 "$SQLITE_DB" "SELECT name, collect_cmd FROM metric_defs WHERE collect_cmd != '' AND collect_cmd IS NOT NULL;")

REMOTE_SCRIPT="$(cat "${SCRIPT_DIR}/remote_probe.sh")"
[[ -n "$CUSTOM_CMDS_SCRIPT" ]] && REMOTE_SCRIPT+=$'\n'"$CUSTOM_CMDS_SCRIPT"

declare -a SSH_OPTS=(
    -o "ConnectTimeout=${COLLECT_TIMEOUT}"
    -o StrictHostKeyChecking=no
    -o BatchMode=yes
    -i "${SSH_KEY}"
    -o ControlMaster=auto
    -o "ControlPath=${SSH_CONTROL_DIR}/%r@%h:%p"
    -o ControlPersist=60
)

launched=0
collected=0

for host_entry in "${HOSTS[@]:-}"; do
    [[ -z "$host_entry" ]] && continue
    hostname="${host_entry%%:*}"
    ip="${host_entry#*:}"
    [[ -z "$hostname" || -z "$ip" || "$hostname" == "$ip" ]] && continue

    {
        timeout "${COLLECT_TIMEOUT}" ssh "${SSH_OPTS[@]}" "${SSH_USER}@${ip}" 'bash -s' \
            <<< "$REMOTE_SCRIPT" > "${SPOOL_DIR}/${NOW}_${ip}.tmp" 2>/dev/null
        mv "${SPOOL_DIR}/${NOW}_${ip}.tmp" "${SPOOL_DIR}/${NOW}_${ip}.done" 2>/dev/null || true
    } &
    (( launched++ ))

    if (( launched - collected >= PARALLEL_MAX )); then
        wait -n 2>/dev/null || true
        (( collected++ ))
    fi
done

wait

END_TS="$(date +%s)"
DURATION=$(( END_TS - START_TS ))
echo "collector cycle=${NOW} launched=${launched} duration=${DURATION}s"
