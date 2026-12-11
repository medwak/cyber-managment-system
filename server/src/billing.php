<?php
declare(strict_types=1);

const OFFLINE_AFTER = 30; // seconds without a heartbeat

/* ---------- pure rules ---------- */

/** [seconds, price] for buying prepaid time. */
function quote(array $rate, int $minutes = 0): array
{
    if ($rate['kind'] === 'bundle') {
        return [(int) $rate['minutes'] * 60, (float) $rate['price']];
    }
    if ($minutes < 1 || $minutes > 1440) {
        throw new Refused('Enter the number of minutes (1 to 1440).');
    }
    return [$minutes * 60, round(max((float) $rate['min_charge'], $minutes * (float) $rate['per_minute']), 2)];
}

function postpaid_charge(array $rate, int $seconds): float
{
    return round(max((float) $rate['min_charge'], ceil($seconds / 60) * (float) $rate['per_minute']), 2);
}

/* ---------- reads ---------- */

function rate(int $id): array
{
    return one('SELECT * FROM rates WHERE id=? AND active', [$id]) ?? throw new Refused('Choose a price.');
}

function session_row(int $id, bool $lock = false): array
{
    $s = one('SELECT *, GREATEST(0, FLOOR(EXTRACT(EPOCH FROM (COALESCE(ended_at, paused_at, now()) - started_at)))
                      - seconds_paused)::int AS used
              FROM sessions WHERE id=?' . ($lock ? ' FOR UPDATE' : ''), [$id]);
    return $s ?? throw new Refused('Session not found.');
}

function open_session_id(int $computerId): ?int
{
    $r = one("SELECT id FROM sessions WHERE computer_id=? AND status IN ('active','paused')", [$computerId]);
    return $r ? (int) $r['id'] : null;
}

/** What is still owed. For a running postpaid session this is the charge so far. */
function balance(int $sessionId): float
{
    $s = session_row($sessionId);
    $time = (float) $s['time_charge'];
    if ($s['mode'] === 'postpaid' && in_array($s['status'], ['active', 'paused'], true)) {
        $time = postpaid_charge(one('SELECT * FROM rates WHERE id=?', [$s['rate_id']]), (int) $s['used']);
    }
    $items = (float) one('SELECT COALESCE(SUM(quantity*unit_price),0) v FROM sale_items WHERE session_id=? AND NOT voided', [$sessionId])['v'];
    $paid = (float) one("SELECT COALESCE(SUM(amount),0) v FROM payments WHERE session_id=? AND status IN ('confirmed','unverified')", [$sessionId])['v'];
    return round($time + $items - $paid, 2);
}

/** Move a finished session between 'ending' (money owed) and 'closed'. */
function settle(int $sessionId): void
{
    $s = session_row($sessionId, true);
    if (in_array($s['status'], ['ending', 'closed'], true)) {
        q('UPDATE sessions SET status=? WHERE id=?', [balance($sessionId) > 0 ? 'ending' : 'closed', $sessionId]);
    }
}

/* ---------- session changes ---------- */

function start_session(int $computerId, int $rateId, string $mode, int $seconds = 0, float $price = 0): int
{
    return tx(function () use ($computerId, $rateId, $mode, $seconds, $price) {
        one('SELECT id FROM computers WHERE id=? FOR UPDATE', [$computerId]) ?? throw new Refused('Unknown computer.');
        if (open_session_id($computerId)) {
            throw new Refused('That computer already has a session.');
        }
        $r = rate($rateId);
        if ($mode === 'postpaid' && $r['kind'] !== 'per_minute') {
            throw new Refused('Postpaid needs a per-minute price.');
        }
        if ($mode === 'prepaid' && $seconds <= 0) {
            throw new Refused('Prepaid needs purchased time.');
        }
        return (int) q("INSERT INTO sessions (computer_id, rate_id, mode, status, seconds_bought, time_charge)
                        VALUES (?,?,?,'active',?,?) RETURNING id",
            [$computerId, $rateId, $mode, $seconds, $price])->fetchColumn();
    });
}

function add_time(int $sessionId, int $seconds, float $price): void
{
    tx(function () use ($sessionId, $seconds, $price) {
        $s = session_row($sessionId, true);
        if ($s['mode'] !== 'prepaid' || !in_array($s['status'], ['active', 'paused'], true)) {
            throw new Refused('Only a running prepaid session can be extended.');
        }
        // Time already overrun (e.g. PC was offline) is not taken out of the new purchase.
        $overrun = max(0, (int) $s['used'] - (int) $s['seconds_bought']);
        q('UPDATE sessions SET seconds_bought = seconds_bought + ?, time_charge = time_charge + ? WHERE id=?',
            [$seconds + $overrun, $price, $sessionId]);
    });
}

/** If the PC is offline the pause is dated to when it was last seen, so an outage is not billed. */
function pause_session(int $sessionId, ?string $at = null): void
{
    tx(function () use ($sessionId, $at) {
        $s = session_row($sessionId, true);
        if ($s['status'] !== 'active') {
            throw new Refused('The session is not running.');
        }
        if ($at === null) {
            $c = one('SELECT last_heartbeat, EXTRACT(EPOCH FROM (now()-last_heartbeat)) AS age FROM computers WHERE id=?', [$s['computer_id']]);
            if ($c['last_heartbeat'] !== null && $c['age'] > OFFLINE_AFTER) {
                $at = $c['last_heartbeat'];
            }
        }
        q("UPDATE sessions SET status='paused', paused_at = GREATEST(started_at, COALESCE(?::timestamptz, now())) WHERE id=?", [$at, $sessionId]);
    });
}

function resume_session(int $sessionId): void
{
    tx(function () use ($sessionId) {
        if (session_row($sessionId, true)['status'] !== 'paused') {
            throw new Refused('The session is not paused.');
        }
        q("UPDATE sessions SET status='active', seconds_paused = seconds_paused + FLOOR(EXTRACT(EPOCH FROM (now()-paused_at)))::int,
           paused_at=NULL WHERE id=?", [$sessionId]);
    });
}

function move_session(int $sessionId, int $toComputer): void
{
    tx(function () use ($sessionId, $toComputer) {
        $s = session_row($sessionId, true);
        one('SELECT id FROM computers WHERE id=? FOR UPDATE', [$toComputer]) ?? throw new Refused('Unknown computer.');
        if (!in_array($s['status'], ['active', 'paused'], true) || open_session_id($toComputer)) {
            throw new Refused('Cannot move: that computer is busy or the session has ended.');
        }
        q('UPDATE sessions SET computer_id=? WHERE id=?', [$toComputer, $sessionId]);
    });
}

function stop_session(int $sessionId): void
{
    tx(function () use ($sessionId) {
        $s = session_row($sessionId, true);
        if (!in_array($s['status'], ['active', 'paused'], true)) {
            return;
        }
        $charge = (float) $s['time_charge'];
        if ($s['mode'] === 'postpaid') {
            $charge = postpaid_charge(one('SELECT * FROM rates WHERE id=?', [$s['rate_id']]), (int) $s['used']);
        }
        q("UPDATE sessions SET status='ending', ended_at=COALESCE(paused_at, now()), time_charge=? WHERE id=?", [$charge, $sessionId]);
        settle($sessionId);
    });
}

/** End a prepaid session whose time is used up. Returns true if it ended. */
function expire_if_due(int $sessionId): bool
{
    return tx(function () use ($sessionId) {
        $s = session_row($sessionId, true);
        if ($s['status'] === 'active' && $s['mode'] === 'prepaid' && $s['used'] >= $s['seconds_bought']) {
            stop_session($sessionId);
            return true;
        }
        return false;
    });
}
