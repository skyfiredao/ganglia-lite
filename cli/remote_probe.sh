#!/usr/bin/env bash
set -uo pipefail

# CPU from /proc/stat (aggregate "cpu " line)
if [[ -r /proc/stat ]]; then
  read -r cpu_line < <(awk '/^cpu / {print; exit}' /proc/stat)
  set -- $cpu_line
  # $1=cpu $2=user $3=nice $4=system $5=idle $6=iowait $7=irq $8=softirq $9=steal
  echo "cpu_user_jiffies=${2:-0}"
  echo "cpu_nice_jiffies=${3:-0}"
  echo "cpu_system_jiffies=${4:-0}"
  echo "cpu_idle_jiffies=${5:-0}"
  echo "cpu_wio_jiffies=${6:-0}"
  echo "cpu_steal_jiffies=${9:-0}"
  echo "cpu_sintr_jiffies=${8:-0}"
fi

# Memory from /proc/meminfo
if [[ -r /proc/meminfo ]]; then
  awk '
    /^MemTotal:/     { mem_total=$2 }
    /^MemFree:/      { mem_free=$2 }
    /^Cached:/       { mem_cached=$2 }
    /^Buffers:/      { mem_buffers=$2 }
    /^MemAvailable:/ { mem_available=$2 }
    /^Shmem:/        { mem_shared=$2 }
    /^SwapTotal:/    { swap_total=$2 }
    /^SwapFree:/     { swap_free=$2 }
    END {
      print "mem_total="     (mem_total+0)
      print "mem_free="      (mem_free+0)
      print "mem_cached="    (mem_cached+0)
      print "mem_buffers="   (mem_buffers+0)
      print "mem_available=" (mem_available+0)
      print "mem_shared="    (mem_shared+0)
      print "swap_total="    (swap_total+0)
      print "swap_free="     (swap_free+0)
    }
  ' /proc/meminfo
fi

# Load from /proc/loadavg
if [[ -r /proc/loadavg ]]; then
  awk '{
    split($4, procs, "/")
    print "load_one="    $1
    print "load_five="   $2
    print "load_fifteen=" $3
    print "proc_run="    procs[1]
    print "proc_total="  procs[2]
  }' /proc/loadavg
fi

# Network from /proc/net/dev (sum all except lo)
if [[ -r /proc/net/dev ]]; then
  awk '
    NR > 2 {
      gsub(/:/, " ")
      iface=$1
      if (iface == "lo") next
      rx_bytes   += $2
      rx_packets += $3
      tx_bytes   += $10
      tx_packets += $11
    }
    END {
      print "net_bytes_in="  (rx_bytes+0)
      print "net_bytes_out=" (tx_bytes+0)
      print "net_pkts_in="   (rx_packets+0)
      print "net_pkts_out="  (tx_packets+0)
    }
  ' /proc/net/dev
fi

# Disk from df -Pl (local filesystems, exclude tmpfs/devtmpfs)
df -Pl 2>/dev/null | awk '
  NR == 1 { next }
  /^tmpfs|^devtmpfs/ { next }
  {
    # df -Pl columns: Filesystem 1K-blocks Used Available Use% Mounted
    total_kb  += $2
    free_kb   += $4
    use_pct    = $5
    gsub(/%/, "", use_pct)
    if (use_pct+0 > max_use) max_use = use_pct+0
  }
  END {
    print "disk_total=" int(total_kb / 1024 / 1024)
    print "disk_free="  int(free_kb  / 1024 / 1024)
    print "part_max_used=" max_use
  }
'

# System info
if [[ -r /proc/stat ]]; then
  awk '/^btime / {print "boottime=" $2; exit}' /proc/stat
fi

echo "os_name=$(uname -s)"

if [[ -r /etc/os-release ]]; then
  pretty=$(awk -F= '/^PRETTY_NAME=/ {gsub(/"/, "", $2); print $2; exit}' /etc/os-release)
  echo "os_release=${pretty:-$(uname -r)}"
else
  echo "os_release=$(uname -r)"
fi

echo "machine_type=$(uname -m)"

if command -v nproc >/dev/null 2>&1; then
  echo "cpu_num=$(nproc)"
elif [[ -r /proc/cpuinfo ]]; then
  echo "cpu_num=$(grep -c '^processor' /proc/cpuinfo)"
else
  echo "cpu_num=1"
fi
