<?php
$sid = (int) ($_GET['id'] ?? 0);
$s = session_row($sid);
$c = one('SELECT name FROM computers WHERE id=?', [$s['computer_id']]);
$due = balance($sid);
$running = in_array($s['status'], ['active', 'paused'], true);
$time = $s['mode'] === 'postpaid' && $running
    ? postpaid_charge(one('SELECT * FROM rates WHERE id=?', [$s['rate_id']]), (int) $s['used']) : (float) $s['time_charge'];
$field = '<input type="hidden" name="session_id" value="' . h($sid) . '">';
?>
<h1>Bill #<?= h($sid) ?> · <?= h($c['name']) ?> · <?= h($s['status']) ?></h1>
<table>
  <tr><th>Item</th><th>Amount</th><th></th></tr>
  <tr><td>Computer time (<?= h(hms((int) $s['used'])) ?>)</td><td><?= h(money($time)) ?></td><td></td></tr>
  <?php foreach (all('SELECT * FROM sale_items WHERE session_id=? ORDER BY id', [$sid]) as $i): ?>
  <tr<?= $i['voided'] ? ' class="void"' : '' ?>><td><?= h($i['quantity']) ?> × <?= h($i['description']) ?></td><td><?= h(money($i['quantity'] * $i['unit_price'])) ?></td>
    <td><?php if ($u['role'] === 'owner' && !$i['voided']): ?><?= form('void_item', 'row') ?><input type="hidden" name="item_id" value="<?= h($i['id']) ?>"><input name="reason" placeholder="Reason" required><button>Void</button></form><?php endif ?></td></tr>
  <?php endforeach ?>
  <?php foreach (all('SELECT * FROM payments WHERE session_id=? ORDER BY id', [$sid]) as $p): ?>
  <tr><td><?= h(ucfirst($p['purpose'] === 'refund' ? 'refund' : 'paid')) ?> (<?= h($p['method']) ?>, <?= h($p['status']) ?>) <?= h($p['mpesa_receipt']) ?></td><td><?= h(money(-$p['amount'])) ?></td><td></td></tr>
  <?php endforeach ?>
  <tr><th>Balance</th><th><?= h(money($due)) ?></th><th></th></tr>
</table>

<div class="card">
  <h2>Add a service</h2>
  <?= form('add_item', 'row') . $field ?><select name="service_id"><?php foreach (all('SELECT * FROM services WHERE active ORDER BY name') as $v): ?>
    <option value="<?= h($v['id']) ?>"><?= h($v['name']) ?> (<?= h(money($v['price'])) ?>)</option><?php endforeach ?></select>
  <input name="quantity" type="number" min="1" value="1"><button>Add</button></form>
</div>

<?php if ($due > 0 && !($running && $s['mode'] === 'postpaid')): ?>
<div class="card">
  <h2>Take payment</h2>
  <?= form('pay', 'row') . $field ?><input name="amount" type="number" step="0.01" min="0.01" value="<?= h($due) ?>">
  <select name="method"><option value="cash">Cash</option><?php if (config()['mpesa']['enabled']): ?><option value="stk">M-Pesa prompt (full balance)</option><?php endif ?><option value="mpesa">M-Pesa code (manual)</option></select>
  <input name="phone" placeholder="Phone (prompt)"><input name="code" placeholder="M-Pesa code (manual)"><button>Pay</button></form>
</div>
<?php elseif ($running && $s['mode'] === 'postpaid'): ?>
<p>Stop the session before taking payment.</p>
<?php endif ?>

<?php if ($u['role'] === 'owner'): ?>
<div class="card">
  <h2>Owner</h2>
  <?= form('refund', 'row') . $field ?><input name="amount" type="number" step="0.01" min="0.01" placeholder="Amount"><input name="reason" placeholder="Reason" required><button>Cash refund</button></form>
  <?php if ($s['status'] === 'ending'): ?><?= form('waive', 'row') . $field ?><input name="reason" placeholder="Reason" required><button>Write off balance</button></form><?php endif ?>
</div>
<?php endif ?>
