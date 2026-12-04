"use client";
import { useState, type FormEvent } from "react";
import { useSearchParams } from "next/navigation";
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
import type { Category, Envelope, Page, Tenant, TicketEvent } from "@/lib/models";
import { categories } from "@/lib/rules";
import { normalizeTenantSlug } from "@/lib/tenant";
import { EventCard } from "@/components/event-card";
import { Empty, ErrorPanel, Loading } from "@/components/feedback";
import { Button } from "@/components/ui/button";

const icons = { CONCERT: Mic2, SPORTS: Trophy, SHOW: Drama };

export function Catalog() {
  const searchParams = useSearchParams();
  const initialTenant = normalizeTenantSlug(searchParams.get("tenant")) ?? "";
  const [query, setQuery] = useState("");
  const [search, setSearch] = useState("");
  const [category, setCategory] = useState<Category | "">("");
  const [tenantSlug, setTenantSlug] = useState(initialTenant);
  const [page, setPage] = useState(1);

  const params = new URLSearchParams({ page: String(page) });
  if (search) params.set("q", search);
  if (category) params.set("category", category);
  if (tenantSlug) params.set("tenant_slug", tenantSlug);

  const { data, error, loading, refresh } = useResource<Page<TicketEvent>>(
    `/events?${params}`,
    false,
  );
  const tenantsResource = useResource<Envelope<Tenant[]>>("/tenants", false);
  const activeTenants =
    tenantsResource.data?.data.filter((item) => item.status === "ACTIVE") ?? [];

  const visibleEvents =
    data?.data.filter((event) => event.tenant?.status !== "SUSPENDED") ?? [];
  const selectedTenant = activeTenants.find((item) => item.slug === tenantSlug);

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
              ENCUENTRA TU PRÓXIMO PLAN
            </span>
            <h1>
              Descubre algo
              <br />
              <span>que quieras vivir.</span>
            </h1>
            <p>
              Conciertos, deportes y espectáculos de múltiples organizadores en
              un solo lugar.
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
              <Sparkles size={15} aria-hidden="true" /> SAL DE LA RUTINA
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
                  : selectedTenant
                    ? selectedTenant.name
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
          {activeTenants.length > 0 && (
            <div
              className="organizer-filter-bar"
              role="group"
              aria-label="Filtrar por organizador"
            >
              <button
                type="button"
                className={!tenantSlug ? "selected" : ""}
                aria-pressed={!tenantSlug}
                onClick={() => {
                  setTenantSlug("");
                  setPage(1);
                }}
              >
                Todos
              </button>
              {activeTenants.map((organizer) => {
                const dotColor =
                  organizer.branding?.accent_color ??
                  organizer.branding?.primary_color ??
                  undefined;
                return (
                  <button
                    key={organizer.id}
                    type="button"
                    className={tenantSlug === organizer.slug ? "selected" : ""}
                    aria-pressed={tenantSlug === organizer.slug}
                    onClick={() => {
                      setTenantSlug(organizer.slug);
                      setPage(1);
                    }}
                  >
                    <span
                      className="tenant-dot"
                      style={dotColor ? { backgroundColor: dotColor } : undefined}
                      aria-hidden="true"
                    />
                    {organizer.name}
                  </button>
                );
              })}
            </div>
          )}
          <ErrorPanel error={error} retry={refresh} />
          {loading && <Loading text="Buscando tu próximo evento…" />}
          {data && visibleEvents.length === 0 && (
            <Empty title="Todavía no hay eventos para esta búsqueda">
              <p>Prueba otra categoría, organizador o cambia las palabras de búsqueda.</p>
            </Empty>
          )}
          <div className="event-grid">
            {visibleEvents.map((event) => (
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
