"use client";
import { useEffect, type ReactNode } from "react";
import { useSession } from "@/lib/hooks";
import { api } from "@/lib/api";
import type { User } from "@/lib/models";
import { checkSessionExpiry, syncSession, saveSession } from "@/lib/session";
export function Providers({ children }: { children: ReactNode }) {
  const session = useSession();
  useEffect(() => {
    const timer = setInterval(checkSessionExpiry, 1000);
    window.addEventListener("storage", syncSession);
    return () => {
      clearInterval(timer);
      window.removeEventListener("storage", syncSession);
    };
  }, []);
  useEffect(() => {
    if (!session) return;
    const controller = new AbortController();
    void api<User>("/auth/me", {
      authenticated: true,
      signal: controller.signal,
    })
      .then((user) => {
        if (
          !controller.signal.aborted &&
          JSON.stringify(user) !== JSON.stringify(session.user)
        )
          saveSession({ ...session, user });
      })
      .catch(() => {
        /* api() clears invalid sessions. Network failures are surfaced by each page. */
      });
    return () => controller.abort();
  }, [session]);
  return children;
}
