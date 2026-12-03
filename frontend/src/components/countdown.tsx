"use client";
import { useEffect, useState } from "react";
import { Clock3 } from "lucide-react";
import { formatCountdown, secondsRemaining } from "@/lib/rules";
export function useNow() {
  const [now, setNow] = useState(() => Date.now());
  useEffect(() => {
    const timer = setInterval(() => setNow(Date.now()), 1000);
    return () => clearInterval(timer);
  }, []);
  return now;
}
export function Countdown({ expiresAt }: { expiresAt: string }) {
  const now = useNow();
  const remaining = secondsRemaining(expiresAt, now);
  return (
    <div
      className={`countdown ${remaining < 60 ? "urgent" : ""}`}
      role="timer"
      aria-label="Tiempo disponible para pagar"
    >
      <Clock3 size={20} />
      <span>
        Tu reserva vence en<strong>{formatCountdown(remaining)}</strong>
      </span>
    </div>
  );
}
