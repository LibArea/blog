const { test, expect } = require('@playwright/test');
const { login, watchBrowserErrors } = require('./support/app');

test('сценарий 9: переключение темы', async ({ page }) => {
  const errors = watchBrowserErrors(page);
  const assetStatuses = [];
  page.on('response', (response) => {
    if (response.url().includes('/theme-asset')) {
      assetStatuses.push(response.status());
    }
  });

  await login(page);
  await page.goto('/admin/themes');

  const activate = page.locator('form[action$="/themes/activate"]:has(input[name="slug"][value="habra"]) button[type="submit"]');
  await activate.click();
  await expect(page.locator('.alert-success')).toBeVisible();

  try {
    assetStatuses.length = 0;
    await page.goto('/');
    const styles = await page.locator('link[rel="stylesheet"]').evaluateAll(
      (links) => links.map((link) => link.href),
    );
    expect(styles.some((href) => href.includes('/theme-asset') && href.includes('s=habra'))).toBe(true);
    expect(assetStatuses.length).toBeGreaterThan(0);
    expect(assetStatuses.every((status) => status === 200)).toBe(true);

    await page.goto('/admin/themes');
    const restore = page.locator('form[action$="/themes/activate"]:has(input[name="slug"][value="default"]) button[type="submit"]');
    await restore.click();
    await expect(page.locator('.alert-success')).toBeVisible();

    await page.goto('/');
    const defaultStyles = await page.locator('link[rel="stylesheet"]').evaluateAll(
      (links) => links.map((link) => link.href),
    );
    expect(defaultStyles.some((href) => href.includes('/theme-asset') && href.includes('s=default'))).toBe(true);
    expect(defaultStyles.some((href) => href.includes('s=habra'))).toBe(false);
  } finally {
    await page.goto('/admin/themes');
    const restore = page.locator('form[action$="/themes/activate"]:has(input[name="slug"][value="default"]) button[type="submit"]');
    if ((await restore.count()) > 0) {
      await restore.click();
      await expect(page.locator('.alert-success')).toBeVisible();
    }
  }

  expect(errors, errors.join('\n')).toEqual([]);
});
