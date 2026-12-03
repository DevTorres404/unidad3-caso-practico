import type { NextConfig } from "next";
const gateway = (
  process.env.API_GATEWAY_URL ?? "http://localhost:8000"
).replace(/\/$/, "");
const nextConfig: NextConfig = {
  output: process.env.NEXT_STANDALONE === "1" ? "standalone" : undefined,
  turbopack: {
    root: process.cwd(),
    rules: { "*.css": { loaders: ["@tailwindcss/turbopack"], as: "*.css" } },
  },
  async rewrites() {
    return [
      { source: "/api/v1/:path*", destination: gateway + "/api/v1/:path*" },
    ];
  },
};
export default nextConfig;
