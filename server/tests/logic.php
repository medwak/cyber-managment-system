<?php
// Run against a THROWAWAY database: CYBER_CONFIG=/path/config.php php tests/logic.php
declare(strict_types=1);
foreach (['db', 'billing', 'payments', 'mpesa', 'network', 'agent_api'] as $f) {
    require __DIR__ . "/../src/$f.php";
}
define('NO_LOOP', 1);
require __DIR__ . '/../bin/worker.php';

$fail = 0;
function check(string $name, mixed $got, mixed $want): void
{
    global $fail;
    $ok = is_float($want) ? abs((float) $got - $want) < 0.005 : $got === $want;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok ? '' : "  got " . var_export($got, true) . " want " . var_export($want, true)) . "\n";
    $fail += $ok ? 0 : 1;
}
function refused(string $name, callable $fn): void
{
    try { $fn(); check($name, 'no error', 'Refused'); } catch (Refused $e) { check($name, 'Refused', 'Refused'); }
}

db()->exec('TRUNCATE audit_log, commands, vouchers, payouts, payments, sale_items, sessions, shifts, computers RESTART IDENTITY CASCADE');
$owner = (int) one("SELECT id FROM users WHERE username='boss'")['id'];
$pc1 = (int) q("INSERT INTO computers (name, mac, ip, enrol_code) VALUES ('PC 1','aa:bb:cc:dd:ee:01','10.0.20.11','CODE0001') RETURNING id")->fetchColumn();
$pc2 = (int) q("INSERT INTO computers (name, mac, ip, enrol_code) VALUES ('PC 2','aa:bb:cc:dd:ee:02','10.0.20.12','CODE0002') RETURNING id")->fetchColumn();
$perMin = (int) one("SELECT id FROM rates WHERE kind='per_minute'")['id'];
$hour = (int) one("SELECT id FROM rates WHERE minutes=60")['id'];
$shift = (int) q('INSERT INTO shifts (attendant_id, opening_float) VALUES (?,200) RETURNING id', [$owner])->fetchColumn();

// --- pricing
check('bundle quote', quote(rate($hour))[1], 50.0);
check('per-minute quote 10 min', quote(rate($perMin), 10)[1], 10.0);
check('minimum charge applies', quote(rate($perMin), 2)[1], 5.0);
refused('0 minutes refused', fn () => quote(rate($perMin), 0));
check('postpaid rounds up to the minute', postpaid_charge(rate($perMin), 61), 5.0);
check('postpaid 7m01s = 8 min', postpaid_charge(rate($perMin), 421), 8.0);

// --- prepaid sale, extension, one open session per PC
$sid = sell_time($pc1, $hour, 0, $shift, 'cash', null);
check('prepaid bought 3600s', session_row($sid)['seconds_bought'], 3600);
check('prepaid fully paid', balance($sid), 0.0);
check('status active', session_row($sid)['status'], 'active');
sell_time($pc1, $perMin, 30, $shift, 'cash', null);
check('extension adds time', session_row($sid)['seconds_bought'], 5400);
refused('cannot start second session on same PC', fn () => start_session($pc1, $perMin, 'postpaid'));

// --- pause does not use time; offline pause is dated to last heartbeat
q("UPDATE sessions SET started_at = now() - interval '10 minutes' WHERE id=?", [$sid]);
check('10 minutes used', session_row($sid)['used'] >= 600 && session_row($sid)['used'] <= 602, true);
q("UPDATE computers SET last_heartbeat = now() - interval '5 minutes' WHERE id=?", [$pc1]);
pause_session($sid);
check('offline pause counts only until last heartbeat (~5 min)', abs(session_row($sid)['used'] - 300) <= 2, true);
q("UPDATE sessions SET paused_at = paused_at - interval '20 minutes', started_at = started_at - interval '20 minutes' WHERE id=?", [$sid]);
resume_session($sid);
check('paused time excluded after resume', abs(session_row($sid)['used'] - 300) <= 3, true);

// --- expiry
q("UPDATE sessions SET started_at = now() - interval '2 hours' WHERE id=?", [$sid]);
check('prepaid expires when time is up', expire_if_due($sid), true);
check('fully paid expired session closes', session_row($sid)['status'], 'closed');

// --- extension after overrun does not lose time
$sid = sell_time($pc1, $hour, 0, $shift, 'cash', null);
q("UPDATE sessions SET started_at = now() - interval '65 minutes' WHERE id=?", [$sid]); // 5 min overrun, worker missed it
sell_time($pc1, $hour, 0, $shift, 'cash', null);
$left = session_row($sid)['seconds_bought'] - session_row($sid)['used'];
check('overrun not taken out of new purchase (~60 min left)', abs($left - 3600) <= 3, true);
stop_session($sid);

// --- postpaid, services, payment, balance
$sid = start_session($pc2, $perMin, 'postpaid');
q("UPDATE sessions SET started_at = now() - interval '25 minutes' WHERE id=?", [$sid]);
check('postpaid balance so far (25 min)', balance($sid), 25.0);
q('INSERT INTO sale_items (session_id, shift_id, description, quantity, unit_price) VALUES (?,?,?,?,?)', [$sid, $shift, 'Print', 3, 10]);
check('balance includes items', balance($sid), 55.0);
stop_session($sid);
check('stopped session with debt is ending', session_row($sid)['status'], 'ending');
refused('zero payment refused', fn () => record_payment($sid, 0, $shift));
record_payment($sid, 30, $shift);
check('partial payment leaves balance', balance($sid), 25.0);
check('still ending', session_row($sid)['status'], 'ending');
record_payment($sid, 25, $shift);
check('paid in full closes session', session_row($sid)['status'], 'closed');

// --- manual M-Pesa code: unverified, unique
$sid = start_session($pc2, $perMin, 'prepaid', 600, 10);
refused('bad M-Pesa code refused', fn () => record_payment($sid, 10, $shift, 'mpesa', 'abc'));
record_payment($sid, 10, $shift, 'mpesa', 'QWE1234567');
check('manual code held unverified', one("SELECT status FROM payments WHERE mpesa_receipt='QWE1234567'")['status'], 'unverified');
refused('M-Pesa code cannot be reused', fn () => record_payment($sid, 10, $shift, 'mpesa', 'qwe1234567'));
stop_session($sid);

// --- vouchers
$code = sell_voucher($hour, $shift, 'cash', null);
check('voucher is 8 chars', strlen($code), 8);
$sid = redeem_voucher(strtolower(substr($code, 0, 4) . '-' . substr($code, 4)), $pc1);
check('voucher gives an hour', session_row($sid)['seconds_bought'], 3600);
check('voucher session needs no payment', balance($sid), 0.0);
refused('voucher cannot be reused', fn () => redeem_voucher($code, $pc2));
refused('wrong voucher refused', fn () => redeem_voucher('NOPE1234', $pc2));
refused('voucher for per-minute rate refused', fn () => sell_voucher($perMin, $shift, 'cash', null));
stop_session($sid);

// --- M-Pesa: callbacks are idempotent and amount-checked
q("INSERT INTO payments (computer_id, rate_id, purpose, seconds, method, amount, status, phone, checkout_request_id)
   VALUES (?,?,'time',3600,'mpesa',50,'pending','254712345678','ws_CO_1')", [$pc1, $hour]);
check('first callback credits', finish_mpesa('ws_CO_1', true, 'RCP1234567', 50.0), $pc1);
$sid = open_session_id($pc1);
check('time credited once', session_row($sid)['seconds_bought'], 3600);
check('repeat callback ignored', finish_mpesa('ws_CO_1', true, 'RCP1234567', 50.0), null);
check('still credited once', session_row($sid)['seconds_bought'], 3600);
check('receipt stored', one("SELECT mpesa_receipt FROM payments WHERE checkout_request_id='ws_CO_1'")['mpesa_receipt'], 'RCP1234567');
q("INSERT INTO payments (computer_id, rate_id, purpose, seconds, method, amount, status, phone, checkout_request_id)
   VALUES (?,?,'time',3600,'mpesa',50,'pending','254712345679','ws_CO_2')", [$pc1, $hour]);
check('underpaid callback fails the payment', finish_mpesa('ws_CO_2', true, 'RCP7654321', 10.0), null);
check('status failed', one("SELECT status FROM payments WHERE checkout_request_id='ws_CO_2'")['status'], 'failed');
check('no time added for underpayment', session_row($sid)['seconds_bought'], 3600);
q("INSERT INTO payments (computer_id, rate_id, purpose, seconds, method, amount, status, phone, checkout_request_id)
   VALUES (?,?,'time',3600,'mpesa',50,'pending','254712345670','ws_CO_3')", [$pc1, $hour]);
finish_mpesa('ws_CO_3', false);
check('cancelled prompt adds nothing', session_row($sid)['seconds_bought'], 3600);
// callback that arrives after the PC's session ended starts a fresh one
stop_session($sid);
q("INSERT INTO payments (session_id, computer_id, rate_id, purpose, seconds, method, amount, status, phone, checkout_request_id)
   VALUES (?,?,?,'time',3600,'mpesa',50,'pending','254712345671','ws_CO_4')", [$sid, $pc1, $hour]);
finish_mpesa('ws_CO_4', true, 'RCP1111111', 50.0);
check('late payment starts a new session', open_session_id($pc1) !== null && open_session_id($pc1) !== $sid, true);
// M-Pesa bill payment clears an unpaid bill
$sid = start_session($pc2, $perMin, 'postpaid');
q("UPDATE sessions SET started_at = now() - interval '20 minutes' WHERE id=?", [$sid]);
stop_session($sid);
q("INSERT INTO payments (session_id, shift_id, purpose, method, amount, status, phone, checkout_request_id)
   VALUES (?,?,'bill','mpesa',20,'pending','254712345672','ws_CO_5')", [$sid, $shift]);
finish_mpesa('ws_CO_5', true, 'RCP2222222', 20.0);
check('M-Pesa bill payment closes the bill', session_row($sid)['status'], 'closed');

// --- shift cash
$cash = (float) one("SELECT COALESCE(SUM(amount),0) v FROM payments WHERE shift_id=? AND method='cash' AND status='confirmed'", [$shift])['v'];
check('expected cash = float + cash sales', expected_cash($shift), 200 + $cash);
q('INSERT INTO payouts (shift_id, amount, reason) VALUES (?,25,?)', [$shift, 'milk']);
check('payout reduces expected cash', expected_cash($shift), 200 + $cash - 25);

// --- worker: expires sessions of online PCs, leaves offline ones for heartbeat to decide
foreach ([$pc1, $pc2] as $c) { if ($s = open_session_id($c)) { stop_session($s); } }
$a = sell_time($pc1, $hour, 0, $shift, 'cash', null);
$b = sell_time($pc2, $hour, 0, $shift, 'cash', null);
q("UPDATE sessions SET started_at = now() - interval '2 hours'");
q('UPDATE computers SET last_heartbeat = now() WHERE id=?', [$pc1]);
q("UPDATE computers SET last_heartbeat = now() - interval '10 minutes' WHERE id=?", [$pc2]);
tick(1);
check('worker ends session of online PC', session_row($a)['status'], 'closed');
check('worker leaves offline PC session alone', session_row($b)['status'], 'active');
// heartbeat after power cut: pause at last-seen
q("UPDATE sessions SET started_at = now() - interval '30 minutes' WHERE id=?", [$b]);
q("UPDATE computers SET boot_id='old', last_heartbeat = now() - interval '20 minutes' WHERE id=?", [$pc2]);
heartbeat($pc2, 'new');
check('restart after outage pauses session', session_row($b)['status'], 'paused');
check('outage not billed (~10 of 30 min used)', abs(session_row($b)['used'] - 600) <= 3, true);

// --- agent API state
$st = agent_state($pc2);
check('paused session shows locked', $st['locked'], true);
resume_session($b);
$st = agent_state($pc2);
check('active session unlocked', $st['locked'], false);
check('seconds left reported', abs($st['seconds_left'] - 3000) <= 5, true);

echo $fail ? "\n$fail FAILED\n" : "\nAll passed\n";
exit($fail ? 1 : 0);
