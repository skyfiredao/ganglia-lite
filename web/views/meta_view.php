<?php declare(strict_types=1);
/**
 * meta_view.php — Grid overview: lists all clusters with host counts,
 * load summary, and composite report graphs.
 *
 * Available variables (set by index.php):
 *   $cluster, $hostname, $metric, $range, $sort, $size, $context, $title
 *   $gdata (GangliaData), $conf (array)
 */

$clusters = $gdata->get_clusters();

switch ($sort) {
    case 'ascending':
    case 'descending':
        $cluster_loads = [];
        foreach ($clusters as $name => $info) {
            $summary = $gdata->get_cluster_summary($name);
            $load_avg = (float) ($summary['load_one']['AVG'] ?? 0);
            $cpu_sum  = (float) ($summary['cpu_num']['SUM'] ?? 1);
            $cluster_loads[$name] = ($cpu_sum > 0) ? ($load_avg / $cpu_sum) * 100.0 : 0;
        }
        if ($sort === 'ascending') {
            asort($cluster_loads);
        } else {
            arsort($cluster_loads);
        }
        $sorted = [];
        foreach (array_keys($cluster_loads) as $name) {
            $sorted[$name] = $clusters[$name];
        }
        $clusters = $sorted;
        break;

    case 'by hosts up':
        uasort($clusters, static function (array $a, array $b): int {
            return $b['hosts_up'] <=> $a['hosts_up'];
        });
        break;

    case 'by hosts down':
        uasort($clusters, static function (array $a, array $b): int {
            return $b['hosts_down'] <=> $a['hosts_down'];
        });
        break;

    case 'by name':
    default:
        ksort($clusters);
        break;
}

$reports = ['cpu_report', 'mem_report', 'load_report', 'network_report'];
?>

<h2><?= h($title) ?></h2>

<?php if (empty($clusters)): ?>
<p>No clusters found.</p>
<?php else: ?>

<table border="0" width="100%">
<?php foreach ($clusters as $cname => $cinfo): ?>
<?php
    $hosts_up   = (int) $cinfo['hosts_up'];
    $hosts_down = (int) $cinfo['hosts_down'];
    $hosts_total = $hosts_up + $hosts_down;
    $summary = $gdata->get_cluster_summary($cname);

    $load_one_avg = isset($summary['load_one']) ? (float) $summary['load_one']['AVG'] : 0;
    $cpu_sum      = isset($summary['cpu_num']) ? (float) $summary['cpu_num']['SUM'] : 0;

    $cluster_url = '?c=' . rawurlencode($cname) . '&amp;r=' . rawurlencode($range)
                 . '&amp;s=' . rawurlencode($sort) . '&amp;z=' . rawurlencode($size)
                 . '&amp;m=' . rawurlencode($metric);
?>
<tr>
  <td class="grid" colspan="2">
    <b><a href="<?= $cluster_url ?>"><?= h($cname) ?></a></b>
  </td>
</tr>
<tr>
  <td align="left" valign="top">
    <table cellspacing="1" cellpadding="1" width="100%" border="0">
      <tr><td width="60%">Hosts up:</td><td align="left"><b><?= $hosts_up ?></b></td></tr>
      <tr><td>Hosts down:</td><td align="left"><b><?= $hosts_down ?></b></td></tr>
      <tr><td>CPUs Total:</td><td align="left"><b><?= number_format($cpu_sum, 0) ?></b></td></tr>
      <tr><td>Avg load (1m):</td><td align="left"><b><?= number_format($load_one_avg, 2) ?></b></td></tr>
    </table>
  </td>
  <td align="center" valign="top">
    <table align="center" border="0">
      <tr>
<?php foreach ($reports as $i => $report): ?>
        <td>
          <a href="<?= $cluster_url ?>">
            <img src="<?= h(get_graph_url(['c' => $cname, 'g' => $report, 'r' => $range, 'z' => $size])) ?>" alt="<?= h($report) ?>" border="0">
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
<tr><td colspan="2">&nbsp;</td></tr>
<?php endforeach; ?>
</table>

<?php endif; ?>
