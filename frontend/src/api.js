// Tiny fetch wrapper: attaches the access token, transparently refreshes once on 401.
const KEY = 'tm_auth';

export class ApiError extends Error {
  constructor(status, message, errors = {}) {
    super(message);
    this.status = status;
    this.errors = errors;
  }
}

let auth = null;
try { auth = JSON.parse(localStorage.getItem(KEY) || 'null'); } catch { auth = null; }

let onLogout = () => {};
export const setLogoutHandler = (fn) => { onLogout = fn; };
export const getAuth = () => auth;
export function setAuth(a) {
  auth = a;
  try { a ? localStorage.setItem(KEY, JSON.stringify(a)) : localStorage.removeItem(KEY); } catch { /* storage unavailable */ }
}

let refreshing = null; // single-flight so parallel 401s trigger one refresh
function refresh() {
  if (!auth?.refresh_token) return Promise.reject(new Error('no refresh token'));
  refreshing ||= fetch('/api/auth/refresh', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ refresh_token: auth.refresh_token }),
  })
    .then(async (r) => {
      if (!r.ok) throw new Error('refresh failed');
      setAuth(await r.json());
    })
    .finally(() => { refreshing = null; });
  return refreshing;
}

export async function api(path, { method = 'GET', body, retry = true } = {}) {
  const headers = { 'Content-Type': 'application/json' };
  if (auth?.access_token) headers.Authorization = `Bearer ${auth.access_token}`;
  const res = await fetch(`/api${path}`, { method, headers, body: body ? JSON.stringify(body) : undefined });

  if (res.status === 401 && retry && auth?.refresh_token) {
    try {
      await refresh();
      return api(path, { method, body, retry: false });
    } catch {
      setAuth(null);
      onLogout();
      throw new ApiError(401, 'Session expired, please log in again');
    }
  }
  if (res.status === 204) return null;
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new ApiError(res.status, data.error || 'Request failed', data.errors || {});
  return data;
}
