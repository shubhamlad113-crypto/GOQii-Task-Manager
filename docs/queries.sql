-- The three queries the app actually runs (see TaskController). Run the EXPLAINs
-- against seeded data and paste the real output into the README "EXPLAIN" section.

-- Q1: a user's tasks by status, paginated (GET /api/tasks?status=todo)
EXPLAIN SELECT t.id, t.title, t.status, t.priority, t.due_date, t.created_at
FROM tasks t
WHERE t.user_id = 2 AND t.status = 'todo'
ORDER BY t.created_at DESC, t.id DESC
LIMIT 10 OFFSET 0;
-- Expect: key=idx_tasks_user_status_created, no "Using filesort"
-- (equality on user_id,status, then index order on created_at; InnoDB appends the PK id).

-- Q2: admin view of all tasks with owner info (GET /api/tasks as admin)
EXPLAIN SELECT t.id, t.title, t.status, u.name AS owner_name, u.email AS owner_email
FROM tasks t
JOIN users u ON u.id = t.user_id
ORDER BY t.created_at DESC, t.id DESC
LIMIT 10 OFFSET 0;
-- Expect: t via idx_tasks_created (backward scan), u via eq_ref on PRIMARY. No filesort.

-- Q3: task counts per user (GET /api/tasks/stats as admin)
EXPLAIN SELECT u.id, u.name, COUNT(t.id) AS total,
       SUM(t.status='todo') AS todo, SUM(t.status='in-progress') AS in_progress, SUM(t.status='done') AS done
FROM users u
LEFT JOIN tasks t ON t.user_id = u.id
GROUP BY u.id, u.name
ORDER BY total DESC;
-- Expect: t via idx_tasks_user_status_created (covering: user_id,status in index) -> "Using index".
