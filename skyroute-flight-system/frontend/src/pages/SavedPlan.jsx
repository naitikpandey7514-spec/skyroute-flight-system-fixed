import { useEffect, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { api } from '../services/api.js';
import { errorText } from '../components/admin/AdminUI.jsx';
import { money } from '../utils/format.js';

export default function SavedPlan() {
  const { id } = useParams();
  const navigate = useNavigate();
  const [plan, setPlan] = useState(null);
  const [error, setError] = useState('');

  useEffect(() => { api.trips.get(id).then(setPlan).catch((e) => setError(errorText(e))); }, [id]);

  const remove = async () => {
    if (!window.confirm('Delete this saved plan?')) return;
    try { await api.trips.remove(id); navigate('/explore'); } catch (e) { setError(errorText(e)); }
  };

  if (error) return <div className="container section"><div className="form-alert" role="alert">{error}</div></div>;
  if (!plan) return <div className="container section" role="status">Loading plan…</div>;

  return (
    <>
      <section className="page-hero compact">
        <div className="container">
          <Link className="link-btn light" to={`/explore/${plan.destination.slug}`}>← {plan.destination.name}</Link>
          <h1>{plan.title}</h1>
          <p className="muted-light">{plan.start_date} to {plan.end_date} · {plan.travellers} traveller(s) · {plan.budget_band} budget</p>
        </div>
      </section>
      <div className="container section dest-layout">
        <section className="card card-body dest-main">
          <h2 className="section-subtitle">Itinerary</h2>
          {plan.itinerary.map((d) => (
            <div className="day" key={d.day}>
              <h3 className="small-title">Day {d.day} · {d.date}</h3>
              <ul>{d.items.map((it, i) => <li key={i}><span className="muted small">{it.slot}: </span>{it.name}</li>)}</ul>
            </div>
          ))}
        </section>
        <aside className="card card-body planner">
          <h2 className="section-subtitle small-title">Estimate</h2>
          <p><strong>{money(plan.estimate.total.min)}</strong> to <strong>{money(plan.estimate.total.max)}</strong></p>
          <p className="muted small">{plan.estimate.basis}</p>
          <p className="muted small">{plan.not_bookable}</p>
          <button className="btn btn-danger btn-block" onClick={remove}>Delete plan</button>
        </aside>
      </div>
    </>
  );
}
