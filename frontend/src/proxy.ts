import { NextResponse, type NextRequest } from "next/server";

const SLUG_PATTERN = /^[a-z0-9](?:[a-z0-9-]{1,61}[a-z0-9])$/;
const RESERVED_SUBDOMAINS = new Set([
  "www",
  "api",
  "admin",
  "localhost",
  "platform",
]);

function configuredBaseDomains(): string[] {
  const raw = process.env.TENANT_BASE_DOMAINS ?? "localhost,ticketing.local";
  return raw
    .split(",")
    .map((item) => item.trim().toLowerCase())
    .filter(Boolean);
}

function extractSubdomainSlug(hostHeader: string | null): string | null {
  if (!hostHeader) return null;
  const hostname = hostHeader.split(":")[0]?.trim().toLowerCase() ?? "";
  if (!hostname) return null;

  for (const baseDomain of configuredBaseDomains()) {
    const suffix = `.${baseDomain}`;
    if (!hostname.endsWith(suffix)) continue;
    const candidate = hostname.slice(0, -suffix.length);
    if (
      candidate &&
      !candidate.includes(".") &&
      !RESERVED_SUBDOMAINS.has(candidate) &&
      SLUG_PATTERN.test(candidate)
    ) {
      return candidate;
    }
  }
  return null;
}

export function proxy(request: NextRequest) {
  const { pathname, searchParams } = request.nextUrl;

  if (
    pathname.startsWith("/_next") ||
    pathname.startsWith("/api/") ||
    pathname.startsWith("/images/") ||
    pathname === "/favicon.ico" ||
    pathname === "/icon.svg"
  ) {
    return NextResponse.next();
  }

  const slug = extractSubdomainSlug(request.headers.get("host"));
  if (slug && pathname === "/" && !searchParams.has("tenant")) {
    const url = request.nextUrl.clone();
    url.searchParams.set("tenant", slug);
    return NextResponse.redirect(url);
  }

  return NextResponse.next();
}

export const config = {
  matcher: [
    "/((?!_next/static|_next/image|favicon.ico|icon.svg|images/|api/).*)",
  ],
};
