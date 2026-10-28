import { Link } from 'react-router-dom';

export default function NotFound() {
  return (
    <div className="container section" style={{ textAlign: 'center' }}>
      <h1 className="section-title">Page not found</h1>
      <p style={{ color: 'var(--muted)' }}>The page you requested does not exist.</p>
      <Link className="btn btn-primary" to="/">Go to homepage</Link>
    </div>
  );
}
