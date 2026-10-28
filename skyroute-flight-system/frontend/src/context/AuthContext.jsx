import { createContext, useCallback, useContext, useEffect, useMemo, useState } from 'react';
import { api, setCsrfToken } from '../services/api.js';

const AuthContext = createContext(null);

export function AuthProvider({ children }) {
  const [user, setUser] = useState(null);
  const [status, setStatus] = useState('loading'); // 'loading' | 'ready'

  const applySession = useCallback((data) => {
    setCsrfToken(data.csrf_token);
    setUser(data.user);
  }, []);

  const clearSession = useCallback(() => {
    setCsrfToken(null);
    setUser(null);
  }, []);

  // Restore the session from the HttpOnly cookie on page load.
  const refresh = useCallback(async () => {
    try {
      applySession(await api.auth.me());
    } catch (err) {
      if (err.status === 401) clearSession();
      else console.error('Session check failed', err);
    } finally {
      setStatus('ready');
    }
  }, [applySession, clearSession]);

  useEffect(() => { refresh(); }, [refresh]);

  const login = useCallback(async (email, password) => {
    const data = await api.auth.login({ email, password });
    applySession(data);
    return data.user;
  }, [applySession]);

  const register = useCallback(async (form) => {
    const data = await api.auth.register(form);
    applySession(data);
    return data.user;
  }, [applySession]);

  const logout = useCallback(async () => {
    try {
      await api.auth.logout();
    } finally {
      clearSession();
    }
  }, [clearSession]);

  const value = useMemo(() => ({
    user,
    status,
    isAuthenticated: user !== null,
    isAdmin: user?.role === 'admin',
    isStaff: user?.role === 'admin' || user?.role === 'operations',
    login,
    register,
    logout,
    refresh,
    setUser,
  }), [user, status, login, register, logout, refresh]);

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}

export function useAuth() {
  const ctx = useContext(AuthContext);
  if (!ctx) throw new Error('useAuth must be used inside AuthProvider');
  return ctx;
}
