import { useEffect, useState } from 'react';
import { useNavigate, useLocation } from 'react-router-dom';
import { ArrowLeftRight, Calendar, Minus, Plus, Search, Users } from 'lucide-react';
import AirportField from './AirportField.jsx';
import { api } from '../services/api.js';
import { FALLBACK_AIRPORTS } from '../data/airports.js';

const MAX_PASSENGERS = 9;
const CABINS = [
  { value: 'economy', label: 'Economy' },
  { value: 'premium_economy', label: 'Premium Economy' },
  { value: 'business', label: 'Business' },
  { value: 'first', label: 'First Class' },
];

const todayIso = () => {
  const d = new Date();
  d.setMinutes(d.getMinutes() - d.getTimezoneOffset());
  return d.toISOString().slice(0, 10);
};
const addDays = (iso, n) => {
  const d = new Date(`${iso}T00:00:00`);
  d.setDate(d.getDate() + n);
  return d.toISOString().slice(0, 10);
};

// Pure validation so it can be unit-tested later.
export function validateSearch(s) {
  const errors = {};
  const today = todayIso();
  if (!s.from) errors.from = 'Select a departure airport.';
  if (!s.to) errors.to = 'Select a destination airport.';
  if (s.from && s.to && s.from === s.to) errors.to = 'Destination must be different from origin.';
  if (!s.depart) errors.depart = 'Select a departure date.';
  else if (s.depart < today) errors.depart = 'Departure date cannot be in the past.';
  if (s.tripType === 'roundtrip') {
    if (!s.ret) errors.ret = 'Select a return date.';
    else if (s.depart && s.ret < s.depart) errors.ret = 'Return date must be on or after departure.';
  }
  if (s.adults < 1) errors.adults = 'At least one adult is required.';
  if (s.infants > s.adults) errors.infants = 'Each infant must be accompanied by an adult.';
  const total = s.adults + s.children + s.infants;
  if (total > MAX_PASSENGERS) errors.passengers = `Maximum ${MAX_PASSENGERS} passengers per booking.`;
  return errors;
}

export default function FlightSearchPanel() {
  const navigate = useNavigate();
  const location = useLocation();
  const [airports, setAirports] = useState(FALLBACK_AIRPORTS);
  const [source, setSource] = useState('fallback');
  const [tripType, setTripType] = useState('roundtrip');
  const [form, setForm] = useState(() => ({
    from: 'DEL', to: 'BOM', depart: addDays(todayIso(), 7), ret: addDays(todayIso(), 14),
    adults: 1, children: 0, infants: 0, cabin: 'economy',
  }));
  const [errors, setErrors] = useState({});
  const [showPax, setShowPax] = useState(false);
  const [formError, setFormError] = useState('');

  // Pre-fill from links such as /?to=DXB or /?from=DEL&to=BOM (used by destination and route shortcuts).
  useEffect(() => {
    const p = new URLSearchParams(location.search);
    const patch = {};
    const isCode = (v) => /^[A-Z]{3}$/.test(v || '');
    if (isCode(p.get('from'))) patch.from = p.get('from');
    if (isCode(p.get('to'))) patch.to = p.get('to');
    if (Object.keys(patch).length) {
      setForm((f) => ({ ...f, ...patch }));
      setErrors({});
    }
  }, [location.search]);

  useEffect(() => {
    api.searchAirports('')
      .then((list) => { if (Array.isArray(list) && list.length) { setAirports(list); setSource('api'); } })
      .catch(() => { /* API offline: keep the fallback dataset */ });
  }, []);

  const update = (patch) => setForm((f) => ({ ...f, ...patch }));
  const fullForm = { ...form, tripType };

  const swap = () => update({ from: form.to, to: form.from });

  const counter = (key, min, label) => (
    <div className="counter" key={key}>
      <span style={{ minWidth: 120 }}>{label}</span>
      <button type="button" aria-label={`Decrease ${label}`} disabled={form[key] <= min}
        onClick={() => update({ [key]: form[key] - 1 })}><Minus size={14} /></button>
      <strong aria-live="polite" style={{ minWidth: 18, textAlign: 'center' }}>{form[key]}</strong>
      <button type="button" aria-label={`Increase ${label}`}
        disabled={form.adults + form.children + form.infants >= MAX_PASSENGERS}
        onClick={() => update({ [key]: form[key] + 1 })}><Plus size={14} /></button>
    </div>
  );

  const submit = (e) => {
    e.preventDefault();
    const found = validateSearch(fullForm);
    setErrors(found);
    setFormError(Object.keys(found).length ? 'Please correct the highlighted fields.' : '');
    if (Object.keys(found).length) return;
    const params = new URLSearchParams({
      trip: tripType, from: form.from, to: form.to, depart: form.depart,
      adults: String(form.adults), children: String(form.children), infants: String(form.infants),
      cabin: form.cabin,
    });
    if (tripType === 'roundtrip') params.set('return', form.ret);
    navigate(`/search?${params.toString()}`);
  };

  const paxLabel = `${form.adults + form.children + form.infants} Traveller${form.adults + form.children + form.infants > 1 ? 's' : ''} · ${CABINS.find((c) => c.value === form.cabin)?.label}`;

  return (
    <form className="search-panel" onSubmit={submit} noValidate aria-label="Flight search">
      <div className="tabs" role="tablist">
        <button type="button" role="tab" className="tab" aria-selected="true">✈ Flights</button>
        <button type="button" role="tab" className="tab" aria-selected="false" disabled title="Coming in a later phase">Hotels (later)</button>
        <button type="button" role="tab" className="tab" aria-selected="false" disabled title="Coming in a later phase">Car Rental (later)</button>
        <div className="trip-type" role="group" aria-label="Trip type">
          <button type="button" aria-pressed={tripType === 'oneway'} onClick={() => setTripType('oneway')}>One-way</button>
          <button type="button" aria-pressed={tripType === 'roundtrip'} onClick={() => setTripType('roundtrip')}>Round trip</button>
        </div>
      </div>

      <div className="search-grid">
        <AirportField id="from" label="From" valueCode={form.from} airports={airports}
          error={errors.from} placeholder="City or airport" onSelect={(code) => update({ from: code })} />
        <button type="button" className="swap-btn" aria-label="Swap origin and destination" onClick={swap}>
          <ArrowLeftRight size={18} />
        </button>
        <AirportField id="to" label="To" valueCode={form.to} airports={airports}
          error={errors.to} placeholder="City or airport" onSelect={(code) => update({ to: code })} />

        <div className={`field ${errors.depart ? 'has-error' : ''}`}>
          <label htmlFor="depart">Departure</label>
          <input id="depart" type="date" min={todayIso()} value={form.depart}
            aria-invalid={Boolean(errors.depart)} onChange={(e) => update({ depart: e.target.value })} />
          {errors.depart && <div className="field-error">{errors.depart}</div>}
        </div>

        <div className={`field ${errors.ret ? 'has-error' : ''}`} style={{ opacity: tripType === 'oneway' ? 0.5 : 1 }}>
          <label htmlFor="return">Return</label>
          <input id="return" type="date" min={form.depart || todayIso()} value={tripType === 'roundtrip' ? form.ret : ''}
            disabled={tripType === 'oneway'} aria-invalid={Boolean(errors.ret)}
            onChange={(e) => update({ ret: e.target.value })} />
          {errors.ret && <div className="field-error">{errors.ret}</div>}
        </div>

        <div className={`field ${errors.passengers || errors.infants || errors.adults ? 'has-error' : ''}`}>
          <label>Travellers & Cabin</label>
          <button type="button" onClick={() => setShowPax((v) => !v)} aria-expanded={showPax}
            style={{ all: 'unset', cursor: 'pointer', width: '100%', fontWeight: 600, display: 'flex', gap: 6, alignItems: 'center' }}>
            <Users size={16} /> {paxLabel}
          </button>
          {showPax && (
            <div className="airport-menu" style={{ padding: '1rem', display: 'grid', gap: '.75rem', maxHeight: 'none', width: 300, left: 0 }}>
              {counter('adults', 1, 'Adults (12+)')}
              {counter('children', 0, 'Children (2–11)')}
              {counter('infants', 0, 'Infants (under 2)')}
              <label style={{ fontSize: '.8rem', fontWeight: 700, color: 'var(--muted)' }} htmlFor="cabin">CABIN CLASS</label>
              <select id="cabin" value={form.cabin} onChange={(e) => update({ cabin: e.target.value })}>
                {CABINS.map((c) => <option key={c.value} value={c.value}>{c.label}</option>)}
              </select>
              <button type="button" className="btn btn-primary" onClick={() => setShowPax(false)}>Done</button>
            </div>
          )}
          {(errors.passengers || errors.infants || errors.adults) && (
            <div className="field-error">{errors.passengers || errors.infants || errors.adults}</div>
          )}
        </div>
      </div>

      <div className="search-actions">
        <span className="field-hint">
          {source === 'api' ? 'Airports loaded from SkyRoute database.' : 'Offline mode: using built-in airport list.'}
        </span>
        <button type="submit" className="btn btn-primary" style={{ minWidth: 200 }}>
          <Search size={18} /> Search Flights
        </button>
      </div>
      {formError && <div className="form-alert" role="alert">{formError}</div>}
    </form>
  );
}
