<?php

declare(strict_types=1);

/*
 * Типы записей: что за контент живёт в таблице entries.
 *
 * Ядро не знает названий прикладных сущностей — здесь только данные о типе:
 * публичен ли он, есть ли у него свой адрес, шаблоны, право и участие
 * в ленте/поиске/карте сайта. Новый тип добавляется записью в этот массив,
 * а не ветвлением в контроллерах.
 *
 * `post` и `page` — прежние типы: их поведение описано здесь же, чтобы
 * новые типы не обрастали копиями их кода.
 */

return [
    'post' => [
        'label' => 'type.post',
        // Публичность: тип виден читателям без дополнительных настроек.
        'public' => true,
        // Настройка-переключатель публичности; null — публичность только из конфига.
        'settings_flag' => null,
        'route' => '/{slug}',
        'list_route' => '/',
        'template' => 'blog/post',
        'list_template' => null,
        'feed' => true,
        'search' => true,
        'sitemap' => true,
        'comments' => true,
        'capability' => 'content.edit',
        // Автор с правом content.create может создавать и вести свои записи этого типа.
        'author_create' => true,
        'admin_url' => '/admin/entries',
        // Порядок разбора адреса: меньше — раньше.
        'priority' => 10,
    ],

    'page' => [
        'label' => 'type.page',
        'public' => true,
        'settings_flag' => null,
        'route' => '/{slug}',
        'list_route' => null,
        'template' => 'blog/page',
        'list_template' => null,
        'feed' => false,
        'search' => false,
        'sitemap' => true,
        'comments' => false,
        // Страницы — документация сайта: только администратор (page.manage).
        'capability' => 'page.manage',
        'author_create' => false,
        'admin_url' => '/admin/pages',
        'priority' => 20,
    ],

    'question' => [
        'label' => 'type.question',
        // Вопросы приходят с публичной формы; админка вопросов — для модерации (content.edit).
        // Публичность и остальные возможности включаются в «Настройках → Типы записей».
        'public' => false,
        'settings_flag' => null,
        'route' => '/questions/{slug}',
        'list_route' => '/questions',
        'template' => 'questions/post',
        'list_template' => 'questions/index',
        'feed' => true,
        'search' => true,
        'sitemap' => true,
        // Ответы — обычные комментарии к вопросу (механика комментариев).
        'comments' => true,
        'best_answer' => true,
        // Почта автора вопроса — в question_email; после первого ответа автор
        // получает уведомление (письмо берёт тексты из questions.*).
        'author_email_meta' => 'question_email',
        'notify_first_comment' => true,
        'notify_mail_prefix' => 'questions',
        'notify_mail_subject' => 'questions.answer_mail_subject',
        'notify_mail_intro' => 'questions.answer_mail_intro',
        'notify_mail_button' => 'questions.answer_mail_button',
        'comments_title' => 'questions.answers_title',
        'comments_empty' => 'questions.answers_empty',
        'comments_reply' => 'questions.reply',
        'comments_submit' => 'questions.answer_submit',
        'comments_sort' => 'new',
        'capability' => 'content.edit',
        'author_create' => false,
        'admin_url' => '/admin/questions',
        'priority' => 30,
    ],
];
