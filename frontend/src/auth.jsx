import { createContext, useContext, useEffect, useState } from 'react';
import { api, getAuth, setAuth, setLogoutHandler } from './api';

const Ctx = createContext(null);
export const useAuth = () => useContext(Ctx);

export function AuthProvider({ children }) {
  const [user, setUser] = useState(getAuth()?.user ?? null);

  useEffect(() => { setLogoutHandler(() => setUser(null)); }, []);

  async function authenticate(path, body) {
    const data = await api(path, { method: 'POST', body });
    setAuth(data);
    setUser(data.user);
  }

  const value = {
    user,
    login: (email, password) => authenticate('/auth/login', { email, password }),
    register: (name, email, password) => authenticate('/auth/register', { name, email, password }),
    async logout() {
      const rt = getAuth()?.refresh_token;
      try { await api('/auth/logout', { method: 'POST', body: { refresh_token: rt }, retry: false }); } catch { /* ignore */ }
      setAuth(null);
      setUser(null);
    },
  };
  return <Ctx.Provider value={value}>{children}</Ctx.Provider>;
}
