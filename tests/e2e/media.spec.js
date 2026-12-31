const { test, expect } = require('@playwright/test');
const { login, uniqueSuffix, watchBrowserErrors, createEntry } = require('./support/app');
const { pngUpload } = require('./support/fixtures');

test('сценарий 6: медиа — загрузка, alt и обложка', async ({ page }) => {
  test.setTimeout(90_000);
  const errors = watchBrowserErrors(page);
  const suffix = uniqueSuffix();
  const filename = `e2e-upload-${suffix}.png`;
  const alt = `E2E alt ${suffix}`;

  await login(page);
  await page.goto('/admin/media');

  const uploadResponsePromise = page.waitForResponse(
    (response) => response.url().includes('/admin/media/upload') && response.request().method() === 'POST',
  );
  await page.locator('#media-upload input[type="file"]').setInputFiles(pngUpload(filename));
  const uploadResponse = await uploadResponsePromise;
  const uploadResult = await uploadResponse.json();
  expect(uploadResult.success, JSON.stringify(uploadResult)).toBe(1);
  const storedName = uploadResult.file.name;

  const tile = page.locator('.media-tile', { hasText: storedName }).first();
  await expect(tile).toBeVisible({ timeout: 30_000 });

  await tile.locator('input[name="alt"]').fill(alt);
  await tile.locator('form:has(input[name="alt"]) button[type="submit"]').click();
  await expect(page.locator('.alert-success')).toBeVisible();
  await expect(page.locator('.media-tile', { hasText: storedName }).first().locator('input[name="alt"]')).toHaveValue(alt);

  const title = `Запись с обложкой ${suffix}`;
  const slug = `e2e-cover-${suffix}`;
  await createEntry(page, { title, slug, body: `Текст обложки ${suffix}` });

  await page.locator('#cover-choose').click();
  const picker = page.locator('#media-picker');
  await expect(picker).toBeVisible();
  const item = picker.locator(`.media-picker-item img[alt="${alt}"]`).first();
  await expect(item).toBeVisible();
  await item.click();

  await expect(picker).toBeHidden();
  await expect(page.locator('#cover_id')).not.toHaveValue('');
  await expect(page.locator('#cover-preview img')).toBeVisible();

  await page.locator('#post-form button[type="submit"].btn-primary').click();
  await expect(page.locator('.alert-success')).toBeVisible();

  await page.goto(`/${slug}`);
  await expect(page.locator('img.m-cover')).toBeVisible();
  expect(errors, errors.join('\n')).toEqual([]);
});
