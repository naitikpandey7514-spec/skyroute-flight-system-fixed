import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { api } from '../services/api.js';
import { dateIn } from '../utils/format.js';

export default function Notifications() {
  const [items, setItems] = useState(null);
  const [error, setError] = useState('');

  const load = () => api.notifications.list().then(setItems).catch((err) => setError(err.message));
  useEffect(() => { load(); }, []);

  const markRead = async (id) => {
    try { await api.notifications.read(id); await load(); } catch (err) { setError(err.message); }
  };

  return (
    <>
      <section className="page-hero compact">
        <div className="container"><h1>Notifications</h1><p className="muted-light">Booking and payment updates for your account.</p></div>
      </section>
      <div className="container section" style={{ maxWidth: 760 }}>
        {error && <div className="form-alert" role="alert">{error}</div>}
        {items === null ? <p className="muted" role="status">Loading…</p> : items.length === 0 ? (
          <div className="card card-body"><p className="muted">No notifications yet.</p></div>
        ) : (
          <ul className="notif-list">
            {items.map((n) => (
              <li key={n.id} className={`card card-body notif ${n.read ? '' : 'unread'}`}>
                <div>
                  <strong>{n.title}</strong>
                  <p className="muted small">{n.body}</p>
                  <span className="muted small">{dateIn(n.created_at, 'Asia/Kolkata')}</span>
                  {n.booking_id && <> · <Link to={`/bookings/${n.booking_id}`}>View booking</Link></>}
                </div>
                {!n.read && <button className="btn btn-ghost-dark" onClick={() => markRead(n.id)}>Mark read</button>}
              </li>
            ))}
          </ul>
        )}
      </div>
    </>
  );
}
