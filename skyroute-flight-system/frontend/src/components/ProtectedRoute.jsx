import { Navigate, Outlet, useLocation } from 'react-router-dom';
import { useAuth } from '../context/AuthContext.jsx';

// Route guard for the UI only. The API enforces the same rules on every request.
export default function ProtectedRoute({ role }) {
  const { user, status, isAdmin, isStaff } = useAuth();
  const location = useLocation();

  if (status === 'loading') {
    return <div className="container section" role="status">Loading your account…</div>;
  }
  if (!user) {
    return <Navigate to="/login" replace state={{ from: location.pathname + location.search }} />;
  }
  if ((role === 'admin' && !isAdmin) || (role === 'staff' && !isStaff)) {
    return <Navigate to="/" replace />;
  }
  return <Outlet />;
}
