// @ts-check
// Admin drafts and fields that repeat once per row (a product's variants, a
// campaign's expenses). The draft once kept only the last row's value and put it
// back into every row — all of Лафетки's variants ended up named „Очи в Очи“.
// Each row must get its own value back, and an old one-value draft must not spread.
const { test, expect } = require('@playwright/test');
const path = require('path');

test.use({ storageState: path.join(__dirname, '../../.playwright-auth.json') });

const KEY = 'autosave:product:new';

async function openWithDraft(page, data) {
  await page.goto('/admin/product-edit.php');
  await page.evaluate(([k, d]) => localStorage.setItem(k, JSON.stringify({ ts: Date.now(), data: d })), [KEY, data]);
  await page.reload();
}

async function addRows(page, labels) {
  await page.evaluate((ls) => {
    document.getElementById('productVariantsPanel').style.display = '';
    ls.forEach(() => addPvRow());
    const inputs = document.querySelectorAll('#pvBody input[name="pv_label_bg[]"]');
    ls.forEach((l, i) => { inputs[i].value = l; });
  }, labels);
}

const labels = (page) => page.$$eval('#pvBody input[name="pv_label_bg[]"]', (els) => els.map((e) => e.value));

test.afterEach(async ({ page }) => {
  await page.evaluate((k) => localStorage.removeItem(k), KEY);
});

test('the draft keeps every row and puts each value back in its own row', async ({ page }) => {
  await page.goto('/admin/product-edit.php');
  await page.evaluate((k) => localStorage.removeItem(k), KEY);
  await addRows(page, ['Ледоразбивачи', 'Семейни Хроники', 'Очи в Очи']);
  await page.locator('#pvBody input[name="pv_label_bg[]"]').first().dispatchEvent('input');
  await expect.poll(async () => page.evaluate((k) => {
    const raw = localStorage.getItem(k);
    return raw ? JSON.parse(raw).data['pv_label_bg[]'] : null;
  }, KEY), { timeout: 6000 }).toEqual(['Ледоразбивачи', 'Семейни Хроники', 'Очи в Очи']);

  await openWithDraft(page, { 'pv_label_bg[]': ['Ледоразбивачи', 'Семейни Хроники', 'Очи в Очи'] });
  await addRows(page, ['', '', '']);
  await page.click('#_asRestore');
  expect(await labels(page)).toEqual(['Ледоразбивачи', 'Семейни Хроники', 'Очи в Очи']);
});

test('an old draft with one value for all rows is not spread over them', async ({ page }) => {
  await openWithDraft(page, { name_bg: 'Лафетки', 'pv_label_bg[]': 'Очи в Очи' });
  await addRows(page, ['Ледоразбивачи', 'Семейни Хроники', 'Очи в Очи']);
  await page.click('#_asRestore');
  expect(await labels(page)).toEqual(['Ледоразбивачи', 'Семейни Хроники', 'Очи в Очи']);
  expect(await page.inputValue('input[name="name_bg"]')).toBe('Лафетки');
});

test('rows added or removed since the draft are left alone', async ({ page }) => {
  await openWithDraft(page, { 'pv_label_bg[]': ['А', 'Б'] });
  await addRows(page, ['Ледоразбивачи', 'Семейни Хроники', 'Очи в Очи']);
  await page.click('#_asRestore');
  expect(await labels(page)).toEqual(['Ледоразбивачи', 'Семейни Хроники', 'Очи в Очи']);
});
