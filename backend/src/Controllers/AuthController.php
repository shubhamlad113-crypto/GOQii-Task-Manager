<?php
declare(strict_types=1);

namespace App\Controllers;

use App\{ApiException, Auth, Database, Http, Jwt};

final class AuthController
{
    private const REFRESH_TTL = 7 * 86400;

    private static function accessTtl(): int
    {
        return (int) (getenv('ACCESS_TOKEN_TTL') ?: 900); // 15 min
    }

    public function register(): never
    {
        $in = Http::body();
        $name = trim((string) ($in['name'] ?? ''));
        $email = strtolower(trim((string) ($in['email'] ?? '')));
        $password = (string) ($in['password'] ?? '');
        $errors = [];
        if ($name === '' || mb_strlen($name) > 100) $errors['name'] = 'Name is required (max 100 chars)';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) $errors['email'] = 'Valid email is required';
        if (strlen($password) < 8 || strlen($password) > 72) $errors['password'] = 'Password must be 8-72 characters';
        if ($errors) throw new ApiException(422, 'Validation failed', $errors);

        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT 1 FROM users WHERE email = ?');
        $st->execute([$email]);
        if ($st->fetchColumn()) throw new ApiException(409, 'Email already registered');

        // Public registration can only ever create the "user" role.
        $pdo->prepare("INSERT INTO users (name, email, password_hash, role_id) VALUES (?, ?, ?, (SELECT id FROM roles WHERE name = 'user'))")
            ->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT)]);
        $id = (int) $pdo->lastInsertId();

        Http::json($this->issue(['id' => $id, 'name' => $name, 'email' => $email, 'role' => 'user']), 201);
    }

    public function login(): never
    {
        $in = Http::body();
        $email = strtolower(trim((string) ($in['email'] ?? '')));
        $password = (string) ($in['password'] ?? '');
        $st = Database::pdo()->prepare(
            'SELECT u.id, u.name, u.email, u.password_hash, r.name AS role FROM users u JOIN roles r ON r.id = u.role_id WHERE u.email = ?'
        );
        $st->execute([$email]);
        $u = $st->fetch();
        if (!$u || !password_verify($password, $u['password_hash'])) {
            throw new ApiException(401, 'Invalid email or password'); // same message for both cases
        }
        if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
            Database::pdo()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                ->execute([password_hash($password, PASSWORD_DEFAULT), $u['id']]);
        }
        unset($u['password_hash']);
        $u['id'] = (int) $u['id'];
        Http::json($this->issue($u));
    }

    /** Refresh-token rotation: the presented token is revoked and a new pair is issued. */
    public function refresh(): never
    {
        $raw = (string) (Http::body()['refresh_token'] ?? '');
        $pdo = Database::pdo();
        $st = $pdo->prepare(
            'SELECT rt.id, u.id AS uid, u.name, u.email, r.name AS role
             FROM refresh_tokens rt JOIN users u ON u.id = rt.user_id JOIN roles r ON r.id = u.role_id
             WHERE rt.token_hash = ? AND rt.revoked = 0 AND rt.expires_at > NOW()'
        );
        $st->execute([hash('sha256', $raw)]);
        $row = $st->fetch();
        if (!$row) throw new ApiException(401, 'Invalid refresh token');
        $pdo->prepare('UPDATE refresh_tokens SET revoked = 1 WHERE id = ?')->execute([$row['id']]);
        Http::json($this->issue(['id' => (int) $row['uid'], 'name' => $row['name'], 'email' => $row['email'], 'role' => $row['role']]));
    }

    public function logout(): never
    {
        $raw = (string) (Http::body()['refresh_token'] ?? '');
        if ($raw !== '') {
            Database::pdo()->prepare('UPDATE refresh_tokens SET revoked = 1 WHERE token_hash = ?')->execute([hash('sha256', $raw)]);
        }
        Http::json(null, 204);
    }

    public function me(): never
    {
        $me = Auth::user();
        $st = Database::pdo()->prepare('SELECT u.id, u.name, u.email, r.name AS role FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ?');
        $st->execute([$me['id']]);
        $u = $st->fetch();
        if (!$u) throw new ApiException(401, 'User no longer exists');
        Http::json($u);
    }

    private function issue(array $user): array
    {
        $ttl = self::accessTtl();
        $access = Jwt::encode(['sub' => $user['id'], 'role' => $user['role'], 'iat' => time(), 'exp' => time() + $ttl], Auth::secret());
        $refresh = bin2hex(random_bytes(32));
        Database::pdo()->prepare('INSERT INTO refresh_tokens (user_id, token_hash, expires_at) VALUES (?, ?, ?)')
            ->execute([$user['id'], hash('sha256', $refresh), date('Y-m-d H:i:s', time() + self::REFRESH_TTL)]);
        return ['access_token' => $access, 'refresh_token' => $refresh, 'expires_in' => $ttl, 'user' => $user];
    }
}
