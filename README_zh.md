# ganglia-lite

<img src="web/img/ganglia-lite.jpg" alt="ganglia-lite" width="120">

无代理系统监控（致敬 Ganglia 经典监控界面）SSH + Bash + RRDtool + SQLite。

致敬 [Ganglia](https://github.com/ganglia/)，那个定义了集群计算时代的经典开源监控系统。

> *"我只是想尽可能地把那些东西留在记忆里，哪怕只是一点点。"*
>
> *「私のことをいつまでも忘れないで。私が存在していたことを覚えていて。」*
>
> — 村上春树《挪威的森林》

**[English](README.md)**

许可证：GPL v3

## 简介

一个独立的轻量级系统监控工具。Web 界面的视觉设计致敬了 Ganglia 经典的监控视图，向那个时代的优雅致敬。从底层架构到数据处理，一切都是全新设计：基于 SSH 的无代理采集、SQLite 元数据存储、RRDtool 时序存储和三阶段后台并行流水线。与原版 Ganglia 项目不共享任何代码。

**继承（精神层面）**：熟悉的 网格→集群→主机 视图层级、RRDtool 图表的视觉风格、以及汇总聚合的理念。

**不同之处**：一切从零构建，没有 gmond、没有 gmetad、没有 XML 协议、没有 Dwoo、没有 C 语言编译依赖。

## 功能特性

- **无代理 (Zero Agent)**：无需在被监控主机上安装任何软件。通过 SSH 读取 `/proc/*` 文件，每台主机只需一次往返即可完成采集。
- **三阶段流水线，后台并行 (Three-stage Pipeline)**：无需常驻服务。架构采用三个独立阶段（collector、process_db、process_rrd）。阶段 1-2 串行执行（数据依赖），阶段 3 后台执行（flock 自协调），允许与下一轮采集重叠。
- **经典视图**：网格概览、集群视图、主机详情和主机概览，灵感源自 Ganglia 经久不衰的监控布局。
- **RRDtool 图表生成（按需）**：CPU、内存、负载、磁盘和网络复合报告，支持自定义单指标图表。
    - **Web（Docker 容器）**：`graph.php` 和 `stacked.php` 在容器内按需调用 `rrdtool graph`，实时渲染 PNG。
    - 图表定义维护在单一数据源（PHP graph.d 模板），供 Web 前端使用。
- **SQLite 元数据**：主机资产、状态追踪、指标定义、累加计数器状态及集群汇总，全部存储在单个 `.db` 文件中，由 Web 前端直接查询。
- **`__SummaryInfo__` RRD 生成**：每个采集周期都会生成集群和网格层级的汇总 RRD，沿用了熟悉的 __SummaryInfo__ 目录约定。
- **可配置采集间隔**：最小 10 秒，默认 15 秒。可通过配置文件调整。
- **自动离线检测**：连续 SSH 失败将触发主机下线状态。阈值可配置（默认：3 次失败）。
- **指标可扩展**：通过 `metric_defs` 表添加新指标，包括名称、单位、类型、分组及可选的自定义采集命令。无需修改代码。
- **通过配置文件管理主机**：所有被监控主机统一定义在配置文件（`ganglia-lite.conf`）中。编辑 `HOSTS` 数组，下一个采集周期自动生效，无需重启服务。
- **SQLite 备份**：采集脚本通过 `/dev/shm` 时间锁文件驱动定期备份。备份间隔可配置。若数据库丢失或损坏，运行 `init_db.sh` 即可重建架构，下一个采集周期将重新填充所有数据，RRD 历史文件不受影响。
- **现代 PHP**：Web 前端基于 PHP 8.2+ 全新编写。无弃用函数，无 Dwoo，无全局变量混乱。采用基于类的干净数据层及 PDO。

## 架构

```
采集机 (Collector Host)

ganglia-lite.sh (单条 cron 入口，内部根据 COLLECT_INTERVAL 循环)
├── 通过 `crontab -l` 检测 cron 间隔，除以 COLLECT_INTERVAL 计算循环次数
├── 每轮迭代：阶段 1-2 串行执行（数据依赖），阶段 3 后台执行
├── 最后一轮：`wait` 等待所有后台阶段完成后退出
│
collector.sh (阶段一，由 ganglia-lite.sh 调用) — 无锁，允许多实例并行
├── SSH × N 台主机 (滑动窗口，最大 PARALLEL_MAX 并发)
│   ├── remote_probe.sh 读取 /proc/stat, meminfo, loadavg, net/dev, diskstats, df, uptime, uname
│   └── 输出: .tmp → .done (原子重命名, {timestamp}_{ip}.done)
└── 文件写入 SPOOL_DIR 供 process_db.sh 处理

process_db.sh (阶段二，由 ganglia-lite.sh 调用) — flock: /dev/shm/.ganglia-lite-db.lock
├── 向 SQLite 注入主机/集群记录（读取配置文件）
├── 从 SPOOL_DIR 读取 .done 文件 (按时间戳排序)
├── 解析探针输出
├── 速率计算 (CPU jiffies → %, 字节 → 字节/秒)
│   └── SQLite counters 表：当前值 vs 上次值
├── SQLite 批量写入 (主机状态、指标值、计数器)
│   └── 同一时间戳的文件合并为一个事务
├── 集群/网格汇总聚合
│   └── SQLite: cluster_summary 表 (SUM/COUNT/AVG)
├── 删除已处理的 .done 文件
└── SQLite 备份 (若时间锁已过期)

process_rrd.sh (阶段三，后台执行) — flock: /dev/shm/.ganglia-lite-rrd.lock
├── 从 SQLite 读取 metric_values
├── 单机 RRD 更新
│   └── rrds/{cluster}/{host}/{metric}.rrd
└── __SummaryInfo__ RRD 更新
    ├── rrds/{cluster}/__SummaryInfo__/{metric}.rrd
    └── rrds/__SummaryInfo__/{metric}.rrd

Web 前端 (PHP 8.2+, Nginx) — 包含 rrdtool，用于按需图表渲染
├── data.php — SQLite 只读查询 (取代 gmetad TCP 套接字)
├── graph.php — 按需 rrdtool 图表渲染 (通过 passthru 直接调用 rrdtool)
├── stacked.php — 堆叠面积图渲染 (集群视图，直接调用 rrdtool)
├── graph.d/ — 复合报告模板 (图表定义的单一数据源)
└── views/ — 网格、集群、主机页面 (包含堆叠面积图)

存储
├── ~/ganglia-lite/rrds/                 (RRDtool 文件)
├── ~/ganglia-lite/state.db              (SQLite)
├── ~/ganglia-lite/backup/               (SQLite 备份)
└── /dev/shm/ganglia-lite/spool/         (.done 探针文件，tmpfs 内存盘)
```

### 数据流

```
远程主机 (/proc/*)
       │
       │  SSH + bash (滑动窗口, .tmp → .done)
       ▼
 collector.sh (阶段一 — 仅 SSH 采集)
       │
       │  {timestamp}_{ip}.done 文件 → SPOOL_DIR
       ▼
 process_db.sh (阶段二 — flock 保护)
       │
       ├──→ SQLite: 注入主机/集群记录（读取配置文件）
       │
       ├──→ SQLite: counters 表 (原始累加值)
       │         │
       │         ├── 增量计算 → CPU %, 字节/秒 等
       │         │
       │         └──→ metric_values 表 (计算后的值)
       │
       ├──→ SQLite: hosts 表 (状态, last_seen, fail_count)
       │
       └──→ SQLite: cluster_summary 表 (SUM/COUNT/AVG)
               │
               ▼
 process_rrd.sh (阶段三 — flock 保护)
       │
       ├──→ rrdtool update: 单机 RRDs (DS:sum, 类型 GAUGE)
       │
       └──→ rrdtool update: __SummaryInfo__ RRDs (DS:sum + DS:num)

Web 前端 (PHP) — 包含 rrdtool，用于按需渲染
       │
       ├── data.php ←── SQLite 只读 (主机列表、指标、汇总)
       ├── graph.php ──→ rrdtool graph (按需 PNG 渲染)
       └── stacked.php ──→ rrdtool graph (堆叠面积图)
```

### 存储分工

| 数据类型 | 存储方式 | 选择原因 |
|---|---|---|
| 时序指标 (CPU%, 内存, 负载...) | RRDtool | 自动归档、固定大小、直接渲染图表 |
| 集群/网格汇总时序数据 | RRDtool (`__SummaryInfo__`) | graph.d 模板兼容 |
| 主机资产与状态 | SQLite | 动态增删、状态追踪 |
| 累加计数器 (当前值 + 上次值) | SQLite | 速率计算：`(curr - prev) / Δt` |
| 最新指标值 (实时快照) | SQLite | Web 前端主机/指标发现 |
| 集群聚合数据 (总和, 计数, 平均) | SQLite | 取代 gmetad XML 汇总查询 |
| 指标定义 | SQLite | 无需修改代码即可扩展 |
| Spool 文件 (.done 探针数据) | 文件系统 (SPOOL_DIR) | collector.sh 与 process_db.sh 之间的异步传递（仅 CLI 端，Web 前端不使用） |

## 采集指标

### 默认系统指标

| 分组 | 指标名称 | 数据源 |
|---|---|---|
| CPU | `cpu_user`, `cpu_nice`, `cpu_system`, `cpu_idle`, `cpu_wio`, `cpu_steal`, `cpu_sintr` | `/proc/stat` (jiffies → %) |
| 内存 | `mem_total`, `mem_free`, `mem_cached`, `mem_buffers`, `mem_available`, `mem_shared`, `swap_total`, `swap_free` | `/proc/meminfo` |
| 负载 | `load_one`, `load_five`, `load_fifteen` | `/proc/loadavg` |
| 磁盘 | `disk_total`, `disk_free`, `part_max_used` | `df -P` |
| 网络 | `bytes_in`, `bytes_out`, `pkts_in`, `pkts_out` | `/proc/net/dev` (计数器 → 速率) |
| 进程 | `proc_run`, `proc_total` | `/proc/loadavg` |
| 系统 | `boottime`, `os_name`, `os_release`, `machine_type`, `cpu_num` | `uname`, `/proc/uptime`, `nproc` |

### 自定义指标

自定义指标通过 `metric_defs` 表定义。每一行设置了非空 `collect_cmd` 的指标，都会在每个采集周期与默认系统指标一起自动采集。

#### 端到端流程

1. **注册**：向 `metric_defs` 表 INSERT 一行记录，`collect_cmd` 设为能输出指标值的 shell 命令。
2. **采集**：下一个采集周期，`collector.sh` 从 `metric_defs` 查询所有 `collect_cmd` 条目，追加到 `remote_probe.sh` 末尾，通过一次 SSH 会话发送到每台远程主机执行。
3. **处理**：`process_db.sh` 解析 `name=value` 格式的输出（与默认指标格式一致），写入 `metric_values` 表。
4. **RRD**：`process_rrd.sh` 检查 `metric_defs` 中有匹配行且 `rrd_ds_type` 非空的指标，按需创建 RRD 文件并更新。
5. **出图**：新指标自动出现在 Web 前端（graph.php 按需渲染）。

无需改代码，无需重启。可以随时向运行中的系统添加指标。

#### collect_cmd 约定

| 规则 | 说明 |
|---|---|
| 输出 | 必须向 stdout 打印一个数值（整数或浮点数） |
| Stderr | 被抑制（`2>/dev/null`），可用于输出不影响结果的错误信息 |
| 空输出 | 静默跳过。命令无输出时，该周期不记录此指标 |
| 退出码 | 忽略，只看 stdout 内容 |
| 执行环境 | 以 `SSH_USER` 身份在远程主机上执行，运行在 `bash -s` 中 |
| 超时 | 受整个 SSH 会话的 `COLLECT_TIMEOUT` 约束 |

#### 字段说明

| 字段 | 必填 | 说明 |
|---|---|---|
| `name` | ✅ | 唯一指标标识符（用作 RRD 文件名和 `metric_values` 中的键） |
| `title` | ✅ | 人类可读的标签，显示在 Web 前端 |
| `units` | ✅ | 图表上显示的单位字符串（如 `°C`、`bytes`、`count`） |
| `type` | ✅ | 值类型：`gauge`、`counter` 或 `string` |
| `slope` | ✅ | 预期斜率：`both`、`positive`、`negative`、`zero` |
| `group_name` | ✅ | 指标分组，用于 Web 前端分类 |
| `rrd_ds_type` | ✅ | RRD 数据源类型：`GAUGE`、`COUNTER`、`DERIVE`，或置空以跳过 RRD |
| `collect_cmd` | | 在远程主机上执行的 shell 命令。为空表示不采集 |
| `description` | | 可选的详细描述 |

#### 示例

**GPU 温度**（NVIDIA）：

```sql
INSERT INTO metric_defs (name, title, units, type, slope, group_name, rrd_ds_type, collect_cmd)
VALUES ('gpu_temp', 'GPU Temperature', '°C', 'gauge', 'both', 'gpu', 'GAUGE',
        'nvidia-smi --query-gpu=temperature.gpu --format=csv,noheader,nounits');
```

**GPU 负载**（AMD，通过 `rocm-smi`）：

```sql
INSERT INTO metric_defs (name, title, units, type, slope, group_name, rrd_ds_type, collect_cmd)
VALUES ('amd_gpu_util', 'AMD GPU Utilization', '%', 'gauge', 'both', 'gpu', 'GAUGE',
        'rocm-smi -u --csv 2>/dev/null | awk -F, ''NR==2{gsub(/%/,"",$2); print $2}''');
```

**运行中的 Docker 容器数**：

```sql
INSERT INTO metric_defs (name, title, units, type, slope, group_name, rrd_ds_type, collect_cmd)
VALUES ('docker_containers', 'Running Containers', 'count', 'gauge', 'both', 'docker', 'GAUGE',
        'docker ps -q 2>/dev/null | wc -l');
```

**已建立的 TCP 连接数**：

```sql
INSERT INTO metric_defs (name, title, units, type, slope, group_name, rrd_ds_type, collect_cmd)
VALUES ('tcp_established', 'TCP Established', 'count', 'gauge', 'both', 'network', 'GAUGE',
        'ss -t state established 2>/dev/null | tail -n +2 | wc -l');
```

**TCP 端口可达性检测**（检查 3306 端口是否在监听）：

```sql
INSERT INTO metric_defs (name, title, units, type, slope, group_name, rrd_ds_type, collect_cmd)
VALUES ('mysql_port_up', 'MySQL Port Up', 'bool', 'gauge', 'both', 'service', 'GAUGE',
        'ss -tlnp 2>/dev/null | grep -qw 3306 && echo 1 || echo 0');
```

**JVM 堆内存使用量**（通过 jstat，单位 MB）：

```sql
INSERT INTO metric_defs (name, title, units, type, slope, group_name, rrd_ds_type, collect_cmd)
VALUES ('jvm_heap_used', 'JVM Heap Used', 'MB', 'gauge', 'both', 'java', 'GAUGE',
        'pid=$(pgrep -f "java.*myapp" | head -1) && [ -n "$pid" ] && jstat -gc "$pid" 2>/dev/null | awk ''NR==2{printf "%.0f", ($3+$4+$6+$8)/1024}''');
```

#### 向运行中的系统添加指标

```bash
# 随时添加指标（无需重启）
sqlite3 ~/ganglia-lite/state.db "INSERT INTO metric_defs
  (name, title, units, type, slope, group_name, rrd_ds_type, collect_cmd)
  VALUES ('my_metric', 'My Metric', 'count', 'gauge', 'both', 'custom', 'GAUGE',
          'cat /tmp/my_value');"

# 验证注册结果
sqlite3 ~/ganglia-lite/state.db "SELECT name, collect_cmd FROM metric_defs WHERE collect_cmd != '';"

# 下一个采集周期自动生效。
# 经过一个完整周期（collector → process_db → process_rrd）后，
# 新指标会出现在 Web 前端，并带有独立的图表。
```

#### 移除或禁用指标

```bash
# 清空 collect_cmd 停止采集（RRD 中的历史数据保留）
sqlite3 ~/ganglia-lite/state.db "UPDATE metric_defs SET collect_cmd = '' WHERE name = 'my_metric';"

# 或直接删除定义
sqlite3 ~/ganglia-lite/state.db "DELETE FROM metric_defs WHERE name = 'my_metric';"
```

#### 限制

- `collect_cmd` 输出必须是单个数值。多行或非数值输出会被忽略。
- 计数器转速率的计算（如 CPU jiffies 或网络字节数）目前仅对硬编码的系统指标（`cpu_*_jiffies`、`net_*`）实现。自定义指标使用 `rrd_ds_type=COUNTER` 时，RRDtool 原生处理计数器溢出，但不经过 SQLite 层的速率计算。
- 所有自定义命令共享同一个 SSH 会话超时（`COLLECT_TIMEOUT`）。执行时间过长的命令可能导致整个探针超时。

## 配置

所有设置均位于单个可由 Shell source 加载的文件中：`conf/ganglia-lite.conf`。CLI 脚本默认从 `~/.ganglia-lite.conf` 读取配置（请将其软链接到实际配置文件）。如需使用其他配置，可设置 `GANGLIA_LITE_CONF` 环境变量，或将配置文件路径作为 `ganglia-lite.sh` 的第一个参数传入。

| 变量名 | 默认值 | 说明 |
|---|---|---|
| `CLUSTER_NAME` | `default` | 用于主机分组的集群名称 |
| `COLLECT_INTERVAL` | `15` | 采集间隔（秒），最小 10 秒 |
| `COLLECT_TIMEOUT` | `10` | 每台主机的 SSH 超时时间（秒） |
| `OFFLINE_THRESHOLD` | `3` | 标记主机下线前的连续失败次数 |
| `PARALLEL_MAX` | `50` | 最大并发 SSH 连接数（50→约500台, 100→约1000台, 200→约2000台） |
| `SSH_USER` | `monitor` | 用于远程采集的 SSH 用户 |
| `SSH_KEY` | `~/.ssh/monitor_key.id_rsa` | SSH 私钥路径 |
| `SSH_CONTROL_DIR` | `/tmp/ganglia-lite-ssh` | SSH ControlMaster 套接字目录（每主机每周期省约50ms；置空可禁用） |
| `DATA_DIR` | `~/ganglia-lite` | 基础数据目录，存放 RRD、SQLite、备份 |
| `RRD_DIR` | `${DATA_DIR}/rrds` | RRD 文件根目录 |
| `SQLITE_DB` | `${DATA_DIR}/state.db` | SQLite 数据库路径 |
| `BACKUP_DIR` | `${DATA_DIR}/backup` | SQLite 备份目录 |
| `BACKUP_INTERVAL` | `86400` | 备份间隔（秒），默认 24 小时 |
| `BACKUP_LOCK` | `/dev/shm/.ganglia-lite-backup-lock` | 备份时间锁文件路径 |
| `SPOOL_DIR` | `/dev/shm/ganglia-lite/spool` | .done 探针文件的缓冲目录（tmpfs） |
| `HOSTS` | `()` | `"display_name:ip"` 格式的被监控主机 Bash 数组。display_name 仅用于 Web 界面显示，所有内部标识均使用 IP |

### 主机管理

```bash
# 在 ganglia-lite.conf 中 — 主机列表的唯一数据源
HOSTS=(
    "web01:192.168.1.10"
    "web02:192.168.1.11"
    "db01:192.168.1.20"
)

# 增删主机：编辑 HOSTS 数组，下一个采集周期自动生效
# 停用主机：从 HOSTS 中移除即可（RRD 历史数据保留）
```

### 多集群

如需从单台采集机监控多个集群，为每个集群创建独立的配置文件，各自设置不同的 `CLUSTER_NAME` 和 `HOSTS` 数组。所有集群共享同一个 `DATA_DIR`（SQLite、RRD、备份）。锁文件按 `CLUSTER_NAME` 自动隔离，各集群可并行运行互不阻塞。

```bash
# conf/cluster-a.conf
CLUSTER_NAME="cluster-a"
HOSTS=("web01:10.0.1.10" "web02:10.0.1.11")
DATA_DIR="${HOME}/ganglia-lite"    # 共享
# ...其余设置...

# conf/cluster-b.conf
CLUSTER_NAME="cluster-b"
HOSTS=("gpu01:10.0.2.10" "gpu02:10.0.2.11")
DATA_DIR="${HOME}/ganglia-lite"    # 相同 DATA_DIR
# ...其余设置...
```

```bash
# crontab -e
* * * * * /path/to/ganglia-lite/cli/ganglia-lite.sh /path/to/conf/cluster-a.conf
* * * * * /path/to/ganglia-lite/cli/ganglia-lite.sh /path/to/conf/cluster-b.conf
```

Web 前端自动从 SQLite 读取所有集群并在网格视图中展示。

## 快速上手

1. **安装依赖**（采集机）：
   ```bash
   # Debian / Ubuntu
   sudo apt-get install -y rrdtool sqlite3

   # RHEL / CentOS / Fedora
   sudo dnf install -y rrdtool sqlite

   # macOS (Homebrew)
   brew install rrdtool sqlite
   ```

2. **配置并初始化**：
   ```bash
   cd ganglia-lite
   vi conf/ganglia-lite.conf              # 设置 HOSTS, SSH_USER, SSH_KEY
   ln -s "$(pwd)/conf/ganglia-lite.conf" ~/.ganglia-lite.conf
   cli/init_db.sh                         # 创建 SQLite 表结构（从配置文件读取 DB 路径）
   ```

3. **设置 SSH 访问**：
   ```bash
   ssh-keygen -t ed25519 -f ~/.ssh/monitor_key.id_rsa -N ""
   # 将公钥分发至所有被监控主机
   ssh-copy-id -i ~/.ssh/monitor_key.id_rsa.pub monitor@host1
   ```

4. **测试采集**：
   ```bash
   cli/collector.sh          # 运行 SSH 采集
   cli/process_db.sh         # 将采集的数据处理进 SQLite
   cli/process_rrd.sh        # 从 SQLite 生成 RRD 文件
   ```

5. **定时任务**：
   ```bash
   # crontab -e (单条入口)
   * * * * * /path/to/ganglia-lite/cli/ganglia-lite.sh
   ```
   脚本通过 `crontab -l` 自动检测 cron 间隔，结合 `COLLECT_INTERVAL` 计算内部循环次数。以默认的 `* * * * *`（60秒）和 `COLLECT_INTERVAL=15` 为例，每次 cron 触发后运行 4 轮迭代。每轮迭代中阶段 1-2 串行执行，阶段 3 后台执行，后台阶段可与下一轮迭代重叠。

   多集群部署时，将配置文件路径作为第一个参数传入：
   ```bash
   * * * * * /path/to/ganglia-lite/cli/ganglia-lite.sh
   * * * * * /path/to/ganglia-lite/cli/ganglia-lite.sh /path/to/cluster-b.conf
   ```

6. **配置 Web 前端**：
   ```bash
   # Apache 示例
   ln -s /path/to/ganglia-lite/web /var/www/ganglia-lite
   # 或 Nginx：将 root 指向 ganglia-lite/web/
   ```

7. 在浏览器中打开 `http://your-server/ganglia-lite/`。

## Docker 部署

Web 前端运行在基于 [trafex/php-nginx](https://hub.docker.com/r/trafex/php-nginx) 的自定义镜像中（轻量级 Alpine PHP + Nginx 容器），通过 `docker/Dockerfile` 添加了 `pdo_sqlite` 和 `rrdtool` 扩展。代码卷（`web/` 和 `nginx.conf`）以只读方式挂载。数据卷（`~/ganglia-lite/`）以读写方式挂载，因为容器内的 `rrdtool` 需要读取 RRD 文件进行按需图表渲染。容器本身不存储任何状态。

### 构建

```bash
./docker/docker_build.sh
```

### 运行

```bash
./docker/docker_run.sh
```

自定义选项：

```bash
./docker/docker_run.sh --port 9090 --data-dir /data/ganglia-lite --name my-ganglia
```

容器默认监听 `8080` 端口。打开 `http://your-server:8080/` 访问前端。

### HTTPS

`conf/nginx.conf` 会检测反向代理发送的 `X-Forwarded-Proto` 头，自动将 HTTP 请求重定向到 HTTPS。SSL 终止由反向代理处理，容器内不需要证书。

外部 Nginx 反向代理示例：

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

### 挂载卷

| 宿主机路径 | 容器路径 | 模式 | 用途 |
|---|---|---|---|
| `ganglia-lite/web/` | `/var/www/html` | `ro` | PHP 前端代码 |
| `ganglia-lite/conf/nginx.conf` | `/etc/nginx/conf.d/default.conf` | `ro` | Nginx 配置 |
| `~/ganglia-lite/` | `/var/lib/ganglia-lite` | `rw` | SQLite 数据库 + RRD 文件 (rrdtool 需要读取 RRD 文件进行按需渲染) |

### 说明

- 容器通过 `--user "$(id -u):$(id -g)"` 以当前宿主机用户身份运行，容器内无 root 进程。
- 可以单独挂载 `conf_local.php` 来覆盖默认配置，无需修改源码目录。
- 容器包含 `rrdtool`，用于按需图表渲染。`graph.php` 和 `stacked.php` 直接调用 `rrdtool graph`，从挂载的数据卷中的 RRD 文件生成 PNG 图表。

## RRD 存储模式

RRD 存储模式为 graph.d 模板兼容而设计：

- **Step**：等于 `COLLECT_INTERVAL`（默认 15 秒）
- **Heartbeat**：`8 × step`（默认 120 秒）
- **DS 名称**：`sum`（主机 RRDs），`sum` + `num`（汇总 RRDs）
- **DS 类型**：所有标准指标均为 `GAUGE`

### 默认 RRAs

| RRA | 分辨率 | 行数 | 覆盖时长 |
|---|---|---|---|
| `RRA:AVERAGE:0.5:1:5856` | 1 × step (15秒) | 5856 | ~1 天 |
| `RRA:AVERAGE:0.5:4:20160` | 4 × step (1分钟) | 20160 | 14 天 |
| `RRA:AVERAGE:0.5:40:52704` | 40 × step (10分钟) | 52704 | ~1 年 |

## SQLite 核心表

```sql
clusters        -- 名称，创建时间
hosts           -- 主机标识（=IP），集群，IP，显示名称，操作系统名，发行版，架构，
                -- 启动时间，上次在线时间，状态，失败计数，是否启用
metric_defs     -- 名称，标题，单位，类型，变化率(slope)，分组名，
                -- RRD DS 类型，采集命令，描述
metric_values   -- 主机，指标，数值，时间戳 (最新快照)
counters        -- 主机，指标，时间戳，数值，上次时间戳，上次数值
cluster_summary -- 集群，指标，数值总和，主机数量，平均值，时间戳
```

## 项目结构

```
ganglia-lite/
├── cli/                            # 采集与管理脚本
│   ├── collector.sh                # 阶段一 — SSH 采集 (无锁，可并行)
│   ├── process_db.sh               # 阶段二 — SQLite 数据处理 (flock 保护)
│   ├── process_rrd.sh              # 阶段三 — RRD 生成 (flock 保护)
│   ├── ganglia-lite.sh             # 统一入口 — 内部循环实现秒级采集
│   ├── remote_probe.sh             # 通过 SSH 在远程主机运行
│   ├── init_db.sh                  # SQLite 架构初始化
│   ├── init_rrd.sh                 # RRD 文件创建
│   ├── backup_db.sh                # 带时间锁的 SQLite 备份
│
├── conf/                           # 配置文件
│   ├── ganglia-lite.conf           # 主配置（软链接到 ~/.ganglia-lite.conf）
│   └── nginx.conf                  # Nginx 服务器配置（Docker 只读挂载）
│
├── docker/                         # Docker 部署
│   ├── Dockerfile                  # 自定义镜像：trafex/php-nginx + pdo_sqlite + rrdtool
│   ├── docker_build.sh             # 构建自定义 Docker 镜像
│   └── docker_run.sh               # Docker 启动脚本
│
├── web/                            # PHP 前端 (完全重写)
│   ├── index.php                   # 路由
│   ├── conf.php                    # 配置引导
│   ├── conf_default.php            # 默认配置值
│   ├── conf_local.php.example      # 本地覆盖配置模板
│   ├── data.php                    # 数据层 (SQLite 查询)
│   ├── functions.php               # 工具函数
│   ├── graph.php                   # 按需 rrdtool 图表渲染器
│   ├── stacked.php                 # 堆叠面积图渲染器 (集群视图)
│   ├── graph.d/                    # 复合报告模板
│   │   ├── cpu_report.php
│   │   ├── mem_report.php
│   │   ├── disk_report.php
│   │   ├── network_report.php
│   │   ├── load_report.php
│   │   └── metric.php
│   ├── views/                      # 页面视图
│   │   ├── meta_view.php
│   │   ├── cluster_view.php
│   │   └── host_view.php
│   ├── templates/                  # HTML 代码片段
│   │   ├── header.php
│   │   └── footer.php
│   ├── img/
│   │   └── ganglia-lite.jpg        # 项目 Logo
│   └── css/
│       └── styles.css
│
├── sql/
│   └── schema.sql                  # SQLite 表结构定义
│
├── LICENSE                         # GPL v3
├── README.md
└── README_zh.md
```

## 技术栈

| 组件 | 技术选型 |
|---|---|
| 采集层 | Bash + SSH (并行，使用 ControlMaster) |
| 时序存储 | RRDtool |
| 元数据存储 | SQLite |
| Web 前端 | PHP 8.2+ (PDO_SQLite) |
| 图表渲染 | 按需 PNG（Web 容器内 `rrdtool graph`） |
| 任务调度 | cron |
| 采集机依赖 | bash, ssh, rrdtool, sqlite3 |
| Web 容器依赖 | php 8.2+, nginx, rrdtool |

## 设计原则

- **三阶段流水线，后台并行**：
  - `collector.sh`（阶段一）：SSH 采集，将探针输出写入 spool 目录。
  - `process_db.sh`（阶段二）：注入主机记录，解析 spool 文件，处理数据写入 SQLite。与阶段一串行执行（依赖 spool 文件）。
  - `process_rrd.sh`（阶段三）：从 SQLite 读取指标值，更新 RRD 文件。后台执行，flock 自协调。
  - 阶段 3 在后台运行，允许与下一轮采集重叠。最后一轮迭代中，`wait` 确保所有后台工作完成后才退出。
- **通过 cron 实现秒级采集**：cron 的最小粒度是 1 分钟，但 `COLLECT_INTERVAL` 最低可设为 10 秒。`ganglia-lite.sh` 通过检测自身的 cron 调度（`crontab -l`），将 cron 间隔除以 `COLLECT_INTERVAL` 得到循环次数，在一次 cron 触发内循环执行多轮流水线。单条 `* * * * *` cron 即可实现 15 秒采集，无需额外定时器或守护进程。
- **图表定义单一数据源**：PHP graph.d 模板定义所有图表逻辑（DEF、CDEF、颜色、标签）并供 Web 前端使用。
- **RRD 处理时序，SQLite 处理其他**：让每个工具发挥其所长。
- **`__SummaryInfo__` RRDs 定时生成而非实时查询**：集群/网格汇总由 SQLite 计算后写入 RRD 文件，沿用了熟悉的 __SummaryInfo__ 目录约定。
- **Bash 不在单台主机上重试**：SSH 失败即计入失败次数。连续三次（可配置）则标记为主机下线，下一个周期会自动重试。
- **SQLite 是可重建的**：若损坏，运行 `init_db.sh` 并在一个采集周期后即可恢复。所有历史时序数据都保存在 RRD 文件中。
- **通过时间锁备份**：process_db.sh 每周期检查一次，间隔到期即触发备份。无需额外的 cron 任务。
- **Web 前端完全重写**：Web 界面的视觉设计致敬了 Ganglia 经典的监控界面，所有代码均为全新编写，面向 PHP 8.2+ 且架构清晰。
- **按需生成图表**：
  - **Web 前端（Docker 容器）**：`graph.php` 和 `stacked.php` 通过 `passthru()` 直接调用 `rrdtool graph` 按需渲染 PNG。这种方式提供实时性，直接从挂载的数据卷读取 RRD 文件。


## 安全与隔离

ganglia-lite 采用纵深防御策略。设计上假定 SSH 采集运行在可信的内部网络中，同时在其他各层尽可能缩小攻击面。

### SSH 采集安全

- 专用用户（`SSH_USER=monitor`）+ 密钥认证（`SSH_KEY`），不使用密码。
- `BatchMode=yes` 在无人值守的 cron 执行中禁止交互式提示。
- `ControlMaster=auto` 配合 `ControlPersist=60` 复用 SSH 连接，减少握手开销且不会建立持久隧道。
- 每次 SSH 调用都由 `timeout(1)` + `ConnectTimeout` 双重包裹，限制执行时间，防止在不可达主机上挂起。
- `StrictHostKeyChecking=no` 是针对可信内网的设计选择，适用于主机密钥可能因重装而变化的场景。若存在中间人攻击风险，可设为 `yes` 并单独管理 `known_hosts`。

### 容器隔离

- Docker 容器通过 `docker_run.sh` 中的 `--user "$(id -u):$(id -g)"` 以当前宿主机用户身份运行。Dockerfile 中无 USER 指令，UID/GID 在运行时设置。
- 代码卷以只读挂载（`web/:ro`、`nginx.conf:ro`）。数据卷（`~/ganglia-lite/` → `/var/lib/ganglia-lite`）以读写方式挂载，因为 `rrdtool` 需要访问 RRD 文件进行按需图表渲染。无 `/dev/shm` 挂载。
- 容器包含 `rrdtool`（通过 Dockerfile 中的 `apk add` 安装）。`graph.php` 和 `stacked.php` 通过 `passthru()` 直接调用 `rrdtool graph` 按需生成 PNG。
- `functions.php` 中的 `my_passthru()` 函数包含 `passthru()` 调用，仅供 `graph.php` 和 `stacked.php` 调用 `rrdtool graph` 使用。所有 rrdtool 命令参数均由经过验证的输入构建（白名单标识符、`realpath()` 验证的路径、验证过的数值和十六进制颜色值）。未使用其他 shell 执行函数（`system()`、`exec()`、`shell_exec()`、`proc_open()`）。

### Web 前端安全

- Web 前端（PHP）以只读模式打开 SQLite（`PDO` + `SQLITE_OPEN_READONLY`）；Docker 数据卷为读写挂载，因为 `rrdtool` 需要访问 RRD 文件。所有查询使用预处理语句和参数绑定，SQL 中无字符串拼接。
- `graph.php` 通过 `realpath()` 验证请求路径，防止目录穿越。只有配置的图表目录下的文件会被提供服务。
- 输入校验函数：`filter_identifier()` 白名单 `[A-Za-z0-9._-]`（允许点号以支持 IP 地址，并折叠 `..` 防止路径穿越），`sanitize()` 执行 `strip_tags` + `htmlspecialchars`，`clean_number()` 验证数值输入。graph.d 模板通过 `preg_match` 额外校验十六进制颜色值。
- `conf.php` 设置 `Content-Security-Policy` 头，限制资源仅从同源加载，仅允许内联脚本（表单控件所需），阻止外部脚本、插件对象和页面嵌入。Nginx 在服务器层面强制执行相同的 CSP，包括在静态资源 location 块内（绕过了 Nginx `add_header` 继承限制）。非入口 PHP 文件（`conf_default.php`、`conf_local.php`、`data.php`、`functions.php`、`views/`、`templates/` 目录）在 Nginx 层面直接拒绝 Web 访问。

### 数据流解耦

- 三阶段流水线（collector、process_db、process_rrd）通过文件系统介质（spool 文件、SQLite、RRD 文件）通信，各阶段之间无直接调用。
- **按需生成图表**：容器内 `graph.php`/`stacked.php` 实时渲染。
- 除第一阶段外，每个阶段都由 `flock` 保护，防止并发写入。锁文件位于 tmpfs（`/dev/shm`），I/O 开销极小。
- Spool 传递使用原子重命名（`.tmp` → `.done`），`process_db.sh` 不会读取到不完整的探针输出。

### 文件系统原子性

- 所有写操作（spool 文件）先写入 `.tmp` 文件再通过 `mv` 原子替换。读取方不会看到写了一半的文件。
- 所有 CLI 脚本中设置 `umask 077`，创建的文件仅文件所有者可读。
- 易失性数据（spool）存放在 tmpfs（`/dev/shm`），重启即清除。

### SQLite 保护

- 写事务使用 `BEGIN IMMEDIATE` 预先获取写锁，避免并发访问时的死锁。
- `busy_timeout=5000` 允许在其他进程持锁时优雅重试。
- 备份使用 `VACUUM INTO` 获取一致性快照，由 tmpfs 上的时间锁文件保护。备份文件以 `chmod 0600` 创建。
- 数据库设计为可重建：`init_db.sh` 重建表结构，一个采集周期即可恢复全部数据。历史时序数据保存在 RRD 文件中。

### 网络暴露面

- 入站：仅 Web UI 端口（容器端口 8080，映射到宿主机）。无其他监听服务。
- 出站：仅采集机到被监控主机的 SSH 连接。无 gmetad，无 UDP 组播，无 XML 监听。
- 采集机发起所有连接，被监控主机无需回连。

## 规模评估

### 三阶段流水线吞吐量

阶段 1-2 串行执行（数据依赖）。阶段 3 后台运行并使用 flock 保护，不会阻塞下一轮采集。如果后台阶段仍在运行时下一轮迭代开始，flock 会让新实例立即退出，当前运行继续直到完成。

| 阶段 | 瓶颈 | 200 台 | 500 台 | 1000 台 | 2000 台 |
|---|---|---|---|---|---|
| `collector.sh` (SSH) | 滑动窗口 × 超时上限 | ~2-4s | ~6s | ~10s | ~15s |
| `process_db.sh` (SQLite) | 批量事务 + 速率计算 | ~0.1-0.3s | ~0.5s | ~1s | ~2s |
| `process_rrd.sh` (RRD) | 每指标 rrdtool update | ~3-6s | ~12s | ~25s | ~50s |

由于阶段 3 在后台运行且受 flock 保护，其执行时间不影响数据采集延迟。实际瓶颈为阶段 3（RRD 更新）。

### 按主机数量的容量评估（15秒间隔，PARALLEL_MAX=50）

| 主机数 | 阶段 1-2（阻塞） | 阶段 3（后台） | 说明 |
|---|---|---|---|
| **50** | ~1-2s | 4 核下 15s 内完成 | 所有阶段都在单个间隔内完成 |
| **200** | ~3-5s | 4-8 核 ~10-20s | 采集在 15s 内完成。RRD 更新可能轻微滞后 |
| **500** | ~7s | 4-8 核 ~25-50s | 采集仍在 15s 内完成。RRD 更新独立追赶 |
| **1000** | ~11s | 4-8 核 ~50-100s | 增大 PARALLEL_MAX 到 100+。滑动窗口保证采集在 15s 内完成 |
| **2000** | ~15s | 4-8 核 ~100-200s | 设置 PARALLEL_MAX 为 200+。采集处于 15s 间隔边缘。阶段 3 跨多个周期运行但可无数据丢失地追赶 |

三阶段流水线将 SSH 采集与 RRD 更新解耦。阶段 1-2（时间关键路径）可以轻松处理 1000-2000 台主机。实际瓶颈在于 SSH 采集阶段和可用的并发连接数。阶段 3 独立运行，无数据丢失，延迟自动追回。

## ganglia-lite 与 Ganglia

对于熟悉 Ganglia 的用户，以下是 ganglia-lite 的不同之处。

| | Ganglia | ganglia-lite |
|---|---|---|
| 主机代理 | gmond (C 守护进程) | 无 (通过 SSH) |
| 聚合器 | gmetad (C 守护进程) | 无 (cron + bash) |
| 传输协议 | 基于 UDP 多播/TCP 的 XML | SSH + 标准输出 (stdout) |
| 主机发现 | gmetad TCP 套接字 (8652 端口) | SQLite 查询 |
| Web 前端 | ganglia-web (PHP 5.x, Dwoo) | 完全重写 (PHP 8.2+) |
| 配置变更 | 编辑文件 + 重启守护进程 | 编辑配置文件，无需重启 |
| 依赖项 | C 编译器, libconfuse, librrd, expat, APR | bash, ssh, rrdtool, sqlite3 |
| 规模目标 | 数千台主机 | ~1000-2000 台主机 (15秒间隔，4-8 核) |


## 许可证

[GPL-3.0](https://www.gnu.org/licenses/gpl-3.0.html)
