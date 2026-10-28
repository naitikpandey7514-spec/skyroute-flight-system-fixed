import { useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import { CheckCircle2, CircleX } from 'lucide-react';
import { api } from '../services/api.js';
import { dateIn } from '../utils/format.js';

// Public page. Shows only what a verifier needs: status, route, and masked passenger names.
export default function Verify() {
  const { reference, token } = useParams();
  const [state, setState] = useState({ loading: true, data: null, error: '' });

  useEffect(() => {
    api.verify(reference, token)
      .then((data) => setState({ loading: false, data, error: '' }))
      .catch((err) => setState({ loading: false, data: null, error: err.message }));
  }, [reference, token]);

  if (state.loading) return <div className="container section" role="status">Checking booking…</div>;

  const d = state.data;
  return (
    <div className="container section">
      <div className="card card-body verify-card">
        {state.error || !d ? (
          <>
            <CircleX size={36} className="verify-icon bad" />
            <h1 className="section-title">Could not verify</h1>
            <p className="muted">{state.error || 'This booking could not be verified.'}</p>
          </>
        ) : (
          <>
            {d.valid ? <CheckCircle2 size={36} className="verify-icon good" /> : <CircleX size={36} className="verify-icon bad" />}
            <h1 className="section-title">{d.valid ? 'Booking confirmed' : 'Not confirmed'}</h1>
            <p className="muted">{d.message}</p>
            <p><strong>Reference:</strong> {d.reference} · <strong>Status:</strong> {d.status}</p>
            <h2 className="small-title">Itinerary</h2>
            <ul className="verify-list">
              {d.legs.map((l) => (
                <li key={`${l.leg}-${l.flight_number}`}>
                  {l.flight_number} · {l.route} · {dateIn(l.departure_local, 'Asia/Kolkata')}
                </li>
              ))}
            </ul>
            <h2 className="small-title">Passengers</h2>
            <p>{d.passengers.join(', ')}</p>
            <p className="muted small">Demo verification only. This is not an airline check-in or a boarding pass.</p>
          </>
        )}
      </div>
    </div>
  );
}
