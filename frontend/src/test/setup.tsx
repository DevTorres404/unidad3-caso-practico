import "@testing-library/jest-dom/vitest";
import { cleanup } from "@testing-library/react";
import { afterEach, beforeEach, vi } from "vitest";
import {
  savePlatformSession,
  saveSession,
  syncPlatformSession,
  syncSession,
} from "@/lib/session";
import { setActiveTenantSlug } from "@/lib/tenant";
import type { AnchorHTMLAttributes } from "react";
const navigation = vi.hoisted(() => ({
  router: { push: vi.fn(), replace: vi.fn(), refresh: vi.fn() },
  pathname: "/t/luna-live",
  params: { tenantSlug: "luna-live" } as Record<string, string>,
  search: "",
}));
vi.mock("next/navigation", () => ({
  useRouter: () => navigation.router,
  usePathname: () => navigation.pathname,
  useParams: () => navigation.params,
  useSearchParams: () => new URLSearchParams(navigation.search),
}));
vi.mock("next/link", () => ({
  default: ({
    href,
    children,
    ...props
  }: AnchorHTMLAttributes<HTMLAnchorElement>) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
}));
beforeEach(() => {
  localStorage.clear();
  sessionStorage.clear();
  setActiveTenantSlug("luna-live");
  saveSession(null, "luna-live");
  saveSession(null, "arena-pro");
  savePlatformSession(null);
  syncSession();
  syncPlatformSession();
  navigation.pathname = "/t/luna-live";
  navigation.params = { tenantSlug: "luna-live" };
  navigation.search = "";
  navigation.router.push.mockReset();
  navigation.router.replace.mockReset();
  navigation.router.refresh.mockReset();
});
afterEach(() => {
  cleanup();
  vi.useRealTimers();
  vi.unstubAllGlobals();
  saveSession(null, "luna-live");
  saveSession(null, "arena-pro");
  savePlatformSession(null);
  setActiveTenantSlug(null);
});

export { navigation };
