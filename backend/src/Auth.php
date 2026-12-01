<?php
declare(strict_types=1);

namespace App;

final class Auth
{
    private static ?array $user = null;

    public static function secret(): string
    {
        $s = getenv('JWT_SECRET');
        if (!$s || strlen($s) < 16) {
            throw new \RuntimeException('JWT_SECRET is not configured (min 16 chars)');
        }
        return $s;
    }

    /** @return array{id:int, role:string}  Throws 401 when missing/invalid/expired. */
    public static function user(): array
    {
        if (self::$user !== null) {
            return self::$user;
        }
        $token = Http::bearer();
        if ($token === null) {
            throw new ApiException(401, 'Authentication required');
        }
        $c = Jwt::decode($token, self::secret());
        return self::$user = ['id' => (int) $c['sub'], 'role' => (string) $c['role']];
    }
}
