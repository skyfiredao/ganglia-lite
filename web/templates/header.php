<?php declare(strict_types=1);
?><!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= h($title) ?></title>
  <link rel="stylesheet" href="css/styles.css?v=<?= filemtime(__DIR__ . '/../css/styles.css') ?>">
  <?php if (($conf['default_refresh'] ?? 0) > 0): ?>
  <meta http-equiv="refresh" content="<?= (int) $conf['default_refresh'] ?>">
  <?php endif; ?>
</head>
<body>
<div class="page-content">

<div class="header-bar">
  <img src="img/ganglia-lite.jpg" alt="ganglia-lite" class="header-logo">
  <h2>ganglia-lite</h2>
  <span style="margin: 0 10px; color: #999;">|</span>
  <span class="breadcrumb">
    <?php
    $qs_parts = [];
    $qs_parts[] = 'm=' . rawurlencode($metric);
    $qs_parts[] = 'r=' . rawurlencode($range);
    $qs_parts[] = 's=' . rawurlencode($sort);
    $qs_parts[] = 'z=' . rawurlencode($size);
    $base_qs = implode('&', $qs_parts);
    ?>
    <b><a href="?<?= h($base_qs) ?>">grid</a></b>
    <?php if ($cluster !== ''): ?>
      <b>&gt;</b>
      <b><a href="<?= h('?c=' . rawurlencode($cluster) . '&' . $base_qs) ?>"><?= h($cluster) ?></a></b>
    <?php endif; ?>
    <?php if ($hostname !== ''): ?>
      <b>&gt;</b>
      <b><?= h($hostname) ?></b>
    <?php endif; ?>
  </span>
</div>

<div class="nav-controls">
  <form name="ganglia_form" action="" method="get">
    <?php if ($cluster !== ''): ?>
      <input type="hidden" name="c" value="<?= h($cluster) ?>">
    <?php endif; ?>
    <?php if ($hostname !== ''): ?>
      <input type="hidden" name="h" value="<?= h($hostname) ?>">
    <?php endif; ?>

    <?php if ($context === 'cluster' && $hostname === ''): ?>
      <?php
      $hosts_data = $gdata->get_hosts($cluster);
      $all_hosts = array_merge($hosts_data['up'] ?? [], $hosts_data['down'] ?? []);
      uksort($all_hosts, 'strnatcmp');
      ?>
      <select name="h" onchange="this.form.submit();">
        <option value="">--Choose a Node</option>
        <?php foreach ($all_hosts as $hn => $info): ?>
          <option value="<?= h($hn) ?>"><?= h($hn) ?></option>
        <?php endforeach; ?>
      </select>
    <?php endif; ?>

    Last&nbsp;
    <select name="r" onchange="this.form.submit();">
    <?php foreach (array_keys($conf['time_ranges'] ?? []) as $r): ?>
      <option value="<?= h($r) ?>"<?= ($r === $range) ? ' selected' : '' ?>><?= h($r) ?></option>
    <?php endforeach; ?>
    </select>

    <?php if ($context === 'meta' || $context === 'cluster'): ?>
      &nbsp;&nbsp;Sorted&nbsp;
      <select name="s" onchange="this.form.submit();">
      <?php
      $sorts = ['ascending', 'descending', 'by name'];
      if ($context === 'meta') {
          $sorts[] = 'by hosts up';
          $sorts[] = 'by hosts down';
      }
      foreach ($sorts as $s):
      ?>
        <option value="<?= h($s) ?>"<?= ($s === $sort) ? ' selected' : '' ?>><?= h($s) ?></option>
      <?php endforeach; ?>
      </select>
    <?php endif; ?>

    <?php if ($context === 'cluster' && !empty($picker_metrics ?? [])): ?>
      &nbsp;&nbsp;Metric&nbsp;
      <select name="m" onchange="this.form.submit();">
        <?php foreach ($picker_metrics as $pm): ?>
          <option value="<?= h($pm) ?>"<?= ($pm === $metric) ? ' selected' : '' ?>><?= h($pm) ?></option>
        <?php endforeach; ?>
      </select>
    <?php endif; ?>

    <input type="hidden" name="z" value="default">

    <?php if ($context !== 'cluster'): ?>
    <input type="hidden" name="m" value="<?= h($metric) ?>">
    <?php endif; ?>
  </form>
</div>
