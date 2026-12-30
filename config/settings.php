<?php

declare(strict_types=1);

/*
 * Схема настроек сайта: тип, значение по умолчанию и допустимые варианты.
 *
 * Источник истины для SettingsSchema/TypedSettings. Ключи плагинов
 * (`plugin.{slug}.*`) и другие динамические настройки не перечисляются —
 * для них действует тип string и значение по умолчанию, переданное кодом.
 */
return array(
  'plugins.require_signature' =>
  array(
    'type' => 'bool',
    'default' => '1',
  ),
  'plugins.trusted_keys' =>
  array(
    'type' => 'json',
    'default' => '',
  ),
  'site.name' =>
  array(
    'type' => 'string',
    'default' => 'Мой блог',
  ),
  'site.logo' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'analytics.metrika_id' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'analytics.google_id' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'consent.enabled' =>
  array(
    'type' => 'bool',
    'default' => '1',
  ),
  'consent.version' =>
  array(
    'type' => 'string',
    'default' => '1',
  ),
  'legal.privacy_page' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'site.description' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'site.posts_per_page' =>
  array(
    'type' => 'int',
    'default' => '10',
  ),
  'site.registration_enabled' =>
  array(
    'type' => 'bool',
    'default' => '1',
  ),
  'site.default_lang' =>
  array(
    'type' => 'string',
    'default' => 'ru',
  ),
  'site.blog_mode' =>
  array(
    'type' => 'enum',
    'default' => 'personal',
    'options' =>
    array(
      0 => 'personal',
      1 => 'collective',
    ),
  ),
  'site.donate_mode' =>
  array(
    'type' => 'enum',
    'default' => 'author',
    'options' =>
    array(
      0 => 'author',
      1 => 'site',
      2 => 'off',
    ),
  ),
  'site.donate_domains_enabled' =>
  array(
    'type' => 'bool',
    'default' => '0',
  ),
  'site.donate_allowed_domains' =>
  array(
    'type' => 'string',
    'default' => 'boosty.to, donationalerts.com, yoomoney.ru, cloudtips.ru',
  ),
  'content_i18n.enabled' =>
  array(
    'type' => 'bool',
    'default' => '0',
  ),
  'content_i18n.url_strategy' =>
  array(
    'type' => 'enum',
    'default' => 'none',
    'options' =>
    array(
      0 => 'none',
      1 => 'prefix',
    ),
  ),
  'content_i18n.default_locale_prefix' =>
  array(
    'type' => 'bool',
    'default' => '0',
  ),
  'content_i18n.locales' =>
  array(
    'type' => 'json',
    'default' => '',
  ),
  'site.access_mode' =>
  array(
    'type' => 'enum',
    'default' => 'open',
    'options' =>
    array(
      0 => 'open',
      1 => 'registered',
      2 => 'password',
    ),
  ),
  'site.access_password_hash' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'site.access_version' =>
  array(
    'type' => 'int',
    'default' => '1',
  ),
  'site.noindex' =>
  array(
    'type' => 'bool',
    'default' => '0',
  ),
  'comments.enabled' =>
  array(
    'type' => 'bool',
    'default' => '1',
  ),
  'comments.moderation' =>
  array(
    'type' => 'bool',
    'default' => '1',
  ),
  'comments.guests_allowed' =>
  array(
    'type' => 'bool',
    'default' => '1',
  ),
  'comments.min_length' =>
  array(
    'type' => 'int',
    'default' => '3',
  ),
  'comments.mode' =>
  array(
    'type' => 'enum',
    'default' => 'threaded',
    'options' =>
    array(
      0 => 'flat',
      1 => 'threaded',
    ),
  ),
  'comments.max_depth' =>
  array(
    'type' => 'int',
    'default' => '3',
  ),
  'antispam.mode' =>
  array(
    'type' => 'enum',
    'default' => 'soft',
    'options' =>
    array(
      0 => 'soft',
      1 => 'strict',
    ),
  ),
  'antispam.honeypot' =>
  array(
    'type' => 'bool',
    'default' => '1',
  ),
  'antispam.min_seconds' =>
  array(
    'type' => 'int',
    'default' => '3',
  ),
  'antispam.rate_count' =>
  array(
    'type' => 'int',
    'default' => '5',
  ),
  'antispam.rate_window' =>
  array(
    'type' => 'int',
    'default' => '600',
  ),
  'antispam.max_links' =>
  array(
    'type' => 'int',
    'default' => '2',
  ),
  'antispam.stopwords' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'reactions.posts_mode' =>
  array(
    'type' => 'enum',
    'default' => 'off',
    'options' =>
    array(
      0 => 'off',
      1 => 'likes',
      2 => 'reactions',
    ),
  ),
  'reactions.comments_mode' =>
  array(
    'type' => 'enum',
    'default' => 'off',
    'options' =>
    array(
      0 => 'off',
      1 => 'likes',
      2 => 'reactions',
    ),
  ),
  'reactions.posts' =>
  array(
    'type' => 'bool',
    'default' => '0',
  ),
  'reactions.comments' =>
  array(
    'type' => 'bool',
    'default' => '0',
  ),
  'reactions.mode' =>
  array(
    'type' => 'enum',
    'default' => 'likes',
    'options' =>
    array(
      0 => 'likes',
      1 => 'reactions',
    ),
  ),
  'reactions.kinds' =>
  array(
    'type' => 'list',
    'default' => 'like,heart,fire,laugh',
  ),
  'reactions.guests' =>
  array(
    'type' => 'bool',
    'default' => '1',
  ),
  'media.max_mb' =>
  array(
    'type' => 'int',
    'default' => '12',
  ),
  'media.quality' =>
  array(
    'type' => 'int',
    'default' => '82',
  ),
  'seo.title_template' =>
  array(
    'type' => 'string',
    'default' => '{title} — {site}',
  ),
  'seo.author_url_format' =>
  array(
    'type' => 'string',
    'default' => 'author',
  ),
  'seo.description_default' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'seo.og_image' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'seo.tags_min_posts' =>
  array(
    'type' => 'int',
    'default' => '3',
  ),
  'seo.indexnow_enabled' =>
  array(
    'type' => 'bool',
    'default' => '1',
  ),
  'seo.indexnow_key' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'seo.webmaster_token' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'seo.webmaster_host_id' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'service.maintenance' =>
  array(
    'type' => 'bool',
    'default' => '0',
  ),
  'service.demo' =>
  array(
    'type' => 'bool',
    'default' => '0',
  ),
  'captcha.provider' =>
  array(
    'type' => 'enum',
    'default' => 'none',
    'options' =>
    array(
      0 => 'none',
      1 => 'recaptcha',
      2 => 'smartcaptcha',
    ),
  ),
  'captcha.recaptcha_site' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'captcha.recaptcha_secret' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'captcha.smartcaptcha_site' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'captcha.smartcaptcha_secret' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'captcha.on_register' =>
  array(
    'type' => 'bool',
    'default' => '1',
  ),
  'captcha.on_login' =>
  array(
    'type' => 'bool',
    'default' => '0',
  ),
  'captcha.on_comment' =>
  array(
    'type' => 'bool',
    'default' => '0',
  ),
  'captcha.on_contact' =>
  array(
    'type' => 'bool',
    'default' => '0',
  ),
  'captcha.on_questions' =>
  array(
    'type' => 'bool',
    'default' => '0',
  ),
  'mail.transport' =>
  array(
    'type' => 'enum',
    'default' => 'none',
    'options' =>
    array(
      0 => 'none',
      1 => 'smtp',
    ),
  ),
  'mail.host' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'mail.port' =>
  array(
    'type' => 'int',
    'default' => '587',
  ),
  'mail.secure' =>
  array(
    'type' => 'enum',
    'default' => 'tls',
    'options' =>
    array(
      0 => 'none',
      1 => 'tls',
      2 => 'ssl',
    ),
  ),
  'mail.user' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'mail.pass' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'mail.from' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'mail.from_name' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'mail.notify_email' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'mail.notify_comments' =>
  array(
    'type' => 'bool',
    'default' => '1',
  ),
  'backup.s3_enabled' =>
  array(
    'type' => 'bool',
    'default' => '0',
  ),
  'backup.s3_endpoint' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'backup.s3_region' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'backup.s3_bucket' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'backup.s3_prefix' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'backup.s3_access_key' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'backup.s3_secret_key' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'backup.s3_keep' =>
  array(
    'type' => 'int',
    'default' => '7',
  ),
  'site.theme' =>
  array(
    'type' => 'string',
    'default' => 'default',
  ),
  'design.accent' =>
  array(
    'type' => 'string',
    'default' => '#4f46e5',
  ),
  'design.font' =>
  array(
    'type' => 'enum',
    'default' => 'serif',
    'options' =>
    array(
      0 => 'serif',
      1 => 'sans',
      2 => 'mono',
    ),
  ),
  'design.width' =>
  array(
    'type' => 'enum',
    'default' => 'normal',
    'options' =>
    array(
      0 => 'narrow',
      1 => 'normal',
      2 => 'wide',
    ),
  ),
  'design.header' =>
  array(
    'type' => 'enum',
    'default' => 'split',
    'options' =>
    array(
      0 => 'split',
      1 => 'centered',
      2 => 'bare',
    ),
  ),
  'design.show_masthead' =>
  array(
    'type' => 'bool',
    'default' => '1',
  ),
  'design.greeting' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'design.show_cover' =>
  array(
    'type' => 'bool',
    'default' => '1',
  ),
  'design.show_progress' =>
  array(
    'type' => 'bool',
    'default' => '1',
  ),
  'design.show_sidebar' =>
  array(
    'type' => 'bool',
    'default' => '1',
  ),
  'webmention.enabled' =>
  array(
    'type' => 'bool',
    'default' => '0',
  ),
  'webmention.moderation' =>
  array(
    'type' => 'bool',
    'default' => '1',
  ),
  'webmention.outgoing' =>
  array(
    'type' => 'bool',
    'default' => '0',
  ),
  'webmention.verify_source' =>
  array(
    'type' => 'bool',
    'default' => '1',
  ),
  'webmention.rate_count' =>
  array(
    'type' => 'int',
    'default' => '10',
  ),
  'webmention.rate_window' =>
  array(
    'type' => 'int',
    'default' => '600',
  ),
  'webmention.mastodon_url' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'auth.totp_required_roles' =>
  array(
    'type' => 'list',
    'default' => 'admin',
  ),
  'auth.totp_allowed_roles' =>
  array(
    'type' => 'list',
    'default' => 'admin',
  ),
  'oauth.yandex_enabled' =>
  array(
    'type' => 'bool',
    'default' => '0',
  ),
  'oauth.yandex_client_id' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'oauth.yandex_client_secret' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'oauth.vk_enabled' =>
  array(
    'type' => 'bool',
    'default' => '0',
  ),
  'oauth.vk_client_id' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'oauth.vk_service_token' =>
  array(
    'type' => 'string',
    'default' => '',
  ),
  'questions.enabled' =>
  array(
    'type' => 'bool',
    'default' => '0',
  ),
);
