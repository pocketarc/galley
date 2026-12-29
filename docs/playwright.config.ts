import { defineConfig } from "@playwright/test";

const baseURL = "http://127.0.0.1:3001";

export default defineConfig({
  testDir: "./tests",
  workers: 2,
  fullyParallel: true,
  use: { baseURL, browserName: "chromium" },
  webServer: {
    command: "python3 scripts/serve-tests.py",
    url: baseURL,
    stderr: "ignore",
  },
});
