import { Link } from 'react-router-dom';
import { Car, Headphones, Hotel, Luggage, Plane, ShieldCheck } from 'lucide-react';

// Each service either links to a working feature or says plainly that it is not available in this demo.
const SERVICES = [
  { icon: Plane, title: 'Flights', text: 'Search, compare, and book demo flights with seat selection.', href: '/', action: 'Search flights', available: true },
  { icon: Luggage, title: 'Baggage details', text: 'Check-in and cabin allowances are shown for every fare on the flight page.', href: '/', action: 'Search flights', available: true },
  { icon: Headphones, title: 'Customer support', text: 'Ask the assistant, or open a request for our team to follow up.', href: '/support', action: 'Get help', available: true },
  { icon: Hotel, title: 'Hotels', text: 'Not available in this demo. SkyRoute does not book accommodation.', available: false },
  { icon: Car, title: 'Airport transfers', text: 'Not available in this demo. No transfer provider is connected.', available: false },
  { icon: ShieldCheck, title: 'Travel insurance', text: 'Not available in this demo. No insurance provider is connected.', available: false },
];

export default function TravelServices() {
  return (
    <>
      <section className="page-hero">
        <div className="container">
          <span className="status-pill">Demo</span>
          <h1 style={{ marginTop: '.75rem' }}>Travel services</h1>
          <p style={{ opacity: .9, margin: 0 }}>What you can do on SkyRoute today, and what is not available in this demo.</p>
        </div>
      </section>

      <div className="container section">
        <div className="grid-3">
          {SERVICES.map(({ icon: Icon, title, text, href, action, available }) => (
            <article className="card card-body service-card" key={title}>
              <div className="icon-tile" style={available ? undefined : { background: 'var(--line)', color: 'var(--muted)' }}>
                <Icon size={22} />
              </div>
              <h2 style={{ fontSize: '1.05rem', margin: '0 0 .3rem', color: 'var(--navy-900)' }}>{title}</h2>
              <p style={{ margin: '0 0 .9rem', color: 'var(--muted)' }}>{text}</p>
              {available ? (
                <Link className="btn btn-primary small-btn" to={href}>{action}</Link>
              ) : (
                <span className="status-pill" style={{ background: 'var(--line)', color: 'var(--muted)' }}>Not available</span>
              )}
            </article>
          ))}
        </div>
        <p className="muted small" style={{ marginTop: '1.5rem' }}>
          Nothing on this page makes a real booking or sells a real service. Need something else? <Link to="/support">Contact our team</Link>.
        </p>
      </div>
    </>
  );
}
