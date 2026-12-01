<?php
declare(strict_types=1);

namespace App;

final class Audit
{
    public static function log(int $actorId, string $action, string $entity, ?int $entityId, array $meta = []): void
    {
        $st = Database::pdo()->prepare(
            'INSERT INTO audit_logs (actor_id, action, entity, entity_id, meta) VALUES (?, ?, ?, ?, ?)'
        );
        $st->execute([$actorId, $action, $entity, $entityId, $meta ? json_encode($meta) : null]);
    }
}
