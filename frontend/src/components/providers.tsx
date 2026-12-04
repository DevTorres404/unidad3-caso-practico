"use client";
import { useEffect, type ReactNode } from "react";
import {
  checkSessionExpiry,
  syncPlatformSession,
  syncSession,
} from "@/lib/session";

export function Providers({ children }: { children: ReactNode }) {
  useEffect(() => {
    const timer = setInterval(checkSessionExpiry, 1000);
    const onStorage = (event: StorageEvent) => {
      syncSession(event);
      syncPlatformSession(event);
    };
    window.addEventListener("storage", onStorage);
    return () => {
      clearInterval(timer);
      window.removeEventListener("storage", onStorage);
    };
  }, []);

  return children;
}
