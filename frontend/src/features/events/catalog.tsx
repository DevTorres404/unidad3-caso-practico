"use client";
import { useState, type FormEvent } from "react";
import {
  Search,
  ArrowRight,
  Mic2,
  Trophy,
  Drama,
  CalendarDays,
  Sparkles,
  Ticket,
} from "lucide-react";
import { useResource } from "@/lib/hooks";
import type { Category, Page, TicketEvent } from "@/lib/models";
import { categories } from "@/lib/rules";
import { useTenant } from "@/components/tenant-provider";
import { EventCard } from "@/components/event-card";
import { Empty, ErrorPanel, Loading } from "@/components/feedback";
import { Button } from "@/components/ui/button";

const icons = { CONCERT: Mic2, SPORTS: Trophy, SHOW: Drama };

export function Catalog() {
  const { tenantSlug, tenant } = useTenant();
  const [query, setQuery] = useState("");
  const [search, setSearch] = useState("");
  const [category, setCategory] = useState<Category | "">("");
  const [page, setPage] = useState(1);

  const params = new URLSearchParams({ page: String(page) });
  if (search) params.set("q", search);
  if (category) params.set("category", category);

  const { data, error, loading, refresh } = useResource<Page<TicketEvent>>(
    `/events?${params}`,
    false,
    0,
    { tenantSlug },
  );

  function submit(e: FormEvent) {
    e.preventDefault();
    setPage(1);
    setSearch(query.trim());
  }

  return (
    <main>
      <section className="catalog-hero">
        <div className="container catalog-hero-grid">
          <div className="catalog-hero-copy">
            <span className="eyebrow">
              <span className="live-dot" />
              {tenant?.name
                ? `${tenant.name.toUpperCase()} · CARTELERA OFICIAL`
                : "ENCUENTRA TU PRÓXIMO PLAN"}
            </span>
            <h1>
              Descubre algo
              <br />
              <span>que quieras vivir.</span>
            </h1>
            <p>
              {tenant?.branding?.tagline ||
                "Conciertos, deportes y espectáculos. Un lugar para cada emoción."}
            </p>
            <form className="search-bar" onSubmit={submit}>
              <Search size={21} aria-hidden />
              <label className="sr-only" htmlFor="busqueda">
                Buscar eventos o recintos
              </label>
              <input
                id="busqueda"
                type="search"
                placeholder="¿Qué te gustaría vivir?"
                value={query}
                onChange={(e) => setQuery(e.target.value)}
              />
              <Button type="submit" size="lg">
                Buscar
                <ArrowRight size={17} />
              </Button>
            </form>
            <div className="category-buttons" aria-label="Categorías">
              <button
                type="button"
                aria-pressed={!category}
                className={!category ? "selected" : ""}
                onClick={() => {
                  setCategory("");
                  setPage(1);
                }}
              >
                <CalendarDays />
                Todos los eventos
              </button>
              {Object.entries(categories).map(([value, label]) => {
                const Icon = icons[value as Category];
                return (
                  <button
                    key={value}
                    type="button"
                    aria-pressed={category === value}
                    className={category === value ? "selected" : ""}
                    onClick={() => {
                      setCategory(value as Category);
                      setPage(1);
                    }}
                  >
                    <Icon />
                    {label}
                  </button>
                );
              })}
            </div>
            <p className="catalog-hero-note">
              <Ticket size={15} aria-hidden="true" /> Tu evento. Tu lugar. Tu
              momento.
            </p>
          </div>
          <aside className="catalog-visual" aria-label="Experiencias Butaca">
            <span className="auth-visual-tag">
              <Sparkles size={15} aria-hidden="true" />{" "}
              {tenant?.name ? tenant.name.toUpperCase() : "SAL DE LA RUTINA"}
            </span>
            <div className="catalog-visual-heading">
              <p>
                Haz espacio
                <br />
                para <em>vivir.</em>
              </p>
              <span>El mejor plan es el que se convierte en recuerdo.</span>
            </div>
            <div className="catalog-visual-ticket">
              <Ticket size={27} strokeWidth={1.4} aria-hidden="true" />
              <div>
                <span>ESTA ES TU INVITACIÓN</span>
                <strong>A estar ahí.</strong>
              </div>
              <Sparkles size={22} aria-hidden="true" />
            </div>
            <span className="catalog-visual-caption">
              Música · Emoción · Primera fila
            </span>
          </aside>
        </div>
      </section>
      <section className="catalog-results page-section">
        <div className="container">
          <div className="section-heading">
            <div>
              <span className="eyebrow">LA CARTELERA</span>
              <h2>
                {search
                  ? `Resultados para “${search}”`
                  : category
                    ? categories[category]
                    : "Próximos eventos"}
              </h2>
            </div>
            {data && (
              <span className="muted small">
                {data.meta.total} eventos disponibles
              </span>
            )}
          </div>
          <ErrorPanel error={error} retry={refresh} />
          {loading && <Loading text="Buscando tu próximo evento…" />}
          {data?.data.length === 0 && (
            <Empty title="Todavía no hay eventos para esta búsqueda">
              <p>Prueba otra categoría o cambia las palabras de búsqueda.</p>
            </Empty>
          )}
          <div className="event-grid">
            {data?.data.map((event) => (
              <EventCard key={event.id} event={event} />
            ))}
          </div>
          {data && data.meta.last_page > 1 && (
            <nav className="pagination" aria-label="Páginas de eventos">
              <Button
                variant="outline"
                disabled={page <= 1}
                onClick={() => setPage(page - 1)}
              >
                Anterior
              </Button>
              <span>
                Página {page} de {data.meta.last_page}
              </span>
              <Button
                variant="outline"
                disabled={page >= data.meta.last_page}
                onClick={() => setPage(page + 1)}
              >
                Siguiente
              </Button>
            </nav>
          )}
        </div>
      </section>
    </main>
  );
}
