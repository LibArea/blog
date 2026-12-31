# E2E-сценарии админки и редактора

Документ описывает минимальный браузерный контур для проверки админки и редактора
перед 1.0. Цель — 9 happy-path сценариев через Playwright в отдельной CI-джобе,
не заменяющих 856 юнит-тестов и PHP-интеграционные тесты.

## Выбор инструмента

Используем **Playwright** (`@playwright/test`), а не Puppeteer:

- встроенный `expect` с автоожиданиями и понятными ошибками;
- trace, screenshot и video при падении;
- HTML- и list-репорты;
- единый API для локального запуска и CI;
- не требует ручного управления браузером в тестах.

Puppeteer тоже подходит, но потребует самодельных ожиданий, скриншотов и
управления жизненным циклом браузера.

## Предпосылки

- Node.js 20+ и `package.json` с devDependency `@playwright/test`.
- Установленный браузер: `npx playwright install --with-deps chromium`.
- Отдельная БД `myblog_e2e`, установленная через `bin/install.php`.
- PHP-сервер на `127.0.0.1:8080`:
  `php -S 127.0.0.1:8080 -t public tests/e2e/router.php` (роутер отдаёт существующие
  файлы из `public/` как статику, остальное — в `public/index.php`).
- E2E-настройки в БД:
  - `auth.totp_required_roles = ''` — иначе админ без TOTP не войдёт в админку;
  - `captcha.provider = 'none'` — формы не зависят от внешней капчи;
  - `comments.enabled = '1'`, `comments.moderation = '1'`,
    `comments.guests_allowed = '1'` — для сценария модерации.
- Селекторы: по возможности использовать существующие `id` (`#title`, `#slug`,
  `#status`, `#content-json`, `#autosave-banner`, `#autosave-apply`,
  `#editorjs`, `#post-form`), а для новых элементов добавить `data-testid`
  вместо привязки к русскому/английскому тексту.
- Тестовые данные уникальны: к заголовкам и slug добавляется случайный суффикс.
- Сценарии выполняются последовательно (`workers: 1`) на общей тестовой БД;
  каждый сценарий создаёт свои сущности и не зависит от порядка запуска.

## Сценарии

| № | Сценарий | Шаги | Проверки |
|---|---|---|---|
| 1 | Вход и выход администратора | Открыть `/login`, заполнить email/пароль, войти; перейти в `/admin`; выйти через POST-форму; снова открыть `/admin`. | После входа доступен `/admin`; после выхода `/admin` перенаправляет на вход; ошибок в консоли браузера нет. |
| 2 | Дымовая навигация по админке | Под администратором открыть `/admin`, `/admin/entries`, `/admin/media`, `/admin/status`, `/admin/settings`. | Все страницы отвечают 200, ключевые заголовки видимы, нет `pageerror` и ошибок консоли. |
| 3 | Создание и публикация записи через редактор | Открыть `/admin/entries/create`; заполнить `#title`, `#slug`, тело EditorJS в `#editorjs`; выбрать статус `published`; сохранить. | Есть флеш успеха; запись видна в `/admin/entries`; публичный `/{slug}` открывается и содержит заголовок и текст. |
| 4 | Черновик и восстановление автосохранения | Создать черновик, открыть его edit-страницу; изменить заголовок и текст; дождаться POST `/admin/entries/{id}/autosave`; перезагрузить страницу; применить автосохранение. | После перезагрузки виден `#autosave-banner`; после `#autosave-apply` поля содержат сохранённые значения; ошибок нет. |
| 5 | Ревизии: сравнение и восстановление | Открыть опубликованную запись; изменить заголовок/текст и сохранить; открыть список ревизий; посмотреть diff/предпросмотр; восстановить предыдущую ревизию. | В списке появилась новая ревизия; diff открывается; после восстановления публичная страница показывает старый заголовок/текст. |
| 6 | Медиа: загрузка, alt и обложка | Открыть `/admin/media`; загрузить маленький PNG/JPEG из фикстуры; изменить alt; при наличии сценария обложки выбрать файл в редакторе записи. | Файл появился в списке и доступен по URL; alt сохранился; выбранная обложка отображается в редакторе и на публичной странице. |
| 7 | Комментарий и модерация | На публичной странице записи отправить гостевой комментарий; войти админом; открыть `/admin/comments`; одобрить комментарий. | Комментарий появился в очереди модерации; после одобрения виден на публичной странице; повторное открытие админки не показывает ошибок. |
| 8 | Сохранение настроек сайта | Открыть `/admin/settings?tab=site`; изменить название сайта; сохранить. | Есть флеш успеха; новое название отображается в шапке публичной страницы; значение сохраняется после перезагрузки. |
| 9 | Переключение темы | Открыть `/admin/themes`; активировать тему `habra`; открыть главную; вернуть `default`. | Главная отдаёт разметку и CSS выбранной темы (запросы `/theme-asset` успешны); после возврата снова используется `default`. |

## Playwright-конфигурация

Ориентир для `playwright.config.js`:

```js
// playwright.config.js
const { defineConfig, devices } = require('@playwright/test');

module.exports = defineConfig({
  testDir: './tests/e2e',
  fullyParallel: false,
  workers: 1,
  retries: process.env.CI ? 1 : 0,
  timeout: 60_000,
  expect: { timeout: 10_000 },
  reporter: process.env.CI
    ? [['list'], ['html', { outputFolder: 'playwright-report', open: 'never' }]]
    : 'list',
  outputDir: 'test-results',
  use: {
    baseURL: process.env.E2E_BASE_URL || 'http://127.0.0.1:8080',
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
    video: 'retain-on-failure',
    locale: 'ru-RU',
  },
  projects: [
    { name: 'chromium', use: { ...devices['Desktop Chrome'] } },
  ],
});
```

Для локального запуска:

```bash
npm install
npm ci
npx playwright install --with-deps chromium
npx playwright test
```

`package.json` должен содержать скрипт `"e2e": "playwright test"` и
`devDependencies: { "@playwright/test": "..." }`; `package-lock.json` нужно
закоммитить, чтобы CI использовал `npm ci`.

## CI-джоба

Добавить в `.github/workflows/ci.yml` отдельную джобу **после** `checks` и
`mariadb`. Она использует MySQL 8.0, PHP 8.2 и Node 20; PHP-матрицу не
размножает.

```yaml
  e2e:
    runs-on: ubuntu-latest
    timeout-minutes: 20

    services:
      mysql:
        image: mysql:8.0
        env:
          MYSQL_ALLOW_EMPTY_PASSWORD: 'yes'
        ports:
          - 3306:3306
        options: >-
          --health-cmd="mysqladmin ping -h 127.0.0.1 --silent"
          --health-interval=10s
          --health-timeout=5s
          --health-retries=10

    env:
      TEST_DB_HOST: 127.0.0.1
      TEST_DB_PORT: '3306'
      TEST_DB_USER: root
      TEST_DB_PASS: ''
      E2E_BASE_URL: http://127.0.0.1:8080
      E2E_EMAIL: e2e@example.com
      E2E_PASSWORD: E2ePass-2026-qa

    steps:
      - uses: actions/checkout@v4

      - name: PHP 8.2
        uses: shivammathur/setup-php@v2
        with:
          php-version: '8.2'
          extensions: mbstring, pdo_mysql, gd, zip, fileinfo, exif
          coverage: none

      - name: Node.js
        uses: actions/setup-node@v4
        with:
          node-version: '20'

      - name: Composer
        run: composer install --no-interaction --prefer-dist --no-progress

      - name: Node dependencies
        run: npm ci

      - name: Playwright Chromium
        run: npx playwright install --with-deps chromium

      - name: Prepare writable directories
        run: |
          mkdir -p public/uploads storage/cache storage/logs storage/keys storage/backups
          chmod -R u+rwX public/uploads storage config

      - name: Install E2E database
        run: |
          set -e
          php bin/install.php \
            --host="$TEST_DB_HOST" \
            --port="$TEST_DB_PORT" \
            --name=myblog_e2e \
            --user="$TEST_DB_USER" \
            --pass="$TEST_DB_PASS" \
            --email="$E2E_EMAIL" \
            --username=e2eadmin \
            --password="$E2E_PASSWORD" \
            --site-name='E2E blog' \
            --site-description='E2E test'

      - name: Prepare E2E settings
        run: |
          mysql --protocol=tcp -h "$TEST_DB_HOST" -P "$TEST_DB_PORT" \
            -u "$TEST_DB_USER" myblog_e2e <<'SQL'
          INSERT INTO settings (setting_key, setting_value) VALUES
            ('auth.totp_required_roles', ''),
            ('captcha.provider', 'none'),
            ('comments.enabled', '1'),
            ('comments.moderation', '1'),
            ('comments.guests_allowed', '1')
          ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value);
          SQL

      - name: Start PHP server
        run: |
          set -e
          PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8080 -t public tests/e2e/router.php \
            > storage/logs/e2e-server.log 2>&1 &
          echo $! > /tmp/php-e2e.pid
          for i in $(seq 1 30); do
            if curl -fsS http://127.0.0.1:8080/login > /dev/null; then
              exit 0
            fi
            sleep 1
          done
          cat storage/logs/e2e-server.log
          exit 1

      - name: Playwright
        run: npx playwright test

      - name: Upload E2E artifacts
        if: failure()
        uses: actions/upload-artifact@v4
        with:
          name: playwright-e2e
          path: |
            test-results/
            playwright-report/
            storage/logs/e2e-server.log
          if-no-files-found: ignore

      - name: Stop PHP server
        if: always()
        run: |
          if [ -f /tmp/php-e2e.pid ]; then
            kill "$(cat /tmp/php-e2e.pid)" || true
          fi
```

## Изоляция и стабильность

- `workers: 1` и отдельная БД `myblog_e2e`: сценарии меняют настройки, темы,
  записи и комментарии, поэтому параллельный запуск на одной БД небезопасен.
- После появления стабильного набора можно ускорять через отдельную БД на
  worker или сброс снапшота между сценариями.
- Встроенный PHP-сервер однонитевой; в Linux CI `PHP_CLI_SERVER_WORKERS=4`
  позволяет браузеру параллельно получать CSS/JS, не блокируя запросы.
- Внешние сервисы не используются: капча отключена, письма не отправляются,
  тестовые изображения лежат в `tests/e2e/fixtures/`.
- При падении сохраняются trace, screenshot, video и лог PHP-сервера; это
  первое, что нужно смотреть при разборе красного E2E.
- Для E2E-тестов не используются рабочие `.env` и рабочая БД.

## Критерии готовности задачи

- [x] В `package.json` добавлены `@playwright/test`, скрипт `e2e`, закоммичен `package-lock.json`.
- [x] Добавлены `playwright.config.js` и `tests/e2e/` с 9 сценариями выше.
- [x] Селекторы опираются на существующие `id`/`name`/`action`; отдельные `data-testid` не потребовались.
- [x] В `.github/workflows/ci.yml` добавлена джоба `e2e` с MySQL 8.0, PHP 8.2 и Node 20.
- [x] В `package.json` нет лишних runtime-зависимостей; Playwright остаётся devDependency.
- [x] Красный E2E-прогон прикладывает `playwright-report`, `test-results` и лог сервера.
- [x] Локальный запуск описан в `docs/e2e.md` и проверен на чистой БД.
