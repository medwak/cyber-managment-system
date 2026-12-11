<h1>Settings</h1>
<h2>Computers</h2>
<table><tr><th>Name</th><th>IP</th><th>MAC</th><th>Agent enrolment</th></tr>
<?php foreach (all('SELECT id, name, host(ip) AS ip, mac, enrol_code, token_hash FROM computers ORDER BY length(name), name') as $c): ?>
<tr><td><?= h($c['name']) ?></td><td><?= h($c['ip']) ?></td><td><?= h($c['mac']) ?></td>
<td class="row"><?= $c['token_hash'] ? 'Enrolled' : 'Code: <span class="mono">' . h($c['enrol_code']) . '</span>' ?>
<?= form('re_enrol') ?><input type="hidden" name="computer_id" value="<?= h($c['id']) ?>"><button data-confirm="Make a new code? The PC must enrol again.">New code</button></form></td></tr>
<?php endforeach ?></table>
<?= form('add_computer', 'row') ?><input name="name" placeholder="PC 1" required><input name="mac" placeholder="AA:BB:CC:DD:EE:01" required><input name="ip" placeholder="10.0.20.11" required><button>Add computer</button></form>

<h2>Prices</h2>
<table><tr><th>Name</th><th>Price</th><th>Speed</th><th></th></tr>
<?php foreach (all('SELECT * FROM rates WHERE active ORDER BY kind, minutes') as $r): ?>
<tr><td><?= h($r['name']) ?></td><td><?= $r['kind'] === 'bundle' ? h($r['minutes'] . ' min for ' . money($r['price'])) : h(money($r['per_minute']) . '/min, minimum ' . money($r['min_charge'])) ?></td>
<td><?= $r['speed_kbps'] ? h($r['speed_kbps']) . ' kbps' : 'No limit' ?></td>
<td><?= form('retire_rate') ?><input type="hidden" name="rate_id" value="<?= h($r['id']) ?>"><button>Retire</button></form></td></tr>
<?php endforeach ?></table>
<?= form('add_rate', 'row') ?><input name="name" placeholder="Name" required><select name="kind"><option value="per_minute">Per minute</option><option value="bundle">Bundle</option></select>
<input name="per_minute" type="number" step="0.01" placeholder="KSh per minute"><input name="min_charge" type="number" step="0.01" placeholder="Minimum charge">
<input name="minutes" type="number" placeholder="Bundle minutes"><input name="price" type="number" step="0.01" placeholder="Bundle price"><input name="speed_kbps" type="number" placeholder="Speed limit kbps"><button>Add price</button></form>

<h2>Services</h2>
<table><?php foreach (all('SELECT * FROM services WHERE active ORDER BY name') as $v): ?>
<tr><td><?= h($v['name']) ?></td><td><?= h(money($v['price'])) ?></td><td><?= form('retire_service') ?><input type="hidden" name="service_id" value="<?= h($v['id']) ?>"><button>Retire</button></form></td></tr>
<?php endforeach ?></table>
<?= form('add_service', 'row') ?><input name="name" placeholder="Name" required><input name="price" type="number" step="0.01" placeholder="Price" required><button>Add service</button></form>

<h2>Staff</h2>
<table><?php foreach (all('SELECT id, username, role FROM users WHERE active ORDER BY username') as $s): ?>
<tr><td><?= h($s['username']) ?></td><td><?= h($s['role']) ?></td><td><?= form('disable_user') ?><input type="hidden" name="user_id" value="<?= h($s['id']) ?>"><button data-confirm="Disable this account?">Disable</button></form></td></tr>
<?php endforeach ?></table>
<?= form('save_user', 'row') ?><input name="username" placeholder="Username" required><input name="password" type="password" placeholder="Password (8+)" required><select name="role"><option value="attendant">Attendant</option><option value="owner">Owner</option></select><button>Save account</button></form>
