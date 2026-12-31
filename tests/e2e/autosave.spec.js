const { test, expect } = require('@playwright/test');
const { login, uniqueSuffix, watchBrowserErrors, createEntry } = require('./support/app');

test('сценарий 4: черновик и восстановление автосохранения', async ({ page }) => {
  test.setTimeout(90_000);
  const errors = watchBrowserErrors(page);
  const suffix = uniqueSuffix();
  const title = `Черновик ${suffix}`;
  const slug = `e2e-draft-${suffix}`;
  const body = `Исходный текст ${suffix}`;
  const newTitle = `Автосохранение ${suffix}`;
  const newBody = `Изменённый текст ${suffix}`;

  await login(page);
  await createEntry(page, { title, slug, body, status: 'draft' });
  await expect(page.locator('#autosave-status')).toHaveClass(/d-none/);

  await page.locator('#title').fill(newTitle);
  const editor = page.locator('#editorjs [contenteditable="true"]').first();
  await editor.click();
  await editor.fill(newBody);

  const saved = page.waitForResponse(
    (response) => response.url().includes('/autosave')
      && response.request().method() === 'POST'
      && response.ok(),
    { timeout: 45_000 },
  );
  await saved;
  await expect(page.locator('#autosave-status')).toHaveText(/^Автосохранение: \d/);

  await page.reload();
  await expect(page.locator('#autosave-banner')).toBeVisible();
  await page.locator('#autosave-apply').click();

  await expect(page.locator('#title')).toHaveValue(newTitle);
  await expect(page.locator('#editorjs')).toContainText(newBody);
  expect(errors, errors.join('\n')).toEqual([]);
});
