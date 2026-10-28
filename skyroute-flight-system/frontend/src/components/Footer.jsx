import { Link } from 'react-router-dom';
import Logo from './Logo.jsx';

export default function Footer() {
  return (
    <footer className="site-footer">
      <div className="container">
        <div className="footer-grid">
          <div>
            <Logo />
            <p style={{ maxWidth: '36ch', marginTop: '.75rem' }}>
              SkyRoute is a demonstration flight management and travel platform built for academic use.
              It is not an airline and does not issue airline tickets.
            </p>
          </div>
          <div>
            <h4>Explore</h4>
            <ul>
              <li><Link to="/">Book Flights</Link></li>
              <li><Link to="/explore">Destinations</Link></li>
              <li><Link to="/status">Flight Status</Link></li>
            </ul>
          </div>
          <div>
            <h4>Help</h4>
            <ul>
              <li><Link to="/support">Customer Support</Link></li>
              <li><Link to="/trips">Manage Booking</Link></li>
              <li><Link to="/services">Travel Services</Link></li>
            </ul>
          </div>
          <div>
            <h4>Contact</h4>
            <ul>
              <li>support@skyroute.example</li>
              <li>+91 00000 00000 (placeholder)</li>
              <li>Ahmedabad, Gujarat, India</li>
            </ul>
          </div>
        </div>
        <div className="footer-bottom">
          <span>© {new Date().getFullYear()} SkyRoute. Demo project.</span>
          <span>Privacy Policy · Terms · Refund Policy</span>
        </div>
      </div>
    </footer>
  );
}
