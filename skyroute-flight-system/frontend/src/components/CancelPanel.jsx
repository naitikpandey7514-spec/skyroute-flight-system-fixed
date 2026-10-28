import { useEffect, useState } from 'react';
import { api } from '../services/api.js';
import { moneyPrecise } from '../utils/format.js';

// Shows the refund estimate before anything changes. The same calculation runs again on the server when confirmed.
export default function CancelPanel({ booking, onDone, onClose }) {
  const [quote, setQuote] = useState(null);
  const [error, setError] = useState('');
  const [reason, setReason] = useState('');
  const [ack, setAck] = useState(false);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    api.bookings.cancelQuote(booking.id).then(setQuote).catch((err) => setError(err.message));
  }, [booking.id]);

  const confirm = async () => {
    setBusy(true);
    setError('');
    try {
      const result = await api.bookings.cancel(booking.id, { reason });
      onDone(result.booking);
    } catch (err) {
      setError(err.message);
    } finally {
      setBusy(false);
    }
  };

  return (
    <section className="card card-body panel" aria-labelledby="cancel-title">
      <h2 id="cancel-title" className="section-subtitle">Cancel booking {booking.reference}</h2>
      {!quote && !error && <p className="muted" role="status">Calculating refund…</p>}
      {error && <div className="form-alert" role="alert">{error}</div>}

      {quote && (
        <>
          {!quote.eligible ? (
            <div className="form-alert" role="alert">{quote.reason}</div>
          ) : (
            <>
              <p className="muted small">{quote.policy}</p>
              <table className="breakdown">
                <tbody>
                  {quote.legs.map((l) => (
                    <tr key={l.leg}>
                      <td>{l.leg === 'outbound' ? 'Outbound' : 'Return'} fare {l.flight_number} (fee {l.fee_percent}%)</td>
                      <td className="num">{moneyPrecise(l.fare - l.fee)}</td>
                    </tr>
                  ))}
                  <tr><td>Seat charges (refunded in full)</td><td className="num">{moneyPrecise(quote.seat_refund)}</td></tr>
                  <tr className="sub"><td>Cancellation fees</td><td className="num">− {moneyPrecise(quote.fee_amount)}</td></tr>
                  <tr className="total"><td>Estimated refund</td><td className="num">{moneyPrecise(quote.refund_amount)}</td></tr>
                </tbody>
              </table>
              <p className="muted small">{quote.refund_note}{quote.refund_method ? ` Refund method: ${quote.refund_method} (simulated).` : ''}</p>

              <div className="field stacked" style={{ marginBottom: '.8rem' }}>
                <label htmlFor="cancel-reason">Reason (optional)</label>
                <input id="cancel-reason" maxLength={200} value={reason} onChange={(e) => setReason(e.target.value)} />
              </div>
              <label className="checkbox">
                <input type="checkbox" checked={ack} onChange={(e) => setAck(e.target.checked)} />
                <span>I understand that cancelling releases all seats on this booking and cannot be undone.</span>
              </label>
            </>
          )}
        </>
      )}

      <div className="step-actions">
        <button className="btn btn-ghost-dark" onClick={onClose} disabled={busy}>Keep booking</button>
        {quote?.eligible && (
          <button className="btn btn-danger" onClick={confirm} disabled={!ack || busy}>
            {busy ? 'Cancelling…' : 'Cancel booking'}
          </button>
        )}
      </div>
    </section>
  );
}
