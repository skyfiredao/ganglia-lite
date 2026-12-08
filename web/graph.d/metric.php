<?php declare(strict_types=1);

$is_summary = ($hostname === '');

$get_color = static function (string $key) use ($conf): string {
    $val = $conf[$key] ?? '';
    return (is_string($val) && preg_match('/^[0-9a-fA-F]{6}$/', $val)) ? $val : '555555';
};

$metric_color = $get_color('default_metric_color');
$plot_var = $is_summary ? 'per_node' : 'sum';

$rrdtool_command = [];

$rrdtool_command[] = '--title';
$metric_title = str_replace('_', ' ', $metric_name);
$metric_title = preg_replace_callback('/\b(cpu|gpu|io)\b/i', fn($m) => strtoupper($m[1]), $metric_title);
$metric_title = ucfirst($metric_title);
$rrdtool_command[] = $metric_title;
$rrdtool_command[] = '--lower-limit';
$rrdtool_command[] = '0';

$rrdtool_command[] = 'DEF:sum=' . $rrd_dir . '/' . $metric_name . '.rrd:sum:AVERAGE';

if ($is_summary) {
    $rrdtool_command[] = 'DEF:num=' . $rrd_dir . '/' . $metric_name . '.rrd:num:AVERAGE';
    $rrdtool_command[] = 'CDEF:per_node=sum,num,/';
}

$sz = $size ?? 'default';

if ($sz === 'small') {
    $rrdtool_command[] = 'AREA:' . $plot_var . '#' . $metric_color;
} elseif ($sz === 'xlarge') {
    $rrdtool_command[] = 'AREA:' . $plot_var . '#' . $metric_color . ':  ' . $metric_name . '\g';
    $rrdtool_command[] = 'VDEF:sum_last=' . $plot_var . ',LAST';
    $rrdtool_command[] = 'VDEF:sum_min='  . $plot_var . ',MINIMUM';
    $rrdtool_command[] = 'VDEF:sum_avg='  . $plot_var . ',AVERAGE';
    $rrdtool_command[] = 'VDEF:sum_max='  . $plot_var . ',MAXIMUM';
    $rrdtool_command[] = 'GPRINT:sum_last: Now\:%7.2lf%s';
    $rrdtool_command[] = 'GPRINT:sum_min: Min\:%7.2lf%s';
    $rrdtool_command[] = 'GPRINT:sum_avg: Avg\:%7.2lf%s';
    $rrdtool_command[] = 'GPRINT:sum_max: Max\:%7.2lf%s\j';
} else {
    $rrdtool_command[] = 'AREA:' . $plot_var . '#' . $metric_color . ':  ' . $metric_name . '\g';
    $rrdtool_command[] = 'VDEF:sum_last=' . $plot_var . ',LAST';
    $rrdtool_command[] = 'VDEF:sum_min='  . $plot_var . ',MINIMUM';
    $rrdtool_command[] = 'VDEF:sum_avg='  . $plot_var . ',AVERAGE';
    $rrdtool_command[] = 'VDEF:sum_max='  . $plot_var . ',MAXIMUM';
    $rrdtool_command[] = 'GPRINT:sum_last: Now\:%7.2lf%s';
    $rrdtool_command[] = 'GPRINT:sum_min: Min\:%7.2lf%s';
    $rrdtool_command[] = 'GPRINT:sum_avg: Avg\:%7.2lf%s';
    $rrdtool_command[] = 'GPRINT:sum_max: Max\:%7.2lf%s\j';
}
