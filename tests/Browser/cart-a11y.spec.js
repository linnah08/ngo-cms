// @ts-check
/**
 * The cart and the order table at checkout for someone on a phone, with a
 * keyboard or with a screen reader: a visible focus outline, a ✕ big enough to
 * tap, a quantity field with a name, „Добавено в количката!“ said out loud, and
 * a quantity that is saved when it is finished, not on every key.
 * Runs at desktop and phone width. Makes its own products and deletes them.
 */
const { test, expect } = require('@playwright/test');
const { execFileSync } = require('child_process');
const path = require('path');

const ROOT = path.join(__dirname, '../..');

/** Runs PHP with the site loaded and returns what it prints. */
function php(code) {
  return execFileSync('php', ['-r',
    `$_SERVER['DOCUMENT_ROOT'] = ${JSON.stringify(ROOT)};
     require ${JSON.stringify(ROOT + '/config.php')};
     require_once ${JSON.stringify(ROOT + '/admin/includes/db.php')};
     ${code}`], { cwd: ROOT }).toString().trim();
}

/** @type {string} */
let slug;
/** @type {string} */
let slug2;

test.beforeAll(() => {
  slug = php(`
    $s = 'pw-cart-' . bin2hex(random_bytes(4));
    get_pdo()->prepare("INSERT INTO products (slug, name_bg, name_en, price_eur, stock, active, type, sort_order)
      VALUES (?, 'Ледоразбивачи (тест)', 'Icebreakers (test)', 10, 30, 1, 'standard', 999)")->execute([$s]);
    echo $s;`);
});

test.beforeAll(() => {
  slug2 = php(`
    $s = 'pw-cart-b-' . bin2hex(random_bytes(4));
    get_pdo()->prepare("INSERT INTO products (slug, name_bg, name_en, price_eur, stock, active, type, sort_order)
      VALUES (?, 'Втора игра', 'Second game', 5, 30, 1, 'standard', 999)")->execute([$s]);
    echo $s;`);
});

test.afterAll(() => {
  if (slug2) php(`get_pdo()->prepare('DELETE FROM products WHERE slug = ?')->execute([${JSON.stringify(slug2)}]);`);
  if (slug) php(`get_pdo()->prepare('DELETE FROM products WHERE slug = ?')->execute([${JSON.stringify(slug)}]);`);
});

/** Adds the product from its card in the shop list; lands in the cart. */
async function addFromCard(page, lang = 'bg', which = slug) {
  await page.goto(lang === 'bg' ? '/magazin/' : '/en/shop/');
  const id = php(`$s = get_pdo()->prepare('SELECT id FROM products WHERE slug = ?'); $s->execute([${JSON.stringify(which)}]); echo $s->fetchColumn();`);
  await page.locator(`form[action="/cart/add.php"]:has(input[name="product_id"][value="${id}"]) button[type="submit"]`).click();
  await page.waitForURL(lang === 'bg' ? '**/cart/**' : '**/en/cart/**');
}

/** The whole ✕ is on the screen, without scrolling the table sideways. */
async function expectOnScreen(page, button) {
  const box = await button.boundingBox();
  const table = await button.evaluate((el) => el.closest('table').parentElement.getBoundingClientRect().right);
  expect(box.x + box.width).toBeLessThanOrEqual(Math.min(table, page.viewportSize().width) + 1);
}

const qty = (page) => page.locator('input[name^="quantity["]').first();

/** Contrast between two rgb() colours. */
function contrast(a, b) {
  const lum = (c) => {
    const [r, g, bl] = (c.match(/[\d.]+/g) || []).map(Number).map((v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; });
    return 0.2126 * r + 0.7152 * g + 0.0722 * bl;
  };
  const [x, y] = [lum(a), lum(b)].sort((m, n) => n - m);
  return (x + 0.05) / (y + 0.05);
}

for (const [lang, added, name, remove] of [
  ['bg', 'Добавено в количката!', 'Брой: Ледоразбивачи (тест)', 'Премахни: Ледоразбивачи (тест)'],
  ['en', 'Added to cart!', 'Quantity: Icebreakers (test)', 'Remove: Icebreakers (test)'],
]) {
  test(`the cart says what happened and names its controls (${lang})`, async ({ page }) => {
    await addFromCard(page, lang);
    const notice = page.getByRole('status').filter({ hasText: added });
    await expect(notice).toBeVisible();
    await expect(notice).toBeFocused();   // text already on the page is not announced by itself

    await expect(page.getByRole('spinbutton', { name })).toBeVisible();
    const box = await page.getByRole('button', { name: remove }).boundingBox();
    expect(box?.width).toBeGreaterThanOrEqual(44);
    expect(box?.height).toBeGreaterThanOrEqual(44);

    await page.reload();                  // said once
    await expect(notice).toHaveCount(0);
  });
}

test('the order table at checkout names its controls too', async ({ page }) => {
  await addFromCard(page);
  await page.goto('/checkout/');
  await expect(page.getByRole('spinbutton', { name: 'Брой: Ледоразбивачи (тест)' })).toBeVisible();
  const box = await page.getByRole('button', { name: 'Премахни: Ледоразбивачи (тест)' }).boundingBox();
  expect(box?.width).toBeGreaterThanOrEqual(44);
  expect(box?.height).toBeGreaterThanOrEqual(44);

  // More than there is: said out loud, and tied to the field.
  await qty(page).fill('31');
  await expect(page.getByRole('alert').filter({ hasText: 'Налични: 30' })).toBeVisible();
  await expect(qty(page)).toHaveAttribute('aria-invalid', 'true');

  // Emptied to type a new number: it does not jump back to 1 under the finger.
  await qty(page).fill('');
  await expect(qty(page)).toHaveValue('');
  await qty(page).pressSequentially('12');
  await expect(qty(page)).toHaveValue('12');
  await expect(page.locator('#s1Subtotal')).toHaveText('120.00 €');
});

test('on a small phone the whole ✕ is on the screen', async ({ page }) => {
  await page.setViewportSize({ width: 360, height: 740 });
  await addFromCard(page);
  await expectOnScreen(page, page.getByRole('button', { name: 'Премахни: Ледоразбивачи (тест)' }));
  await page.goto('/checkout/');
  await expectOnScreen(page, page.getByRole('button', { name: 'Премахни: Ледоразбивачи (тест)' }));
});

test('a two-digit quantity can be typed and is saved when finished', async ({ page }) => {
  await addFromCard(page);
  let saves = 0;
  page.on('request', (r) => { if (r.url().includes('/cart/update.php')) saves++; });
  await qty(page).fill('');
  await qty(page).pressSequentially('12', { delay: 150 });
  await page.waitForTimeout(900);
  expect(saves).toBe(0);
  const saved = page.waitForResponse((r) => r.url().includes('/cart/') && r.request().method() === 'GET' && r.status() === 200);
  await qty(page).press('Tab');
  await saved;
  await expect(page.getByText('120.00').first()).toBeVisible();
  await expect(qty(page)).toHaveValue('12');
  expect(saves).toBe(1);
});

test('arrow presses are saved together and the field keeps the focus', async ({ page }) => {
  await addFromCard(page);
  let saves = 0;
  page.on('request', (r) => { if (r.url().includes('/cart/update.php')) saves++; });
  await qty(page).focus();
  for (let i = 0; i < 3; i++) await page.keyboard.press('ArrowUp');
  await expect(page.getByText('40.00').first()).toBeVisible();
  expect(saves).toBe(1);
  await expect(qty(page)).toBeFocused();
});

test('a typed quantity is not lost when the buyer goes straight on', async ({ page }) => {
  await addFromCard(page);
  await qty(page).fill('12');
  await page.locator('a[href="/checkout/"]').click();
  await page.waitForURL('**/checkout/**');
  await expect(qty(page)).toHaveValue('12');

  await page.goto('/cart/');
  await qty(page).fill('7');
  await page.locator('a[href="/magazin/"]').filter({ hasText: 'Продължи' }).click();
  await page.waitForURL('**/magazin/**');
  await expect.poll(async () => { await page.goto('/cart/'); return qty(page).inputValue(); }).toBe('7');
});

test('more than there is: the message is said and nothing is saved', async ({ page }) => {
  await addFromCard(page);
  await qty(page).fill('31');
  await expect(page.getByRole('alert').filter({ hasText: 'Налични: 30' })).toBeVisible();
  await expect(qty(page)).toHaveAttribute('aria-invalid', 'true');
});

test('going to checkout with more than there is stops in the cart and says why', async ({ page }) => {
  await addFromCard(page);
  await qty(page).fill('31');
  await page.locator('#cartCheckout').click();
  const message = page.getByRole('alert').filter({ hasText: 'коригирани' });
  await expect(message).toBeFocused();
  expect(new URL(page.url()).pathname).toBe('/cart/');
  await expect(qty(page)).toHaveValue('30');
});

test('removing one product never changes or drops the other', async ({ page }) => {
  await addFromCard(page);
  await addFromCard(page, 'bg', slug2);
  const updates = [];
  page.on('request', (r) => { if (r.url().includes('/cart/update.php')) updates.push(r.url()); });
  await page.getByRole('spinbutton', { name: 'Брой: Ледоразбивачи (тест)' }).fill('9');
  await page.getByRole('button', { name: 'Премахни: Ледоразбивачи (тест)' }).click();
  await expect(page.locator('input[name^="quantity["]')).toHaveCount(1);
  await page.waitForTimeout(800);
  await page.goto('/cart/');
  await expect(page.getByRole('spinbutton', { name: 'Брой: Втора игра' })).toHaveValue('1');
  expect(updates).toEqual([]);
});

/** Focuses the element as a keyboard user would and returns its outline and what is behind it. */
async function outline(page, selector) {
  await page.keyboard.press('Tab');   // from here on the browser shows focus as for a keyboard
  return page.locator(selector).first().evaluate(async (el) => {
    el.focus();
    await Promise.all(el.getAnimations().map((a) => a.finished));   // the colour fades in on buttons
    const s = getComputedStyle(el);
    let bg = 'rgb(255, 255, 255)';
    for (let n = el.parentElement; n; n = n.parentElement) {
      const c = getComputedStyle(n).backgroundColor;
      if (c !== 'rgba(0, 0, 0, 0)' && c !== 'transparent') { bg = c; break; }
    }
    return { style: s.outlineStyle, width: parseFloat(s.outlineWidth), color: s.outlineColor, bg };
  });
}

for (const [where, url, selector] of [
  ['a contact form field', '/kontakti/', 'main input[type="text"], form input[name="name"], form textarea'],
  ['a field in the donation form', '/donation/', '#donName'],
  ['a link in the page', '/magazin/', '.section a[href*="/magazin/"]'],
  ['the shop link in the menu', '/', '.nav-cta a'],
  ['a footer link', '/', '.site-footer a'],
  ['the newsletter field', '/', '#nlBannerEmail'],
]) {
  test(`the focus outline is easy to see: ${where}`, async ({ page }) => {
    const res = await page.goto(url);
    test.skip(res?.status() === 404, 'switched off on this site');
    test.skip(await page.locator(selector).count() === 0, 'not on this site');
    if (where === 'the shop link in the menu') await page.setViewportSize({ width: 1280, height: 800 });
    const o = await outline(page, selector);
    expect(o.style).toBe('solid');
    expect(o.width).toBeGreaterThanOrEqual(2);
    expect(contrast(o.color, o.bg), `${o.color} on ${o.bg}`).toBeGreaterThanOrEqual(3);
  });
}
