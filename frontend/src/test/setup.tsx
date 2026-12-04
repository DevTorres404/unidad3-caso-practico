import "@testing-library/jest-dom/vitest";
import { cleanup } from "@testing-library/react";
import { afterEach, beforeEach, vi } from "vitest";
import { clearSession, syncSession } from "@/lib/session";
import type { AnchorHTMLAttributes } from "react";

const navigation = vi.hoisted(() => ({
  router: { push: vi.fn(), replace: vi.fn(), refresh: vi.fn() },
  pathname: "/",
  params: {} as Record<string, string>,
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
  clearSession();
  syncSession();
  navigation.pathname = "/";
  navigation.params = {};
  navigation.search = "";
  navigation.router.push.mockReset();
  navigation.router.replace.mockReset();
  navigation.router.refresh.mockReset();
});

afterEach(() => {
  cleanup();
  vi.useRealTimers();
  vi.unstubAllGlobals();
  clearSession();
});

export { navigation };
