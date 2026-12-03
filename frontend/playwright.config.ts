import { defineConfig } from "@playwright/test";
export default defineConfig({
  testDir: "./e2e",
  workers: 1,
  timeout: 45000,
  use: {
    baseURL: "http://127.0.0.1:4301",
    headless: true,
    channel: process.env.PLAYWRIGHT_CHANNEL ?? "chrome",
    screenshot: "off",
    video: "off",
    trace: "off",
  },
  webServer:
    process.env.PLAYWRIGHT_EXTERNAL_SERVER === "1"
      ? undefined
      : {
          command:
            "node node_modules/next/dist/bin/next dev --hostname 127.0.0.1 --port 4301",
          url: "http://127.0.0.1:4301",
          reuseExistingServer: false,
          timeout: 60000,
        },
});
