import { useEffect, useState } from 'react';
import { api } from '../services/api.js';
import { dateIn, moneyPrecise, timeIn } from '../utils/format.js';

// Lets a passenger request a different flight for one leg. Staff approval is required (Phase 8).
export default function ReschedulePanel({ booking, onDone, onClose }) {
  const [leg, setLeg] = useState(booking.legs[0].leg);
  const current = booking.legs.find((l) => l.leg === leg);
  const [options, setOptions] = useState(null);
  const [selected, setSelected] = useState(null);
  const [quote, setQuote] = useState(null);
  const [reason, setReason] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  // Alternative flights on the same route and departure date, in the booked cabin.
  useEffect(() => {
    setOptions(null);
    setSelected(null);
    setQuote(null);
    const date = current.departure_local.slice(0, 10);
    const { origin, destination, cabin } = { origin: current.origin.iata_code, destination: current.destination.iata_code, cabin: current.cabin };
    const adults = booking.party.adults;
    const children = booking.party.children;
    const infants = booking.party.infants;
    api.flights.search({ from: origin, to: destination, date, cabin, adults, children, infants })
      .then((res) => setOptions(res.data.filter((f) => f.id !== current.flight_id)))
      .catch((err) => setError(err.message));
  }, [leg]); // eslint-disable-line react-hooks/exhaustive-deps

  const chooseFlight = async (flight) => {
    setSelected(flight);
    setError('');
    try {
      setQuote(await api.bookings.changeQuote(booking.id, { leg, flight_id: flight.id }));
    } catch (err) {
      setQuote(null);
      setError(err.message);
    }
  };

  const submit = async () => {
    setBusy(true);
    setError('');
    try {
      const res = await api.bookings.changeCreate(booking.id, { leg, flight_id: selected.id, reason });
      onDone(res.booking);
    } catch (err) {
      setError(err.message);
    } finally {
      setBusy(false);
    }
  };

  const pendingForLeg = booking.change_requests.some((c) => c.leg === leg && c.status === 'pending');

  return (
    <section className="card card-body panel" aria-labelledby="resched-title">
      <h2 id="resched-title" className="section-subtitle">Request a reschedule</h2>
      <p className="muted small">Choose a flight on the same route. Staff review the request before the booking changes. Seats are not moved by this request.</p>

      {booking.legs.length > 1 && (
        <div className="leg-tabs" role="tablist">
          {booking.legs.map((l) => (
            <button key={l.leg} role="tab" aria-selected={l.leg === leg} className={l.leg === leg ? 'active' : ''}
              onClick={() => setLeg(l.leg)}>
              {l.leg === 'outbound' ? 'Outbound' : 'Return'} · {l.origin.iata_code} → {l.destination.iata_code}
            </button>
          ))}
        </div>
      )}

      {pendingForLeg && <div className="form-alert" role="status">A reschedule request for this leg is already pending.</div>}
      {error && <div className="form-alert" role="alert">{error}</div>}
      {!options && !error && <p className="muted" role="status">Loading alternative flights…</p>}

      {options && options.length === 0 && <p className="muted">No other flights on this route and date have enough seats for your party.</p>}
      {options && options.map((f) => (
        <button key={f.id} className={`option-row ${selected?.id === f.id ? 'selected' : ''}`} onClick={() => chooseFlight(f)}>
          <span><strong>{f.flight_number}</strong> · {timeIn(f.departure.local, f.origin.time_zone)} → {timeIn(f.arrival.local, f.destination.time_zone)} · {dateIn(f.departure.local, f.origin.time_zone)}</span>
          <span className="muted small">{f.seats_available} seats</span>
        </button>
      ))}

      {quote && (
        <div className="quote-box" role="status">
          {quote.eligible ? (
            <>
              <p><strong>{quote.from.flight_number}</strong> → <strong>{quote.to.flight_number}</strong></p>
              <table className="breakdown">
                <tbody>
                  <tr><td>Change fee ({quote.fee_percent}% of original fare)</td><td className="num">{moneyPrecise(quote.change_fee)}</td></tr>
                  <tr><td>Fare difference</td><td className="num">{moneyPrecise(quote.fare_difference)}</td></tr>
                  <tr className="total"><td>Amount due if approved</td><td className="num">{moneyPrecise(quote.amount_due_now)}</td></tr>
                </tbody>
              </table>
              <p className="muted small">{quote.note}</p>
              <div className="field stacked" style={{ marginBottom: '.8rem' }}>
                <label htmlFor="resched-reason">Reason (optional)</label>
                <input id="resched-reason" maxLength={200} value={reason} onChange={(e) => setReason(e.target.value)} />
              </div>
            </>
          ) : (
            <div className="form-alert">{quote.reason}</div>
          )}
        </div>
      )}

      <div className="step-actions">
        <button className="btn btn-ghost-dark" onClick={onClose} disabled={busy}>Close</button>
        <button className="btn btn-primary" disabled={!quote?.eligible || busy || pendingForLeg} onClick={submit}>
          {busy ? 'Submitting…' : 'Submit request'}
        </button>
      </div>
    </section>
  );
}
