const { test, expect } = require('@playwright/test');
const { login, uniqueSuffix, watchBrowserErrors } = require('./support/app');

test('сценарий 3: создание и публикация записи через редактор', async ({ page }) => {
  const errors = watchBrowserErrors(page);
  const suffix = uniqueSuffix();
  const title = `E2E запись ${suffix}`;
  const slug = `e2e-post-${suffix}`;
  const body = `Текст E2E-записи ${suffix}`;

  await login(page);
  await page.goto('/admin/entries/create');
  await expect(page.locator('#post-form')).toBeVisible();

  await page.locator('#title').fill(title);
  await page.locator('#slug').fill(slug);

  const editor = page.locator('#editorjs [contenteditable="true"]').first();
  await expect(editor).toBeVisible();
  await editor.click();
  await editor.fill(body);

  await page.locator('#status').selectOption('published');
  await page.locator('#post-form button[type="submit"].btn-primary').click();

  await expect(page).toHaveURL(/\/admin\/entries\/\d+\/edit/);
  await expect(page.locator('.alert-success')).toBeVisible();

  await page.goto('/admin/entries');
  await expect(page.locator('body')).toContainText(title);

  const response = await page.goto(`/${slug}`);
  expect(response).not.toBeNull();
  expect(response.status()).toBe(200);
  await expect(page.locator('body')).toContainText(title);
  await expect(page.locator('body')).toContainText(body);

  expect(errors, errors.join('\n')).toEqual([]);
});
