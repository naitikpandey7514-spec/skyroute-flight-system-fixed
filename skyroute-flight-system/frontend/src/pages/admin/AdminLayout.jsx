import { NavLink, Outlet } from 'react-router-dom';
import { Activity, IdCard, LayoutDashboard, LifeBuoy, PlaneTakeoff, Ticket, Users, Wrench } from 'lucide-react';
import { useAuth } from '../../context/AuthContext.jsx';

const NAV = [
  { to: '/admin', label: 'Dashboard', icon: LayoutDashboard, end: true },
  { to: '/admin/flights', label: 'Flights', icon: PlaneTakeoff },
  { to: '/admin/fleet', label: 'Fleet & airports', icon: Wrench },
  { to: '/admin/bookings', label: 'Bookings & changes', icon: Ticket },
  { to: '/admin/people', label: 'Users & crew', icon: Users, adminOnly: true },
  { to: '/admin/support', label: 'Support queue', icon: LifeBuoy },
  { to: '/admin/operations', label: 'Operations & audit', icon: Activity },
];

// Staff portal shell. The API enforces every permission; hidden links are a convenience only.
export default function AdminLayout() {
  const { user, isAdmin } = useAuth();
  return (
    <div className="admin-shell">
      <aside className="admin-sidebar" aria-label="Admin navigation">
        <div className="admin-brand">SkyRoute <span>Staff</span></div>
        <nav>
          {NAV.filter((n) => !n.adminOnly || isAdmin).map(({ to, label, icon: Icon, end }) => (
            <NavLink key={to} to={to} end={end} className="admin-nav-link">
              <Icon size={18} /> {label}
            </NavLink>
          ))}
        </nav>
        <div className="admin-role">
          <IdCard size={16} /> {user?.full_name}
          <span className="badge-status">{user?.role}</span>
        </div>
        <p className="admin-note">Demo staff portal. Every change is audited. Real airline operations data is not used.</p>
      </aside>
      <div className="admin-main">
        <Outlet />
      </div>
    </div>
  );
}
