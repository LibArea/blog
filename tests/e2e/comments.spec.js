const { test, expect } = require('@playwright/test');
const { login, uniqueSuffix, watchBrowserErrors, createEntry } = require('./support/app');

test('сценарий 7: комментарий и модерация', async ({ page, browser }) => {
  test.setTimeout(90_000);
  const adminErrors = watchBrowserErrors(page);
  const suffix = uniqueSuffix();
  const title = `Запись для комментария ${suffix}`;
  const slug = `e2e-comment-${suffix}`;
  const comment = `Гостевой комментарий ${suffix}`;
  const baseURL = process.env.E2E_BASE_URL || 'http://127.0.0.1:8080';

  await login(page);
  await createEntry(page, { title, slug, body: `Текст записи ${suffix}` });

  const guestContext = await browser.newContext({ baseURL, locale: 'ru-RU' });
  const guest = await guestContext.newPage();
  const guestErrors = watchBrowserErrors(guest);

  await guest.goto(`/${slug}`);
  await guest.locator('input[name="author_name"]').fill('Гость E2E');
  await guest.locator('input[name="author_email"]').fill('guest-e2e@example.com');
  await guest.locator('textarea[name="content"]').fill(comment);
  await guest.locator('#comments form[action$="/comment"] button[type="submit"]').click();
  await expect(guest.locator('#comments .m-alert-ok')).toBeVisible();

  await page.goto('/admin/comments?status=pending');
  const card = page.locator('.card', { hasText: comment }).first();
  await expect(card).toBeVisible();
  await card.locator('form:has(input[name="status"][value="approved"]) button[type="submit"]').click();
  await expect(page.locator('.alert-success')).toBeVisible();

  await guest.reload();
  await expect(guest.locator('#comments')).toContainText(comment);
  await page.goto('/admin/comments');

  expect(adminErrors, adminErrors.join('\n')).toEqual([]);
  expect(guestErrors, guestErrors.join('\n')).toEqual([]);
  await guestContext.close();
});
