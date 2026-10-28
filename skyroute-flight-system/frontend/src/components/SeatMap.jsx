import { money } from '../utils/format.js';

const TYPE_LABEL = { window: 'Window', aisle: 'Aisle', middle: 'Middle' };

// Renders the cabin using the layout string from the API. Aisle columns come from layout_columns,
// so the gap always matches the aircraft configuration rather than guessing from the data.
export default function SeatMap({ map, assignments, activeLabel, onPick, disabled = false }) {
  const mine = new Set(Object.values(assignments));

  const seatClass = (seat) => {
    const classes = ['seat', seat.status];
    if (seat.seat_type) classes.push(seat.seat_type);
    if (seat.is_exit_row) classes.push('exit');
    if (seat.is_extra_legroom) classes.push('extra');
    if (mine.has(seat.seat_number)) classes.push('mine');
    return classes.join(' ');
  };

  const canPick = (seat) => !disabled && (seat.status === 'available' || mine.has(seat.seat_number));

  return (
    <div className="seatmap-wrap">
      <div className="seatmap" role="grid" aria-label={`Seat map. Choosing a seat for ${activeLabel}`}>
        <div className="seat-row head" role="row">
          <span className="row-no" />
          {map.layout_columns.map((col, i) => (
            col === ' ' ? <span key={`h${i}`} className="aisle" /> : <span key={`h${i}`} className="col-label">{col}</span>
          ))}
        </div>
        {map.rows.map((row) => (
          <div className="seat-row" role="row" key={row.row}>
            <span className="row-no" role="rowheader">{row.row}</span>
            {map.layout_columns.map((col, i) => {
              if (col === ' ') return <span key={`${row.row}-${i}`} className="aisle" aria-hidden="true" />;
              const seat = row.cells[i];
              if (!seat) return <span key={`${row.row}-${i}`} className="seat none" aria-hidden="true" />;
              const label = `Seat ${seat.seat_number}, ${TYPE_LABEL[seat.seat_type]}, ${seat.status}`
                + (seat.surcharge > 0 ? `, extra ${money(seat.surcharge)}` : '');
              return (
                <button
                  key={seat.seat_number}
                  type="button"
                  role="gridcell"
                  className={seatClass(seat)}
                  disabled={!canPick(seat)}
                  aria-label={label}
                  aria-pressed={mine.has(seat.seat_number)}
                  title={`${seat.seat_number} · ${TYPE_LABEL[seat.seat_type]}${seat.surcharge > 0 ? ` · +${money(seat.surcharge)}` : ''}`}
                  onClick={() => onPick(seat)}
                >
                  {seat.letter}
                </button>
              );
            })}
          </div>
        ))}
      </div>

      <ul className="seat-legend" aria-label="Legend">
        <li><span className="swatch available" /> Available</li>
        <li><span className="swatch mine" /> Selected</li>
        <li><span className="swatch held" /> Held</li>
        <li><span className="swatch booked" /> Booked</li>
        <li><span className="swatch blocked" /> Unavailable</li>
        <li><span className="swatch exit" /> Exit row</li>
        <li><span className="swatch extra" /> Extra legroom</li>
      </ul>
    </div>
  );
}
