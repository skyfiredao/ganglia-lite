#!/usr/bin/env bash
set -uo pipefail
umask 077

# ganglia-lite unified entry point
# Runs the three-stage pipeline per iteration, looping within the cron
# interval to achieve sub-minute collection (e.g. every 15 seconds).
#
# Stage 1 (collector) and Stage 2 (process_db) run sequentially because
# process_db consumes spool files produced by collector. Stage 3
# (process_rrd) runs in the background and uses flock to self-coordinate,
# allowing the next iteration's collector to start without waiting for
# RRD updates to finish. Graph rendering is handled on-demand by the
# PHP web frontend (graph.php / stacked.php call rrdtool directly).
#
# The script detects its own cron schedule via `crontab -l`, calculates
# how many iterations fit in one cron interval, and sleeps between them.
#
# Usage: add a single cron entry:
#   * * * * * /path/to/ganglia-lite/cli/ganglia-lite.sh
#
# Multi-cluster: pass a config file path as the first argument:
#   * * * * * /path/to/ganglia-lite/cli/ganglia-lite.sh /path/to/cluster-b.conf
# Without an argument, defaults to ~/.ganglia-lite.conf.

SOURCE="${BASH_SOURCE[0]}"
while [ -L "$SOURCE" ]; do
    DIR="$(cd -P "$(dirname "$SOURCE")" && pwd)"
    SOURCE="$(readlink "$SOURCE")"
    [[ "$SOURCE" != /* ]] && SOURCE="$DIR/$SOURCE"
done
SCRIPT_DIR="$(cd -P "$(dirname "$SOURCE")" && pwd)"

# Accept optional config file path as $1; export for child scripts
export GANGLIA_LITE_CONF="${1:-${HOME}/.ganglia-lite.conf}"
if [[ ! -f "$GANGLIA_LITE_CONF" ]]; then
    echo "ERROR: config file not found: $GANGLIA_LITE_CONF" >&2
    exit 1
fi
source "$GANGLIA_LITE_CONF"

detect_cron_interval() {
    local cron_line minute_field
    # Match the first non-comment crontab line containing this script
    cron_line=$(crontab -l 2>/dev/null | grep -v "^#" | grep -F "ganglia-lite.sh" | head -1)
    [[ -z "$cron_line" ]] && cron_line='*'
    minute_field=$(echo "$cron_line" | awk '{print $1}')
    case "$minute_field" in
        \*)      echo 60 ;;
        \*/[0-9]*) echo $(( ${minute_field#*/} * 60 )) ;;
        *)       echo 0 ;;
    esac
}

# --- Calculate iteration count ---
cron_interval=$(detect_cron_interval)
interval="${COLLECT_INTERVAL:-15}"

if (( cron_interval > 0 && interval > 0 && cron_interval > interval )); then
    iterations=$(( cron_interval / interval ))
else
    iterations=1
fi

# --- Run pipeline in loop ---
for (( i = 1; i <= iterations; i++ )); do
    start=$(date +%s)

    # Stage 1 & 2: sequential (process_db depends on collector output)
    "${SCRIPT_DIR}/collector.sh"
    "${SCRIPT_DIR}/process_db.sh"

    # Stage 3: background (flock-protected, can overlap with next iteration)
    "${SCRIPT_DIR}/process_rrd.sh" &

    # Last iteration: wait for all background stages to finish before exit
    if (( i == iterations )); then
        wait
    else
        elapsed=$(( $(date +%s) - start ))
        remaining=$(( interval - elapsed ))
        (( remaining > 0 )) && sleep "$remaining"
    fi
done
