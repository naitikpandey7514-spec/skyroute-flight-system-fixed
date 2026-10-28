import { useState } from 'react';
import { Link, useLocation, useNavigate } from 'react-router-dom';
import { Eye, EyeOff } from 'lucide-react';
import { useAuth } from '../../context/AuthContext.jsx';

export default function Login() {
  const { login } = useAuth();
  const navigate = useNavigate();
  const location = useLocation();
  const from = location.state?.from || '/';

  const [form, setForm] = useState({ email: '', password: '' });
  const [show, setShow] = useState(false);
  const [errors, setErrors] = useState({});
  const [formError, setFormError] = useState('');
  const [busy, setBusy] = useState(false);

  const onSubmit = async (e) => {
    e.preventDefault();
    const found = {};
    if (!form.email.trim()) found.email = 'Email address is required.';
    if (!form.password) found.password = 'Password is required.';
    setErrors(found);
    setFormError('');
    if (Object.keys(found).length) return;

    setBusy(true);
    try {
      await login(form.email.trim(), form.password);
      navigate(from, { replace: true });
    } catch (err) {
      setFormError(err.message);
      setErrors(err.fields || {});
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="auth-page">
      <div className="auth-card card">
        <div className="card-body">
          <h1>Welcome back</h1>
          <p className="muted">Log in to manage your bookings and saved passengers.</p>

          <form onSubmit={onSubmit} noValidate aria-label="Log in">
            <div className={`field stacked ${errors.email ? 'has-error' : ''}`}>
              <label htmlFor="login-email">Email address</label>
              <input id="login-email" type="email" autoComplete="email" value={form.email}
                onChange={(e) => setForm({ ...form, email: e.target.value })} aria-invalid={Boolean(errors.email)} />
              {errors.email && <div className="field-error">{errors.email}</div>}
            </div>

            <div className={`field stacked ${errors.password ? 'has-error' : ''}`}>
              <label htmlFor="login-password">Password</label>
              <div className="input-with-toggle">
                <input id="login-password" type={show ? 'text' : 'password'} autoComplete="current-password"
                  value={form.password} onChange={(e) => setForm({ ...form, password: e.target.value })}
                  aria-invalid={Boolean(errors.password)} />
                <button type="button" className="toggle" onClick={() => setShow((v) => !v)}
                  aria-label={show ? 'Hide password' : 'Show password'}>
                  {show ? <EyeOff size={18} /> : <Eye size={18} />}
                </button>
              </div>
              {errors.password && <div className="field-error">{errors.password}</div>}
            </div>

            {formError && <div className="form-alert" role="alert">{formError}</div>}

            <button className="btn btn-primary btn-block" type="submit" disabled={busy}>
              {busy ? 'Logging in…' : 'Log in'}
            </button>
          </form>

          <div className="auth-links">
            <Link to="/forgot-password">Forgot password?</Link>
            <span>New to SkyRoute? <Link to="/register">Create an account</Link></span>
          </div>
        </div>
      </div>
    </div>
  );
}
