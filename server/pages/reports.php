<?php
$day = (string) ($_GET['day'] ?? '');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || !checkdate((int) substr($day, 5, 2), (int) substr($day, 8, 2), (int) substr($day, 0, 4))) {
    $day = (string) one('SELECT current_date::text d')['d'];
}
$table = function (string $title, array $rows): void {
    echo '<h2>' . h($title) . '</h2>';
    if (!$rows) { echo '<p>Nothing.</p>'; return; }
    echo '<table><tr>';
    foreach (array_keys($rows[0]) as $k) { echo '<th>' . h($k) . '</th>'; }
    echo '</tr>';
    foreach ($rows as $r) {
        echo '<tr>';
        foreach ($r as $v) { echo '<td>' . h($v) . '</td>'; }
        echo '</tr>';
    }
    echo '</table>';
};
?>
<h1>Reports</h1>
<form class="row"><input type="hidden" name="p" value="reports"><input type="date" name="day" value="<?= h($day) ?>"><button>Show</button></form>
<?php
$table('Money received', all("SELECT method, status, COUNT(*) AS count, SUM(amount) AS total FROM payments
    WHERE created_at::date=? AND status IN ('confirmed','unverified') GROUP BY 1,2 ORDER BY 1,2", [$day]));
$table('Services sold', all('SELECT description AS service, SUM(quantity) AS quantity, SUM(quantity*unit_price) AS total FROM sale_items
    WHERE created_at::date=? AND NOT voided GROUP BY 1 ORDER BY 3 DESC', [$day]));
$table('Usage by computer', all('SELECT c.name AS computer, COUNT(*) AS sessions,
    ROUND(SUM(EXTRACT(EPOCH FROM (COALESCE(s.ended_at, s.paused_at, now()) - s.started_at)) - s.seconds_paused)/60) AS minutes
    FROM sessions s JOIN computers c ON c.id=s.computer_id WHERE s.started_at::date=? GROUP BY 1 ORDER BY 1', [$day]));
$table('Sessions started by hour', all("SELECT to_char(started_at,'HH24:00') AS hour, COUNT(*) AS sessions FROM sessions WHERE started_at::date=? GROUP BY 1 ORDER BY 1", [$day]));
$table('Shifts', all("SELECT u.username AS staff, to_char(s.opened_at,'HH24:MI') AS opened, to_char(s.closed_at,'HH24:MI') AS closed,
    s.expected_cash AS expected, s.counted_cash AS counted, s.counted_cash - s.expected_cash AS difference
    FROM shifts s JOIN users u ON u.id=s.attendant_id WHERE s.opened_at::date=? ORDER BY s.id", [$day]));
?>
<h2>M-Pesa codes to check against your statement</h2>
<table><tr><th>Code</th><th>Amount</th><th>When</th><th></th></tr>
<?php foreach (all("SELECT * FROM payments WHERE status='unverified' ORDER BY id") as $p): ?>
<tr><td><?= h($p['mpesa_receipt']) ?></td><td><?= h(money($p['amount'])) ?></td><td><?= h(substr($p['created_at'], 0, 16)) ?></td>
<td class="row"><?= form('verify_payment') ?><input type="hidden" name="payment_id" value="<?= h($p['id']) ?>"><input type="hidden" name="result" value="ok"><button>Received</button></form>
<?= form('verify_payment') ?><input type="hidden" name="payment_id" value="<?= h($p['id']) ?>"><input type="hidden" name="result" value="no"><button class="danger">Not received</button></form></td></tr>
<?php endforeach ?></table>
<?php
$table('Audit log', all("SELECT to_char(a.at,'HH24:MI:SS') AS time, COALESCE(u.username,'system') AS who, a.action, a.details::text AS details
    FROM audit_log a LEFT JOIN users u ON u.id=a.user_id WHERE a.at::date=? ORDER BY a.id DESC LIMIT 200", [$day]));
