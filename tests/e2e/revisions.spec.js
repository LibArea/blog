const { test, expect } = require('@playwright/test');
const { login, uniqueSuffix, watchBrowserErrors, createEntry } = require('./support/app');

test('сценарий 5: ревизии — сравнение и восстановление', async ({ page }) => {
  test.setTimeout(90_000);
  const errors = watchBrowserErrors(page);
  const suffix = uniqueSuffix();
  const oldTitle = `Старая версия ${suffix}`;
  const newTitle = `Новая версия ${suffix}`;
  const slug = `e2e-revision-${suffix}`;
  const oldBody = `Первый текст ${suffix}`;
  const newBody = `Второй текст ${suffix}`;

  await login(page);
  await createEntry(page, { title: oldTitle, slug, body: oldBody });

  await page.locator('#title').fill(newTitle);
  const editor = page.locator('#editorjs [contenteditable="true"]').first();
  await editor.click();
  await editor.fill(newBody);
  await page.locator('#post-form button[type="submit"].btn-primary').click();
  await expect(page.locator('.alert-success')).toBeVisible();

  const revisionButtons = page.locator('[data-revision-diff]');
  expect(await revisionButtons.count()).toBeGreaterThanOrEqual(2);
  const oldRevision = page.locator('li', { hasText: oldTitle }).filter({
    has: page.locator('[data-revision-diff]'),
  }).first();
  await expect(oldRevision).toBeVisible();
  await oldRevision.locator('[data-revision-diff]').click();

  const modal = page.locator('#revision-preview');
  await expect(modal).toBeVisible();
  await expect(modal.locator('#revision-preview-body')).toContainText(suffix);
  await modal.locator('.btn-close').click();
  await expect(modal).toBeHidden();

  page.once('dialog', (dialog) => dialog.accept());
  await oldRevision.locator('button[form^="revision-restore-"]').click();
  await expect(page.locator('.alert-success')).toBeVisible();

  await page.goto(`/${slug}`);
  await expect(page.locator('body')).toContainText(oldTitle);
  await expect(page.locator('body')).toContainText(oldBody);
  expect(errors, errors.join('\n')).toEqual([]);
});
