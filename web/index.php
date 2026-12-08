<?php declare(strict_types=1);

require_once __DIR__ . '/conf.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/data.php';

$cluster  = filter_identifier(isset($_GET['c']) ? trim((string) $_GET['c']) : null) ?? '';
$hostname = filter_identifier(isset($_GET['h']) ? trim((string) $_GET['h']) : null) ?? '';
$metric   = filter_identifier(isset($_GET['m']) ? trim((string) $_GET['m']) : null) ?? ($conf['default_metric'] ?? 'load_one');
$range    = isset($_GET['r']) ? trim((string) $_GET['r']) : ($conf['default_time_range'] ?? 'hour');
$sort     = isset($_GET['s']) ? trim((string) $_GET['s']) : 'by name';
$size     = 'default';

$valid_ranges = array_keys($conf['time_ranges'] ?? []);
if (!in_array($range, $valid_ranges, true)) {
    $range = $conf['default_time_range'] ?? 'hour';
}

$valid_sorts = ['ascending', 'descending', 'by name', 'by hosts up', 'by hosts down'];
if (!in_array($sort, $valid_sorts, true)) {
    $sort = 'by name';
}

if ($cluster !== '' && $hostname !== '') {
    $context = 'host';
    $gdata = ganglia_data();
    $host_display = $hostname;
    $host_info_brief = $gdata->get_host_info($cluster, $hostname);
    if ($host_info_brief !== null && ($host_info_brief['DISPLAY_NAME'] ?? '') !== '') {
        $host_display = $host_info_brief['DISPLAY_NAME'];
    }
    $title   = h($host_display) . ' Host Report';
} elseif ($cluster !== '') {
    $context = 'cluster';
    $title   = h($cluster) . ' Cluster Report';
    $gdata = ganglia_data();
    // Build metric picker list early so header.php can render the Metric dropdown
    $rrds_root   = rtrim((string) ($conf['rrds'] ?? '/var/lib/ganglia-lite/rrds'), '/');
    $summary_dir = $rrds_root . '/' . $cluster . '/__SummaryInfo__';
    $picker_metrics = [];
    if (is_dir($summary_dir)) {
        $rrd_files = glob($summary_dir . '/*.rrd') ?: [];
        $skip = ['cpu_num', 'proc_total', 'proc_run', 'boottime'];
        foreach ($rrd_files as $f) {
            $m = basename($f, '.rrd');
            if (!in_array($m, $skip, true)) {
                $picker_metrics[] = $m;
            }
        }
        sort($picker_metrics);
    }
} else {
    $context = 'meta';
    $title   = 'ganglia-lite Grid Report';
    $gdata = ganglia_data();
}

include __DIR__ . '/templates/header.php';

switch ($context) {
    case 'meta':
        include __DIR__ . '/views/meta_view.php';
        break;
    case 'cluster':
        include __DIR__ . '/views/cluster_view.php';
        break;
    case 'host':
        include __DIR__ . '/views/host_view.php';
        break;
}

include __DIR__ . '/templates/footer.php';
