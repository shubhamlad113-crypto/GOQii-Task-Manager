import { useState } from 'react';
import { Link } from 'react-router-dom';
import { useAuth } from '../auth';

export default function Register() {
  const { register } = useAuth();
  const [f, setF] = useState({ name: '', email: '', password: '' });
  const [errors, setErrors] = useState({});
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const set = (k) => (e) => setF({ ...f, [k]: e.target.value });

  async function submit(e) {
    e.preventDefault();
    const v = {};
    if (!f.name.trim()) v.name = 'Name is required';
    if (!/^\S+@\S+\.\S+$/.test(f.email)) v.email = 'Enter a valid email';
    if (f.password.length < 8) v.password = 'At least 8 characters';
    setErrors(v);
    setError('');
    if (Object.keys(v).length) return;
    setBusy(true);
    try {
      await register(f.name, f.email, f.password);
    } catch (err) {
      setErrors(err.errors || {});
      setError(err.message);
    } finally { setBusy(false); }
  }

  return (
    <div className="auth-shell">
      <div className="card narrow">
        <div className="auth-header">
          <div className="brand-mark">✓</div>
          <h1>Create account</h1>
          <p>Start organizing your tasks in seconds</p>
        </div>
        <form onSubmit={submit}>
          <label>
            Name
            <input placeholder="Jane Doe" value={f.name} onChange={set('name')} />
            {errors.name && <small className="error">{errors.name}</small>}
          </label>
          <label>
            Email
            <input type="email" placeholder="jane@example.com" value={f.email} onChange={set('email')} />
            {errors.email && <small className="error">{errors.email}</small>}
          </label>
          <label>
            Password
            <input
              type="password"
              placeholder="Min. 8 characters"
              value={f.password}
              onChange={set('password')}
              autoComplete="new-password"
            />
            {errors.password && <small className="error">{errors.password}</small>}
          </label>
          {error && <div className="alert error" role="alert">{error}</div>}
          <button className="full" disabled={busy}>{busy ? 'Creating…' : 'Create account'}</button>
        </form>
        <p className="auth-footer">
          Have an account? <Link to="/login">Log in</Link>
        </p>
      </div>
    </div>
  );
}
