import { useEffect, useState } from 'react';
import { api } from '../../services/api.js';
import { Alert, Card, Field, Table, badge, errorText, shortDate } from '../../components/admin/AdminUI.jsx';

const STATUSES = ['open', 'in_progress', 'awaiting_customer', 'resolved', 'rejected'];
const PRIORITIES = ['low', 'normal', 'high', 'urgent'];
const CATEGORIES = ['refund', 'cancellation', 'payment_failure', 'baggage', 'service', 'flight_issue', 'other'];

export default function AdminSupport() {
  const [filters, setFilters] = useState({ status: 'any', category: 'any', priority: 'any', mine: false });
  const [rows, setRows] = useState([]);
  const [selected, setSelected] = useState(null);
  const [notice, setNotice] = useState(null);
  const [notice2, setNotice2] = useState({ flightId: '', message: '' });

  const load = () => api.admin.support.list({ ...filters, mine: filters.mine ? '1' : '' })
    .then(setRows).catch((e) => setNotice({ kind: 'err', text: errorText(e) }));
  useEffect(() => { load(); }, [filters.status, filters.category, filters.priority, filters.mine]); // eslint-disable-line react-hooks/exhaustive-deps

  const open = (id) => api.admin.support.get(id).then(setSelected).catch((e) => setNotice({ kind: 'err', text: errorText(e) }));

  const sendNotice = async (e) => {
    e.preventDefault();
    try {
      const r = await api.admin.flightNotice(notice2.flightId, notice2.message);
      setNotice({ kind: 'ok', text: `Notice sent to ${r.recipients} passenger(s) and recorded in the audit log.` });
      setNotice2({ flightId: '', message: '' });
    } catch (err) { setNotice({ kind: 'err', text: errorText(err) }); }
  };

  return (
    <>
      <header className="admin-page-head"><h1>Support queue</h1>
        <p className="muted small">Customer requests, complaints, and refund questions. Internal notes are visible to staff only.</p></header>
      <Alert kind={notice?.kind}>{notice?.text}</Alert>

      <Card title="Queue">
        <div className="admin-filters">
          {[['status', 'Status', ['any', ...STATUSES]], ['category', 'Category', ['any', ...CATEGORIES]], ['priority', 'Priority', ['any', ...PRIORITIES]]].map(([k, label, opts]) => (
            <Field key={k} label={label} id={`sf-${k}`}>
              <select id={`sf-${k}`} value={filters[k]} onChange={(e) => setFilters({ ...filters, [k]: e.target.value })}>
                {opts.map((o) => <option key={o} value={o}>{o.replace('_', ' ')}</option>)}
              </select>
            </Field>
          ))}
          <label className="checkbox"><input type="checkbox" checked={filters.mine} onChange={(e) => setFilters({ ...filters, mine: e.target.checked })} /> Assigned to me</label>
        </div>
        <Table
          columns={[
            { key: 'reference', label: 'Ref', render: (r) => <button className="link-btn" onClick={() => open(r.id)}>{r.reference}</button> },
            { key: 'subject', label: 'Subject' },
            { key: 'category', label: 'Category', render: (r) => r.category.replace('_', ' ') },
            { key: 'priority', label: 'Priority', render: (r) => badge(r.priority, r.priority === 'urgent' || r.priority === 'high' ? 'warn' : '') },
            { key: 'status', label: 'Status', render: (r) => badge(r.status.replace('_', ' '), r.overdue ? 'bad' : '') },
            { key: 'due_at', label: 'Due', render: (r) => (r.overdue ? 'Overdue' : shortDate(r.due_at)) },
            { key: 'assignee', label: 'Assigned', render: (r) => r.assignee || '—' },
          ]}
          rows={rows}
          empty="No requests match these filters."
        />
      </Card>

      {selected && <TicketPanel ticket={selected} onChanged={(t) => { setSelected(t); load(); }} onError={(e) => setNotice({ kind: 'err', text: errorText(e) })} onClose={() => setSelected(null)} />}

      <Card title="Passenger notice for a flight">
        <p className="muted small">Sends an in-app notice to everyone with a live booking on the flight. Use it for information you have verified. It is recorded in the audit log.</p>
        <form className="admin-filters" onSubmit={sendNotice}>
          <Field label="Flight id" id="fn-id"><input id="fn-id" inputMode="numeric" value={notice2.flightId} onChange={(e) => setNotice2({ ...notice2, flightId: e.target.value })} /></Field>
          <Field label="Message (10 to 300 characters)" id="fn-msg"><input id="fn-msg" maxLength={300} value={notice2.message} onChange={(e) => setNotice2({ ...notice2, message: e.target.value })} /></Field>
          <button className="btn btn-primary" type="submit" disabled={!notice2.flightId || notice2.message.trim().length < 10}>Send notice</button>
        </form>
      </Card>
    </>
  );
}

function TicketPanel({ ticket, onChanged, onError, onClose }) {
  const [text, setText] = useState('');
  const [internal, setInternal] = useState(false);
  const [note, setNote] = useState('');
  const [status, setStatus] = useState(ticket.status);
  const [priority, setPriority] = useState(ticket.priority);

  useEffect(() => { setStatus(ticket.status); setPriority(ticket.priority); }, [ticket.id, ticket.status, ticket.priority]);

  const reply = async (e) => {
    e.preventDefault();
    try { onChanged(await api.admin.support.reply(ticket.id, { body: text.trim(), internal })); setText(''); } catch (err) { onError(err); }
  };

  const update = async (body) => {
    try { onChanged(await api.admin.support.update(ticket.id, body)); setNote(''); } catch (err) { onError(err); }
  };

  const closing = (status === 'resolved' || status === 'rejected') && ticket.status !== status;

  return (
    <Card title={`${ticket.reference} · ${ticket.subject}`} actions={<button className="link-btn" onClick={onClose}>Close</button>}>
      <p className="muted small">{ticket.customer} · {ticket.category.replace('_', ' ')}{ticket.booking_reference ? ` · booking ${ticket.booking_reference}` : ''}</p>

      <div className="staff-thread">
        {ticket.messages.map((m) => (
          <div key={m.id} className={`staff-msg ${m.internal ? 'internal' : m.author_type}`}>
            <div className="small"><strong>{m.internal ? 'Internal note' : m.author}</strong> · {shortDate(m.created_at)}</div>
            <p>{m.body}</p>
          </div>
        ))}
      </div>

      {ticket.attachments.length > 0 && (
        <p className="small">Attachments: {ticket.attachments.map((a) => (
          <button key={a.id} className="link-btn" onClick={() => api.download(`/support/attachments/${a.id}`, a.name).catch(onError)}>{a.name} </button>
        ))}</p>
      )}

      <form onSubmit={reply} className="reply-form">
        <Field label={internal ? 'Internal note (customers cannot see this)' : 'Reply to customer'} id="sr-body">
          <textarea id="sr-body" rows={3} maxLength={2000} value={text} onChange={(e) => setText(e.target.value)} />
        </Field>
        <label className="checkbox"><input type="checkbox" checked={internal} onChange={(e) => setInternal(e.target.checked)} /> Internal note</label>
        <button className="btn btn-primary small-btn" type="submit" disabled={text.trim().length < 2}>{internal ? 'Save note' : 'Send reply'}</button>
      </form>

      <div className="inline-form">
        <Field label="Status" id="su-status">
          <select id="su-status" value={status} onChange={(e) => setStatus(e.target.value)}>
            {STATUSES.map((s) => <option key={s} value={s}>{s.replace('_', ' ')}</option>)}
          </select>
        </Field>
        <Field label="Priority" id="su-prio">
          <select id="su-prio" value={priority} onChange={(e) => setPriority(e.target.value)}>
            {PRIORITIES.map((p) => <option key={p} value={p}>{p}</option>)}
          </select>
        </Field>
      </div>
      {closing && (
        <Field label="Final note for the customer (required, at least 10 characters)" id="su-note">
          <textarea id="su-note" rows={2} maxLength={2000} value={note} onChange={(e) => setNote(e.target.value)} />
        </Field>
      )}
      <div className="row-actions">
        <button className="btn btn-ghost-dark small-btn" onClick={() => update({ assign_to_me: true, status, priority })}>Assign to me</button>
        <button className="btn btn-primary small-btn" disabled={closing && note.trim().length < 10}
          onClick={() => update({ status, priority, note: closing ? note.trim() : undefined })}>Save changes</button>
      </div>
      {ticket.assignee && <p className="muted small">Assigned to {ticket.assignee}.</p>}
    </Card>
  );
}
