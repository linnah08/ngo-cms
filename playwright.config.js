// @ts-check
const { defineConfig, devices } = require('@playwright/test');

module.exports = defineConfig({
  testDir: './tests/Browser',
  globalSetup: './tests/Browser/admin.setup.js',
  timeout: 30000,
  retries: 0,
  reporter: 'list',
  use: {
    baseURL: 'http://localhost:8080',
    headless: true,
    screenshot: 'only-on-failure',
    video: 'off',
  },
  projects: [
    { name: 'chromium', use: { ...devices['Desktop Chrome'] } },
    // Most traffic is mobile: the public flows run again at phone width.
    // Admin specs stay desktop-only.
    {
      name: 'mobile',
      use: { ...devices['Pixel 5'] },
      testMatch: ['checkout.spec.js', 'mobile-layout.spec.js', 'donation-tiles.spec.js', 'cart-a11y.spec.js'],
    },
  ],
  // Start a local PHP server before running tests
  webServer: {
    // The built-in server is single-threaded by default; with the desktop and
    // mobile projects in parallel one slow request (a courier lookup) stalls
    // the other project's checkout. A few workers keep them independent.
    // NGO_SITE_STRINGS_DIR: a site's own strings.site.json must not reword the
    // text the tests look for (see tests/bootstrap.php).
    command: 'PHP_CLI_SERVER_WORKERS=4 NGO_SITE_STRINGS_DIR=tests/Support/no-site-strings php -S localhost:8080 -t .',
    url: 'http://localhost:8080',
    reuseExistingServer: true,
    timeout: 5000,
  },
});
