<?php
declare(strict_types=1);

/** Handle every dashboard form. Returns a success message. */
function do_action(string $a, array $u): string
{
    $uid = (int) $u['id'];
    $int = fn (string $k) => (int) ($_POST[$k] ?? 0);
    $str = fn (string $k) => trim((string) ($_POST[$k] ?? ''));
    $num = fn (string $k) => round((float) ($_POST[$k] ?? 0), 2);
    $computerOf = fn (int $sid) => (int) session_row($sid)['computer_id'];

    switch ($a) {
        case 'sell_time':
            $shift = need_shift($uid);
            if ($str('method') === 'stk') {
                $r = rate($int('rate_id'));
                [$seconds, $price] = quote($r, $int('minutes'));
                $sid = open_session_id($int('computer_id'));
                if ($sid && session_row($sid)['mode'] !== 'prepaid') {
                    throw new Refused('This is a pay-later session.');
                }
                stk_push($str('phone'), ['computer_id' => $int('computer_id'), 'session_id' => $sid, 'rate_id' => $r['id'],
                    'purpose' => 'time', 'seconds' => $seconds, 'amount' => $price, 'shift_id' => $shift]);
                return 'Prompt sent. Time is added when the payment is confirmed.';
            }
            sell_time($int('computer_id'), $int('rate_id'), $int('minutes'), $shift, $str('method'), $str('code'));
            network_sync($int('computer_id'));
            return 'Time added.';

        case 'start_postpaid':
            need_shift($uid);
            start_session($int('computer_id'), $int('rate_id'), 'postpaid');
            network_sync($int('computer_id'));
            return 'Session started.';

        case 'free_time':
            need_owner($u);
            $minutes = $int('minutes');
            $sid = open_session_id($int('computer_id'));
            if ($minutes < 1 || $minutes > 600) {
                throw new Refused('Enter 1 to 600 minutes.');
            }
            if ($sid) {
                add_time($sid, $minutes * 60, 0);
            } else {
                start_session($int('computer_id'), $int('rate_id'), 'prepaid', $minutes * 60, 0);
            }
            audit($uid, 'free_time', ['computer' => $int('computer_id'), 'minutes' => $minutes, 'reason' => $str('reason')]);
            network_sync($int('computer_id'));
            return 'Free time granted and logged.';

        case 'pause':
        case 'resume':
        case 'stop':
            $sid = $int('session_id');
            ['pause' => 'pause_session', 'resume' => 'resume_session', 'stop' => 'stop_session'][$a]($sid);
            audit($uid, $a, ['session' => $sid]);
            network_sync($computerOf($sid));
            return 'Done.';

        case 'move':
            $sid = $int('session_id');
            $from = $computerOf($sid);
            move_session($sid, $int('to'));
            audit($uid, 'move', ['session' => $sid, 'from' => $from, 'to' => $int('to')]);
            network_sync($from);
            network_sync($int('to'));
            return 'Session moved.';

        case 'add_item':
        case 'walkin':
            $shift = need_shift($uid);
            $svc = one('SELECT * FROM services WHERE id=? AND active', [$int('service_id')]) ?? throw new Refused('Choose a service.');
            $qty = $int('quantity');
            if ($qty < 1 || $qty > 10000) {
                throw new Refused('Enter a quantity.');
            }
            $sid = $a === 'add_item' ? $int('session_id') : null;
            tx(function () use ($sid, $shift, $svc, $qty, $str) {
                q('INSERT INTO sale_items (session_id, shift_id, description, quantity, unit_price) VALUES (?,?,?,?,?)',
                    [$sid, $shift, $svc['name'], $qty, $svc['price']]);
                if ($sid) {
                    settle($sid);
                } else {
                    record_payment(null, $qty * (float) $svc['price'], $shift, $str('method'), $str('code'));
                }
            });
            return $sid ? 'Added to the bill.' : 'Sale recorded: ' . money($qty * (float) $svc['price']);

        case 'pay':
            $shift = need_shift($uid);
            $sid = $int('session_id');
            if ($str('method') === 'stk') {
                stk_push($str('phone'), ['session_id' => $sid, 'purpose' => 'bill', 'amount' => balance($sid), 'shift_id' => $shift]);
                return 'Prompt sent. The bill clears when the payment is confirmed.';
            }
            tx(function () use ($sid, $num, $shift, $str) {
                session_row($sid, true);
                $amount = $num('amount');
                if ($amount > balance($sid)) {
                    throw new Refused('That is more than the balance. Give change and enter the amount owed.');
                }
                record_payment($sid, $amount, $shift, $str('method'), $str('code'));
            });
            return 'Payment recorded.';

        case 'void_item':
            need_owner($u);
            $item = one('UPDATE sale_items SET voided=TRUE WHERE id=? RETURNING *', [$int('item_id')]);
            if ($item && $item['session_id']) {
                settle((int) $item['session_id']);
            }
            audit($uid, 'void_item', ['item' => $int('item_id'), 'reason' => $str('reason')]);
            return 'Item voided. If it was already paid, refund the money too.';

        case 'waive':
            need_owner($u);
            $sid = $int('session_id');
            tx(function () use ($sid, $uid, $str) {
                if (session_row($sid, true)['status'] !== 'ending') {
                    throw new Refused('Stop the session first.');
                }
                $owed = balance($sid);
                q('UPDATE sessions SET time_charge = time_charge - ? WHERE id=?', [$owed, $sid]);
                settle($sid);
                audit($uid, 'waive', ['session' => $sid, 'amount' => $owed, 'reason' => $str('reason')]);
            });
            return 'Balance written off and logged.';

        case 'refund':
            need_owner($u);
            $shift = need_shift($uid);
            $sid = $int('session_id');
            $amount = $num('amount');
            tx(function () use ($sid, $amount, $shift, $uid, $str) {
                session_row($sid, true);
                $paid = (float) one("SELECT COALESCE(SUM(amount),0) v FROM payments WHERE session_id=? AND status IN ('confirmed','unverified')", [$sid])['v'];
                if ($amount <= 0 || $amount > $paid) {
                    throw new Refused('Refund must be between zero and what was paid.');
                }
                q("INSERT INTO payments (session_id, shift_id, purpose, method, amount, status) VALUES (?,?,'refund','cash',?,'confirmed')",
                    [$sid, $shift, -$amount]);
                // A refund also reduces the charge, so it does not reappear as a debt.
                q('UPDATE sessions SET time_charge = time_charge - ? WHERE id=?', [$amount, $sid]);
                settle($sid);
                audit($uid, 'refund', ['session' => $sid, 'amount' => $amount, 'reason' => $str('reason')]);
            });
            return 'Cash refund recorded.';

        case 'sell_voucher':
            $code = sell_voucher($int('rate_id'), need_shift($uid), $str('method'), $str('code'));
            return 'Voucher code: ' . substr($code, 0, 4) . '-' . substr($code, 4);

        case 'open_shift':
            if (open_shift($uid)) {
                throw new Refused('Your shift is already open.');
            }
            q('INSERT INTO shifts (attendant_id, opening_float) VALUES (?,?)', [$uid, max(0, $num('float'))]);
            return 'Shift opened.';

        case 'payout':
            $shift = need_shift($uid);
            if ($num('amount') <= 0 || $str('reason') === '') {
                throw new Refused('Enter an amount and a reason.');
            }
            q('INSERT INTO payouts (shift_id, amount, reason) VALUES (?,?,?)', [$shift, $num('amount'), $str('reason')]);
            audit($uid, 'payout', ['amount' => $num('amount'), 'reason' => $str('reason')]);
            return 'Payout recorded.';

        case 'close_shift':
            $shift = need_shift($uid);
            if ($str('counted') === '') {
                throw new Refused('Count the cash and enter the amount.');
            }
            $expected = expected_cash($shift);
            q('UPDATE shifts SET closed_at=now(), expected_cash=?, counted_cash=? WHERE id=?', [$expected, $num('counted'), $shift]);
            return 'Shift closed. Difference: ' . money($num('counted') - $expected);

        case 'command':
            $type = $str('type');
            $c = one('SELECT * FROM computers WHERE id=?', [$int('computer_id')]) ?? throw new Refused('Unknown computer.');
            if ($type === 'wake') {
                wake($c);
                return 'Wake signal sent.';
            }
            if (!in_array($type, ['restart', 'shutdown', 'message'], true)) {
                throw new Refused('Unknown command.');
            }
            q('INSERT INTO commands (computer_id, type, payload) VALUES (?,?,?)', [$c['id'], $type, mb_substr($str('payload'), 0, 200)]);
            audit($uid, "command_$type", ['computer' => $c['id']]);
            return 'Command queued.';

        case 'verify_payment':
            need_owner($u);
            $ok = $str('result') === 'ok';
            $p = one("UPDATE payments SET status=? WHERE id=? AND status='unverified' RETURNING *", [$ok ? 'confirmed' : 'failed', $int('payment_id')]);
            if ($p && $p['session_id']) {
                settle((int) $p['session_id']);
            }
            audit($uid, 'verify_payment', ['payment' => $int('payment_id'), 'ok' => $ok]);
            return 'Updated.';

        case 'add_computer':
            need_owner($u);
            if (!filter_var($str('ip'), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || !filter_var($str('mac'), FILTER_VALIDATE_MAC) || $str('name') === '') {
                throw new Refused('Enter a name, MAC address and IPv4 address.');
            }
            q('INSERT INTO computers (name, mac, ip, enrol_code) VALUES (?,?,?,?)', [$str('name'), $str('mac'), $str('ip'), strtoupper(bin2hex(random_bytes(4)))]);
            audit($uid, 'add_computer', ['name' => $str('name')]);
            return 'Computer added.';

        case 're_enrol':
            need_owner($u);
            q('UPDATE computers SET token_hash=NULL, enrol_code=? WHERE id=?', [strtoupper(bin2hex(random_bytes(4))), $int('computer_id')]);
            audit($uid, 're_enrol', ['computer' => $int('computer_id')]);
            return 'New enrolment code created.';

        case 'add_rate':
            need_owner($u);
            $kind = $str('kind') === 'bundle' ? 'bundle' : 'per_minute';
            if ($str('name') === '' || ($kind === 'bundle' ? ($int('minutes') < 1 || $num('price') <= 0) : $num('per_minute') <= 0)) {
                throw new Refused('Bundles need minutes and price. Per-minute prices need a rate.');
            }
            q('INSERT INTO rates (name, kind, per_minute, min_charge, minutes, price, speed_kbps) VALUES (?,?,?,?,?,?,?)',
                [$str('name'), $kind, $kind === 'bundle' ? null : $num('per_minute'), max(0, $num('min_charge')),
                 $kind === 'bundle' ? $int('minutes') : null, $kind === 'bundle' ? $num('price') : null, $int('speed_kbps') ?: null]);
            audit($uid, 'add_rate', $_POST);
            return 'Price added.';

        case 'retire_rate':
            need_owner($u);
            q('UPDATE rates SET active=FALSE WHERE id=?', [$int('rate_id')]);
            audit($uid, 'retire_rate', ['rate' => $int('rate_id')]);
            return 'Price retired. To change a price, retire it and add a new one.';

        case 'add_service':
            need_owner($u);
            if ($str('name') === '' || $num('price') <= 0) {
                throw new Refused('Enter a name and price.');
            }
            q('INSERT INTO services (name, price) VALUES (?,?)', [$str('name'), $num('price')]);
            audit($uid, 'add_service', ['name' => $str('name'), 'price' => $num('price')]);
            return 'Service added.';

        case 'retire_service':
            need_owner($u);
            q('UPDATE services SET active=FALSE WHERE id=?', [$int('service_id')]);
            audit($uid, 'retire_service', ['service' => $int('service_id')]);
            return 'Service retired.';

        case 'save_user':
            need_owner($u);
            if ($str('username') === '' || strlen($str('password')) < 8) {
                throw new Refused('Enter a username and a password of at least 8 characters.');
            }
            $role = $str('role') === 'owner' ? 'owner' : 'attendant';
            q('INSERT INTO users (username, password_hash, role) VALUES (?,?,?)
               ON CONFLICT (username) DO UPDATE SET password_hash=EXCLUDED.password_hash, role=EXCLUDED.role, active=TRUE',
                [$str('username'), password_hash($str('password'), PASSWORD_DEFAULT), $role]);
            audit($uid, 'save_user', ['username' => $str('username'), 'role' => $role]);
            return 'Staff account saved.';

        case 'disable_user':
            need_owner($u);
            if ($int('user_id') === $uid) {
                throw new Refused('You cannot disable yourself.');
            }
            q('UPDATE users SET active=FALSE WHERE id=?', [$int('user_id')]);
            audit($uid, 'disable_user', ['user' => $int('user_id')]);
            return 'Account disabled.';

        default:
            throw new Refused('Unknown action.');
    }
}
