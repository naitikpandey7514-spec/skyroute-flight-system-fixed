import { Routes, Route } from 'react-router-dom';
import Layout from './components/Layout.jsx';
import ProtectedRoute from './components/ProtectedRoute.jsx';
import Home from './pages/Home.jsx';
import SearchResults from './pages/SearchResults.jsx';
import ComingSoon from './pages/ComingSoon.jsx';
import TravelServices from './pages/TravelServices.jsx';
import NotFound from './pages/NotFound.jsx';
import Login from './pages/auth/Login.jsx';
import Register from './pages/auth/Register.jsx';
import ForgotPassword from './pages/auth/ForgotPassword.jsx';
import ResetPassword from './pages/auth/ResetPassword.jsx';
import Profile from './pages/Profile.jsx';
import FlightDetails from './pages/FlightDetails.jsx';
import BookingFlow from './pages/BookingFlow.jsx';
import BookingDetails from './pages/BookingDetails.jsx';
import Payment from './pages/Payment.jsx';
import PrintTicket from './pages/PrintTicket.jsx';
import Verify from './pages/Verify.jsx';
import Notifications from './pages/Notifications.jsx';
import MyTrips from './pages/MyTrips.jsx';
import AdminLayout from './pages/admin/AdminLayout.jsx';
import FlightStatus from './pages/FlightStatus.jsx';
import RouteExplorer from './pages/RouteExplorer.jsx';
import Destinations from './pages/Destinations.jsx';
import DestinationDetail from './pages/DestinationDetail.jsx';
import SavedPlan from './pages/SavedPlan.jsx';
import Support from './pages/Support.jsx';
import TicketDetail from './pages/TicketDetail.jsx';
import AdminSupport from './pages/admin/AdminSupport.jsx';
import AdminDashboard from './pages/admin/AdminDashboard.jsx';
import AdminFlights from './pages/admin/AdminFlights.jsx';
import AdminFleet from './pages/admin/AdminFleet.jsx';
import AdminBookings from './pages/admin/AdminBookings.jsx';
import AdminPeople from './pages/admin/AdminPeople.jsx';
import AdminOperations from './pages/admin/AdminOperations.jsx';

export default function App() {
  return (
    <Routes>
      <Route element={<Layout />}>
        <Route path="/" element={<Home />} />
        <Route path="/search" element={<SearchResults />} />
        <Route path="/flights/:id" element={<FlightDetails />} />
        <Route path="/status" element={<FlightStatus />} />
        <Route path="/explore" element={<Destinations />} />
        <Route path="/explore/routes" element={<RouteExplorer />} />
        <Route path="/explore/:slug" element={<DestinationDetail />} />
        <Route path="/services" element={<TravelServices />} />
        <Route path="/support" element={<Support />} />

        <Route path="/verify/:reference/:token" element={<Verify />} />
        <Route path="/login" element={<Login />} />
        <Route path="/register" element={<Register />} />
        <Route path="/forgot-password" element={<ForgotPassword />} />
        <Route path="/reset-password" element={<ResetPassword />} />

        <Route element={<ProtectedRoute />}>
          <Route path="/book" element={<BookingFlow />} />
          <Route path="/bookings/:id" element={<BookingDetails />} />
          <Route path="/bookings/:id/pay" element={<Payment />} />
          <Route path="/bookings/:id/print" element={<PrintTicket />} />
          <Route path="/notifications" element={<Notifications />} />
          <Route path="/plans/:id" element={<SavedPlan />} />
          <Route path="/support/tickets/:id" element={<TicketDetail />} />
          <Route path="/profile" element={<Profile />} />
          <Route path="/trips" element={<MyTrips />} />
        </Route>

        <Route element={<ProtectedRoute role="staff" />}>
          <Route path="/admin" element={<AdminLayout />}>
            <Route index element={<AdminDashboard />} />
            <Route path="flights" element={<AdminFlights />} />
            <Route path="fleet" element={<AdminFleet />} />
            <Route path="bookings" element={<AdminBookings />} />
            <Route path="people" element={<ProtectedRoute role="admin" />}>
              <Route index element={<AdminPeople />} />
            </Route>
            <Route path="support" element={<AdminSupport />} />
            <Route path="operations" element={<AdminOperations />} />
          </Route>
        </Route>

        <Route path="*" element={<NotFound />} />
      </Route>
    </Routes>
  );
}
