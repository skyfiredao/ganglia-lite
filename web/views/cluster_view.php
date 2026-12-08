<?php declare(strict_types=1);
/**
 * cluster_view.php — Cluster view: cluster summary, composite graphs,
 * heatmap, stacked graph, and a host grid with load-colored cells.
 *
 * Layout mirrors the original ganglia-web cluster_view.tpl:
 *   - Grey title bar: "Overview of {cluster} @ {time}"
 *   - <table> with left column (2 rows) + right column (rowspan=2):
 *       Left row 1: cluster overview info
 *       Left row 2: heatmap (200×200)
 *       Right (rowspan=2): 4 composite report images (2×2 grid)
 *   - Stacked Graph section (after </table>, before host grid)
 *   - Host metric grid
 *
 * Available variables (set by index.php):
 *   $cluster, $hostname, $metric, $range, $sort, $size, $context, $title
 *   $gdata (GangliaData), $conf (array)
 */

$cluster_info = $gdata->get_cluster_info($cluster);
$hosts_data   = $gdata->get_hosts($cluster);
$all_metrics  = $gdata->get_metrics($cluster);
$summary      = $gdata->get_cluster_summary($cluster);

$hosts_up   = $hosts_data['up'] ?? [];
$hosts_down = $hosts_data['down'] ?? [];
$all_hosts  = array_merge($hosts_up, $hosts_down);

switch ($sort) {
    case 'ascending':
    case 'descending':
        $host_loads = [];
        foreach ($all_hosts as $hn => $info) {
            $hmetrics = $all_metrics[$hn] ?? [];
            $load     = (float) ($hmetrics['load_one']['VAL'] ?? 0);
            $cpus     = (int) ($info['CPU_NUM'] ?: 1);
            $host_loads[$hn] = host_load_percent($load, $cpus);
        }
        if ($sort === 'ascending') {
            asort($host_loads);
        } else {
            arsort($host_loads);
        }
        $sorted = [];
        foreach (array_keys($host_loads) as $hn) {
            $sorted[$hn] = $all_hosts[$hn];
        }
        $all_hosts = $sorted;
        break;

    case 'by name':
    default:
        uksort($all_hosts, 'strnatcmp');
        break;
}

$hostcols = 2;

$reports = ['cpu_report', 'mem_report', 'load_report', 'network_report'];

$total_cpus   = (float) ($summary['cpu_num']['SUM'] ?? 0);
$load_one_sum = (float) ($summary['load_one']['SUM'] ?? 0);
$num_up       = (int) $cluster_info['HOSTS_UP'];
$load_one_avg = $num_up > 0 ? $load_one_sum / max($total_cpus, 1) : 0.0;

$load_fifteen_sum = (float) ($summary['load_fifteen']['SUM'] ?? 0);
$load_five_sum    = (float) ($summary['load_five']['SUM'] ?? 0);
$cluster_load_str = sprintf('%.0f%%, %.0f%%, %.0f%%',
    ($load_fifteen_sum / max($total_cpus, 1)) * 100,
    ($load_five_sum    / max($total_cpus, 1)) * 100,
    ($load_one_sum     / max($total_cpus, 1)) * 100
);

$heatmap_size = 200;
$localtime    = date('Y-m-d H:i');
?>

<div style="background:rgb(238,238,238);text-align:center;">
  <font size="+1" id="cluster_title">Overview of <?= h($cluster) ?> @ <?= h($localtime) ?></font>
</div>

<table border="0" cellspacing="4" width="100%">
  <tr>
    <td align="left" valign="top">

      <table cellspacing="1" cellpadding="1" width="100%" border="0">
        <tr><td>CPUs Total:</td><td align="left"><b><?= number_format($total_cpus, 0) ?></b></td></tr>
        <tr><td width="60%">Hosts up:</td><td align="left"><b><?= (int) $cluster_info['HOSTS_UP'] ?></b></td></tr>
        <tr><td>Hosts down:</td><td align="left"><b><?= (int) $cluster_info['HOSTS_DOWN'] ?></b></td></tr>
        <tr><td>&nbsp;</td></tr>
        <tr><td colspan="2"><font class="nobr">Current Load Avg (15, 5, 1m):</font><br>&nbsp;&nbsp;<b><?= h($cluster_load_str) ?></b></td></tr>
        <tr><td colspan="2">Avg Utilization (last <?= h($range) ?>):<br>&nbsp;&nbsp;<b><?= sprintf('%.0f%%', $load_one_avg * 100) ?></b></td></tr>
      </table>

    </td>
    <td align="center" valign="top">

    </td>
    <td rowspan="2" align="center" valign="top">

      <table align="center" border="0">
        <tr>
<?php foreach ($reports as $i => $report): ?>
          <td>
            <a href="?c=<?= rawurlencode($cluster) ?>&amp;r=<?= rawurlencode($range) ?>&amp;s=<?= rawurlencode($sort) ?>&amp;z=<?= rawurlencode($size) ?>&amp;m=<?= rawurlencode($metric) ?>">
              <img src="<?= h(get_graph_url(['c' => $cluster, 'g' => $report, 'r' => $range, 'z' => $size])) ?>" alt="<?= h($report) ?>" border="0">
            </a>
          </td>
<?php   if ($i === 1): ?>
        </tr>
        <tr>
<?php   endif; ?>
<?php endforeach; ?>
        </tr>
      </table>

    </td>
  </tr>
  <tr>
    <td align="center" valign="top" style="padding-top:60px;">

<?php if (!empty($all_hosts)):
    $num_hosts = count($all_hosts);
    $num_cols  = (int) ceil(sqrt($num_hosts));
    $cell_size = ($num_cols > 0) ? (int) floor($heatmap_size / $num_cols) : $heatmap_size;
    $host_keys = array_keys($all_hosts);
?>
      Server Load Distribution<br>
      <div class="heatmap-container">
<?php for ($idx = 0; $idx < $num_cols * $num_cols; $idx++):
    if ($idx < $num_hosts):
        $hn       = $host_keys[$idx];
        $info     = $all_hosts[$hn];
        $is_down  = ($info['STATUS'] ?? '') !== 'up';
        $hmetrics = $all_metrics[$hn] ?? [];
        $load_val = (float) ($hmetrics['load_one']['VAL'] ?? 0);
        $cpus     = (int) ($info['CPU_NUM'] ?: 1);

        if ($is_down) {
            $hex        = 'ff9999';
            $normalized = -1.0;
        } else {
            $normalized = ($load_val / max($cpus, 1));
            $hex        = heatmap_color(min($normalized, 1.0));
        }
        $host_label = (string) ($info['DISPLAY_NAME'] ?? $hn);
        $host_url   = '?c=' . rawurlencode($cluster) . '&h=' . rawurlencode($hn)
                    . '&r=' . rawurlencode($range) . '&s=' . rawurlencode($sort)
                    . '&z=' . rawurlencode($size) . '&m=' . rawurlencode($metric);
?>
        <a href="<?= h($host_url) ?>" title="<?= h($host_label) ?> (<?= $is_down ? 'down' : number_format($normalized * 100, 0) . '%' ?>)" style="width:<?= $cell_size ?>px;height:<?= $cell_size ?>px;background:#<?= $hex ?>"></a>
<?php   else: ?>
        <a class="unused" style="width:<?= $cell_size ?>px;height:<?= $cell_size ?>px"></a>
<?php   endif; ?>
<?php endfor; ?>
      </div>
<?php endif; ?>

    </td>
  </tr>
</table>

<?php if (!empty($all_hosts)): ?>
<center>
  <table width="100%" border="0">
    <tr>
      <td colspan="1" style="text-align:center">
        <font size="+1">Stacked Graph - <?= h($metric) ?></font>
      </td>
    </tr>
    <tr>
      <td>
        <center><img id="stacked_graph"
                     src="stacked.php?c=<?= rawurlencode($cluster) ?>&amp;m=<?= rawurlencode($metric) ?>&amp;r=<?= rawurlencode($range) ?>"
                     alt="<?= h($cluster) ?> <?= h($metric) ?>"></center>
      </td>
    </tr>
  </table>
</center>
<?php endif; ?>

<div id="cluster_view_chooser" style="padding:5px;background:rgb(238,238,238);">
  <div style="text-align:center;padding:5px;">
    <div class="nobr"><?= h($cluster) ?> <strong><?= h($metric) ?></strong>
      last <strong><?= h($range) ?></strong>
      sorted <strong><?= h($sort) ?></strong>
    </div>
  </div>
</div>

<div style="text-align:center">
<table class="load-legend">
  <tr>
<?php foreach ($conf['load_colors'] as $range_label => $hex_color): ?>
    <td><?= h($range_label) ?></td>
    <td style="background:#<?= h($hex_color) ?>;width:20px">&nbsp;</td>
<?php endforeach; ?>
  </tr>
</table>
</div>

<?php if (empty($all_hosts)): ?>
<p>No hosts found in this cluster.</p>
<?php else: ?>

<table class="host-grid">
<?php
$col = 0;
foreach ($all_hosts as $hn => $info):
    if ($col === 0) {
        echo "<tr>\n";
    }

    $is_down   = ($info['STATUS'] ?? '') !== 'up';
    $hmetrics  = $all_metrics[$hn] ?? [];
    $load_val  = (float) ($hmetrics['load_one']['VAL'] ?? 0);
    $cpus      = (int) ($info['CPU_NUM'] ?: 1);
    $load_pct  = $is_down ? -1.0 : host_load_percent($load_val, $cpus);

    if ($is_down) {
        $td_class = 'down';
    } else {
        $color = load_color($load_pct, $conf['load_colors']);
        $level = match (true) {
            $load_pct < 10  => 'L1',
            $load_pct < 20  => 'L2',
            $load_pct < 30  => 'L3',
            $load_pct < 40  => 'L4',
            $load_pct < 50  => 'L5',
            $load_pct < 60  => 'L6',
            $load_pct < 70  => 'L7',
            $load_pct < 80  => 'L8',
            $load_pct < 90  => 'L9',
            default         => 'L10',
        };
        $td_class = $level;
    }

    $short_name = ($conf['strip_domainname'] ?? false)
        ? strip_domainname((string) ($info['DISPLAY_NAME'] ?? $hn))
        : (string) ($info['DISPLAY_NAME'] ?? $hn);
    $host_url  = '?c=' . rawurlencode($cluster) . '&h=' . rawurlencode($hn)
               . '&r=' . rawurlencode($range) . '&s=' . rawurlencode($sort)
               . '&z=' . rawurlencode($size) . '&m=' . rawurlencode($metric);
    $graph_url = get_graph_url(get_metric_graph_args($cluster, $hn, $metric, $range, 'small'));
?>
  <td class="<?= $td_class ?>">
    <a href="<?= h($host_url) ?>">
      <em><?= h($short_name) ?></em><br>
      <img src="<?= h($graph_url) ?>" alt="<?= h($hn) ?>">
    </a>
  </td>
<?php
    $col++;
    if ($col >= $hostcols) {
        echo "</tr>\n";
        $col = 0;
    }
endforeach;

if ($col > 0) {
    while ($col < $hostcols) {
        echo "  <td class=\"empty\">&nbsp;</td>\n";
        $col++;
    }
    echo "</tr>\n";
}
?>
</table>

<?php endif; ?>
