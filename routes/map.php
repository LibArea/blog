<?php

use App\Controllers\AdminController;
use App\Controllers\AuthController;
use App\Controllers\BlogController;
use App\Controllers\CronController;
use App\Controllers\HealthController;
use App\Controllers\HomeController;
use App\Controllers\PluginAdminController;
use App\Controllers\PluginAssetController;
use App\Controllers\ThemeAssetController;
use App\Controllers\SeoController;
use App\Middlewares\AdminMiddleware;

Route::get('/', null)->controller(HomeController::class, 'index')->name('homepage');

// Блог: поиск, архив, категории, теги.
Route::get('/sitemap.xml', null)->controller(SeoController::class, 'sitemap');
Route::get('/feed', null)->controller(SeoController::class, 'feed');
Route::get('/robots.txt', null)->controller(SeoController::class, 'robots');

Route::get('/maintenance', null)->controller(HomeController::class, 'maintenance');

// Служебные адреса.
Route::get('/healthz', null)->controller(HealthController::class, 'index')->name('health');
Route::get('/cron/{token}', null)->controller(CronController::class, 'maintenance')->name('cron');
Route::get('/preview/{id}/{token}', null)->controller(BlogController::class, 'preview')->name('preview');

Route::get('/lang/{code}', null)->controller(HomeController::class, 'switchLanguage')->name('lang');

// Статика плагинов: plugins/ вне DocumentRoot, отдаём только объявленную папку assets.
Route::get('/plugin/{slug}/assets/{file}', null)->controller(PluginAssetController::class, 'asset');

// Статика темы: themes/{slug}/assets, чтобы тема была одной папкой.
Route::get('/theme-asset', null)->controller(ThemeAssetController::class, 'file');

Route::get('/forgot', null)->controller(AuthController::class, 'forgotForm');
Route::post('/forgot', null)->controller(AuthController::class, 'forgot');
Route::get('/reset/{token}', null)->controller(AuthController::class, 'resetForm');
Route::post('/reset/{token}', null)->controller(AuthController::class, 'reset');

Route::get('/search', null)->controller(BlogController::class, 'search')->name('search');
Route::get('/archive', null)->controller(BlogController::class, 'archive')->name('archive');
Route::get('/archive/{year}/{month?}', null)->controller(BlogController::class, 'archive');
Route::get('/categories', null)->controller(BlogController::class, 'categories')->name('categories');
Route::get('/category/{slug}', null)->controller(BlogController::class, 'category');
Route::get('/tag/{slug}', null)->controller(BlogController::class, 'tag');
Route::post('/comment', null)->controller(BlogController::class, 'storeComment')->name('comment.store');

// Аутентификация.
Route::get('/login', null)->controller(AuthController::class, 'loginForm')->name('login');
Route::post('/login', null)->controller(AuthController::class, 'login');
Route::post('/logout', null)->controller(AuthController::class, 'logout');
Route::get('/register', null)->controller(AuthController::class, 'registerForm')->name('register');
Route::post('/register', null)->controller(AuthController::class, 'register');
Route::get('/account', null)->controller(AuthController::class, 'account');

// Админ-панель (только администратор). Вся группа под префиксом /admin
// и одним middleware доступа.
Route::toGroup()
    ->prefix('/admin')
    ->middleware(AdminMiddleware::class);

    Route::get('/', null)->controller(AdminController::class, 'index');
    Route::get('/posts/create', null)->controller(AdminController::class, 'create');
    Route::post('/posts', null)->controller(AdminController::class, 'store');
    Route::get('/posts/{id}/edit', null)->controller(AdminController::class, 'edit');
    Route::post('/posts/bulk', null)->controller(AdminController::class, 'bulk');
    Route::post('/posts/{id}', null)->controller(AdminController::class, 'update');
    Route::post('/posts/{id}/autosave', null)->controller(AdminController::class, 'autosave');
    Route::get('/posts/{id}/revisions/{revisionId}/preview', null)->controller(AdminController::class, 'revisionPreview');
    Route::get('/posts/{id}/revisions/{revisionId}/diff', null)->controller(AdminController::class, 'revisionDiff');
    Route::post('/posts/{id}/revisions/{revisionId}/restore', null)->controller(AdminController::class, 'restoreRevision');
    Route::post('/posts/{id}/delete', null)->controller(AdminController::class, 'destroy');
    Route::get('/posts/{id}/markdown', null)->controller(AdminController::class, 'exportMarkdown');

    Route::get('/trash', null)->controller(AdminController::class, 'trash');
    Route::post('/trash/{id}/restore', null)->controller(AdminController::class, 'restorePost');
    Route::post('/trash/{id}/delete', null)->controller(AdminController::class, 'forceDeletePost');

    Route::get('/plugins', null)->controller(AdminController::class, 'plugins');
    Route::post('/plugins/activate', null)->controller(AdminController::class, 'activatePlugin');
    Route::post('/plugins/deactivate', null)->controller(AdminController::class, 'deactivatePlugin');
    // Настройки плагина: общая страница для любого плагина с секцией settings.
    Route::get('/plugins/{slug}', null)->controller(PluginAdminController::class, 'show');
    Route::post('/plugins/{slug}', null)->controller(PluginAdminController::class, 'save');

    Route::get('/comments', null)->controller(AdminController::class, 'comments');
    Route::post('/comments/status', null)->controller(AdminController::class, 'commentStatus');
    Route::post('/comments/update', null)->controller(AdminController::class, 'commentUpdate');
    Route::post('/comments/delete', null)->controller(AdminController::class, 'commentDelete');

    Route::get('/media', null)->controller(AdminController::class, 'media');
    Route::get('/media/picker', null)->controller(AdminController::class, 'mediaPicker');
    Route::post('/media/upload', null)->controller(AdminController::class, 'uploadMedia');
    Route::post('/media/delete', null)->controller(AdminController::class, 'deleteMedia');
    Route::post('/media/bulk-delete', null)->controller(AdminController::class, 'bulkDeleteMedia');
    Route::post('/media/alt', null)->controller(AdminController::class, 'updateMediaAlt');
    Route::post('/media/cover', null)->controller(AdminController::class, 'setMediaCover');

    Route::get('/settings', null)->controller(AdminController::class, 'settingsPage');
    Route::post('/settings', null)->controller(AdminController::class, 'saveSettings');

    Route::get('/menu', null)->controller(AdminController::class, 'menu');
    Route::post('/menu', null)->controller(AdminController::class, 'menuStore');
    Route::post('/menu/{id}/move', null)->controller(AdminController::class, 'menuMove');
    Route::post('/menu/{id}/delete', null)->controller(AdminController::class, 'menuDelete');
    Route::post('/menu/{id}', null)->controller(AdminController::class, 'menuUpdate');

    Route::get('/categories', null)->controller(AdminController::class, 'categories');
    Route::get('/categories/create', null)->controller(AdminController::class, 'categoryCreate');
    Route::post('/categories', null)->controller(AdminController::class, 'categoryStore');
    Route::get('/categories/{id}/edit', null)->controller(AdminController::class, 'categoryEdit');
    Route::post('/categories/{id}', null)->controller(AdminController::class, 'categoryUpdate');
    Route::post('/categories/{id}/delete', null)->controller(AdminController::class, 'categoryDelete');

    Route::get('/tags', null)->controller(AdminController::class, 'tags');
    Route::get('/tags/suggest', null)->controller(AdminController::class, 'tagsSuggest');
    Route::get('/tags/create', null)->controller(AdminController::class, 'tagCreate');
    Route::post('/tags', null)->controller(AdminController::class, 'tagStore');
    Route::get('/tags/{id}/edit', null)->controller(AdminController::class, 'tagEdit');
    Route::post('/tags/{id}', null)->controller(AdminController::class, 'tagUpdate');
    Route::post('/tags/{id}/delete', null)->controller(AdminController::class, 'tagDelete');

    Route::get('/audit', null)->controller(AdminController::class, 'audit');
    Route::get('/theme-preview/{slug}', null)->controller(AdminController::class, 'themePreview');
    Route::get('/pages', null)->controller(AdminController::class, 'pagesList');
    Route::get('/pages/create', null)->controller(AdminController::class, 'pageCreate');
    Route::post('/pages', null)->controller(AdminController::class, 'pageStore');
    Route::get('/pages/{id}/edit', null)->controller(AdminController::class, 'pageEdit');
    Route::post('/pages/{id}', null)->controller(AdminController::class, 'pageUpdate');
    Route::post('/pages/{id}/delete', null)->controller(AdminController::class, 'pageDestroy');
    Route::get('/content', null)->controller(AdminController::class, 'content');
    Route::get('/status', null)->controller(AdminController::class, 'status');
    Route::post('/status/backup', null)->controller(AdminController::class, 'backupNow');
    Route::get('/status/backup/{file}', null)->controller(AdminController::class, 'downloadBackup');
    Route::post('/settings/mail-test', null)->controller(AdminController::class, 'mailTest');

    Route::get('/users', null)->controller(AdminController::class, 'users');
    Route::post('/users/{id}/role', null)->controller(AdminController::class, 'userRole');
    Route::post('/users/{id}/ban', null)->controller(AdminController::class, 'userBan');
    Route::post('/users/{id}/unban', null)->controller(AdminController::class, 'userUnban');
    Route::post('/users/{id}/delete', null)->controller(AdminController::class, 'userDelete');

Route::endGroup();

// Маршруты активных плагинов (префикс /plugin/{slug}).
require __DIR__ . '/plugins.php';

// Отдельный пост — корневой путь /{slug}. Должен быть последним,
// чтобы фиксированные маршруты обрабатывались с приоритетом.
Route::get('/{slug}', null)->controller(BlogController::class, 'post')->name('post');