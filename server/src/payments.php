<?php
declare(strict_types=1);

function open_shift(int $userId): ?array
{
    return one('SELECT * FROM shifts WHERE attendant_id=? AND closed_at IS NULL', [$userId]);
}

function need_shift(int $userId): int
{
    return (int) (open_shift($userId)['id'] ?? throw new Refused('Open your shift first (Shift page).'));
}

function expected_cash(int $shiftId): float
{
    return (float) one("SELECT s.opening_float
        + COALESCE((SELECT SUM(amount) FROM payments WHERE shift_id=s.id AND method='cash' AND status='confirmed'),0)
        - COALESCE((SELECT SUM(amount) FROM payouts WHERE shift_id=s.id),0) AS v
        FROM shifts s WHERE s.id=?", [$shiftId])['v'];
}

/** Cash, or an M-Pesa code typed in by hand (held as 'unverified' until the owner checks it). */
function record_payment(?int $sessionId, float $amount, int $shiftId, string $method = 'cash', ?string $code = null, string $purpose = 'bill'): int
{
    if ($amount <= 0) {
        throw new Refused('Amount must be more than zero.');
    }
    if ($method === 'mpesa') {
        $code = strtoupper(trim((string) $code));
        if (!preg_match('/^[A-Z0-9]{10}$/', $code)) {
            throw new Refused('Enter the 10-character M-Pesa code.');
        }
        if (one('SELECT 1 x FROM payments WHERE mpesa_receipt=?', [$code])) {
            throw new Refused('That M-Pesa code has already been used.');
        }
    } else {
        $method = 'cash';
        $code = null;
    }
    return tx(function () use ($sessionId, $amount, $shiftId, $method, $code, $purpose) {
        $id = (int) q('INSERT INTO payments (session_id, shift_id, purpose, method, amount, status, mpesa_receipt)
                       VALUES (?,?,?,?,?,?,?) RETURNING id',
            [$sessionId, $shiftId, $purpose, $method, $amount, $method === 'cash' ? 'confirmed' : 'unverified', $code])->fetchColumn();
        if ($sessionId) {
            settle($sessionId);
        }
        return $id;
    });
}

/** Counter sale of prepaid time: start or extend, and take the money, as one step. */
function sell_time(int $computerId, int $rateId, int $minutes, int $shiftId, string $method, ?string $code): int
{
    return tx(function () use ($computerId, $rateId, $minutes, $shiftId, $method, $code) {
        [$seconds, $price] = quote(rate($rateId), $minutes);
        $sid = open_session_id($computerId);
        if ($sid) {
            add_time($sid, $seconds, $price);
        } else {
            $sid = start_session($computerId, $rateId, 'prepaid', $seconds, $price);
        }
        record_payment($sid, $price, $shiftId, $method, $code, 'time');
        return $sid;
    });
}

function sell_voucher(int $rateId, int $shiftId, string $method, ?string $mpesaCode): string
{
    return tx(function () use ($rateId, $shiftId, $method, $mpesaCode) {
        $r = rate($rateId);
        if ($r['kind'] !== 'bundle') {
            throw new Refused('Vouchers are sold for bundles only.');
        }
        $pid = record_payment(null, (float) $r['price'], $shiftId, $method, $mpesaCode, 'voucher');
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        $code = '';
        for ($i = 0; $i < 8; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        q('INSERT INTO vouchers (code, rate_id, payment_id) VALUES (?,?,?)', [$code, $rateId, $pid]);
        return $code;
    });
}

function redeem_voucher(string $code, int $computerId): int
{
    return tx(function () use ($code, $computerId) {
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));
        $v = one('SELECT v.*, r.minutes, r.price FROM vouchers v JOIN rates r ON r.id=v.rate_id
                  JOIN payments p ON p.id=v.payment_id
                  WHERE v.code=? AND v.used_at IS NULL AND p.status<>\'failed\' FOR UPDATE OF v', [$code]);
        if (!$v) {
            throw new Refused('Voucher is invalid or already used.');
        }
        $seconds = (int) $v['minutes'] * 60;
        // The price is what was actually paid when the voucher was sold.
        $price = (float) one('SELECT amount FROM payments WHERE id=?', [$v['payment_id']])['amount'];
        $sid = open_session_id($computerId);
        if ($sid) {
            add_time($sid, $seconds, $price);
        } else {
            $sid = (int) q("INSERT INTO sessions (computer_id, rate_id, mode, status, seconds_bought, time_charge)
                            VALUES (?,?,'prepaid','active',?,?) RETURNING id", [$computerId, $v['rate_id'], $seconds, $price])->fetchColumn();
        }
        q('UPDATE payments SET session_id=? WHERE id=?', [$sid, $v['payment_id']]);
        q('UPDATE vouchers SET used_at=now() WHERE code=?', [$code]);
        return $sid;
    });
}

/**
 * Apply an M-Pesa result. Safe to call any number of times: only a 'pending' payment changes.
 * Returns the computer whose network access needs updating, if any.
 */
function finish_mpesa(string $checkoutId, bool $success, ?string $receipt = null, ?float $amount = null): ?int
{
    return tx(function () use ($checkoutId, $success, $receipt, $amount) {
        $p = one('SELECT * FROM payments WHERE checkout_request_id=? FOR UPDATE', [$checkoutId]);
        if (!$p) {
            return null;
        }
        if ($p['status'] !== 'pending') {
            // A late callback may carry the receipt for a payment already confirmed by status query.
            if ($success && $receipt && $p['status'] === 'confirmed' && !$p['mpesa_receipt']) {
                q('UPDATE payments SET mpesa_receipt=? WHERE id=?', [$receipt, $p['id']]);
            }
            return null;
        }
        if (!$success || ($amount !== null && $amount + 0.001 < (float) $p['amount'])) {
            q("UPDATE payments SET status='failed' WHERE id=?", [$p['id']]);
            return null;
        }
        q("UPDATE payments SET status='confirmed', mpesa_receipt=? WHERE id=?", [$receipt, $p['id']]);
        $sid = $p['session_id'] ? (int) $p['session_id'] : null;
        $computer = $p['computer_id'] ? (int) $p['computer_id'] : null;

        if ($p['purpose'] === 'time') {
            [$seconds, $price] = [(int) $p['seconds'], (float) $p['amount']];
            $open = open_session_id($computer);
            // Credit the session it was bought for; if that ended meanwhile, start a new one.
            if ($open && ($sid === null || $sid === $open) && session_row($open)['mode'] === 'prepaid') {
                add_time($open, $seconds, $price);
                $sid = $open;
            } elseif (!$open) {
                $sid = (int) q("INSERT INTO sessions (computer_id, rate_id, mode, status, seconds_bought, time_charge)
                                VALUES (?,?,'prepaid','active',?,?) RETURNING id",
                    [$computer, $p['rate_id'], $seconds, $price])->fetchColumn();
            } else {
                audit(null, 'mpesa_needs_attention', ['payment' => $p['id'], 'reason' => 'computer busy; refund or move']);
                return null;
            }
            q('UPDATE payments SET session_id=? WHERE id=?', [$sid, $p['id']]);
        }
        if ($sid) {
            settle($sid);
            $computer = (int) session_row($sid)['computer_id'];
        }
        return $computer;
    });
}
