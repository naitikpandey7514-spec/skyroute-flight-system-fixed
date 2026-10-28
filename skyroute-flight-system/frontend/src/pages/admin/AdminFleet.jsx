import { useEffect, useState } from 'react';
import { api } from '../../services/api.js';
import { useAuth } from '../../context/AuthContext.jsx';
import { Alert, Card, Field, Table, Tabs, badge, errorText, shortDate } from '../../components/admin/AdminUI.jsx';
import { money } from '../../utils/format.js';

const EMPTY_CABIN = { cabin_class: 'economy', first_row: 10, last_row: 30, seat_layout: 'ABC DEF', exit_rows: '' };

export default function AdminFleet() {
  const { isAdmin } = useAuth();
  const [tab, setTab] = useState('aircraft');
  const [notice, setNotice] = useState(null);
  const fail = (e) => setNotice({ kind: 'err', text: errorText(e) });
  const ok = (text) => setNotice({ kind: 'ok', text });

  return (
    <>
      <header className="admin-page-head"><h1>Fleet & airports</h1>
        <p className="muted small">{isAdmin ? 'You can change aircraft, airports, and fare rules.' : 'Read-only for operations staff. Changes need an administrator.'}</p></header>
      <Alert kind={notice?.kind}>{notice?.text}</Alert>
      <Tabs tabs={[['aircraft', 'Aircraft'], ['airports', 'Airports'], ['fares', 'Fare rules'], ['destinations', 'Destinations']]} value={tab} onChange={setTab} />
      {tab === 'aircraft' && <AircraftTab isAdmin={isAdmin} onOk={ok} onFail={fail} />}
      {tab === 'airports' && <AirportsTab isAdmin={isAdmin} onOk={ok} onFail={fail} />}
      {tab === 'fares' && <FareRulesTab isAdmin={isAdmin} onOk={ok} onFail={fail} />}
      {tab === 'destinations' && <DestinationsTab isAdmin={isAdmin} onOk={ok} onFail={fail} />}
    </>
  );
}

function AircraftTab({ isAdmin, onOk, onFail }) {
  const [rows, setRows] = useState([]);
  const [draft, setDraft] = useState({ registration: '', manufacturer: 'Airbus', model: '', economy: { ...EMPTY_CABIN }, business: null });
  const [maint, setMaint] = useState({ aircraft: null, from_at: '', to_at: '', notes: '' });
  const load = () => api.admin.aircraft.list().then(setRows).catch(onFail);
  useEffect(() => { load(); }, []); // eslint-disable-line react-hooks/exhaustive-deps

  const create = async (e) => {
    e.preventDefault();
    const cabins = [draft.business && { ...draft.business, first_row: Number(draft.business.first_row), last_row: Number(draft.business.last_row), exit_rows: [] },
      { ...draft.economy, first_row: Number(draft.economy.first_row), last_row: Number(draft.economy.last_row),
        exit_rows: draft.economy.exit_rows.split(',').map((x) => x.trim()).filter(Boolean).map(Number) }].filter(Boolean);
    try {
      const res = await api.admin.aircraft.create({ registration: draft.registration, manufacturer: draft.manufacturer, model: draft.model, cabins });
      onOk(`Aircraft ${res.registration} added with ${res.total_seats} seats.`);
      setDraft({ ...draft, registration: '', model: '' });
      load();
    } catch (err) { onFail(err); }
  };

  const setStatus = async (a, status) => {
    try { await api.admin.aircraft.update(a.id, { status }); onOk(`${a.registration} is now ${status}.`); load(); } catch (err) { onFail(err); }
  };

  const addMaintenance = async (e) => {
    e.preventDefault();
    try {
      await api.admin.aircraft.maintenance(maint.aircraft.id, { from_at: maint.from_at, to_at: maint.to_at, notes: maint.notes });
      onOk(`Maintenance window added for ${maint.aircraft.registration}.`);
      setMaint({ aircraft: null, from_at: '', to_at: '', notes: '' });
    } catch (err) { onFail(err); }
  };

  return (
    <>
      <Card title="Aircraft">
        <Table
          columns={[
            { key: 'registration', label: 'Registration' },
            { key: 'model', label: 'Model', render: (r) => `${r.manufacturer} ${r.model}` },
            { key: 'total_seats', label: 'Seats' },
            { key: 'upcoming_flights', label: 'Upcoming flights' },
            { key: 'status', label: 'Status', render: (r) => badge(r.status, r.status === 'active' ? '' : 'warn') },
            { key: 'next_maintenance_due', label: 'Next maintenance', render: (r) => r.next_maintenance_due || '—' },
            { key: 'actions', label: '', render: (r) => isAdmin && (
              <span className="row-actions">
                <select aria-label={`Status for ${r.registration}`} value={r.status} onChange={(e) => setStatus(r, e.target.value)}>
                  <option value="active">active</option><option value="maintenance">maintenance</option><option value="retired">retired</option>
                </select>
                <button className="link-btn" onClick={() => setMaint({ ...maint, aircraft: r })}>Add maintenance</button>
              </span>
            ) },
          ]}
          rows={rows}
        />
      </Card>

      {isAdmin && maint.aircraft && (
        <Card title={`Maintenance window · ${maint.aircraft.registration}`}>
          <p className="muted small">The window is refused if any flight overlaps it. Move those flights first.</p>
          <form className="form-grid" onSubmit={addMaintenance}>
            <Field label="From (with offset)" id="m-from"><input id="m-from" placeholder="2026-11-02T00:00:00+05:30" value={maint.from_at} onChange={(e) => setMaint({ ...maint, from_at: e.target.value })} /></Field>
            <Field label="To (with offset)" id="m-to"><input id="m-to" placeholder="2026-11-03T00:00:00+05:30" value={maint.to_at} onChange={(e) => setMaint({ ...maint, to_at: e.target.value })} /></Field>
            <Field label="Notes" id="m-notes"><input id="m-notes" maxLength={200} value={maint.notes} onChange={(e) => setMaint({ ...maint, notes: e.target.value })} /></Field>
            <div className="form-actions"><button className="btn btn-primary" type="submit">Save window</button>
              <button type="button" className="btn btn-ghost-dark" onClick={() => setMaint({ aircraft: null, from_at: '', to_at: '', notes: '' })}>Cancel</button></div>
          </form>
        </Card>
      )}

      {isAdmin && (
        <Card title="Add aircraft">
          <p className="muted small">A cabin layout uses one letter per seat and a space for the aisle, for example "ABC DEF". The seat map is generated from these rows.</p>
          <form onSubmit={create} className="form-grid">
            <Field label="Registration" id="a-reg"><input id="a-reg" placeholder="VT-DM16" value={draft.registration} onChange={(e) => setDraft({ ...draft, registration: e.target.value.toUpperCase() })} /></Field>
            <Field label="Manufacturer" id="a-man"><input id="a-man" value={draft.manufacturer} onChange={(e) => setDraft({ ...draft, manufacturer: e.target.value })} /></Field>
            <Field label="Model" id="a-model"><input id="a-model" placeholder="A320neo" value={draft.model} onChange={(e) => setDraft({ ...draft, model: e.target.value })} /></Field>
            <fieldset className="cabin-fieldset">
              <legend>Economy</legend>
              <Field label="First row" id="e-first"><input id="e-first" type="number" value={draft.economy.first_row} onChange={(e) => setDraft({ ...draft, economy: { ...draft.economy, first_row: e.target.value } })} /></Field>
              <Field label="Last row" id="e-last"><input id="e-last" type="number" value={draft.economy.last_row} onChange={(e) => setDraft({ ...draft, economy: { ...draft.economy, last_row: e.target.value } })} /></Field>
              <Field label="Layout" id="e-layout"><input id="e-layout" value={draft.economy.seat_layout} onChange={(e) => setDraft({ ...draft, economy: { ...draft.economy, seat_layout: e.target.value.toUpperCase() } })} /></Field>
              <Field label="Exit rows (comma separated)" id="e-exit"><input id="e-exit" placeholder="12,13" value={draft.economy.exit_rows} onChange={(e) => setDraft({ ...draft, economy: { ...draft.economy, exit_rows: e.target.value } })} /></Field>
            </fieldset>
            <label className="checkbox full">
              <input type="checkbox" checked={Boolean(draft.business)} onChange={(e) => setDraft({ ...draft, business: e.target.checked ? { cabin_class: 'business', first_row: 1, last_row: 4, seat_layout: 'AB CD' } : null })} />
              <span>Include a business cabin (rows 1 to 4, layout AB CD)</span>
            </label>
            <div className="form-actions"><button className="btn btn-primary" type="submit">Add aircraft</button></div>
          </form>
        </Card>
      )}
    </>
  );
}

function AirportsTab({ isAdmin, onOk, onFail }) {
  const [q, setQ] = useState('');
  const [rows, setRows] = useState([]);
  const [draft, setDraft] = useState({ iata_code: '', name: '', city: '', state: '', country: 'India', latitude: '', longitude: '', time_zone: 'Asia/Kolkata', icao_code: '' });
  const [errors, setErrors] = useState({});
  const load = () => api.admin.airports.list(q).then(setRows).catch(onFail);
  useEffect(() => { load(); }, []); // eslint-disable-line react-hooks/exhaustive-deps

  const save = async (e) => {
    e.preventDefault();
    setErrors({});
    try {
      await api.admin.airports.create({ ...draft, latitude: Number(draft.latitude), longitude: Number(draft.longitude) });
      onOk(`Airport ${draft.iata_code} added.`);
      setDraft({ ...draft, iata_code: '', name: '', city: '' });
      load();
    } catch (err) { setErrors(err.fields || {}); onFail(err); }
  };
  const toggle = async (a) => {
    try { await api.admin.airports.update(a.id, { ...a, is_active: !a.is_active }); onOk(`${a.iata_code} ${a.is_active ? 'deactivated' : 'activated'}.`); load(); } catch (err) { onFail(err); }
  };

  return (
    <>
      <Card title="Airports" actions={<form onSubmit={(e) => { e.preventDefault(); load(); }} className="inline-search"><input aria-label="Search airports" placeholder="Search" value={q} onChange={(e) => setQ(e.target.value)} /><button className="btn btn-ghost-dark" type="submit">Search</button></form>}>
        <Table
          columns={[
            { key: 'iata_code', label: 'IATA' }, { key: 'name', label: 'Name' }, { key: 'city', label: 'City' },
            { key: 'country', label: 'Country' }, { key: 'time_zone', label: 'Time zone' },
            { key: 'is_active', label: 'Active', render: (r) => (r.is_active ? 'Yes' : 'No') },
            { key: 'actions', label: '', render: (r) => isAdmin && <button className="link-btn" onClick={() => toggle(r)}>{r.is_active ? 'Deactivate' : 'Activate'}</button> },
          ]}
          rows={rows}
        />
      </Card>
      {isAdmin && (
        <Card title="Add airport">
          <form className="form-grid" onSubmit={save} noValidate>
            {[['iata_code', 'IATA code'], ['icao_code', 'ICAO code (optional)'], ['name', 'Name'], ['city', 'City'], ['state', 'State'], ['country', 'Country'], ['latitude', 'Latitude'], ['longitude', 'Longitude'], ['time_zone', 'Time zone']].map(([k, label]) => (
              <Field key={k} label={label} id={`ap-${k}`} error={errors[k]}>
                <input id={`ap-${k}`} value={draft[k]} onChange={(e) => setDraft({ ...draft, [k]: k === 'iata_code' ? e.target.value.toUpperCase() : e.target.value })} />
              </Field>
            ))}
            <div className="form-actions"><button className="btn btn-primary" type="submit">Add airport</button></div>
          </form>
          <p className="muted small">Coordinates and codes must be checked against an authoritative source before production use.</p>
        </Card>
      )}
    </>
  );
}

function FareRulesTab({ isAdmin, onOk, onFail }) {
  const [rows, setRows] = useState([]);
  const load = () => api.admin.fareClasses.list().then(setRows).catch(onFail);
  useEffect(() => { load(); }, []); // eslint-disable-line react-hooks/exhaustive-deps

  const save = async (r) => {
    try {
      await api.admin.fareClasses.update(r.id, {
        baggage_kg: Number(r.baggage_kg), cabin_bag_kg: Number(r.cabin_bag_kg),
        cancellation_fee_percent: Number(r.cancellation_fee_percent), reschedule_allowed: Boolean(r.reschedule_allowed),
        reschedule_fee_percent: Number(r.reschedule_fee_percent),
      });
      onOk(`${r.name} rules saved. New bookings use them; existing bookings are unchanged.`);
      load();
    } catch (err) { onFail(err); }
  };
  const edit = (id, key, value) => setRows(rows.map((r) => (r.id === id ? { ...r, [key]: value } : r)));

  return (
    <Card title="Fare rules">
      <p className="muted small">Rules are copied onto each booking when it is made. Changing a rule never changes a booking that already exists.</p>
      <div className="table-wrap">
        <table className="data-table">
          <thead><tr><th>Fare</th><th>Check-in kg</th><th>Cabin kg</th><th>Cancel fee %</th><th>Reschedule allowed</th><th>Reschedule fee %</th><th /></tr></thead>
          <tbody>
            {rows.map((r) => (
              <tr key={r.id}>
                <td>{r.name}</td>
                {['baggage_kg', 'cabin_bag_kg', 'cancellation_fee_percent'].map((k) => (
                  <td key={k}><input className="num-input" type="number" disabled={!isAdmin} value={r[k]} onChange={(e) => edit(r.id, k, e.target.value)} /></td>
                ))}
                <td><input type="checkbox" disabled={!isAdmin} checked={Boolean(r.reschedule_allowed)} onChange={(e) => edit(r.id, 'reschedule_allowed', e.target.checked)} /></td>
                <td><input className="num-input" type="number" disabled={!isAdmin} value={r.reschedule_fee_percent} onChange={(e) => edit(r.id, 'reschedule_fee_percent', e.target.value)} /></td>
                <td>{isAdmin && <button className="btn btn-ghost-dark small-btn" onClick={() => save(r)}>Save</button>}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </Card>
  );
}


function DestinationsTab({ isAdmin, onOk, onFail }) {
  const [rows, setRows] = useState([]);
  const [errors, setErrors] = useState({});
  const [draft, setDraft] = useState({ name: '', country: 'India', region: '', description: '', best_time: '', min_days: 2, max_days: 4,
    budget_per_day_min: 2000, budget_per_day_max: 5000, nearby_airport: '', tags: [] });
  const load = () => api.destinations.list({}).then(setRows).catch(onFail);
  useEffect(() => { load(); }, []); // eslint-disable-line react-hooks/exhaustive-deps

  const create = async (e) => {
    e.preventDefault();
    setErrors({});
    try {
      await api.admin.destinations.create({ ...draft, min_days: Number(draft.min_days), max_days: Number(draft.max_days),
        budget_per_day_min: Number(draft.budget_per_day_min), budget_per_day_max: Number(draft.budget_per_day_max) });
      onOk(`Destination ${draft.name} published.`);
      setDraft({ ...draft, name: '', region: '', description: '' });
      load();
    } catch (err) { setErrors(err.fields || {}); onFail(err); }
  };

  return (
    <>
      <Card title="Destinations">
        <Table
          columns={[
            { key: 'name', label: 'Name' }, { key: 'region', label: 'Region' },
            { key: 'budget', label: 'Budget / day (estimate)', render: (r) => `${money(r.budget_per_day.min)}–${money(r.budget_per_day.max)}` },
            { key: 'attraction_count', label: 'Attractions' },
            { key: 'nearby_airport', label: 'Nearby airport', render: (r) => r.nearby_airport?.iata_code || '—' },
          ]}
          rows={rows}
        />
      </Card>
      {isAdmin && (
        <Card title="Add destination">
          <p className="muted small">Budgets are illustrative estimates. Attractions are edited in the database seed for now; this form creates the destination only.</p>
          <form className="form-grid" onSubmit={create} noValidate>
            <Field label="Name" id="d-name" error={errors.name}><input id="d-name" value={draft.name} onChange={(e) => setDraft({ ...draft, name: e.target.value })} /></Field>
            <Field label="Country" id="d-country" error={errors.country}><input id="d-country" value={draft.country} onChange={(e) => setDraft({ ...draft, country: e.target.value })} /></Field>
            <Field label="Region" id="d-region" error={errors.region}><input id="d-region" value={draft.region} onChange={(e) => setDraft({ ...draft, region: e.target.value })} /></Field>
            <Field label="Nearby airport (IATA)" id="d-ap" error={errors.nearby_airport}><input id="d-ap" maxLength={3} value={draft.nearby_airport} onChange={(e) => setDraft({ ...draft, nearby_airport: e.target.value.toUpperCase() })} /></Field>
            <Field label="Best time" id="d-best"><input id="d-best" value={draft.best_time} onChange={(e) => setDraft({ ...draft, best_time: e.target.value })} /></Field>
            <Field label="Min days" id="d-min" error={errors.min_days}><input id="d-min" type="number" value={draft.min_days} onChange={(e) => setDraft({ ...draft, min_days: e.target.value })} /></Field>
            <Field label="Max days" id="d-max" error={errors.max_days}><input id="d-max" type="number" value={draft.max_days} onChange={(e) => setDraft({ ...draft, max_days: e.target.value })} /></Field>
            <Field label="Budget per day, min (INR)" id="d-bmin" error={errors.budget_per_day_min}><input id="d-bmin" type="number" value={draft.budget_per_day_min} onChange={(e) => setDraft({ ...draft, budget_per_day_min: e.target.value })} /></Field>
            <Field label="Budget per day, max (INR)" id="d-bmax" error={errors.budget_per_day_max}><input id="d-bmax" type="number" value={draft.budget_per_day_max} onChange={(e) => setDraft({ ...draft, budget_per_day_max: e.target.value })} /></Field>
            <Field label="Description" id="d-desc" error={errors.description}><textarea id="d-desc" rows={3} value={draft.description} onChange={(e) => setDraft({ ...draft, description: e.target.value })} /></Field>
            <div className="form-actions"><button className="btn btn-primary" type="submit">Publish destination</button></div>
          </form>
        </Card>
      )}
    </>
  );
}
