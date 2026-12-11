<?php $methods = '<select name="method"><option value="cash">Cash</option><option value="mpesa">M-Pesa code (manual)</option></select><input name="code" placeholder="M-Pesa code">'; ?>
<h1>Counter sales</h1>
<div class="card">
  <h2>Walk-in service</h2>
  <?= form('walkin', 'row') ?><select name="service_id"><?php foreach (all('SELECT * FROM services WHERE active ORDER BY name') as $v): ?>
    <option value="<?= h($v['id']) ?>"><?= h($v['name']) ?> (<?= h(money($v['price'])) ?>)</option><?php endforeach ?></select>
  <input name="quantity" type="number" min="1" value="1"><?= $methods ?><button>Sell</button></form>
</div>
<div class="card">
  <h2>Sell a time voucher</h2>
  <?= form('sell_voucher', 'row') ?><select name="rate_id"><?= rate_options('bundle') ?></select><?= $methods ?><button>Sell</button></form>
</div>
<h2>Unused vouchers</h2>
<table><tr><th>Code</th><th>Bundle</th><th>Sold</th></tr>
<?php foreach (all('SELECT v.code, r.name, v.sold_at FROM vouchers v JOIN rates r ON r.id=v.rate_id WHERE used_at IS NULL ORDER BY sold_at DESC LIMIT 50') as $v): ?>
  <tr><td class="mono"><?= h(substr($v['code'], 0, 4) . '-' . substr($v['code'], 4)) ?></td><td><?= h($v['name']) ?></td><td><?= h(substr($v['sold_at'], 0, 16)) ?></td></tr>
<?php endforeach ?></table>
<button data-print>Print</button>
