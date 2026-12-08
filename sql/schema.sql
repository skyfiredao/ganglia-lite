-- =============================================================================
-- ganglia-lite schema.sql
-- SQLite schema for the ganglia-lite lightweight cluster monitoring system.
--
-- Tracks clusters, hosts, metric definitions, current metric values,
-- counter state (for rate calculation), and per-cluster aggregated summaries.
--
-- Usage:
--   sqlite3 state.db < schema.sql
--
-- All tables use CREATE TABLE IF NOT EXISTS for idempotency so this file
-- can be re-run safely against an existing database.
-- =============================================================================

PRAGMA journal_mode=WAL;      -- Write-Ahead Logging for better concurrency
PRAGMA busy_timeout=5000;     -- Wait up to 5 s before returning SQLITE_BUSY
PRAGMA synchronous=NORMAL;    -- Safe with WAL; ~2x faster than FULL (1 fsync per checkpoint, not per commit)
PRAGMA cache_size=-8000;      -- 8 MB page cache (negative = KB; default ~2 MB)


-- ---------------------------------------------------------------------------
-- clusters
-- Top-level grouping of hosts. A cluster is identified solely by its name.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS clusters (
    name       TEXT    PRIMARY KEY,
    created_at INTEGER DEFAULT (strftime('%s','now'))  -- Unix epoch, set on insert
);


-- ---------------------------------------------------------------------------
-- hosts
-- One row per (hostname, cluster) pair.  A host may appear in multiple
-- clusters (e.g. during a migration), so the PK is composite.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS hosts (
    hostname     TEXT    NOT NULL,  -- internal identifier: IP address
    cluster      TEXT    NOT NULL,  -- logical cluster this host belongs to
    ip           TEXT    NOT NULL,  -- same as hostname (kept for schema clarity)
    display_name TEXT    DEFAULT '',  -- human-readable name from config (e.g., "web01")
    os_name      TEXT    DEFAULT '',
    os_release   TEXT    DEFAULT '',
    machine_type TEXT    DEFAULT '',
    cpu_num      INTEGER DEFAULT 0,
    boot_time    INTEGER DEFAULT 0,  -- Unix epoch of last system boot
    last_seen    INTEGER DEFAULT 0,  -- Unix epoch of last successful poll
    status       TEXT    DEFAULT 'unknown',  -- 'up' | 'down' | 'unknown'
    fail_count   INTEGER DEFAULT 0,  -- consecutive poll failures
    enabled      INTEGER DEFAULT 1,  -- 1 = actively polled, 0 = disabled
    PRIMARY KEY (hostname, cluster)
);

-- Speeds up per-cluster status queries (e.g. count down hosts in a cluster)
CREATE INDEX IF NOT EXISTS idx_hosts_cluster_status
    ON hosts (cluster, status);

-- Speeds up queries that filter to only enabled hosts within a cluster
CREATE INDEX IF NOT EXISTS idx_hosts_cluster_enabled
    ON hosts (cluster, enabled);


-- ---------------------------------------------------------------------------
-- metric_defs
-- Catalogue of every metric the system knows about.
-- Analogous to Ganglia's gmond metric definitions.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS metric_defs (
    name        TEXT PRIMARY KEY,
    title       TEXT DEFAULT '',    -- human-readable display name
    units       TEXT DEFAULT '',    -- e.g. 'bytes/sec', '%', 'CPU'
    type        TEXT DEFAULT 'gauge',   -- 'gauge' | 'counter' | 'string'
    slope       TEXT DEFAULT 'both',    -- RRD slope hint: zero|positive|negative|both
    group_name  TEXT DEFAULT '',        -- logical grouping, e.g. 'cpu', 'memory'
    rrd_ds_type TEXT DEFAULT 'GAUGE',   -- RRD data-source type: GAUGE|COUNTER|DERIVE|ABSOLUTE
    collect_cmd TEXT DEFAULT '',        -- optional shell command to collect this metric
    description TEXT DEFAULT ''
);


-- ---------------------------------------------------------------------------
-- metric_values
-- Latest observed value for each (host, metric) pair.
-- Values are stored as TEXT so any metric type (numeric, string) fits.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS metric_values (
    host   TEXT    NOT NULL,
    metric TEXT    NOT NULL,   -- references metric_defs.name (not enforced)
    value  TEXT    DEFAULT '', -- stringified value; parse according to metric type
    ts     INTEGER DEFAULT 0,  -- Unix epoch when this value was recorded
    PRIMARY KEY (host, metric)
);


-- ---------------------------------------------------------------------------
-- counters
-- Tracks previous sample for counter/rate metrics so the collector can
-- compute deltas (e.g. bytes_in per second) without external state.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS counters (
    host       TEXT    NOT NULL,
    metric     TEXT    NOT NULL,
    ts         INTEGER DEFAULT 0,    -- Unix epoch of the current sample
    value      REAL    DEFAULT 0,    -- raw counter value at ts
    prev_ts    INTEGER DEFAULT 0,    -- Unix epoch of the previous sample
    prev_value REAL    DEFAULT 0,    -- raw counter value at prev_ts
    PRIMARY KEY (host, metric)
);


-- ---------------------------------------------------------------------------
-- cluster_summary
-- Pre-aggregated per-cluster statistics for dashboard / API use.
-- Updated by the aggregation step after each collection cycle.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS cluster_summary (
    cluster   TEXT    NOT NULL,
    metric    TEXT    NOT NULL,
    sum_value REAL    DEFAULT 0,   -- sum across all reporting hosts
    num_hosts INTEGER DEFAULT 0,   -- number of hosts that reported this metric
    avg_value REAL    DEFAULT 0,   -- sum_value / num_hosts
    ts        INTEGER DEFAULT 0,   -- Unix epoch of last aggregation
    PRIMARY KEY (cluster, metric)
);
