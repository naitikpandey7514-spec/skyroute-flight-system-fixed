import { useState } from 'react';
import { useLocation } from 'react-router-dom';
import { MessageCircle, X } from 'lucide-react';
import ChatPanel from './ChatPanel.jsx';

// Floating assistant. Hidden in the staff portal, where it would only distract.
export default function ChatWidget() {
  const [open, setOpen] = useState(false);
  const { pathname } = useLocation();
  if (pathname.startsWith('/admin')) return null;

  return (
    <>
      {open && (
        <section className="chat-widget card" aria-label="SkyRoute assistant">
          <header className="chat-widget-head">
            <strong>SkyRoute assistant</strong>
            <button className="icon-btn-plain" onClick={() => setOpen(false)} aria-label="Close assistant"><X size={18} /></button>
          </header>
          <ChatPanel />
        </section>
      )}
      <button className="chat-fab" onClick={() => setOpen((v) => !v)} aria-expanded={open} aria-label={open ? 'Close assistant' : 'Open assistant'}>
        <MessageCircle size={22} />
      </button>
    </>
  );
}
