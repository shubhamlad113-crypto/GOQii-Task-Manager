import { useCallback, useEffect, useMemo, useState } from 'react';
import { api } from '../api';
import { useAuth } from '../auth';
import TaskForm from '../components/TaskForm';

const STATUSES = ['todo', 'in-progress', 'done'];
const STATUS_LABELS = { '': 'All', todo: 'Todo', 'in-progress': 'In progress', done: 'Done' };

function initials(name = '') {
  return name.trim().split(/\s+/).slice(0, 2).map((p) => p[0]?.toUpperCase() || '').join('') || '?';
}

export default function Tasks() {
  const { user, logout } = useAuth();
  const isAdmin = user.role === 'admin';
  const [tasks, setTasks] = useState([]);
  const [meta, setMeta] = useState({ page: 1, total_pages: 1, total: 0 });
  const [status, setStatus] = useState('');
  const [page, setPage] = useState(1);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [editing, setEditing] = useState(null); // null | {} (new) | task
  const [stats, setStats] = useState([]);

  const load = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      const q = new URLSearchParams({ page, per_page: 10 });
      if (status) q.set('status', status);
      const [taskRes, statsRes] = await Promise.all([api(`/tasks?${q}`), api('/tasks/stats')]);
      setTasks(taskRes.data);
      setMeta(taskRes.meta);
      setStats(statsRes.data || []);
    } catch (e) { setError(e.message); } finally { setLoading(false); }
  }, [page, status]);

  useEffect(() => { load(); }, [load]);

  const summary = useMemo(() => {
    if (isAdmin) {
      return stats.reduce(
        (acc, r) => ({
          total: acc.total + Number(r.total || 0),
          todo: acc.todo + Number(r.todo || 0),
          in_progress: acc.in_progress + Number(r.in_progress || 0),
          done: acc.done + Number(r.done || 0),
        }),
        { total: 0, todo: 0, in_progress: 0, done: 0 }
      );
    }
    const counts = { total: 0, todo: 0, in_progress: 0, done: 0 };
    for (const r of stats) {
      const c = Number(r.count || 0);
      counts.total += c;
      if (r.status === 'todo') counts.todo = c;
      else if (r.status === 'in-progress') counts.in_progress = c;
      else if (r.status === 'done') counts.done = c;
    }
    return counts;
  }, [stats, isAdmin]);

  async function changeStatus(t, s) {
    try { await api(`/tasks/${t.id}`, { method: 'PATCH', body: { status: s } }); load(); } catch (e) { setError(e.message); }
  }

  async function remove(t) {
    if (!window.confirm(`Delete "${t.title}"?`)) return;
    try {
      await api(`/tasks/${t.id}`, { method: 'DELETE' });
      if (tasks.length === 1 && page > 1) setPage(page - 1); else load();
    } catch (e) { setError(e.message); }
  }

  const today = new Date().toISOString().slice(0, 10);

  return (
    <>
      <nav className="topbar">
        <div className="topbar-inner">
          <div className="brand">
            <div className="brand-mark">✓</div>
            <span>Task Manager</span>
          </div>
          <div className="user-menu">
            <div className="user-chip">
              <span className="avatar">{initials(user.name)}</span>
              <span className="user-name">{user.name}</span>
              <span className={`role-tag ${user.role}`}>{user.role}</span>
            </div>
            <button className="ghost sm" onClick={logout}>Log out</button>
          </div>
        </div>
      </nav>

      <main className="container">
        <div className="stats-grid">
          <div className="stat-card">
            <div className="stat-label">{isAdmin ? 'All tasks' : 'My tasks'}</div>
            <div className="stat-value">{summary.total}</div>
          </div>
          <div className="stat-card todo">
            <div className="stat-label">Todo</div>
            <div className="stat-value">{summary.todo}</div>
          </div>
          <div className="stat-card progress">
            <div className="stat-label">In progress</div>
            <div className="stat-value">{summary.in_progress}</div>
          </div>
          <div className="stat-card done">
            <div className="stat-label">Done</div>
            <div className="stat-value">{summary.done}</div>
          </div>
        </div>

        <div className="toolbar">
          <div className="filter-tabs" role="tablist" aria-label="Filter by status">
            {['', ...STATUSES].map((s) => (
              <button
                key={s || 'all'}
                type="button"
                className={`filter-tab${status === s ? ' active' : ''}`}
                onClick={() => { setPage(1); setStatus(s); }}
              >
                {STATUS_LABELS[s]}
              </button>
            ))}
          </div>
          <button onClick={() => setEditing({})}>+ New task</button>
        </div>

        {error && (
          <div className="alert error" role="alert">
            <span>{error}</span>
            <button className="ghost sm" onClick={load}>Retry</button>
          </div>
        )}

        {loading ? (
          <div className="empty-state"><p>Loading tasks…</p></div>
        ) : tasks.length === 0 ? (
          <div className="empty-state">
            <h3>{status ? `No "${STATUS_LABELS[status]}" tasks` : 'No tasks yet'}</h3>
            <p>{status ? 'Try switching the status filter or add a new task.' : 'Create your first task to get started.'}</p>
            <button onClick={() => setEditing({})}>+ New task</button>
          </div>
        ) : (
          <div className="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Task</th>
                  {isAdmin && <th>Owner</th>}
                  <th>Status</th>
                  <th>Priority</th>
                  <th>Due date</th>
                  <th style={{ textAlign: 'right' }}>Actions</th>
                </tr>
              </thead>
              <tbody>
                {tasks.map((t) => {
                  const overdue = t.due_date && t.status !== 'done' && t.due_date < today;
                  return (
                    <tr key={t.id}>
                      <td>
                        <div className="task-title">{t.title}</div>
                        {t.description && <div className="task-desc">{t.description}</div>}
                      </td>
                      {isAdmin && (
                        <td>
                          <div>{t.owner_name}</div>
                          <div className="muted">{t.owner_email}</div>
                        </td>
                      )}
                      <td>
                        <select
                          aria-label={`Status for ${t.title}`}
                          className={`status-select ${t.status}`}
                          value={t.status}
                          onChange={(e) => changeStatus(t, e.target.value)}
                        >
                          {STATUSES.map((s) => <option key={s} value={s}>{STATUS_LABELS[s]}</option>)}
                        </select>
                      </td>
                      <td><span className={`pill ${t.priority}`}>{t.priority}</span></td>
                      <td className={overdue ? 'due-overdue' : ''}>{t.due_date ?? '—'}</td>
                      <td className="actions">
                        <div className="row">
                          <button className="ghost sm" onClick={() => setEditing(t)}>Edit</button>
                          <button className="ghost danger sm" onClick={() => remove(t)}>Delete</button>
                        </div>
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        )}

        <div className="pager">
          <span>Showing page {meta.page} of {meta.total_pages} ({meta.total} total)</span>
          <div className="row">
            <button className="ghost sm" disabled={page <= 1} onClick={() => setPage(page - 1)}>← Prev</button>
            <button className="ghost sm" disabled={page >= meta.total_pages} onClick={() => setPage(page + 1)}>Next →</button>
          </div>
        </div>

        {isAdmin && stats.length > 0 && (
          <section>
            <h2 className="section-title">Admin · Tasks per user</h2>
            <div className="table-wrap">
              <table>
                <thead><tr><th>User</th><th>Total</th><th>Todo</th><th>In progress</th><th>Done</th></tr></thead>
                <tbody>
                  {stats.map((s) => (
                    <tr key={s.id}>
                      <td>{s.name} <span className="muted">{s.email}</span></td>
                      <td><strong>{s.total}</strong></td>
                      <td>{s.todo}</td>
                      <td>{s.in_progress}</td>
                      <td>{s.done}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </section>
        )}
      </main>

      {editing && (
        <TaskForm task={editing} onCancel={() => setEditing(null)} onSaved={() => { setEditing(null); load(); }} />
      )}
    </>
  );
}
