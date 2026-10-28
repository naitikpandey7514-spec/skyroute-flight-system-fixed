import { useEffect, useRef } from 'react';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';

const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

// Leaflet map with OpenStreetMap tiles. Markers use divIcons so no image assets are required.
// The tile server is a public OpenStreetMap service; review its usage policy before production traffic.
export default function RouteMap({ points = [], line = null, position = null, height = 320, fitKey = '', animate = false, onPointClick, label = 'Map' }) {
  const container = useRef(null);
  const map = useRef(null);
  const layer = useRef(null);
  const clickRef = useRef(onPointClick);
  clickRef.current = onPointClick;

  useEffect(() => {
    if (!container.current) return undefined;
    map.current = L.map(container.current, { scrollWheelZoom: false, attributionControl: true }).setView([22.5, 79], 4);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
      maxZoom: 18,
      attribution: '&copy; OpenStreetMap contributors',
    }).addTo(map.current);
    layer.current = L.layerGroup().addTo(map.current);
    return () => {
      map.current?.remove();
      map.current = null;
    };
  }, []);

  useEffect(() => {
    const m = map.current;
    if (!m) return;
    layer.current.clearLayers();
    const bounds = [];
    points.forEach((p) => {
      const marker = L.marker([p.lat, p.lon], {
        icon: L.divIcon({ className: `map-pin ${p.active ? 'active' : ''}`, html: `<span>${escapeHtml(p.label)}</span>`, iconSize: null }),
        title: p.title || p.label,
        keyboard: true,
      });
      marker.on('click', () => clickRef.current?.(p));
      marker.addTo(layer.current);
      bounds.push([p.lat, p.lon]);
    });
    if (line) {
      L.polyline([[line.from.lat, line.from.lon], [line.to.lat, line.to.lon]], {
        color: '#0ea5e9', weight: 3, dashArray: '8 8', className: animate ? 'route-anim' : '',
      }).addTo(layer.current);
    }
    if (position) {
      L.marker([position.lat, position.lon], {
        icon: L.divIcon({ className: 'plane-icon', html: '✈', iconSize: [24, 24] }),
        title: 'Simulated position',
      }).addTo(layer.current);
    }
    if (bounds.length && fitKey) {
      m.fitBounds(bounds, { padding: [30, 30], maxZoom: 7 });
    }
  }, [JSON.stringify(points), JSON.stringify(line), JSON.stringify(position), animate, fitKey]); // eslint-disable-line react-hooks/exhaustive-deps

  return <div ref={container} className="route-map" style={{ height }} role="region" aria-label={label} />;
}
