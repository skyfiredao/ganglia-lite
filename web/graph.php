<?php declare(strict_types=1);
/**
 * ganglia-lite/web/graph.php
 *
 * Generates a PNG graph on demand by calling rrdtool directly,
 * following the same design as the original ganglia-web graph.php.
 *
 * Query parameters:
 *   c  - cluster name
 *   h  - hostname (IP); omit for cluster __SummaryInfo__
 *   g  - composite report name  (e.g. cpu_report, mem_report)
 *   m  - single metric name     (e.g. load_one, bytes_in)
 *   r  - time range key         (e.g. hour, day, week)
 *   z  - graph size key         (e.g. small, default, xlarge)
 *
 * Exactly one of g or m must be provided.
 */

require_once __DIR__ . '/conf.php';
require_once __DIR__ . '/functions.php';

// ---------------------------------------------------------------------------
// Output a 1×1 transparent PNG on error
// ---------------------------------------------------------------------------
function output_transparent_png(?int $httpCode = null): never
{
    if ($httpCode !== null) {
        http_response_code($httpCode);
    }
    header('Content-Type: image/png');
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO2Z5WQAAAAASUVORK5CYII=');
    echo ($png !== false ? $png : '');
    exit;
}

// ---------------------------------------------------------------------------
// Read and sanitise query parameters
// ---------------------------------------------------------------------------
function qs(?string $key): ?string
{
    if ($key === null || !isset($_GET[$key])) {
        return null;
    }
    $v = filter_var($_GET[$key], FILTER_UNSAFE_RAW, FILTER_NULL_ON_FAILURE);
    if (!is_string($v)) {
        return null;
    }
    $v = trim($v);
    return $v === '' ? null : $v;
}

$cluster  = filter_identifier(qs('c')) ?? (string) ($conf['cluster_name'] ?? 'default');
$hostname = filter_identifier(qs('h'));
$report   = filter_identifier(qs('g'));
$metric   = filter_identifier(qs('m'));
$range    = filter_identifier(qs('r')) ?? (string) ($conf['default_time_range'] ?? 'hour');
$sizeKey  = filter_identifier(qs('z')) ?? (string) ($conf['default_graph_size'] ?? 'default');

if ($report === null && $metric === null) {
    output_transparent_png(400);
}

// ---------------------------------------------------------------------------
// Resolve RRD directory
// ---------------------------------------------------------------------------
$rrds_root = rtrim((string) ($conf['rrds'] ?? '/var/lib/ganglia-lite/rrds'), '/');
$host_dir  = ($hostname !== null) ? $hostname : '__SummaryInfo__';
$rrd_dir   = $rrds_root . '/' . $cluster . '/' . $host_dir;

// Security: ensure rrd_dir stays under rrds root
$real_rrds = realpath($rrds_root);
$real_rrd  = realpath($rrd_dir);
if ($real_rrds === false || $real_rrd === false
    || !str_starts_with($real_rrd . '/', $real_rrds . '/')) {
    output_transparent_png(404);
}
$rrd_dir = $real_rrd;

// ---------------------------------------------------------------------------
// Load graph.d template → build $rrdtool_command[]
// ---------------------------------------------------------------------------
$graphdir = rtrim((string) ($conf['graphdir'] ?? __DIR__ . '/graph.d'), '/');

$rrdtool_command = [];

$size = $sizeKey;  // make $size available to graph.d templates

if ($report !== null) {
    $tpl = $graphdir . '/' . $report . '.php';
    if (!is_file($tpl)) {
        output_transparent_png(404);
    }
    include $tpl;
} else {
    $metric_name = (string) $metric;
    $tpl = $graphdir . '/metric.php';
    if (!is_file($tpl)) {
        output_transparent_png(404);
    }
    include $tpl;
}

if (!is_array($rrdtool_command) || $rrdtool_command === []) {
    output_transparent_png(500);
}

// ---------------------------------------------------------------------------
// Resolve graph dimensions
// ---------------------------------------------------------------------------
$graph_sizes = $conf['graph_sizes'] ?? [
    'small'   => ['width' => 130, 'height' => 40],
    'default' => ['width' => 400, 'height' => 100],
    'xlarge'  => ['width' => 600, 'height' => 200],
];

$size_cfg = $graph_sizes[$sizeKey] ?? $graph_sizes['default'];
$width    = (int) ($size_cfg['width']  ?? 400);
$height   = (int) ($size_cfg['height'] ?? 100);

$time_ranges = $conf['time_ranges'] ?? [
    'hour'  => 3600,   '2hr' => 7200,  '4hr' => 14400,
    'day'   => 86400,  'week' => 604800, 'month' => 2419200, 'year' => 31449600,
];
$range_seconds = (int) ($time_ranges[$range] ?? 3600);

// ---------------------------------------------------------------------------
// Build rrdtool command string
// ---------------------------------------------------------------------------
$rrdtool_bin = escapeshellcmd((string) ($conf['rrdtool'] ?? '/usr/bin/rrdtool'));

$cmd = $rrdtool_bin . ' graph -';
$cmd .= ' --start -' . $range_seconds . 's';
$cmd .= ' --end now';
$cmd .= ' --width '  . $width;
$cmd .= ' --height ' . $height;
$cmd .= ' --imgformat PNG';

if (!empty($conf['rrdtool_slope_mode'])) {
    $cmd .= ' -E';
}

$collect_interval = (int) ($conf['collect_interval'] ?? 15);
if ($collect_interval > 0) {
    $cmd .= ' --step ' . $collect_interval;
}

foreach ($rrdtool_command as $arg) {
    $cmd .= ' ' . escapeshellarg((string) $arg);
}

// ---------------------------------------------------------------------------
// Execute and stream PNG
// ---------------------------------------------------------------------------
header('Content-Type: image/png');
header('Cache-Control: no-cache');

my_passthru($cmd);
exit;
