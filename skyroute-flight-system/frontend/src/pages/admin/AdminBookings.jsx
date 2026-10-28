import { useEffect, useState } from 'react';
import { api } from '../../services/api.js';
import { useAuth } from '../../context/AuthContext.jsx';
import { Alert, Card, Field, Table, Tabs, badge, errorText, shortDate } from '../../components/admin/AdminUI.jsx';
import { money, moneyPrecise, timeIn, dateIn } from '../../utils/format.js';

export default function AdminBookings() {
  const [tab, setTab] = useState('bookings');
  const [notice, setNotice] = useState(null);
  const pass = { onOk: (text) => setNotice({ kind: 'ok', text }), onFail: (e) => setNotice({ kind: 'err', text: errorText(e) }) };
  return (
    <>
      <header className="admin-page-head"><h1>Bookings & changes</h1>
        <p className="muted small">Search any booking and review reschedule requests. Approvals move the passenger and re-allocate seats.</p></header>
      <Alert kind={notice?.kind}>{notice?.text}</Alert>
      <Tabs tabs={[['bookings', 'Bookings'], ['changes', 'Reschedule requests']]} value={tab} onChange={setTab} />
      {tab === 'bookings' ? <BookingsTab {...pass} /> : <ChangesTab {...pass} />}
    </>
  );
}

function BookingsTab({ onFail }) {
  const [q, setQ] = useState('');
  const [status, setStatus] = useState('any');
  const [rows, setRows] = useState([]);
  const [detail, setDetail] = useState(null);
  const search = () => api.admin.bookings.list({ q, status }).then(setRows).catch(onFail);
  useEffect(() => { search(); }, []); // eslint-disable-line react-hooks/exhaustive-deps

  const open = (id) => api.admin.bookings.get(id).then(setDetail).catch(onFail);

  return (
    <div className="admin-split">
      <Card title="Search bookings">
        <form className="admin-filters" onSubmit={(e) => { e.preventDefault(); search(); }}>
          <Field label="Reference, email, or passenger" id="bq"><input id="bq" value={q} maxLength={60} onChange={(e) => setQ(e.target.value)} /></Field>
          <Field label="Status" id="bs">
            <select id="bs" value={status} onChange={(e) => setStatus(e.target.value)}>
              {['any', 'PENDING_PAYMENT', 'CONFIRMED', 'CANCELLED', 'EXPIRED'].map((s) => <option key={s} value={s}>{s}</option>)}
            </select>
          </Field>
          <button className="btn btn-primary" type="submit">Search</button>
        </form>
        <Table
          columns={[
            { key: 'reference', label: 'Reference', render: (r) => <button className="link-btn" onClick={() => open(r.id)}>{r.reference}</button> },
            { key: 'passengers', label: 'Passengers' },
            { key: 'status', label: 'Status', render: (r) => badge(r.status, r.status === 'CONFIRMED' ? '' : 'warn') },
            { key: 'total', label: 'Total', render: (r) => money(r.total) },
            { key: 'created_at', label: 'Created', render: (r) => shortDate(r.created_at) },
          ]}
          rows={rows}
          empty="No bookings match."
        />
      </Card>
      {detail && (
        <aside className="admin-detail card card-body">
          <div className="admin-card-head"><h2 className="section-subtitle">Booking {detail.reference}</h2><button className="link-btn" onClick={() => setDetail(null)}>Close</button></div>
          <p className="small">Status <strong>{detail.status}</strong> · {detail.trip_type === 'roundtrip' ? 'Round trip' : 'One way'} · total <strong>{moneyPrecise(detail.total)}</strong></p>
          <p className="muted small">Contact {detail.contact.email} · {detail.contact.mobile}</p>
          {detail.legs.map((l) => (
            <div className="summary-leg" key={l.leg}>
              <strong>{l.leg}: {l.flight_number} {l.origin.iata_code}→{l.destination.iata_code}</strong>
              <span className="muted small">{dateIn(l.departure_local, l.origin.time_zone)} {timeIn(l.departure_local, l.origin.time_zone)} · {l.cabin} · {l.fare_code}</span>
            </div>
          ))}
          <h3 className="small-title">Passengers</h3>
          <ul className="history-list">
            {detail.passengers.map((p) => (
              <li key={p.id}>{p.full_name} ({p.type}){p.seats.length ? ` · seats ${p.seats.map((s) => s.seat_number).join(', ')}` : ''}{p.passport_last4 ? ` · passport …${p.passport_last4}` : ''}</li>
            ))}
          </ul>
          <h3 className="small-title">Payment</h3>
          <p className="small">{detail.payment ? `${detail.payment.reference} · ${detail.payment.method} ${detail.payment.masked_instrument || ''} · ${moneyPrecise(detail.payment.amount)}` : 'No successful payment.'}</p>
          {detail.refund && <p className="small">Refund {detail.refund.reference}: {detail.refund.status} ({moneyPrecise(detail.refund.amount)})</p>}
          {detail.cancellation && <p className="small danger-text">Cancelled: {detail.cancellation.reason}</p>}
        </aside>
      )}
    </div>
  );
}

function ChangesTab({ onOk, onFail }) {
  const { isAdmin, isStaff } = useAuth();
  const [status, setStatus] = useState('pending');
  const [rows, setRows] = useState([]);
  const [notes, setNotes] = useState({});
  const load = () => api.admin.changes.list(status).then(setRows).catch(onFail);
  useEffect(() => { load(); }, [status]); // eslint-disable-line react-hooks/exhaustive-deps

  const approve = async (r) => {
    if (!window.confirm(`Approve the change on ${r.reference}? The passenger moves to ${r.to_flight} and seats are re-allocated.`)) return;
    try { await api.admin.changes.approve(r.id, notes[r.id] || ''); onOk(`Reschedule approved for ${r.reference}.`); load(); } catch (err) { onFail(err); }
  };
  const reject = async (r) => {
    try { await api.admin.changes.reject(r.id, notes[r.id] || ''); onOk(`Reschedule rejected for ${r.reference}.`); load(); } catch (err) { onFail(err); }
  };

  return (
    <Card title="Reschedule requests" actions={
      <select aria-label="Request status" value={status} onChange={(e) => setStatus(e.target.value)}>
        {['pending', 'approved', 'rejected', 'withdrawn', 'any'].map((s) => <option key={s} value={s}>{s}</option>)}
      </select>}>
      <p className="muted small">Approval applies the new flight and seats. The change fee and fare difference are recorded and shown to the passenger. Collecting them is not implemented in this build.</p>
      <Table
        columns={[
          { key: 'reference', label: 'Booking' },
          { key: 'route', label: 'Leg', render: (r) => `${r.leg} · ${r.route}` },
          { key: 'change', label: 'Change', render: (r) => `${r.from_flight} → ${r.to_flight}` },
          { key: 'fee', label: 'Fee / difference', render: (r) => `${money(r.change_fee)} / ${money(r.fare_difference)}` },
          { key: 'reason', label: 'Passenger reason' },
          { key: 'status', label: 'Status', render: (r) => badge(r.status, r.status === 'pending' ? 'warn' : '') },
          { key: 'actions', label: 'Decision', render: (r) => r.status === 'pending' && isStaff && (
            <span className="row-actions">
              <input aria-label={`Note for ${r.reference}`} placeholder="Staff note" maxLength={200} value={notes[r.id] || ''}
                onChange={(e) => setNotes({ ...notes, [r.id]: e.target.value })} />
              <button className="btn btn-primary small-btn" onClick={() => approve(r)}>Approve</button>
              <button className="btn btn-ghost-dark small-btn" onClick={() => reject(r)} disabled={(notes[r.id] || '').trim().length < 5}>Reject</button>
            </span>
          ) },
        ]}
        rows={rows}
        empty="No requests in this state."
      />
      {isAdmin && <p className="muted small">Operations staff and administrators can approve or reject. Rejections need a note of at least five characters.</p>}
    </Card>
  );
}
