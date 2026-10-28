import { Outlet } from 'react-router-dom';
import Header from './Header.jsx';
import Footer from './Footer.jsx';
import ChatWidget from './ChatWidget.jsx';

export default function Layout() {
  return (
    <>
      <div className="demo-banner" role="note">
        DEMO SYSTEM — all flights, fares, and payments shown are simulated for academic demonstration.
      </div>
      <Header />
      <main>
        <Outlet />
      </main>
      <Footer />
      <ChatWidget />
    </>
  );
}
