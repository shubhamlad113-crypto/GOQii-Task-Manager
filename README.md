# Task Manager — PHP / MySQL / React

Full-stack Task Manager with JWT auth and role-based access (admin / user).

## Run it (one command)

```bash
cp .env.example .env     # optional — compose has dev-safe defaults
docker compose up --build
```

| Service | URL |
|---|---|
| React app | http://localhost:3000 |
| PHP API | http://localhost:8080/api |
| phpMyAdmin | http://localhost:8081 |

Seeded admin (from `.env`): `admin@example.com` / `ChangeMe123!` — **change for anything non-local**.
Anyone registering through the UI gets the `user` role (public registration can never create an admin).

Local dev without Docker for the UI: `cd frontend && npm install && npm run dev` (Vite proxies `/api` to `:8080`).

## Status

| Task | Status |
|---|---|
| 1 CRUD Task Manager | ✅ Done |
| 2 Auth & RBAC | ✅ Done, incl. bonus: refresh tokens (rotation) + audit logging of admin actions |
| 3 DB design & optimisation | ✅ Done (schema, 3 queries, index rationale) |
| 4 Docker | ✅ Done |
| 5 Node/PostgreSQL | 📝 Described only (below) |
| 6 AWS/GCP | 📝 Described only (below) |
| 7 AI feature | ✅ Done — priority suggestion (Claude / Gemini / local triage) |

Time spent: ~1 hour

## Structure

```
backend/   PHP 8.3 + Apache, PSR-4 (App\), no framework. public/index.php = router
frontend/  React 18 + Vite + react-router, served by nginx (proxies /api → backend)
db/schema.sql   DDL, auto-loaded by the MySQL container
docs/queries.sql   the 3 app queries + EXPLAIN statements
```

## API

| Method & path | Auth | Notes |
|---|---|---|
| POST `/api/auth/register` | – | 201, returns tokens; role is always `user` |
| POST `/api/auth/login` | – | 401 on bad credentials (same message for unknown email / wrong password) |
| POST `/api/auth/refresh` | – | rotates refresh token |
| POST `/api/auth/logout` | – | revokes refresh token, 204 |
| GET `/api/auth/me` | ✔ | |
| GET `/api/tasks?status=&page=&per_page=` | ✔ | users: own tasks; admin: all (+ `user_id` filter) |
| POST `/api/tasks` | ✔ | 201; admin may pass `user_id` |
| GET/PUT/PATCH/DELETE `/api/tasks/{id}` | ✔ | 404 missing, **403** if not owner and not admin; DELETE → 204 |
| GET `/api/tasks/stats` | ✔ | admin: counts per user; user: counts per status |
| POST `/api/ai/suggest` | ✔ | `{title, description}` → `{priority, reason}` |

Status codes: 200/201/204 success, 400 bad JSON, 401 unauthenticated, 403 forbidden, 404, 405, 409 duplicate email, 422 validation (with per-field `errors`), 502/503 AI issues.

## Auth design (Task 2)

- Passwords: `password_hash` / `password_verify` (bcrypt via `PASSWORD_DEFAULT`), with rehash-on-login.
- **Access token**: HS256 JWT (`sub`, `role`, `exp`), 15 min (`ACCESS_TOKEN_TTL`). Hand-rolled in `Jwt.php` (~40 lines): algorithm is fixed server-side, signature compared with `hash_equals`, `exp` enforced.
- **Refresh token**: random 256-bit opaque token, only its SHA-256 is stored; 7 days; **rotated** on every refresh; revoked on logout. Frontend refreshes transparently once on a 401 (single-flight) and logs out if that fails.
- Authorisation is enforced **server-side** in `TaskController::findAuthorized` / list scoping. React hiding admin UI is cosmetic only.
- Admin actions on other users' tasks (create-for, update, delete) are written to `audit_logs`.
- Trade-offs I'd call out in the interview: tokens live in `localStorage` (simple, but XSS-exposed; httpOnly cookie + CSRF protection would be the hardening step); the role is read from the JWT, so a role change takes effect when the access token expires (≤15 min); no login rate-limiting yet.

## Schema & query optimisation (Task 3)

Tables: `roles` (lookup), `users` (FK → roles, unique email), `tasks` (FK → users, ON DELETE CASCADE, ENUMs for status/priority), plus `refresh_tokens` and `audit_logs`. Full DDL: `db/schema.sql`.

Indexes on `tasks` and why:

| Index | Serves |
|---|---|
| `(user_id, status, created_at)` | user's tasks filtered by status, newest first — equality, equality, then index order → no filesort; also covers per-status counts |
| `(user_id, created_at)` | user's tasks unfiltered, newest first (the status index can't sort by `created_at` when `status` is skipped); also backs the FK |
| `(status, created_at)` | admin filtered by status |
| `(created_at)` | admin unfiltered, paginated listing |

Trade-off: 4 secondary indexes cost write overhead; acceptable for a read-heavy list view, and each maps to a real query path. Sort uses `(created_at DESC, id DESC)` so ordering is deterministic across pages.

Queries (`docs/queries.sql`): (1) user's tasks by status, (2) admin list with owner JOIN, (3) tasks-per-user aggregate.

### EXPLAIN output

Measured against `mysql:8.0` via `docker compose exec -T db sh -c 'mysql -uapp -p<pass> taskmanager' < docs/queries.sql` (2 users, 3 tasks):

```text
-- Q1
id	select_type	table	partitions	type	possible_keys	key	key_len	ref	rows	filtered	Extra
1	SIMPLE	t	NULL	ref	idx_tasks_user_created,idx_tasks_user_status_created,idx_tasks_status_created	idx_tasks_user_status_created	5	const,const	1	100.00	Using where; Backward index scan

-- Q2
id	select_type	table	partitions	type	possible_keys	key	key_len	ref	rows	filtered	Extra
1	SIMPLE	t	NULL	ALL	idx_tasks_user_created,idx_tasks_user_status_created	NULL	NULL	NULL	3	100.00	Using temporary; Using filesort
1	SIMPLE	u	NULL	ALL	PRIMARY	NULL	NULL	NULL	2	50.00	Using where; Using join buffer (hash join)

-- Q3
id	select_type	table	partitions	type	possible_keys	key	key_len	ref	rows	filtered	Extra
1	SIMPLE	u	NULL	ALL	NULL	NULL	NULL	NULL	2	100.00	Using temporary; Using filesort
1	SIMPLE	t	NULL	ref	idx_tasks_user_created,idx_tasks_user_status_created	idx_tasks_user_status_created	4	taskmanager.u.id	3	100.00	Using index
```

Notes: Q1 uses `idx_tasks_user_status_created` with `Backward index scan` (no filesort) and Q3 uses `idx_tasks_user_status_created` as a covering index (`Using index`). With only 3 rows in `tasks`, MySQL's optimizer chooses a full table scan + hash join for Q2; at larger row counts it switches to `idx_tasks_created` backwards + `eq_ref` on `users.PRIMARY`.

## Docker setup (Task 4)

Single-command container stack defined in `docker-compose.yml`:
- **`db` (`mysql:8.0`)**: auto-loads `db/schema.sql` via `/docker-entrypoint-initdb.d/`, persists data in the `db_data` volume, and exposes a `mysqladmin ping` healthcheck.
- **`backend` (`backend/Dockerfile`)**: PHP 8.3 + Apache (`pdo_mysql`, `mod_rewrite`, Composer PSR-4 autoload). Waits for `db` to be healthy (`condition: service_healthy`), runs `bin/seed.php` idempotently on boot via `docker-entrypoint.sh`, and exposes `:8080`.
- **`frontend` (`frontend/Dockerfile`)**: multi-stage build (`node:20-alpine` builds Vite bundle → `nginx:alpine` serves static assets on `:3000` and proxies `/api/` to `backend:80`).
- **`phpmyadmin` (`phpmyadmin:5`)**: connected to `db`, exposed on `:8081`.
- **Configuration**: all credentials and secrets are injected from `.env` (with dev-safe defaults in `docker-compose.yml`), never baked into images.

## Task 5 — Node/Express + PostgreSQL (described, not built)

Porting `GET /api/tasks`:
- **Driver/pooling**: `pg.Pool` (long-lived pool created at startup) instead of per-request PDO in PHP-FPM/Apache; set `max`, `idleTimeoutMillis`.
- **Placeholders**: `$1, $2` instead of `?`/named; `LIMIT $3 OFFSET $4` can be parameterised (I inline vetted ints in PHP).
- **Types**: Postgres `ENUM` via `CREATE TYPE`, `SERIAL`/`IDENTITY` instead of `AUTO_INCREMENT`, `timestamptz` with trigger (or app code) for `updated_at` (no `ON UPDATE CURRENT_TIMESTAMP`).
- **Auth middleware**: an Express middleware verifying the JWT (`jsonwebtoken`) and attaching `req.user`, replacing `Auth::user()`; role checks as `requireRole()` middleware; same refresh-token table design carries over.
- **Aggregates**: `COUNT(*) FILTER (WHERE status='todo')` replaces `SUM(status='todo')`.
- **Indexes**: same composite B-trees; Postgres could additionally use partial indexes (e.g. `WHERE status <> 'done'`).

## Task 6 — AWS deployment (described, not built)

Plan (free-tier friendly): EC2 `t3.micro` running the Docker Compose stack, with RDS MySQL (`db.t3.micro`) replacing the `db` container; security groups: 80/443 public, 3306 only from the EC2 SG; secrets in SSM Parameter Store/Secrets Manager injected into `.env` at deploy time (never in the image); TLS via ALB/ACM or Caddy; CI/CD via GitHub Actions (build → push to ECR → SSH/SSM `docker compose pull && up -d`). None of this is wired up in this repo.

## Task 7 — AI priority suggestion

In the task form, **✨ Suggest priority** calls `POST /api/ai/suggest` with `{title, description, due_date}`:
- If `ANTHROPIC_API_KEY` is set in `.env`, the backend queries the Claude Messages API (`ANTHROPIC_MODEL`).
- Otherwise, if `GEMINI_API_KEY` is set in `.env` (free tier available via Google AI Studio), it queries the Gemini `generateContent` API (`GEMINI_MODEL`).
- If neither API key is set, it falls back to a built-in zero-key local heuristic triage (keyword + due-date rules) so the feature works out of the box.

The UI applies the returned priority to the form's priority field (the user can still adjust it before saving) and displays the reason and provider.

System prompt (for Claude / Gemini):
```
You triage software/work tasks. Reply with ONLY a JSON object, no prose and no markdown fences:
{"priority":"low"|"medium"|"high","reason":"<max 20 words>"}.
high = urgent, blocking, security/payments/outage or hard deadline; low = nice-to-have or cosmetic; otherwise medium.
```
User message: `Title: …\nDescription: …` (inputs truncated to 200 / 2000 chars).
Parsing (`AiController`): strip stray code fences, `json_decode`, whitelist `priority` ∈ {low, medium, high}, truncate `reason`; anything else → 502 and the UI shows the message. All API keys stay server-side.

## Testing notes

Quick manual check with curl:
```bash
curl -s -X POST localhost:8080/api/auth/login -H 'Content-Type: application/json' \
  -d '{"email":"admin@example.com","password":"ChangeMe123!"}'
curl -i localhost:8080/api/tasks                       # 401
curl -i -H "Authorization: Bearer $TOKEN" localhost:8080/api/tasks
```
No automated tests are included; with more time I'd add PHPUnit feature tests for the 401/403 matrix and a Vitest suite for the API wrapper's refresh logic.
