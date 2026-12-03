"use client";
import type { Seat } from "@/lib/models";
import { eligible } from "@/lib/rules";
export function SeatMap({
  seats,
  selected,
  onToggle,
  disabled = false,
}: {
  seats: Seat[];
  selected: string[];
  onToggle: (seat: Seat) => void;
  disabled?: boolean;
}) {
  const rows = Map.groupBy(
    [...seats].sort(
      (a, b) =>
        a.row_label.localeCompare(b.row_label) || a.seat_number - b.seat_number,
    ),
    (seat) => seat.row_label,
  );
  return (
    <div className="seat-map">
      <div className="stage">ESCENARIO / CAMPO</div>
      <div
        className="seat-scroll"
        tabIndex={0}
        role="region"
        aria-label="Mapa de asientos desplazable"
      >
        {[...rows].map(([row, values]) => (
          <div className="seat-row" key={row}>
            <span className="row-label" aria-hidden>
              {row}
            </span>
            {values.map((seat) => {
              const active = selected.includes(seat.id);
              return (
                <button
                  type="button"
                  key={seat.id}
                  className={`seat ${active ? "selected" : seat.status.toLowerCase()}`}
                  aria-pressed={active}
                  disabled={disabled || !eligible(seat)}
                  aria-label={`${seat.section_name}, fila ${row}, asiento ${seat.seat_number}: ${active ? "seleccionado" : seat.status === "AVAILABLE" ? "disponible" : seat.status === "RESERVED" ? "reservado" : "vendido"}`}
                  onClick={() => onToggle(seat)}
                >
                  {seat.seat_number}
                </button>
              );
            })}
            <span className="row-label" aria-hidden>
              {row}
            </span>
          </div>
        ))}
      </div>
      <div className="seat-legend">
        <span>
          <i className="available" />
          Disponible
        </span>
        <span>
          <i className="selected" />
          Seleccionado
        </span>
        <span>
          <i className="reserved" />
          Reservado
        </span>
        <span>
          <i className="sold" />
          Vendido
        </span>
      </div>
    </div>
  );
}
