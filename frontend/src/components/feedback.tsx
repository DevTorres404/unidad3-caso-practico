import { LoaderCircle, AlertCircle, TicketX } from "lucide-react";
import { ApiError } from "@/lib/api";
import { Button } from "./ui/button";
export function Loading({ text = "Cargando…" }: { text?: string }) {
  return (
    <div className="loading" role="status">
      <LoaderCircle className="animate-spin" size={22} />
      {text}
    </div>
  );
}
export function ErrorPanel({
  error,
  retry,
}: {
  error: unknown;
  retry?: () => void;
}) {
  if (!error) return null;
  const message = error instanceof Error ? error.message : String(error);
  const validation =
    error instanceof ApiError && error.status === 422
      ? Object.values(error.problem?.errors ?? {}).flat()
      : [];
  return (
    <div className="error-panel" role="alert">
      <AlertCircle size={20} aria-hidden />
      <div>
        <p>{message}</p>
        {validation.length > 0 && (
          <ul>
            {validation.map((text, index) => (
              <li key={index}>{text}</li>
            ))}
          </ul>
        )}
        {retry && (
          <Button variant="outline" onClick={retry}>
            Volver a intentar
          </Button>
        )}
      </div>
    </div>
  );
}
export function Empty({
  title,
  children,
}: {
  title: string;
  children?: React.ReactNode;
}) {
  return (
    <div className="empty-state">
      <TicketX size={40} aria-hidden />
      <h2>{title}</h2>
      {children}
    </div>
  );
}
