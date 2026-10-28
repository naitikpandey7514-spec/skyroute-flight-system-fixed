import { useEffect, useState } from 'react';
import { api } from '../../services/api.js';
import { useAuth } from '../../context/AuthContext.jsx';
import { Alert, Card, Field, Table, Tabs, errorText, shortDate } from '../../components/admin/AdminUI.jsx';

export default function AdminOperations() {
  const { isAdmin } = useAuth();
  const [tab, setTab] = useState('ops');
  return (
    <>
      <header className="admin-page-head"><h1>Operations & audit</h1>
        <p className="muted small">Disruptions, schedule conflicts, and the record of every staff change.</p></header>
      <Tabs tabs={[['ops', 'Disruptions'], ...(isAdmin ? [['audit', 'Audit log']] : [])]} value={tab} onChange={setTab} />
      {tab === 'ops' && <OpsTab />}
      {tab === 'audit' && isAdmin && <AuditTab />}
    </>
  );
}

function OpsTab() {
  const [data, setData] = useState(null);
  const [error, setError] = useState('');
  const load = () => api.admin.operations().then(setData).catch((e) => setError(errorText(e)));
  useEffect(() => { load(); }, []);

  if (error) return <Alert>{error}</Alert>;
  if (!data) return <p className="muted" role="status">Loading operations…</p>;

  return (
    <>
      <Card title="Disrupted flights" actions={<button className="btn btn-ghost-dark small-btn" onClick={load}>Refresh</button>}>
        <Table
          columns={[
            { key: 'flight', label: 'Flight' }, { key: 'route', label: 'Route' },
            { key: 'departure_local', label: 'Departs (local)' },
            { key: 'status', label: 'Status' },
            { key: 'delay_minutes', label: 'Delay (min)' },
            { key: 'reason', label: 'Reason', render: (r) => r.reason || '—' },
          ]}
          rows={data.disrupted_flights}
          empty="No delayed or cancelled flights."
        />
      </Card>

      <Card title="Alternatives for cancelled flights">
        <p className="muted small">{data.alternatives.length ? 'Suggestions only. Passengers accept a change through a reschedule request.' : 'No cancelled flights need alternatives.'}</p>
        {data.alternatives.map((a) => (
          <div className="alt-block" key={a.cancelled_flight}>
            <strong>{a.cancelled_flight}</strong> <span className="muted small">{shortDate(a.departure_utc)}</span>
            <ul>{a.options.length ? a.options.map((o) => <li key={o.flight}>{o.flight} · {shortDate(o.departure_utc)} · {o.economy_seats} economy seats left</li>) : <li className="muted">No other flights on this route today.</li>}</ul>
          </div>
        ))}
      </Card>

      <div className="charts-grid">
        <Card title="Schedule conflicts">
          <Table columns={[
            { key: 'aircraft', label: 'Aircraft' },
            { key: 'flights', label: 'Flights', render: (r) => r.flights.join(' & ') },
            { key: 'departure_utc', label: 'Starts', render: (r) => shortDate(r.departure_utc) },
          ]} rows={data.schedule_conflicts} empty="No overlapping flights on any aircraft." />
        </Card>
        <Card title="Maintenance and grounded aircraft">
          <Table columns={[
            { key: 'aircraft', label: 'Aircraft' },
            { key: 'from', label: 'From', render: (r) => shortDate(r.from) },
            { key: 'to', label: 'To', render: (r) => shortDate(r.to) },
            { key: 'notes', label: 'Notes', render: (r) => r.notes || '—' },
          ]} rows={data.maintenance_windows} empty="No upcoming maintenance windows." />
          <p className="muted small">Grounded: {data.grounded_aircraft.map((g) => `${g.registration} (${g.status})`).join(', ') || 'none'}</p>
        </Card>
      </div>
      <p className="muted small">{data.notice}</p>
    </>
  );
}

function AuditTab() {
  const [action, setAction] = useState('');
  const [entity, setEntity] = useState('');
  const [rows, setRows] = useState([]);
  const [error, setError] = useState('');
  const load = () => api.admin.audit({ action, entity, limit: 100 }).then((r) => { setRows(r); setError(''); }).catch((e) => setError(errorText(e)));
  useEffect(() => { load(); }, []); // eslint-disable-line react-hooks/exhaustive-deps

  return (
    <Card title="Audit log">
      <form className="admin-filters" onSubmit={(e) => { e.preventDefault(); load(); }}>
        <Field label="Action starts with" id="au-a"><input id="au-a" placeholder="flight." value={action} maxLength={60} onChange={(e) => setAction(e.target.value)} /></Field>
        <Field label="Entity" id="au-e">
          <select id="au-e" value={entity} onChange={(e) => setEntity(e.target.value)}>
            <option value="">Any</option>
            {['flight', 'aircraft', 'airport', 'user', 'booking', 'booking_change_request', 'fare_class', 'flight_fare', 'crew_member', 'crew_roster', 'payment'].map((x) => <option key={x} value={x}>{x}</option>)}
          </select>
        </Field>
        <button className="btn btn-primary" type="submit">Filter</button>
      </form>
      {error && <Alert>{error}</Alert>}
      <Table
        columns={[
          { key: 'created_at', label: 'When', render: (r) => shortDate(r.created_at) },
          { key: 'actor', label: 'Actor', render: (r) => `${r.actor}${r.actor_role ? ` (${r.actor_role})` : ''}` },
          { key: 'action', label: 'Action' },
          { key: 'entity', label: 'Entity' },
          { key: 'metadata', label: 'Details', render: (r) => <code className="meta-code">{JSON.stringify(r.metadata)}</code> },
        ]}
        rows={rows}
        empty="No audit entries match."
      />
    </Card>
  );
}
