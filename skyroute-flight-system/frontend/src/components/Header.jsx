import { useEffect, useRef, useState } from 'react';
import { Link, NavLink, useNavigate } from 'react-router-dom';
import { Bell, ChevronDown, LogOut, Menu, Plane, ShieldCheck, User, Users, X } from 'lucide-react';
import Logo from './Logo.jsx';
import { useAuth } from '../context/AuthContext.jsx';

const NAV = [
  { to: '/', label: 'Home', end: true },
  { to: '/', label: 'Book Flights', end: true },
  { to: '/status', label: 'Flight Status' },
  { to: '/explore', label: 'Explore Destinations' },
  { to: '/trips', label: 'My Trips' },
  { to: '/services', label: 'Travel Services' },
  { to: '/support', label: 'Support' },
];

export default function Header() {
  const [open, setOpen] = useState(false);
  const [menuOpen, setMenuOpen] = useState(false);
  const menuRef = useRef(null);
  const navigate = useNavigate();
  const { user, status, isStaff, logout } = useAuth();

  useEffect(() => {
    const onPointer = (e) => { if (menuRef.current && !menuRef.current.contains(e.target)) setMenuOpen(false); };
    const onKey = (e) => { if (e.key === 'Escape') setMenuOpen(false); };
    document.addEventListener('mousedown', onPointer);
    document.addEventListener('keydown', onKey);
    return () => {
      document.removeEventListener('mousedown', onPointer);
      document.removeEventListener('keydown', onKey);
    };
  }, []);

  const closeAll = () => { setMenuOpen(false); setOpen(false); };

  const handleLogout = async () => {
    closeAll();
    await logout();
    navigate('/');
  };

  const initials = user?.full_name
    ? user.full_name.split(' ').filter(Boolean).slice(0, 2).map((p) => p[0]).join('').toUpperCase()
    : '';

  return (
    <header className="site-header">
      <div className="container header-inner">
        <Link to="/"><Logo /></Link>
        <nav aria-label="Primary">
          <ul className="nav-links">
            {NAV.map((item) => (
              <li key={item.label}>
                <NavLink to={item.to} end={item.end}>{item.label}</NavLink>
              </li>
            ))}
          </ul>
        </nav>

        <div className="header-actions">
          {status === 'ready' && !user && (
            <>
              <Link className="btn btn-ghost" to="/login">Log in</Link>
              <Link className="btn btn-light" to="/register">Register</Link>
            </>
          )}
          {user && (
            <div className="account" ref={menuRef}>
              <button
                className="account-btn"
                aria-haspopup="menu"
                aria-expanded={menuOpen}
                onClick={() => setMenuOpen((v) => !v)}
              >
                <span className="avatar" aria-hidden="true">{initials}</span>
                <span className="account-name">{user.full_name.split(' ')[0]}</span>
                <ChevronDown size={16} aria-hidden="true" />
              </button>
              {menuOpen && (
                <div className="account-menu" role="menu">
                  <Link role="menuitem" to="/profile" onClick={closeAll}><User size={16} /> My profile</Link>
                  <Link role="menuitem" to="/profile?tab=passengers" onClick={closeAll}><Users size={16} /> Saved passengers</Link>
                  <Link role="menuitem" to="/trips" onClick={closeAll}><Plane size={16} /> My trips</Link>
                  <Link role="menuitem" to="/notifications" onClick={closeAll}><Bell size={16} /> Notifications</Link>
                  {isStaff && (
                    <Link role="menuitem" to="/admin" onClick={closeAll}><ShieldCheck size={16} /> Admin portal</Link>
                  )}
                  <button role="menuitem" onClick={handleLogout}><LogOut size={16} /> Log out</button>
                </div>
              )}
            </div>
          )}
          <button
            className="menu-toggle"
            aria-label={open ? 'Close menu' : 'Open menu'}
            aria-expanded={open}
            onClick={() => setOpen((v) => !v)}
          >
            {open ? <X /> : <Menu />}
          </button>
        </div>
      </div>

      <nav className={`mobile-nav ${open ? 'open' : ''}`} aria-label="Mobile">
        <ul>
          {NAV.map((item) => (
            <li key={item.label}><Link to={item.to} onClick={closeAll}>{item.label}</Link></li>
          ))}
          {!user && status === 'ready' && (
            <>
              <li><Link to="/login" onClick={closeAll}>Log in</Link></li>
              <li><Link to="/register" onClick={closeAll}>Register</Link></li>
            </>
          )}
          {user && (
            <>
              <li><Link to="/profile" onClick={closeAll}>My profile</Link></li>
              {isStaff && <li><Link to="/admin" onClick={closeAll}>Admin portal</Link></li>}
              <li><button className="mobile-logout" onClick={handleLogout}>Log out</button></li>
            </>
          )}
        </ul>
      </nav>
    </header>
  );
}
