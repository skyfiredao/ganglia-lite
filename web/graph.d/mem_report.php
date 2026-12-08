<?php declare(strict_types=1);

$is_summary = (trim((string) $hostname) === '');

$rrdtool_command = [];

$rrdtool_command[] = '--title';
$rrdtool_command[] = 'Memory Usage';
$rrdtool_command[] = '--vertical-label';
$rrdtool_command[] = 'Bytes';
$rrdtool_command[] = '--base';
$rrdtool_command[] = '1024';
$rrdtool_command[] = '--lower-limit';
$rrdtool_command[] = '0';

$def_ds = $is_summary
    ? static function (string $name, string $rrd_dir) use (&$rrdtool_command): void {
        $rrdtool_command[] = 'DEF:' . $name . '_sum=' . $rrd_dir . '/' . $name . '.rrd:sum:AVERAGE';
        $rrdtool_command[] = 'DEF:' . $name . '_num=' . $rrd_dir . '/' . $name . '.rrd:num:AVERAGE';
        $rrdtool_command[] = 'CDEF:' . $name . '=' . $name . '_sum,' . $name . '_num,/';
    }
    : static function (string $name, string $rrd_dir) use (&$rrdtool_command): void {
        $rrdtool_command[] = 'DEF:' . $name . '=' . $rrd_dir . '/' . $name . '.rrd:sum:AVERAGE';
    };

foreach (['mem_free', 'mem_cached', 'mem_buffers', 'mem_shared',
          'swap_free', 'swap_total', 'mem_total', 'mem_available'] as $metric) {
    $def_ds($metric, $rrd_dir);
}

$rrdtool_command[] = 'CDEF:mem_used=mem_total,mem_free,-,mem_cached,-,mem_buffers,-';
$rrdtool_command[] = 'CDEF:swap_used=swap_total,swap_free,-';

foreach (['mem_used', 'mem_shared', 'mem_cached', 'mem_buffers',
          'mem_free', 'swap_used', 'mem_available', 'mem_total'] as $metric) {
    $rrdtool_command[] = 'CDEF:' . $metric . '_scaled=' . $metric . ',1024,*';
}

$report_stats = !empty($conf['graphreport_stats']);

$layers = [
    ['mem_used_scaled',      'used',  'Used',      'AREA',  $conf['mem_used_color']      ?? '5555cc'],
    ['mem_shared_scaled',    'shared','Shared',     'STACK', $conf['mem_shared_color']    ?? '0000aa'],
    ['mem_cached_scaled',    'cached','Cached',     'STACK', $conf['mem_cached_color']    ?? '33cc33'],
    ['mem_buffers_scaled',   'bufs',  'Buf',        'STACK', $conf['mem_buffered_color']  ?? '99ff33'],
    ['mem_free_scaled',      'free',  'Free',       'STACK', $conf['mem_free_color']      ?? 'f0ffc0'],
    ['swap_used_scaled',     'swap',  'Swapd',      'STACK', $conf['mem_swapped_color']   ?? '9900CC'],
    ['mem_available_scaled', 'avail', 'Avl',        'LINE2', $conf['mem_available_color'] ?? '2030F4'],
    ['mem_total_scaled',     'total', 'Total',      'LINE2', '000000'],
];

$sz = $size ?? 'default';

foreach ($layers as [$var, $short, $label, $graph_type, $color]) {
    if ($sz === 'small') {
        // small: no label, no GPRINT — most compact
        $rrdtool_command[] = $graph_type . ':' . $var . '#' . $color;
    } elseif ($sz === 'xlarge') {
        // xlarge: detailed GPRINT with wider format, left-aligned
        $rrdtool_command[] = $graph_type . ':' . $var . '#' . $color . ':  ' . $label . '\g';
        $rrdtool_command[] = 'CDEF:' . $short . '_pos=' . $var . ',0,INF,LIMIT';
        $rrdtool_command[] = 'VDEF:' . $short . '_last=' . $short . '_pos,LAST';
        $rrdtool_command[] = 'VDEF:' . $short . '_min='  . $short . '_pos,MINIMUM';
        $rrdtool_command[] = 'VDEF:' . $short . '_avg='  . $short . '_pos,AVERAGE';
        $rrdtool_command[] = 'VDEF:' . $short . '_max='  . $short . '_pos,MAXIMUM';
        $rrdtool_command[] = 'GPRINT:' . $short . '_last: Now\:%7.2lf%s';
        $rrdtool_command[] = 'GPRINT:' . $short . '_min: Min\:%7.2lf%s';
        $rrdtool_command[] = 'GPRINT:' . $short . '_avg: Avg\:%7.2lf%s';
        $rrdtool_command[] = 'GPRINT:' . $short . '_max: Max\:%7.2lf%s\j';
    } else {
        // default: justified alignment, space between swatch and label
        $rrdtool_command[] = $graph_type . ':' . $var . '#' . $color . ':  ' . $label . '\g';
        $rrdtool_command[] = 'CDEF:' . $short . '_pos=' . $var . ',0,INF,LIMIT';
        $rrdtool_command[] = 'VDEF:' . $short . '_last=' . $short . '_pos,LAST';
        $rrdtool_command[] = 'VDEF:' . $short . '_min='  . $short . '_pos,MINIMUM';
        $rrdtool_command[] = 'VDEF:' . $short . '_avg='  . $short . '_pos,AVERAGE';
        $rrdtool_command[] = 'VDEF:' . $short . '_max='  . $short . '_pos,MAXIMUM';
        $rrdtool_command[] = 'GPRINT:' . $short . '_last:   Now\:%6.1lf%s';
        $rrdtool_command[] = 'GPRINT:' . $short . '_min: Min\:%6.1lf%s';
        $rrdtool_command[] = 'GPRINT:' . $short . '_avg: Avg\:%6.1lf%s';
        $rrdtool_command[] = 'GPRINT:' . $short . '_max: Max\:%6.1lf%s\j';
    }
}
