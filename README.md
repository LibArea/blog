**English** · [Русский](README.ru.md)

# Blog

A publishing system with Twig themes, an EditorJS editor and a plugin system.

## Requirements

- PHP 8.2+ (extensions: pdo_mysql, mbstring, fileinfo, gd, exif)
- MySQL 8+ or MariaDB 10.5+
- Composer 2 — the repository does not contain `vendor/`, dependencies are installed on setup
- Write access to `storage/` (cache, logs, backups) and `public/uploads/`

<img src="public/assets/images/blog-home.png" alt="blog home page" width="820">

<img src="public/assets/images/blog-admin.png" alt="admin panel" width="820">

<img src="public/assets/images/blog-admin-reactions.png" alt="admin panel reactions" width="820">

## Installing

1. Get the sources: `git clone` or the repository archive.
2. Install dependencies: `composer install --no-dev --optimize-autoloader`
   (for development — `composer install`).
3. Point the DocumentRoot at the `public/` directory.
4. Create an empty MySQL database with the `utf8mb4` charset.
5. Open the site in a browser — it redirects to the `/install.php` wizard;
   enter the database details and the administrator account.

Migrations run inside PHP (no `exec()`, no console) and `.env` is generated automatically,
including `APP_KEY` and the site URL.

### Running locally

```bash
composer install
php -S 127.0.0.1:8033 -t public bin/router.php
```

Open http://127.0.0.1:8033 — the same wizard follows. For OSPanel, create a
virtual host with the document root set to `public/`.

## Deployment: `public/` or the project root

The right option is a **DocumentRoot pointing at `public/`**: only `index.php`, static assets
and uploads are exposed, while `app/`, `config/`, `storage/` and `vendor/` stay unreachable.

If the DocumentRoot cannot be changed (common on shared hosting), the repository root ships
with an `.htaccess` that rewrites everything into `public/`:

```apache
RewriteEngine On
RewriteBase /
RewriteRule ^public/ - [L]
RewriteRule ^(.*)$ public/$1 [L]
```

Things to keep in mind:

- it only works on **Apache** with `mod_rewrite` enabled and `AllowOverride All`
  (at least `FileInfo`); with `AllowOverride None` the file is ignored and the site will not load;
- **on nginx `.htaccess` does nothing** — use a config block instead:
  ```nginx
  root /path/to/project/public;
  index index.php;
  location / { try_files $uri $uri/ /index.php?$query_string; }
  ```
- the protection relies on the rewrite moving `app/`, `config/` and `storage/` under `public/...`,
  where they return 404; if the rewrite breaks, those directories may become accessible,
  which is why a DocumentRoot on `public/` is still preferable.

## Installing on a clean server

The wizard (`/install.php`) checks requirements, creates the database, runs migrations,
creates the administrator and stores the settings. At the end `storage/installed.lock`
appears, and the public site stops redirecting to the wizard.

While the lock file does not exist, every request is redirected to `install.php`.

Requirements: PHP 8.2+, the pdo_mysql, mbstring, gd, fileinfo and exif extensions, and write
access to `.env`, `storage/` and `public/uploads/`. The database details and administrator
account are entered in the wizard.

**If SSH is available** (optional):

```bash
php bin/install.php \
  --host=localhost --port=3306 --name=myblog --user=root --pass= \
  --email=admin@example.com --username=admin --password=Secret123 \
  --site-name="My Blog" --site-description="Notes and articles"
```

After installation `public/install.php` may be deleted: the lock is in place and the wizard
will not do anything again. Configuration lives in `.env`, which must never be committed to git.

## First login

The administrator is created in the installation wizard — you choose the login and password.
Access to `/admin` is checked by `AdminMiddleware` against role capabilities: the administrator
sees everything, an editor sees content, a moderator sees comments and messages, and a section
moderator also sees the posts, types and moderation queue of their categories.

The `/admin` landing page is an overview: counters for posts, comments, users, media and messages,
a 14-day activity chart, upcoming publications, the latest comments and a status block
(version, database schema, backup, maintenance). The sidebar is grouped into overview, content,
discussion, people, appearance and system.

## Features

- Public site: home page with post cards (the card shows the post cover or, if absent, the
  first image from the post body), posts (EditorJS), search, archive, categories, tags, comments.
- Comments: threaded, with moderation (pending → approved) and a honeypot anti-spam field.
- Reader account: profile (name, email, password), avatar, “My comments” with editing and
  deletion within 15 minutes, reply notifications by email.
- Sign-up with email confirmation: an unconfirmed account cannot comment, the email can be
  re-sent; existing accounts are treated as confirmed.
- Comments can be closed for an individual post: old ones stay visible, new ones are rejected.
- Reactions: a like or emoji reactions for posts and comments, enabled separately; guests optional.
- Post and page visibility: Public, Unlisted, Members only, Private and password-protected;
  see “Post visibility and feeds”.
- Reader questions (`/questions`): a question form, the question list and pages; enabled and published
  in the “Communication → Questions” tab, the moderation queue lives in the admin panel.
- Custom post types: the `config/post_types.php` registry and plugin types, a generic admin at
  `/admin/type/{type}` with categories, cover, SEO, revisions, autosave and a moderation queue
  (`moderation: true`, “Pending review” status).
- Section moderators: a user is appointed moderator of a category in the user or category form
  and manages posts and the moderation queue of their sections only.
- Webmention (IndieWeb): inbound and outbound mentions, moderation in admin, a “Web mentions”
  block under the post; Fediverse/Mastodon support via `rel="me"`.
- Cookie consent: the `consent.js`/`consent.css` banner and a “Cookie settings” link in the footer;
  Yandex Metrica and Google Analytics 4 are loaded only after consent (the “Analytics” tab).
- Closing the site (the “Access” tab): open access, registered users only or a shared password;
  a closed site sends `noindex`.
- Two-factor authentication (TOTP + recovery codes) with a per-role policy: admins get a
  reminder by default, mandatory 2FA is opt-in in the settings.
- In-site notifications (a bell in the header): replies to your comments, comments on your
  posts, comment approval, webmentions, plus moderation queue and backup/maintenance failures
  for admins. No emails, configurable per user, old records cleaned up automatically.
- Contact form: the `/contact` page with anti-spam (honeypot, rate limit, heuristics) and
  the “Messages” section in the admin panel; admins get an in-site notification, no emails are sent.
- Related posts: a shared category weighs more than a shared tag, the list is topped up with fresh posts.
- Subscription without emails: the `/subscribe` page with RSS and JSON Feed links, including per category.
- Admin panel: posts (CRUD), comments (moderation and text editing), categories and tags (CRUD, tag suggestions
  with usage counts), media library (alt, link copying, bulk delete), site settings, plugins.
- Media: shared picker with “Recent”/“All files” tabs, search and in-window upload; cover picking, inserting an
  existing image into a post, gallery block.
- Publishing: drafts, scheduled publishing (by `published_at`), “Scheduled this week” block on the dashboard.
- Pinned posts: the “Pin this post” checkbox in the publish card moves a post to the top
  of the feed, categories, tags and archive, with a “Pinned” label next to the title.
- Revisions: snapshots on save and restore, preview, comparison with the current state, autosave in history.
- Interface localization: Russian and English, chosen in the profile and admin panel, with the profile
  language, cookie and `Accept-Language` taken into account; localized dates, numbers, currencies and
  pluralization; plugin translations. Content locale is separated from the interface locale.
- Multilingual content: translations of posts, pages, categories and tags, enabled in
  Settings → Site → Content languages. Translations share the same slug across languages and differ
  by the language prefix, with an in-page language switcher, 301 fallback, `hreflang`, and
  locale-aware search, archive, feeds and sitemap; see “Multilingual content”.
- Paid posts: price and currency per post, an order and access after payment, payment pages and the
  “Payments” section in the admin panel; payment plugins are `yookassa` and `robokassa` (configured in the admin).
- Plugins: a WordPress-style Hook API (actions/filters). Plugins live in `plugins/{slug}/`
  with a `plugin.json` manifest; they are installed from a ZIP on `/admin/plugins` (the archive holds a
  plugin folder with `plugin.json`) and toggled or deleted there (only a disabled plugin can be deleted).
  An existing plugin is not overwritten. Bundled plugins: `bookmarks` (“Read later”: a button on post cards and
  post pages, an account section and the `/bookmarks` page), `feeds` (“Feeds & subscriptions”:
  subscriptions to authors, “My feed” and “Popular” feeds, feed settings with an author list and search,
  “My posts” and “Statistics”),
  `footer-note`, `frontend-posts` (publishing from the front end), `karma` (points and the “karma” feed),
  `newsletter` (e-mail subscription with confirmation and manual releases from the admin panel),
  `series` (article series), `share-buttons` (share buttons), `yookassa` (YooKassa) and `robokassa` (Robokassa).
- SEO tools: IndexNow, the Yandex Webmaster API (sitemap, diagnostics, recrawl), Yandex Speller
  spell-checking in the post editor.
- ZIP updates: upload a new version archive in the admin panel (“Status”) or run `php console update <zip>`
  with a backup and rollback of files and database on failure.
- Security: strict session cookies (HttpOnly, SameSite=Lax, Secure in production), CSP,
  X-Frame-Options, nosniff, Referrer-Policy, Permissions-Policy, HSTS (over HTTPS), CSRF tokens.

## Post visibility and feeds

Every post and page has a visibility field (`posts.visibility`):

- **Public** (`public`) — in feeds and reachable by direct link;
- **Unlisted** (`unlisted`) — reachable by URL but never appears in listings;
- **Members only** (`members`) — visible to signed-in readers;
- **Private** (`private`) — visible to the author, co-authors and holders of the type capability or `content.edit`;
- **Password protected** (`password`) — the password is stored as a hash, the post is opened via the form at
  `/{slug}/unlock` (the unlock is remembered in the session).

Public feeds and listings (home, categories, tags, author page, search, archive, type lists) depend on
the viewer: a guest sees public and password-protected posts; a signed-in reader also sees “Members only”;
the author, co-authors and the administrator see the private posts they are allowed to. In a feed,
a password-protected post is shown as its title with a “Password protected” marker after the title
(like WP/Habr) and without its excerpt, cover or content until it is unlocked. Posts visible only to a
privileged viewer carry “Members only” or “Private” markers in the feed.

The selection condition is built by `App\Services\Feed\FeedVisibility` and can be extended with the
`feed.visibility` hook — for example, a subscriptions plugin can add posts from subscriptions to the main
feed. Custom home feeds are registered through `FeedProvider`/`FeedRegistry` (`?sort=<id>`).
The bundled “Feeds & subscriptions” plugin (`feeds`) adds the “My feed” tab (`?sort=my`, posts by authors
the reader follows; the default feed for signed-in readers) and “Popular” (`?sort=popular`, views,
reactions and freshness). The author-page subscribe button posts to `/feeds/subscribe/{author_id}`
(unsubscribe: `/feeds/unsubscribe/{author_id}`); AJAX requests get JSON, regular form posts redirect back.
Active subscriptions are listed in the profile settings (`/account`), and authors’ own posts/statistics
are available at `/feeds/my-posts` and `/feeds/stats`. Signed-in readers also get a “Feed settings” button:
it opens a modal with authors, search, subscribe/unsubscribe actions and a “Show more” pager, so there is
no need to visit each author’s profile.
RSS/JSON, the sitemap, the API, IndexNow, Webmention and the comment sidebar still include public posts
only. Signed-in listing responses are not cached (`Cache-Control: private, no-store`), and listings with
non-public (other than password-protected) posts receive `X-Robots-Tag: noindex, nofollow`.

## Multilingual content

Content translations are enabled in **Settings → Site → Content languages**. There you choose the
content languages; the default language comes from the shared Site language setting and is not
duplicated. An optional prefix can also be enabled for the default language.

- **URLs.** The default language normally lives without a prefix while other languages use one
  (`/ru/{slug}`, `/en/{slug}` when the default-language prefix is enabled). Translations of one post
  share the same `slug`: uniqueness is scoped by language (and, for terms, by taxonomy type and
  language). The old-slug history table also stores the language.
- **Posts and pages.** A language is chosen when creating an item. In an existing item's form, the
  language switcher only opens an existing translation; if there is none, it points to the explicit
  “Create translation” button in the “Translations” block. That button creates a translation draft with
  the same slug and copies content, SEO fields, cover, co-authors, categories and tags; the source
  item's language never changes when it is saved. Leaving the page or switching language with unsaved
  changes asks for confirmation.
- **Categories and tags.** Every term has its own language and translation group. The admin offers a
  language selector, a translation switcher and a related-translations block; a new translation is
  created with the button in the “Translations” block. When a post is translated, its terms are linked
  to the translated categories and tags, creating missing term translations automatically.
- **Public site.** Posts and pages show a switcher for published translations. Published translations
  emit `hreflang` and `x-default`. If no translation exists for the requested language, a URL with a
  foreign prefix redirects with `301` to the source item's language to avoid duplicate content.
- **Search, archive, feeds, sitemap.** Listings, search, archive, categories and tags, RSS/JSON feeds
  and `sitemap.xml` respect the content language. Prefixed languages also have `/en/feed` and
  `/en/feed.json`; the sitemap includes URLs of all language versions and translated category/tag
  URLs.
- **Admin.** Post, page, category and tag lists show the site's default content language by default;
  “All languages” reveals every version, a language badge and translation badges for every available
  language appear next to the slug. “Without translation” keeps items with no translation into any other
  enabled language. Language settings show the number of items per language and ask for confirmation
  when a language with content is disabled. When multilingual content is disabled, language filters and
  switchers are hidden.
- **Cache.** Saving one version invalidates the page cache of the whole translation group and related
  listings; editing a term invalidates all its translations and slugs.
- **Current limitations.** Menus and the site cover remain shared; comments and reactions belong to a
  specific post version, so different language versions have separate discussions. These parts are
  not translated automatically with the group.

## Project structure

```
app/
  Controllers/   Home, Auth/*, Account/*, Content/*, Admin/*, Questions, Contact, Subscribe, Seo, Webmention, Notifications, ...
  Middlewares/   AdminMiddleware
  Models/        Post (+ PostQuery, PostAdminQuery, PostContent, PostArchive, PostSearch), User (+ UserQuery),
                 Settings, Taxonomy, Comment, Media, MenuItem, Subscription, Notification, SectionModerator, ...
  Services/      Feed/*, Content/*, Themes/*, Auth/*, Security/*, Hooks/*, Plugins/*, Cache/*, Seo/*,
                 Images/*, Mail/*, Analytics/*, EditorJs*, Installer, ...
  Bootstrap/     container, events (security, plugin loading), .env loader
themes/{slug}/   themes: public templates, theme.json, preview, assets/
themes/default/  base theme: auth, errors, admin panel (fallback)
plugins/         plugins: bookmarks, feeds, footer-note, frontend-posts, karma, newsletter, series, share-buttons, robokassa, yookassa
public/          index.php entry point, assets/ (css, js, images), uploads/ (posts/, users/avatars/)
config/          main.php, database.php, system.php, post_types.php, capabilities.php (DB credentials — in .env)
app/Bootstrap/Http/ErrorContent.php  error pages (rendered from themes/{active}/errors/http.twig)
routes/map.php   routes (public ones + the /admin group with middleware)
docs/            architecture.md, plugins.md, themes.md, post-types.md, database.md, security.md, admin-guide.md, import.md
```

## Comments: threading and replies

Settings → Comments:

- **Mode**: threaded (default) or flat — a single list without nesting.
- **Maximum depth** (1–5, default 3): a reply deeper than the limit is attached to the last allowed
  level instead of being dropped or creating a sixth level.
- **Pre-moderation** applies to guests only: their comments wait for approval. Comments from
  signed-in users (author, administrator included) appear immediately — the account itself
  can be blocked.
- **Guests** can comment on the post itself only. The “Reply” button is shown to signed-in users only,
  and the server still rejects a `parent_id` coming from a guest — the form cannot be bypassed.
- In flat mode `parent_id` is ignored: all messages form a single list.

Comments can be closed globally (Settings → Comments) or per post — the “Close comments”
checkbox in the publishing card. Existing comments stay visible, the form is replaced with
a “Comments are closed” notice, and the server rejects the POST even if the form is bypassed.
Closed posts are marked with a badge in `/admin/posts`.

Comment deletion is soft: the row stays in the database with `deleted_at` and appears
under the “Deleted” tab (administrators only) where it can be restored. Replies by other
users are preserved and moved one level up.

The reply target is placed into the hidden `#comment-parent` field by `theme.js` (no inline JS,
to stay CSP-clean), and a “Replying to …” notice with a cancel button appears next to the form.

## Reactions

Settings → Reactions:

- **Posts** and **comments** each have their own mode: “Off”, “Likes” (one button) or
  “Reactions” (emoji picker). Both are off by default and configured independently.
- **Allowed kinds** apply in reactions mode (like, heart, fire, laugh by default);
  each visitor has one reaction per target:
  clicking again removes it, another kind replaces it.
- **Guests** can react when allowed; when disabled, a guest click is rejected — sign-in is required.
- Disabling hides the buttons but keeps existing reactions — they come back when enabled.
  Switching “likes ↔ reactions” loses nothing either.

Counters update without a reload via POST `/reactions/toggle` (CSRF header). Reactions are
accepted only for published posts and approved comments; deleting a post or comment clears them.

## Captcha

Settings → Anti-spam (the “Captcha” block). Two providers are supported:

- **Google reCAPTCHA v2** — site key and secret key from the Google console;
- **Yandex SmartCaptcha** — client key and server key from Yandex Cloud.

Captcha is active only when a provider is selected and both of its keys are filled in.
The “on registration”, “on login”, “on comment” and “on contact form” switches decide where it is
displayed and verified.
Comment captcha applies to guests only: signed-in users do not pass it.
Only registration is enabled by default.

Under the hood: `App\Services\Security\Captcha` renders the widget markup, verifies the token
(`g-recaptcha-response` or `smart-token`) with a POST request to the provider (8 second timeout)
and, when captcha is enabled, adds the provider domains to the CSP (`script-src`, `frame-src`,
`connect-src`) dynamically — the strict policy of the rest of the site stays untouched.

## Mail and password reset

Settings → Mail. Transports: **SMTP** (STARTTLS/SSL, AUTH LOGIN), the built-in `mail()`,
**logging** (handy during development) or “do not send”. The same tab holds the sender address
and name, the notification email, the “new comment” email switch and a test-send button.

What depends on mail:

- **password reset** — the `/forgot` form sends a link to `/reset/{token}` (valid for 60 minutes,
  single-use token stored as a hash, limited to 3 requests per hour per IP);
- **comment notification** — a message to the configured address with a link to moderation.

With `mail.transport = log`, messages are written to `storage/logs/mail.log`, so the whole flow
can be tested without SMTP.

## SEO: sitemap, RSS, robots

- `/sitemap.xml` — home page, archive, categories, tags and all published posts with `lastmod`; with translations enabled, URLs of every language version are included;
- `/feed` — RSS 2.0 with the latest 20 posts; a prefixed language has `/en/feed` and so on;
- `/feed.json` — JSON Feed 1.1 with the same posts; a prefixed language has `/en/feed.json`;
- `/category/{slug}/feed` — RSS for a specific category, with auto-discovery on the category page; translated categories are also available under the language prefix;
- `/robots.txt` — generated by the application: disallows `/admin`, `/login`,
  `/register`, `/search` and points to the sitemap. In demo and maintenance mode it returns a full `Disallow: /`;
- in `<head>` — canonical, OpenGraph, Twitter Card and `link rel=alternate` for RSS and JSON Feed.

Listing pages (category, tag, archive, `/categories`) build their meta description in
`App\Services\Seo\ListingSeo`: first the term's own «Description» field, otherwise a template with
the name and post count; the result is capped at 160 characters, and paginated pages get the page
number in both title and description. The global `seo.description_default` only remains a fallback
for the home page and service pages.

Categories and tags have their own **SEO title** and **SEO description** fields
(`taxonomies.seo_title`, `taxonomies.seo_description`, edited in the admin area). Resolution order:
SEO description → term description → generated template; the SEO title replaces the
“{name} — category” template. Empty fields mean “build it automatically”.

Listing JSON-LD is built by `App\Services\Seo\ListingSchema`: a `CollectionPage` with a nested
`ItemList` (posts of the current page) and a `BreadcrumbList` on category, tag, archive,
archive-month and category-list pages. The title and description in the markup match the meta tags,
and all URLs are absolute.

Thin pages: empty categories and tags with fewer posts than «Minimum posts for a tag to be indexed»
(the SEO settings tab, 3 by default) are served with `noindex, follow` and left out of
`sitemap.xml`. A value of 0 indexes every tag. In the sitemap the home page, archive, categories
and tags now carry `lastmod` — the date of their latest post (computed with two aggregate queries
instead of one query per term).

The per-post “in sitemap” checkbox works both ways: when cleared, the post is left out of
`sitemap.xml` and served with `noindex, follow`. Author pages have their own description,
`ProfilePage` markup (`Person` + an `ItemList` of posts + breadcrumbs) and `noindex` when the
author has no published posts.

Static pages (`/admin/pages`) have the same “SEO title” and “SEO description” fields as posts and
the same “in sitemap” checkbox: when cleared, the page leaves the sitemap and gets `noindex`.

The site URL used in those links comes from `APP_URL` in `.env` (or from the current request
if the variable is not set).

## Contact form and subscription

### Contact form `/contact`

- Public page: name, email, subject (optional), message (10–5000 characters).
- Anti-spam: hidden `website` honeypot, minimum fill time and stop words from the «Anti-spam»
  settings (the same ones used for comments), plus a limit of 3 messages per IP per hour. When the
  check flags spam, the message is not stored but the sender still sees the normal «sent» page.
- Messages live in `contact_messages`; the admin area has a **Messages** section (`/admin/messages`)
  with a new-message counter, «mark read» and delete.
- Admins and moderators get an on-site notification (bell). No emails are sent: the admin replies
  to the address in the message manually.
- Messages older than a year are removed during maintenance.

### Subscription without emails `/subscribe`

- The page lists feed URLs: `/feed` (RSS 2.0), `/feed.json` (JSON Feed 1.1) and per-category feeds.
- Feed auto-discovery is already in `<head>` (`link rel=alternate`), so a reader can subscribe
  straight from the browser address bar.
- There is no newsletter: the subscription lives in the reader's app and needs no email address.

## Webmention and 2FA

### Webmention (IndieWeb)

- Receiving endpoint `POST /webmention` (`source` + `target`) with auto-discovery via
  `<link rel="webmention">` in the page head. The target must be a published post of this blog.
- Source verification (the source page really links to the post), per-IP throttling and
  duplicate protection; pre-moderation is configurable.
- Inbound mentions are managed in admin (“Mentions”); approved ones appear under the post
  as a “Web mentions” block.
- Outbound: when a post is published, external links in its content notify the target sites
  (outbox queue `webmentions_outbox`, drained by maintenance).
- Fediverse: in “Settings → Webmention” set a “Profile URL (rel=me)” to emit `rel="me"`
  in the head and footer — for Mastodon profile verification and the Bridgy bridge.

### Two-factor authentication (TOTP)

- TOTP (RFC 6238) on built-in PHP; the secret is stored with AES-256-GCM (format `v2:`),
  recovery codes are bcrypt hashes and single-use.
- Enrollment shows a locally generated QR code (`endroid/qr-code`) and the secret as text —
  no third-party services.
- Policy in “Settings → Login & security”: “suggest 2FA” and “allow enrollment” per role.
  Enrollment is voluntary; it becomes mandatory only if the admin enables it.
- Two-step login: password, then a TOTP or recovery code. Reusing a code inside its time
  window is blocked (`users.totp_last_step`).

## Environment and debug mode

- settings are read from `.env` (`app/Bootstrap/Env.php`), see `.env.example`;
- **APP_DEBUG is off by default**; enable it in `.env` for local work;
- with debug off and no `allowed.hosts` in the config the site returned 500 — `config/common.php`
  now allows any host, and `allowed.hosts` can be tightened to your domain.

## Demo stand

To show the blog off, keep a separate copy of the site with its own database and its own `public/uploads`.

1. Enable Service → Demo mode: the site emits `noindex, nofollow` (both in `<meta>` and in the
   `X-Robots-Tag` header), and the admin panel shows a data-reset banner.
2. Run from cron once a day:

```bash
php bin/demo-reset.php --email=admin@example.com --password=DemoPass12345 --site-name="Demo Blog"
```

The script deletes posts, comments, taxonomies, uploaded files, audit entries and rate limits,
then creates 2 demo posts, 2 comments (one pending moderation), categories and a tag, and resets
the demo admin password. **Warning:** run it on the demo copy only — it wipes `public/uploads`
and the database content.

## Maintenance

Maintenance is split into light and heavy work. **Light** (purging `rate_limits`, `audit_logs`,
autosaves, cache, logs, stale webmention outbox rows and notifications) runs after the response
is sent, at most once an hour. **Heavy** (backup and outbound webmention dispatch) runs at most
once a day.

It works without cron too: a fallback trigger runs after the response
(`register_shutdown_function` + `fastcgi_finish_request`), with a time budget for the queue and
leases so a crashed process cannot block tasks forever. Still, a real cron is preferred: backups
and dispatch then happen at a predictable time instead of “when a visitor shows up”.

To control the timing:

- **URL cron** — works on any host whose cron can open a link:
  `https://site/cron/<token>`. The token is shown in the admin “Status” page.
- **from the console**: `php console maintenance`
- **cleanup only, no backup**: `php console maintenance 0`
- **“Run maintenance now” button** on the “Status” page — does the same as cron and shows a report.

**If cron dies:** the site keeps working; light cleanup continues after responses, heavy work
runs on the next visit within its time budget, and backups simply become less frequent. A backup
or maintenance failure shows up in the admin bell, and the “Status” page reports “maintenance has
not run for N days” and stuck queue tasks.

A backup is `db.sql`, `installed.lock` and every file from `uploads/`
in a single `tar.gz` (plus `.env` when the include option is ticked). Restore:

```bash
php console restore backup-20261211-044635.tar.gz         # database, uploads and installed.lock
php console restore backup-20261211-044635.tar.gz 1       # plus .env
php console restore backup-20261211-044635.tar.gz 0 0     # database only
```

A safety backup is created automatically before restoring, and it is applied back if
the dump fails. The same action is available in the admin panel: “Status” → button on
the backup row. The current `.env` is not overwritten by default — on another host it
would break the database connection. `installed.lock` is always restored from the
archive when present, so the restored site does not go back to the install wizard.

The engine version (`VERSION` file) and the schema version (latest migration) are shown
on the “Status” page. If the schema lags behind the files after an update, run
`php console migrate`.

**Importing such an export** is the way back:

```bash
php console import storage/exports/export-0.6.3-20261211-044635.zip
```

In the admin panel: “Import” → “Import your own export”. Posts, pages, categories and tags,
comments with threads, users, media and menu are transferred together with post visibility.
Passwords and settings are not: users are created with an unusable password and must reset it
via “Forgot password”, and password-protected posts are imported as drafts — a new password
has to be set. Images are imported only when the files exist in `public/uploads` — a backup
brings them. The import runs in a transaction.

**Content export** is not a backup but a way to take the data out of the engine:

```bash
php console export            # archive in storage/exports
```

The archive holds `export.json` (posts, pages, taxonomies, comments, users, media, menu,
settings) and Markdown of every post with front matter. Passwords, TOTP secrets and
service keys are not exported; images are not duplicated. In the admin panel use the
“Export content” button on the “Status” page.

Readiness is checked by `php console doctor` or the “Status” page in the admin panel.

## Tests and checks

```bash
composer test             # PHPUnit unit tests (alias for test:unit)
composer test:unit        # PHPUnit unit tests, no database
composer test:integration # PHPUnit integration tests, requires TEST_DB_*
composer test:all         # all PHPUnit suites
composer stan             # PHPStan, level 8
composer lint             # php-cs-fixer, dry run
composer db-layer         # no SQL in app/Services
composer framework-layer  # Hleb only in adapters
composer controller-layer # controllers read the request via $this->request(), no duplicate CSRF checks
composer sql-columns      # no SELECT * or SELECT alias.* in SQL
composer check            # lint, stan, test and layer checks at once
php bin/lang-scan.php --check  # used translation keys are translated, ru/en key sets match
```

Unit tests need no database. Integration tests (`tests/Integration`) start the built-in PHP
server on a separate database: the project is copied to a temporary directory, the first stand
is installed via `bin/install.php`, and later stands receive a copy of its template database
without rerunning migrations. Template metadata is persisted under the system temp directory
keyed by the test DB settings and a fingerprint of migrations/installer, so the template is
reused across PHPUnit processes; stale templates expire after a TTL. The default install
timeout is 600 seconds and can be overridden with `TEST_APP_RUN_TIMEOUT`; abandoned test
databases/directories are cleaned up, and the install process tree is terminated on timeout.
Then login and dashboard, admin access, the API, backups and secrets, section moderation and
the moderation queue, themes, hooks, the `frontend-posts` and `share-buttons` plugins and
`/healthz` are checked. Integration tests require an explicit `TEST_DB_HOST`, `TEST_DB_PORT`,
`TEST_DB_USER` and `TEST_DB_PASS`; the working `.env` is never used as a fallback. Without
`TEST_DB_HOST`, or when MySQL is unavailable, the tests are skipped.

## Publishing the repository

- `.env` and `storage/*` are not committed (see `.gitignore`);
  a configuration example lives in `.env.example`.
- `public/uploads/` is kept empty (the `.gitkeep` placeholder), uploaded files are ignored.
- After cloning: `composer install` → the installer (web or `bin/install.php`).
- Before publishing, delete or block `public/install.php` and `bin/install.php` on the production server.

## Settings

`/admin/settings` is grouped into tabs (`App\Services\Admin\SettingsTabs`), each tab has its own form.
Design settings live in the Themes section (`/admin/themes`, anchor `#design`), and Captcha is inside
the Anti-spam tab:

| Group | Tabs | What is configured |
|---|---|---|
| Site | Site, Media, Content languages | name, description, posts per page, default language, registration; file size limit and WebP quality; enabling and choosing content languages, default-language prefix |
| Communication | Comments, Questions, Reactions, Anti-spam | comment mode, enabling and publishing questions, reactions, the comment filter (honeypot, limits, stop words) and captcha (reCAPTCHA v2 / Yandex SmartCaptcha) |
| Promotion | SEO, Analytics | `<title>` template (`{title}`, `{site}`), default description and social image, minimum posts for tag indexing, IndexNow, Webmaster, Speller; Yandex Metrica and Google Analytics 4, the policy page |
| Integrations | Mail, Webmention, Plugins | transport, SMTP, sender and notifications; inbound/outbound mentions and `rel="me"`; trusted keys and the plugin signature requirement |
| System | Access, Login & security, ID sign-in, Backup, Service | site access mode and `noindex`; 2FA policy per role; OAuth providers; S3 backup storage; maintenance, demo mode and backup hints |

Storage is the `settings` table with `site.*`, `design.*`, `comments.*`, `questions.*`, `reactions.*`,
`antispam.*`, `captcha.*`, `media.*`, `seo.*`, `analytics.*`, `mail.*`, `webmention.*`, `plugins.*`,
`oauth.*`, `backup.*`, `consent.*`, `legal.*`, `service.*` and `content_i18n.*` keys; the defaults live in
`App\Models\Settings::DEFAULTS`.

## Security

- Headers and CSP are set in `public/index.php` (`script-src 'self'`, no CDN) and repeated in
  `App\Bootstrap\Events\ControllerEvent::securityHeaders()` for pages served from the cache,
  which bypass the response object; the session is HttpOnly + SameSite=Lax + Secure in production.
- CSRF is verified in every POST form, and signing in calls `session_regenerate_id()`.
- Passwords: `password_hash`, minimum length 8, letters and digits required, common passwords and
  matches with the email/username are rejected (`App\Services\Security\PasswordPolicy`).
- Rate limiting (`App\Services\Security\Throttle`, the `rate_limits` table): login — 10 attempts
  per 10 minutes per IP, registration — 5 per hour, comments — 5 per 10 minutes. The login counter
  resets after a successful sign-in.
- Every admin action is written to the audit log (`audit_logs`, page `/admin/audit`): bans, roles,
  post and comment deletions, settings, files.
- Error redirects point to explicit URLs (`/login`, `/register`) rather than the Referer —
  open redirects are closed.
- Service directories (`app`, `config`, `db`, `routes`, `storage`, `vendor`) contain an `.htaccess`
  with `Require all denied` in case the site is served from the project root instead of `public/`.

The full trust model, the protection table and the deliberate trade-offs are in
[docs/security.md](docs/security.md).

## Themes and appearance

Themes live in `themes/{slug}/` and contain `theme.json` (name, version, description, tokens and
supported settings), `preview.svg` and Twig templates. The active theme is stored in the `site.theme` setting.
A theme changes the public part only: the admin panel, login and error pages always come from
`themes/default` (see “Service pages are not themeable”).

Static files are resolved by the `theme_asset('theme.css')` helper: it looks along the theme inheritance
chain (active theme → parent → `themes/default` → shared `public/assets`). The parent is set by the
`parent` field in `theme.json`, so a theme can override only the templates and files it needs.

Bundled themes: `default` (“Blog” — one column, large typography), `medium` (“Medium” — a clean
Medium/w3a.ru-style feed with row cards, a cover on the right, serif headings and calm typography),
`journal` (“Newspaper” — dense two-column layout with covers, a sidebar and table of contents),
`habra` (“Habra” — a two-column post layout), `notebook` (“Notebook” — a single-column diary with a
large header and dark mode) and `minimal` (“Minimal” — a plain list feed by year, date on the left).

- **Fallback:** if a theme lacks a template (admin panel, auth pages, errors), it is taken from
  `themes/default/`. A new theme therefore only needs to override the public part — usually
  `layout`, `index` and `blog/post`.
- **Switching:** Admin → Themes (`/admin/themes`), theme cards with previews; design settings are there too (`#design`).
- **Theme preview:** put `preview.svg` (or `.png`, `.jpg`, `.webp`) into the theme folder or set the
  `preview` field in `theme.json`; without an image the admin shows a placeholder.
- **Appearance settings** (applied by themes that support them): accent colour, heading font
  (serif/sans), column width (narrow/normal/wide), show cover, reading progress bar.
- **Header and home page:** header variant (name on the left with the menu on the right; centred
  with the menu below; name only, no menu), a greeting under the name, and whether the name and
  greeting are shown on the home page.
- **Menu:** header links are managed in Admin → Menu (see below).

### Site menu

Admin → Menu lets you define your own header links: label, URL (relative path or `https://`),
visibility, and ordering with the up/down arrows.

- Items are stored in the `menu_items` table, menu `main`.
- The theme prints them in the header; if there are no items or all are hidden, it falls back to
  the default links (“Archive”, “Categories”, “Search”).
- “Home” is added automatically when the menu has no custom first item.
- RSS is not printed in the header: it stays in the footer and in `<link rel="alternate">`.

### Theme

Themes live in `themes/`: `default` (classic text layout, large typography, no cards),
`medium` (clean Medium/w3a.ru-style feed: row cards with a cover on the right, author avatar next to the
name — or the first letter when there is no avatar — and serif headings), `journal` (dense two-column
“newspaper” with a sidebar and table of contents), `habra` (two-column post layout with a sidebar),
`notebook` (single-column diary with dark mode) and `minimal` (plain feed in the spirit of
shipachev.com: posts by year, date on the left). Public pages use the active theme; admin, auth and error
templates always come from `themes/default`.

To build your own theme, copy any theme to `themes/name` and change `theme.json`, templates
and `assets/`. Admin, auth and error pages are taken from `themes/default` — there is no need
to copy them into a new theme.

### Service pages are not themeable

The public part is looked up in the active theme, then in `themes/default`. Templates under
`admin/*`, `auth/*`, `errors/*` and `maintenance.twig` always come from `themes/default`, even
if a theme ships files with the same paths: a broken theme must not break sign-in or site
management. The rule lives in `App\Services\Themes\ThemeTemplatePolicy`, applied by
`ThemeLoader`.

For small tweaks there is no need to copy templates: the admin exposes `admin.head`, `admin.footer`,
`admin.post_edit.toolbar`, `admin.plugins.card_actions` and `admin.dashboard.after` hooks used by
plugins (see [docs/plugins.md](docs/plugins.md)).

The data model is described in [docs/database.md](docs/database.md): tables, relations,
the `content_json` format and examples of inserting posts from a script.

Themes are covered in [docs/themes.md](docs/themes.md): manifest, template lookup chain,
page variables, shared components (reactions, comments with edit and delete) and the
permission table.

Security is covered in [docs/security.md](docs/security.md): the trust model, the
mechanisms behind SQL-injection, XSS, CSRF and upload protection, and the deliberate
trade-offs that should not be “fixed” without understanding why they exist.

## Pages

Standalone texts outside the feed: “About”, “Rules”, “Contacts”, “Privacy”.

- Admin → Pages: create, edit with the same editor, move to trash.
- URL is `/{slug}`: the engine looks for a post first, then for a page. The slug is built from
  the title unless you set your own.
- Pages do not appear in the feed, archive or RSS. They have no comments and no related posts.
- The “Show in sitemap” checkbox: when cleared, the page leaves the sitemap but stays reachable
  by its URL — handy for service texts.
- The “Add to site menu” checkbox: creates a navigation item immediately. When the title or slug
  changes the item is updated, and unchecking or deleting the page removes it.
- Draft status: the page returns 404 until it is published.

## Posts: search, filters, bulk actions

The `/admin/posts` list supports:

- search by title, slug and excerpt;
- status tabs with counters: all / published / scheduled / drafts / deleted;
- the “Deleted” tab lists softly deleted posts with the deletion date and a “Restore”
  button — there is no separate trash page;
- bulk actions via checkboxes: “Publish”, “Move to drafts”, “Move to trash”
  (up to 200 posts per action, every action is written to the audit log).

Bulk publishing fills in `published_at` when it was empty.

## Revisions and autosave

- Every time a post is saved, a snapshot (title, excerpt, content, SEO) is written to `post_revisions`.
  The last 20 versions are kept, and consecutive duplicates are not created.
- The post editing page has a “Revision history” block in the right sidebar with a “Restore” button.
  The current state is snapshotted before restoring, so the action is reversible.
- The editor sends a draft to `/admin/posts/{id}/autosave` every 30 seconds
  (`post_autosaves` table, one row per post). The draft is cleared after a successful save.
- If the autosaved draft is newer than the saved post, the editor shows a banner with a
  “Show in editor” button that loads the content into EditorJS.

## Users

`/admin/users`: search by name, email and exact IP, role changes (`user` / `moderator` / `editor` / `admin`),
ban with duration and reason, unban, and soft deletion (the account is hidden and sign-in is blocked).
A banned user cannot sign in, and a failed attempt does not reveal whether the account is banned.
A moderator enters `/admin` and sees the overview with their sections — comments and messages
(and a section moderator also sees the posts, types and moderation queue of their categories):
other menu items are hidden and direct section URLs are closed. A link to moderation is also in the site header.

Operator mistakes are guarded against: you cannot ban or delete yourself, nor remove the role from
the last administrator. The time, IP and registration source of the last sign-in are stored in
`users.last_login_at` / `last_login_ip` / `registered_via`.

Duplicate accounts are highlighted in the list: above each `last_login_ip` a small superscript badge
shows how many accounts share that IP (only when the number is ≥ 2), and the IP links to a filtered
list of those users (multi-account detection in one click).

## Reader account

The account area shares one layout with tabs: **Settings · Comments · Notifications · Profile**.
“Settings” (`/account`) holds the sections “Avatar”, “Profile”, “Security” (password and 2FA),
“Author page” and “Account”; “Profile” opens the public author page `/author/{username}`.

Profile settings: name and email, password change with the current password, avatar, and the
flags “notify me about replies” (email) and “notify me about comments on my posts and mentions”
(the in-site bell). Changing the email requires the current password, resets confirmation and
sends a confirmation email to the new address, while the old address receives an
“Account email changed” notice.

**Notifications** (`/notifications`) — the header bell with a counter and a dropdown of the
latest events: replies to your comments, comments on your posts, comment approval, webmentions;
for admins and moderators the moderation queue, and for admins backup/maintenance failures.
You can mark one or all as read; old records are purged automatically.

**Email confirmation.** After sign-up a message with the `/verify-email/{id}/{token}` link is
sent. Until confirmed, the account cannot comment; the profile shows a warning with a resend
button (at most 5 emails per hour per address). Existing accounts are marked confirmed by
the migration.

**My comments** (`/account/comments`) lists the user’s comments with moderation status and a
link to the post. A comment can be edited or deleted within 15 minutes after posting; after an
edit it goes back to moderation. A comment with replies cannot be deleted.

**Avatar** is centre-cropped to a square and stored in `public/uploads/users/avatars/{id}/` at
512 and 96 px; the profile and comments use the 96 px version. When it is replaced, the old
file is deleted unless it is used elsewhere.

Profile, password and avatar actions are written to the audit log, and attempts are
rate-limited.

## Plugins

A plugin is a `plugins/{slug}/` directory with a `plugin.json` manifest and a class extending
`App\Services\Plugins\AbstractPlugin`. The manifest (schema 1) describes the name, version,
compatibility (`requires.api`/`requires.app`), routes, assets, capabilities, settings page and menu
item; the plugin API is versioned (`PluginManager::API_VERSION = 1.0.0`), and the compatibility rules
are in [docs/plugins.md](docs/plugins.md). A plugin may declare its own routes (`/plugin/{slug}/...`
or its own prefix), shortcodes, assets and a settings page in the admin panel.

Extension points — the Hook API (actions/filters):

- filters: `post.content`, `post.title`, `post.excerpt`, `seo.description`, `nav.items`,
  `post.new_url`, `post.edit_url`, `author.posts`, `feed.visibility`, `auth.register.errors`,
  `auth.profile.errors`, `comment.spam_check`, `editor.block.data`, `editor.block.render`,
  shortcodes `shortcode.{name}`;
- actions: `head.end`, `header.start/actions/end`, `footer.before/end/links`, `post.saved`,
  `post.deleted`, `comment.created`, `comment.status_changed`, `comment.deleted`, `reaction.toggled`,
  `user.registered`, `user.login`, `user.logout`, `auth.*`, `term.saved`, `term.deleted`,
  `media.uploaded`, `media.deleted`, `settings.saved`, `post.content.before/after`,
  `post.card.before/after`, `listing.header.before/after`, `author.profile.*`, `plugin.activated/deactivated`,
  `admin.head`, `admin.footer`, `admin.nav.end`, `admin.dashboard.after`, `admin.post_edit.box`,
  `admin.post_edit.toolbar`, `admin.plugins.card_actions`.

Twig provides `do_action()`, `apply_filters()` and `plugin_asset()`. Bundled plugins: `bookmarks` (read later), `feeds`
(feeds and subscriptions), `footer-note` (a simple example), `frontend-posts`, `karma`, `newsletter` (e-mail subscription),
`series`, `share-buttons`, `robokassa` and `yookassa`; the full API reference is in [docs/plugins.md](docs/plugins.md).

## Frontend: Bootstrap 5 + EditorJS (fully local)

- **Bootstrap 5.3** is bundled locally: `public/assets/css/vendor/bootstrap/bootstrap.min.css`,
  `public/assets/js/vendor/bootstrap/bootstrap.bundle.min.js`. No external CDNs.
- Every page (public and admin) is built from Bootstrap components
  (navbar, container/row/col, card, table, form-control, btn, badge, alert, pagination, nav-pills).
- The public part uses the shared base `public/assets/css/public-base.css`, utilities
  `utilities.css`, theme styles from `themes/{slug}/assets/` (included via `theme_asset()`) and theme
  variables via `/theme.css`; the admin uses `admin-theme.css`. `brand.css` remains for brand variables
  and small refinements.
- **EditorJS** and all of its tools are local: `public/assets/js/vendor/editorjs/*.js`
  (header, paragraph, list, quote, code, checklist, table, image, delimiter).
  Tool CSS is extracted into `public/assets/css/editor-tools.css`.
- Light/dark switching goes through `data-bs-theme` (Bootstrap 5.3), see `public/assets/js/theme.js`.
- The admin panel is responsive: below 992px the sidebar becomes an offcanvas (hamburger in the header),
  at 992px and above it is the familiar 235px fixed sidebar; tables scroll inside `.table-responsive`.
- The CSP no longer allows external CDNs: `script-src 'self'` (in debug mode `'unsafe-inline'`
  is permitted for the framework’s debug panel). The nonce is provided by `csp-nonce.js`, and inline
  page scripts are extracted into files (`consent.js`, `analytics.js`, `admin-*.js`).

## Images: WebP and responsive sizes

Uploads go through `App\Services\Images\ImageProcessor`:

- everything is re-encoded to **WebP** (quality 82) — files are 3–10× lighter than the original JPG/PNG;
- variants are generated at **480 / 1024 / 1600 px** width (aspect ratio preserved, no upscaling),
  the base file being the largest: `<hash>.webp`, next to `<hash>-480.webp` and `<hash>-1024.webp`;
- EXIF orientation is honoured (phone photos are not left sideways);
- animated GIFs are not re-encoded (GD would lose the animation) — they are stored as is;
- the limits are 12 MB and 40 megapixels to keep memory use sane.
- post files live in `public/uploads/posts/YYYY/MM/`, avatars in `public/uploads/users/avatars/{id}/`;
  the `uploads` folder denies script execution and listing via `.htaccess`;
- avatars use their own pipeline: centre square crop, WebP at 512 and 96 px.

Templates use the `image_path(path, 480)` and `image_srcset(path)` helpers: the browser picks a
suitable size via `srcset`/`sizes`, and images below the fold get `loading="lazy"`.
The editor’s image block supports the “stretch” option — the picture extends beyond the text column
(up to 900 px, nearly the full screen width on mobile).

Re-process previously uploaded files (for example after migrating an old database):

```bash
php console optimize-images
```

The command converts every non-WebP `media` record, creates the variants, updates path and dimensions
and removes the originals.

## Built with

Runs on [**HLEB2**](https://github.com/phphleb) (v2.2.4). Domain logic is decoupled from the framework behind small interfaces, so the core is easy to test and swap.

## License

MIT. See [LICENSE](LICENSE). Version history is in [CHANGELOG.md](CHANGELOG.md).
