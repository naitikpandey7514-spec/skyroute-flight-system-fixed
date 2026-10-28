import { useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { api } from '../../services/api.js';
import PasswordRules, { passwordChecks } from '../../components/PasswordRules.jsx';

export default function ResetPassword() {
  const [params] = useSearchParams();
  const token = params.get('token') || '';
  const [password, setPassword] = useState('');
  const [confirm, setConfirm] = useState('');
  const [errors, setErrors] = useState({});
  const [done, setDone] = useState(false);
  const [formError, setFormError] = useState('');
  const [busy, setBusy] = useState(false);

  if (!token) {
    return (
      <div className="auth-page">
        <div className="auth-card card"><div className="card-body">
          <h1>Invalid link</h1>
          <p className="muted">This reset link is missing its token. Request a new link to continue.</p>
          <Link className="btn btn-primary" to="/forgot-password">Request a new link</Link>
        </div></div>
      </div>
    );
  }

  const onSubmit = async (e) => {
    e.preventDefault();
    const found = {};
    if (passwordChecks(password).some((c) => c.label !== 'Does not contain your email name' && !c.ok)) {
      found.password = 'Password does not meet all requirements.';
    }
    if (password !== confirm) found.confirm_password = 'Passwords do not match.';
    setErrors(found);
    setFormError('');
    if (Object.keys(found).length) return;

    setBusy(true);
    try {
      await api.auth.resetPassword({ token, password, confirm_password: confirm });
      setDone(true);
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
          <h1>Choose a new password</h1>
          {done ? (
            <div className="form-success" role="status">
              Your password has been reset. <Link to="/login">Log in with your new password.</Link>
            </div>
          ) : (
            <form onSubmit={onSubmit} noValidate aria-label="Reset password">
              <div className={`field stacked ${errors.password ? 'has-error' : ''}`}>
                <label htmlFor="rp-password">New password</label>
                <input id="rp-password" type="password" autoComplete="new-password" value={password}
                  onChange={(e) => setPassword(e.target.value)} aria-invalid={Boolean(errors.password)} />
                {errors.password && <div className="field-error">{errors.password}</div>}
              </div>
              <div className={`field stacked ${errors.confirm_password ? 'has-error' : ''}`}>
                <label htmlFor="rp-confirm">Confirm new password</label>
                <input id="rp-confirm" type="password" autoComplete="new-password" value={confirm}
                  onChange={(e) => setConfirm(e.target.value)} aria-invalid={Boolean(errors.confirm_password)} />
                {errors.confirm_password && <div className="field-error">{errors.confirm_password}</div>}
              </div>
              <PasswordRules password={password} />
              {formError && <div className="form-alert" role="alert">{formError}</div>}
              <button className="btn btn-primary btn-block" type="submit" disabled={busy}>
                {busy ? 'Saving…' : 'Reset password'}
              </button>
            </form>
          )}
        </div>
      </div>
    </div>
  );
}
