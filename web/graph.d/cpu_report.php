<?php declare(strict_types=1);

/**
 * CPU composite report — included by graph.php / stacked.php.
 *
 * Required variables injected by the caller:
 *   string $rrd_dir   — path to the host or __SummaryInfo__ RRD directory
 *   string $hostname  — host name, or '' in cluster-summary context
 *   array  $conf      — full config array
 *
 * Produces: array $rrdtool_command (merged with $rrd_options by graph.php).
 */

$is_summary = ($hostname === '');

$cpu_color = static function (string $key) use ($conf): string {
    $val = $conf[$key] ?? '';
    return (is_string($val) && preg_match('/^[0-9a-fA-F]{6}$/', $val)) ? $val : '888888';
};

$colors = [
    'cpu_user'   => $cpu_color('cpu_user_color'),
    'cpu_nice'   => $cpu_color('cpu_nice_color'),
    'cpu_system' => $cpu_color('cpu_system_color'),
    'cpu_wio'    => $cpu_color('cpu_wio_color'),
    'cpu_steal'  => $cpu_color('cpu_steal_color'),
    'cpu_sintr'  => $cpu_color('cpu_sintr_color'),
    'cpu_idle'   => $cpu_color('cpu_idle_color'),
];

$metrics = [
    ['cpu_user',   'User',   'AREA'],
    ['cpu_nice',   'Nice',   'STACK'],
    ['cpu_system', 'System', 'STACK'],
    ['cpu_wio',    'Wait',   'STACK'],
    ['cpu_steal',  'Steal',  'STACK'],
    ['cpu_sintr',  'Sintr',  'STACK'],
    ['cpu_idle',   'Idle',   'STACK'],
];

$plot_prefix = $is_summary ? 'p_' : '';

$rrdtool_command = [];

$rrdtool_command[] = '--title';
$rrdtool_command[] = 'CPU Usage';
$rrdtool_command[] = '--vertical-label';
$rrdtool_command[] = 'Percent';
$rrdtool_command[] = '--upper-limit';
$rrdtool_command[] = '100';
$rrdtool_command[] = '--lower-limit';
$rrdtool_command[] = '0';
$rrdtool_command[] = '--rigid';

foreach ($metrics as [$name, , ]) {
    $rrdtool_command[] = 'DEF:' . $name . '=' . $rrd_dir . '/' . $name . '.rrd:sum:AVERAGE';
}

if ($is_summary) {
    // num DS only exists in __SummaryInfo__ RRDs; used to average across cluster nodes
    $rrdtool_command[] = 'DEF:num=' . $rrd_dir . '/cpu_user.rrd:num:AVERAGE';
    foreach ($metrics as [$name, , ]) {
        $rrdtool_command[] = 'CDEF:p_' . $name . '=' . $name . ',num,/';
    }
}

$report_stats = !empty($conf['graphreport_stats']);

$sz = $size ?? 'default';

foreach ($metrics as [$name, $label, $graph_type]) {
    $plot_var = $plot_prefix . $name;
    $color    = $colors[$name];

    if ($sz === 'small') {
        // small: no label, no GPRINT — most compact
        $rrdtool_command[] = $graph_type . ':' . $plot_var . '#' . $color;
    } elseif ($sz === 'xlarge') {
        // xlarge: detailed GPRINT with wider format, left-aligned
        $rrdtool_command[] = $graph_type . ':' . $plot_var . '#' . $color . ':  ' . $label . '\g';
        $rrdtool_command[] = 'VDEF:' . $name . '_last=' . $plot_var . ',LAST';
        $rrdtool_command[] = 'VDEF:' . $name . '_min='  . $plot_var . ',MINIMUM';
        $rrdtool_command[] = 'VDEF:' . $name . '_avg='  . $plot_var . ',AVERAGE';
        $rrdtool_command[] = 'VDEF:' . $name . '_max='  . $plot_var . ',MAXIMUM';
        $rrdtool_command[] = 'GPRINT:' . $name . '_last: Now\:%7.2lf%%';
        $rrdtool_command[] = 'GPRINT:' . $name . '_min: Min\:%7.2lf%%';
        $rrdtool_command[] = 'GPRINT:' . $name . '_avg: Avg\:%7.2lf%%';
        $rrdtool_command[] = 'GPRINT:' . $name . '_max: Max\:%7.2lf%%\j';
    } else {
        // default: justified alignment, space between swatch and label
        $rrdtool_command[] = $graph_type . ':' . $plot_var . '#' . $color . ':  ' . $label . '\g';
        $rrdtool_command[] = 'VDEF:' . $name . '_last=' . $plot_var . ',LAST';
        $rrdtool_command[] = 'VDEF:' . $name . '_min='  . $plot_var . ',MINIMUM';
        $rrdtool_command[] = 'VDEF:' . $name . '_avg='  . $plot_var . ',AVERAGE';
        $rrdtool_command[] = 'VDEF:' . $name . '_max='  . $plot_var . ',MAXIMUM';
        $rrdtool_command[] = 'GPRINT:' . $name . '_last: Now\:%5.1lf%%';
        $rrdtool_command[] = 'GPRINT:' . $name . '_min: Min\:%5.1lf%%';
        $rrdtool_command[] = 'GPRINT:' . $name . '_avg: Avg\:%5.1lf%%';
        $rrdtool_command[] = 'GPRINT:' . $name . '_max: Max\:%5.1lf%%\j';
    }
}
