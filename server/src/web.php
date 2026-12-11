<?php
declare(strict_types=1);

function h(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

function money(mixed $v): string
{
    return 'KSh ' . number_format((float) $v, 2);
}

function hms(int $seconds): string
{
    return sprintf('%d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
}

function user(): ?array
{
    return isset($_SESSION['uid']) ? one('SELECT id, username, role FROM users WHERE id=? AND active', [$_SESSION['uid']]) : null;
}

function need_owner(array $u): void
{
    if ($u['role'] !== 'owner') {
        throw new Refused('Only the owner can do that.');
    }
}

/** Hidden fields every form needs. */
function form(string $action, string $class = ''): string
{
    return '<form method="post" class="' . h($class) . '"><input type="hidden" name="csrf" value="' . h($_SESSION['csrf'])
        . '"><input type="hidden" name="action" value="' . h($action) . '">';
}

function rate_options(?string $kind = null): string
{
    $html = '';
    foreach (all('SELECT * FROM rates WHERE active ORDER BY kind, minutes, name') as $r) {
        if ($kind && $r['kind'] !== $kind) {
            continue;
        }
        $price = $r['kind'] === 'bundle' ? money($r['price']) : money($r['per_minute']) . '/min';
        $html .= '<option value="' . h($r['id']) . '">' . h($r['name']) . ' (' . h($price) . ')</option>';
    }
    return $html;
}

function redirect(string $to): never
{
    header('Location: ' . $to, true, 303);
    exit;
}

function layout(string $title, string $body, ?array $u): void
{
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . h($title) . '</title><link rel="stylesheet" href="/app.css"></head><body>';
    if ($u) {
        echo '<nav><b>' . h(config()['shop_name']) . '</b><a href="/">Floor</a><a href="/?p=sales">Sales</a><a href="/?p=shift">Shift</a>';
        if ($u['role'] === 'owner') {
            echo '<a href="/?p=reports">Reports</a><a href="/?p=settings">Settings</a>';
        }
        echo '<span class="grow"></span><span>' . h($u['username']) . '</span>' . form('logout', 'inline') . '<button>Log out</button></form></nav>';
    }
    echo '<main>';
    if ($flash) {
        echo '<p class="flash ' . h($flash[0]) . '">' . h($flash[1]) . '</p>';
    }
    echo $body . '</main><script src="/app.js"></script></body></html>';
}
