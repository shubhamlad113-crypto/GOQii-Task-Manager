<?php
declare(strict_types=1);
// Creates the admin user from ADMIN_EMAIL / ADMIN_PASSWORD if it doesn't exist. Idempotent.
require __DIR__ . '/../vendor/autoload.php';

$email = strtolower((string) getenv('ADMIN_EMAIL'));
$pass = (string) getenv('ADMIN_PASSWORD');
if ($email === '' || $pass === '') { echo "ADMIN_EMAIL/ADMIN_PASSWORD not set; skipping\n"; exit(0); }

for ($i = 0; $i < 20; $i++) {
    try { $pdo = App\Database::pdo(); break; } catch (Throwable $e) { sleep(2); }
}
if (!isset($pdo)) { fwrite(STDERR, "DB not reachable\n"); exit(1); }

$st = $pdo->prepare('SELECT id FROM users WHERE email = ?');
$st->execute([$email]);
if ($st->fetchColumn()) { echo "Admin exists\n"; exit(0); }

$pdo->prepare("INSERT INTO users (name, email, password_hash, role_id) VALUES (?, ?, ?, (SELECT id FROM roles WHERE name = 'admin'))")
    ->execute([getenv('ADMIN_NAME') ?: 'Admin', $email, password_hash($pass, PASSWORD_DEFAULT)]);
echo "Admin created: $email\n";
