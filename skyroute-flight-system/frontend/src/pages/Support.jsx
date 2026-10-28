import { useEffect, useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { api } from '../services/api.js';
import { useAuth } from '../context/AuthContext.jsx';
import ChatPanel from '../components/ChatPanel.jsx';
import { errorText } from '../components/admin/AdminUI.jsx';
import { dateIn } from '../utils/format.js';

const CATEGORIES = [
  ['refund', 'Refund'], ['cancellation', 'Cancellation'], ['payment_failure', 'Payment problem'],
  ['baggage', 'Baggage'], ['service', 'Service on board or at the airport'], ['flight_issue', 'Flight disruption'], ['other', 'Something else'],
];
const STATUS_LABEL = { open: 'Open', in_progress: 'In progress', awaiting_customer: 'Waiting for you', resolved: 'Resolved', rejected: 'Closed' };
const MAX_FILE = 2 * 1024 * 1024;

const readBase64 = (file) => new Promise((resolve, reject) => {
  const r = new FileReader();
  r.onload = () => resolve(String(r.result).split(',')[1] || '');
  r.onerror = () => reject(new Error('The file could not be read.'));
  r.readAsDataURL(file);
});

export default function Support() {
  const { isAuthenticated } = useAuth();
  const navigate = useNavigate();
  const [params] = useSearchParams();
  const [faq, setFaq] = useState([]);
  const [tickets, setTickets] = useState([]);
  const [bookings, setBookings] = useState([]);
  const [form, setForm] = useState({ category: 'refund', booking_id: params.get('booking') || '', subject: '', body: '' });
  const [file, setFile] = useState(null);
  const [errors, setErrors] = useState({});
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  useEffect(() => { api.support.faq().then(setFaq).catch(() => {}); }, []);
  useEffect(() => {
    if (!isAuthenticated) return;
    api.support.tickets().then(setTickets).catch(() => {});
    api.bookings.list({ period: 'all' }).then(setBookings).catch(() => {});
  }, [isAuthenticated]);

  const submit = async (e) => {
    e.preventDefault();
    const found = {};
    if (form.subject.trim().length < 5) found.subject = 'Subject must be at least 5 characters.';
    if (form.body.trim().length < 10) found.body = 'Describe the issue in at least 10 characters.';
    if (file && file.size > MAX_FILE) found.file = 'Attachments must be 2 MB or smaller.';
    if (file && !['image/jpeg', 'image/png', 'application/pdf'].includes(file.type)) found.file = 'Only JPG, PNG, or PDF files.';
    setErrors(found);
    setError('');
    if (Object.keys(found).length) return;

    setBusy(true);
    try {
      const ticket = await api.support.create({
        category: form.category, subject: form.subject.trim(), body: form.body.trim(),
        booking_id: form.booking_id ? Number(form.booking_id) : null,
      });
      if (file) {
        await api.support.attach(ticket.id, { filename: file.name, content_base64: await readBase64(file) });
      }
      navigate(`/support/tickets/${ticket.id}`);
    } catch (err) {
      setError(errorText(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <>
      <section className="page-hero compact">
        <div className="container">
          <h1>Customer support</h1>
          <p className="muted-light">Ask the assistant first, read the answers, or contact our team. This is a demo system.</p>
        </div>
      </section>

      <div className="container section support-layout">
        <div className="support-main">
          <section className="card card-body" aria-labelledby="ask-title">
            <h2 id="ask-title" className="section-subtitle">Ask the assistant</h2>
            <ChatPanel compact />
          </section>

          <section className="card card-body" aria-labelledby="faq-title">
            <h2 id="faq-title" className="section-subtitle">Common questions</h2>
            {faq.map((f) => (
              <details className="faq" key={f.id}>
                <summary>{f.question}</summary>
                <p>{f.answer}</p>
                {f.link && <Link to={f.link}>{f.link_label}</Link>}
              </details>
            ))}
          </section>
        </div>

        <aside className="support-side">
          <section className="card card-body" aria-labelledby="contact-title">
            <h2 id="contact-title" className="section-subtitle small-title">Contact our team</h2>
            {!isAuthenticated ? (
              <p className="muted">Log in to open a support request. We reply inside your account so you can follow it.</p>
            ) : (
              <form onSubmit={submit} noValidate>
                <div className="field stacked">
                  <label htmlFor="sp-cat">What is this about?</label>
                  <select id="sp-cat" value={form.category} onChange={(e) => setForm({ ...form, category: e.target.value })}>
                    {CATEGORIES.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
                  </select>
                </div>
                <div className="field stacked">
                  <label htmlFor="sp-booking">Booking (optional)</label>
                  <select id="sp-booking" value={form.booking_id} onChange={(e) => setForm({ ...form, booking_id: e.target.value })}>
                    <option value="">Not about a booking</option>
                    {bookings.map((b) => <option key={b.id} value={b.id}>{b.reference} · {b.legs[0]?.origin.iata_code}→{b.legs[0]?.destination.iata_code}</option>)}
                  </select>
                </div>
                <div className={`field stacked ${errors.subject ? 'has-error' : ''}`}>
                  <label htmlFor="sp-subject">Subject</label>
                  <input id="sp-subject" maxLength={160} value={form.subject} onChange={(e) => setForm({ ...form, subject: e.target.value })} aria-invalid={Boolean(errors.subject)} />
                  {errors.subject && <div className="field-error">{errors.subject}</div>}
                </div>
                <div className={`field stacked ${errors.body ? 'has-error' : ''}`}>
                  <label htmlFor="sp-body">What happened?</label>
                  <textarea id="sp-body" rows={5} maxLength={2000} value={form.body} onChange={(e) => setForm({ ...form, body: e.target.value })} aria-invalid={Boolean(errors.body)} />
                  {errors.body && <div className="field-error">{errors.body}</div>}
                </div>
                <div className={`field stacked ${errors.file ? 'has-error' : ''}`}>
                  <label htmlFor="sp-file">Attachment (optional, JPG, PNG, or PDF, up to 2 MB)</label>
                  <input id="sp-file" type="file" accept="image/jpeg,image/png,application/pdf" onChange={(e) => setFile(e.target.files?.[0] || null)} />
                  {errors.file && <div className="field-error">{errors.file}</div>}
                </div>
                {error && <div className="form-alert" role="alert">{error}</div>}
                <button className="btn btn-primary btn-block" type="submit" disabled={busy}>{busy ? 'Sending…' : 'Send request'}</button>
              </form>
            )}
          </section>

          {isAuthenticated && (
            <section className="card card-body" aria-labelledby="my-req">
              <h2 id="my-req" className="section-subtitle small-title">My requests</h2>
              {tickets.length === 0 && <p className="muted small">No requests yet.</p>}
              <ul className="ticket-list">
                {tickets.map((t) => (
                  <li key={t.id}>
                    <Link to={`/support/tickets/${t.id}`}><strong>{t.subject}</strong></Link>
                    <span className="muted small">{t.reference} · {STATUS_LABEL[t.status]} · {dateIn(t.updated_at, 'Asia/Kolkata')}</span>
                  </li>
                ))}
              </ul>
            </section>
          )}
        </aside>
      </div>
    </>
  );
}
