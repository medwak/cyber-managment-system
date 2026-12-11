<?php
declare(strict_types=1);

function mpesa_call(string $path, ?array $body, string $auth): array
{
    $ch = curl_init(config()['mpesa']['base_url'] . $path);
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
             CURLOPT_HTTPHEADER => ["Authorization: $auth", 'Content-Type: application/json']];
    if ($body !== null) {
        $opts[CURLOPT_POSTFIELDS] = json_encode($body);
    }
    curl_setopt_array($ch, $opts);
    $res = curl_exec($ch);
    if ($res === false) {
        throw new Refused('M-Pesa is unreachable. Take cash, or enter the M-Pesa code by hand.');
    }
    return json_decode($res, true) ?? [];
}

function mpesa_signed(): array
{
    $m = config()['mpesa'];
    $t = mpesa_call('/oauth/v1/generate?grant_type=client_credentials', null, 'Basic ' . base64_encode("{$m['key']}:{$m['secret']}"));
    $token = $t['access_token'] ?? throw new Refused('M-Pesa login failed. Check the key and secret.');
    $stamp = (new DateTime('now', new DateTimeZone('Africa/Nairobi')))->format('YmdHis');
    return ["Bearer $token", [
        'BusinessShortCode' => $m['shortcode'],
        'Password' => base64_encode($m['shortcode'] . $m['passkey'] . $stamp),
        'Timestamp' => $stamp,
    ]];
}

function normalise_phone(string $phone): string
{
    $p = preg_replace('/\D/', '', $phone);
    if (preg_match('/^0([17]\d{8})$/', $p, $m)) {
        $p = '254' . $m[1];
    }
    if (!preg_match('/^254[17]\d{8}$/', $p)) {
        throw new Refused('Enter a Safaricom number such as 0712345678.');
    }
    return $p;
}

/**
 * Send an STK prompt. Nothing is credited here; that happens in finish_mpesa().
 * $p: computer_id, session_id, rate_id, purpose ('time'|'bill'), seconds, amount, shift_id
 */
function stk_push(string $phone, array $p): void
{
    if (!config()['mpesa']['enabled']) {
        throw new Refused('M-Pesa prompts are not switched on.');
    }
    $phone = normalise_phone($phone);
    $amount = (int) ceil($p['amount']);
    if ($amount < 1) {
        throw new Refused('Nothing to pay.');
    }
    if (one("SELECT 1 x FROM payments WHERE phone=? AND status='pending' AND created_at > now() - interval '60 seconds'", [$phone])) {
        throw new Refused('A prompt was just sent to that number. Wait a minute.');
    }
    $m = config()['mpesa'];
    [$auth, $body] = mpesa_signed();
    $res = mpesa_call('/mpesa/stkpush/v1/processrequest', $body + [
        'TransactionType' => $m['type'], 'Amount' => $amount, 'PartyA' => $phone, 'PartyB' => $m['party_b'],
        'PhoneNumber' => $phone, 'CallBackURL' => $m['callback_url'],
        'AccountReference' => 'CYBER', 'TransactionDesc' => 'Cyber cafe',
    ], $auth);
    if (($res['ResponseCode'] ?? '') !== '0') {
        throw new Refused('M-Pesa refused the request: ' . ($res['errorMessage'] ?? 'unknown error'));
    }
    q("INSERT INTO payments (session_id, shift_id, computer_id, rate_id, purpose, seconds, method, amount, status, phone, checkout_request_id)
       VALUES (?,?,?,?,?,?,'mpesa',?,'pending',?,?)",
        [$p['session_id'] ?? null, $p['shift_id'] ?? null, $p['computer_id'] ?? null, $p['rate_id'] ?? null,
         $p['purpose'], $p['seconds'] ?? null, $amount, $phone, $res['CheckoutRequestID']]);
}

/** Ask Safaricom about payments whose callback never arrived. */
function query_pending_mpesa(): void
{
    if (!config()['mpesa']['enabled']) {
        return;
    }
    $rows = all("SELECT checkout_request_id FROM payments WHERE status='pending'
                 AND created_at < now() - interval '45 seconds' AND created_at > now() - interval '1 day' LIMIT 5");
    foreach ($rows as $row) {
        try {
            [$auth, $body] = mpesa_signed();
            $res = mpesa_call('/mpesa/stkpushquery/v1/query', $body + ['CheckoutRequestID' => $row['checkout_request_id']], $auth);
            $code = (string) ($res['ResultCode'] ?? '');
            if ($code === '0') {
                $computer = finish_mpesa($row['checkout_request_id'], true);
                if ($computer) {
                    network_sync($computer);
                }
            } elseif (in_array($code, ['1', '1032', '1037', '2001'], true)) {
                finish_mpesa($row['checkout_request_id'], false);
            } // anything else: still processing, try again later
        } catch (Refused $e) {
            error_log($e->getMessage());
        }
    }
}
