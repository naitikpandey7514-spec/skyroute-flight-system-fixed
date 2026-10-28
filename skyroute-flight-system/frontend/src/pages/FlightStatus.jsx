import { useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { AlertTriangle, Info, RefreshCw, Search } from 'lucide-react';
import { api } from '../services/api.js';
import RouteMap from '../components/RouteMap.jsx';
import { errorText } from '../components/admin/AdminUI.jsx';
import { dateIn, timeIn } from '../utils/format.js';

const TONE = { cancelled: 'bad', delayed: 'warn', landed: 'good', in_flight: 'live', departed: 'live' };

export default function FlightStatus() {
  const [params, setParams] = useSearchParams();
  const selectedId = params.get('id');
  const [q, setQ] = useState(params.get('q') || '');
  const [date, setDate] = useState(params.get('date') || '');
  const [results, setResults] = useState(null);
  const [error, setError] = useState('');
  const [searching, setSearching] = useState(false);

  const search = async (e) => {
    e?.preventDefault();
    setError('');
    setSearching(true);
    try {
      setResults(await api.flightStatus.search(q.trim(), date));
      setParams({ q: q.trim(), ...(date ? { date } : {}) });
    } catch (err) {
      setResults(null);
      setError(errorText(err));
    } finally {
      setSearching(false);
    }
  };

  useEffect(() => {
    if (params.get('q')) search();
  }, []); // eslint-disable-line react-hooks/exhaustive-deps

  return (
    <>
      <section className="page-hero compact">
        <div className="container">
          <h1>Flight status</h1>
          <p className="muted-light">Search by flight number (X1 101), route (DEL-BOM), or airport. Data is from the SkyRoute demo schedule.</p>
        </div>
      </section>

      <div className="container section status-layout">
        <div>
          <form className="card card-body status-search" onSubmit={search} role="search">
            <div className="field stacked">
              <label htmlFor="fs-q">Flight, route, or airport</label>
              <input id="fs-q" value={q} onChange={(e) => setQ(e.target.value)} placeholder="X1 101 or DEL-BOM" maxLength={40} />
            </div>
            <div className="field stacked">
              <label htmlFor="fs-date">Date (optional)</label>
              <input id="fs-date" type="date" value={date} onChange={(e) => setDate(e.target.value)} />
            </div>
            <button className="btn btn-primary" type="submit" disabled={searching || q.trim().length < 2}>
              <Search size={16} /> {searching ? 'Searching…' : 'Check status'}
            </button>
          </form>

          {error && <div className="form-alert" role="alert">{error}</div>}

          {results && results.length === 0 && (
            <div className="card card-body empty-state"><p className="muted">No flights matched. The demo schedule covers the last day to the next three days, or the date you choose.</p></div>
          )}

          <ul className="status-results">
            {results?.map((f) => (
              <li key={f.id}>
                <button className={`status-row ${String(f.id) === selectedId ? 'active' : ''}`}
                  onClick={() => setParams({ ...(q ? { q } : {}), id: f.id, ...(date ? { date } : {}) })}>
                  <strong>{f.flight_number}</strong>
                  <span>{f.origin.iata_code} → {f.destination.iata_code}</span>
                  <span className="muted small">{dateIn(f.departure_local, f.origin.time_zone)} · {timeIn(f.departure_local, f.origin.time_zone)}</span>
                  <span className={`status-chip ${TONE[f.status] || ''}`}>{f.status.replace('_', ' ')}</span>
                </button>
              </li>
            ))}
          </ul>
        </div>

        <div>
          {selectedId
            ? <StatusDetail id={selectedId} />
            : <div className="card card-body"><p className="muted">Choose a flight to see its status, schedule, and demo tracking.</p></div>}
        </div>
      </div>
    </>
  );
}

function StatusDetail({ id }) {
  const [s, setS] = useState(null);
  const [error, setError] = useState('');
  const [updatedAt, setUpdatedAt] = useState(null);

  const load = () => api.flightStatus.get(id)
    .then((d) => { setS(d); setError(''); setUpdatedAt(new Date()); })
    .catch((err) => setError(errorText(err)));

  useEffect(() => {
    setS(null);
    load();
    const timer = setInterval(load, 30000);
    return () => clearInterval(timer);
  }, [id]); // eslint-disable-line react-hooks/exhaustive-deps

  if (error) return <div className="form-alert" role="alert">{error}</div>;
  if (!s) return <div className="card card-body" role="status">Loading status…</div>;

  const tone = TONE[s.status] || '';
  const timeRow = (label, sched, est, actual) => (
    <tr>
      <th scope="row">{label}</th>
      <td>{sched ? timeIn(sched, s.origin.time_zone) : '—'}</td>
      <td>{est ? timeIn(est, s.origin.time_zone) : '—'}</td>
      <td>{actual ? timeIn(actual, s.origin.time_zone) : '—'}</td>
    </tr>
  );

  return (
    <div className="status-detail">
      <div className="card card-body">
        <div className="status-head">
          <div>
            <h2 className="section-subtitle">{s.flight_number} · {s.origin.city} → {s.destination.city}</h2>
            <p className="muted small">{s.airline} · {s.origin.iata_code} to {s.destination.iata_code}</p>
          </div>
          <span className={`status-chip big ${tone}`}>{s.status_label}</span>
        </div>

        <div className="notice-box data-source" role="note">
          <Info size={16} /> {s.data_source} Times are estimates unless marked as actual.
        </div>
        {s.stale && <div className="form-alert"><AlertTriangle size={16} /> {s.stale_note}</div>}
        {s.cancel_reason && <div className="form-alert">Cancelled: {s.cancel_reason}</div>}

        <table className="times-table">
          <thead><tr><th /><th>Scheduled</th><th>Estimated</th><th>Actual</th></tr></thead>
          <tbody>
            {timeRow('Departure', s.scheduled_departure_local, s.estimated_departure_local, s.actual_departure_local)}
            {timeRow('Arrival', s.scheduled_arrival_local, s.estimated_arrival_local, null)}
          </tbody>
        </table>
        <p className="muted small">Actual departure is estimated from the schedule and delay. No recorded time is available in this demo. {s.gate_note}</p>

        <div className="status-meta">
          <span>Delay: {s.delay_minutes ? `${s.delay_minutes} min` : 'none recorded'}</span>
          <span>Last update: {s.last_updated ? new Date(s.last_updated).toLocaleString('en-IN') : 'none recorded'}</span>
          <span>Refreshed {updatedAt?.toLocaleTimeString('en-IN')} <button className="link-btn" onClick={load}><RefreshCw size={14} /> Refresh</button></span>
        </div>
      </div>

      {s.tracking && <TrackingCard s={s} />}

      <div className="card card-body">
        <p className="muted small">Booked on this flight? <Link to="/trips">Open My Trips</Link>. Alerts by email, SMS, or WhatsApp are not configured. Delay and cancellation notices appear under Notifications when recorded.</p>
      </div>
    </div>
  );
}

function TrackingCard({ s }) {
  const t = s.tracking;
  return (
    <div className="card card-body tracking">
      <div className="status-head">
        <h2 className="section-subtitle small-title">Route progress</h2>
        <span className="sim-badge">SIMULATED POSITION</span>
      </div>
      <div className="progress" role="progressbar" aria-valuemin={0} aria-valuemax={100} aria-valuenow={t.progress_percent} aria-label="Route progress">
        <span style={{ width: `${t.progress_percent}%` }} />
      </div>
      <div className="tracking-stats">
        <div><span>Progress</span><strong>{t.progress_percent}%</strong></div>
        <div><span>Remaining</span><strong>{t.remaining_km.toLocaleString('en-IN')} km</strong></div>
        <div><span>Total route</span><strong>{t.total_km.toLocaleString('en-IN')} km</strong></div>
        <div><span>Time left (est.)</span><strong>{t.remaining_minutes} min</strong></div>
      </div>
      <RouteMap
        height={260}
        fitKey={s.id}
        points={[
          { lat: t.route.origin.lat, lon: t.route.origin.lon, label: t.route.origin.iata_code, title: `Origin ${t.route.origin.iata_code}` },
          { lat: t.route.destination.lat, lon: t.route.destination.lon, label: t.route.destination.iata_code, title: `Destination ${t.route.destination.iata_code}` },
        ]}
        line={{ from: t.route.origin, to: t.route.destination }}
        position={t.position}
        label={`Simulated position for ${s.flight_number}`}
      />
      <p className="muted small">{t.note} Straight-line approximation between airports; route progress is calculated from the schedule and the delay.</p>
    </div>
  );
}
