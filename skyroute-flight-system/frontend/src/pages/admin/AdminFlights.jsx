import { useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { api } from '../../services/api.js';
import { useAuth } from '../../context/AuthContext.jsx';
import { Alert, Card, Field, Table, badge, errorText } from '../../components/admin/AdminUI.jsx';
import { CABIN_LABELS, money } from '../../utils/format.js';

const STATUS_OPTIONS = ['scheduled', 'boarding', 'departed', 'in_flight', 'delayed', 'landed'];
const EMPTY_NEW = { airline_code: 'X1', flight_number: '', origin: 'DEL', destination: 'BOM', departure_local: '', arrival_local: '', aircraft_id: '', stops: '0' };

export default function AdminFlights() {
  const { isAdmin } = useAuth();
  const [params, setParams] = useSearchParams();
  const selectedId = params.get('id');
  const [filters, setFilters] = useState({ date: '', status: 'any', q: '' });
  const [rows, setRows] = useState([]);
  const [aircraft, setAircraft] = useState([]);
  const [notice, setNotice] = useState(null);
  const [showNew, setShowNew] = useState(false);
  const [draft, setDraft] = useState(EMPTY_NEW);
  const [errors, setErrors] = useState({});

  const load = () => api.admin.flights.list(filters).then(setRows).catch((e) => setNotice({ kind: 'err', text: errorText(e) }));
  useEffect(() => { load(); }, []); // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => { if (isAdmin) api.admin.aircraft.list().then(setAircraft).catch(() => {}); }, [isAdmin]);

  const search = (e) => { e.preventDefault(); load(); };

  const create = async (e) => {
    e.preventDefault();
    setErrors({});
    try {
      const flight = await api.admin.flights.create({ ...draft, aircraft_id: Number(draft.aircraft_id), stops: Number(draft.stops) });
      setNotice({ kind: 'ok', text: `Created ${flight.flight_number} with fares and seat inventory.` });
      setShowNew(false);
      setDraft(EMPTY_NEW);
      load();
    } catch (err) {
      setErrors(err.fields || {});
      setNotice({ kind: 'err', text: errorText(err) });
    }
  };

  return (
    <>
      <header className="admin-page-head">
        <h1>Flights</h1>
        <p className="muted small">Schedules, status, fares, and cancellations. Changes are validated against aircraft availability and written to the audit log.</p>
      </header>
      <Alert kind={notice?.kind}>{notice?.text}</Alert>

      <Card title="Find flights" actions={isAdmin && <button className="btn btn-primary" onClick={() => setShowNew((v) => !v)}>{showNew ? 'Close' : 'New flight'}</button>}>
        <form className="admin-filters" onSubmit={search}>
          <Field label="Departure date" id="f-date"><input id="f-date" type="date" value={filters.date} onChange={(e) => setFilters({ ...filters, date: e.target.value })} /></Field>
          <Field label="Status" id="f-status">
            <select id="f-status" value={filters.status} onChange={(e) => setFilters({ ...filters, status: e.target.value })}>
              <option value="any">Any</option>
              {[...STATUS_OPTIONS, 'cancelled'].map((s) => <option key={s} value={s}>{s.replace('_', ' ')}</option>)}
            </select>
          </Field>
          <Field label="Flight, airline, or airport" id="f-q"><input id="f-q" value={filters.q} maxLength={40} onChange={(e) => setFilters({ ...filters, q: e.target.value })} /></Field>
          <button className="btn btn-primary" type="submit">Search</button>
        </form>
      </Card>

      {showNew && isAdmin && (
        <Card title="Schedule a new flight">
          <p className="muted small">Times are local to each airport. The system generates fares and seat inventory from the aircraft's cabins. Departure must be in the future.</p>
          <form className="form-grid" onSubmit={create} noValidate>
            <Field label="Airline code" id="n-al" error={errors.airline_code}><input id="n-al" value={draft.airline_code} onChange={(e) => setDraft({ ...draft, airline_code: e.target.value })} /></Field>
            <Field label="Flight number" id="n-num" error={errors.flight_number}><input id="n-num" placeholder="e.g. 205" value={draft.flight_number} onChange={(e) => setDraft({ ...draft, flight_number: e.target.value })} /></Field>
            <Field label="From (IATA)" id="n-o" error={errors.origin}><input id="n-o" maxLength={3} value={draft.origin} onChange={(e) => setDraft({ ...draft, origin: e.target.value.toUpperCase() })} /></Field>
            <Field label="To (IATA)" id="n-d" error={errors.destination}><input id="n-d" maxLength={3} value={draft.destination} onChange={(e) => setDraft({ ...draft, destination: e.target.value.toUpperCase() })} /></Field>
            <Field label="Departs (origin local)" id="n-dep" error={errors.departure_local}><input id="n-dep" type="datetime-local" value={draft.departure_local} onChange={(e) => setDraft({ ...draft, departure_local: e.target.value })} /></Field>
            <Field label="Arrives (destination local)" id="n-arr" error={errors.arrival_local}><input id="n-arr" type="datetime-local" value={draft.arrival_local} onChange={(e) => setDraft({ ...draft, arrival_local: e.target.value })} /></Field>
            <Field label="Aircraft" id="n-ac" error={errors.aircraft_id}>
              <select id="n-ac" value={draft.aircraft_id} onChange={(e) => setDraft({ ...draft, aircraft_id: e.target.value })}>
                <option value="">Choose…</option>
                {aircraft.filter((a) => a.status === 'active').map((a) => <option key={a.id} value={a.id}>{a.registration} · {a.model}</option>)}
              </select>
            </Field>
            <Field label="Stops" id="n-stops" error={errors.stops}>
              <select id="n-stops" value={draft.stops} onChange={(e) => setDraft({ ...draft, stops: e.target.value })}><option value="0">Non-stop</option><option value="1">1 stop</option><option value="2">2 stops</option></select>
            </Field>
            <div className="form-actions"><button className="btn btn-primary" type="submit">Create flight</button></div>
          </form>
        </Card>
      )}

      <div className="admin-split">
        <Card title={`Flights (${rows.length})`}>
          <Table
            columns={[
              { key: 'flight_number', label: 'Flight', render: (r) => <Link to={`/admin/flights?id=${r.id}`}>{r.flight_number}</Link> },
              { key: 'route', label: 'Route', render: (r) => `${r.origin} → ${r.destination}` },
              { key: 'departure_local', label: 'Departs (local)', render: (r) => r.departure_local.replace('T', ' ') },
              { key: 'aircraft', label: 'Aircraft', render: (r) => r.aircraft || '—' },
              { key: 'seats', label: 'Booked / seats', render: (r) => `${r.seats_booked} / ${r.seats_total}` },
              { key: 'status', label: 'Status', render: (r) => badge(r.status.replace('_', ' '), r.status === 'cancelled' ? 'bad' : r.status === 'delayed' ? 'warn' : '') },
            ]}
            rows={rows}
            empty="No flights match these filters."
          />
        </Card>

        {selectedId && (
          <FlightPanel id={selectedId} isAdmin={isAdmin} onChanged={(msg) => { setNotice({ kind: 'ok', text: msg }); load(); }}
            onError={(err) => setNotice({ kind: 'err', text: errorText(err) })} onClose={() => setParams({})} />
        )}
      </div>
    </>
  );
}

function FlightPanel({ id, isAdmin, onChanged, onError, onClose }) {
  const [f, setF] = useState(null);
  const [delay, setDelay] = useState(30);
  const [note, setNote] = useState('');
  const [reason, setReason] = useState('');
  const [fareEdit, setFareEdit] = useState({});

  const load = () => api.admin.flights.get(id).then((d) => {
    setF(d);
    setFareEdit(Object.fromEntries(d.fares.map((x) => [x.cabin_class, { base_fare: x.base_fare, taxes_and_fees: x.taxes_and_fees }])));
  }).catch(onError);
  useEffect(() => { load(); }, [id]); // eslint-disable-line react-hooks/exhaustive-deps

  if (!f) return <Card title="Flight"><p className="muted">Loading…</p></Card>;

  const setStatus = async (status) => {
    try {
      await api.admin.flights.status(id, { status, delay_minutes: status === 'delayed' ? Number(delay) : undefined, note });
      setNote('');
      onChanged(`${f.flight_number} set to ${status.replace('_', ' ')}.`);
      load();
    } catch (err) { onError(err); }
  };

  const cancel = async () => {
    if (!window.confirm(`Cancel ${f.flight_number}? Confirmed passengers will receive a full refund (demo).`)) return;
    try {
      await api.admin.flights.cancel(id, { reason });
      onChanged(`${f.flight_number} cancelled. Affected bookings were refunded (demo).`);
      load();
    } catch (err) { onError(err); }
  };

  const saveFare = async (cabin) => {
    try {
      await api.admin.flights.fare(id, cabin, fareEdit[cabin]);
      onChanged(`${CABIN_LABELS[cabin]} fare updated. Existing bookings keep their original price.`);
      load();
    } catch (err) { onError(err); }
  };

  const locked = f.status === 'cancelled';

  return (
    <aside className="admin-detail card card-body" aria-label={`Flight ${f.flight_number}`}>
      <div className="admin-card-head">
        <h2 className="section-subtitle">{f.flight_number} · {f.origin} → {f.destination}</h2>
        <button className="link-btn" onClick={onClose}>Close</button>
      </div>
      <p className="muted small">
        Departs {f.departure_local.replace('T', ' ')} · arrives {f.arrival_local.replace('T', ' ')} · {f.aircraft || 'no aircraft'} {f.aircraft_model || ''}
      </p>
      {locked && <Alert>This flight is cancelled{f.cancel_reason ? `: ${f.cancel_reason}` : ''}.</Alert>}

      <h3 className="small-title">Status</h3>
      <div className="status-grid">
        {STATUS_OPTIONS.map((s) => (
          <button key={s} className={`status-btn ${f.status === s ? 'current' : ''}`} disabled={locked || f.status === s} onClick={() => setStatus(s)}>
            {s.replace('_', ' ')}
          </button>
        ))}
      </div>
      <div className="inline-form">
        <Field label="Delay (minutes)" id="delay"><input id="delay" type="number" min="0" max="1440" value={delay} onChange={(e) => setDelay(e.target.value)} /></Field>
        <Field label="Note (optional)" id="status-note"><input id="status-note" maxLength={200} value={note} onChange={(e) => setNote(e.target.value)} /></Field>
      </div>

      <h3 className="small-title">Fares</h3>
      <table className="data-table compact">
        <thead><tr><th>Cabin</th><th>Base</th><th>Taxes</th><th>Booked</th><th /></tr></thead>
        <tbody>
          {f.fares.map((x) => (
            <tr key={x.cabin_class}>
              <td>{CABIN_LABELS[x.cabin_class]}</td>
              <td>{isAdmin && !locked ? <input className="num-input" type="number" step="0.01" value={fareEdit[x.cabin_class]?.base_fare ?? ''}
                onChange={(e) => setFareEdit({ ...fareEdit, [x.cabin_class]: { ...fareEdit[x.cabin_class], base_fare: e.target.value } })} /> : money(x.base_fare)}</td>
              <td>{isAdmin && !locked ? <input className="num-input" type="number" step="0.01" value={fareEdit[x.cabin_class]?.taxes_and_fees ?? ''}
                onChange={(e) => setFareEdit({ ...fareEdit, [x.cabin_class]: { ...fareEdit[x.cabin_class], taxes_and_fees: e.target.value } })} /> : money(x.taxes_and_fees)}</td>
              <td>{x.booked}/{x.seat_capacity}</td>
              <td>{isAdmin && !locked && <button className="btn btn-ghost-dark small-btn" onClick={() => saveFare(x.cabin_class)}>Save</button>}</td>
            </tr>
          ))}
        </tbody>
      </table>

      {!locked && (
        <div className="danger-zone">
          <h3 className="small-title">Cancel flight</h3>
          <Field label="Reason shown to passengers" id="cancel-reason"><input id="cancel-reason" maxLength={200} value={reason} onChange={(e) => setReason(e.target.value)} /></Field>
          <button className="btn btn-danger" onClick={cancel} disabled={reason.trim().length < 5}>Cancel flight and refund</button>
        </div>
      )}

      <h3 className="small-title">History</h3>
      <ul className="history-list">
        {f.history.map((h, i) => <li key={i}><strong>{h.status.replace('_', ' ')}</strong> · {h.changed_by || 'system'} · {new Date(h.changed_at).toLocaleString('en-IN')}{h.note ? ` — ${h.note}` : ''}</li>)}
      </ul>
    </aside>
  );
}
