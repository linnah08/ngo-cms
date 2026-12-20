// @ts-check
/**
 * Forms that look broken: fields side by side whose boxes start at different
 * heights, and buttons or labels too narrow for their own text. Both slip past
 * review because they only show at some widths, so this opens every admin page
 * in the side menu and an order with the refund form at two desktop widths, and
 * the main public pages, and measures. Nothing is written except the test order,
 * which is deleted afterwards. A page that 404s is a module this site has
 * switched off and is skipped.
 */
const { test, expect } = require('@playwright/test');
const { execFileSync } = require('child_process');
const path = require('path');

const ROOT = path.join(__dirname, '../..');
const AUTH_FILE = path.join(ROOT, '.playwright-auth.json');

const PUBLIC_PAGES = [
  '/', '/kontakti/', '/kak-da-pomogna/', '/magazin/', '/donation/',
  '/en/', '/en/contacts/', '/en/how-to-help/', '/en/shop/',
];

/** Runs PHP with the site loaded and returns what it prints. */
function php(code) {
  return execFileSync('php', ['-r',
    `$_SERVER['DOCUMENT_ROOT'] = ${JSON.stringify(ROOT)};
     require ${JSON.stringify(ROOT + '/config.php')};
     require_once ${JSON.stringify(ROOT + '/admin/includes/db.php')};
     ${code}`], { cwd: ROOT }).toString().trim();
}

/**
 * Runs in the page. Returns plain-language problems, each naming the element.
 * - clipped: a button, button-styled link or label whose text is wider than its box.
 * - misaligned: two fields in the same form that sit next to each other (their
 *   heights overlap, their widths don't) but whose boxes start more than 3px apart
 *   — the sign of a bottom-aligned row where only some fields have a hint.
 */
function findLayoutProblems() {
  const visible = (el) => {
    const r = el.getBoundingClientRect();
    const cs = getComputedStyle(el);
    // Screen-reader-only text (.sr-only and friends) is 1px on purpose: skip it.
    return r.width > 2 && r.height > 2 && cs.visibility !== 'hidden' && cs.display !== 'none';
  };
  const name = (el) => {
    const id = el.id ? `#${el.id}` : '';
    const text = (el.getAttribute('name') || el.textContent || '').trim().replace(/\s+/g, ' ').slice(0, 30);
    return `${el.tagName.toLowerCase()}${id}${text ? ` "${text}"` : ''}`;
  };
  const problems = [];

  for (const el of document.querySelectorAll('button, a.btn, label, input[type=submit], input[type=button]')) {
    if (!visible(el) || el.closest('.tox, [hidden], [aria-hidden=true]')) continue;
    if (el.scrollWidth > el.clientWidth + 1) {
      problems.push(`clipped: ${name(el)} needs ${el.scrollWidth}px but has ${el.clientWidth}px`);
      continue;
    }
    // Or the box itself runs past the nearest container that hides overflow.
    const r = el.getBoundingClientRect();
    for (let p = el.parentElement; p && p !== document.body; p = p.parentElement) {
      const cs = getComputedStyle(p);
      if (cs.overflowX === 'visible') continue;
      // The first container that handles overflow decides: auto/scroll can be
      // scrolled to, only hidden/clip actually cut the button off.
      if (cs.overflowX !== 'hidden' && cs.overflowX !== 'clip') break;
      const c = p.getBoundingClientRect();
      if (r.right > c.right + 1 || r.left < c.left - 1) {
        problems.push(`clipped: ${name(el)} runs ${Math.round(Math.max(r.right - c.right, c.left - r.left))}px past the edge of its ${p.tagName.toLowerCase()}${p.id ? '#' + p.id : ''}`);
      }
      break;
    }
  }

  const FIELDS = 'input:not([type=hidden]):not([type=checkbox]):not([type=radio]):not([type=submit]):not([type=button]):not([type=file]), select, textarea';
  for (const form of document.querySelectorAll('form')) {
    const fields = [...form.querySelectorAll(FIELDS)].filter(f => visible(f) && !f.closest('.tox'));
    for (let i = 0; i < fields.length; i++) {
      for (let j = i + 1; j < fields.length; j++) {
        const a = fields[i].getBoundingClientRect();
        const b = fields[j].getBoundingClientRect();
        const sideBySide = a.top < b.bottom && b.top < a.bottom && (a.right <= b.left || b.right <= a.left);
        if (sideBySide && Math.abs(a.top - b.top) > 3) {
          problems.push(`misaligned: ${name(fields[i])} starts at ${Math.round(a.top)}px, ${name(fields[j])} beside it at ${Math.round(b.top)}px`);
        }
      }
    }
  }
  return problems;
}

async function expectTidy(page, url) {
  const res = await page.goto(url);
  test.skip(res?.status() === 404, `${url} is switched off on this site`);
  expect(res?.status(), `${url} should load`).toBeLessThan(400);
  await page.waitForLoadState('networkidle');
  // Webfonts change text widths; measure with the real ones.
  await page.evaluate(() => document.fonts.ready);
  const problems = await page.evaluate(findLayoutProblems);
  expect(problems, `${url} has form layout problems`).toEqual([]);
}

for (const url of PUBLIC_PAGES) {
  test(`forms line up on ${url}`, async ({ page }) => {
    await expectTidy(page, url);
  });
}

// A narrower window is where grid rows wrap unevenly and buttons get squeezed.
for (const width of [1280, 1024]) test.describe(`admin at ${width}px`, () => {
  test.use({ storageState: AUTH_FILE, viewport: { width, height: 800 } });

  test('forms line up on every page in the side menu', async ({ page }) => {
    await page.goto('/admin/dashboard.php');
    const links = await page.$$eval('.admin-nav a[href]', as => [...new Set(as
      .map(a => new URL(a.getAttribute('href') || '', location.href))
      .filter(u => u.origin === location.origin && u.pathname.startsWith('/admin/') && !u.pathname.endsWith('logout.php'))
      .map(u => u.pathname + u.search))]);
    expect(links.length, 'the side menu should list admin pages').toBeGreaterThan(5);

    const failures = [];
    for (const url of links) {
      const res = await page.goto(url);
      if (res?.status() === 404) continue;
      await page.waitForLoadState('networkidle');
      await page.evaluate(() => document.fonts.ready);
      for (const p of await page.evaluate(findLayoutProblems)) failures.push(`${url} — ${p}`);
    }
    expect(failures).toEqual([]);
  });

  // Not in the side menu: the form for a new campaign (Admin → Кампании → + Нова кампания).
  test('forms line up on the campaign form', async ({ page }) => {
    const res = await page.goto('/admin/campaigns.php?new=1');
    if (res?.status() === 404) test.skip(true, 'the campaign module is off on this site');
    await expect(page.locator('#campaignForm')).toBeVisible();
    await expectTidy(page, '/admin/campaigns.php?new=1');
  });

  // The partial refund form shipped with its fields at three different heights
  // and its button text cut off — the case this spec was written for.
  test('forms line up on a paid card order (partial refund form)', async ({ page }) => {
    const id = php(`
      $n = 'PW-LAYOUT-' . bin2hex(random_bytes(3));
      get_pdo()->prepare("INSERT INTO orders (order_number, type, status, lang, customer_name, customer_email, items,
          subtotal_eur, shipping_eur, total_eur, payment_method, payment_status, dsk_order_id)
          VALUES (?, 'physical', 'new', 'bg', 'PW Layout', 'pw-layout@test.local', '[]',
          22.38, 0, 22.38, 'card', 'paid', '00000000-0000-0000-0000-000000000000')")->execute([$n]);
      echo get_pdo()->lastInsertId();`);
    try {
      await page.goto(`/admin/order-view.php?id=${id}`);
      await expect(page.locator('#partialRefundForm')).toBeVisible();
      await expectTidy(page, `/admin/order-view.php?id=${id}`);
    } finally {
      php(`get_pdo()->prepare('DELETE FROM orders WHERE id = ?')->execute([${id}]);`);
    }
  });
});

// The campaign form's first label ("Заглавие (BG) — задължително") wraps onto two lines at
// these widths but not at 1280 or 1024, which once dropped its box below its neighbours'.
for (const width of [1440, 1180, 900]) test.describe(`campaign form at ${width}px`, () => {
  test.use({ storageState: AUTH_FILE, viewport: { width, height: 800 } });

  test('forms line up on the campaign form', async ({ page }) => {
    const res = await page.goto('/admin/campaigns.php?new=1');
    if (res?.status() === 404) test.skip(true, 'the campaign module is off on this site');
    await expect(page.locator('#campaignForm')).toBeVisible();
    await expectTidy(page, '/admin/campaigns.php?new=1');
  });

  // An existing campaign also has the bank-transfer form, whose first label
  // ("Име на дарителя — задължително") wraps the same way.
  test('forms line up on a campaign with the bank-transfer form', async ({ page }) => {
    const res = await page.goto('/admin/campaigns.php?new=1');
    if (res?.status() === 404) test.skip(true, 'the campaign module is off on this site');
    const id = Number(php(`echo (int) get_pdo()->query('SELECT MIN(id) FROM campaigns')->fetchColumn();`));
    test.skip(!id, 'no campaign to open');
    await page.goto(`/admin/campaigns.php?edit=${id}`);
    await expect(page.locator('#bd_name')).toBeVisible();
    await expectTidy(page, `/admin/campaigns.php?edit=${id}`);
  });
});
