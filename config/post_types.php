<?php

declare(strict_types=1);

/*
 * Типы записей: что за контент живёт в таблице posts.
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
        'admin_url' => '/admin/posts',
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
        'public' => false,
        'settings_flag' => 'questions.public',
        'route' => '/questions/{slug}',
        'list_route' => '/questions',
        'template' => 'questions/post',
        'list_template' => 'questions/index',
        'feed' => false,
        'search' => true,
        'sitemap' => true,
        'comments' => false,
        'capability' => 'content.edit',
        'author_create' => false,
        'admin_url' => '/admin/questions',
        'priority' => 30,

        // Поля типа: хранятся в post_meta под этими же ключами, форма
        // в админке строится по этому описанию, а не по коду шаблона.
        'fields' => [
            'question_answer' => [
                'type' => 'text',
                'label' => 'admin.question_answer',
                'help' => 'admin.question_answer_hint',
            ],
        ],
    ],
];
