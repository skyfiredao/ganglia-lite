<?php declare(strict_types=1);

$is_summary = ($hostname === '');

$net_in_color  = $conf['network_in_color']  ?? '33cc33';
$net_out_color = $conf['network_out_color'] ?? '5555cc';

$rrdtool_command = [];

$rrdtool_command[] = '--title';
$rrdtool_command[] = 'Network Traffic';
$rrdtool_command[] = '--vertical-label';
$rrdtool_command[] = 'Bytes/sec';
$rrdtool_command[] = '--base';
$rrdtool_command[] = '1024';
$rrdtool_command[] = '--lower-limit';
$rrdtool_command[] = '0';

$rrdtool_command[] = 'DEF:bytes_in=' . $rrd_dir . '/bytes_in.rrd:sum:AVERAGE';
$rrdtool_command[] = 'DEF:bytes_out=' . $rrd_dir . '/bytes_out.rrd:sum:AVERAGE';

if ($is_summary) {
    $rrdtool_command[] = 'DEF:num=' . $rrd_dir . '/bytes_in.rrd:num:AVERAGE';
    $rrdtool_command[] = 'CDEF:p_bytes_in=bytes_in,num,/';
    $rrdtool_command[] = 'CDEF:p_bytes_out=bytes_out,num,/';
}

$plot_prefix = $is_summary ? 'p_' : '';
$report_stats = !empty($conf['graphreport_stats']);

$sz = $size ?? 'default';

$net_series = [
    ['bytes_in',  'in',  'In',  $net_in_color],
    ['bytes_out', 'out', 'Out', $net_out_color],
];

foreach ($net_series as [$metric_key, $short, $label, $color]) {
    $v = $plot_prefix . $metric_key;

    if ($sz === 'small') {
        $rrdtool_command[] = 'LINE2:' . $v . '#' . $color;
    } elseif ($sz === 'xlarge') {
        $rrdtool_command[] = 'LINE2:' . $v . '#' . $color . ':  ' . $label . '\g';
        $rrdtool_command[] = 'VDEF:' . $short . '_last=' . $v . ',LAST';
        $rrdtool_command[] = 'VDEF:' . $short . '_min='  . $v . ',MINIMUM';
        $rrdtool_command[] = 'VDEF:' . $short . '_avg='  . $v . ',AVERAGE';
        $rrdtool_command[] = 'VDEF:' . $short . '_max='  . $v . ',MAXIMUM';
        $rrdtool_command[] = 'GPRINT:' . $short . '_last: Now\:%7.2lf%s';
        $rrdtool_command[] = 'GPRINT:' . $short . '_min: Min\:%7.2lf%s';
        $rrdtool_command[] = 'GPRINT:' . $short . '_avg: Avg\:%7.2lf%s';
        $rrdtool_command[] = 'GPRINT:' . $short . '_max: Max\:%7.2lf%s\j';
    } else {
        $rrdtool_command[] = 'LINE2:' . $v . '#' . $color . ':  ' . $label . '\g';
        $rrdtool_command[] = 'VDEF:' . $short . '_last=' . $v . ',LAST';
        $rrdtool_command[] = 'VDEF:' . $short . '_min='  . $v . ',MINIMUM';
        $rrdtool_command[] = 'VDEF:' . $short . '_avg='  . $v . ',AVERAGE';
        $rrdtool_command[] = 'VDEF:' . $short . '_max='  . $v . ',MAXIMUM';
        $rrdtool_command[] = 'GPRINT:' . $short . '_last:   Now\:%6.1lf%s';
        $rrdtool_command[] = 'GPRINT:' . $short . '_min: Min\:%6.1lf%s';
        $rrdtool_command[] = 'GPRINT:' . $short . '_avg: Avg\:%6.1lf%s';
        $rrdtool_command[] = 'GPRINT:' . $short . '_max: Max\:%6.1lf%s\j';
    }
}
