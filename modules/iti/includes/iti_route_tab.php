<?php
/**
 * iti_route_tab.php — the Route tab of program_edit.php: read-only recap of the days + map.
 * In scope: $db, $id, $program, $days, $all_days_data. Rows: iti_route_recap.php.
 */
$rt_rows  = iti_route_rows($db, $days, $all_days_data, $program['start_date'] ?? null ?: null);
$rt_warn  = array_sum(array_map(function ($r) { return count($r['warnings']); }, $rt_rows));
$rt_drive = array_sum(array_column($rt_rows, 'drive_min'));
$rt_km    = array_sum(array_column($rt_rows, 'km'));
$map  = iti_get_program_map($days);
$lang = 'en';
?>
<style>
.rt-info { display:flex; gap:8px 18px; flex-wrap:wrap; align-items:center; font-size:.8rem; color:var(--grey-dk); margin-bottom:12px; }
.rt-bad  { color:#9a4a0c; font-weight:700; }
.rt-good { color:var(--green); font-weight:700; }
.rt-box  { background:#fff; border:1px solid var(--grey-lt); border-radius:10px; overflow-x:auto; margin-bottom:22px; }
.rt-table { width:100%; min-width:940px; border-collapse:collapse; font-size:.82rem; line-height:1.45; }
.rt-table th { text-align:left; font-size:.68rem; text-transform:uppercase; letter-spacing:.05em; color:var(--grey-dk); background:var(--off-white); padding:9px 12px; white-space:nowrap; }
.rt-table td { padding:10px 12px; vertical-align:top; border:0; }
.rt-table tbody { border-top:1px solid var(--grey-lt); }
.rt-table tbody:hover { background:var(--off-white); }
.rt-table a { color:var(--red); font-weight:700; text-decoration:none; white-space:nowrap; }
.rt-table a:hover { text-decoration:underline; }
.rt-sub  { display:block; font-size:.72rem; color:#6b6b6b; }
.rt-pin  { display:inline-block; min-width:18px; height:18px; line-height:18px; border-radius:9px; background:#C0211B; color:#fff; font-size:.66rem; font-weight:700; text-align:center; margin-right:5px; }
.rt-table td.rt-w { padding-top:0; color:#9a4a0c; font-weight:600; }
.rt-item { display:block; }
.rt-table td:first-child { white-space:nowrap; }
</style>

<div class="rt-info">
  <span><strong><?= count($rt_rows) ?></strong> days in the program</span>
  <?php if ($rt_drive): ?><span>Driving: <strong><?= iti_route_time($rt_drive) ?></strong><?= $rt_km ? ' · ' . number_format($rt_km) . ' km' : '' ?></span><?php endif; ?>
  <?php if ($rt_warn): ?><span class="rt-bad">⚠ <?= $rt_warn ?> to check</span>
  <?php elseif ($rt_rows): ?><span class="rt-good">✓ Nothing to check</span><?php endif; ?>
  <span style="color:#6b6b6b;">Read only: click a day to change it.</span>
</div>

<?php if (!$rt_rows): ?>
<p>No days yet.</p>
<?php else: ?>
<div class="rt-box">
<table class="rt-table">
  <thead><tr><th>Day</th><th>From</th><th>Destination</th><th>Transfers / flights</th><th>Driving</th><th>Activities</th><th>Overnight</th></tr></thead>
  <?php foreach ($rt_rows as $r): ?>
  <tbody>
  <tr>
    <td><a href="program_edit.php?id=<?= (int)$id ?>&tab=days&day=<?= $r['id'] ?>" title="<?= h($r['title']) ?>"><?= h($r['label']) ?></a>
        <?php if ($r['date']): ?><span class="rt-sub"><?= date('D d M', strtotime($r['date'])) ?></span><?php endif; ?></td>
    <td><?= h($r['from'] ?: '—') ?></td>
    <td><?= h($r['destination'] ?: '—') ?></td>
    <td><?php foreach ($r['moves'] as $m): ?><span class="rt-item"><?= $m['type'] === 'flight' ? '✈️' : '🚙' ?> <?= h($m['text']) ?><?= $m['own'] ? ' <em>(own arrangement)</em>' : '' ?></span><?php endforeach; ?><?= $r['moves'] ? '' : '—' ?></td>
    <td style="white-space:nowrap;"<?= $r['drive_partial'] ? ' title="A transfer written by hand or without a time in the transfer list is not counted"' : '' ?>><?php
        if ($r['drive_min']) echo iti_route_time($r['drive_min']) . ($r['drive_partial'] ? ' +' : '') . ($r['km'] ? '<span class="rt-sub">' . $r['km'] . ' km</span>' : '');
        else echo $r['drive_partial'] ? '?' : '—'; ?></td>
    <td><?php foreach ($r['activities'] as $a): ?><span class="rt-item"><?= h($a) ?></span><?php endforeach; ?><?= $r['activities'] ? '' : '—' ?></td>
    <td><?php if ($r['overnight'] !== ''): ?><?= $r['stop'] ? '<span class="rt-pin" title="Number on the map">' . $r['stop'] . '</span>' : '' ?><strong><?= h($r['overnight']) ?></strong><?= $r['basis'] !== '' ? ' <span class="rt-sub" style="display:inline;">' . h($r['basis']) . '</span>' : '' ?>
        <?php elseif ($r['end']): ?>🏁 End: <strong><?= h($r['end']) ?></strong><?php else: ?>—<?php endif; ?></td>
  </tr>
  <?php if ($r['warnings']): ?><tr><td></td><td colspan="6" class="rt-w"><?php foreach ($r['warnings'] as $w): ?><span class="rt-item">⚠ <?= h($w) ?></span><?php endforeach; ?></td></tr><?php endif; ?>
  </tbody>
  <?php endforeach; ?>
</table>
</div>

<?php if ($map['route']): ?>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<div class="rt-box" style="overflow:hidden;">
  <div class="iti-map-wrap" style="position:relative;z-index:0;">
    <div id="itiMap" class="iti-map" style="background:var(--off-white);"></div>
    <?php include __DIR__ . '/iti_map_legend.php'; ?>
  </div>
</div>
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
<?php include __DIR__ . '/iti_map_script.php'; ?>
</script>
<?php endif; ?>
<?php endif; ?>
