// @ts-check
/**
 * Checkout flow tests — end-to-end from shop to confirmation page.
 *
 * NOTE: These tests place real orders in the local database and decrement
 * product stock. They are safe to run locally but should not run against
 * production. Orders created will have status "new" and payment_status "pending".
 *
 * Tests run without admin auth (public pages only).
 */
const { test, expect } = require('@playwright/test');

// ── Helpers ───────────────────────────────────────────────────────────────────

/**
 * Add the first available non-variant, in-stock product to the cart.
 * Returns the page after being redirected to /cart/ or /magazin/ on failure.
 */
async function addFirstAvailableProductToCart(page) {
  await page.goto('/magazin/');
  await page.waitForLoadState('networkidle');

  // "Добави в количката" button only appears on standard in-stock products
  const addBtn = page.locator('form[action="/cart/add.php"] button[type="submit"]').first();
  await expect(addBtn).toBeVisible({ timeout: 10000 });
  await addBtn.click();

  // cart/add.php redirects to /magazin/ (redirect=shop) on success
  // then we navigate to /cart/
  await page.goto('/cart/');
  await page.waitForLoadState('networkidle');
}

// ── Tests ─────────────────────────────────────────────────────────────────────

test('shop page has at least one add-to-cart button for in-stock standard products', async ({ page }) => {
  await page.goto('/magazin/');
  const addBtn = page.locator('form[action="/cart/add.php"] button[type="submit"]').first();
  await expect(addBtn).toBeVisible();
});

test('adding a product to the cart shows it in the cart', async ({ page }) => {
  await addFirstAvailableProductToCart(page);
  // Cart page should show a product name and a checkout link
  await expect(page.locator('a[href="/checkout/"]')).toBeVisible();
});

test('full checkout flow: shop → cart → checkout → payment hand-off', async ({ page }) => {
  // ── 1. Add product to cart ────────────────────────────────────────────────
  await addFirstAvailableProductToCart(page);
  await expect(page.locator('a[href="/checkout/"]')).toBeVisible();

  // ── 2. Go to checkout ─────────────────────────────────────────────────────
  await page.click('a[href="/checkout/"]');
  await page.waitForURL('**/checkout/**');

  // ── 3. Step 1: Contact info ───────────────────────────────────────────────
  await expect(page.locator('input[name="customer_name"]')).toBeVisible();
  await page.fill('input[name="customer_name"]', 'Playwright Test');
  await page.fill('input[name="customer_email"]', 'playwright@test.local');
  await page.fill('input[name="customer_phone"]', '0888000000');
  await page.click('button[type="submit"]');
  await page.waitForURL('**/checkout/?step=2**');

  // ── 4. Step 2: Delivery ───────────────────────────────────────────────────
  // Select Speedy courier — this triggers JS that renders delivery type radios
  await page.click('input[name="courier"][value="speedy"]');

  // Wait for the type section to appear (rendered by updateCourier JS)
  await page.waitForSelector('#typeSection', { state: 'visible' });

  // "До врата" (address delivery) is the first option and is auto-selected.
  // updateType() will show #addressSection immediately.
  await page.waitForSelector('#addressSection', { state: 'visible' });

  // Ensure the delivery_type hidden field is set (done by JS, verify before submit)
  await page.waitForFunction(() => {
    const el = document.getElementById('deliveryTypeInput');
    return el && el.value !== '';
  });

  await page.fill('input[name="delivery_address"]', 'ул. Тест 1');
  await page.fill('input[name="delivery_city"]', 'София');

  await page.click('button[type="submit"]');
  await page.waitForURL('**/checkout/?step=3**');

  // ── 5. Step 3: Review & confirm → payment hand-off ────────────────────────
  // Checkout is online-payment only (cash on delivery was removed), so the
  // order leaves for the bank's payment page. The confirmation page needs a
  // real gateway callback and can't be reached here.

  // No order can be placed without accepting the terms, so a customer getting
  // this far has to tick the box.
  await page.check('input[name="accept_terms"]');

  const siteHost = new URL(page.url()).host;
  const method = page.locator('input[name="payment_method"]:checked');
  const chosenMethod = await method.count() ? await method.first().getAttribute('value') : null;
  await Promise.all([
    page.waitForURL(u => u.host !== siteHost || /^\/(cart|checkout\/payment-failed)/.test(u.pathname),
                    { timeout: 15000, waitUntil: 'commit' }),
    page.click('button[type="submit"]'),
  ]);

  // ── 6. The provider refused the payment. Only acceptable when IRIS's own test
  // server is down, an outside service; then the customer must see the failure page.
  if (new URL(page.url()).pathname.startsWith('/checkout/payment-failed')) {
    const down = chosenMethod === 'iris' ? await irisTestServerDown() : null;
    expect(down, 'payment provider refused the payment, but its test server is up — look at our code').toBeTruthy();
    const note = `IRIS test server is down: ${down}. The order was saved and the failure page shown; the hand-off to IRIS itself was not tested.`;
    test.info().annotations.push({ type: 'warning', description: note });
    console.warn('⚠️  ' + note);
    await expect(page.locator('h1')).toBeVisible();
    return;
  }

  // ── 7. No provider configured → visible explanation, never a silent failure
  if (new URL(page.url()).host === siteHost) {
    await expect(page.locator('body')).toContainText('Онлайн плащането не е налично');
  }
});

/** Why IRIS's test server is not answering its API (local dev uses it), or null when it answers as normal. */
async function irisTestServerDown() {
  try {
    const res = await fetch('https://dev.paybyclick.irispay.bg/backend/payment/status/healthcheck',
                            { headers: { Accept: 'application/json' }, signal: AbortSignal.timeout(10000) });
    return (res.headers.get('content-type') || '').includes('json') ? null : `HTTP ${res.status}, not an API answer`;
  } catch (e) {
    return `no answer (${e.message})`;
  }
}

test('empty cart redirects to shop', async ({ page }) => {
  // Clear the session by visiting cart without adding anything
  // (fresh browser context has no session, so cart is empty)
  await page.goto('/cart/');
  // Should redirect to shop
  await page.waitForURL('**/magazin/**');
});

test('checkout with empty cart redirects to cart', async ({ page }) => {
  await page.goto('/checkout/');
  // No cart → redirected back to /cart/ → then to /magazin/
  await page.waitForURL(/\/(cart|magazin)\//);
});
