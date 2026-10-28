<?php
declare(strict_types=1);

use SkyRoute\Controllers\AirportController;
use SkyRoute\Controllers\AdminBookingController;
use SkyRoute\Controllers\AdminFleetController;
use SkyRoute\Controllers\AdminFlightController;
use SkyRoute\Controllers\AdminOpsController;
use SkyRoute\Controllers\AdminPeopleController;
use SkyRoute\Controllers\AdminSupportController;
use SkyRoute\Controllers\SupportController;
use SkyRoute\Controllers\AuthController;
use SkyRoute\Controllers\ExploreController;
use SkyRoute\Controllers\BookingController;
use SkyRoute\Controllers\FlightController;
use SkyRoute\Controllers\NotificationController;
use SkyRoute\Controllers\PaymentController;
use SkyRoute\Controllers\TicketController;
use SkyRoute\Controllers\TripController;
use SkyRoute\Controllers\ProfileController;
use SkyRoute\Controllers\SystemController;
use SkyRoute\Core\Router;

// Route table. Every endpoint documented in docs/API_DOCUMENTATION.md must be registered here.
// Literal paths must be registered before parameterised ones (e.g. /flights/search before /flights/{id}).
$router = new Router();

$router->get('/api/health', [SystemController::class, 'health']);

$router->get('/api/airports', [AirportController::class, 'index']);
$router->get('/api/airports/{id}', [AirportController::class, 'show']);

// Flights
$router->get('/api/flights/search', [FlightController::class, 'search']);
$router->get('/api/flights/{id}/seats', [FlightController::class, 'seats']);
$router->get('/api/flights/{id}', [FlightController::class, 'show']);

// Bookings
$router->post('/api/bookings/quote', [BookingController::class, 'quote']);
$router->post('/api/bookings', [BookingController::class, 'create']);
$router->get('/api/bookings', [BookingController::class, 'index']);
$router->get('/api/bookings/{id}', [BookingController::class, 'show']);
$router->post('/api/bookings/{id}/release', [BookingController::class, 'release']);

// Payments (DEMO), e-tickets, verification, notifications
$router->post('/api/payments', [PaymentController::class, 'create']);
$router->post('/api/payments/demo-process', [PaymentController::class, 'process']);
$router->get('/api/payments/{id}', [PaymentController::class, 'show']);
$router->get('/api/bookings/{id}/ticket', [TicketController::class, 'ticket']);
$router->get('/api/bookings/{id}/receipt', [TicketController::class, 'receipt']);
$router->get('/api/verify/{reference}/{token}', [TicketController::class, 'verify']);
$router->get('/api/notifications', [NotificationController::class, 'index']);
$router->post('/api/notifications/{id}/read', [NotificationController::class, 'read']);

// My trips: cancellations, simulated refunds, reschedule requests
$router->post('/api/bookings/{id}/cancellation/quote', [TripController::class, 'cancelQuote']);
$router->post('/api/bookings/{id}/cancel', [TripController::class, 'cancel']);
$router->get('/api/bookings/{id}/change-requests', [TripController::class, 'changes']);
$router->post('/api/bookings/{id}/change-requests/quote', [TripController::class, 'changeQuote']);
$router->post('/api/bookings/{id}/change-requests', [TripController::class, 'changeCreate']);
$router->post('/api/change-requests/{id}/withdraw', [TripController::class, 'changeWithdraw']);
$router->get('/api/refunds/{id}', [TripController::class, 'refund']);

// Admin portal (role-protected; each handler enforces its role list)
$router->get('/api/admin/dashboard', [AdminOpsController::class, 'dashboard']);
$router->get('/api/admin/operations', [AdminOpsController::class, 'operations']);
$router->get('/api/admin/audit-logs', [AdminOpsController::class, 'audit']);

$router->get('/api/admin/flights', [AdminFlightController::class, 'index']);
$router->post('/api/admin/flights', [AdminFlightController::class, 'create']);
$router->get('/api/admin/flights/{id}', [AdminFlightController::class, 'show']);
$router->put('/api/admin/flights/{id}', [AdminFlightController::class, 'update']);
$router->post('/api/admin/flights/{id}/status', [AdminFlightController::class, 'status']);
$router->post('/api/admin/flights/{id}/cancel', [AdminFlightController::class, 'cancel']);
$router->put('/api/admin/flights/{id}/fares/{cabin}', [AdminFlightController::class, 'fare']);

$router->get('/api/admin/aircraft', [AdminFleetController::class, 'aircraftIndex']);
$router->post('/api/admin/aircraft', [AdminFleetController::class, 'aircraftStore']);
$router->put('/api/admin/aircraft/{id}', [AdminFleetController::class, 'aircraftUpdate']);
$router->post('/api/admin/aircraft/{id}/maintenance', [AdminFleetController::class, 'maintenance']);
$router->get('/api/admin/airports', [AdminFleetController::class, 'airportsIndex']);
$router->post('/api/admin/airports', [AdminFleetController::class, 'airportStore']);
$router->put('/api/admin/airports/{id}', [AdminFleetController::class, 'airportUpdate']);
$router->get('/api/admin/fare-classes', [AdminFleetController::class, 'fareClassesIndex']);
$router->put('/api/admin/fare-classes/{id}', [AdminFleetController::class, 'fareClassUpdate']);

$router->get('/api/admin/bookings', [AdminBookingController::class, 'index']);
$router->get('/api/admin/bookings/{id}', [AdminBookingController::class, 'show']);
$router->get('/api/admin/change-requests', [AdminBookingController::class, 'changes']);
$router->post('/api/admin/change-requests/{id}/approve', [AdminBookingController::class, 'approve']);
$router->post('/api/admin/change-requests/{id}/reject', [AdminBookingController::class, 'reject']);

$router->get('/api/admin/users', [AdminPeopleController::class, 'users']);
$router->put('/api/admin/users/{id}/status', [AdminPeopleController::class, 'userStatus']);
$router->put('/api/admin/users/{id}/role', [AdminPeopleController::class, 'userRole']);
$router->get('/api/admin/crew', [AdminPeopleController::class, 'crewIndex']);
$router->post('/api/admin/crew', [AdminPeopleController::class, 'crewStore']);
$router->put('/api/admin/crew/{id}', [AdminPeopleController::class, 'crewUpdate']);
$router->get('/api/admin/roster', [AdminPeopleController::class, 'rosterIndex']);
$router->post('/api/admin/roster', [AdminPeopleController::class, 'rosterStore']);
$router->delete('/api/admin/roster/{id}', [AdminPeopleController::class, 'rosterDestroy']);

// Flight status, route explorer, destinations, trip planner (Phase 9)
$router->get('/api/flight-status/search', [ExploreController::class, 'statusSearch']);
$router->get('/api/flights/{id}/status', [ExploreController::class, 'status']);
$router->get('/api/routes/distance', [ExploreController::class, 'distance']);
$router->get('/api/routes/compare', [ExploreController::class, 'compare']);
$router->get('/api/airports/{iata}/nearby', [ExploreController::class, 'nearby']);
$router->get('/api/destinations', [ExploreController::class, 'destinations']);
$router->get('/api/destinations/{slug}', [ExploreController::class, 'destination']);
$router->post('/api/trip-plans/preview', [ExploreController::class, 'preview']);
$router->post('/api/trip-plans', [ExploreController::class, 'save']);
$router->get('/api/trip-plans', [ExploreController::class, 'plans']);
$router->get('/api/trip-plans/{id}', [ExploreController::class, 'plan']);
$router->delete('/api/trip-plans/{id}', [ExploreController::class, 'deletePlan']);
$router->post('/api/admin/destinations', [ExploreController::class, 'adminStore']);
$router->put('/api/admin/destinations/{id}', [ExploreController::class, 'adminUpdate']);

// Customer support and AI assistant (Phase 10)
$router->get('/api/support/faq', [SupportController::class, 'faq']);
$router->post('/api/ai/chat', [SupportController::class, 'chat']);
$router->get('/api/support/tickets', [SupportController::class, 'index']);
$router->post('/api/support/tickets', [SupportController::class, 'store']);
$router->get('/api/support/tickets/{id}', [SupportController::class, 'show']);
$router->post('/api/support/tickets/{id}/messages', [SupportController::class, 'reply']);
$router->post('/api/support/tickets/{id}/attachments', [SupportController::class, 'attach']);
$router->get('/api/support/attachments/{id}', [SupportController::class, 'download']);

// Staff support queue and ops notices (Phase 10)
$router->get('/api/admin/support/tickets', [AdminSupportController::class, 'index']);
$router->get('/api/admin/support/tickets/{id}', [AdminSupportController::class, 'show']);
$router->post('/api/admin/support/tickets/{id}/messages', [AdminSupportController::class, 'reply']);
$router->patch('/api/admin/support/tickets/{id}', [AdminSupportController::class, 'update']);
$router->post('/api/admin/flights/{id}/notify', [AdminSupportController::class, 'flightNotice']);

// Authentication
$router->get('/api/auth/me', [AuthController::class, 'me']);
$router->post('/api/auth/register', [AuthController::class, 'register']);
$router->post('/api/auth/login', [AuthController::class, 'login']);
$router->post('/api/auth/logout', [AuthController::class, 'logout']);
$router->post('/api/auth/forgot-password', [AuthController::class, 'forgotPassword']);
$router->post('/api/auth/reset-password', [AuthController::class, 'resetPassword']);

// Passenger profile, security, and saved passengers
$router->get('/api/profile', [ProfileController::class, 'show']);
$router->put('/api/profile', [ProfileController::class, 'update']);
$router->post('/api/profile/password', [ProfileController::class, 'changePassword']);
$router->get('/api/profile/passengers', [ProfileController::class, 'listPassengers']);
$router->post('/api/profile/passengers', [ProfileController::class, 'storePassenger']);
$router->delete('/api/profile/passengers/{id}', [ProfileController::class, 'deletePassenger']);

return $router;
