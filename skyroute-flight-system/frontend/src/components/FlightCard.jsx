import { Link } from 'react-router-dom';
import { Briefcase, Luggage, Plane } from 'lucide-react';
import { CABIN_LABELS, dateIn, durationText, money, stopsText, timeIn } from '../utils/format.js';

export function AirlineMark({ code, name }) {
  return (
    <div className="airline-mark" aria-hidden="true" title={name}>{code}</div>
  );
}

export default function FlightCard({ flight, detailParams, leg }) {
  const o = flight.origin;
  const d = flight.destination;
  const seatsLow = flight.seats_available <= 5;

  return (
    <article className="flight-card" aria-label={`${flight.flight_number} ${o.iata_code} to ${d.iata_code}`}>
      <div className="flight-card-head">
        <div className="airline-info">
          <AirlineMark code={flight.airline.code} name={flight.airline.name} />
          <div>
            <strong>{flight.airline.name}</strong>
            <span className="muted small">{flight.flight_number} · {flight.aircraft_model}</span>
          </div>
        </div>
        <div className="badges">
          <span className="badge-demo">Demo flight</span>
          <span className="status-chip">{flight.status === 'scheduled' ? 'Scheduled' : flight.status}</span>
        </div>
      </div>

      <div className="flight-card-body">
        <div className="endpoint">
          <div className="time">{timeIn(flight.departure.local, o.time_zone)}</div>
          <div className="code">{o.iata_code}</div>
          <div className="muted small">{o.city}</div>
          <div className="muted small">{dateIn(flight.departure.local, o.time_zone)}</div>
        </div>

        <div className="journey">
          <span className="muted small">{durationText(flight.duration_minutes)}</span>
          <div className="journey-line" aria-hidden="true"><span /><Plane size={16} /><span /></div>
          <span className={`small ${flight.stops ? 'stops-warn' : 'muted'}`}>{stopsText(flight.stops)}</span>
        </div>

        <div className="endpoint end">
          <div className="time">
            {timeIn(flight.arrival.local, d.time_zone)}
            {flight.arrival.day_offset > 0 && <sup className="day-offset">+{flight.arrival.day_offset}</sup>}
          </div>
          <div className="code">{d.iata_code}</div>
          <div className="muted small">{d.city}</div>
          <div className="muted small">{dateIn(flight.arrival.local, d.time_zone)}</div>
        </div>
      </div>

      <div className="flight-card-foot">
        <div className="meta-row">
          <span className="meta"><Briefcase size={14} /> {CABIN_LABELS[flight.cabin]}</span>
          <span className="meta"><Luggage size={14} /> {flight.baggage.check_in_kg} kg check-in · {flight.baggage.cabin_kg} kg cabin</span>
          <span className={`meta ${seatsLow ? 'low' : ''}`}>
            {seatsLow ? `Only ${flight.seats_available} seats left` : `${flight.seats_available} seats available`}
          </span>
        </div>
        <div className="price-cta">
          <div className="price">
            <span className="muted small">per adult, incl. taxes</span>
            <strong>{money(flight.fare.per_adult_total)}</strong>
          </div>
          <Link className="btn btn-primary" to={`/flights/${flight.id}?${new URLSearchParams({ ...detailParams, leg })}`}
            aria-label={`Select flight ${flight.flight_number}`}>
            Select flight
          </Link>
        </div>
      </div>
    </article>
  );
}
