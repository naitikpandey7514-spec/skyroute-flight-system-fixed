import { useEffect, useState } from 'react';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { ArrowLeft, Briefcase, Luggage, Plane } from 'lucide-react';
import { api } from '../services/api.js';
import { CABIN_LABELS, cleanParams, dateIn, durationText, money, moneyPrecise, stopsText, timeIn } from '../utils/format.js';

const PARTY_KEYS = ['adults', 'children', 'infants'];

export default function FlightDetails() {
  const { id } = useParams();
  const navigate = useNavigate();
  const [params, setParams] = useSearchParams();
  const [state, setState] = useState({ loading: true, error: '', data: null });

  const cabin = params.get('cabin') || 'economy';
  const leg = params.get('leg') || 'outbound';
  const party = cleanParams(Object.fromEntries(PARTY_KEYS.map((k) => [k, params.get(k) || undefined])));
  const partyKey = JSON.stringify(party);

  useEffect(() => {
    let cancelled = false;
    setState((s) => ({ ...s, loading: true, error: '' }));
    api.flights.get(id, { cabin, ...party })
      .then((data) => { if (!cancelled) setState({ loading: false, error: '', data }); })
      .catch((err) => { if (!cancelled) setState({ loading: false, error: err.message, data: null }); });
    return () => { cancelled = true; };
  }, [id, cabin, partyKey]); // eslint-disable-line react-hooks/exhaustive-deps

  const selectCabin = (value) => {
    const next = new URLSearchParams(params);
    next.set('cabin', value);
    setParams(next);
  };

  const goBack = () => {
    if (window.history.length > 1) navigate(-1);
    else navigate('/');
  };

  if (state.loading) return <div className="container section" role="status">Loading flight details…</div>;
  if (state.error) {
    return (
      <div className="container section">
        <div className="form-alert" role="alert">{state.error}</div>
        <button className="btn btn-ghost-dark" onClick={goBack}><ArrowLeft size={16} /> Back to results</button>
      </div>
    );
  }

  const { data: f } = state;
  const selected = f.cabins.find((c) => c.cabin_class === cabin);
  // Routes the traveller to the next step. Round trips go to return results first; the booking page gets both legs.
  const continueBooking = () => {
    const trip = params.get('trip');
    const ret = params.get('return');
    const out = params.get('out');
    const from = params.get('from');
    const to = params.get('to');
    if (leg !== 'return' && trip === 'roundtrip' && ret && !out) {
      const next = new URLSearchParams(cleanParams({
        from: to, to: from, depart: ret, trip: 'oneway', out: f.id, cabin, ...party,
      }));
      navigate(`/search?${next}`);
      return;
    }
    const next = new URLSearchParams(cleanParams({
      out: leg === 'return' ? out : f.id,
      ret: leg === 'return' ? f.id : undefined,
      cabin,
      ...party,
    }));
    navigate(`/book?${next}`);
  };

  return (
    <>
      <section className="page-hero compact">
        <div className="container">
          <button className="link-btn light" onClick={goBack}><ArrowLeft size={16} /> Back to results</button>
          <div className="details-head">
            <div>
              <span className="status-pill">{leg === 'return' ? 'Return flight' : 'Outbound flight'} · Demo</span>
              <h1>{f.route.origin.city} ({f.route.origin.iata_code}) → {f.route.destination.city} ({f.route.destination.iata_code})</h1>
              <p className="muted-light">
                {f.airline.name} · {f.flight_number} · {f.aircraft.manufacturer} {f.aircraft.model}
              </p>
            </div>
          </div>
        </div>
      </section>

      <div className="container section details-layout">
        <div className="details-main">
          <section className="card card-body" aria-labelledby="journey-title">
            <h2 id="journey-title" className="section-subtitle">Journey</h2>
            <div className="timeline">
              <div className="tl-point">
                <div className="time big">{timeIn(f.schedule.departure_local, f.route.origin.time_zone)}</div>
                <div><strong>{f.route.origin.iata_code}</strong> · {f.route.origin.name}</div>
                <div className="muted small">{dateIn(f.schedule.departure_local, f.route.origin.time_zone)} · {f.route.origin.time_zone}</div>
              </div>
              <div className="tl-mid">
                <span className="muted small">{durationText(f.schedule.duration_minutes)} · {stopsText(f.schedule.stops)}</span>
                <div className="journey-line" aria-hidden="true"><span /><Plane size={16} /><span /></div>
                <span className="muted small">≈ {f.route.distance_km.toLocaleString('en-IN')} km (straight-line)</span>
              </div>
              <div className="tl-point end">
                <div className="time big">{timeIn(f.schedule.arrival_local, f.route.destination.time_zone)}</div>
                <div><strong>{f.route.destination.iata_code}</strong> · {f.route.destination.name}</div>
                <div className="muted small">{dateIn(f.schedule.arrival_local, f.route.destination.time_zone)} · {f.route.destination.time_zone}</div>
              </div>
            </div>
            <p className="notice-box">{f.notice}</p>
          </section>

          <section aria-labelledby="cabin-title" className="section-block">
            <h2 id="cabin-title" className="section-subtitle">Choose a cabin</h2>
            <div className="cabin-grid" role="radiogroup" aria-label="Cabin class">
              {f.cabins.map((c) => (
                <button key={c.cabin_class} role="radio" aria-checked={c.cabin_class === cabin}
                  className={`cabin-card ${c.cabin_class === cabin ? 'selected' : ''}`}
                  onClick={() => selectCabin(c.cabin_class)}>
                  <strong>{CABIN_LABELS[c.cabin_class]}</strong>
                  <span className="cabin-price">{money(c.fare.per_adult_total)}</span>
                  <span className="muted small">per adult, incl. taxes</span>
                  <span className={`small ${c.seats_available <= 5 ? 'low' : 'muted'}`}>{c.seats_available} seats left</span>
                </button>
              ))}
            </div>
          </section>

          {selected && (
            <section className="card card-body section-block" aria-labelledby="rules-title">
              <h2 id="rules-title" className="section-subtitle">Fare rules · {selected.name}</h2>
              <ul className="rules-list">
                <li><Briefcase size={16} /> <span>{selected.rules.refundable ? 'Refundable less cancellation fee' : 'Non-refundable'}: {selected.rules.cancellation_fee_percent}% cancellation fee (demo rule).</span></li>
                <li><Plane size={16} /> <span>{selected.rules.reschedule_allowed
                  ? `Rescheduling allowed with a ${selected.rules.reschedule_fee_percent}% fee of the fare, subject to seat availability.`
                  : 'Rescheduling is not allowed for this fare.'}</span></li>
                <li><Luggage size={16} /> <span>Check-in baggage {selected.baggage.check_in_kg} kg; cabin baggage {selected.baggage.cabin_kg} kg (demo allowances).</span></li>
              </ul>
              {selected.features.length > 0 && (
                <>
                  <h3 className="small-title">Cabin features</h3>
                  <ul className="features">{selected.features.map((x) => <li key={x}>{x}</li>)}</ul>
                </>
              )}
              <p className="muted small">Refund processing and rescheduling requests are handled in a later phase.</p>
            </section>
          )}
        </div>

        <aside className="details-side">
          <section className="card card-body fare-card" aria-labelledby="fare-title">
            <h2 id="fare-title" className="section-subtitle">Fare breakdown</h2>
            <p className="muted small">{CABIN_LABELS[cabin]} · {f.passengers.adults} adult{f.passengers.adults > 1 ? 's' : ''}
              {f.passengers.children > 0 && `, ${f.passengers.children} child`}
              {f.passengers.infants > 0 && `, ${f.passengers.infants} infant`}</p>
            <table className="breakdown">
              <tbody>
                {f.fare_breakdown.lines.map((line) => (
                  <tr key={line.label}>
                    <td>{line.label} × {line.quantity}</td>
                    <td className="num">{moneyPrecise(line.line_total)}</td>
                  </tr>
                ))}
                <tr className="sub"><td>Base fare</td><td className="num">{moneyPrecise(f.fare_breakdown.base_total)}</td></tr>
                <tr className="sub"><td>Taxes and fees</td><td className="num">{moneyPrecise(f.fare_breakdown.taxes_total)}</td></tr>
                <tr className="total"><td>Total</td><td className="num">{moneyPrecise(f.fare_breakdown.total)}</td></tr>
              </tbody>
            </table>
            <p className="muted small">Calculated by SkyRoute's server. Seat selection fees are added in the booking steps.</p>

            <button className="btn btn-primary btn-block" onClick={continueBooking}>
              {leg === 'return' || params.get('trip') !== 'roundtrip' || params.get('out')
                ? 'Continue to passenger details'
                : 'Choose return flight'}
            </button>
            <p className="muted small center">Seats are held for 15 minutes once you confirm the booking.</p>
          </section>

          <section className="card card-body" aria-labelledby="other-title">
            <h2 id="other-title" className="section-subtitle small-title">Other cabins on this flight</h2>
            <ul className="other-cabins">
              {f.cabins.filter((c) => c.cabin_class !== cabin).map((c) => (
                <li key={c.cabin_class}>
                  <button className="link-btn" onClick={() => selectCabin(c.cabin_class)}>
                    {CABIN_LABELS[c.cabin_class]} · {money(c.fare.per_adult_total)}
                  </button>
                </li>
              ))}
            </ul>
          </section>
        </aside>
      </div>
    </>
  );
}
