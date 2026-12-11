<?php
declare(strict_types=1);

function config(): array
{
    static $c;
    return $c ??= require (getenv('CYBER_CONFIG') ?: __DIR__ . '/../config.php');
}

function db(): PDO
{
    static $pdo;
    if (!$pdo) {
        $c = config()['db'];
        $pdo = new PDO($c['dsn'], $c['user'], $c['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec("SET timezone = 'Africa/Nairobi'");
    }
    return $pdo;
}

function q(string $sql, array $args = []): PDOStatement
{
    $s = db()->prepare($sql);
    foreach (array_values($args) as $i => $v) {
        $type = is_bool($v) ? PDO::PARAM_BOOL : ($v === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $s->bindValue($i + 1, $v, $type);
    }
    $s->execute();
    return $s;
}

function one(string $sql, array $args = []): ?array
{
    return q($sql, $args)->fetch() ?: null;
}

function all(string $sql, array $args = []): array
{
    return q($sql, $args)->fetchAll();
}

/** Run $fn in a transaction; nested calls join the outer one. */
function tx(callable $fn): mixed
{
    if (db()->inTransaction()) {
        return $fn();
    }
    db()->beginTransaction();
    try {
        $result = $fn();
        db()->commit();
        return $result;
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
}

function audit(?int $userId, string $action, array $details = []): void
{
    q('INSERT INTO audit_log (user_id, action, details) VALUES (?,?,?)',
        [$userId, $action, json_encode($details)]);
}

/** An error whose message is safe to show to the user. */
class Refused extends RuntimeException {}
