import { useEffect, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { ArrowLeft } from 'lucide-react';
import { api } from '../services/api.js';
import { useAuth } from '../context/AuthContext.jsx';
import { errorText } from '../components/admin/AdminUI.jsx';
import { money } from '../utils/format.js';

const BUDGETS = [['budget', 'Budget'], ['mid', 'Mid-range'], ['premium', 'Premium']];
const INTERESTS = ['beaches', 'heritage', 'nature', 'food', 'shopping', 'adventure', 'spiritual', 'city'];
const today = () => new Date().toISOString().slice(0, 10);

export default function DestinationDetail() {
  const { slug } = useParams();
  const navigate = useNavigate();
  const { isAuthenticated } = useAuth();
  const [dest, setDest] = useState(null);
  const [error, setError] = useState('');
  const [form, setForm] = useState({ start_date: '', end_date: '', travellers: 2, budget_band: 'mid', interests: [] });
  const [preview, setPreview] = useState(null);
  const [busy, setBusy] = useState(false);
  const [formError, setFormError] = useState('');

  useEffect(() => {
    api.destinations.get(slug).then(setDest).catch((e) => setError(errorText(e)));
  }, [slug]);

  const toggleInterest = (i) => setForm({ ...form, interests: form.interests.includes(i) ? form.interests.filter((x) => x !== i) : [...form.interests, i] });

  const body = () => ({ destination: slug, ...form, travellers: Number(form.travellers) });

  const makePreview = async (e) => {
    e.preventDefault();
    setFormError('');
    setBusy(true);
    try { setPreview(await api.trips.preview(body())); } catch (err) { setPreview(null); setFormError(errorText(err)); } finally { setBusy(false); }
  };

  const save = async () => {
    if (!isAuthenticated) {
      navigate('/login', { state: { from: `/explore/${slug}` } });
      return;
    }
    setBusy(true);
    setFormError('');
    try {
      const saved = await api.trips.save({ ...body(), title: `${dest.name} · ${form.start_date}` });
      navigate(`/plans/${saved.id}`);
    } catch (err) { setFormError(errorText(err)); } finally { setBusy(false); }
  };

  if (error) return <div className="container section"><div className="form-alert" role="alert">{error}</div></div>;
  if (!dest) return <div className="container section" role="status">Loading destination…</div>;

  return (
    <>
      <section className="page-hero compact">
        <div className="container">
          <Link className="link-btn light" to="/explore"><ArrowLeft size={16} /> All destinations</Link>
          <h1>{dest.name}</h1>
          <p className="muted-light">{dest.region}, {dest.country}</p>
        </div>
      </section>

      <div className="container section dest-layout">
        <div className="dest-main">
          <section className="card card-body">
            <p>{dest.description}</p>
            <div className="facts">
              <div><span>Best time</span><strong>{dest.best_time || 'Year-round'}</strong></div>
              <div><span>Suggested stay</span><strong>{dest.min_days}–{dest.max_days} days</strong></div>
              <div><span>Budget (estimate)</span><strong>{money(dest.budget_per_day.min)}–{money(dest.budget_per_day.max)} per day</strong></div>
              <div><span>Nearby airport</span><strong>{dest.nearby_airport ? `${dest.nearby_airport.city} (${dest.nearby_airport.iata_code})` : 'Not in dataset'}</strong></div>
            </div>
            <p className="muted small">{dest.estimate_note}</p>
            {dest.nearby_airport && <Link className="btn btn-primary" to={`/?to=${dest.nearby_airport.iata_code}`}>Search flights to {dest.nearby_airport.city}</Link>}
          </section>

          <section className="card card-body">
            <h2 className="section-subtitle">Popular attractions</h2>
            <ul className="attractions">
              {dest.attractions.map((a) => (
                <li key={a.name}>
                  <strong>{a.name}</strong> <span className="muted small">· about {Math.round(a.typical_minutes / 60 * 10) / 10} h</span>
                  <p className="small">{a.description}</p>
                  <div className="chip-row small-chips">{a.tags.map((t) => <span key={t} className="chip static">{t}</span>)}</div>
                </li>
              ))}
            </ul>
          </section>

          {preview && (
            <section className="card card-body" aria-live="polite">
              <h2 className="section-subtitle">Your itinerary</h2>
              <p className="muted small">{preview.days} day(s) · {preview.travellers} traveller(s) · {preview.budget_band} budget</p>
              {preview.itinerary.map((d) => (
                <div className="day" key={d.day}>
                  <h3 className="small-title">Day {d.day} · {d.date}</h3>
                  <ul>
                    {d.items.map((it, i) => <li key={i}><span className="muted small">{it.slot}: </span>{it.name}{it.minutes ? ` (${Math.round(it.minutes / 60 * 10) / 10} h)` : ''}</li>)}
                  </ul>
                </div>
              ))}
              <div className="estimate">
                <strong>Estimated spending for the trip (excludes flights):</strong>
                <span>{money(preview.estimate.total.min)} to {money(preview.estimate.total.max)}</span>
                <span className="muted small">{preview.estimate.basis}</span>
              </div>
              <p className="muted small">{preview.not_bookable}</p>
              <button className="btn btn-primary" onClick={save} disabled={busy}>{isAuthenticated ? 'Save this plan' : 'Log in to save this plan'}</button>
            </section>
          )}
        </div>

        <aside className="card card-body planner" aria-label="Trip planner">
          <h2 className="section-subtitle small-title">Plan this trip</h2>
          <form onSubmit={makePreview} noValidate>
            <div className="form-grid one">
              <div className="field stacked"><label htmlFor="pl-start">Start date</label>
                <input id="pl-start" type="date" min={today()} value={form.start_date} onChange={(e) => setForm({ ...form, start_date: e.target.value })} /></div>
              <div className="field stacked"><label htmlFor="pl-end">End date</label>
                <input id="pl-end" type="date" min={form.start_date || today()} value={form.end_date} onChange={(e) => setForm({ ...form, end_date: e.target.value })} /></div>
              <div className="field stacked"><label htmlFor="pl-trav">Travellers</label>
                <input id="pl-trav" type="number" min={1} max={9} value={form.travellers} onChange={(e) => setForm({ ...form, travellers: e.target.value })} /></div>
              <div className="field stacked"><label htmlFor="pl-budget">Budget</label>
                <select id="pl-budget" value={form.budget_band} onChange={(e) => setForm({ ...form, budget_band: e.target.value })}>
                  {BUDGETS.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
                </select></div>
            </div>
            <fieldset className="interest-fieldset">
              <legend>Interests (up to six)</legend>
              <div className="chip-row">
                {INTERESTS.map((i) => (
                  <button type="button" key={i} className={`chip ${form.interests.includes(i) ? 'on' : ''}`} aria-pressed={form.interests.includes(i)}
                    disabled={!form.interests.includes(i) && form.interests.length >= 6} onClick={() => toggleInterest(i)}>{i}</button>
                ))}
              </div>
            </fieldset>
            {formError && <div className="form-alert" role="alert">{formError}</div>}
            <button className="btn btn-primary btn-block" type="submit" disabled={busy || !form.start_date || !form.end_date}>
              {busy ? 'Building…' : 'Build itinerary'}
            </button>
          </form>
          <p className="muted small">Itineraries use attractions from our catalogue and a budget estimate. Hotels, transport, and tickets are not booked here.</p>
        </aside>
      </div>
    </>
  );
}
