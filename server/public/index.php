<?php
declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
// Static files when run with PHP's built-in server.
if (PHP_SAPI === 'cli-server' && in_array($path, ['/app.css', '/app.js'], true)) {
    return false;
}

foreach (['db', 'billing', 'payments', 'mpesa', 'network', 'agent_api', 'web', 'actions'] as $f) {
    require __DIR__ . "/../src/$f.php";
}

if (str_starts_with($path, '/api/agent/')) {
    agent_api(substr($path, strlen('/api/agent/')));
}

if (str_starts_with($path, '/api/mpesa/callback/')) {
    $secret = (string) config()['mpesa']['callback_secret'];
    if (!config()['mpesa']['enabled'] || strlen($secret) < 16 || $secret === 'LONG_RANDOM_SECRET'
        || !hash_equals($secret, substr($path, strlen('/api/mpesa/callback/')))) {
        json_out(['error' => 'Not found'], 404);
    }
    $cb = json_decode(file_get_contents('php://input'), true)['Body']['stkCallback'] ?? null;
    if ($cb) {
        $meta = array_column($cb['CallbackMetadata']['Item'] ?? [], 'Value', 'Name');
        $computer = finish_mpesa((string) $cb['CheckoutRequestID'], (int) $cb['ResultCode'] === 0,
            $meta['MpesaReceiptNumber'] ?? null, isset($meta['Amount']) ? (float) $meta['Amount'] : null);
        if ($computer) {
            network_sync($computer);
        }
    }
    json_out(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
}

if ($path !== '/') {
    http_response_code(404);
    exit('Not found');
}

session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Strict', 'cookie_secure' => !empty($_SERVER['HTTPS']), 'use_strict_mode' => true]);
header("Content-Security-Policy: default-src 'self'");
header('X-Frame-Options: DENY');
$_SESSION['csrf'] ??= bin2hex(random_bytes(16));
$u = user();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit('Form expired. Go back and reload the page.');
    }
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'login') {
            $ip = $_SERVER['REMOTE_ADDR'];
            $fails = (int) one("SELECT COUNT(*) v FROM audit_log WHERE action='login_fail' AND details->>'ip'=? AND at > now() - interval '5 minutes'", [$ip])['v'];
            if ($fails >= 5) {
                throw new Refused('Too many attempts. Wait five minutes.');
            }
            $row = one('SELECT * FROM users WHERE username=? AND active', [(string) ($_POST['username'] ?? '')]);
            if (!$row || !password_verify((string) ($_POST['password'] ?? ''), $row['password_hash'])) {
                audit(null, 'login_fail', ['ip' => $ip]);
                throw new Refused('Wrong username or password.');
            }
            session_regenerate_id(true);
            $_SESSION['uid'] = $row['id'];
            redirect('/');
        }
        if (!$u) {
            redirect('/');
        }
        if ($action === 'logout') {
            session_destroy();
            redirect('/');
        }
        $_SESSION['flash'] = ['ok', do_action($action, $u)];
    } catch (Refused $e) {
        $_SESSION['flash'] = ['error', $e->getMessage()];
    } catch (PDOException $e) {
        error_log($e->getMessage());
        $_SESSION['flash'] = ['error', str_starts_with((string) $e->getCode(), '23') ? 'That already exists or conflicts with another record.' : 'Database error.'];
    }
    redirect($_SERVER['REQUEST_URI']);
}

$page = $u ? (string) ($_GET['p'] ?? 'floor') : 'login';
if (!in_array($page, ['login', 'floor', 'computer', 'bill', 'sales', 'shift', 'reports', 'settings'], true)
    || (in_array($page, ['reports', 'settings'], true) && $u['role'] !== 'owner')) {
    $page = 'floor';
}
try {
    ob_start();
    require __DIR__ . "/../pages/$page.php";
    $body = ob_get_clean();
} catch (Refused $e) {
    ob_end_clean();
    $body = '<p class="flash error">' . h($e->getMessage()) . '</p>';
}
layout(ucfirst($page), $body, $u);
