<?php declare(strict_types=1);
/**
 * ganglia-lite/web/stacked.php
 *
 * Generates a stacked area PNG graph for the load_one metric across all
 * up hosts in a cluster, calling rrdtool directly (no pre-generated files).
 *
 * Query parameters:
 *   c  - cluster name
 *   m  - metric name (accepted but ignored; always uses load_one)
 *   r  - time range key (hour/day/week/month/year)
 *
 * Ported from the original ganglia-web stacked.php, adapted for ganglia-lite:
 *   - filter_identifier() instead of sanitize()/htmlentities()
 *   - GangliaData class instead of retrieve_metrics_cache()
 *   - No session_start(), no Dwoo, no global variable soup
 */

require_once __DIR__ . '/conf.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/data.php';

// ---------------------------------------------------------------------------
// Output a 1×1 transparent PNG (error / no-data fallback)
// ---------------------------------------------------------------------------
function stacked_transparent_png(): never
{
    header('Content-Type: image/png');
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO2Z5WQAAAAASUVORK5CYII=');
    echo ($png !== false ? $png : '');
    exit;
}

// ---------------------------------------------------------------------------
// Read and sanitise query parameters
// ---------------------------------------------------------------------------
function stacked_qs(string $key): ?string
{
    if (!isset($_GET[$key])) {
        return null;
    }
    $v = filter_var($_GET[$key], FILTER_UNSAFE_RAW, FILTER_NULL_ON_FAILURE);
    if (!is_string($v)) {
        return null;
    }
    $v = trim($v);
    return $v === '' ? null : $v;
}

$cluster = filter_identifier(stacked_qs('c')) ?? (string) ($conf['cluster_name'] ?? 'default');
// metric parameter accepted but always forced to load_one
$range   = filter_identifier(stacked_qs('r')) ?? (string) ($conf['default_time_range'] ?? 'hour');

// ---------------------------------------------------------------------------
// Resolve hosts
// ---------------------------------------------------------------------------
$db_path = (string) ($conf['sqlite_db'] ?? '/var/lib/ganglia-lite/state.db');
$gdata   = new GangliaData($db_path);

$hosts_data = $gdata->get_hosts($cluster);
$hosts_up   = array_keys($hosts_data['up'] ?? []);
sort($hosts_up);

if ($hosts_up === []) {
    stacked_transparent_png();
}

// ---------------------------------------------------------------------------
// Resolve and validate RRD paths
// ---------------------------------------------------------------------------
$rrds_root = rtrim((string) ($conf['rrds'] ?? '/var/lib/ganglia-lite/rrds'), '/');
$real_rrds = realpath($rrds_root);
if ($real_rrds === false) {
    stacked_transparent_png();
}

$valid_hosts = [];
$valid_rrds  = [];

foreach ($hosts_up as $host) {
    $rrd_path = $rrds_root . '/' . $cluster . '/' . $host . '/load_one.rrd';
    $real_rrd = realpath($rrd_path);
    // Security: must resolve and must be under $real_rrds
    if ($real_rrd === false) {
        continue;
    }
    if (!str_starts_with($real_rrd . '/', $real_rrds . '/')) {
        continue;
    }
    if (!is_file($real_rrd)) {
        continue;
    }
    $valid_hosts[] = $host;
    $valid_rrds[]  = $real_rrd;
}

if ($valid_hosts === []) {
    stacked_transparent_png();
}

// ---------------------------------------------------------------------------
// Build rrdtool command
// ---------------------------------------------------------------------------
$rrdtool_bin  = escapeshellcmd((string) ($conf['rrdtool'] ?? '/usr/bin/rrdtool'));
$time_ranges  = $conf['time_ranges'] ?? [
    'hour'  => 3600,
    '2hr'   => 7200,
    '4hr'   => 14400,
    'day'   => 86400,
    'week'  => 604800,
    'month' => 2419200,
    'year'  => 31449600,
];
$range_seconds = (int) ($time_ranges[$range] ?? 3600);
$num_hosts     = count($valid_hosts);

$title = escapeshellarg($cluster . ' aggregated load_one last ' . $range);

$cmd  = $rrdtool_bin . ' graph -';
$cmd .= ' --start -' . $range_seconds . 's';
$cmd .= ' --end now';
$cmd .= ' --width 700';
$cmd .= ' --height 300';
$cmd .= ' --title ' . $title;
$cmd .= ' --lower-limit 0';
$cmd .= ' -E';

// DEF and VDEF for each host
foreach ($valid_rrds as $idx => $rrd) {
    $cmd .= ' ' . escapeshellarg('DEF:a' . $idx . '=' . $rrd . ':sum:AVERAGE');
    $cmd .= ' ' . escapeshellarg('VDEF:l' . $idx . '=a' . $idx . ',LAST');
}

// CDEF: total = sum of all host values (ADDNAN handles unknown/NaN gracefully)
// Build: CDEF:total=a0,a1,ADDNAN,a2,ADDNAN,...
if ($num_hosts === 1) {
    $total_expr = 'a0';
} else {
    $total_expr = 'a0,a1,ADDNAN';
    for ($i = 2; $i < $num_hosts; $i++) {
        $total_expr .= ',a' . $i . ',ADDNAN';
    }
}
$cmd .= ' ' . escapeshellarg('CDEF:total=' . $total_expr);

// CDEF: last_total = sum of all LAST values (use VDEF-based CDEF)
// Build via: CDEF:last_total=l0,POP,0,l0,ADDNAN,l1,ADDNAN,...  — original ganglia pattern
// We replicate: last_total = 0 + l0 + l1 + ... (all LASTed, using VDEF scalars via CDEF trick)
// Ganglia original: CDEF:last_total=total,POP,0,l0,ADDNAN,...
if ($num_hosts === 1) {
    $last_total_expr = 'total,POP,0,l0,ADDNAN';
} else {
    $last_total_expr = 'total,POP,0,l0,ADDNAN';
    for ($i = 1; $i < $num_hosts; $i++) {
        $last_total_expr .= ',l' . $i . ',ADDNAN';
    }
}
$cmd .= ' ' . escapeshellarg('CDEF:last_total=' . $last_total_expr);

// mean and last_mean
$cmd .= ' ' . escapeshellarg('CDEF:mean=total,' . $num_hosts . ',/');
$cmd .= ' ' . escapeshellarg('CDEF:last_mean=last_total,' . $num_hosts . ',/');

// AREA / STACK with per-host colors
foreach ($valid_hosts as $idx => $host) {
    $color = ($idx === 0) ? get_col(0.0) : get_col((float) $idx / (1 + $num_hosts));
    if ($idx === 0) {
        $cmd .= ' ' . escapeshellarg('AREA:a' . $idx . '#' . $color . ':  ' . $host . ' ');
    } else {
        $cmd .= ' ' . escapeshellarg('STACK:a' . $idx . '#' . $color . ':  ' . $host . ' ');
    }
}

// Summary GPRINT lines
$cmd .= ' ' . escapeshellarg('COMMENT:\j');
$cmd .= ' ' . escapeshellarg('GPRINT:total:AVERAGE:Avg Total\: %5.2lf');
$cmd .= ' ' . escapeshellarg('GPRINT:last_total:LAST:Current Total\: %5.2lf\c');
$cmd .= ' ' . escapeshellarg('GPRINT:mean:AVERAGE:Avg Average\: %5.2lf');
$cmd .= ' ' . escapeshellarg('GPRINT:last_mean:AVERAGE:Current Average\: %5.2lf\c');

// ---------------------------------------------------------------------------
// Output PNG
// ---------------------------------------------------------------------------
header('Content-Type: image/png');
header('Cache-Control: no-cache');

my_passthru($cmd);
exit;
