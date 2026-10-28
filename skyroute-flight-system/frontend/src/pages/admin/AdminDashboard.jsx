import { useEffect, useState } from 'react';
import { Bar, BarChart, CartesianGrid, Cell, Pie, PieChart, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { api } from '../../services/api.js';
import { Alert, Card, Table, badge, shortDate } from '../../components/admin/AdminUI.jsx';
import { money } from '../../utils/format.js';

const PIE_COLORS = ['#0ea5e9', '#16a34a', '#dc2626', '#f59e0b', '#64748b'];

export default function AdminDashboard() {
  const [data, setData] = useState(null);
  const [error, setError] = useState('');

  useEffect(() => {
    api.admin.dashboard().then(setData).catch((err) => setError(err.message));
  }, []);

  if (error) return <Alert>{error}</Alert>;
  if (!data) return <p className="muted" role="status">Loading dashboard…</p>;
  const s = data.stats;

  const kpis = [
    ['Registered users', s.users],
    ['Active flights', s.flights_active],
    ['Total bookings', s.bookings_total],
    ['Confirmed', s.bookings_confirmed],
    ['Cancelled', s.bookings_cancelled],
    ['Awaiting payment', s.bookings_pending],
    ['Demo revenue', money(s.revenue_confirmed)],
    ['Occupancy (next 14 days)', `${s.occupancy_percent_14d}%`],
    ['Refunds processing', s.refunds_processing],
    ['Changes awaiting review', s.changes_pending],
    ['Disrupted upcoming flights', s.disrupted_upcoming],
  ];

  return (
    <>
      <header className="admin-page-head">
        <h1>Overview</h1>
        <p className="muted small">{data.demo_notice}</p>
      </header>

      <div className="kpi-grid">
        {kpis.map(([label, value]) => (
          <div className="kpi" key={label}><span>{label}</span><strong>{value}</strong></div>
        ))}
      </div>

      <div className="charts-grid">
        <Card title="Bookings, last 14 days">
          <div className="chart-box">
            <ResponsiveContainer width="100%" height={260}>
              <BarChart data={data.charts.bookings_by_day}>
                <CartesianGrid strokeDasharray="3 3" stroke="#e2e8f0" />
                <XAxis dataKey="day" tick={{ fontSize: 11 }} tickFormatter={(d) => d.slice(5)} />
                <YAxis allowDecimals={false} tick={{ fontSize: 11 }} />
                <Tooltip />
                <Bar dataKey="bookings" fill="#0ea5e9" radius={[6, 6, 0, 0]} />
              </BarChart>
            </ResponsiveContainer>
          </div>
        </Card>
        <Card title="Booking status">
          <div className="chart-box">
            <ResponsiveContainer width="100%" height={260}>
              <PieChart>
                <Pie data={data.charts.status_breakdown} dataKey="count" nameKey="status" innerRadius={55} outerRadius={90} label>
                  {data.charts.status_breakdown.map((_, i) => <Cell key={i} fill={PIE_COLORS[i % PIE_COLORS.length]} />)}
                </Pie>
                <Tooltip />
              </PieChart>
            </ResponsiveContainer>
          </div>
        </Card>
      </div>

      <div className="charts-grid">
        <Card title="Upcoming departures">
          <Table
            columns={[
              { key: 'flight', label: 'Flight' },
              { key: 'route', label: 'Route' },
              { key: 'departure_local', label: 'Departs (local)' },
              { key: 'status', label: 'Status', render: (r) => badge(r.status) },
            ]}
            rows={data.upcoming_departures}
            empty="No upcoming departures."
          />
        </Card>
        <Card title="Recent payments">
          <Table
            columns={[
              { key: 'reference', label: 'Payment' },
              { key: 'booking', label: 'Booking' },
              { key: 'amount', label: 'Amount', render: (r) => money(r.amount) },
              { key: 'status', label: 'Status', render: (r) => badge(r.status) },
              { key: 'created_at', label: 'When', render: (r) => shortDate(r.created_at) },
            ]}
            rows={data.recent_payments}
            empty="No payments yet."
          />
        </Card>
      </div>

      <Card title="Recent bookings">
        <Table
          columns={[
            { key: 'reference', label: 'Reference' },
            { key: 'status', label: 'Status', render: (r) => badge(r.status) },
            { key: 'total', label: 'Total', render: (r) => money(r.total) },
            { key: 'created_at', label: 'Created', render: (r) => shortDate(r.created_at) },
          ]}
          rows={data.recent_bookings}
          empty="No bookings yet."
        />
      </Card>
    </>
  );
}
