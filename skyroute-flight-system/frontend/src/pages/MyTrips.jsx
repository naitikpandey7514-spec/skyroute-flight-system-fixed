import { useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { Search } from 'lucide-react';
import { api } from '../services/api.js';
import { CABIN_LABELS, dateIn, moneyPrecise, timeIn } from '../utils/format.js';

const PERIODS = [['upcoming', 'Upcoming'], ['past', 'Past'], ['all', 'All']];
const STATUSES = [
  ['any', 'Any status'], ['PENDING_PAYMENT', 'Awaiting payment'], ['CONFIRMED', 'Confirmed'],
  ['CANCELLED', 'Cancelled'], ['EXPIRED', 'Expired'],
];
const STATUS_LABEL = Object.fromEntries(STATUSES);

export default function MyTrips() {
  const [params, setParams] = useSearchParams();
  const period = params.get('period') || 'upcoming';
  const status = params.get('status') || 'any';
  const q = params.get('q') || '';
  const [search, setSearch] = useState(q);
  const [state, setState] = useState({ loading: true, error: '', items: [] });

  useEffect(() => {
    let cancelled = false;
    setState((s) => ({ ...s, loading: true, error: '' }));
    api.bookings.list({ period, status, q })
      .then((items) => { if (!cancelled) setState({ loading: false, error: '', items }); })
      .catch((err) => { if (!cancelled) setState({ loading: false, error: err.message, items: [] }); });
    return () => { cancelled = true; };
  }, [period, status, q]);

  const update = (patch) => {
    const next = new URLSearchParams(params);
    Object.entries(patch).forEach(([k, v]) => { if (v) next.set(k, v); else next.delete(k); });
    setParams(next);
  };

  return (
    <>
      <section className="page-hero compact">
        <div className="container">
          <h1>My trips</h1>
          <p className="muted-light">Upcoming and past journeys, tickets, changes, and refunds. Demo bookings only.</p>
        </div>
      </section>

      <div className="container section trips-layout">
        <div className="trips-toolbar">
          <div className="tabs-row" role="tablist" aria-label="Trip period">
            {PERIODS.map(([v, l]) => (
              <button key={v} role="tab" aria-selected={period === v} className={period === v ? 'active' : ''}
                onClick={() => update({ period: v })}>{l}</button>
            ))}
          </div>
          <form className="trip-search" onSubmit={(e) => { e.preventDefault(); update({ q: search.trim() }); }}>
            <label htmlFor="trip-q" className="sr-only">Search by reference or passenger name</label>
            <input id="trip-q" placeholder="Reference or passenger name" value={search} maxLength={60}
              onChange={(e) => setSearch(e.target.value)} />
            <button className="btn btn-ghost-dark" type="submit"><Search size={16} /> Search</button>
          </form>
          <select aria-label="Filter by status" value={status} onChange={(e) => update({ status: e.target.value })}>
            {STATUSES.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
          </select>
        </div>

        {state.error && <div className="form-alert" role="alert">{state.error}</div>}
        {state.loading && <p className="muted" role="status">Loading your trips…</p>}

        {!state.loading && !state.error && state.items.length === 0 && (
          <div className="card card-body empty-state">
            <h3>No trips here yet</h3>
            <p className="muted">Search for flights to book your next journey.</p>
            <Link className="btn btn-primary" to="/">Search flights</Link>
          </div>
        )}

        <ul className="trip-list">
          {state.items.map((b) => {
            const first = b.legs[0];
            const last = b.legs[b.legs.length - 1];
            return (
              <li className="card trip-card" key={b.id}>
                <div className="trip-main">
                  <div className="trip-head">
                    <span className={`status-tag ${b.status.toLowerCase()}`}>{STATUS_LABEL[b.status] || b.status}</span>
                    <span className="muted small">Ref {b.reference} · {b.trip_type === 'roundtrip' ? 'Round trip' : 'One way'}</span>
                  </div>
                  <h2>{first.origin.city} → {last.destination.city}</h2>
                  <p className="muted small">
                    {dateIn(first.departure_local, first.origin.time_zone)} · {timeIn(first.departure_local, first.origin.time_zone)}
                    {' · '}{first.flight_number} · {CABIN_LABELS[first.cabin]} · {b.party.adults + b.party.children + b.party.infants} traveller(s)
                  </p>
                  {b.cancellation && <p className="small danger-text">Cancelled: {b.cancellation.reason}</p>}
                  {b.refund && <p className="small">Refund {b.refund.reference}: {b.refund.status === 'completed' ? 'completed (demo)' : 'processing (demo)'}</p>}
                  {b.change_requests.some((c) => c.status === 'pending') && <p className="small">Reschedule request awaiting review.</p>}
                </div>
                <div className="trip-side">
                  <strong className="trip-amount">{moneyPrecise(b.total)}</strong>
                  <Link className="btn btn-primary" to={`/bookings/${b.id}`}>View details</Link>
                  {b.status === 'PENDING_PAYMENT' && <Link className="btn btn-ghost-dark" to={`/bookings/${b.id}/pay`}>Pay now</Link>}
                  {b.status === 'CONFIRMED' && <Link className="btn btn-ghost-dark" to={`/bookings/${b.id}?panel=cancel`}>Cancel or change</Link>}
                </div>
              </li>
            );
          })}
        </ul>
      </div>
    </>
  );
}
