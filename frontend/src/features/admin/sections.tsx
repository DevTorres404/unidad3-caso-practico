"use client";
import { useRef, useState, type FormEvent } from "react";
import { Plus, Pencil, Trash2 } from "lucide-react";
import type { Section, TicketEvent } from "@/lib/models";
import { api, createSection } from "@/lib/api";
import { useSession } from "@/lib/hooks";
import { priceToCents } from "@/lib/admin";
import { canEditStructure, money } from "@/lib/rules";
import { Card } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { ErrorPanel } from "@/components/feedback";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogTitle,
  DialogFooter,
} from "@/components/ui/dialog";

export function SectionManager({
  event,
  onChange,
}: {
  event: TicketEvent;
  onChange: () => Promise<void>;
}) {
  const session = useSession();
  const tenantSlug = session?.user.tenant_slug ?? null;
  const [dialog, setDialog] = useState<{ section?: Section } | null>(null);
  const [removing, setRemoving] = useState<Section>();
  const [error, setError] = useState<unknown>();
  const [busy, setBusy] = useState(false);
  const inFlight = useRef(false);
  const mutable = canEditStructure(event.status);

  async function remove() {
    if (!removing || inFlight.current) return;
    inFlight.current = true;
    setBusy(true);
    setError(undefined);
    try {
      await api(`/events/${event.id}/sections/${removing.id}`, {
        method: "DELETE",
        authenticated: true,
        tenantSlug,
      });
      await onChange();
      setRemoving(undefined);
    } catch (error) {
      setError(error);
    } finally {
      setBusy(false);
      inFlight.current = false;
    }
  }

  return (
    <Card className="admin-form-card">
      <h2>Localidades</h2>
      <p className="small muted">
        {event.sections?.reduce((sum, section) => sum + section.capacity, 0) ??
          0}{" "}
        asientos configurados
      </p>
      {!mutable && (
        <p className="small muted mt-2">
          Las localidades existentes solo se editan mientras el evento es
          borrador.
        </p>
      )}
      <div className="section-list">
        {event.sections?.map((section) => (
          <article className="section-list-item" key={section.id}>
            <div>
              <h3>{section.name}</h3>
              <p>
                {section.rows_count} filas × {section.seats_per_row} asientos ·{" "}
                {money(section.price_cents)}
              </p>
            </div>
            {mutable && (
              <div className="inline-actions">
                <Button
                  size="icon"
                  variant="ghost"
                  aria-label={`Editar ${section.name}`}
                  onClick={() => setDialog({ section })}
                >
                  <Pencil size={15} />
                </Button>
                <Button
                  size="icon"
                  variant="ghost"
                  aria-label={`Eliminar ${section.name}`}
                  onClick={() => {
                    setError(undefined);
                    setRemoving(section);
                  }}
                >
                  <Trash2 size={15} />
                </Button>
              </div>
            )}
          </article>
        ))}
      </div>
      {["DRAFT", "PUBLISHED"].includes(event.status) && (
        <Button
          className="wide mt-5"
          variant="outline"
          onClick={() => setDialog({})}
        >
          <Plus size={16} />
          Agregar localidad
        </Button>
      )}
      {dialog && (
        <SectionDialog
          eventId={event.id}
          initial={dialog.section}
          onClose={() => setDialog(null)}
          onSaved={onChange}
        />
      )}
      <Dialog
        open={Boolean(removing)}
        onOpenChange={(open) => {
          if (!open && !busy) setRemoving(undefined);
        }}
      >
        <DialogContent>
          <DialogTitle>¿Eliminar {removing?.name}?</DialogTitle>
          <DialogDescription>
            Se quitará esta localidad del borrador. Revisa la distribución antes
            de continuar.
          </DialogDescription>
          <ErrorPanel error={error} />
          <DialogFooter>
            <Button
              variant="outline"
              disabled={busy}
              onClick={() => setRemoving(undefined)}
            >
              Conservar
            </Button>
            <Button variant="destructive" disabled={busy} onClick={remove}>
              Eliminar localidad
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </Card>
  );
}

function SectionDialog({
  eventId,
  initial,
  onClose,
  onSaved,
}: {
  eventId: string;
  initial?: Section;
  onClose: () => void;
  onSaved: () => Promise<void>;
}) {
  const session = useSession();
  const tenantSlug = session?.user.tenant_slug ?? null;
  const [name, setName] = useState(initial?.name ?? "");
  const [category, setCategory] = useState<Section["category"]>(
    initial?.category ?? "GENERAL",
  );
  const [price, setPrice] = useState(
    initial ? (initial.price_cents / 100).toFixed(2) : "",
  );
  const [rows, setRows] = useState(initial?.rows_count ?? 5);
  const [seats, setSeats] = useState(initial?.seats_per_row ?? 10);
  const [error, setError] = useState<unknown>();
  const [busy, setBusy] = useState(false);
  const inFlight = useRef(false);

  async function submit(e: FormEvent) {
    e.preventDefault();
    if (inFlight.current) return;
    const cents = priceToCents(price);
    if (
      !cents ||
      !name.trim() ||
      rows < 1 ||
      rows > 26 ||
      seats < 1 ||
      seats > 100 ||
      !Number.isInteger(rows) ||
      !Number.isInteger(seats)
    ) {
      setError("Revisa el nombre, el precio y la cantidad de asientos.");
      return;
    }
    inFlight.current = true;
    setBusy(true);
    setError(undefined);
    try {
      const payload = {
        name: name.trim(),
        category,
        price_cents: cents,
        currency: "USD",
        rows_count: rows,
        seats_per_row: seats,
      };
      if (initial) {
        await api(`/events/${eventId}/sections/${initial.id}`, {
          method: "PUT",
          authenticated: true,
          tenantSlug,
          body: payload,
        });
      } else {
        await createSection(eventId, payload, tenantSlug);
      }
      await onSaved();
      onClose();
    } catch (error) {
      setError(error);
    } finally {
      inFlight.current = false;
      setBusy(false);
    }
  }

  return (
    <Dialog
      open
      onOpenChange={(open) => {
        if (!open && !busy) onClose();
      }}
    >
      <DialogContent>
        <DialogTitle>
          {initial ? "Editar localidad" : "Agregar localidad"}
        </DialogTitle>
        <DialogDescription>
          Configura el precio y la distribución de asientos.
        </DialogDescription>
        <form onSubmit={submit}>
          <fieldset disabled={busy}>
            <label>
              Nombre de la localidad
              <input
                value={name}
                onChange={(e) => setName(e.target.value)}
                required
                maxLength={120}
              />
            </label>
            <div className="form-grid">
              <label>
                Categoría
                <select
                  value={category}
                  onChange={(e) =>
                    setCategory(e.target.value as Section["category"])
                  }
                >
                  <option value="VIP">VIP</option>
                  <option value="GENERAL">General</option>
                  <option value="TRIBUNA">Tribuna</option>
                </select>
              </label>
              <label>
                Precio en USD
                <input
                  type="text"
                  inputMode="decimal"
                  value={price}
                  onChange={(e) => setPrice(e.target.value)}
                  required
                  placeholder="0.00"
                />
              </label>
              <label>
                Cantidad de filas
                <input
                  type="number"
                  min={1}
                  max={26}
                  value={rows}
                  onChange={(e) => setRows(Number(e.target.value))}
                  required
                />
              </label>
              <label>
                Asientos por fila
                <input
                  type="number"
                  min={1}
                  max={100}
                  value={seats}
                  onChange={(e) => setSeats(Number(e.target.value))}
                  required
                />
              </label>
            </div>
          </fieldset>
          <p className="small muted">Capacidad: {rows * seats} asientos</p>
          <ErrorPanel error={error} />
          <DialogFooter>
            <Button
              type="button"
              variant="outline"
              disabled={busy}
              onClick={onClose}
            >
              Cancelar
            </Button>
            <Button type="submit" disabled={busy}>
              {busy ? "Guardando…" : "Guardar localidad"}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
