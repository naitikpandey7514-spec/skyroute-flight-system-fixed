import { useEffect, useMemo, useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { ArrowLeft, ArrowRight, Check, CircleAlert } from 'lucide-react';
import { api } from '../services/api.js';
import SeatMap from '../components/SeatMap.jsx';
import { CABIN_LABELS, cleanParams, dateIn, durationText, money, moneyPrecise, timeIn } from '../utils/format.js';

const STEPS = [['passengers', 'Passengers'], ['seats', 'Seats'], ['review', 'Review & confirm']];
const EMPTY_PAX = {
  full_name: '', date_of_birth: '', gender: '', nationality: '', passport_number: '', passport_expiry: '',
};
const PAX_KEYS = ['adults', 'children', 'infants'];

const isInternational = (legs) => legs.some((l) => l.details.route.origin.country !== 'India' || l.details.route.destination.country !== 'India');

function uuid() {
  if (globalThis.crypto?.randomUUID) return globalThis.crypto.randomUUID();
  return Array.from(crypto.getRandomValues(new Uint8Array(16)), (b) => b.toString(16).padStart(2, '0')).join('');
}

export default function BookingFlow() {
  const [params] = useSearchParams();
  const navigate = useNavigate();

  const outId = params.get('out');
  const retId = params.get('ret');
  const cabin = params.get('cabin') || 'economy';
  const party = cleanParams(Object.fromEntries(PAX_KEYS.map((k) => [k, params.get(k) || undefined])));
  const adults = Number(party.adults || 1);
  const children = Number(party.children || 0);
  const infants = Number(party.infants || 0);
  const count = adults + children + infants;

  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState('');
  const [legs, setLegs] = useState([]); // [{ id, leg, details, map }]
  const [savedPassengers, setSavedPassengers] = useState([]);
  const [step, setStep] = useState('passengers');
  const [contact, setContact] = useState({ email: '', mobile: '' });
  const [pax, setPax] = useState(() => Array.from({ length: count }, () => ({ ...EMPTY_PAX })));
  const [paxErrors, setPaxErrors] = useState({});
  const [seatPicks, setSeatPicks] = useState({}); // { [flightId]: { [paxIndex]: seatNumber } }
  const [activePax, setActivePax] = useState(0);
  const [activeLegIdx, setActiveLegIdx] = useState(0);
  const [quote, setQuote] = useState(null);
  const [terms, setTerms] = useState(false);
  const [notice, setNotice] = useState(null);
  const [busy, setBusy] = useState(false);
  const idempotencyKey = useMemo(() => uuid(), []);

  const partyKey = JSON.stringify(party);
  const loadFlights = () => {
    const ids = [{ leg: 'outbound', id: outId }, retId ? { leg: 'return', id: retId } : null].filter((x) => x && x.id);
    if (ids.length === 0) return Promise.resolve();
    return Promise.all(ids.map(async ({ leg, id }) => {
      const [details, map] = await Promise.all([
        api.flights.get(id, { cabin, ...party }),
        api.flights.seats(id, { cabin }),
      ]);
      return { id: Number(id), leg, details, map };
    })).then(setLegs);
  };

  useEffect(() => {
    if (!outId) return;
    setLoading(true);
    setLoadError('');
    Promise.all([
      loadFlights(),
      api.profile.get().then((p) => setContact({ email: p.user.email || '', mobile: p.user.mobile || '' })).catch(() => {}),
      api.profile.passengers().then(setSavedPassengers).catch(() => {}),
    ])
      .catch((err) => setLoadError(err.message))
      .finally(() => setLoading(false));
  }, [outId, retId, cabin, partyKey]); // eslint-disable-line react-hooks/exhaustive-deps

  if (!outId) {
    return (
      <div className="container section">
        <div className="card card-body">
          <h1 className="section-title">Choose a flight first</h1>
          <p className="muted">Search for flights and select one to start a booking.</p>
          <Link className="btn btn-primary" to="/">Search flights</Link>
        </div>
      </div>
    );
  }
  if (loading) return <div className="container section" role="status">Loading your booking…</div>;
  if (loadError) return <div className="container section"><div className="form-alert" role="alert">{loadError}</div></div>;

  const international = isInternational(legs);
  const currentStepIndex = STEPS.findIndex(([k]) => k === step);

  // ---- Step 1: passengers ----
  const updatePax = (i, patch) => setPax((list) => list.map((p, idx) => (idx === i ? { ...p, ...patch } : p)));

  const applySaved = (i, savedId) => {
    const saved = savedPassengers.find((s) => String(s.id) === String(savedId));
    if (!saved) return;
    updatePax(i, { full_name: saved.full_name, date_of_birth: saved.date_of_birth, gender: saved.gender || '', nationality: saved.nationality || '' });
  };

  const validatePassengers = () => {
    const errs = {};
    pax.forEach((p, i) => {
      if (p.full_name.trim().length < 2) errs[`${i}.full_name`] = 'Enter the full name as on the travel ID.';
      if (!p.date_of_birth) errs[`${i}.date_of_birth`] = 'Enter the date of birth.';
      if (international) {
        if (!/^[A-Za-z0-9 ]{6,12}$/.test(p.passport_number.trim())) errs[`${i}.passport_number`] = 'Enter a valid passport number.';
        if (!p.passport_expiry) errs[`${i}.passport_expiry`] = 'Enter the passport expiry date.';
      }
    });
    if (!contact.email) errs.email = 'Enter a contact email.';
    if (!/^\+?[0-9 -]{10,20}$/.test(contact.mobile)) errs.mobile = 'Enter a valid mobile number.';
    setPaxErrors(errs);
    return Object.keys(errs).length === 0;
  };

  const goToSeats = () => {
    if (!validatePassengers()) return;
    setNotice(null);
    setStep('seats');
  };

  // ---- Step 2: seats ----
  const activeLeg = legs[activeLegIdx];
  const picks = (flightId) => seatPicks[flightId] || {};
  const paxLabel = (i) => {
    const t = i < adults ? 'Adult' : i < adults + children ? 'Child' : 'Infant';
    return `${pax[i]?.full_name?.split(' ')[0] || `Passenger ${i + 1}`} (${t})`;
  };
  const seatablePax = pax.map((_, i) => i).filter((i) => i < adults + children);

  const pickSeat = (flightId, seat) => {
    setSeatPicks((all) => {
      const current = { ...(all[flightId] || {}) };
      // Clicking the seat you already hold releases it.
      const holder = Object.keys(current).find((k) => current[k] === seat.seat_number);
      if (holder !== undefined && Number(holder) === activePax) {
        delete current[holder];
      } else {
        if (holder !== undefined) delete current[holder];
        current[activePax] = seat.seat_number;
      }
      return { ...all, [flightId]: current };
    });
    // Move to the next passenger who still needs a seat on this leg.
    const next = seatablePax.find((i) => i > activePax && picks(flightId)[i] === undefined);
    if (next !== undefined) setActivePax(next);
  };

  const allSeatsChosen = legs.every((l) => seatablePax.every((i) => picks(l.id)[i] !== undefined));

  const reloadSeatMaps = () => loadFlights();

  // ---- Step 3: review ----
  const payload = () => ({
    legs: legs.map((l) => ({ flight_id: l.id, cabin, leg: l.leg })),
    contact: { email: contact.email.trim(), mobile: contact.mobile.trim() },
    passengers: pax.map((p) => cleanParams({
      full_name: p.full_name.trim(),
      date_of_birth: p.date_of_birth,
      gender: p.gender || null,
      nationality: p.nationality.trim() || null,
      passport_number: international ? p.passport_number.trim() : undefined,
      passport_expiry: international ? p.passport_expiry : undefined,
    })),
    seats: legs.flatMap((l) => Object.entries(picks(l.id)).map(([idx, seat]) => ({
      flight_id: l.id, passenger_index: Number(idx), seat_number: seat,
    }))),
  });

  const loadQuote = async () => {
    setBusy(true);
    setNotice(null);
    try {
      setQuote(await api.bookings.quote(payload()));
      setStep('review');
    } catch (err) {
      handleBookingError(err);
    } finally {
      setBusy(false);
    }
  };

  const handleBookingError = (err) => {
    if (err.code === 'seat_unavailable') {
      setNotice({ kind: 'err', text: `${err.message} The seat map has been refreshed.` });
      setStep('seats');
      setSeatPicks({});
      reloadSeatMaps();
      return;
    }
    if (err.code === 'price_changed') {
      setNotice({ kind: 'err', text: `${err.message} New total: ${money(err.details.new_total)}.` });
      setQuote(null);
      return;
    }
    const fieldMessages = Object.values(err.fields || {});
    setNotice({ kind: 'err', text: [err.message, ...fieldMessages].join(' ') });
    if (err.fields && Object.keys(err.fields).some((k) => k.startsWith('passengers'))) setStep('passengers');
  };

  const confirm = async () => {
    setBusy(true);
    setNotice(null);
    try {
      const body = { ...payload(), expected_total: quote.total };
      const result = await api.bookings.create(body, idempotencyKey);
      navigate(`/bookings/${result.id}`, { replace: true });
    } catch (err) {
      handleBookingError(err);
    } finally {
      setBusy(false);
    }
  };

  return (
    <>
      <section className="page-hero compact">
        <div className="container">
          <Link className="link-btn light" to="/search"><ArrowLeft size={16} /> Back to flights</Link>
          <h1>Complete your booking</h1>
          <p className="muted-light">{CABIN_LABELS[cabin]} · {count} traveller{count > 1 ? 's' : ''} · Demo booking, no payment is taken in this phase</p>
        </div>
      </section>

      <div className="container section booking-layout">
        <div className="booking-main">
          <ol className="steps" aria-label="Booking steps">
            {STEPS.map(([key, label], i) => (
              <li key={key} className={`${i < currentStepIndex ? 'done' : ''} ${i === currentStepIndex ? 'current' : ''}`}
                aria-current={i === currentStepIndex ? 'step' : undefined}>
                <span className="step-dot">{i < currentStepIndex ? <Check size={14} /> : i + 1}</span>
                {label}
              </li>
            ))}
          </ol>

          {notice && <div className={notice.kind === 'err' ? 'form-alert' : 'form-success'} role="alert">{notice.text}</div>}

          {step === 'passengers' && (
            <section className="card card-body" aria-labelledby="pax-title">
              <h2 id="pax-title" className="section-subtitle">Passenger details</h2>
              <p className="muted small">
                Traveller type (adult, child, or infant) is set from the date of birth on the outbound travel date.
                {international && ' This is an international itinerary, so passport details are required.'}
              </p>

              <fieldset className="contact-fields">
                <legend>Contact</legend>
                <div className="form-grid">
                  <Field label="Email for booking updates" id="c-email" value={contact.email}
                    onChange={(v) => setContact({ ...contact, email: v })} error={paxErrors.email} type="email" />
                  <Field label="Mobile number" id="c-mobile" value={contact.mobile}
                    onChange={(v) => setContact({ ...contact, mobile: v })} error={paxErrors.mobile} type="tel" />
                </div>
              </fieldset>

              {pax.map((p, i) => (
                <fieldset className="pax-block" key={i}>
                  <legend>Passenger {i + 1} · {i < adults ? 'Adult' : i < adults + children ? 'Child' : 'Infant'}</legend>
                  {savedPassengers.length > 0 && (
                    <div className="saved-pick">
                      <label htmlFor={`saved-${i}`} className="small">Use a saved passenger</label>
                      <select id={`saved-${i}`} defaultValue="" onChange={(e) => applySaved(i, e.target.value)}>
                        <option value="">Choose…</option>
                        {savedPassengers.map((s) => <option key={s.id} value={s.id}>{s.full_name}</option>)}
                      </select>
                    </div>
                  )}
                  <div className="form-grid">
                    <Field label="Full name (as on travel ID)" id={`p${i}-name`} value={p.full_name}
                      onChange={(v) => updatePax(i, { full_name: v })} error={paxErrors[`${i}.full_name`]} />
                    <Field label="Date of birth" id={`p${i}-dob`} type="date" value={p.date_of_birth}
                      onChange={(v) => updatePax(i, { date_of_birth: v })} error={paxErrors[`${i}.date_of_birth`]} />
                    <div className="field stacked">
                      <label htmlFor={`p${i}-gender`}>Gender (optional)</label>
                      <select id={`p${i}-gender`} value={p.gender} onChange={(e) => updatePax(i, { gender: e.target.value })}>
                        <option value="">Prefer not to say</option>
                        <option value="female">Female</option>
                        <option value="male">Male</option>
                        <option value="other">Other</option>
                      </select>
                    </div>
                    <Field label="Nationality (optional)" id={`p${i}-nat`} value={p.nationality}
                      onChange={(v) => updatePax(i, { nationality: v })} />
                    {international && (
                      <>
                        <Field label="Passport number" id={`p${i}-passport`} value={p.passport_number}
                          onChange={(v) => updatePax(i, { passport_number: v })} error={paxErrors[`${i}.passport_number`]} />
                        <Field label="Passport expiry" id={`p${i}-expiry`} type="date" value={p.passport_expiry}
                          onChange={(v) => updatePax(i, { passport_expiry: v })} error={paxErrors[`${i}.passport_expiry`]} />
                      </>
                    )}
                  </div>
                  {international && <p className="muted small">Only the last four characters of the passport number are stored.</p>}
                </fieldset>
              ))}

              <div className="step-actions">
                <span />
                <button className="btn btn-primary" onClick={goToSeats}>Continue to seats <ArrowRight size={16} /></button>
              </div>
            </section>
          )}

          {step === 'seats' && activeLeg && (
            <section className="card card-body" aria-labelledby="seat-title">
              <h2 id="seat-title" className="section-subtitle">Choose seats</h2>
              {legs.length > 1 && (
                <div className="leg-tabs" role="tablist">
                  {legs.map((l, i) => (
                    <button key={l.id} role="tab" aria-selected={i === activeLegIdx}
                      className={i === activeLegIdx ? 'active' : ''} onClick={() => { setActiveLegIdx(i); setActivePax(seatablePax[0] ?? 0); }}>
                      {l.leg === 'outbound' ? 'Outbound' : 'Return'} · {l.details.route.origin.iata_code} → {l.details.route.destination.iata_code}
                    </button>
                  ))}
                </div>
              )}
              <p className="muted small">Select a passenger, then pick a seat for them on this flight. Infants do not take a seat.</p>

              <div className="pax-chips" role="group" aria-label="Passengers">
                {seatablePax.map((i) => {
                  const seat = picks(activeLeg.id)[i];
                  return (
                    <button key={i} className={`pax-chip ${activePax === i ? 'active' : ''}`} aria-pressed={activePax === i}
                      onClick={() => setActivePax(i)}>
                      {paxLabel(i)} · <strong>{seat || 'no seat'}</strong>
                    </button>
                  );
                })}
              </div>

              <SeatMap
                map={activeLeg.map}
                assignments={picks(activeLeg.id)}
                activeLabel={paxLabel(activePax)}
                onPick={(seat) => pickSeat(activeLeg.id, seat)}
              />
              <p className="muted small">
                {activeLeg.map.counts.available} of {activeLeg.map.counts.total} seats available.
                Seats are held for {activeLeg.map.hold_minutes} minutes once you continue to review.
              </p>

              <div className="step-actions">
                <button className="btn btn-ghost-dark" onClick={() => setStep('passengers')}><ArrowLeft size={16} /> Back</button>
                <button className="btn btn-primary" disabled={!allSeatsChosen || busy} onClick={loadQuote}>
                  {busy ? 'Checking…' : 'Review booking'} <ArrowRight size={16} />
                </button>
              </div>
              {!allSeatsChosen && <p className="muted small">Choose a seat for every adult and child on every flight to continue.</p>}
            </section>
          )}

          {step === 'review' && quote && (
            <section className="card card-body" aria-labelledby="review-title">
              <h2 id="review-title" className="section-subtitle">Review and confirm</h2>
              <p className="muted small">Prices below were calculated by the server just now. The booking is rejected if the total changes before you confirm.</p>

              {quote.legs.map((l) => (
                <div className="review-leg" key={l.leg}>
                  <h3 className="small-title">{l.leg === 'outbound' ? 'Outbound' : 'Return'} · {l.flight_number} · {CABIN_LABELS[l.cabin]}</h3>
                  <p className="muted small">{l.origin.city} ({l.origin.iata_code}) → {l.destination.city} ({l.destination.iata_code})</p>
                  <table className="breakdown">
                    <tbody>
                      {l.breakdown.lines.map((line) => (
                        <tr key={line.label}><td>{line.label} × {line.quantity}</td><td className="num">{moneyPrecise(line.line_total)}</td></tr>
                      ))}
                      <tr className="sub"><td>Seat charges</td><td className="num">{moneyPrecise(l.seat_charges)}</td></tr>
                      <tr className="total"><td>{l.leg === 'outbound' ? 'Outbound' : 'Return'} total</td><td className="num">{moneyPrecise(l.leg_total)}</td></tr>
                    </tbody>
                  </table>
                </div>
              ))}

              <h3 className="small-title">Travellers and seats</h3>
              <ul className="review-pax">
                {quote.passengers.map((p) => (
                  <li key={p.sequence}>
                    <strong>{p.full_name}</strong> <span className="muted small">· {p.type}</span>
                    <span className="muted small"> · seats: {quote.seats
                      .filter((s) => s.passenger_sequence === p.sequence)
                      .map((s) => `${s.seat_number} (${quote.legs.find((l) => l.flight_id === s.flight_id)?.flight_number})`)
                      .join(', ') || 'none (infant)'}</span>
                  </li>
                ))}
              </ul>

              <div className="grand-total">
                <span>Total payable (demo)</span>
                <strong>{moneyPrecise(quote.total)}</strong>
              </div>

              <label className="checkbox">
                <input type="checkbox" checked={terms} onChange={(e) => setTerms(e.target.checked)} />
                <span>I confirm the passenger details are correct and accept the fare rules shown on the flight page.</span>
              </label>
              <div className="form-alert demo-warning" role="note">
                <CircleAlert size={16} /> Simulated booking. Confirming reserves seats for {quote.hold_minutes} minutes
                as a PENDING_PAYMENT booking. Payment is added in Phase 6, and no real money is taken.
              </div>

              <div className="step-actions">
                <button className="btn btn-ghost-dark" onClick={() => setStep('seats')}><ArrowLeft size={16} /> Change seats</button>
                <button className="btn btn-primary" disabled={!terms || busy} onClick={confirm}>
                  {busy ? 'Reserving seats…' : 'Confirm booking'}
                </button>
              </div>
            </section>
          )}
        </div>

        <aside className="booking-side card card-body" aria-label="Trip summary">
          <h2 className="section-subtitle small-title">Your trip</h2>
          {legs.map((l) => (
            <div className="summary-leg" key={l.id}>
              <span className="muted small">{l.leg === 'outbound' ? 'Outbound' : 'Return'} · {dateIn(l.details.schedule.departure_local, l.details.route.origin.time_zone)}</span>
              <strong>{l.details.route.origin.iata_code} → {l.details.route.destination.iata_code}</strong>
              <span className="muted small">
                {timeIn(l.details.schedule.departure_local, l.details.route.origin.time_zone)} – {timeIn(l.details.schedule.arrival_local, l.details.route.destination.time_zone)}
                {' · '}{durationText(l.details.schedule.duration_minutes)}
              </span>
            </div>
          ))}
          <p className="muted small">Prices are shown for review once you reach the review step.</p>
        </aside>
      </div>
    </>
  );
}

function Field({ label, id, value, onChange, error, type = 'text' }) {
  return (
    <div className={`field stacked ${error ? 'has-error' : ''}`}>
      <label htmlFor={id}>{label}</label>
      <input id={id} type={type} value={value} onChange={(e) => onChange(e.target.value)} aria-invalid={Boolean(error)} />
      {error && <div className="field-error">{error}</div>}
    </div>
  );
}
