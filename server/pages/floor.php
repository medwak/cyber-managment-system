<?php
$computers = all('SELECT id, name, EXTRACT(EPOCH FROM (now()-last_heartbeat)) AS age FROM computers ORDER BY length(name), name');
$unpaid = all("SELECT s.id, c.name FROM sessions s JOIN computers c ON c.id=s.computer_id WHERE s.status='ending' ORDER BY s.id");
?>
<div id="live">
<div class="tiles">
<?php foreach ($computers as $c):
    $sid = open_session_id((int) $c['id']);
    $offline = $c['age'] === null || $c['age'] > OFFLINE_AFTER;
    $class = 'available'; $line = 'Available'; $sub = '';
    if ($sid) {
        $s = session_row($sid);
        $class = $s['status'];
        if ($s['mode'] === 'prepaid') {
            $left = max(0, $s['seconds_bought'] - $s['used']);
            $line = hms($left) . ' left';
            if ($left <= 300 && $class === 'active') { $class = 'low'; }
        } else {
            $line = hms((int) $s['used']) . ' used';
            $sub = money(balance($sid)) . ' due';
        }
        if ($s['status'] === 'paused') { $sub = 'Paused'; }
    } ?>
  <a class="tile <?= h($class) ?>" href="/?p=computer&amp;id=<?= h($c['id']) ?>">
    <b><?= h($c['name']) ?></b><span><?= h($line) ?></span><small><?= h($sub) ?></small>
    <?php if ($offline): ?><em>OFFLINE</em><?php endif ?>
  </a>
<?php endforeach ?>
</div>
<?php if (!$computers): ?><p>No computers yet. The owner adds them under Settings.</p><?php endif ?>
<?php if ($unpaid): ?>
<h2>Unpaid bills</h2>
<ul><?php foreach ($unpaid as $r): ?>
  <li><a href="/?p=bill&amp;id=<?= h($r['id']) ?>"><?= h($r['name']) ?>: <?= h(money(balance((int) $r['id']))) ?></a></li>
<?php endforeach ?></ul>
<?php endif ?>
</div>
