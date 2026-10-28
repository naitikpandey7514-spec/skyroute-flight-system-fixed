import { Link } from 'react-router-dom';

// Placeholder for any section that is not built yet. Its wording must stay accurate, so it names no phase.
export default function ComingSoon({ title, phase }) {
  return (
    <>
      <section className="page-hero">
        <div className="container">
          <span className="status-pill">{phase}</span>
          <h1 style={{ marginTop: '.75rem' }}>{title}</h1>
          <p style={{ opacity: .9, margin: 0 }}>{phase ? `Planned for ${phase}. ` : ''}This section is not implemented yet.</p>
        </div>
      </section>
      <div className="container section">
        <div className="card card-body" style={{ maxWidth: 640 }}>
          <p style={{ color: 'var(--muted)', marginTop: 0 }}>
            This page is a placeholder. You can still search for flights from the home page.
          </p>
          <Link className="btn btn-primary" to="/">Return to home</Link>
        </div>
      </div>
    </>
  );
}
