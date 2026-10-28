import { useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { useAuth } from '../../context/AuthContext.jsx';
import PasswordRules, { passwordChecks } from '../../components/PasswordRules.jsx';

const EMPTY = {
  full_name: '', email: '', mobile: '', date_of_birth: '',
  password: '', confirm_password: '', address_line: '', nationality: '', accept_terms: false,
};

export default function Register() {
  const { register } = useAuth();
  const navigate = useNavigate();
  const [form, setForm] = useState(EMPTY);
  const [errors, setErrors] = useState({});
  const [formError, setFormError] = useState('');
  const [busy, setBusy] = useState(false);

  const set = (key) => (e) => {
    const value = e.target.type === 'checkbox' ? e.target.checked : e.target.value;
    setForm((f) => ({ ...f, [key]: value }));
  };

  const validateLocally = () => {
    const found = {};
    if (form.full_name.trim().length < 2) found.full_name = 'Full name is required.';
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(form.email)) found.email = 'Enter a valid email address.';
    if (form.mobile.replace(/[\s-]/g, '').length < 10) found.mobile = 'Enter a valid mobile number.';
    if (!form.date_of_birth) found.date_of_birth = 'Date of birth is required.';
    if (passwordChecks(form.password, form.email).some((c) => !c.ok)) found.password = 'Password does not meet all requirements.';
    if (form.password !== form.confirm_password) found.confirm_password = 'Passwords do not match.';
    if (!form.accept_terms) found.accept_terms = 'You must accept the terms and conditions.';
    return found;
  };

  const onSubmit = async (e) => {
    e.preventDefault();
    const found = validateLocally();
    setErrors(found);
    setFormError('');
    if (Object.keys(found).length) {
      setFormError('Please correct the highlighted fields.');
      return;
    }
    setBusy(true);
    try {
      await register({ ...form, email: form.email.trim().toLowerCase() });
      navigate('/', { replace: true });
    } catch (err) {
      setFormError(err.message);
      setErrors(err.fields || {});
    } finally {
      setBusy(false);
    }
  };

  const field = (id, label, props = {}) => (
    <div className={`field stacked ${errors[id] ? 'has-error' : ''}`}>
      <label htmlFor={id}>{label}</label>
      <input id={id} value={form[id]} onChange={set(id)} aria-invalid={Boolean(errors[id])} {...props} />
      {errors[id] && <div className="field-error">{errors[id]}</div>}
    </div>
  );

  return (
    <div className="auth-page">
      <div className="auth-card wide card">
        <div className="card-body">
          <h1>Create your SkyRoute account</h1>
          <p className="muted">Passengers must be at least 18 years old to create an account.</p>

          <form onSubmit={onSubmit} noValidate aria-label="Create account">
            <h2 className="form-section">Personal details</h2>
            <div className="form-grid">
              {field('full_name', 'Full name', { autoComplete: 'name' })}
              {field('email', 'Email address', { type: 'email', autoComplete: 'email' })}
              {field('mobile', 'Mobile number', { type: 'tel', autoComplete: 'tel', placeholder: '+91 98765 43210' })}
              {field('date_of_birth', 'Date of birth', { type: 'date', autoComplete: 'bday' })}
              {field('nationality', 'Nationality (optional)')}
              {field('address_line', 'Address (optional)', { autoComplete: 'street-address' })}
            </div>

            <h2 className="form-section">Account security</h2>
            <div className="form-grid">
              {field('password', 'Password', { type: 'password', autoComplete: 'new-password' })}
              {field('confirm_password', 'Confirm password', { type: 'password', autoComplete: 'new-password' })}
            </div>
            <PasswordRules password={form.password} email={form.email} />

            <label className={`checkbox ${errors.accept_terms ? 'has-error' : ''}`}>
              <input type="checkbox" checked={form.accept_terms} onChange={set('accept_terms')} />
              <span>I accept the Terms and Conditions and Privacy Policy.</span>
            </label>
            {errors.accept_terms && <div className="field-error">{errors.accept_terms}</div>}

            {formError && <div className="form-alert" role="alert">{formError}</div>}

            <button className="btn btn-primary btn-block" type="submit" disabled={busy}>
              {busy ? 'Creating account…' : 'Create account'}
            </button>
          </form>

          <p className="auth-links center">Already registered? <Link to="/login">Log in</Link></p>
        </div>
      </div>
    </div>
  );
}
