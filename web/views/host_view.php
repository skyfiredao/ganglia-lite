<?php declare(strict_types=1);
/**
 * host_view.php — Host detail: host info table, composite report graphs,
 * and per-metric graphs grouped by metric_group.
 *
 * Available variables (set by index.php):
 *   $cluster, $hostname, $metric, $range, $sort, $size, $context, $title
 *   $gdata (GangliaData), $conf (array)
 */

$host_info     = $gdata->get_host_info($cluster, $hostname);
$metric_groups = $gdata->get_metric_groups($cluster, $hostname);

if ($host_info === null): ?>
<h2>Host not found: <?= h($hostname) ?></h2>
<p>No information available for host <b><?= h($hostname) ?></b> in cluster <b><?= h($cluster) ?></b>.</p>
<?php return; endif;

$is_down     = ($host_info['STATUS'] ?? '') !== 'up';
$boot_time   = (int) ($host_info['BOOT_TIME'] ?? 0);
$reported    = (int) ($host_info['REPORTED'] ?? 0);
$uptime_secs = ($boot_time > 0) ? (time() - $boot_time) : 0;

$reports  = ['cpu_report', 'mem_report', 'load_report', 'network_report', 'disk_report'];
$metriccols = (int) ($conf['metriccols'] ?? 2);
if ($metriccols < 1) {
    $metriccols = 2;
}
?>

<h2><?= h($title) ?></h2>

<?php if ($is_down): ?>
<p style="text-align:center"><b style="color:red;">This host is down.</b></p>
<?php endif; ?>

<div style="text-align:center">

<table class="host-info">
  <tr>
    <td class="label">Host:</td>
    <td><?= h($host_info['DISPLAY_NAME'] ?? $host_info['NAME']) ?></td>
    <td class="label">IP:</td>
    <td><?= h($host_info['IP']) ?></td>
  </tr>
  <tr>
    <td class="label">OS:</td>
    <td><?= h($host_info['OS_NAME'] . ' ' . $host_info['OS_RELEASE']) ?></td>
    <td class="label">Machine:</td>
    <td><?= h($host_info['MACHINE_TYPE']) ?></td>
  </tr>
  <tr>
    <td class="label">CPUs:</td>
    <td><?= (int) $host_info['CPU_NUM'] ?></td>
    <td class="label">Boot time:</td>
    <td><?= $boot_time > 0 ? h(date('Y-m-d H:i:s', $boot_time)) : 'N/A' ?></td>
  </tr>
  <tr>
    <td class="label">Uptime:</td>
    <td><?= $uptime_secs > 0 ? h(uptime($uptime_secs)) : 'N/A' ?></td>
    <td class="label">Last reported:</td>
    <td><?= $reported > 0 ? h(date('Y-m-d H:i:s', $reported)) : 'N/A' ?></td>
  </tr>
</table>

<div class="summary-graphs">
<?php foreach ($reports as $report): ?>
  <img src="<?= h(get_graph_url(get_report_graph_args($cluster, $hostname, $report, $range, $size))) ?>" alt="<?= h($report) ?>">
<?php endforeach; ?>
</div>

<?php if (!empty($metric_groups)): ?>

<?php
$skip_groups = ['core'];

foreach ($metric_groups as $group_name => $group_metrics):
    if (in_array($group_name, $skip_groups, true)) {
        continue;
    }
?>
<?php
    $acronyms = ['cpu' => 'CPU', 'gpu' => 'GPU', 'io' => 'IO'];
    $group_label = $acronyms[strtolower($group_name)] ?? ucfirst($group_name);
?>
<div class="metric-group-header"><?= h($group_label) ?></div>
<table class="metric-grid">
<?php
    $col = 0;
    foreach ($group_metrics as $mname => $minfo):
        if ($col === 0) {
            echo "<tr>\n";
        }
        $graph_url = get_graph_url(get_metric_graph_args($cluster, $hostname, $mname, $range, $size));
?>
  <td>
    <img src="<?= h($graph_url) ?>" alt="<?= h($mname) ?>"><br>
    <em><?= h($minfo['TITLE'] ?? $mname) ?>: <?= h(metric_format($minfo['VAL'] ?? '', $minfo['UNITS'] ?? '')) ?></em>
  </td>
<?php
        $col++;
        if ($col >= $metriccols) {
            echo "</tr>\n";
            $col = 0;
        }
    endforeach;

    if ($col > 0) {
        while ($col < $metriccols) {
            echo "  <td class=\"empty\">&nbsp;</td>\n";
            $col++;
        }
        echo "</tr>\n";
    }
?>
</table>
<?php endforeach; ?>

<?php endif; ?>

</div><!-- /.text-align:center -->
