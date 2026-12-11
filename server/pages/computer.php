<?php
$c = one('SELECT * FROM computers WHERE id=?', [(int) ($_GET['id'] ?? 0)]) ?? throw new Refused('Unknown computer.');
$sid = open_session_id((int) $c['id']);
$s = $sid ? session_row($sid) : null;
$hidden = '<input type="hidden" name="computer_id" value="' . h($c['id']) . '">';
$sessionField = $s ? '<input type="hidden" name="session_id" value="' . h($sid) . '">' : '';
?>
<h1><?= h($c['name']) ?></h1>
<?php if ($s): ?>
<div class="card">
  <p><b><?= h(ucfirst($s['status'])) ?></b>, <?= h($s['mode']) ?>.
  <?= $s['mode'] === 'prepaid' ? h(hms(max(0, $s['seconds_bought'] - $s['used']))) . ' left' : h(hms((int) $s['used'])) . ' used' ?>.
  Balance <?= h(money(balance($sid))) ?>. <a href="/?p=bill&amp;id=<?= h($sid) ?>">Open bill</a></p>
  <div class="row">
    <?php if ($s['status'] === 'active'): ?><?= form('pause') . $sessionField ?><button>Pause</button></form>
    <?php else: ?><?= form('resume') . $sessionField ?><button>Resume</button></form><?php endif ?>
    <?= form('stop') . $sessionField ?><button class="danger" data-confirm="Stop this session?">Stop</button></form>
    <?= form('move', 'row') . $sessionField ?><select name="to">
      <?php foreach (all("SELECT id, name FROM computers WHERE id NOT IN (SELECT computer_id FROM sessions WHERE status IN ('active','paused')) ORDER BY name") as $o): ?>
        <option value="<?= h($o['id']) ?>"><?= h($o['name']) ?></option>
      <?php endforeach ?></select><button>Move</button></form>
  </div>
</div>
<?php endif ?>

<?php if (!$s || $s['mode'] === 'prepaid'): ?>
<div class="card">
  <h2><?= $s ? 'Add time' : 'Start prepaid' ?></h2>
  <?= form('sell_time', 'row') . $hidden ?>
    <select name="rate_id"><?= rate_options() ?></select>
    <input name="minutes" type="number" min="1" max="1440" placeholder="Minutes (per-minute only)">
    <select name="method">
      <option value="cash">Cash</option>
      <?php if (config()['mpesa']['enabled']): ?><option value="stk">M-Pesa prompt</option><?php endif ?>
      <option value="mpesa">M-Pesa code (manual)</option>
    </select>
    <input name="phone" placeholder="Phone (prompt)">
    <input name="code" placeholder="M-Pesa code (manual)">
    <button><?= $s ? 'Add' : 'Start' ?></button>
  </form>
</div>
<?php endif ?>

<?php if (!$s): ?>
<div class="card">
  <h2>Start postpaid</h2>
  <?= form('start_postpaid', 'row') . $hidden ?><select name="rate_id"><?= rate_options('per_minute') ?></select><button>Start</button></form>
</div>
<?php endif ?>

<?php if ($u['role'] === 'owner' && (!$s || $s['mode'] === 'prepaid')): ?>
<div class="card">
  <h2>Free time (logged)</h2>
  <?= form('free_time', 'row') . $hidden ?><select name="rate_id"><?= rate_options() ?></select>
  <input name="minutes" type="number" min="1" max="600" placeholder="Minutes" required><input name="reason" placeholder="Reason" required><button>Grant</button></form>
</div>
<?php endif ?>

<div class="card">
  <h2>Computer</h2>
  <div class="row">
    <?php foreach (['wake' => 'Wake', 'restart' => 'Restart', 'shutdown' => 'Shut down'] as $type => $label): ?>
      <?= form('command') . $hidden ?><input type="hidden" name="type" value="<?= h($type) ?>"><button data-confirm="<?= h($label) ?> this PC?"><?= h($label) ?></button></form>
    <?php endforeach ?>
    <?= form('command', 'row') . $hidden ?><input type="hidden" name="type" value="message"><input name="payload" placeholder="Message to the customer" required><button>Send</button></form>
  </div>
</div>
