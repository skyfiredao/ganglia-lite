<?php declare(strict_types=1);

$is_summary = ($hostname === '');

$disk_used_color = $conf['disk_used_color'] ?? '5555cc';
$disk_free_color = $conf['disk_free_color'] ?? 'f0ffc0';

// 1073741824 = 1024^3: converts GB stored in RRD to bytes for display
$gmultiplier = 1073741824;

$rrdtool_command = [];

$rrdtool_command[] = '--title';
$rrdtool_command[] = 'Disk Space Usage';
$rrdtool_command[] = '--vertical-label';
$rrdtool_command[] = 'Bytes';
$rrdtool_command[] = '--base';
$rrdtool_command[] = '1024';
$rrdtool_command[] = '--lower-limit';
$rrdtool_command[] = '0';

$rrdtool_command[] = 'DEF:disk_total=' . $rrd_dir . '/disk_total.rrd:sum:AVERAGE';
$rrdtool_command[] = 'DEF:disk_free=' . $rrd_dir . '/disk_free.rrd:sum:AVERAGE';

if ($is_summary) {
    $rrdtool_command[] = 'DEF:num=' . $rrd_dir . '/disk_total.rrd:num:AVERAGE';
    $rrdtool_command[] = 'CDEF:p_disk_total=disk_total,num,/';
    $rrdtool_command[] = 'CDEF:p_disk_free=disk_free,num,/';
}

$src_total = $is_summary ? 'p_disk_total' : 'disk_total';
$src_free  = $is_summary ? 'p_disk_free'  : 'disk_free';

$rrdtool_command[] = 'CDEF:disk_used=' . $src_total . ',' . $src_free . ',-';
$rrdtool_command[] = 'CDEF:disk_used_bytes=disk_used,' . $gmultiplier . ',*';
$rrdtool_command[] = 'CDEF:disk_free_bytes=' . $src_free . ',' . $gmultiplier . ',*';
$rrdtool_command[] = 'CDEF:disk_total_bytes=' . $src_total . ',' . $gmultiplier . ',*';

$report_stats = !empty($conf['graphreport_stats']);

$layers = [
    ['disk_used_bytes',  'Used',  'AREA',  $disk_used_color],
    ['disk_free_bytes',  'Free',  'STACK', $disk_free_color],
    ['disk_total_bytes', 'Total', 'LINE2', '000000'],
];

$sz = $size ?? 'default';

foreach ($layers as [$var, $label, $graph_type, $color]) {
    $short = str_replace('_bytes', '', $var);

    if ($sz === 'small') {
        $rrdtool_command[] = $graph_type . ':' . $var . '#' . $color;
    } elseif ($sz === 'xlarge') {
        $rrdtool_command[] = $graph_type . ':' . $var . '#' . $color . ':  ' . $label . '\g';
        $rrdtool_command[] = 'VDEF:' . $short . '_last=' . $var . ',LAST';
        $rrdtool_command[] = 'VDEF:' . $short . '_min='  . $var . ',MINIMUM';
        $rrdtool_command[] = 'VDEF:' . $short . '_avg='  . $var . ',AVERAGE';
        $rrdtool_command[] = 'VDEF:' . $short . '_max='  . $var . ',MAXIMUM';
        $rrdtool_command[] = 'GPRINT:' . $short . '_last: Now\:%7.2lf%s';
        $rrdtool_command[] = 'GPRINT:' . $short . '_min: Min\:%7.2lf%s';
        $rrdtool_command[] = 'GPRINT:' . $short . '_avg: Avg\:%7.2lf%s';
        $rrdtool_command[] = 'GPRINT:' . $short . '_max: Max\:%7.2lf%s\j';
    } else {
        $rrdtool_command[] = $graph_type . ':' . $var . '#' . $color . ':  ' . $label . '\g';
        $rrdtool_command[] = 'VDEF:' . $short . '_last=' . $var . ',LAST';
        $rrdtool_command[] = 'VDEF:' . $short . '_min='  . $var . ',MINIMUM';
        $rrdtool_command[] = 'VDEF:' . $short . '_avg='  . $var . ',AVERAGE';
        $rrdtool_command[] = 'VDEF:' . $short . '_max='  . $var . ',MAXIMUM';
        $rrdtool_command[] = 'GPRINT:' . $short . '_last: Now\:%6.1lf%s';
        $rrdtool_command[] = 'GPRINT:' . $short . '_min: Min\:%6.1lf%s';
        $rrdtool_command[] = 'GPRINT:' . $short . '_avg: Avg\:%6.1lf%s';
        $rrdtool_command[] = 'GPRINT:' . $short . '_max: Max\:%6.1lf%s\j';
    }
}
