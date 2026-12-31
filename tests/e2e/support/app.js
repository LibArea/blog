const { expect } = require('@playwright/test');

const credentials = {
  email: process.env.E2E_EMAIL || 'e2e@example.com',
  password: process.env.E2E_PASSWORD || 'E2ePass-2026-qa',
};

/** Уникальный суффикс, чтобы сценарии не зависели от порядка запуска. */
function uniqueSuffix() {
  return `${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
}

/**
 * Собирает ошибки страницы и консоли браузера.
 * Вызывать до первого page.goto().
 */
function watchBrowserErrors(page) {
  const errors = [];
  page.on('pageerror', (error) => errors.push(`pageerror: ${error.message}`));
  page.on('console', (message) => {
    if (message.type() === 'error') {
      errors.push(`console: ${message.text()}`);
    }
  });
  return errors;
}

async function login(page) {
  await page.goto('/login');
  await page.locator('#email').fill(credentials.email);
  await page.locator('#password').fill(credentials.password);
  await page.locator('form[method="post"] button[type="submit"]').first().click();
  await page.waitForURL(/\/account(?:\/|$|\?)/);
  await page.goto('/admin');
  await expect(page).toHaveURL(/\/admin(?:\/|$|\?)/);
  await expect(page.locator('.admin-nav')).toBeVisible();
}

async function logout(page) {
  await page.locator('form[action$="/logout"] button[type="submit"]').click();
  await page.waitForURL((url) => !url.pathname.startsWith('/admin'));
}

/** Создать запись через редактор и вернуть URL её страницы редактирования. */
async function createEntry(page, { title, slug, body, status = 'published' }) {
  await page.goto('/admin/entries/create');
  await page.locator('#title').fill(title);
  await page.locator('#slug').fill(slug);

  const editor = page.locator('#editorjs [contenteditable="true"]').first();
  await expect(editor).toBeVisible();
  await editor.click();
  await editor.fill(body);

  await page.locator('#status').selectOption(status);
  await page.locator('#post-form button[type="submit"].btn-primary').click();
  await expect(page).toHaveURL(/\/admin\/entries\/\d+\/edit/);
  await expect(page.locator('.alert-success')).toBeVisible();

  return page.url();
}

module.exports = {
  credentials,
  uniqueSuffix,
  watchBrowserErrors,
  login,
  logout,
  createEntry,
};
