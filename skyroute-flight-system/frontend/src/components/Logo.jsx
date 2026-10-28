import { Plane } from 'lucide-react';

export default function Logo() {
  return (
    <span className="logo" aria-label="SkyRoute home">
      <span className="logo-mark"><Plane size={18} color="#fff" strokeWidth={2.4} /></span>
      SkyRoute
    </span>
  );
}
