"use client";
import { PublicShell } from "@/components/public-shell";
import { ErrorPanel } from "@/components/feedback";
export default function ErrorPage({ reset }: { reset: () => void }) {
  return (
    <PublicShell>
      <main className="container page-section">
        <h1>No pudimos cargar esta página</h1>
        <ErrorPanel
          error="Vuelve a intentarlo en unos momentos."
          retry={reset}
        />
      </main>
    </PublicShell>
  );
}
