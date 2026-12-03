import Link from "next/link";
import { PublicShell } from "@/components/public-shell";
export default function NotFound() {
  return (
    <PublicShell>
      <main className="container page-section">
        <div className="empty-state">
          <span className="eyebrow">404 · PÁGINA NO ENCONTRADA</span>
          <h1>Este lugar está por descubrir.</h1>
          <p>
            No encontramos la página que buscas. Vuelve al catálogo para
            encontrar tu próximo evento.
          </p>
          <Link className="button-link" href="/">
            Explorar eventos
          </Link>
        </div>
      </main>
    </PublicShell>
  );
}
