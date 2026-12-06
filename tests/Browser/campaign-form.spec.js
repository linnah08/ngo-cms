// @ts-check
/**
 * Admin → Кампании → + Нова кампания: the address fills itself from the title,
 * and „+ Добави разход“ adds a row whose fields have their own ids (so labels
 * and the ✦ Translate button belong to that row, not the first one).
 */
const { test, expect } = require('@playwright/test');
const path = require('path');

test.use({ storageState: path.join(__dirname, '../../.playwright-auth.json') });

test('new campaign form: address from title, expense rows of their own', async ({ page }) => {
  const res = await page.goto('/admin/campaigns.php?new=1');
  if (res?.status() === 404) test.skip(true, 'the campaign module is off on this site');

  await page.fill('#title', 'Летен лагер 2027');
  await expect(page.locator('#slug')).toHaveValue('leten-lager-2027');

  await page.click('#addExpRow');
  await page.click('#addExpRow');
  const rows = page.locator('.exp-row');
  await expect(rows).toHaveCount(3);

  const ids = await rows.evaluateAll(rs => rs.map(r => {
    const bg = r.querySelector('input[name="exp_label[]"]');
    const en = r.querySelector('input[name="exp_label_en[]"]');
    return { bg: bg.id, from: en.getAttribute('data-translate-from'), label: r.querySelector(`label[for="${bg.id}"]`) !== null,
             buttons: r.querySelectorAll('button.btn--outline').length };
  }));
  expect(new Set(ids.map(i => i.bg)).size).toBe(3);
  for (const i of ids) {
    expect(i.from).toBe(i.bg);
    expect(i.label).toBe(true);
  }
  // Every row has the same number of ✦ Translate buttons (one, or none when AI helpers are off).
  expect(new Set(ids.map(i => i.buttons)).size).toBe(1);
  expect(ids[0].buttons).toBeLessThanOrEqual(1);
});
