// API client. All business logic and authorization live on the PHP backend.
// The CSRF token is kept in memory only (never localStorage) and sent on unsafe requests.
const BASE = (import.meta.env.VITE_API_BASE_URL || '').replace(/\/$/, '');
let csrfToken = null;

export function setCsrfToken(token) {
  csrfToken = token || null;
}

async function request(path, { method = 'GET', body, csrf = true, headers: extraHeaders = {} } = {}) {
  const headers = { Accept: 'application/json', ...extraHeaders };
  if (body !== undefined) headers['Content-Type'] = 'application/json';
  if (csrf && csrfToken && method !== 'GET') headers['X-CSRF-Token'] = csrfToken;

  const res = await fetch(`${BASE}/api${path}`, {
    method,
    credentials: 'include',
    headers,
    body: body !== undefined ? JSON.stringify(body) : undefined,
  });

  let payload = null;
  try { payload = await res.json(); } catch { /* empty or non-JSON body */ }

  if (!res.ok) {
    const err = new Error(payload?.error?.message || `Request failed (${res.status})`);
    err.status = res.status;
    err.code = payload?.error?.code;
    err.details = payload?.error?.details || {};
    err.fields = payload?.error?.details?.fields || {};
    throw err;
  }
  return payload?.data ?? payload;
}

const qs = (params) => new URLSearchParams(params).toString();

export const api = {
  health: () => request('/health'),
  searchAirports: (q = '') => request(`/airports?q=${encodeURIComponent(q)}`),

  auth: {
    me: () => request('/auth/me'),
    register: (body) => request('/auth/register', { method: 'POST', body, csrf: false }),
    login: (body) => request('/auth/login', { method: 'POST', body, csrf: false }),
    logout: () => request('/auth/logout', { method: 'POST' }),
    forgotPassword: (body) => request('/auth/forgot-password', { method: 'POST', body, csrf: false }),
    resetPassword: (body) => request('/auth/reset-password', { method: 'POST', body, csrf: false }),
  },

  flights: {
    search: (params) => request(`/flights/search?${qs(params)}`),
    get: (id, params) => request(`/flights/${encodeURIComponent(id)}?${qs(params)}`),
    seats: (id, params) => request(`/flights/${encodeURIComponent(id)}/seats?${qs(params)}`),
  },

  bookings: {
    quote: (body) => request('/bookings/quote', { method: 'POST', body }),
    create: (body, idempotencyKey) => request('/bookings', {
      method: 'POST', body, headers: { 'Idempotency-Key': idempotencyKey },
    }),
    list: (params = {}) => request(`/bookings?${qs(params)}`, { csrf: false }),
    cancelQuote: (id) => request(`/bookings/${encodeURIComponent(id)}/cancellation/quote`, { method: 'POST' }),
    cancel: (id, body) => request(`/bookings/${encodeURIComponent(id)}/cancel`, { method: 'POST', body }),
    changeQuote: (id, body) => request(`/bookings/${encodeURIComponent(id)}/change-requests/quote`, { method: 'POST', body }),
    changeCreate: (id, body) => request(`/bookings/${encodeURIComponent(id)}/change-requests`, { method: 'POST', body }),
    changeWithdraw: (id) => request(`/change-requests/${encodeURIComponent(id)}/withdraw`, { method: 'POST' }),
    refund: (id) => request(`/refunds/${encodeURIComponent(id)}`, { csrf: false }),
    get: (id) => request(`/bookings/${encodeURIComponent(id)}`, { csrf: false }),
    release: (id) => request(`/bookings/${encodeURIComponent(id)}/release`, { method: 'POST' }),
  },

  payments: {
    create: (body, idempotencyKey) => request('/payments', {
      method: 'POST', body, headers: { 'Idempotency-Key': idempotencyKey },
    }),
    process: (body) => request('/payments/demo-process', { method: 'POST', body }),
    get: (id) => request(`/payments/${encodeURIComponent(id)}`, { csrf: false }),
  },

  notifications: {
    list: () => request('/notifications', { csrf: false }),
    read: (id) => request(`/notifications/${encodeURIComponent(id)}/read`, { method: 'POST' }),
  },

  verify: (reference, token) => request(
    `/verify/${encodeURIComponent(reference)}/${encodeURIComponent(token)}`, { csrf: false }
  ),

  // Downloads a PDF with the session cookie and saves it through a temporary object URL.
  download: async (path, filename) => {
    const res = await fetch(`${BASE}/api${path}`, { credentials: 'include' });
    if (!res.ok) {
      let message = `Download failed (${res.status})`;
      try { message = (await res.json()).error.message; } catch { /* not JSON */ }
      throw new Error(message);
    }
    const url = URL.createObjectURL(await res.blob());
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  },

  admin: {
    dashboard: () => request('/admin/dashboard', { csrf: false }),
    operations: () => request('/admin/operations', { csrf: false }),
    audit: (params) => request(`/admin/audit-logs?${qs(params)}`, { csrf: false }),
    flights: {
      list: (params) => request(`/admin/flights?${qs(params)}`, { csrf: false }),
      get: (id) => request(`/admin/flights/${id}`, { csrf: false }),
      create: (body) => request('/admin/flights', { method: 'POST', body }),
      update: (id, body) => request(`/admin/flights/${id}`, { method: 'PUT', body }),
      status: (id, body) => request(`/admin/flights/${id}/status`, { method: 'POST', body }),
      cancel: (id, body) => request(`/admin/flights/${id}/cancel`, { method: 'POST', body }),
      fare: (id, cabin, body) => request(`/admin/flights/${id}/fares/${cabin}`, { method: 'PUT', body }),
    },
    aircraft: {
      list: () => request('/admin/aircraft', { csrf: false }),
      create: (body) => request('/admin/aircraft', { method: 'POST', body }),
      update: (id, body) => request(`/admin/aircraft/${id}`, { method: 'PUT', body }),
      maintenance: (id, body) => request(`/admin/aircraft/${id}/maintenance`, { method: 'POST', body }),
    },
    airports: {
      list: (q) => request(`/admin/airports?${qs({ q })}`, { csrf: false }),
      create: (body) => request('/admin/airports', { method: 'POST', body }),
      update: (id, body) => request(`/admin/airports/${id}`, { method: 'PUT', body }),
    },
    fareClasses: {
      list: () => request('/admin/fare-classes', { csrf: false }),
      update: (id, body) => request(`/admin/fare-classes/${id}`, { method: 'PUT', body }),
    },
    bookings: {
      list: (params) => request(`/admin/bookings?${qs(params)}`, { csrf: false }),
      get: (id) => request(`/admin/bookings/${id}`, { csrf: false }),
    },
    changes: {
      list: (status) => request(`/admin/change-requests?${qs({ status })}`, { csrf: false }),
      approve: (id, note) => request(`/admin/change-requests/${id}/approve`, { method: 'POST', body: { note } }),
      reject: (id, note) => request(`/admin/change-requests/${id}/reject`, { method: 'POST', body: { note } }),
    },
    destinations: {
      create: (body) => request('/admin/destinations', { method: 'POST', body }),
      update: (id, body) => request(`/admin/destinations/${id}`, { method: 'PUT', body }),
    },
    support: {
      list: (params) => request(`/admin/support/tickets?${qs(params)}`, { csrf: false }),
      get: (id) => request(`/admin/support/tickets/${id}`, { csrf: false }),
      reply: (id, body) => request(`/admin/support/tickets/${id}/messages`, { method: 'POST', body }),
      update: (id, body) => request(`/admin/support/tickets/${id}`, { method: 'PATCH', body }),
      flightNotice: (id, message) => request(`/admin/flights/${id}/notify`, { method: 'POST', body: { message } }),
    },
    users: {
      list: (params) => request(`/admin/users?${qs(params)}`, { csrf: false }),
      status: (id, is_active) => request(`/admin/users/${id}/status`, { method: 'PUT', body: { is_active } }),
      role: (id, role, admin_password) => request(`/admin/users/${id}/role`, { method: 'PUT', body: { role, admin_password } }),
    },
    crew: {
      list: () => request('/admin/crew', { csrf: false }),
      create: (body) => request('/admin/crew', { method: 'POST', body }),
      update: (id, body) => request(`/admin/crew/${id}`, { method: 'PUT', body }),
    },
    roster: {
      list: (from, to) => request(`/admin/roster?${qs({ from, to })}`, { csrf: false }),
      assign: (crew_id, flight_id) => request('/admin/roster', { method: 'POST', body: { crew_id, flight_id } }),
      remove: (id) => request(`/admin/roster/${id}`, { method: 'DELETE' }),
    },
  },

  flightStatus: {
    search: (q, date) => request(`/flight-status/search?${qs({ q, date })}`, { csrf: false }),
    get: (id) => request(`/flights/${encodeURIComponent(id)}/status`, { csrf: false }),
  },

  routes: {
    distance: (from, to) => request(`/routes/distance?${qs({ from, to })}`, { csrf: false }),
    compare: (from, to) => request(`/routes/compare?${qs({ from, to: to.join(',') })}`, { csrf: false }),
    nearby: (iata, radius = 250) => request(`/airports/${encodeURIComponent(iata)}/nearby?${qs({ radius })}`, { csrf: false }),
  },

  destinations: {
    list: (params = {}) => request(`/destinations?${qs(params)}`, { csrf: false }),
    get: (slug) => request(`/destinations/${encodeURIComponent(slug)}`, { csrf: false }),
  },

  trips: {
    preview: (body) => request('/trip-plans/preview', { method: 'POST', body, csrf: false }),
    save: (body) => request('/trip-plans', { method: 'POST', body }),
    list: () => request('/trip-plans', { csrf: false }),
    get: (id) => request(`/trip-plans/${encodeURIComponent(id)}`, { csrf: false }),
    remove: (id) => request(`/trip-plans/${encodeURIComponent(id)}`, { method: 'DELETE' }),
  },

  ai: {
    chat: (messages) => request('/ai/chat', { method: 'POST', body: { messages }, csrf: false }),
  },

  support: {
    faq: () => request('/support/faq', { csrf: false }),
    tickets: () => request('/support/tickets', { csrf: false }),
    create: (body) => request('/support/tickets', { method: 'POST', body }),
    get: (id) => request(`/support/tickets/${encodeURIComponent(id)}`, { csrf: false }),
    reply: (id, body) => request(`/support/tickets/${encodeURIComponent(id)}/messages`, { method: 'POST', body: { body } }),
    attach: (id, body) => request(`/support/tickets/${encodeURIComponent(id)}/attachments`, { method: 'POST', body }),
  },

  profile: {
    get: () => request('/profile'),
    update: (body) => request('/profile', { method: 'PUT', body }),
    changePassword: (body) => request('/profile/password', { method: 'POST', body }),
    passengers: () => request('/profile/passengers'),
    addPassenger: (body) => request('/profile/passengers', { method: 'POST', body }),
    removePassenger: (id) => request(`/profile/passengers/${id}`, { method: 'DELETE' }),
  },
};
