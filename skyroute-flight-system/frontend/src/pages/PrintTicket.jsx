import { useEffect, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { Printer } from 'lucide-react';
import { api } from '../services/api.js';
import { CABIN_LABELS, dateIn, timeIn } from '../utils/format.js';

// Printable HTML version of the e-ticket. The PDF download is the authoritative document.
export default function PrintTicket() {
  const { id } = useParams();
  const [booking, setBooking] = useState(null);
  const [error, setError] = useState('');

  useEffect(() => {
    api.bookings.get(id).then(setBooking).catch((err) => setError(err.message));
  }, [id]);

  if (error) return <div className="container section"><div className="form-alert" role="alert">{error}</div></div>;
  if (!booking) return <div className="container section" role="status">Preparing ticket…</div>;
  if (booking.status !== 'CONFIRMED') {
    return (
      <div className="container section">
        <div className="card card-body"><p>Tickets are available once payment is confirmed.</p>
          <Link className="btn btn-primary" to={`/bookings/${booking.id}`}>Back to booking</Link></div>
      </div>
    );
  }

  return (
    <div className="print-page container section">
      <div className="no-print print-actions">
        <Link className="btn btn-ghost-dark" to={`/bookings/${booking.id}`}>Back to booking</Link>
        <button className="btn btn-primary" onClick={() => window.print()}><Printer size={16} /> Print</button>
      </div>

      <article className="ticket-sheet">
        <header className="ticket-head">
          <div><strong className="ticket-brand">SkyRoute</strong><span>Electronic ticket and itinerary</span></div>
          <div className="ticket-ref"><span>Booking reference</span><strong>{booking.reference}</strong></div>
        </header>
        <div className="ticket-banner">DEMO — NOT VALID FOR AIR TRAVEL</div>

        {booking.legs.map((l) => (
          <section className="ticket-leg" key={l.leg}>
            <h3>{l.leg === 'outbound' ? 'Outbound' : 'Return'} · {l.flight_number} · {CABIN_LABELS[l.cabin]} · {l.airline_name}</h3>
            <div className="ticket-route">
              <div><span>{l.origin.iata_code}</span><small>{l.origin.city}</small><b>{timeIn(l.departure_local, l.origin.time_zone)} · {dateIn(l.departure_local, l.origin.time_zone)}</b></div>
              <div className="arrow">→</div>
              <div><span>{l.destination.iata_code}</span><small>{l.destination.city}</small><b>{timeIn(l.arrival_local, l.destination.time_zone)} · {dateIn(l.arrival_local, l.destination.time_zone)}</b></div>
            </div>
            <p className="small">Check-in {l.baggage.check_in_kg} kg · cabin {l.baggage.cabin_kg} kg (demo allowances)</p>
          </section>
        ))}

        <section>
          <h3>Travellers</h3>
          <table className="ticket-table">
            <thead><tr><th>Name</th><th>Ticket</th><th>Seats</th></tr></thead>
            <tbody>
              {booking.passengers.map((p) => (
                <tr key={p.id}>
                  <td>{p.full_name} <small>({p.type})</small></td>
                  <td>{p.ticket_number}</td>
                  <td>{p.seats.map((s) => `${s.seat_number}`).join(', ') || 'Infant'}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </section>

        {booking.verification && (
          <footer className="ticket-foot">
            <div>Verify: <small>{booking.verification.url}</small></div>
            <div>Verification code: <strong>{booking.verification.code}</strong></div>
            <p className="small">Simulated record for academic demonstration. Not issued by any airline.</p>
          </footer>
        )}
      </article>
    </div>
  );
}
