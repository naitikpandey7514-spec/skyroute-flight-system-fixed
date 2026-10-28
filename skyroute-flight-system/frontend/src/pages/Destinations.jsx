import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { Compass, Search } from 'lucide-react';
import { api } from '../services/api.js';
import { useAuth } from '../context/AuthContext.jsx';
import { errorText } from '../components/admin/AdminUI.jsx';
import { money } from '../utils/format.js';

const TAGS = [['', 'All'], ['beaches', 'Beaches'], ['heritage', 'Heritage'], ['nature', 'Nature'], ['food', 'Food'], ['shopping', 'Shopping'], ['adventure', 'Adventure'], ['spiritual', 'Spiritual'], ['city', 'City']];
const GRADIENTS = [
  'linear-gradient(160deg,#0ea5e9,#0c4a6e)', 'linear-gradient(160deg,#64748b,#1e293b)', 'linear-gradient(160deg,#f59e0b,#9a3412)',
  'linear-gradient(160deg,#14b8a6,#134e4a)', 'linear-gradient(160deg,#38bdf8,#1b3d80)', 'linear-gradient(160deg,#818cf8,#312e81)',
];

export default function Destinations() {
  const { isAuthenticated } = useAuth();
  const [q, setQ] = useState('');
  const [tag, setTag] = useState('');
  const [items, setItems] = useState(null);
  const [plans, setPlans] = useState([]);
  const [error, setError] = useState('');

  const load = () => api.destinations.list({ q, tag })
    .then((d) => { setItems(d); setError(''); })
    .catch((e) => setError(errorText(e)));

  useEffect(() => { load(); }, [tag]); // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => { if (isAuthenticated) api.trips.list().then(setPlans).catch(() => {}); }, [isAuthenticated]);

  return (
    <>
      <section className="page-hero">
        <div className="container">
          <span className="status-pill">Explore</span>
          <h1 style={{ marginTop: '.75rem' }}>Find your next destination</h1>
          <p style={{ opacity: .9, margin: 0 }}>Plan a trip with an itinerary and a budget estimate, then search flights. Images are colour panels until licensed photography is added.</p>
        </div>
      </section>

      <div className="container section">
        <div className="explore-toolbar">
          <form className="trip-search" onSubmit={(e) => { e.preventDefault(); load(); }} role="search">
            <label htmlFor="dest-q" className="sr-only">Search destinations</label>
            <input id="dest-q" value={q} maxLength={60} placeholder="Search by name, state, or country" onChange={(e) => setQ(e.target.value)} />
            <button className="btn btn-ghost-dark" type="submit"><Search size={16} /> Search</button>
          </form>
          <Link className="btn btn-primary" to="/explore/routes"><Compass size={16} /> Route explorer</Link>
        </div>
        <div className="chip-row" role="group" aria-label="Filter by interest">
          {TAGS.map(([v, l]) => (
            <button key={v || 'all'} className={`chip ${tag === v ? 'on' : ''}`} aria-pressed={tag === v} onClick={() => setTag(v)}>{l}</button>
          ))}
        </div>

        {error && <div className="form-alert" role="alert">{error}</div>}
        {items === null && !error && <p className="muted" role="status">Loading destinations…</p>}
        {items?.length === 0 && <p className="muted">No destinations match. Try another search or interest.</p>}

        <div className="dest-grid">
          {items?.map((d, i) => (
            <article className="dest-tile" key={d.slug}>
              <div className="dest-art" style={{ background: GRADIENTS[i % GRADIENTS.length] }} aria-hidden="true">
                <span>{d.name}</span>
              </div>
              <div className="dest-body">
                <h2><Link to={`/explore/${d.slug}`}>{d.name}</Link></h2>
                <p className="muted small">{d.region}, {d.country}</p>
                <p className="dest-desc">{d.description}</p>
                <p className="small"><strong>Best time:</strong> {d.best_time || 'Year-round'}</p>
                <p className="small"><strong>Suggested stay:</strong> {d.min_days}–{d.max_days} days</p>
                <p className="small"><strong>Budget estimate:</strong> {money(d.budget_per_day.min)}–{money(d.budget_per_day.max)} per person per day <span className="muted">(estimate)</span></p>
                <div className="row-actions">
                  <Link className="btn btn-ghost-dark small-btn" to={`/explore/${d.slug}`}>Explore</Link>
                  {d.nearby_airport && <Link className="btn btn-primary small-btn" to={`/?to=${d.nearby_airport.iata_code}`}>Search flights</Link>}
                </div>
              </div>
            </article>
          ))}
        </div>

        {isAuthenticated && plans.length > 0 && (
          <section className="card card-body saved-plans">
            <h2 className="section-subtitle">Your saved plans</h2>
            <ul className="history-list">
              {plans.map((p) => (
                <li key={p.id}><Link to={`/plans/${p.id}`}>{p.title}</Link> · {p.start_date} to {p.end_date} · {p.travellers} traveller(s)</li>
              ))}
            </ul>
          </section>
        )}
      </div>
    </>
  );
}
