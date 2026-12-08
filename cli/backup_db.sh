#!/usr/bin/env bash
set -euo pipefail
umask 077

# Resolve SCRIPT_DIR, following symlinks
SOURCE="${BASH_SOURCE[0]}"
while [ -L "$SOURCE" ]; do
    DIR="$(cd -P "$(dirname "$SOURCE")" && pwd)"
    SOURCE="$(readlink "$SOURCE")"
    [[ "$SOURCE" != /* ]] && SOURCE="$DIR/$SOURCE"
done
SCRIPT_DIR="$(cd -P "$(dirname "$SOURCE")" && pwd)"

# Source configuration
source "${GANGLIA_LITE_CONF:-${HOME}/.ganglia-lite.conf}"

# Create backup directory if it doesn't exist
mkdir -p "$BACKUP_DIR"

# Generate backup filename with timestamp
TIMESTAMP=$(date +%Y%m%d-%H%M%S)
BACKUP_FILE="${BACKUP_DIR}/state-${TIMESTAMP}.db"

# Perform backup using VACUUM INTO (safe for WAL mode)
SAFE_BACKUP_FILE="${BACKUP_FILE//\'/\'\'}"
sqlite3 "$SQLITE_DB" "VACUUM INTO '${SAFE_BACKUP_FILE}';"
chmod 0600 "$BACKUP_FILE"

# Get backup file size
BACKUP_SIZE=$(stat -f%z "$BACKUP_FILE" 2>/dev/null || stat -c%s "$BACKUP_FILE" 2>/dev/null || echo "unknown")

# Report success
echo "Backup created: $BACKUP_FILE (${BACKUP_SIZE} bytes)"

# Cleanup old backups — keep only the latest 7
cd "$BACKUP_DIR"
mapfile -t backups < <(printf '%s\n' state-*.db | sort -r)
BACKUP_COUNT="${#backups[@]}"
if (( BACKUP_COUNT > 7 )); then
    for (( i=7; i<BACKUP_COUNT; i++ )); do
        rm -f -- "${backups[$i]}"
    done
    echo "Cleaned up $(( BACKUP_COUNT - 7 )) old backup(s), keeping the latest 7"
fi
