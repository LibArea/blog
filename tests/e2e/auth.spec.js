const { test, expect } = require('@playwright/test');
const { login, logout, watchBrowserErrors } = require('./support/app');

test('сценарий 1: вход и выход администратора', async ({ page }) => {
  const errors = watchBrowserErrors(page);

  await login(page);
  await expect(page.locator('.admin-nav')).toBeVisible();

  await logout(page);

  await page.goto('/admin');
  await expect(page).toHaveURL(/\/login/);
  await expect(page.locator('#email')).toBeVisible();

  expect(errors, errors.join('\n')).toEqual([]);
});
