import { useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { BadgeCheck, Headphones, Lock, Plane, RefreshCw, ShieldCheck, Compass, Hotel, Car, Luggage, Mail, Sparkles, Tag } from 'lucide-react';
import FlightSearchPanel from '../components/FlightSearchPanel.jsx';

const FEATURES = [
  { icon: Tag, title: 'Best Price Guarantee', text: 'Compare simulated fares side by side' },
  { icon: Headphones, title: '24/7 Customer Support', text: 'AI assistant and human escalation (Phase 10)' },
  { icon: Lock, title: 'Secure Booking', text: 'Server-side pricing and validation' },
  { icon: RefreshCw, title: 'Flexible Options', text: 'Cancellation and reschedule rules shown upfront' },
];

const DESTINATIONS = [
  { code: 'GOI', name: 'Goa', region: 'India', gradient: 'linear-gradient(160deg,#0ea5e9,#0c4a6e)' },
  { code: 'SXR', name: 'Srinagar', region: 'Jammu & Kashmir', gradient: 'linear-gradient(160deg,#64748b,#1e293b)' },
  { code: 'JAI', name: 'Jaipur', region: 'Rajasthan', gradient: 'linear-gradient(160deg,#f59e0b,#9a3412)' },
  { code: 'VNS', name: 'Varanasi', region: 'Uttar Pradesh', gradient: 'linear-gradient(160deg,#fb923c,#7c2d12)' },
  { code: 'COK', name: 'Kochi', region: 'Kerala', gradient: 'linear-gradient(160deg,#14b8a6,#134e4a)' },
  { code: 'DXB', name: 'Dubai', region: 'UAE', gradient: 'linear-gradient(160deg,#38bdf8,#1b3d80)' },
  { code: 'SIN', name: 'Singapore', region: 'Singapore', gradient: 'linear-gradient(160deg,#818cf8,#312e81)' },
  { code: 'LHR', name: 'London', region: 'United Kingdom', gradient: 'linear-gradient(160deg,#334155,#0f172a)' },
];

const ROUTES = [
  { from: 'DEL', to: 'BOM', fromCity: 'Delhi', toCity: 'Mumbai' },
  { from: 'BLR', to: 'MAA', fromCity: 'Bengaluru', toCity: 'Chennai' },
  { from: 'AMD', to: 'DEL', fromCity: 'Ahmedabad', toCity: 'Delhi' },
  { from: 'HYD', to: 'CCU', fromCity: 'Hyderabad', toCity: 'Kolkata' },
];

const SERVICES = [
  { icon: Plane, title: 'Flight Booking', text: 'Search, compare, and book with seat selection.' },
  { icon: Hotel, title: 'Hotels', text: 'Coming in a later phase; not yet available.' },
  { icon: Car, title: 'Airport Transfers', text: 'Coming in a later phase; not yet available.' },
  { icon: Luggage, title: 'Extra Baggage', text: 'Shown in fare breakdown once configured.' },
];

const FAQS = [
  { q: 'Is SkyRoute a real airline?', a: 'No. SkyRoute is an academic demonstration platform. Flights, fares, and payments are simulated and tickets are not valid for travel.' },
  { q: 'How are fares calculated?', a: 'Fares are computed on the PHP backend from fare rules, taxes, and seat charges. The browser never sets the final price.' },
  { q: 'Can I change my airport search?', a: 'Yes. You can search by city, airport name, IATA code, or state, and swap origin and destination at any time.' },
  { q: 'What payment methods are supported?', a: 'UPI, debit and credit cards, net banking, and wallets, in demo mode only, until a real gateway is configured.' },
];

const TESTIMONIALS = [
  { text: 'The search filters were quick to use and the layout was clear on my phone.', who: 'Demo traveller, Pune' },
  { text: 'Seat map and fare breakdown made the choice easy before paying.', who: 'Demo traveller, Kochi' },
];

export default function Home() {
  const navigate = useNavigate();
  const [email, setEmail] = useState('');
  const [emailErr, setEmailErr] = useState('');
  const [subMsg, setSubMsg] = useState('');

  const subscribe = (e) => {
    e.preventDefault();
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) { setEmailErr('Enter a valid email address.'); setSubMsg(''); return; }
    setEmailErr('');
    // Persistence arrives with the notifications/newsletter endpoint in a later phase.
    setSubMsg('Thanks! Subscription is simulated in this build and was not saved to a mailing list.');
    setEmail('');
  };

  const quickSearch = (to) => navigate(`/?to=${to}`);

  return (
    <>
      <section className="hero" aria-labelledby="hero-title">
        <Plane className="hero-plane" size={520} color="#fff" strokeWidth={0.6} aria-hidden="true" />
        <div className="container" style={{ position: 'relative' }}>
          <p className="hero-eyebrow">✈ &nbsp;Your journey begins here&nbsp; ✈</p>
          <h1 id="hero-title">Your Journey Begins with SkyRoute.</h1>
          <p className="lead">Discover destinations, compare fares, book your flight, and travel with confidence.</p>
        </div>
      </section>

      <div className="container search-wrap">
        <FlightSearchPanel />
        <div className="feature-strip">
          {FEATURES.map(({ icon: Icon, title, text }) => (
            <div className="feature" key={title}>
              <div className="feature-icon"><Icon size={20} /></div>
              <div><strong>{title}</strong><span>{text}</span></div>
            </div>
          ))}
        </div>
      </div>

      <section className="section container" aria-labelledby="promo-title">
        <h2 id="promo-title" className="section-title">Offers & Featured Routes</h2>
        <p className="section-sub">Demo offers only. Prices are illustrative estimates, not real airline fares.</p>
        <div className="grid-3">
          <div className="promo promo-dubai">
            <span className="badge">Popular destination</span>
            <h3>Dubai</h3>
            <span className="note">United Arab Emirates</span>
            <div className="price">From ₹ 24,999 <small style={{ fontSize: '.8rem' }}>demo estimate</small></div>
            <button className="btn btn-light" onClick={() => quickSearch('DXB')}>Search Dubai</button>
          </div>
          <div className="promo promo-singapore">
            <span className="badge">Best deals</span>
            <h3>Singapore</h3>
            <span className="note">Singapore</span>
            <div className="price">From ₹ 19,499 <small style={{ fontSize: '.8rem' }}>demo estimate</small></div>
            <button className="btn btn-light" onClick={() => quickSearch('SIN')}>Search Singapore</button>
          </div>
          <div className="promo promo-offer">
            <span className="badge"><Sparkles size={12} style={{ verticalAlign: '-2px' }} /> Newsletter</span>
            <h3>Get travel updates</h3>
            <span className="note">Route ideas and demo offers, delivered by email.</span>
            <form className="newsletter" onSubmit={subscribe} noValidate>
              <label htmlFor="nl-email" style={{ position: 'absolute', left: -9999 }}>Email address</label>
              <input id="nl-email" type="email" placeholder="Enter your email" value={email}
                onChange={(e) => setEmail(e.target.value)} aria-invalid={Boolean(emailErr)} />
              <button className="btn btn-light" type="submit"><Mail size={16} /></button>
            </form>
            {emailErr && <div className="note" style={{ color: '#fecaca' }}>{emailErr}</div>}
            {subMsg && <div className="note">{subMsg}</div>}
          </div>
        </div>
      </section>

      <section className="section container" aria-labelledby="dest-title">
        <h2 id="dest-title" className="section-title">Popular Destinations</h2>
        <p className="section-sub">Pick a destination to search flights. Images are replaced by colour panels until licensed photography is added.</p>
        <div className="grid-4">
          {DESTINATIONS.map((d) => (
            <button key={d.code} className="dest-card" onClick={() => quickSearch(d.code)} style={{ border: 0, padding: 0, textAlign: 'left', cursor: 'pointer' }}
              aria-label={`Search flights to ${d.name}`}>
              <div className="dest-bg" style={{ background: d.gradient }} />
              <div className="dest-info">
                <h3>{d.name}</h3>
                <p>{d.region} · {d.code}</p>
              </div>
            </button>
          ))}
        </div>
      </section>

      <section className="section container" aria-labelledby="routes-title">
        <div className="grid-3" style={{ alignItems: 'start' }}>
          <div className="card card-body" style={{ gridColumn: 'span 2' }}>
            <h2 id="routes-title" className="section-title" style={{ fontSize: '1.4rem' }}>Recommended Routes</h2>
            {ROUTES.map((r) => (
              <div className="route-row" key={`${r.from}-${r.to}`}>
                <div className="route-codes">{r.from} → {r.to}<small>{r.fromCity} to {r.toCity}</small></div>
                <Link className="btn btn-ghost" style={{ color: 'var(--navy-800)', borderColor: 'var(--line)' }}
                  to={`/?from=${r.from}&to=${r.to}`}>Search</Link>
              </div>
            ))}
          </div>
          <div className="card card-body">
            <h3 style={{ marginTop: 0, color: 'var(--navy-900)' }}>Why choose SkyRoute?</h3>
            <ul style={{ paddingLeft: '1.1rem', color: 'var(--muted)', margin: 0, display: 'grid', gap: '.5rem' }}>
              <li>Transparent fare breakdowns</li>
              <li>Clear cancellation and refund rules</li>
              <li>Secure, server-validated booking</li>
              <li>Accessible on mobile and desktop</li>
            </ul>
          </div>
        </div>
      </section>

      <section className="section container" aria-labelledby="services-title">
        <h2 id="services-title" className="section-title">Travel Services</h2>
        <p className="section-sub">Only flight booking is available in this build. Other services are marked as upcoming.</p>
        <div className="grid-4">
          {SERVICES.map(({ icon: Icon, title, text }) => (
            <div className="card card-body service-card" key={title}>
              <div className="icon-tile"><Icon size={22} /></div>
              <h3>{title}</h3>
              <p>{text}</p>
            </div>
          ))}
        </div>
      </section>

      <section className="section container" aria-labelledby="why-title">
        <h2 id="why-title" className="section-title">Built for trust</h2>
        <div className="grid-3">
          {[
            { icon: ShieldCheck, t: 'Server-side pricing', d: 'Final fares are calculated and validated by the backend.' },
            { icon: BadgeCheck, t: 'Clearly labelled demo data', d: 'Simulated flights and payments are always identified.' },
            { icon: Compass, t: 'Verified airport data', d: 'Airports stored in PostgreSQL with IATA codes and coordinates.' },
          ].map(({ icon: Icon, t, d }) => (
            <div className="card card-body" key={t}>
              <div className="icon-tile"><Icon size={22} /></div>
              <h3 style={{ margin: '0 0 .3rem', color: 'var(--navy-900)' }}>{t}</h3>
              <p style={{ margin: 0, color: 'var(--muted)' }}>{d}</p>
            </div>
          ))}
        </div>
      </section>

      <section className="section container" aria-labelledby="testi-title">
        <h2 id="testi-title" className="section-title">What travellers say</h2>
        <div className="grid-3">
          {TESTIMONIALS.map((t) => (
            <figure className="card card-body quote" key={t.who} style={{ margin: 0 }}>
              <span className="quote-tag">Demo content</span>
              <p>“{t.text}”</p>
              <footer>— {t.who}</footer>
            </figure>
          ))}
        </div>
      </section>

      <section className="section container" aria-labelledby="faq-title" style={{ maxWidth: 860 }}>
        <h2 id="faq-title" className="section-title">Frequently asked questions</h2>
        {FAQS.map((f) => (
          <details className="faq" key={f.q}>
            <summary>{f.q}</summary>
            <p>{f.a}</p>
          </details>
        ))}
      </section>

      <section className="container" style={{ textAlign: 'center', padding: '1rem 0 0' }}>
        <p style={{ color: 'var(--muted)', display: 'flex', gap: 8, justifyContent: 'center', alignItems: 'center' }}>
          <Plane size={16} /> Ready to explore? Start with a search above.
        </p>
      </section>
    </>
  );
}
