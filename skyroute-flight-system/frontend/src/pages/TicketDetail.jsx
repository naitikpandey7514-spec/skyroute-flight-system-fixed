import { useEffect, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { ArrowLeft, Paperclip } from 'lucide-react';
import { api } from '../services/api.js';
import { errorText } from '../components/admin/AdminUI.jsx';
import { dateIn, timeIn } from '../utils/format.js';

const MAX_FILE = 2 * 1024 * 1024;
const STATUS_LABEL = { open: 'Open', in_progress: 'In progress', awaiting_customer: 'Waiting for you', resolved: 'Resolved', rejected: 'Closed' };

export default function TicketDetail() {
  const { id } = useParams();
  const [t, setT] = useState(null);
  const [error, setError] = useState('');
  const [text, setText] = useState('');
  const [busy, setBusy] = useState(false);

  const load = () => api.support.get(id).then((d) => { setT(d); setError(''); }).catch((e) => setError(errorText(e)));
  useEffect(() => { load(); }, [id]); // eslint-disable-line react-hooks/exhaustive-deps

  const reply = async (e) => {
    e.preventDefault();
    setBusy(true);
    setError('');
    try { await api.support.reply(id, text.trim()); setText(''); await load(); } catch (err) { setError(errorText(err)); } finally { setBusy(false); }
  };

  const attach = async (e) => {
    const file = e.target.files?.[0];
    e.target.value = '';
    if (!file) return;
    if (file.size > MAX_FILE) { setError('Attachments must be 2 MB or smaller.'); return; }
    setBusy(true);
    try {
      const base64 = await new Promise((resolve, reject) => {
        const r = new FileReader();
        r.onload = () => resolve(String(r.result).split(',')[1] || '');
        r.onerror = () => reject(new Error('The file could not be read.'));
        r.readAsDataURL(file);
      });
      await api.support.attach(id, { filename: file.name, content_base64: base64 });
      await load();
    } catch (err) { setError(errorText(err)); } finally { setBusy(false); }
  };

  if (error && !t) return <div className="container section"><div className="form-alert" role="alert">{error}</div></div>;
  if (!t) return <div className="container section" role="status">Loading request…</div>;

  return (
    <>
      <section className="page-hero compact">
        <div className="container">
          <Link className="link-btn light" to="/support"><ArrowLeft size={16} /> Support</Link>
          <h1>{t.subject}</h1>
          <p className="muted-light">{t.reference} · {STATUS_LABEL[t.status]}{t.booking_reference ? ` · booking ${t.booking_reference}` : ''}</p>
        </div>
      </section>

      <div className="container section ticket-layout">
        <section className="card card-body">
          <p className="muted small">{t.status_note}</p>
          {!t.closed && t.status !== 'resolved' && (
            <p className="muted small">We aim to reply within 24 hours. Due {dateIn(t.due_at, 'Asia/Kolkata')} at {timeIn(t.due_at, 'Asia/Kolkata')}.</p>
          )}
          {error && <div className="form-alert" role="alert">{error}</div>}

          <ol className="thread" aria-label="Messages">
            {t.messages.map((m) => (
              <li key={m.id} className={`msg ${m.author_type}`}>
                <div className="msg-meta small"><strong>{m.author}</strong> · {dateIn(m.created_at, 'Asia/Kolkata')} {timeIn(m.created_at, 'Asia/Kolkata')}</div>
                <p>{m.body}</p>
              </li>
            ))}
          </ol>

          {t.attachments.length > 0 && (
            <div className="attachments">
              <h2 className="small-title">Attachments</h2>
              <ul>
                {t.attachments.map((a) => (
                  <li key={a.id}>
                    <button className="link-btn" onClick={() => api.download(`/support/attachments/${a.id}`, a.name).catch((e) => setError(errorText(e)))}>
                      <Paperclip size={14} /> {a.name}
                    </button>
                    <span className="muted small"> · {Math.round(a.size_bytes / 1024)} KB</span>
                  </li>
                ))}
              </ul>
            </div>
          )}

          {t.closed ? (
            <div className="form-success" role="status">This request is closed. Open a new request if you need more help.</div>
          ) : (
            <>
              <form onSubmit={reply} className="reply-form">
                <label htmlFor="reply-body" className="small-title">Reply</label>
                <textarea id="reply-body" rows={4} maxLength={2000} value={text} onChange={(e) => setText(e.target.value)} />
                <div className="step-actions">
                  <label className="btn btn-ghost-dark small-btn file-btn">
                    <Paperclip size={14} /> Attach file
                    <input type="file" accept="image/jpeg,image/png,application/pdf" onChange={attach} hidden disabled={busy} />
                  </label>
                  <button className="btn btn-primary" type="submit" disabled={busy || text.trim().length < 2}>{busy ? 'Sending…' : 'Send reply'}</button>
                </div>
              </form>
            </>
          )}
        </section>

        <aside className="card card-body">
          <h2 className="section-subtitle small-title">Details</h2>
          <dl className="payment-facts">
            <dt>Status</dt><dd>{STATUS_LABEL[t.status]}</dd>
            <dt>Category</dt><dd>{t.category.replace('_', ' ')}</dd>
            <dt>Priority</dt><dd>{t.priority}</dd>
            <dt>Opened</dt><dd>{dateIn(t.created_at, 'Asia/Kolkata')}</dd>
          </dl>
        </aside>
      </div>
    </>
  );
}
