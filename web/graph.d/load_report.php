<?php declare(strict_types=1);

$is_summary = ($hostname === '');

$load_one_color = $conf['load_one_color'] ?? 'BBBBBB';
$cpu_num_color  = $conf['cpu_num_color']  ?? 'FF0000';
$proc_run_color = $conf['proc_run_color'] ?? '0000FF';

$rrdtool_command = [];

$rrdtool_command[] = '--title';
$rrdtool_command[] = 'Load Average';
$rrdtool_command[] = '--vertical-label';
$rrdtool_command[] = 'Load/Procs';
$rrdtool_command[] = '--lower-limit';
$rrdtool_command[] = '0';

$rrdtool_command[] = 'DEF:load_one=' . $rrd_dir . '/load_one.rrd:sum:AVERAGE';
$rrdtool_command[] = 'DEF:cpu_num=' . $rrd_dir . '/cpu_num.rrd:sum:AVERAGE';
$rrdtool_command[] = 'DEF:proc_run=' . $rrd_dir . '/proc_run.rrd:sum:AVERAGE';

if ($is_summary) {
    $rrdtool_command[] = 'DEF:num=' . $rrd_dir . '/cpu_num.rrd:num:AVERAGE';
    $rrdtool_command[] = 'CDEF:p_load_one=load_one,num,/';
    $rrdtool_command[] = 'CDEF:p_cpu_num=cpu_num,num,/';
    $rrdtool_command[] = 'CDEF:p_proc_run=proc_run,num,/';
}

$plot_prefix = $is_summary ? 'p_' : '';
$report_stats = !empty($conf['graphreport_stats']);

$metrics = [
    ['load_one', '1-min Load', 'AREA',  $load_one_color],
    ['cpu_num',  'CPUs',       'LINE2', $cpu_num_color],
    ['proc_run', 'Running',    'LINE2', $proc_run_color],
];

$sz = $size ?? 'default';

foreach ($metrics as [$name, $label, $graph_type, $color]) {
    $plot_var = $plot_prefix . $name;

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
        $rrdtool_command[] = 'GPRINT:' . $name . '_last: Now\:%7.2lf%s';
        $rrdtool_command[] = 'GPRINT:' . $name . '_min: Min\:%7.2lf%s';
        $rrdtool_command[] = 'GPRINT:' . $name . '_avg: Avg\:%7.2lf%s';
        $rrdtool_command[] = 'GPRINT:' . $name . '_max: Max\:%7.2lf%s\j';
    } else {
        // default: justified alignment, space between swatch and label
        $rrdtool_command[] = $graph_type . ':' . $plot_var . '#' . $color . ':  ' . $label . '\g';
        $rrdtool_command[] = 'VDEF:' . $name . '_last=' . $plot_var . ',LAST';
        $rrdtool_command[] = 'VDEF:' . $name . '_min='  . $plot_var . ',MINIMUM';
        $rrdtool_command[] = 'VDEF:' . $name . '_avg='  . $plot_var . ',AVERAGE';
        $rrdtool_command[] = 'VDEF:' . $name . '_max='  . $plot_var . ',MAXIMUM';
        $rrdtool_command[] = 'GPRINT:' . $name . '_last: Now\:%5.2lf';
        $rrdtool_command[] = 'GPRINT:' . $name . '_min: Min\:%5.2lf';
        $rrdtool_command[] = 'GPRINT:' . $name . '_avg: Avg\:%5.2lf';
        $rrdtool_command[] = 'GPRINT:' . $name . '_max: Max\:%5.2lf\j';
    }
}
