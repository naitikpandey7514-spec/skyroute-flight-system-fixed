import { useEffect, useState } from 'react';
import { api } from '../../services/api.js';
import { Alert, Card, Field, Table, Tabs, badge, errorText, shortDate } from '../../components/admin/AdminUI.jsx';

const ROLES = ['passenger', 'operations', 'admin'];
const CREW_ROLES = [['pilot', 'Pilot'], ['co_pilot', 'Co-pilot'], ['cabin_crew', 'Cabin crew'], ['purser', 'Purser']];

export default function AdminPeople() {
  const [tab, setTab] = useState('users');
  const [notice, setNotice] = useState(null);
  const pass = { onOk: (text) => setNotice({ kind: 'ok', text }), onFail: (e) => setNotice({ kind: 'err', text: errorText(e) }) };
  return (
    <>
      <header className="admin-page-head"><h1>Users & crew</h1>
        <p className="muted small">Administrators only. Role changes need your current password and end the user's sessions.</p></header>
      <Alert kind={notice?.kind}>{notice?.text}</Alert>
      <Tabs tabs={[['users', 'Users'], ['crew', 'Crew'], ['roster', 'Rosters']]} value={tab} onChange={setTab} />
      {tab === 'users' && <UsersTab {...pass} />}
      {tab === 'crew' && <CrewTab {...pass} />}
      {tab === 'roster' && <RosterTab {...pass} />}
    </>
  );
}

function UsersTab({ onOk, onFail }) {
  const [q, setQ] = useState('');
  const [role, setRole] = useState('any');
  const [rows, setRows] = useState([]);
  const [edit, setEdit] = useState({});
  const load = () => api.admin.users.list({ q, role }).then(setRows).catch(onFail);
  useEffect(() => { load(); }, []); // eslint-disable-line react-hooks/exhaustive-deps

  const toggle = async (u) => {
    try { await api.admin.users.status(u.id, !u.is_active); onOk(`${u.email} ${u.is_active ? 'deactivated' : 'activated'}.`); load(); } catch (err) { onFail(err); }
  };
  const changeRole = async (u) => {
    const e = edit[u.id] || {};
    try {
      await api.admin.users.role(u.id, e.role || u.role, e.password || '');
      onOk(`${u.email} is now ${e.role || u.role}. They must log in again.`);
      setEdit({ ...edit, [u.id]: {} });
      load();
    } catch (err) { onFail(err); }
  };

  return (
    <Card title="Users">
      <form className="admin-filters" onSubmit={(e) => { e.preventDefault(); load(); }}>
        <Field label="Name or email" id="uq"><input id="uq" value={q} maxLength={60} onChange={(e) => setQ(e.target.value)} /></Field>
        <Field label="Role" id="ur"><select id="ur" value={role} onChange={(e) => setRole(e.target.value)}><option value="any">Any</option>{ROLES.map((r) => <option key={r} value={r}>{r}</option>)}</select></Field>
        <button className="btn btn-primary" type="submit">Search</button>
      </form>
      <Table
        columns={[
          { key: 'full_name', label: 'Name' },
          { key: 'email', label: 'Email' },
          { key: 'bookings', label: 'Bookings' },
          { key: 'last_login_at', label: 'Last login', render: (r) => shortDate(r.last_login_at) },
          { key: 'is_active', label: 'Active', render: (r) => (r.is_active ? badge('active') : badge('inactive', 'bad')) },
          { key: 'role', label: 'Role', render: (r) => (
            <span className="row-actions">
              <select aria-label={`Role for ${r.email}`} value={edit[r.id]?.role || r.role} onChange={(e) => setEdit({ ...edit, [r.id]: { ...edit[r.id], role: e.target.value } })}>
                {ROLES.map((x) => <option key={x} value={x}>{x}</option>)}
              </select>
              {edit[r.id]?.role && edit[r.id].role !== r.role && (
                <>
                  <input type="password" aria-label={`Your password to change ${r.email}`} placeholder="Your password" autoComplete="current-password"
                    value={edit[r.id]?.password || ''} onChange={(e) => setEdit({ ...edit, [r.id]: { ...edit[r.id], password: e.target.value } })} />
                  <button className="btn btn-primary small-btn" onClick={() => changeRole(r)} disabled={!edit[r.id]?.password}>Save role</button>
                </>
              )}
            </span>
          ) },
          { key: 'actions', label: '', render: (r) => <button className="link-btn" onClick={() => toggle(r)}>{r.is_active ? 'Deactivate' : 'Activate'}</button> },
        ]}
        rows={rows}
        empty="No users match."
      />
    </Card>
  );
}

function CrewTab({ onOk, onFail }) {
  const [rows, setRows] = useState([]);
  const [draft, setDraft] = useState({ employee_code: '', full_name: '', crew_role: 'pilot', license_expiry: '' });
  const [errors, setErrors] = useState({});
  const load = () => api.admin.crew.list().then(setRows).catch(onFail);
  useEffect(() => { load(); }, []); // eslint-disable-line react-hooks/exhaustive-deps

  const create = async (e) => {
    e.preventDefault();
    setErrors({});
    try {
      await api.admin.crew.create({ ...draft, license_expiry: draft.license_expiry || null });
      onOk(`Crew member ${draft.full_name} added.`);
      setDraft({ employee_code: '', full_name: '', crew_role: 'pilot', license_expiry: '' });
      load();
    } catch (err) { setErrors(err.fields || {}); onFail(err); }
  };
  const toggle = async (c) => {
    try { await api.admin.crew.update(c.id, { full_name: c.full_name, crew_role: c.crew_role, license_expiry: c.license_expiry, is_active: !c.is_active }); load(); } catch (err) { onFail(err); }
  };

  return (
    <>
      <Card title="Crew">
        <Table
          columns={[
            { key: 'employee_code', label: 'Code' }, { key: 'full_name', label: 'Name' },
            { key: 'crew_role', label: 'Role', render: (r) => CREW_ROLES.find(([v]) => v === r.crew_role)?.[1] },
            { key: 'license_expiry', label: 'Licence expires', render: (r) => r.license_expiry || '—' },
            { key: 'upcoming_duties', label: 'Upcoming duties' },
            { key: 'is_active', label: 'Active', render: (r) => (r.is_active ? 'Yes' : 'No') },
            { key: 'actions', label: '', render: (r) => <button className="link-btn" onClick={() => toggle(r)}>{r.is_active ? 'Deactivate' : 'Activate'}</button> },
          ]}
          rows={rows}
        />
      </Card>
      <Card title="Add crew member">
        <form className="form-grid" onSubmit={create} noValidate>
          <Field label="Employee code" id="c-code" error={errors.employee_code}><input id="c-code" value={draft.employee_code} onChange={(e) => setDraft({ ...draft, employee_code: e.target.value.toUpperCase() })} /></Field>
          <Field label="Full name" id="c-name" error={errors.full_name}><input id="c-name" value={draft.full_name} onChange={(e) => setDraft({ ...draft, full_name: e.target.value })} /></Field>
          <Field label="Role" id="c-role" error={errors.crew_role}>
            <select id="c-role" value={draft.crew_role} onChange={(e) => setDraft({ ...draft, crew_role: e.target.value })}>{CREW_ROLES.map(([v, l]) => <option key={v} value={v}>{l}</option>)}</select>
          </Field>
          <Field label="Licence expiry" id="c-lic" error={errors.license_expiry}><input id="c-lic" type="date" value={draft.license_expiry} onChange={(e) => setDraft({ ...draft, license_expiry: e.target.value })} /></Field>
          <div className="form-actions"><button className="btn btn-primary" type="submit">Add crew member</button></div>
        </form>
      </Card>
    </>
  );
}

function RosterTab({ onOk, onFail }) {
  const today = new Date().toISOString().slice(0, 10);
  const [from, setFrom] = useState(today);
  const [to, setTo] = useState(new Date(Date.now() + 7 * 864e5).toISOString().slice(0, 10));
  const [rows, setRows] = useState([]);
  const [crew, setCrew] = useState([]);
  const [flights, setFlights] = useState([]);
  const [pick, setPick] = useState({ crew_id: '', flight_id: '' });
  const [violations, setViolations] = useState([]);

  const load = () => api.admin.roster.list(from, to).then(setRows).catch(onFail);
  useEffect(() => {
    load();
    api.admin.crew.list().then(setCrew).catch(() => {});
    api.admin.flights.list({ status: 'scheduled' }).then(setFlights).catch(() => {});
  }, []); // eslint-disable-line react-hooks/exhaustive-deps

  const assign = async (e) => {
    e.preventDefault();
    setViolations([]);
    try {
      await api.admin.roster.assign(Number(pick.crew_id), Number(pick.flight_id));
      onOk('Crew assigned. Rest and duty rules passed.');
      load();
    } catch (err) {
      setViolations(err.details?.violations || []);
      onFail(err);
    }
  };
  const remove = async (id) => {
    try { await api.admin.roster.remove(id); onOk('Assignment removed.'); load(); } catch (err) { onFail(err); }
  };

  return (
    <>
      <Card title="Rosters" actions={
        <span className="row-actions">
          <input type="date" aria-label="From" value={from} onChange={(e) => setFrom(e.target.value)} />
          <input type="date" aria-label="To" value={to} onChange={(e) => setTo(e.target.value)} />
          <button className="btn btn-ghost-dark small-btn" onClick={load}>Show</button>
        </span>}>
        <Table
          columns={[
            { key: 'duty_start', label: 'Duty from', render: (r) => shortDate(r.duty_start) },
            { key: 'duty_end', label: 'Duty to', render: (r) => shortDate(r.duty_end) },
            { key: 'crew_name', label: 'Crew' }, { key: 'crew_role', label: 'Role' },
            { key: 'flight', label: 'Flight' }, { key: 'route', label: 'Route' },
            { key: 'actions', label: '', render: (r) => <button className="link-btn" onClick={() => remove(r.id)}>Remove</button> },
          ]}
          rows={rows}
          empty="No duties in this range."
        />
      </Card>
      <Card title="Assign crew to a flight">
        <p className="muted small">Duty runs from 60 minutes before departure to 30 minutes after arrival. Assignments are refused if they break licence, rest (10 hours), overlap, or daily duty (13 hours) rules.</p>
        <form className="form-grid" onSubmit={assign}>
          <Field label="Crew member" id="r-crew">
            <select id="r-crew" value={pick.crew_id} onChange={(e) => setPick({ ...pick, crew_id: e.target.value })}>
              <option value="">Choose…</option>
              {crew.filter((c) => c.is_active).map((c) => <option key={c.id} value={c.id}>{c.full_name} ({c.employee_code})</option>)}
            </select>
          </Field>
          <Field label="Flight" id="r-flight">
            <select id="r-flight" value={pick.flight_id} onChange={(e) => setPick({ ...pick, flight_id: e.target.value })}>
              <option value="">Choose…</option>
              {flights.map((f) => <option key={f.id} value={f.id}>{f.flight_number} · {f.origin}→{f.destination} · {f.departure_local.replace('T', ' ')}</option>)}
            </select>
          </Field>
          <div className="form-actions"><button className="btn btn-primary" type="submit" disabled={!pick.crew_id || !pick.flight_id}>Assign</button></div>
        </form>
        {violations.length > 0 && (
          <div className="form-alert" role="alert"><strong>Rules broken:</strong>
            <ul>{violations.map((v) => <li key={v}>{v}</li>)}</ul></div>
        )}
      </Card>
    </>
  );
}
