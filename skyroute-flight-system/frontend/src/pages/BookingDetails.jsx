import { useEffect, useState } from 'react';
import { Link, useParams, useSearchParams } from 'react-router-dom';
import { ArrowLeft, CheckCircle2, Clock, Download, Printer, Share2 } from 'lucide-react';
import { api } from '../services/api.js';
import { CABIN_LABELS, dateIn, moneyPrecise, timeIn } from '../utils/format.js';
import CancelPanel from '../components/CancelPanel.jsx';
import ReschedulePanel from '../components/ReschedulePanel.jsx';

const STATUS_LABEL = {
  PENDING_PAYMENT: 'Awaiting payment', CONFIRMED: 'Confirmed', CANCELLED: 'Cancelled', EXPIRED: 'Expired', REFUNDED: 'Refunded',
};
const METHOD_LABEL = { upi: 'UPI', debit_card: 'Debit card', credit_card: 'Credit card', net_banking: 'Net banking', wallet: 'Wallet' };

const remainingText = (ms) => {
  const total = Math.max(0, Math.floor(ms / 1000));
  return `${String(Math.floor(total / 60)).padStart(2, '0')}:${String(total % 60).padStart(2, '0')}`;
};

export default function BookingDetails() {
  const { id } = useParams();
  const [searchParams] = useSearchParams();
  const [booking, setBooking] = useState(null);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState(false);
  const [now, setNow] = useState(() => Date.now());
  const [panel, setPanel] = useState(() => searchParams.get('panel') || null);

  const load = () => api.bookings.get(id)
    .then((b) => { setBooking(b); setError(''); })
    .catch((err) => setError(err.message));

  useEffect(() => { load(); }, [id]); // eslint-disable-line react-hooks/exhaustive-deps

  useEffect(() => {
    const timer = setInterval(() => setNow(Date.now()), 1000);
    return () => clearInterval(timer);
  }, []);

  const pending = booking?.status === 'PENDING_PAYMENT' && booking?.expires_at;
  const remaining = pending ? new Date(booking.expires_at).getTime() - now : null;
  const expired = remaining !== null && remaining <= 0;
  useEffect(() => { if (expired) load(); }, [expired]); // eslint-disable-line react-hooks/exhaustive-deps

  const release = async () => {
    if (!window.confirm('Release these seats and cancel this booking?')) return;
    setBusy(true);
    try { await api.bookings.release(id); await load(); } catch (err) { setError(err.message); } finally { setBusy(false); }
  };

  const withdrawChange = async (changeId) => {
    if (!window.confirm('Withdraw this reschedule request?')) return;
    try { await api.bookings.changeWithdraw(changeId); setNotice('Reschedule request withdrawn.'); await load(); } catch (err) { setError(err.message); }
  };

  const download = async (kind) => {
    setError('');
    try {
      await api.download(`/bookings/${id}/${kind}`, `SkyRoute-${kind === 'ticket' ? 'e-ticket' : 'receipt'}-${booking.reference}.pdf`);
    } catch (err) {
      setError(err.message);
    }
  };

  const copyLink = async () => {
    const url = booking.verification?.url;
    if (!url) return;
    try {
      await navigator.clipboard.writeText(url);
      setNotice('Verification link copied. Anyone with this link can confirm the booking exists, but cannot see contact details.');
    } catch {
      setNotice(`Copy this link: ${url}`);
    }
  };

  if (error && !booking) {
    return (
      <div className="container section">
        <div className="form-alert" role="alert">{error}</div>
        <Link className="btn btn-ghost-dark" to="/"><ArrowLeft size={16} /> Home</Link>
      </div>
    );
  }
  if (!booking) return <div className="container section" role="status">Loading booking…</div>;

  const flightNumberFor = (flightId) => booking.legs.find((l) => l.flight_id === flightId)?.flight_number || '';
  const justPaid = searchParams.get('paid') === '1' && booking.status === 'CONFIRMED';

  return (
    <>
      <section className="page-hero compact">
        <div className="container">
          <Link className="link-btn light" to="/trips"><ArrowLeft size={16} /> My trips</Link>
          <div className="details-head">
            <div>
              <span className="status-pill">{STATUS_LABEL[booking.status] || booking.status} · Demo</span>
              <h1>Booking {booking.reference}</h1>
              <p className="muted-light">Booked {dateIn(booking.created_at, 'Asia/Kolkata')} · {booking.trip_type === 'roundtrip' ? 'Round trip' : 'One way'}</p>
            </div>
            {pending && (
              <div className={`hold-timer ${expired ? 'expired' : ''}`} role="timer">
                <Clock size={18} />
                {expired ? 'Seats released' : `Seats held for ${remainingText(remaining)}`}
              </div>
            )}
          </div>
        </div>
      </section>

      <div className="container section details-layout">
        <div className="details-main">
          {justPaid && (
            <div className="paid-banner" role="status">
              <CheckCircle2 size={22} />
              <div>
                <strong>Demo payment successful</strong>
                <span> Your booking is confirmed. Download your e-ticket and receipt below. This is a simulation, not an airline ticket.</span>
              </div>
            </div>
          )}
          {error && <div className="form-alert" role="alert">{error}</div>}
          {notice && <div className="form-success" role="status">{notice}</div>}

          {booking.refund && (
            <section className="card card-body" aria-labelledby="refund-title">
              <h2 id="refund-title" className="section-subtitle">Refund · {booking.refund.reference}</h2>
              <p className="muted small">Demo workflow. No money is moved.</p>
              <div className="summary-line"><span>Amount</span><span>{moneyPrecise(booking.refund.amount)}</span></div>
              <div className="summary-line"><span>Status</span><span className={booking.refund.status === 'completed' ? 'good-text' : ''}>
                {booking.refund.status === 'completed' ? `Completed ${dateIn(booking.refund.completed_at, 'Asia/Kolkata')}` : `Processing, expected by ${timeIn(booking.refund.complete_after, 'Asia/Kolkata')}`}
              </span></div>
            </section>
          )}

          {booking.change_requests.length > 0 && (
            <section className="card card-body" aria-labelledby="changes-title">
              <h2 id="changes-title" className="section-subtitle">Reschedule requests</h2>
              <ul className="change-list">
                {booking.change_requests.map((c) => (
                  <li key={c.id}>
                    <div>
                      <strong>{c.leg === 'outbound' ? 'Outbound' : 'Return'}: {c.from} → {c.to}</strong>
                      <div className="muted small">Status {c.status} · change fee {moneyPrecise(c.change_fee)} · fare difference {moneyPrecise(c.fare_difference)}</div>
                      {c.staff_note && <div className="small">Staff note: {c.staff_note}</div>}
                    </div>
                    {c.status === 'pending' && <button className="link-btn" onClick={() => withdrawChange(c.id)}>Withdraw</button>}
                  </li>
                ))}
              </ul>
            </section>
          )}

          <section className="card card-body" aria-labelledby="timeline-title">
            <h2 id="timeline-title" className="section-subtitle">Booking timeline</h2>
            <ol className="timeline-list">
              {booking.timeline.map((e) => (
                <li key={`${e.at}-${e.title}`}>
                  <span className="tl-dot" aria-hidden="true" />
                  <div>
                    <strong>{e.title}</strong>
                    <div className="muted small">{dateIn(e.at, 'Asia/Kolkata')} · {timeIn(e.at, 'Asia/Kolkata')}{e.detail ? ` · ${e.detail}` : ''}</div>
                  </div>
                </li>
              ))}
            </ol>
          </section>

          {panel === 'cancel' && booking.status === 'CONFIRMED' && (
            <CancelPanel booking={booking} onClose={() => setPanel(null)}
              onDone={(b) => { setBooking(b); setPanel(null); setNotice('Booking cancelled. Your simulated refund is processing.'); }} />
          )}
          {panel === 'reschedule' && booking.status === 'CONFIRMED' && (
            <ReschedulePanel booking={booking} onClose={() => setPanel(null)}
              onDone={(b) => { setBooking(b); setPanel(null); setNotice('Reschedule request submitted. Staff will review it.'); }} />
          )}

          {booking.legs.map((l) => (
            <section className="card card-body" key={l.leg} aria-labelledby={`leg-${l.leg}`}>
              <h2 id={`leg-${l.leg}`} className="section-subtitle">
                {l.leg === 'outbound' ? 'Outbound' : 'Return'} · {l.flight_number} · {CABIN_LABELS[l.cabin]}
              </h2>
              <div className="timeline">
                <div className="tl-point">
                  <div className="time big">{timeIn(l.departure_local, l.origin.time_zone)}</div>
                  <div><strong>{l.origin.iata_code}</strong> · {l.origin.city}</div>
                  <div className="muted small">{dateIn(l.departure_local, l.origin.time_zone)}</div>
                </div>
                <div className="tl-mid">
                  <span className="muted small">{l.airline_name}</span>
                  <div className="journey-line" aria-hidden="true"><span /><span /></div>
                </div>
                <div className="tl-point end">
                  <div className="time big">{timeIn(l.arrival_local, l.destination.time_zone)}</div>
                  <div><strong>{l.destination.iata_code}</strong> · {l.destination.city}</div>
                  <div className="muted small">{dateIn(l.arrival_local, l.destination.time_zone)}</div>
                </div>
              </div>
              <p className="muted small">Check-in baggage {l.baggage.check_in_kg} kg · cabin baggage {l.baggage.cabin_kg} kg (demo allowances)</p>
            </section>
          ))}

          <section className="card card-body" aria-labelledby="pax-list-title">
            <h2 id="pax-list-title" className="section-subtitle">Travellers, seats, and tickets</h2>
            <table className="pax-table">
              <thead><tr><th>Name</th><th>Type</th><th>Seats</th><th>Ticket</th></tr></thead>
              <tbody>
                {booking.passengers.map((p) => (
                  <tr key={p.id}>
                    <td>
                      <strong>{p.full_name}</strong>
                      {p.passport_last4 && <div className="muted small">Passport ending {p.passport_last4}</div>}
                    </td>
                    <td className="capitalize">{p.type}</td>
                    <td>
                      {p.seats.length === 0 ? <span className="muted">No seat (infant)</span> : p.seats.map((s) => (
                        <div key={`${s.flight_id}-${s.seat_number}`}>
                          {flightNumberFor(s.flight_id)}: <strong>{s.seat_number}</strong>
                        </div>
                      ))}
                    </td>
                    <td className="small">{p.ticket_number || <span className="muted">Issued after payment</span>}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </section>
        </div>

        <aside className="details-side">
          <section className="card card-body" aria-labelledby="total-title">
            <h2 id="total-title" className="section-subtitle">Amount</h2>
            {booking.legs.map((l) => (
              <div className="summary-line" key={l.leg}>
                <span>{l.leg === 'outbound' ? 'Outbound' : 'Return'} fare ({l.fare_code})</span>
                <span>{moneyPrecise(l.leg_total)}</span>
              </div>
            ))}
            <div className="grand-total"><span>Total</span><strong>{moneyPrecise(booking.total)}</strong></div>
            <p className="muted small">Contact: {booking.contact.email} · {booking.contact.mobile}</p>
          </section>

          <section className="card card-body" aria-labelledby="pay-title">
            <h2 id="pay-title" className="section-subtitle small-title">Payment</h2>
            {booking.payment ? (
              <dl className="payment-facts">
                <dt>Status</dt><dd>Paid (demo)</dd>
                <dt>Method</dt><dd>{METHOD_LABEL[booking.payment.method]} {booking.payment.masked_instrument}</dd>
                <dt>Payment ref</dt><dd>{booking.payment.reference}</dd>
                <dt>Receipt</dt><dd>{booking.payment.receipt_number}</dd>
              </dl>
            ) : booking.status === 'PENDING_PAYMENT' ? (
              <p className="muted small">No payment yet. Pay within the hold time to confirm your seats.</p>
            ) : (
              <p className="muted small">No successful payment is recorded for this booking.</p>
            )}

            {booking.status === 'PENDING_PAYMENT' && (
              <div className="action-stack">
                <Link className="btn btn-primary btn-block" to={`/bookings/${booking.id}/pay`}>Pay now (demo)</Link>
                <button className="btn btn-ghost-dark btn-block" onClick={release} disabled={busy}>
                  {busy ? 'Releasing…' : 'Release seats and cancel'}
                </button>
              </div>
            )}

            {booking.status === 'CONFIRMED' && (
              <div className="action-stack">
                <button className="btn btn-primary btn-block" onClick={() => download('ticket')}><Download size={16} /> Download e-ticket (PDF)</button>
                <button className="btn btn-ghost-dark btn-block" onClick={() => download('receipt')} disabled={!booking.payment}>
                  <Download size={16} /> Download receipt (PDF)
                </button>
                <Link className="btn btn-ghost-dark btn-block" to={`/bookings/${booking.id}/print`}><Printer size={16} /> Print ticket</Link>
                <button className="btn btn-ghost-dark btn-block" onClick={() => setPanel('reschedule')} disabled={!booking.legs.some((l) => l.reschedule_allowed)}>
                  Request reschedule
                </button>
                <button className="btn btn-danger btn-block" onClick={() => setPanel('cancel')}>Cancel booking</button>
                {booking.verification && (
                  <button className="btn btn-ghost-dark btn-block" onClick={copyLink}><Share2 size={16} /> Copy verification link</button>
                )}
              </div>
            )}
          </section>

          {booking.cancellation_reason && <div className="form-alert" role="status">Reason: {booking.cancellation_reason}</div>}
          <section className="card card-body">
            <h2 className="section-subtitle small-title">Need help with this booking?</h2>
            <p className="muted small">Report a payment problem, a baggage issue, or a disruption. Our team replies in your account.</p>
            <Link className="btn btn-ghost-dark btn-block" to={`/support?booking=${booking.id}`}>Contact support about this booking</Link>
          </section>
        </aside>
      </div>
    </>
  );
}
