<?php $shift = open_shift((int) $u['id']); ?>
<h1>Shift</h1>
<?php if (!$shift): ?>
<div class="card"><?= form('open_shift', 'row') ?><label>Cash in the drawer <input name="float" type="number" step="0.01" min="0" required></label><button>Open shift</button></form></div>
<?php else: ?>
<div class="card">
  <p>Opened <?= h(substr($shift['opened_at'], 0, 16)) ?> with <?= h(money($shift['opening_float'])) ?>.</p>
  <h2>Pay money out of the drawer</h2>
  <?= form('payout', 'row') ?><input name="amount" type="number" step="0.01" min="0.01" placeholder="Amount" required><input name="reason" placeholder="Reason" required><button>Record</button></form>
</div>
<div class="card">
  <h2>Close shift</h2>
  <p>Count the drawer first. The expected amount is shown after you submit.</p>
  <?= form('close_shift', 'row') ?><input name="counted" type="number" step="0.01" min="0" placeholder="Counted cash" required><button data-confirm="Close your shift?">Close</button></form>
</div>
<?php endif ?>
