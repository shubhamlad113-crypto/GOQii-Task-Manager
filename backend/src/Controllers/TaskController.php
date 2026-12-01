<?php
declare(strict_types=1);

namespace App\Controllers;

use App\{ApiException, Audit, Auth, Database, Http};

final class TaskController
{
    private const STATUSES = ['todo', 'in-progress', 'done'];
    private const PRIORITIES = ['low', 'medium', 'high'];
    private const COLS = 't.id, t.user_id, t.title, t.description, t.status, t.priority, t.due_date, t.created_at, t.updated_at, u.name AS owner_name, u.email AS owner_email';

    /** GET /tasks?status=&page=&per_page=[&user_id= (admin only)] */
    public function index(): never
    {
        $me = Auth::user();
        $pdo = Database::pdo();
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $per = min(100, max(1, (int) ($_GET['per_page'] ?? 10)));

        $where = [];
        $p = [];
        if ($me['role'] !== 'admin') {
            $where[] = 't.user_id = :uid';
            $p[':uid'] = $me['id'];
        } elseif (isset($_GET['user_id']) && ctype_digit((string) $_GET['user_id'])) {
            $where[] = 't.user_id = :uid';
            $p[':uid'] = (int) $_GET['user_id'];
        }
        $status = $_GET['status'] ?? '';
        if ($status !== '') {
            if (!in_array($status, self::STATUSES, true)) throw new ApiException(422, 'Invalid status filter');
            $where[] = 't.status = :status';
            $p[':status'] = $status;
        }
        $w = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $c = $pdo->prepare("SELECT COUNT(*) FROM tasks t $w");
        $c->execute($p);
        $total = (int) $c->fetchColumn();

        $off = ($page - 1) * $per; // ints, safe to inline
        $s = $pdo->prepare('SELECT ' . self::COLS . " FROM tasks t JOIN users u ON u.id = t.user_id $w ORDER BY t.created_at DESC, t.id DESC LIMIT $per OFFSET $off");
        $s->execute($p);

        Http::json([
            'data' => $s->fetchAll(),
            'meta' => ['page' => $page, 'per_page' => $per, 'total' => $total, 'total_pages' => max(1, (int) ceil($total / $per))],
        ]);
    }

    public function show(int $id): never
    {
        Http::json($this->findAuthorized($id));
    }

    public function store(): never
    {
        $me = Auth::user();
        $in = Http::body();
        $d = self::validate($in, false);

        $owner = $me['id'];
        if ($me['role'] === 'admin' && isset($in['user_id'])) {
            $owner = $this->existingUserId($in['user_id']);
        }
        $d['user_id'] = $owner;

        $cols = array_keys($d); // keys come from validate(), a fixed whitelist
        $sql = 'INSERT INTO tasks (' . implode(',', $cols) . ') VALUES (' . implode(',', array_map(fn($c) => ":$c", $cols)) . ')';
        $pdo = Database::pdo();
        $pdo->prepare($sql)->execute($d);
        $id = (int) $pdo->lastInsertId();

        if ($owner !== $me['id']) Audit::log($me['id'], 'task.create_for_user', 'task', $id, ['owner' => $owner]);
        Http::json($this->fetch($id), 201);
    }

    public function update(int $id): never
    {
        $me = Auth::user();
        $task = $this->findAuthorized($id);
        $d = self::validate(Http::body(), true);
        if (!$d) throw new ApiException(422, 'No updatable fields supplied');

        $set = implode(', ', array_map(fn($c) => "$c = :$c", array_keys($d)));
        $d['id'] = $id;
        Database::pdo()->prepare("UPDATE tasks SET $set WHERE id = :id")->execute($d);

        if ((int) $task['user_id'] !== $me['id']) Audit::log($me['id'], 'task.update', 'task', $id, ['owner' => (int) $task['user_id']]);
        Http::json($this->fetch($id));
    }

    public function destroy(int $id): never
    {
        $me = Auth::user();
        $task = $this->findAuthorized($id);
        Database::pdo()->prepare('DELETE FROM tasks WHERE id = ?')->execute([$id]);
        if ((int) $task['user_id'] !== $me['id']) Audit::log($me['id'], 'task.delete', 'task', $id, ['owner' => (int) $task['user_id']]);
        Http::json(null, 204);
    }

    /** GET /tasks/stats — admin: counts per user; user: counts per status for self. */
    public function stats(): never
    {
        $me = Auth::user();
        $pdo = Database::pdo();
        if ($me['role'] === 'admin') {
            $rows = $pdo->query(
                "SELECT u.id, u.name, u.email, COUNT(t.id) AS total,
                        COALESCE(SUM(t.status = 'todo'), 0) AS todo,
                        COALESCE(SUM(t.status = 'in-progress'), 0) AS in_progress,
                        COALESCE(SUM(t.status = 'done'), 0) AS done
                 FROM users u LEFT JOIN tasks t ON t.user_id = u.id
                 GROUP BY u.id, u.name, u.email ORDER BY total DESC"
            )->fetchAll();
        } else {
            $st = $pdo->prepare('SELECT status, COUNT(*) AS count FROM tasks WHERE user_id = ? GROUP BY status');
            $st->execute([$me['id']]);
            $rows = $st->fetchAll();
        }
        Http::json(['data' => $rows]);
    }

    // ---------- helpers ----------

    private function fetch(int $id): ?array
    {
        $st = Database::pdo()->prepare('SELECT ' . self::COLS . ' FROM tasks t JOIN users u ON u.id = t.user_id WHERE t.id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /** 404 if missing, 403 if the caller neither owns it nor is admin. */
    private function findAuthorized(int $id): array
    {
        $me = Auth::user();
        $t = $this->fetch($id);
        if (!$t) throw new ApiException(404, 'Task not found');
        if ($me['role'] !== 'admin' && (int) $t['user_id'] !== $me['id']) throw new ApiException(403, 'Forbidden');
        return $t;
    }

    private function existingUserId(mixed $v): int
    {
        $st = Database::pdo()->prepare('SELECT id FROM users WHERE id = ?');
        $st->execute([(int) $v]);
        $id = $st->fetchColumn();
        if (!$id) throw new ApiException(422, 'Validation failed', ['user_id' => 'User does not exist']);
        return (int) $id;
    }

    /** Returns only whitelisted, validated columns. $partial=true => fields optional (PATCH/PUT). */
    private static function validate(array $in, bool $partial): array
    {
        $errors = [];
        $out = [];

        if (!$partial || array_key_exists('title', $in)) {
            $t = is_string($in['title'] ?? null) ? trim($in['title']) : '';
            if ($t === '' || mb_strlen($t) > 200) $errors['title'] = 'Title is required (max 200 chars)';
            else $out['title'] = $t;
        }
        if (array_key_exists('description', $in)) {
            $d = $in['description'];
            if ($d === null || $d === '') $out['description'] = null;
            elseif (!is_string($d) || mb_strlen($d) > 5000) $errors['description'] = 'Description must be text up to 5000 chars';
            else $out['description'] = trim($d);
        }
        foreach (['status' => self::STATUSES, 'priority' => self::PRIORITIES] as $f => $allowed) {
            if (array_key_exists($f, $in)) {
                if (!in_array($in[$f], $allowed, true)) $errors[$f] = 'Must be one of: ' . implode(', ', $allowed);
                else $out[$f] = $in[$f];
            }
        }
        if (array_key_exists('due_date', $in)) {
            $v = $in['due_date'];
            if ($v === null || $v === '') {
                $out['due_date'] = null;
            } else {
                $dt = is_string($v) ? \DateTime::createFromFormat('!Y-m-d', $v) : false;
                if (!$dt || $dt->format('Y-m-d') !== $v) $errors['due_date'] = 'Must be a valid date (YYYY-MM-DD)';
                else $out['due_date'] = $v;
            }
        }
        if ($errors) throw new ApiException(422, 'Validation failed', $errors);
        return $out;
    }
}
