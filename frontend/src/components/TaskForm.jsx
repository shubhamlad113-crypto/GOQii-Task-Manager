import { useEffect, useState } from 'react';
import { api } from '../api';

const STATUSES = ['todo', 'in-progress', 'done'];
const PRIORITIES = ['low', 'medium', 'high'];

export default function TaskForm({ task, onSaved, onCancel }) {
  const editing = Boolean(task?.id);
  const [f, setF] = useState({
    title: task?.title ?? '',
    description: task?.description ?? '',
    status: task?.status ?? 'todo',
    priority: task?.priority ?? 'medium',
    due_date: task?.due_date ?? '',
  });
  const [errors, setErrors] = useState({});
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [aiBusy, setAiBusy] = useState(false);
  const [aiResult, setAiResult] = useState(null);
  const set = (k) => (e) => setF({ ...f, [k]: e.target.value });

  useEffect(() => {
    const onKey = (e) => { if (e.key === 'Escape') onCancel(); };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [onCancel]);

  function validate() {
    const v = {};
    if (!f.title.trim()) v.title = 'Title is required';
    else if (f.title.length > 200) v.title = 'Max 200 characters';
    if (f.description.length > 5000) v.description = 'Max 5000 characters';
    return v;
  }

  async function submit(e) {
    e.preventDefault();
    const v = validate();
    setErrors(v);
    setError('');
    if (Object.keys(v).length) return;
    setBusy(true);
    try {
      const body = { ...f, title: f.title.trim(), due_date: f.due_date || null, description: f.description || null };
      await api(editing ? `/tasks/${task.id}` : '/tasks', { method: editing ? 'PUT' : 'POST', body });
      onSaved();
    } catch (err) {
      setErrors(err.errors || {});
      setError(err.message);
    } finally { setBusy(false); }
  }

  async function suggest() {
    if (!f.title.trim()) return setErrors({ title: 'Enter a title first' });
    setAiBusy(true);
    setAiResult(null);
    try {
      const r = await api('/ai/suggest', {
        method: 'POST',
        body: { title: f.title, description: f.description, due_date: f.due_date || null },
      });
      setF((cur) => ({ ...cur, priority: r.priority }));
      setAiResult(r);
    } catch (err) {
      setAiResult({ error: err.message });
    } finally {
      setAiBusy(false);
    }
  }

  return (
    <div className="modal-backdrop" onClick={(e) => { if (e.target === e.currentTarget) onCancel(); }}>
      <form className="modal-card" onSubmit={submit}>
        <div className="modal-head">
          <h2>{editing ? 'Edit task' : 'New task'}</h2>
          <button type="button" className="ghost sm" onClick={onCancel} aria-label="Close">✕</button>
        </div>

        <label>
          Title
          <input placeholder="e.g., Fix checkout payment timeout" value={f.title} onChange={set('title')} autoFocus />
          {errors.title && <small className="error">{errors.title}</small>}
        </label>

        <label>
          Description
          <textarea rows={3} placeholder="Optional context or acceptance criteria…" value={f.description} onChange={set('description')} />
          {errors.description && <small className="error">{errors.description}</small>}
        </label>

        <div className="grid-3">
          <label>
            Status
            <select value={f.status} onChange={set('status')}>
              {STATUSES.map((s) => <option key={s}>{s}</option>)}
            </select>
          </label>
          <label>
            Priority
            <select value={f.priority} onChange={set('priority')}>
              {PRIORITIES.map((s) => <option key={s}>{s}</option>)}
            </select>
          </label>
          <label>
            Due date
            <input type="date" value={f.due_date} onChange={set('due_date')} />
            {errors.due_date && <small className="error">{errors.due_date}</small>}
          </label>
        </div>

        <div className="ai-box">
          <button type="button" className="ai-btn sm" onClick={suggest} disabled={aiBusy}>
            {aiBusy ? 'Thinking…' : '✨ Suggest priority (AI)'}
          </button>
          <div className="ai-note">
            {aiResult?.error ? (
              <span className="error">{aiResult.error}</span>
            ) : aiResult ? (
              <>
                <span className="ai-provider">{aiResult.provider || 'ai'}</span>
                <strong>{aiResult.priority}</strong> — {aiResult.reason}
              </>
            ) : (
              <span className="muted">Analyzes title, description & due date to set priority.</span>
            )}
          </div>
        </div>

        {error && <div className="alert error" role="alert">{error}</div>}

        <div className="row" style={{ justifyContent: 'flex-end' }}>
          <button type="button" className="ghost" onClick={onCancel}>Cancel</button>
          <button disabled={busy}>{busy ? 'Saving…' : editing ? 'Save changes' : 'Create task'}</button>
        </div>
      </form>
    </div>
  );
}
