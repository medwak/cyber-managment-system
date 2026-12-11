<?php
declare(strict_types=1);

const LIST_NAME = 'allowed';
const LIST_TAG = 'cybercafe';

function router(string $method, string $path, ?array $body = null): array
{
    $c = config()['mikrotik'];
    $ch = curl_init($c['url'] . $path);
    $opts = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 4,
             CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_USERPWD => "{$c['user']}:{$c['password']}",
             CURLOPT_HTTPHEADER => ['Content-Type: application/json']];
    if (!empty($c['ca_file'])) {
        $opts[CURLOPT_CAINFO] = $c['ca_file'];
    }
    if ($body !== null) {
        $opts[CURLOPT_POSTFIELDS] = json_encode($body);
    }
    curl_setopt_array($ch, $opts);
    $res = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($res === false || $status >= 300) {
        throw new RuntimeException("Router $method $path failed ($status) " . curl_error($ch));
    }
    return json_decode($res, true) ?? [];
}

/** Make the router match the database for one computer. Router errors are logged, never fatal. */
function network_sync(int $computerId): void
{
    if (!config()['mikrotik']['enabled']) {
        return;
    }
    try {
        $c = one('SELECT name, host(ip) AS ip FROM computers WHERE id=?', [$computerId]);
        $sid = open_session_id($computerId);
        $s = $sid ? session_row($sid) : null;
        $timeout = 0;
        if ($s && $s['status'] === 'active') {
            $timeout = $s['mode'] === 'prepaid' ? max(0, $s['seconds_bought'] - $s['used']) : 120;
        }
        $entries = router('GET', '/ip/firewall/address-list?list=' . LIST_NAME . '&address=' . urlencode($c['ip']));

        if ($timeout <= 0) {
            foreach ($entries as $e) {
                router('DELETE', '/ip/firewall/address-list/' . $e['.id']);
            }
            if ($entries) { // cut connections that are already open
                foreach (router('GET', '/ip/firewall/connection') as $conn) {
                    if (str_starts_with(($conn['src-address'] ?? '') . ':', $c['ip'] . ':')) {
                        router('DELETE', '/ip/firewall/connection/' . $conn['.id']);
                    }
                }
            }
            return;
        }
        if ($entries) {
            router('PATCH', '/ip/firewall/address-list/' . $entries[0]['.id'], ['timeout' => "{$timeout}s"]);
        } else {
            router('PUT', '/ip/firewall/address-list', ['list' => LIST_NAME, 'address' => $c['ip'], 'timeout' => "{$timeout}s", 'comment' => LIST_TAG]);
        }
        $kbps = (int) one('SELECT COALESCE(speed_kbps,0) v FROM rates WHERE id=?', [$s['rate_id']])['v'];
        $name = 'cyber-' . $computerId;
        $queue = router('GET', '/queue/simple?name=' . urlencode($name));
        $limit = $kbps ? "{$kbps}k/{$kbps}k" : '0/0'; // 0 = unlimited
        if ($queue) {
            router('PATCH', '/queue/simple/' . $queue[0]['.id'], ['max-limit' => $limit, 'target' => $c['ip'] . '/32']);
        } else {
            router('PUT', '/queue/simple', ['name' => $name, 'target' => $c['ip'] . '/32', 'max-limit' => $limit]);
        }
    } catch (Throwable $e) {
        error_log($e->getMessage());
    }
}

function wake(array $computer): void
{
    $c = config()['mikrotik'];
    if (!$c['enabled']) {
        throw new Refused('Wake-on-LAN is sent through the router, which is not switched on in config.php.');
    }
    try {
        router('POST', '/tool/wol', ['mac' => $computer['mac'], 'interface' => $c['wol_interface']]);
    } catch (RuntimeException $e) {
        throw new Refused('The router did not accept the wake request.');
    }
}
