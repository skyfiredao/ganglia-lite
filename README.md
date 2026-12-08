# ganglia-lite

<img src="web/img/ganglia-lite.jpg" alt="ganglia-lite" width="120">

Agentless system monitoring with Ganglia-classic web views. SSH + Bash + RRDtool + SQLite.

Inspired by [Ganglia](https://github.com/ganglia/), a tribute to the classic open-source monitoring system that defined an era of cluster computing.

> *"I want you always to remember me. Will you remember that I existed, and that I stood next to you here like this?"*
>
> *「私のことをいつまでも忘れないで。私が存在していたことを覚えていて。」*
>
> — Naoko to Watanabe, *Norwegian Wood* (Haruki Murakami)

**[中文文档](README_zh.md)**

License: GPL v3

## What Is This

This is an independent, lightweight system monitoring tool. The web interface draws inspiration from Ganglia's classic monitoring views, a nod to the elegance of that era. From the ground up, the architecture is entirely different: SSH-based agentless collection, SQLite for metadata, RRDtool for time-series, and a three-stage pipeline with background parallelism. No code is shared with the original Ganglia project.

**What it borrows (in spirit)**: the familiar grid → cluster → host view hierarchy, the visual style of RRDtool graphs, and the concept of summary aggregation.

**What's different**: everything is built from scratch: no gmond, no gmetad, no XML protocol, no Dwoo, no C dependencies.

## Features

- **Zero Agent**: No software installed on monitored hosts. Collection via SSH reading `/proc/*` in a single round trip per host.
- **Three-stage Pipeline with Background Parallelism**: Instead of a monolithic script, the architecture uses three independent stages (collector, process_db, process_rrd). Stages 1-2 run sequentially (data dependency), stage 3 runs in background with flock self-coordination, allowing overlap with the next collection cycle.
- **Classic Views**: Grid overview, cluster view, host detail, and host overview, inspired by Ganglia's time-tested monitoring layout.
- **RRDtool Graph Generation (On-demand)**: CPU, memory, load, disk, and network composite reports. Custom single-metric graphs.
    - **Web (Docker container)**: `graph.php` and `stacked.php` call `rrdtool graph` on-demand inside the container for real-time PNG rendering.
    - Graph definitions are maintained in a single source of truth (PHP `graph.d` templates), consumed by the web frontend.
- **SQLite Metadata**: Host inventory, status tracking, metric definitions, cumulative counter state, and cluster summaries, all in a single `.db` file queried directly by the web frontend.
- **`__SummaryInfo__` RRD Generation**: Cluster and grid-level summary RRDs are generated each collection cycle, following the familiar `__SummaryInfo__` directory convention.
- **Configurable Collection Interval**: Minimum 10 seconds, default 15 seconds. Adjustable via config file.
- **Automatic Offline Detection**: Consecutive SSH failures trigger host-down status. Threshold configurable (default: 3 failures).
- **Extensible Metrics**: New metrics added via `metric_defs` table (name, units, type, group, and optional custom collection command). No code changes required.
- **Host Management via Config File**: All monitored hosts defined in a single config file (`ganglia-lite.conf`). Edit the `HOSTS` array and the next collection cycle picks up changes. No service restarts needed.
- **SQLite Backup**: Periodic backup driven by the process_db.sh script using a `/dev/shm` time-lock file. Backup interval configurable. If the database is lost or corrupted, `init_db.sh` recreates the schema and the next collection cycle repopulates all data. RRD history files are unaffected.
- **Modern PHP**: Web frontend written from scratch for PHP 8.2+. No deprecated functions, no Dwoo, no global variable soup. Clean class-based data layer with PDO.

## Architecture

```
Collector Host

ganglia-lite.sh (single cron entry, loops internally per COLLECT_INTERVAL)
├── Detects cron interval via `crontab -l`, divides by COLLECT_INTERVAL
├── Each iteration: stages 1-2 sequential (data dependency), stage 3 background
├── Last iteration: `wait` for all background stages before exit
│
collector.sh (stage 1, called by ganglia-lite.sh) — NO lock, multiple instances OK
├── SSH × N hosts (sliding window, max PARALLEL_MAX concurrent)
│   ├── remote_probe.sh reads /proc/stat, meminfo, loadavg, net/dev, diskstats, df, uptime, uname
│   └── output: .tmp → .done (atomic rename, {timestamp}_{ip}.done)
└── Files written to SPOOL_DIR for process_db.sh

process_db.sh (stage 2, called by ganglia-lite.sh) — flock: /dev/shm/.ganglia-lite-db.lock
├── Seed hosts/clusters into SQLite (from config file)
├── Read .done files from SPOOL_DIR (sorted by timestamp)
├── Parse probe output
├── Rate calculation (CPU jiffies → %, bytes → bytes/sec)
│   └── SQLite counters table: current vs previous values
├── SQLite batch write (host status, metric values, counters)
│   └── One transaction per timestamp group
├── Cluster/grid summary aggregation
│   └── SQLite: cluster_summary table (SUM/COUNT/AVG)
├── Delete processed .done files
└── SQLite backup (if time-lock expired)

process_rrd.sh (stage 3, background) — flock: /dev/shm/.ganglia-lite-rrd.lock
├── Read metric_values from SQLite
├── Per-host RRD updates
│   └── rrds/{cluster}/{host}/{metric}.rrd
└── __SummaryInfo__ RRD updates
    ├── rrds/{cluster}/__SummaryInfo__/{metric}.rrd
    └── rrds/__SummaryInfo__/{metric}.rrd

Web Frontend (PHP 8.2+, Nginx) — includes rrdtool for on-demand graph rendering
├── data.php — SQLite read (replaces gmetad TCP socket)
├── graph.php — on-demand rrdtool graph rendering (calls rrdtool directly via passthru)
├── stacked.php — stacked area graph rendering (cluster view, calls rrdtool directly)
├── graph.d/ — composite report templates (single source of truth for graph definitions)
└── views/ — grid, cluster, host pages (includes stacked area charts)

Storage
├── ~/ganglia-lite/rrds/                 (RRDtool files)
├── ~/ganglia-lite/state.db              (SQLite)
├── ~/ganglia-lite/backup/               (SQLite backups)
└── /dev/shm/ganglia-lite/spool/         (.done probe files, tmpfs)
```

### Data Flow

```
Remote Host (/proc/*)
       │
       │  SSH + bash (sliding window, .tmp → .done)
       ▼
 collector.sh (stage 1 — SSH collection only)
       │
       │  {timestamp}_{ip}.done files → SPOOL_DIR
       ▼
 process_db.sh (stage 2 — flock protected)
       │
       ├──→ SQLite: seed hosts/clusters (from config file)
       │
       ├──→ SQLite: counters table (raw cumulative values)
       │         │
       │         ├── delta calculation → CPU %, bytes/sec, etc.
       │         │
       │         └──→ metric_values table (computed values)
       │
       ├──→ SQLite: hosts table (status, last_seen, fail_count)
       │
       └──→ SQLite: cluster_summary table (SUM/COUNT/AVG)
               │
               ▼
 process_rrd.sh (stage 3 — flock protected)
       │
       ├──→ rrdtool update: per-host RRDs (DS:sum, type GAUGE)
       │
       └──→ rrdtool update: __SummaryInfo__ RRDs (DS:sum + DS:num)

Web Frontend (PHP) — includes rrdtool for on-demand rendering
       │
       ├── data.php ←── SQLite read (host list, metrics, summaries)
       ├── graph.php ──→ rrdtool graph (on-demand PNG rendering)
       └── stacked.php ──→ rrdtool graph (stacked area charts)
```

### Storage Split

| Data Type | Storage | Reason |
|---|---|---|
| Time-series metrics (CPU%, mem, load...) | RRDtool | Auto-consolidation, fixed size, direct graph rendering |
| Cluster/grid summary time-series | RRDtool (`__SummaryInfo__`) | graph.d template compatibility |
| Host inventory and status | SQLite | Dynamic add/remove, status tracking |
| Cumulative counters (current + previous) | SQLite | Rate calculation: `(curr - prev) / Δt` |
| Latest metric values (live snapshot) | SQLite | Web frontend host/metric discovery |
| Cluster aggregation (sum, count, avg) | SQLite | Replaces gmetad XML summary queries |
| Metric definitions | SQLite | Extensible without code changes |
| Spool files (.done probes) | Filesystem (SPOOL_DIR) | Async handoff between collector.sh and process_db.sh (CLI only, not used by web frontend) |

## Metrics Collected

### Default System Metrics

| Group | Metrics | Source |
|---|---|---|
| CPU | `cpu_user`, `cpu_nice`, `cpu_system`, `cpu_idle`, `cpu_wio`, `cpu_steal`, `cpu_sintr` | `/proc/stat` (jiffies → %) |
| Memory | `mem_total`, `mem_free`, `mem_cached`, `mem_buffers`, `mem_available`, `mem_shared`, `swap_total`, `swap_free` | `/proc/meminfo` |
| Load | `load_one`, `load_five`, `load_fifteen` | `/proc/loadavg` |
| Disk | `disk_total`, `disk_free`, `part_max_used` | `df -P` |
| Network | `bytes_in`, `bytes_out`, `pkts_in`, `pkts_out` | `/proc/net/dev` (counters → rate) |
| Process | `proc_run`, `proc_total` | `/proc/loadavg` |
| System | `boottime`, `os_name`, `os_release`, `machine_type`, `cpu_num` | `uname`, `/proc/uptime`, `nproc` |

### Custom Metrics

Custom metrics are defined in the `metric_defs` table. Each row with a non-empty `collect_cmd` is automatically collected from all remote hosts alongside the default system metrics.

#### End-to-End Workflow

1. **Register**: INSERT a row into `metric_defs` with `collect_cmd` set to the shell command that produces the metric value.
2. **Collect**: On the next collection cycle, `collector.sh` queries all `collect_cmd` entries from `metric_defs`, appends them to the end of `remote_probe.sh`, and sends the combined script to each remote host in a single SSH session.
3. **Process**: `process_db.sh` parses the `name=value` output (same format as default metrics) and writes it to `metric_values`.
4. **RRD**: `process_rrd.sh` picks up any metric that has a matching `metric_defs` row with a non-empty `rrd_ds_type`, creates the RRD file if needed, and updates it.
5. **Display**: The new metric appears in the web frontend automatically (graph.php renders it on-demand).

No code changes, no restarts. Metrics can be added to a running system at any time.

#### collect_cmd Contract

| Rule | Detail |
|---|---|
| Output | Must print a single numeric value to stdout (integer or float) |
| Stderr | Suppressed (`2>/dev/null`). Use this for error messages that should not pollute output |
| Empty output | Skipped silently. If the command produces no output, the metric is omitted for that cycle |
| Exit code | Ignored. Only stdout content matters |
| Execution context | Runs as `SSH_USER` on the remote host, inside `bash -s` |
| Timeout | Bounded by the same `COLLECT_TIMEOUT` as the entire SSH session |

#### Field Reference

| Field | Required | Description |
|---|---|---|
| `name` | ✅ | Unique metric identifier (used as RRD filename and key in `metric_values`) |
| `title` | ✅ | Human-readable label shown in the web frontend |
| `units` | ✅ | Unit string displayed on graphs (e.g. `°C`, `bytes`, `count`) |
| `type` | ✅ | Value type: `gauge`, `counter`, or `string` |
| `slope` | ✅ | Expected slope: `both`, `positive`, `negative`, `zero` |
| `group_name` | ✅ | Metric group for web frontend categorization |
| `rrd_ds_type` | ✅ | RRD data source type: `GAUGE`, `COUNTER`, `DERIVE`, or empty to skip RRD |
| `collect_cmd` | | Shell command to execute on remote hosts. Empty means no remote collection |
| `description` | | Optional longer description |

#### Examples

**GPU temperature** (NVIDIA):

```sql
INSERT INTO metric_defs (name, title, units, type, slope, group_name, rrd_ds_type, collect_cmd)
VALUES ('gpu_temp', 'GPU Temperature', '°C', 'gauge', 'both', 'gpu', 'GAUGE',
        'nvidia-smi --query-gpu=temperature.gpu --format=csv,noheader,nounits');
```

**GPU utilization** (AMD, via `rocm-smi`):

```sql
INSERT INTO metric_defs (name, title, units, type, slope, group_name, rrd_ds_type, collect_cmd)
VALUES ('amd_gpu_util', 'AMD GPU Utilization', '%', 'gauge', 'both', 'gpu', 'GAUGE',
        'rocm-smi -u --csv 2>/dev/null | awk -F, ''NR==2{gsub(/%/,"",$2); print $2}''');
```

**Running Docker containers**:

```sql
INSERT INTO metric_defs (name, title, units, type, slope, group_name, rrd_ds_type, collect_cmd)
VALUES ('docker_containers', 'Running Containers', 'count', 'gauge', 'both', 'docker', 'GAUGE',
        'docker ps -q 2>/dev/null | wc -l');
```

**Established TCP connections**:

```sql
INSERT INTO metric_defs (name, title, units, type, slope, group_name, rrd_ds_type, collect_cmd)
VALUES ('tcp_established', 'TCP Established', 'count', 'gauge', 'both', 'network', 'GAUGE',
        'ss -t state established 2>/dev/null | tail -n +2 | wc -l');
```

**TCP port reachability** (check if port 3306 is listening):

```sql
INSERT INTO metric_defs (name, title, units, type, slope, group_name, rrd_ds_type, collect_cmd)
VALUES ('mysql_port_up', 'MySQL Port Up', 'bool', 'gauge', 'both', 'service', 'GAUGE',
        'ss -tlnp 2>/dev/null | grep -qw 3306 && echo 1 || echo 0');
```

**JVM heap usage** (via jstat, in MB):

```sql
INSERT INTO metric_defs (name, title, units, type, slope, group_name, rrd_ds_type, collect_cmd)
VALUES ('jvm_heap_used', 'JVM Heap Used', 'MB', 'gauge', 'both', 'java', 'GAUGE',
        'pid=$(pgrep -f "java.*myapp" | head -1) && [ -n "$pid" ] && jstat -gc "$pid" 2>/dev/null | awk ''NR==2{printf "%.0f", ($3+$4+$6+$8)/1024}''');
```

#### Adding Metrics to a Running System

```bash
# Add a metric at any time (no restart needed)
sqlite3 ~/ganglia-lite/state.db "INSERT INTO metric_defs
  (name, title, units, type, slope, group_name, rrd_ds_type, collect_cmd)
  VALUES ('my_metric', 'My Metric', 'count', 'gauge', 'both', 'custom', 'GAUGE',
          'cat /tmp/my_value');"

# Verify the registration
sqlite3 ~/ganglia-lite/state.db "SELECT name, collect_cmd FROM metric_defs WHERE collect_cmd != '';"

# The next collection cycle picks it up automatically.
# After one full cycle (collector → process_db → process_rrd),
# the metric appears in the web frontend with its own graph.
```

#### Removing or Disabling Metrics

```bash
# Clear collect_cmd to stop collecting (keeps historical data in RRD)
sqlite3 ~/ganglia-lite/state.db "UPDATE metric_defs SET collect_cmd = '' WHERE name = 'my_metric';"

# Or delete the definition entirely
sqlite3 ~/ganglia-lite/state.db "DELETE FROM metric_defs WHERE name = 'my_metric';"
```

#### Limitations

- `collect_cmd` output must be a single numeric value. Multi-line or non-numeric output is ignored.
- Counter-to-rate conversion (like CPU jiffies or network bytes) is currently only implemented for hardcoded system metrics (`cpu_*_jiffies`, `net_*`). Custom metrics with `rrd_ds_type=COUNTER` will be stored as-is by RRDtool, which handles counter wraps natively but with less control than the SQLite-based rate calculation.
- All custom commands share the same SSH session timeout (`COLLECT_TIMEOUT`). Long-running commands may cause the entire probe to time out.

## Configuration

All settings in a single shell-sourceable file: `conf/ganglia-lite.conf`. By default, CLI scripts read from `~/.ganglia-lite.conf` (symlink it to the actual config file). To use an alternate config, set the `GANGLIA_LITE_CONF` environment variable or pass the path as the first argument to `ganglia-lite.sh`.

| Variable | Default | Description |
|---|---|---|
| `CLUSTER_NAME` | `default` | Cluster name for host grouping |
| `COLLECT_INTERVAL` | `15` | Collection interval in seconds (minimum: 10) |
| `COLLECT_TIMEOUT` | `10` | SSH timeout per host in seconds |
| `OFFLINE_THRESHOLD` | `3` | Consecutive failures before marking host down |
| `PARALLEL_MAX` | `50` | Max concurrent SSH connections (50→~500 hosts, 100→~1000, 200→~2000) |
| `SSH_USER` | `monitor` | SSH user for remote collection |
| `SSH_KEY` | `~/.ssh/monitor_key.id_rsa` | SSH private key path |
| `SSH_CONTROL_DIR` | `/tmp/ganglia-lite-ssh` | SSH ControlMaster socket dir (saves ~50ms/host/cycle; empty to disable) |
| `DATA_DIR` | `~/ganglia-lite` | Base data directory for RRD, SQLite, backups |
| `RRD_DIR` | `${DATA_DIR}/rrds` | RRD file root directory |
| `SQLITE_DB` | `${DATA_DIR}/state.db` | SQLite database path |
| `BACKUP_DIR` | `${DATA_DIR}/backup` | SQLite backup directory |
| `BACKUP_INTERVAL` | `86400` | Backup interval in seconds (default: 24h) |
| `BACKUP_LOCK` | `/dev/shm/.ganglia-lite-backup-lock` | Backup time-lock file path |
| `SPOOL_DIR` | `/dev/shm/ganglia-lite/spool` | Spool directory for .done probe files (tmpfs) |
| `HOSTS` | `()` | Bash array of `"display_name:ip"` pairs. Display name is for web UI only; all internal identifiers use IP |

### Host Management

```bash
# In ganglia-lite.conf — single source of truth for host list
HOSTS=(
    "web01:192.168.1.10"
    "web02:192.168.1.11"
    "db01:192.168.1.20"
)

# Add or remove hosts: edit HOSTS array, next cycle picks up changes
# Disable a host: remove it from HOSTS (RRD history is preserved)
```

### Multi-Cluster

To monitor multiple clusters from a single collector host, create a separate config file per cluster with its own `CLUSTER_NAME` and `HOSTS` array. All clusters share the same `DATA_DIR` (SQLite, RRD, backups). Lock files are automatically namespaced by `CLUSTER_NAME`, so clusters run in parallel without blocking each other.

```bash
# conf/cluster-a.conf
CLUSTER_NAME="cluster-a"
HOSTS=("web01:10.0.1.10" "web02:10.0.1.11")
DATA_DIR="${HOME}/ganglia-lite"    # shared
# ...remaining settings...

# conf/cluster-b.conf
CLUSTER_NAME="cluster-b"
HOSTS=("gpu01:10.0.2.10" "gpu02:10.0.2.11")
DATA_DIR="${HOME}/ganglia-lite"    # same DATA_DIR
# ...remaining settings...
```

```bash
# crontab -e
* * * * * /path/to/ganglia-lite/cli/ganglia-lite.sh /path/to/conf/cluster-a.conf
* * * * * /path/to/ganglia-lite/cli/ganglia-lite.sh /path/to/conf/cluster-b.conf
```

The web frontend reads all clusters from SQLite and displays them in the grid view automatically.

## Quick Start

1. **Install dependencies** (collector host):
   ```bash
   # Debian / Ubuntu
   sudo apt-get install -y rrdtool sqlite3

   # RHEL / CentOS / Fedora
   sudo dnf install -y rrdtool sqlite

   # macOS (Homebrew)
   brew install rrdtool sqlite
   ```

2. **Configure and initialize**:
   ```bash
   cd ganglia-lite
   vi conf/ganglia-lite.conf              # set HOSTS, SSH_USER, SSH_KEY
   ln -s "$(pwd)/conf/ganglia-lite.conf" ~/.ganglia-lite.conf
   cli/init_db.sh                         # create SQLite schema (reads config for DB path)
   ```

3. **Set up SSH access**:
   ```bash
   ssh-keygen -t ed25519 -f ~/.ssh/monitor_key.id_rsa -N ""
   # Copy public key to all monitored hosts
   ssh-copy-id -i ~/.ssh/monitor_key.id_rsa.pub monitor@host1
   ```

4. **Test collection**:
   ```bash
   cli/collector.sh          # run SSH collection
   cli/process_db.sh         # process collected data into SQLite
   cli/process_rrd.sh        # generate RRD files from SQLite
   ```

5. **Schedule**:
   ```bash
   # crontab -e  (single entry)
   * * * * * /path/to/ganglia-lite/cli/ganglia-lite.sh
   ```
   The script auto-detects the cron interval via `crontab -l` and loops internally to match `COLLECT_INTERVAL`. With the default `* * * * *` (60s) and `COLLECT_INTERVAL=15`, it runs 4 iterations per cron invocation. Each iteration runs stages 1-2 sequentially, then launches stage 3 in background. The background stage can overlap with the next iteration.

   For multiple clusters, pass a config file path as the first argument:
   ```bash
   * * * * * /path/to/ganglia-lite/cli/ganglia-lite.sh
   * * * * * /path/to/ganglia-lite/cli/ganglia-lite.sh /path/to/cluster-b.conf
   ```

6. **Set up web frontend**:
   ```bash
   # Apache example
   ln -s /path/to/ganglia-lite/web /var/www/ganglia-lite
   # Or Nginx: point root to ganglia-lite/web/
   ```

7. Open `http://your-server/ganglia-lite/` in your browser.

## Docker Deployment

The web frontend runs in a custom image based on [trafex/php-nginx](https://hub.docker.com/r/trafex/php-nginx). The container includes `rrdtool`, `php-pdo_sqlite`, and other necessary PHP extensions to support on-demand graph rendering.

### Build

```bash
./docker/docker_build.sh
```

### Run

```bash
./docker/docker_run.sh
```

Or with custom options:

```bash
./docker/docker_run.sh --port 9090 --data-dir /data/ganglia-lite --name my-ganglia
```

The container listens on port `8080` by default. Open `http://your-server:8080/` to access the frontend.

### HTTPS

The included `conf/nginx.conf` detects the `X-Forwarded-Proto` header from a reverse proxy and redirects plain HTTP to HTTPS automatically. SSL termination is handled by the reverse proxy. No certificates are needed inside the container.

Example with an external Nginx reverse proxy:

```nginx
server {
    listen 443 ssl;
    server_name monitor.example.com;

    ssl_certificate     /etc/ssl/certs/monitor.pem;
    ssl_certificate_key /etc/ssl/private/monitor.key;

    location / {
        proxy_pass http://127.0.0.1:8080;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
    }
}

server {
    listen 80;
    server_name monitor.example.com;
    return 301 https://$host$request_uri;
}
```

### Volumes

| Host Path | Container Path | Mode | Purpose |
|---|---|---|---|
| `ganglia-lite/web/` | `/var/www/html` | `ro` | PHP frontend code |
| `ganglia-lite/conf/nginx.conf` | `/etc/nginx/conf.d/default.conf` | `ro` | Nginx configuration |
| `~/ganglia-lite/` | `/var/lib/ganglia-lite` | `rw` | SQLite database + RRD files (rrdtool needs read access for on-demand graph rendering) |

### Notes

- Graph rendering is on-demand: `graph.php` and `stacked.php` call `rrdtool graph` via `passthru()` for real-time PNG generation.
- The Docker container runs as the current host user via `--user "$(id -u):$(id -g)"` in `docker_run.sh`. The UID/GID is set at runtime to ensure the container can read RRD files and write to the shared SQLite database.
- `functions.php` contains a `my_passthru()` helper used by the graph renderers. All `rrdtool` command arguments are constructed from validated, sanitized inputs. No other shell execution functions are used.

## RRD Schema

RRD schema designed for graph.d template compatibility:

- **Step**: equals `COLLECT_INTERVAL` (default 15s)
- **Heartbeat**: `8 × step` (default 120s)
- **DS name**: `sum` (host RRDs), `sum` + `num` (summary RRDs)
- **DS type**: `GAUGE` for all standard metrics

### Default RRAs

| RRA | Resolution | Rows | Coverage |
|---|---|---|---|
| `RRA:AVERAGE:0.5:1:5856` | 1 × step (15s) | 5856 | ~1 day |
| `RRA:AVERAGE:0.5:4:20160` | 4 × step (1min) | 20160 | 14 days |
| `RRA:AVERAGE:0.5:40:52704` | 40 × step (10min) | 52704 | ~1 year |

## SQLite Schema (Core Tables)

```sql
clusters        -- name, created_at
hosts           -- hostname (=IP), cluster, ip, display_name, os_name, os_release, machine,
                -- boot_time, last_seen, status, fail_count, enabled
metric_defs     -- name, title, units, type, slope, group_name,
                -- rrd_ds_type, collect_cmd, description
metric_values   -- host, metric, value, ts  (latest snapshot)
counters        -- host, metric, ts, value, prev_ts, prev_value
cluster_summary -- cluster, metric, sum_value, num_hosts, avg_value, ts
```

## Project Structure

```
ganglia-lite/
├── cli/                            # Collection and management scripts
│   ├── collector.sh                # Stage 1 — SSH collection (no lock, parallelizable)
│   ├── process_db.sh               # Stage 2 — SQLite processing (flock protected)
│   ├── process_rrd.sh              # Stage 3 — RRD generation (flock protected)
│   ├── ganglia-lite.sh             # Unified entry point — loops internally for sub-minute collection
│   ├── remote_probe.sh             # Runs on remote hosts via SSH
│   ├── init_db.sh                  # SQLite schema initialization
│   ├── init_rrd.sh                 # RRD file creation
│   ├── backup_db.sh                # SQLite backup with time-lock
│
├── conf/                           # Configuration files
│   ├── ganglia-lite.conf           # Main config (symlink to ~/.ganglia-lite.conf)
│   └── nginx.conf                  # Nginx server block (Docker mount, read-only)
│
├── docker/                         # Docker deployment
│   ├── Dockerfile                  # Custom image: trafex/php-nginx + pdo_sqlite + rrdtool
│   ├── docker_build.sh             # Build the custom Docker image
│   └── docker_run.sh               # Docker launch script
│
├── web/                            # PHP frontend (complete rewrite)
│   ├── index.php                   # Router
│   ├── conf.php                    # Configuration bootstrap
│   ├── conf_default.php            # Default configuration values
│   ├── conf_local.php.example      # Local overrides template
│   ├── data.php                    # Data layer (SQLite queries)
│   ├── functions.php               # Utilities
│   ├── graph.php                   # On-demand rrdtool graph renderer
│   ├── stacked.php                 # Stacked area graph renderer (cluster view)
│   ├── graph.d/                    # Composite report templates
│   │   ├── cpu_report.php
│   │   ├── mem_report.php
│   │   ├── disk_report.php
│   │   ├── network_report.php
│   │   ├── load_report.php
│   │   └── metric.php
│   ├── views/                      # Page views
│   │   ├── meta_view.php
│   │   ├── cluster_view.php
│   │   └── host_view.php
│   ├── templates/                  # HTML fragments
│   │   ├── header.php
│   │   └── footer.php
│   ├── img/
│   │   └── ganglia-lite.jpg        # Project logo
│   └── css/
│       └── styles.css
│
├── sql/
│   └── schema.sql                  # SQLite schema definition
│
├── LICENSE                         # GPL v3
├── README.md
└── README_zh.md
```

## Tech Stack

| Component | Technology |
|---|---|
| Collection | Bash + SSH (parallel, ControlMaster) |
| Time-series storage | RRDtool |
| Metadata storage | SQLite |
| Web frontend | PHP 8.2+ (PDO_SQLite) |
| Graph rendering | On-demand PNG (`rrdtool graph` in web container) |
| Scheduling | cron |
| Collector dependencies | bash, ssh, rrdtool, sqlite3 |
| Web container dependencies | php 8.2+, nginx, rrdtool |

## Design Principles

- **Three-stage pipeline with background parallelism**:
  - `collector.sh` (stage 1): SSH collection, writing probe output to the spool directory.
  - `process_db.sh` (stage 2): Seeds host records, parses spool files, processes data into SQLite. Runs sequentially after stage 1 (depends on spool files).
  - `process_rrd.sh` (stage 3): Reads metric values from SQLite, updates RRD files. Runs in background with flock self-coordination.
  - Stage 3 runs in background, allowing overlap with the next collection cycle. On the last iteration, `wait` ensures all background work completes before exit.
- **Sub-minute collection via cron**: cron's minimum granularity is 1 minute, but `COLLECT_INTERVAL` can be as low as 10 seconds. `ganglia-lite.sh` bridges this gap by detecting its own cron schedule (`crontab -l`), dividing the cron interval by `COLLECT_INTERVAL`, and looping that many times per invocation. A single `* * * * *` cron entry achieves 15-second collection without external timers or daemons.
- **Single source of truth for graph definitions**: PHP graph.d templates define all graph logic (DEFs, CDEFs, colors, labels) and are consumed by the web frontend.
- **RRD for time-series, SQLite for everything else**: each tool used for what it does best.
- **`__SummaryInfo__` RRDs generated, not queried**: cluster/grid summaries computed from SQLite and written to RRD files, following the familiar `__SummaryInfo__` directory convention.
- **Bash does not retry per-host**: a failed SSH is one failure count increment. Three strikes (configurable) and the host is marked down. Next cycle tries again automatically.
- **SQLite is expendable**: if corrupted, rebuild with `init_db.sh` and run one collection cycle. All historical time-series data lives in RRD files.
- **Backup via time-lock**: process_db.sh checks the backup time-lock each cycle and triggers backup when interval has elapsed. No separate cron job needed.
- **Web frontend is a complete rewrite**: draws visual inspiration from the classic Ganglia monitoring interface, but all PHP code is new, targeting PHP 8.2+ with clean architecture.
- **On-demand graph generation**:
  - **Web frontend (Docker container)**: `graph.php` and `stacked.php` call `rrdtool graph` directly via `passthru()` for on-demand PNG rendering. This provides real-time rendering, reading RRD files directly from the mounted data volume.

## Security and Isolation

ganglia-lite follows a defense-in-depth approach. The design assumes a trusted internal network for SSH collection, while minimizing attack surface at every other layer.

### SSH Collection

- Dedicated user (`SSH_USER=monitor`) with key-based authentication (`SSH_KEY`). No passwords.
- `BatchMode=yes` prevents interactive prompts in unattended cron execution.
- `ControlMaster=auto` with `ControlPersist=60` reuses SSH connections across hosts, reducing handshake overhead without opening persistent tunnels.
- Each SSH call is wrapped in `timeout(1)` + `ConnectTimeout` to bound execution time and prevent hanging on unreachable hosts.
- `StrictHostKeyChecking=no` is intentional for trusted internal networks where host keys may change during reprovisioning. In environments where MITM is a concern, set this to `yes` and manage `known_hosts` separately.

### Container Isolation

- The Docker container runs as the current host user via `--user "$(id -u):$(id -g)"` in `docker_run.sh`. No USER directive in the Dockerfile; the UID/GID is set at runtime.
- Code volumes are mounted read-only (`web/:ro`, `nginx.conf:ro`). The data volume (`~/ganglia-lite/` → `/var/lib/ganglia-lite`) is mounted read-write, as `rrdtool` needs access to RRD files for on-demand graph rendering. No `/dev/shm` mount.
- The container includes `rrdtool` (installed via `apk add` in the Dockerfile). `graph.php` and `stacked.php` call `rrdtool graph` directly via `passthru()` for on-demand PNG generation.
- `functions.php` contains a `passthru()` call in the `my_passthru()` function, used exclusively by `graph.php` and `stacked.php` to invoke `rrdtool graph`. All rrdtool command arguments are constructed from validated, sanitized inputs (whitelisted identifiers, validated paths via `realpath()`, and validated numeric/hex color values). No other shell execution functions (`system()`, `exec()`, `shell_exec()`, `proc_open()`) are used.

### Web Frontend Security

- The web frontend (PHP) opens SQLite in read-only mode (`PDO` with `SQLITE_OPEN_READONLY`); the Docker data volume is mounted read-write because `rrdtool` needs access to RRD files. All queries use prepared statements with bound parameters; no string concatenation in SQL.
- `graph.php` validates requested paths with `realpath()` to prevent directory traversal. Only files under the configured graph directory are served.
- Input sanitization functions: `filter_identifier()` whitelists `[A-Za-z0-9._-]` (dots allowed for IP addresses, with `..` folding to prevent path traversal), `sanitize()` applies `strip_tags` + `htmlspecialchars`, `clean_number()` validates numeric input. Graph templates additionally validate hex color values via `preg_match`.
- `conf.php` sets a `Content-Security-Policy` header restricting resource loading to same-origin, allowing only inline scripts (needed by form controls), blocking external scripts, plugin objects, and framing. Nginx enforces the same CSP at the server level, including within the static-asset location block (working around Nginx's `add_header` inheritance limitation). Direct web access to non-entrypoint PHP files (`conf_default.php`, `conf_local.php`, `data.php`, `functions.php`, `views/`, `templates/`) is blocked at the Nginx level.

### Data Flow Decoupling

- The three-stage pipeline (collector, process_db, process_rrd) communicates through filesystem artifacts (spool files, SQLite, RRD files). No stage directly calls another.
- **On-demand graph generation**: Real-time rendering via `graph.php`/`stacked.php` inside the Docker container.
- Each stage beyond the first is protected by `flock` to prevent concurrent writes. Lock files reside on tmpfs (`/dev/shm`) for minimal I/O overhead.
- Spool handoff uses atomic rename (`.tmp` to `.done`) so that `process_db.sh` never reads partial probe output.

### Filesystem Atomicity

- All write operations (spool files) use a `.tmp` file followed by `mv` for atomic replacement. Readers never see partially written files.
- `umask 077` is set in all CLI scripts. Created files are readable only by the owning user.
- Volatile data (spool) resides on tmpfs (`/dev/shm`), which is cleared on reboot.

### SQLite Protection

- Write transactions use `BEGIN IMMEDIATE` to acquire a write lock upfront, avoiding deadlocks under concurrent access.
- `busy_timeout=5000` allows graceful retry when another process holds the lock.
- Backup uses `VACUUM INTO` for a consistent snapshot, protected by a time-lock file on tmpfs. Backup files are created with `chmod 0600`.
- The database is designed to be expendable: `init_db.sh` recreates the schema, and one collection cycle repopulates all data. Historical time-series lives in RRD files.

### Network Exposure

- Inbound: only the web UI port (container port 8080, mapped to the host). No other listening services.
- Outbound: only SSH connections from the collector host to monitored hosts. No gmetad, no UDP multicast, no XML listeners.
- The collector host initiates all connections. Monitored hosts never connect back.

## Scale Estimates

### Three-Stage Pipeline Throughput

Stages 1-2 run sequentially (data dependency). Stage 3 runs in background with flock, so it never blocks the next collection cycle. If a background stage is still running when the next iteration starts, flock causes the new instance to exit immediately, and the current run continues to completion.

| Stage | Bottleneck | 200 hosts | 500 hosts | 1000 hosts | 2000 hosts |
|---|---|---|---|---|---|
| `collector.sh` (SSH) | Sliding window × timeout | ~2-4s | ~6s | ~10s | ~15s |
| `process_db.sh` (SQLite) | Batch transaction + rate calc | ~0.1-0.3s | ~0.5s | ~1s | ~2s |
| `process_rrd.sh` (RRD) | rrdtool update per metric | ~3-6s | ~12s | ~25s | ~50s |

Since stage 3 runs in background and is flock-protected, its wall-clock time does not affect data collection latency. The practical bottleneck is stage 3 (RRD updates).

### Capacity by Host Count (15s interval, PARALLEL_MAX=50)

| Hosts | Stages 1-2 (blocking) | Stage 3 (background) | Notes |
|---|---|---|---|
| **50** | ~1-2s | Completes within 15s on 4 cores | All stages fit within a single interval |
| **200** | ~3-5s | ~10-20s on 4-8 cores | Collection stays within 15s. RRD updates may lag slightly |
| **500** | ~7s | ~25-50s on 4-8 cores | Collection still within 15s. RRD updates catch up independently |
| **1000** | ~11s | ~50-100s on 4-8 cores | Increase PARALLEL_MAX to 100+. Collection fits in 15s with sliding window |
| **2000** | ~15s | 4-8 cores ~100-200s | Set PARALLEL_MAX to 200+. Collection at the edge of 15s interval. Stage 3 spans multiple cycles but catches up without data loss |

The three-stage pipeline decouples SSH collection from RRD updates. Stages 1-2 (the time-critical path) comfortably handle 1000-2000 hosts within a 15s interval. Stage 3 runs independently and catches up over time without data loss. The practical limit for very high host counts is the SSH collection stage and available concurrent connections.

## Ganglia vs ganglia-lite

For those familiar with Ganglia, here's how ganglia-lite takes a different approach:

| | Ganglia | ganglia-lite |
|---|---|---|
| Agent on hosts | gmond (C daemon) | None (SSH) |
| Aggregator | gmetad (C daemon) | None (cron + bash) |
| Transport | XML over UDP multicast/TCP | SSH + stdout |
| Host discovery | gmetad TCP socket (port 8652) | SQLite query |
| Web frontend | ganglia-web (PHP 5.x, Dwoo) | Complete rewrite (PHP 8.2+) |
| Config changes | Edit files + restart daemons | Edit config file, no restart |
| Dependencies | C compiler, libconfuse, librrd, expat, APR | bash, ssh, rrdtool, sqlite3 |
| Scale target | Thousands of hosts | ~1000-2000 hosts (15s interval, 4-8 cores) |

## License

[GPL-3.0](https://www.gnu.org/licenses/gpl-3.0.html)
