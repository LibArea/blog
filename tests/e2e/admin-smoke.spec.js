const { test, expect } = require('@playwright/test');
const { login, watchBrowserErrors } = require('./support/app');

const adminPages = [
  '/admin',
  '/admin/entries',
  '/admin/media',
  '/admin/status',
  '/admin/settings',
];

test('сценарий 2: дымовая навигация по админке', async ({ page }) => {
  const errors = watchBrowserErrors(page);

  await login(page);

  for (const path of adminPages) {
    const response = await page.goto(path);
    expect(response, `нет ответа для ${path}`).not.toBeNull();
    expect(response.status(), `HTTP-статус ${path}`).toBe(200);
    await expect(page.locator('.admin-nav'), `меню админки на ${path}`).toBeVisible();
    await expect(page.locator('main'), `основная область на ${path}`).toBeVisible();
  }

  expect(errors, errors.join('\n')).toEqual([]);
});
