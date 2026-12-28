// @ts-check
/**
 * The donation page with an open campaign: under the amount there is a
 * „Дари сега“ button that takes the donor down to their details. On a phone
 * those are almost two screens below the amount, and donors did not find them.
 * Runs at desktop and phone width. Makes its own campaign and deletes it.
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
     require_once ${JSON.stringify(ROOT + '/includes/campaigns.php')};
     ${code}`], { cwd: ROOT }).toString().trim();
}

/** @type {{id: string, slug: string}} */
let campaign;

test.beforeAll(() => {
  const [id, slug] = php(`
    $slug = 'pw-tile-' . bin2hex(random_bytes(4));
    echo campaign_save(['slug' => $slug, 'title' => 'Покрив', 'title_en' => 'Roof', 'goal_eur' => 200,
      'status' => 'active', 'end_date' => null, 'image' => '', 'text' => '<p>Текст</p>']), ' ', $slug;`).split(' ');
  campaign = { id, slug };
});

test.afterAll(() => {
  if (campaign) php(`get_pdo()->prepare('DELETE FROM campaigns WHERE id = ?')->execute([${Number(campaign.id)}]);`);
});

/** The page with our campaign ticked, and the parts of its tile. */
async function open(page, base = '/donation/') {
  const res = await page.goto(`${base}?campaign=${campaign.slug}`);
  test.skip(res?.status() === 404, 'donations are switched off on this site');
  const tile = page.locator('[data-don-tile]', { has: page.locator(`[value="${campaign.slug}"]`) });
  return { tile, sum: tile.locator('[data-don-sum]'), next: tile.locator('[data-don-next]'), error: tile.locator('[data-don-error]') };
}

for (const [base, label] of [['/donation/', 'Дари сега'], ['/en/donation/', 'Donate now']]) {
  test(`the button under the amount leads to the donor's details on ${base}`, async ({ page }) => {
    const { sum, next } = await open(page, base);
    await expect(next).toContainText(label);
    expect((await next.boundingBox())?.height).toBeGreaterThanOrEqual(44);
    await sum.fill('20');
    await next.click();

    const summary = page.locator('#donSummary');
    await expect(summary).toBeFocused();
    await expect(summary).toContainText('20');
    await expect(page.locator('#donName')).toBeInViewport();
    // Not hidden behind the sticky header.
    await expect.poll(() => page.evaluate(() =>
      document.getElementById('donSummary').getBoundingClientRect().top
        - document.querySelector('.site-header').getBoundingClientRect().bottom)).toBeGreaterThanOrEqual(0);
    expect(new URL(page.url()).pathname).toBe(base);   // nothing was sent
  });
}

test('without an amount it says so and stays there', async ({ page }) => {
  const { sum, next, error } = await open(page);
  await expect(error).toBeHidden();
  await next.click();
  await expect(error).toBeVisible();
  await expect(error).toContainText('Напиши сума поне 1 € за „Покрив“.');
  await expect(sum).toBeFocused();
  await expect(sum).toHaveAttribute('aria-invalid', 'true');

  await sum.fill('60000');
  await next.click();
  await expect(error).toContainText('50 000');

  await sum.fill('20.5');
  await next.click();
  await expect(error).toContainText('цели евро');

  await sum.fill('20');
  await expect(error).toBeHidden();
  await expect(sum).not.toHaveAttribute('aria-invalid', 'true');
});

test('it works with the keyboard', async ({ page }) => {
  const { sum, next } = await open(page);
  await sum.fill('20');
  await next.focus();
  await page.keyboard.press('Space');
  await expect(page.locator('#donSummary')).toBeFocused();
});

test('an unticked tile shows no button', async ({ page }) => {
  const { tile, next } = await open(page);
  await expect(next).toBeVisible();
  await tile.locator('[data-don-pick]').uncheck();
  await expect(next).toBeHidden();
});
