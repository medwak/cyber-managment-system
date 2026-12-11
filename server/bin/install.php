<?php
// Usage: php bin/install.php        (creates tables, the owner account and starter prices)
declare(strict_types=1);
require __DIR__ . '/../src/db.php';

if (one("SELECT to_regclass('users')::text AS t")['t'] !== null) {
    exit("Already installed.\n");
}
echo 'Owner username: ';
$name = trim((string) fgets(STDIN));
echo 'Owner password (8+ characters, visible as you type): ';
$pass = trim((string) fgets(STDIN));
if ($name === '' || strlen($pass) < 8) {
    exit("Username required and password must be 8+ characters.\n");
}
tx(function () use ($name, $pass) {
    db()->exec(file_get_contents(__DIR__ . '/../schema.sql'));
    q("INSERT INTO users (username, password_hash, role) VALUES (?,?,'owner')", [$name, password_hash($pass, PASSWORD_DEFAULT)]);
    db()->exec("INSERT INTO rates (name, kind, per_minute, min_charge) VALUES ('Per minute','per_minute',1,5);
        INSERT INTO rates (name, kind, minutes, price) VALUES ('30 minutes','bundle',30,25), ('1 hour','bundle',60,50), ('3 hours','bundle',180,130);
        INSERT INTO services (name, price) VALUES ('Print B/W',10), ('Print colour',30), ('Scan',20), ('Typing (per page)',50), ('Lamination',50)");
});
echo "Installed. Edit the starter prices under Settings.\n";
