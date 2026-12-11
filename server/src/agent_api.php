<?php
declare(strict_types=1);

function json_out(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

/** What the lock screen should show. */
function agent_state(int $computerId): array
{
    $c = one('SELECT name FROM computers WHERE id=?', [$computerId]);
    $state = ['pc' => $c['name'], 'shop' => config()['shop_name'], 'locked' => true, 'status' => 'available',
              'seconds_left' => null, 'amount_due' => 0,
              'mpesa' => (bool) config()['mpesa']['enabled'],
              'rates' => array_map(fn ($r) => ['id' => (int) $r['id'], 'label' => "{$r['name']} - KSh " . (float) $r['price']],
                  all("SELECT * FROM rates WHERE active AND kind='bundle' ORDER BY minutes"))];
    $sid = open_session_id($computerId);
    if ($sid) {
        $s = session_row($sid);
        $state['status'] = $s['status'];
        $state['locked'] = $s['status'] !== 'active';
        if ($s['mode'] === 'prepaid') {
            $state['seconds_left'] = max(0, $s['seconds_bought'] - $s['used']);
        } else {
            $state['amount_due'] = balance($sid);
        }
    }
    $state['commands'] = all('SELECT id, type, payload FROM commands WHERE computer_id=? AND done_at IS NULL
                              AND created_at > now() - interval \'2 minutes\' ORDER BY id', [$computerId]);
    return $state;
}

function heartbeat(int $computerId, string $bootId): void
{
    $c = one('SELECT boot_id, last_heartbeat, EXTRACT(EPOCH FROM (now()-last_heartbeat)) AS gap FROM computers WHERE id=?', [$computerId]);
    $sid = open_session_id($computerId);
    // The PC restarted after a gap (power cut, crash): pause at the moment it was last seen.
    if ($sid && $c['boot_id'] !== null && $c['boot_id'] !== $bootId && $c['gap'] > OFFLINE_AFTER
        && session_row($sid)['status'] === 'active') {
        pause_session($sid, $c['last_heartbeat']);
        audit(null, 'auto_pause_after_restart', ['session' => $sid]);
    }
    q('UPDATE computers SET last_heartbeat=now(), boot_id=? WHERE id=?', [$bootId, $computerId]);
    if ($sid && expire_if_due($sid)) {
        network_sync($computerId);
    }
}

function agent_api(string $action): never
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        json_out(['error' => 'POST only'], 405);
    }
    $in = json_decode(file_get_contents('php://input'), true) ?: [];

    if ($action === 'register') {
        $token = bin2hex(random_bytes(32));
        $row = one('UPDATE computers SET token_hash=?, enrol_code=NULL WHERE enrol_code=? RETURNING id',
            [hash('sha256', $token), strtoupper(trim((string) ($in['code'] ?? '')))]);
        if (!$row) {
            sleep(2);
            json_out(['error' => 'Wrong enrolment code'], 403);
        }
        json_out(['token' => $token]);
    }

    $c = one('SELECT id FROM computers WHERE token_hash=?', [hash('sha256', $_SERVER['HTTP_X_DEVICE_TOKEN'] ?? '')]);
    if (!$c) {
        json_out(['error' => 'Unknown device'], 401);
    }
    $id = (int) $c['id'];

    try {
        switch ($action) {
            case 'heartbeat':
                heartbeat($id, (string) ($in['boot_id'] ?? ''));
                json_out(agent_state($id));

            case 'login':
                $fails = (int) one("SELECT COUNT(*) v FROM audit_log WHERE action='voucher_fail' AND details->>'computer'=?
                                    AND at > now() - interval '5 minutes'", [(string) $id])['v'];
                if ($fails >= 5) {
                    throw new Refused('Too many wrong codes. Ask the attendant.');
                }
                try {
                    redeem_voucher((string) ($in['voucher'] ?? ''), $id);
                } catch (Refused $e) {
                    audit(null, 'voucher_fail', ['computer' => (string) $id]);
                    throw $e;
                }
                network_sync($id);
                json_out(['ok' => true, 'message' => 'Voucher accepted.']);

            case 'topup':
                $r = rate((int) ($in['rate_id'] ?? 0));
                if ($r['kind'] !== 'bundle') {
                    throw new Refused('Choose a bundle.');
                }
                $sid = open_session_id($id);
                if ($sid && session_row($sid)['mode'] !== 'prepaid') {
                    throw new Refused('This is a pay-later session. Pay at the counter.');
                }
                [$seconds, $price] = quote($r);
                stk_push((string) ($in['phone'] ?? ''), ['computer_id' => $id, 'session_id' => $sid, 'rate_id' => $r['id'],
                    'purpose' => 'time', 'seconds' => $seconds, 'amount' => $price]);
                json_out(['ok' => true, 'message' => 'Enter your M-Pesa PIN on your phone.']);

            case 'command-result':
                q('UPDATE commands SET done_at=now(), result=? WHERE id=? AND computer_id=?',
                    [substr((string) ($in['result'] ?? ''), 0, 200), (int) ($in['id'] ?? 0), $id]);
                json_out(['ok' => true]);

            default:
                json_out(['error' => 'Not found'], 404);
        }
    } catch (Refused $e) {
        json_out(['ok' => false, 'message' => $e->getMessage()]);
    }
}
