import { useEffect, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { Trash2, UserPlus } from 'lucide-react';
import { api } from '../services/api.js';
import { useAuth } from '../context/AuthContext.jsx';
import PasswordRules, { passwordChecks } from '../components/PasswordRules.jsx';

const TABS = [
  { id: 'personal', label: 'Personal details' },
  { id: 'preferences', label: 'Travel preferences' },
  { id: 'security', label: 'Security' },
  { id: 'passengers', label: 'Saved passengers' },
];

const CABIN_OPTIONS = [
  ['economy', 'Economy'], ['premium_economy', 'Premium Economy'], ['business', 'Business'], ['first', 'First Class'],
];
const SEAT_OPTIONS = [['any', 'No preference'], ['window', 'Window'], ['aisle', 'Aisle'], ['middle', 'Middle']];
const GENDER_OPTIONS = [['', 'Prefer not to say'], ['female', 'Female'], ['male', 'Male'], ['other', 'Other']];
const RELATION_OPTIONS = [['self', 'Myself'], ['family', 'Family'], ['friend', 'Friend'], ['other', 'Other']];

export default function Profile() {
  const { setUser } = useAuth();
  const [params, setParams] = useSearchParams();
  const tab = TABS.some((t) => t.id === params.get('tab')) ? params.get('tab') : 'personal';

  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState('');
  const [data, setData] = useState(null); // { user, profile }

  useEffect(() => {
    api.profile.get()
      .then((d) => setData(d))
      .catch((err) => setLoadError(err.message))
      .finally(() => setLoading(false));
  }, []);

  if (loading) return <div className="container section" role="status">Loading profile…</div>;
  if (loadError) return <div className="container section"><div className="form-alert" role="alert">{loadError}</div></div>;

  return (
    <>
      <section className="page-hero">
        <div className="container">
          <span className="status-pill">Your account</span>
          <h1 style={{ marginTop: '.75rem' }}>Hello, {data.user.full_name.split(' ')[0]}</h1>
          <p style={{ opacity: 0.9, margin: 0 }}>Manage your details, preferences, security, and saved passengers.</p>
        </div>
      </section>

      <div className="container section profile-layout">
        <nav className="profile-tabs" aria-label="Account sections">
          {TABS.map((t) => (
            <button key={t.id} className={tab === t.id ? 'active' : ''} aria-current={tab === t.id ? 'page' : undefined}
              onClick={() => setParams({ tab: t.id })}>
              {t.label}
            </button>
          ))}
        </nav>

        <div className="profile-panel card card-body">
          {tab === 'personal' && <PersonalForm initial={data} onSaved={(d) => { setData(d); setUser(d.user); }} />}
          {tab === 'preferences' && <PreferencesForm initial={data} onSaved={(d) => { setData(d); setUser(d.user); }} />}
          {tab === 'security' && <SecurityForm email={data.user.email} />}
          {tab === 'passengers' && <SavedPassengers />}
        </div>
      </div>
    </>
  );
}

function Notice({ kind, children }) {
  return <div className={kind === 'ok' ? 'form-success' : 'form-alert'} role={kind === 'ok' ? 'status' : 'alert'}>{children}</div>;
}

function PersonalForm({ initial, onSaved }) {
  const [form, setForm] = useState({
    full_name: initial.user.full_name || '',
    mobile: initial.user.mobile || '',
    address_line: initial.profile.address_line || '',
    city: initial.profile.city || '',
    state: initial.profile.state || '',
    postal_code: initial.profile.postal_code || '',
    country: initial.profile.country || 'India',
    nationality: initial.profile.nationality || '',
  });
  const [errors, setErrors] = useState({});
  const [notice, setNotice] = useState(null);
  const [busy, setBusy] = useState(false);

  const save = async (e) => {
    e.preventDefault();
    setBusy(true);
    setNotice(null);
    try {
      const updated = await api.profile.update({
        ...form,
        preferred_cabin: initial.profile.preferred_cabin,
        preferred_seat: initial.profile.preferred_seat,
        newsletter_opt_in: initial.profile.newsletter_opt_in,
      });
      setErrors({});
      setNotice({ kind: 'ok', text: 'Your details have been saved.' });
      onSaved(updated);
    } catch (err) {
      setErrors(err.fields || {});
      setNotice({ kind: 'err', text: err.message });
    } finally {
      setBusy(false);
    }
  };

  const input = (id, label, props = {}) => (
    <div className={`field stacked ${errors[id] ? 'has-error' : ''}`}>
      <label htmlFor={`pf-${id}`}>{label}</label>
      <input id={`pf-${id}`} value={form[id]} onChange={(e) => setForm({ ...form, [id]: e.target.value })}
        aria-invalid={Boolean(errors[id])} {...props} />
      {errors[id] && <div className="field-error">{errors[id]}</div>}
    </div>
  );

  return (
    <form onSubmit={save} noValidate aria-label="Personal details">
      <h2 className="form-section">Personal details</h2>
      <p className="muted small">Email address and date of birth are verified at registration and cannot be changed here.</p>
      <div className="form-grid">
        {input('full_name', 'Full name', { autoComplete: 'name' })}
        <div className="field stacked">
          <label htmlFor="pf-email">Email address</label>
          <input id="pf-email" value={initial.user.email} disabled />
        </div>
        {input('mobile', 'Mobile number', { type: 'tel' })}
        {input('nationality', 'Nationality')}
        {input('address_line', 'Address')}
        {input('city', 'City')}
        {input('state', 'State')}
        {input('postal_code', 'Postal code')}
        {input('country', 'Country')}
      </div>
      {notice && <Notice kind={notice.kind}>{notice.text}</Notice>}
      <button className="btn btn-primary" type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save details'}</button>
    </form>
  );
}

function PreferencesForm({ initial, onSaved }) {
  const [form, setForm] = useState({
    preferred_cabin: initial.profile.preferred_cabin,
    preferred_seat: initial.profile.preferred_seat,
    newsletter_opt_in: initial.profile.newsletter_opt_in,
  });
  const [notice, setNotice] = useState(null);
  const [busy, setBusy] = useState(false);

  const save = async (e) => {
    e.preventDefault();
    setBusy(true);
    setNotice(null);
    try {
      const updated = await api.profile.update({
        full_name: initial.user.full_name,
        mobile: initial.user.mobile || '',
        address_line: initial.profile.address_line || '',
        city: initial.profile.city || '',
        state: initial.profile.state || '',
        postal_code: initial.profile.postal_code || '',
        country: initial.profile.country || 'India',
        nationality: initial.profile.nationality || '',
        ...form,
      });
      setNotice({ kind: 'ok', text: 'Preferences saved. They will pre-fill your next search.' });
      onSaved(updated);
    } catch (err) {
      setNotice({ kind: 'err', text: err.message });
    } finally {
      setBusy(false);
    }
  };

  return (
    <form onSubmit={save} aria-label="Travel preferences">
      <h2 className="form-section">Travel preferences</h2>
      <div className="form-grid">
        <div className="field stacked">
          <label htmlFor="pref-cabin">Preferred cabin</label>
          <select id="pref-cabin" value={form.preferred_cabin}
            onChange={(e) => setForm({ ...form, preferred_cabin: e.target.value })}>
            {CABIN_OPTIONS.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
          </select>
        </div>
        <div className="field stacked">
          <label htmlFor="pref-seat">Preferred seat</label>
          <select id="pref-seat" value={form.preferred_seat}
            onChange={(e) => setForm({ ...form, preferred_seat: e.target.value })}>
            {SEAT_OPTIONS.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
          </select>
        </div>
      </div>
      <label className="checkbox">
        <input type="checkbox" checked={form.newsletter_opt_in}
          onChange={(e) => setForm({ ...form, newsletter_opt_in: e.target.checked })} />
        <span>Send me route ideas and demo offers by email.</span>
      </label>
      {notice && <Notice kind={notice.kind}>{notice.text}</Notice>}
      <button className="btn btn-primary" type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save preferences'}</button>
    </form>
  );
}

function SecurityForm({ email }) {
  const [form, setForm] = useState({ current_password: '', new_password: '', confirm_password: '' });
  const [errors, setErrors] = useState({});
  const [notice, setNotice] = useState(null);
  const [busy, setBusy] = useState(false);

  const save = async (e) => {
    e.preventDefault();
    const found = {};
    if (!form.current_password) found.current_password = 'Current password is required.';
    if (passwordChecks(form.new_password, email).some((c) => !c.ok)) found.new_password = 'New password does not meet all requirements.';
    if (form.new_password !== form.confirm_password) found.confirm_password = 'Passwords do not match.';
    setErrors(found);
    setNotice(null);
    if (Object.keys(found).length) return;

    setBusy(true);
    try {
      const res = await api.profile.changePassword(form);
      setForm({ current_password: '', new_password: '', confirm_password: '' });
      setNotice({ kind: 'ok', text: res.message });
    } catch (err) {
      setErrors(err.fields || {});
      setNotice({ kind: 'err', text: err.message });
    } finally {
      setBusy(false);
    }
  };

  const input = (id, label, autoComplete) => (
    <div className={`field stacked ${errors[id] ? 'has-error' : ''}`}>
      <label htmlFor={`sec-${id}`}>{label}</label>
      <input id={`sec-${id}`} type="password" autoComplete={autoComplete} value={form[id]}
        onChange={(e) => setForm({ ...form, [id]: e.target.value })} aria-invalid={Boolean(errors[id])} />
      {errors[id] && <div className="field-error">{errors[id]}</div>}
    </div>
  );

  return (
    <form onSubmit={save} noValidate aria-label="Change password">
      <h2 className="form-section">Change password</h2>
      <p className="muted small">Changing your password signs you out of all other devices.</p>
      <div className="form-grid">
        {input('current_password', 'Current password', 'current-password')}
        <div />
        {input('new_password', 'New password', 'new-password')}
        {input('confirm_password', 'Confirm new password', 'new-password')}
      </div>
      <PasswordRules password={form.new_password} email={email} />
      {notice && <Notice kind={notice.kind}>{notice.text}</Notice>}
      <button className="btn btn-primary" type="submit" disabled={busy}>{busy ? 'Updating…' : 'Update password'}</button>
    </form>
  );
}

function SavedPassengers() {
  const [list, setList] = useState(null);
  const [form, setForm] = useState({ full_name: '', date_of_birth: '', gender: '', nationality: '', relation_type: 'family' });
  const [errors, setErrors] = useState({});
  const [notice, setNotice] = useState(null);
  const [busy, setBusy] = useState(false);

  const load = () => api.profile.passengers().then(setList).catch((err) => setNotice({ kind: 'err', text: err.message }));
  useEffect(() => { load(); }, []);

  const add = async (e) => {
    e.preventDefault();
    setBusy(true);
    setNotice(null);
    try {
      await api.profile.addPassenger({ ...form, gender: form.gender || null, nationality: form.nationality || null });
      setForm({ full_name: '', date_of_birth: '', gender: '', nationality: '', relation_type: 'family' });
      setErrors({});
      setNotice({ kind: 'ok', text: 'Passenger saved.' });
      load();
    } catch (err) {
      setErrors(err.fields || {});
      setNotice({ kind: 'err', text: err.message });
    } finally {
      setBusy(false);
    }
  };

  const remove = async (id) => {
    if (!window.confirm('Remove this saved passenger?')) return;
    try {
      await api.profile.removePassenger(id);
      setNotice({ kind: 'ok', text: 'Saved passenger removed.' });
      load();
    } catch (err) {
      setNotice({ kind: 'err', text: err.message });
    }
  };

  return (
    <>
      <h2 className="form-section">Saved passengers</h2>
      <p className="muted small">Save up to 9 travellers to speed up future bookings. Passport details are not stored here.</p>

      {list === null ? <p className="muted">Loading…</p> : list.length === 0 ? (
        <p className="muted">You have no saved passengers yet.</p>
      ) : (
        <ul className="passenger-list">
          {list.map((p) => (
            <li key={p.id}>
              <div>
                <strong>{p.full_name}</strong>
                <span className="muted small"> · {p.relation_type} · born {p.date_of_birth}</span>
              </div>
              <button className="icon-btn" aria-label={`Remove ${p.full_name}`} onClick={() => remove(p.id)}>
                <Trash2 size={16} />
              </button>
            </li>
          ))}
        </ul>
      )}

      <form onSubmit={add} noValidate aria-label="Add saved passenger">
        <h3 className="form-section small-title"><UserPlus size={16} /> Add a passenger</h3>
        <div className="form-grid">
          <div className={`field stacked ${errors.full_name ? 'has-error' : ''}`}>
            <label htmlFor="sp-name">Full name (as on ID)</label>
            <input id="sp-name" value={form.full_name} onChange={(e) => setForm({ ...form, full_name: e.target.value })} />
            {errors.full_name && <div className="field-error">{errors.full_name}</div>}
          </div>
          <div className={`field stacked ${errors.date_of_birth ? 'has-error' : ''}`}>
            <label htmlFor="sp-dob">Date of birth</label>
            <input id="sp-dob" type="date" value={form.date_of_birth} onChange={(e) => setForm({ ...form, date_of_birth: e.target.value })} />
            {errors.date_of_birth && <div className="field-error">{errors.date_of_birth}</div>}
          </div>
          <div className="field stacked">
            <label htmlFor="sp-gender">Gender</label>
            <select id="sp-gender" value={form.gender} onChange={(e) => setForm({ ...form, gender: e.target.value })}>
              {GENDER_OPTIONS.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
            </select>
          </div>
          <div className="field stacked">
            <label htmlFor="sp-rel">Relationship</label>
            <select id="sp-rel" value={form.relation_type} onChange={(e) => setForm({ ...form, relation_type: e.target.value })}>
              {RELATION_OPTIONS.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
            </select>
          </div>
        </div>
        {notice && <Notice kind={notice.kind}>{notice.text}</Notice>}
        <button className="btn btn-primary" type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save passenger'}</button>
      </form>
    </>
  );
}
