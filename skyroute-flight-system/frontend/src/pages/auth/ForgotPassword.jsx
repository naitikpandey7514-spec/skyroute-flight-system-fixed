import { useState } from 'react';
import { Link } from 'react-router-dom';
import { api } from '../../services/api.js';

export default function ForgotPassword() {
  const [email, setEmail] = useState('');
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');
  const [busy, setBusy] = useState(false);

  const onSubmit = async (e) => {
    e.preventDefault();
    setError('');
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
      setError('Enter a valid email address.');
      return;
    }
    setBusy(true);
    try {
      const data = await api.auth.forgotPassword({ email: email.trim().toLowerCase() });
      setMessage(data.message);
    } catch (err) {
      setError(err.message);
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="auth-page">
      <div className="auth-card card">
        <div className="card-body">
          <h1>Reset your password</h1>
          <p className="muted">Enter the email address on your account and we will send a reset link.</p>

          {message ? (
            <div className="form-success" role="status">
              {message}
              <p className="muted small">
                Demo note: this build does not send real email. The message is stored in the
                <code> mail_outbox </code> table for review.
              </p>
            </div>
          ) : (
            <form onSubmit={onSubmit} noValidate aria-label="Forgot password">
              <div className={`field stacked ${error ? 'has-error' : ''}`}>
                <label htmlFor="fp-email">Email address</label>
                <input id="fp-email" type="email" autoComplete="email" value={email}
                  onChange={(e) => setEmail(e.target.value)} aria-invalid={Boolean(error)} />
                {error && <div className="field-error">{error}</div>}
              </div>
              <button className="btn btn-primary btn-block" type="submit" disabled={busy}>
                {busy ? 'Sending…' : 'Send reset link'}
              </button>
            </form>
          )}
          <p className="auth-links center"><Link to="/login">Back to log in</Link></p>
        </div>
      </div>
    </div>
  );
}
