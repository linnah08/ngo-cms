// @ts-check
// Съдържание → Проекти → a project: "Избери от библиотека" adds the picked photo.
// It once did nothing at all, because the shared admin footer replaced the page's
// own picker with an old one that looked for a layout that no longer exists.
const { test, expect } = require('@playwright/test');
const path = require('path');

const AUTH_FILE = path.join(__dirname, '../..', '.playwright-auth.json');
const PICKED    = '/assets/images/logo.png';

test.use({ storageState: AUTH_FILE });

test('picking a library photo adds it to the project', async ({ page }) => {
  const errors = [];
  page.on('pageerror', (e) => errors.push(e.message));
  // A known library, so the test doesn't depend on which uploads this checkout has.
  await page.route('**/admin/media-library-ajax.php*', (route) =>
    route.fulfill({ json: { images: [{ path: PICKED }] } }));

  await page.goto('/admin/pages.php?page=projects&edit=new');
  await page.getByRole('button', { name: 'Избери от библиотека' }).click();
  await page.locator(`#mediaLibGrid .mlib-item[data-path="${PICKED}"]`).click();

  await expect(page.locator(`.proj-thumbs img[src="${PICKED}"]`)).toBeVisible();
  const field = await page.locator('.proj-images-field').inputValue();
  expect(JSON.parse(field)).toContain(PICKED);
  expect(errors).toEqual([]);
});
