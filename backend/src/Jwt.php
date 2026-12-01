<?php
declare(strict_types=1);

namespace App;

/** Minimal HS256 JWT (no external dependency). Algorithm is fixed, never read from the token. */
final class Jwt
{
    private static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    private static function unb64(string $s): string
    {
        return (string) base64_decode(strtr($s, '-_', '+/'));
    }

    public static function encode(array $claims, string $secret): string
    {
        $h = self::b64(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $p = self::b64(json_encode($claims));
        $s = self::b64(hash_hmac('sha256', "$h.$p", $secret, true));
        return "$h.$p.$s";
    }

    public static function decode(string $jwt, string $secret): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new ApiException(401, 'Invalid token');
        }
        [$h, $p, $s] = $parts;
        $expected = self::b64(hash_hmac('sha256', "$h.$p", $secret, true));
        if (!hash_equals($expected, $s)) {
            throw new ApiException(401, 'Invalid token');
        }
        $claims = json_decode(self::unb64($p), true);
        if (!is_array($claims) || (int) ($claims['exp'] ?? 0) < time() || !isset($claims['sub'], $claims['role'])) {
            throw new ApiException(401, 'Token expired or invalid');
        }
        return $claims;
    }
}
