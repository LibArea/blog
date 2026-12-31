# Безопасность

Целевая модель — блог-движок с мультиролевой админкой. В этом документе
зафиксированы модель доверия, ключевые механизмы защиты и **сознательные
компромиссы**, чтобы их не «починили» вслепую.

## Модель доверия

- **Неаутентифицированные посетители.** Могут читать, искать, отправлять
  комментарии (с антиспамом и модерацией), оставлять реакции, слать форму
  контакта. Не имеют доступа к административным разделам.
- **Зарегистрированные пользователи.** То же, что посетители, плюс комментировать,
  личный кабинет, 2FA.
- **Роли `moderator` / `editor`.** Модерация и ведение контента без системных прав.
- **Роль `admin`.** Всё. **Плагины и темы выполняют код с правами ядра** — это
  привилегия уровня admin.

## Границы ответственности

- Это код движка, а не «запущенный сайт». Защита зависит и от конфигурации
  сервера: DocumentRoot должен указывать на `public/`, сайт должен работать по
  HTTPS.
- Администратор должен устанавливать только доверенные плагины и темы: они
  исполняют код с полными правами ядра.

## Сознательные компромиссы

Здесь перечислены решения, которые выглядят как недоработка, но приняты осознанно.
Не заменяйте их «более безопасным» кодом без понимания, почему они такие.

1. **CSRF-кука не `HttpOnly`.**
   `Csrf::sendCookie()` в `app/Services/Security/Csrf.php`. Нужна, чтобы JS заполнял
   поле формы на кэшированных страницах. Из-за двойной подписи HMAC кука защищена
   от подделки; `SameSite=Lax` не отправит её с чужого сайта. На HTTPS имя —
   `__Host-mts_csrf`: префикс требует `Secure`, `Path=/` и запрещает `Domain`,
   поэтому подменить куку с поддомена нельзя. На HTTP остаётся `mts_csrf`.

2. **SVG-ассеты тем и плагинов отдаются без sandbox.**
   `ThemeAssetController::file()`, `PluginAssetController::asset()`.
   Допустимо, потому что установка темы/плагина — привилегия уровня admin.

3. **`public/install.php` защищён только `storage/installed.lock`.**
   Пока lock на месте, переустановка невозможна. В production файл следует
   полностью удалять из развёртывания.

4. **`allowed.hosts` разрешает любой хост.**
   `config/common.php` (`'/^.+$/'`). Перед боевым развёртыванием список стоит
   сузить до своих доменов.

   От этого списка зависит и база `Url::base()`: хост запроса используется для
   canonical, og:url, sitemap и RSS только если он совпадает с `APP_URL` или
   подходит под маску из `allowed.hosts`. Иначе адреса строятся от `APP_URL`.

   Ссылки в письмах при этом защищены отдельно: они строятся через
   `Url::absoluteFromApp()` (`app/Services/Http/Url.php`), база которого всегда
   берётся из `APP_URL` и не зависит от Host запроса, поэтому сброс пароля не
   может увести токен на чужой домен даже при открытом Host.

## Политика безопасности контента (CSP)

CSP ставится в двух местах, и это не дублирование:

- `public/index.php` — до подключения фреймворка: ответы, которые формируются раньше
  роутинга (например, редирект на установщик при отсутствии `storage/installed.lock`).
- `App\Bootstrap\Events\ControllerEvent::securityHeaders()` — на каждый HTML-ответ и
  на страницы из кэша. Второй вызов `header()` заменяет первый (PHP по умолчанию
  заменяет одноимённый заголовок), поэтому в обычном запросе действует политика из
  события. Она нужна потому, что страницы из кэша `serveCached()` отдаются через
  `exit` в обход объекта ответа, и домены капчи иначе не попадали бы в заголовок.

Итоговая политика в production:

```
default-src 'self'
img-src     'self' data: https:
style-src   'self' 'nonce-<случайный>'
script-src  'self'
frame-src   'self'
connect-src 'self'
worker-src  'self'
object-src  'none'
base-uri 'self'; form-action 'self'; frame-ancestors 'none'
```

Политику строит `App\Services\Security\Csp` — его вызывают и `public/index.php`
(ранние ответы), и `ControllerEvent::securityHeaders()`, чтобы они не расходились.

**Сознательные послабления в ней — не недосмотр:**

- `style-src` работает по nonce: переменные темы вынесены в `/theme.css`, а стили плагинов —
  в их `assets/` (подключаются через `plugin_asset` / `head.end`), без инлайн-блоков.
  Если плагину всё же нужен инлайн-`<style>`, он получает `nonce` текущего запроса; в кэшированных
  страницах nonce хранится меткой `{{CSP_NONCE}}` и подставляется заново при отдаче
  (`PageCache::normalize()` / `render()`).
  Для сторонних библиотек (EditorJS и др.), создающих `<style>`/`<script>` через DOM, во всех
  layout-шаблонах есть `<meta name="csp-nonce">` и общий helper `/assets/js/csp-nonce.js`
  (`window.CspNonce`), который проставляет nonce новым тегам.
- `img-src … https:` — картинки в статьях можно встраивать с любого HTTPS-домена.
- `script-src` расширяется **только** доменами капчи: `Captcha` (экземпляр из контейнера,
  `App\Services\Security\Captcha`) в методе `cspSources()` возвращает списки для
  `script-src`/`frame-src`/`connect-src`, и они добавляются, лишь когда капча включена.
  Если настройки недоступны, остаётся строгий CSP.

Обратная сторона: **inline-скрипты запрещены**, всё живёт в `public/assets/js/`. Новый
виджет (видео, карты, аналитика) без правки CSP просто не загрузится — это ожидаемое
поведение, а не поломка. Отдельной точки расширения для произвольных доменов нет:
третий источник добавляется в `securityHeaders()` осознанно, с записью в этом файле.

Единственное исключение — `APP_DEBUG=true`: в `script-src` и `style-src` добавляется `'unsafe-inline'`,
потому что панель отладки фреймворка вставляет скрипты в разметку. На боевом сервере
этого быть не должно, проверка — в чек-листе ниже.

## Cookies и согласие

- Обязательные cookie (сессия, CSRF-токен, `mts_consent` с выбором посетителя) нужны
  для работы сайта. Аналитика (Яндекс.Метрика, GA4) загружается только после согласия:
  при включённом `consent.enabled` `consent.js` показывает баннер и сохраняет выбор в
  cookie `mts_consent` (`v`, `analytics`, `ts`, срок 180 дней, `SameSite=Lax`, `Secure`
  на HTTPS), а `analytics.js` ждёт `MtsConsent.has('analytics')`.
- Сервер не читает cookie согласия при рендере: HTML одинаков для всех, поэтому
  `PageCache` не смешивает состояния посетителей. При отзыве согласия новые счётчики
  не загружаются, для GA выставляется `ga-disable-{id}`.
- Капча (Яндекс SmartCaptcha, Google reCAPTCHA) — необходимый антибот-сервис; её
  скрипт грузится только на формах с включённой капчей. Для сайтов в РФ рекомендуется
  SmartCaptcha; reCAPTCHA и GA4 передают данные в Google и должны быть отражены в
  политике и оценены с юристом.
- Текст политики создаётся в админке (пресет `privacy` содержит разделы о cookie,
  согласии и отзыве). Ссылки на политику и «Настройки cookies» выводятся в подвале тем.

## Обновление движка

ZIP-апдейтер (`Services\System\Updater`) проверяет пути в архиве (без `..`, абсолютных
путей и букв дисков), ограничивает число и размер файлов до распаковки и после неё,
требует корректный `VERSION` и не принимает версию старше установленной. Архив
распаковывается в staging `storage/updates/stage-*`; `.env`, `storage/`, `.git/` и
`public/uploads/` из архива не копируются. Перед заменой создаётся страховочная
копия базы и uploads, изменённые файлы сохраняются для отката, а после замены
запускаются миграции. Одновременно допускается только один процесс (lock-файл).

## Ключевые механизмы защиты

| Угроза | Защита | Место |
|---|---|---|
| SQL-инъекции | Prepared statements повсеместно | `app/Models/Db.php`, все `*Query` |
| XSS | Twig `autoescape`; белый список + `htmlspecialchars` в EditorJS; экранирование комментариев | `app/Services/Themes/ViewFinder.php`, `app/Services/EditorJsRenderer.php` |
| CSRF | Double-submit cookie + HMAC-подпись; без `Origin`/`Referer` токен-less POST отклоняется; неудачная проверка завершает действие явным `return`/`throw` | `app/Services/Security/Csrf.php`, `AdminHelpers::validCsrf()` |
| Rate limit | Фиксированные окна в `rate_limits`, атомарный инкремент; IP клиента берётся из `X-Forwarded-For` только для адресов из `TRUSTED_PROXIES`. Лимиты: вход, регистрация, комментарии, реакции, обратная связь, вопросы и создание записей (20 за 10 минут на пользователя) | `app/Services/Security/Throttle.php`, `AdminHelpers::allowCreateRate()` |
| Session fixation | `session_regenerate_id(true)` на входе/выходе | `app/Services/Auth/AuthService.php` |
| Перечисление аккаунтов | Фиктивная проверка пароля для несуществующего адреса | `app/Models/User.php` |
| Повторное использование TOTP-кода | Атомарное потребление шага | `User::consumeTotpStep` |
| Path traversal | `realpath` + проверка префикса пути | контроллеры asset/theme/backup/restore, `ImageProcessor::deleteFiles` |
| XXE | Отказ по DOCTYPE, `LIBXML_NONET` при парсинге WXR | `WordPressWxr` |
| SSRF | Только http/https и порты 80/443; резолв IPv4+IPv6, проверка публичности, «пиннинг» IP через `CURLOPT_RESOLVE` (закрывает DNS rebinding), лимит редиректов | `WebmentionService` |
| Загрузка файлов | Проверка содержимого (`getimagesize`), случайные имена, лимиты размера; блокировка выполнения в `public/uploads/.htaccess` | `app/Services/Images/ImageProcessor.php` |
| Эскалация привилегий | Роль `admin` назначает и снимает только администратор; не-администратор не может назначить роль или выдать права шире собственных (ни при назначении роли, ни при создании пользовательской роли, ни переключателями прав) | `RoleRegistry::canAssignRole`, `Admin\UserController` (`canAssignRole`, `saveCustomRole`, `saveRoleCaps`) |
| Права по разделам | Модератор раздела получает права только в назначенных категориях (`Gate::allows(..., ['type' => ..., 'category' => ...])`), списки админки фильтруются по модерируемым разделам; прочие права и чужие разделы остаются закрыты | `App\Services\Security\SectionModerators`, `Gate::compute()`, `AdminHelpers::managesAllInPost()`, `EntryAdminQuery::authorScope()` |
| Обход предмодерации | При `moderation: true` автор без права публикации не может опубликовать запись через универсальную форму; одобрение очереди требует права типа или раздела, а не `content.create` на свою запись | `Admin\TypeRecordsController::applyModeration()`, `AdminHelpers::authorizeModeration()` |
| Раскрытие информации | Строгие заголовки (X-Frame-Options, `nosniff`, Referrer-Policy, Permissions-Policy, HSTS) и CSP — см. раздел выше | `public/index.php`, `app/Bootstrap/Events/ControllerEvent.php` |
| Секреты в бэкапах | По умолчанию в архив идут дамп БД, `public/uploads` и `storage/installed.lock` (не секрет; без него восстановленный сайт уходит на мастер установки); `.env` включается лишь явной опцией (`create($keep, true)` / `--with-env`) | `app/Services/Backup/BackupService.php` |
| Внешние бэкапы (S3) | При включённом хранилище архив после создания загружается в S3; ключи доступа (`backup.s3_*`) хранятся в БД и не передаются на клиент; копии в хранилище удаляются по лимиту `backup.s3_keep` | `app/Services/Backup/S3Storage.php`, `app/Services/Backup/S3/S3Client.php` |
| Host header injection в письмах | Ссылки в письмах строятся из `APP_URL`, Host запроса игнорируется | `Url::absoluteFromApp()` в `app/Services/Http/Url.php` |
| Доступ к непубличным записям | Видимость проверяется на сервере (`EntryAccess::canView`), пароль — `password_verify` + сессионный флаг; закрытые страницы не кэшируются и отдают `noindex`; непубличные записи исключены из лент/поиска/API/sitemap | `app/Services/Content/EntryAccess.php`, `app/Controllers/Content/EntryController.php`, `app/Controllers/AccessController.php` |
| Закрытие сайта | Режим `site.access_mode` и пароль (`password_hash`) проверяются в `ControllerEvent::before()` до контроллера; вход по паролю ограничен `Throttle`; смена пароля инвалидирует сессии через `site.access_version` | `app/Services/Access/SiteAccess.php`, `app/Bootstrap/Events/ControllerEvent.php` |
| Вход через OAuth | `state` и PKCE `code_verifier` хранятся в сессии и проверяются за один раз; привязка внешнего аккаунта по email — только при `email_verified = true`, иначе после входа паролем; внешний аккаунт нельзя перепривязать к другому пользователю; редирект только на адреса провайдеров из кода | `app/Services/OAuth/OAuthService.php`, `app/Controllers/Auth/OAuthController.php`, `oauth_identities` |

## Веб-сервер: Apache и Nginx

Служебные каталоги закрыты файлами `.htaccess` (`config/`, `storage/`,
`public/uploads/`), но они действуют только под Apache. На Nginx их нужно
заменить правилами: каталоги `config`, `storage`, `vendor`, `db`, `tests`,
`bin`, `docs` не должны отдаваться наружу, а `public/uploads` — только как
статика.

```nginx
server {
    root /var/www/blog/public;
    index index.php;

    # Служебные каталоги и точечные файлы недоступны.
    location ~ ^/(config|storage|vendor|db|tests|bin|docs)/ { deny all; }
    location ~ /\.                                   { deny all; }
    location ~* \.(env|md|neon|lock|sql|log|ini)$    { deny all; }

    # Загрузки — только файлы, без исполнения и листинга.
    location ^~ /uploads/ {
        autoindex off;
        location ~* \.(php|phtml|phar|pl|py|sh|cgi|asp|aspx|jsp)$ { deny all; }
    }

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        try_files $uri =404;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    }
}
```

Заодно отключите раскрытие версии PHP в `php.ini`:

```ini
expose_php = Off
```

Код уже удаляет заголовок `X-Powered-By` (`public/index.php`), но `expose_php`
надёжнее выключить на уровне сервера.

## Сообщение об уязвимостях

Политика безопасности, процедура ответственного раскрытия и контакты для
частных сообщений вынесены в `SECURITY.md` в корне репозитория (GitHub
показывает его как вкладку «Security policy»).

Коротко: об уязвимостях сообщают **по закрытому каналу** (email
`budo@narod.ru`), а не публичным Issue; раскрытие — после выпуска фикса или
согласованных сроков.

## Проверка перед релизом

- [ ] `composer check` (phpstan + phpunit) — без ошибок
- [ ] `APP_DEBUG=false`
- [ ] CSP на боевой странице без `'unsafe-inline'` в `script-src` и `style-src` (проверка: `curl -I https://домен/ | grep -i content-security-policy`)
- [ ] `allowed.hosts` сужен до своих доменов
- [ ] `public/install.php` удалён из развёртывания
- [ ] HTTPS включён, HSTS активен
- [ ] Файл `public/uploads/.htaccess` на месте (блокировка исполняемых файлов)
- [ ] `storage/installed.lock` имеет права `0444` и не перезаписывается веб-процессом