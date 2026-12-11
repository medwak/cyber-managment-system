<?php
// Runs forever: ends expired sessions, keeps the router in step, chases M-Pesa results.
declare(strict_types=1);
foreach (['db', 'billing', 'payments', 'mpesa', 'network'] as $f) {
    require_once __DIR__ . "/../src/$f.php";
}

function tick(int $n): void
{
    // A PC that is offline is left alone: its next heartbeat decides whether the gap was an outage.
    $due = all("SELECT s.id, s.computer_id FROM sessions s JOIN computers c ON c.id=s.computer_id
                WHERE s.status='active' AND s.mode='prepaid'
                AND (c.last_heartbeat IS NULL OR c.last_heartbeat > now() - make_interval(secs => ?))", [OFFLINE_AFTER]);
    foreach ($due as $s) {
        if (expire_if_due((int) $s['id'])) {
            network_sync((int) $s['computer_id']);
        }
    }
    // Every 30 seconds re-apply router state (covers postpaid refresh and any failed call).
    if ($n % 6 === 0) {
        foreach (all('SELECT id FROM computers') as $c) {
            network_sync((int) $c['id']);
        }
        query_pending_mpesa();
    }
}

if (!defined('NO_LOOP')) {
    for ($n = 0; ; $n++) {
        try {
            tick($n);
        } catch (Throwable $e) {
            error_log($e->getMessage());
            exit(1); // systemd restarts us with a fresh database connection
        }
        sleep(5);
    }
}
