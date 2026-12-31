const { test, expect } = require('@playwright/test');
const { login, uniqueSuffix, watchBrowserErrors } = require('./support/app');

test('сценарий 8: сохранение настроек сайта', async ({ page }) => {
  const errors = watchBrowserErrors(page);
  const newName = `E2E блог ${uniqueSuffix()}`;

  await login(page);
  await page.goto('/admin/settings?tab=site');
  await expect(page.locator('#site_name')).toBeVisible();

  await page.locator('#site_name').fill(newName);
  await page.locator('form:has(input[name="section"][value="site"]) button[type="submit"]').click();
  await expect(page.locator('.alert-success')).toBeVisible();

  await page.goto('/');
  await expect(page.locator('.m-brand')).toContainText(newName);

  await page.goto('/admin/settings?tab=site');
  await expect(page.locator('#site_name')).toHaveValue(newName);
  expect(errors, errors.join('\n')).toEqual([]);
});
