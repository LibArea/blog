<?php

declare(strict_types=1);

use App\Controllers\Admin\PluginListController;
use App\Controllers\Admin\PageController;
use App\Controllers\Admin\QuestionController;
use App\Controllers\Admin\DashboardController;
use App\Controllers\Admin\PostController;
use App\Controllers\Admin\PostActionsController;
use App\Controllers\Admin\CategoryController;
use App\Controllers\Admin\TagController;
use App\Controllers\Admin\TypeRecordsController;
use App\Controllers\Admin\TypeActionsController;
use App\Controllers\Admin\MediaController;
use App\Controllers\Admin\MediaActionsController;
use App\Controllers\Admin\CommentController;
use App\Controllers\Admin\WebmentionAdminController;
use App\Controllers\Admin\RevisionController;
use App\Controllers\Admin\SettingsController;
use App\Controllers\Admin\SeoIndexingController;
use App\Controllers\Admin\BackupController;
use App\Controllers\Admin\ImportController;
use App\Controllers\Admin\ThemeController;
use App\Controllers\Admin\SystemController;
use App\Controllers\Admin\UserController;
use App\Controllers\Admin\RoleController;
use App\Controllers\Admin\ProfileFieldController;
use App\Controllers\Admin\MenuController;
use App\Controllers\Admin\MessageController;
use App\Controllers\Admin\PaymentController;
use App\Controllers\Account\ProfileController;
use App\Controllers\Account\TwoFactorController;
use App\Controllers\Auth\LoginController;
use App\Controllers\Auth\OAuthController;
use App\Controllers\Auth\PasswordResetController;
use App\Controllers\Auth\RegisterController;
use App\Controllers\Account\CommentsController;
use App\Controllers\AccessController;
use App\Controllers\PaymentCheckoutController;
use App\Controllers\Content\ListingController;
use App\Controllers\Content\PostController as PublicPostController;
use App\Controllers\Content\CommentController as PublicCommentController;
use App\Controllers\ContactController;
use App\Controllers\CronController;
use App\Controllers\HealthController;
use App\Controllers\HomeController;
use App\Controllers\NotificationsController;
use App\Controllers\ReactionController;
use App\Controllers\PluginAdminController;
use App\Controllers\PluginAssetController;
use App\Controllers\ThemeAssetController;
use App\Controllers\ThemeVarsController;
use App\Controllers\SeoController;
use App\Controllers\QuestionsController;
use App\Controllers\SubscribeController;
use App\Controllers\ApiController;
use App\Controllers\WebmentionController;
use App\Middlewares\AdminMiddleware;

Route::get('/', null)->controller(HomeController::class, 'index')->name('homepage');

// Блог: поиск, архив, категории, теги.
Route::get('/sitemap.xml', null)->controller(SeoController::class, 'sitemap');
Route::get('/feed', null)->controller(SeoController::class, 'feed');
Route::get('/feed.json', null)->controller(SeoController::class, 'feedJson');
Route::get('/robots.txt', null)->controller(SeoController::class, 'robots');
Route::get('/webmention', null)->controller(WebmentionController::class, 'endpoint');
Route::post('/webmention', null)->controller(WebmentionController::class, 'endpoint');

Route::get('/maintenance', null)->controller(HomeController::class, 'maintenance');

// Служебные адреса.
Route::get('/healthz', null)->controller(HealthController::class, 'index')->name('health');
Route::get('/cron/{token}', null)->controller(CronController::class, 'maintenance')->name('cron');
Route::get('/preview/{id}/{token}', null)->controller(PublicPostController::class, 'preview')->name('preview');

Route::get('/lang/{code}', null)->controller(HomeController::class, 'switchLanguage')->name('lang');

// Статика плагинов: plugins/ вне DocumentRoot, отдаём только объявленную папку assets.
// Путь может быть любой вложенности (js/modules/app.js, img/deep/.../pixel.png) —
// его разбирает fallback-маршрут, остальные несовпавшие адреса получают 404.

// Статика темы: themes/{slug}/assets, чтобы тема была одной папкой.
Route::get('/theme-asset', null)->controller(ThemeAssetController::class, 'file');

// CSS переменных активной темы: вынесен из шаблонов для строгой CSP.
Route::get('/theme.css', null)->controller(ThemeVarsController::class, 'css');

Route::get('/forgot', null)->controller(PasswordResetController::class, 'forgotForm');
Route::post('/forgot', null)->controller(PasswordResetController::class, 'forgot');
Route::get('/reset/{token}', null)->controller(PasswordResetController::class, 'resetForm');
Route::post('/reset/{token}', null)->controller(PasswordResetController::class, 'reset');

Route::get('/search', null)->controller(ListingController::class, 'search')->name('search');
Route::get('/archive', null)->controller(ListingController::class, 'archive')->name('archive');
Route::get('/archive/{year}/{month?}', null)->controller(ListingController::class, 'archive');
Route::get('/contact', null)->controller(ContactController::class, 'show')->name('contact');
Route::post('/contact', null)->controller(ContactController::class, 'submit');
Route::get('/subscribe', null)->controller(SubscribeController::class, 'show')->name('subscribe');

// Вопросы автору: форма раньше страницы, иначе /questions/ask уйдёт в slug.
Route::get('/questions', null)->controller(QuestionsController::class, 'index');
Route::get('/questions/ask', null)->controller(QuestionsController::class, 'askForm');
Route::post('/questions/ask', null)->controller(QuestionsController::class, 'ask');
Route::get('/questions/{slug}', null)->controller(QuestionsController::class, 'show');
Route::get('/categories', null)->controller(ListingController::class, 'categories')->name('categories');
Route::get('/category/{slug}/feed', null)->controller(SeoController::class, 'categoryFeed');
Route::get('/category/{slug}', null)->controller(ListingController::class, 'category');
Route::get('/author/{username}', null)->controller(ListingController::class, 'author');
Route::get('/tag/{slug}', null)->controller(ListingController::class, 'tag');
Route::post('/comment', null)->controller(PublicCommentController::class, 'storeComment')->name('comment.store');
Route::post('/comment/{id}/edit', null)->controller(PublicCommentController::class, 'updateComment')->name('comment.edit');
Route::post('/comment/{id}/delete', null)->controller(PublicCommentController::class, 'deleteComment')->name('comment.delete');
Route::post('/comment/{id}/subscribe', null)->controller(PublicCommentController::class, 'toggleSubscription')->name('comment.subscribe');
Route::post('/reactions/toggle', null)->controller(ReactionController::class, 'toggle');

// Загрузка изображений для редакторов плагинов (право проверяется в контроллере).
Route::post('/media/upload', null)->controller(\App\Controllers\MediaController::class, 'upload');

// Аутентификация.
Route::get('/access', null)->controller(AccessController::class, 'form')->name('site.access');
Route::post('/access', null)->controller(AccessController::class, 'submit');

// Оплата платных записей и статус заказа.
Route::post('/pay/post/{id}', null)->controller(PaymentCheckoutController::class, 'startPostPayment');
Route::get('/pay/return', null)->controller(PaymentCheckoutController::class, 'returnFromPayment');
Route::post('/pay/return', null)->controller(PaymentCheckoutController::class, 'returnFromPayment');
Route::get('/pay/order/{id}', null)->controller(PaymentCheckoutController::class, 'showOrder');
Route::get('/login', null)->controller(LoginController::class, 'loginForm')->name('login');
Route::post('/login', null)->controller(LoginController::class, 'login');
Route::post('/logout', null)->controller(LoginController::class, 'logout');
Route::get('/oauth/{provider}', null)->controller(OAuthController::class, 'start')->name('oauth.start');
Route::get('/oauth/{provider}/callback', null)->controller(OAuthController::class, 'callback')->name('oauth.callback');
Route::get('/register', null)->controller(RegisterController::class, 'registerForm')->name('register');
Route::post('/register', null)->controller(RegisterController::class, 'register');
Route::get('/account', null)->controller(ProfileController::class, 'account');
Route::post('/account/oauth/{provider}/unlink', null)->controller(ProfileController::class, 'oauthUnlink');
Route::get('/notifications', null)->controller(NotificationsController::class, 'index');
Route::get('/notifications/open/{id}', null)->controller(NotificationsController::class, 'open');
Route::post('/notifications/read', null)->controller(NotificationsController::class, 'read');
Route::post('/notifications/read-all', null)->controller(NotificationsController::class, 'readAll');
Route::post('/account/profile', null)->controller(ProfileController::class, 'profileUpdate');
Route::post('/account/password', null)->controller(ProfileController::class, 'passwordUpdate');
Route::post('/account/author-page', null)->controller(ProfileController::class, 'authorPageUpdate');
Route::get('/account/comments', null)->controller(CommentsController::class, 'accountComments');
Route::post('/account/comments/{id}/edit', null)->controller(CommentsController::class, 'commentEdit');
Route::post('/account/comments/{id}/delete', null)->controller(CommentsController::class, 'commentDelete');
Route::get('/verify-email/{id}/{token}', null)->controller(RegisterController::class, 'verifyEmail');
Route::post('/account/verify/resend', null)->controller(RegisterController::class, 'resendVerification');
Route::post('/account/avatar', null)->controller(ProfileController::class, 'avatarUpload');
Route::post('/account/avatar/remove', null)->controller(ProfileController::class, 'avatarRemove');
Route::get('/account/totp/setup', null)->controller(TwoFactorController::class, 'twoFactorSetup');
Route::post('/account/totp/confirm', null)->controller(TwoFactorController::class, 'twoFactorConfirm');
Route::post('/account/totp/disable', null)->controller(TwoFactorController::class, 'twoFactorDisable');
Route::get('/login/2fa', null)->controller(LoginController::class, 'twoFactorForm');
Route::post('/login/2fa', null)->controller(LoginController::class, 'twoFactor');

// Админ-панель (только администратор). Вся группа под префиксом /admin
// и одним middleware доступа.
Route::toGroup()
    ->prefix('/admin')
    ->middleware(AdminMiddleware::class);

Route::get('/', null)->controller(DashboardController::class, 'index');
Route::get('/posts', null)->controller(PostController::class, 'index');
Route::get('/posts/create', null)->controller(PostController::class, 'create');
Route::post('/posts', null)->controller(PostController::class, 'store');
Route::post('/posts/spellcheck', null)->controller(\App\Controllers\Admin\SpellerController::class, 'check');
Route::get('/posts/{id}/edit', null)->controller(PostController::class, 'edit');
Route::post('/posts/bulk', null)->controller(PostActionsController::class, 'bulk');
Route::post('/posts/{id}', null)->controller(PostController::class, 'update');
Route::post('/posts/{id}/autosave', null)->controller(PostController::class, 'autosave');
Route::get('/posts/{id}/revisions/{revisionId}/preview', null)->controller(RevisionController::class, 'revisionPreview');
Route::get('/posts/{id}/revisions/{revisionId}/diff', null)->controller(RevisionController::class, 'revisionDiff');
Route::post('/posts/{id}/revisions/{revisionId}/restore', null)->controller(RevisionController::class, 'restoreRevision');
Route::post('/posts/{id}/delete', null)->controller(PostActionsController::class, 'destroy');
Route::get('/posts/{id}/markdown', null)->controller(PostActionsController::class, 'exportMarkdown');

Route::post('/posts/{id}/restore', null)->controller(PostActionsController::class, 'restorePost');

// Универсальная админка для типов из конфига и плагинов.
Route::get('/type/{type}', null)->controller(TypeRecordsController::class, 'index');
Route::get('/type/{type}/create', null)->controller(TypeRecordsController::class, 'create');
Route::post('/type/{type}', null)->controller(TypeRecordsController::class, 'store');
Route::get('/type/{type}/{id}/edit', null)->controller(TypeRecordsController::class, 'edit');
Route::post('/type/{type}/{id}', null)->controller(TypeRecordsController::class, 'update');
Route::post('/type/{type}/{id}/autosave', null)->controller(TypeRecordsController::class, 'autosave');
Route::post('/type/{type}/{id}/approve', null)->controller(TypeActionsController::class, 'approve');
Route::post('/type/{type}/{id}/reject', null)->controller(TypeActionsController::class, 'reject');
Route::get('/type/{type}/{id}/revisions/{revisionId}/preview', null)->controller(RevisionController::class, 'typeRevisionPreview');
Route::get('/type/{type}/{id}/revisions/{revisionId}/diff', null)->controller(RevisionController::class, 'typeRevisionDiff');
Route::post('/type/{type}/{id}/revisions/{revisionId}/restore', null)->controller(RevisionController::class, 'typeRestoreRevision');
Route::post('/type/{type}/{id}/delete', null)->controller(TypeActionsController::class, 'destroy');
Route::post('/type/{type}/{id}/restore', null)->controller(TypeActionsController::class, 'restore');
Route::get('/plugins', null)->controller(PluginListController::class, 'plugins');
Route::post('/plugins/activate', null)->controller(PluginListController::class, 'activatePlugin');
Route::post('/plugins/deactivate', null)->controller(PluginListController::class, 'deactivatePlugin');
Route::post('/plugins/install', null)->controller(PluginListController::class, 'installPlugin');
Route::post('/plugins/delete', null)->controller(PluginListController::class, 'deletePlugin');
// Настройки плагина: общая страница для любого плагина с секцией settings.
Route::get('/plugins/{slug}', null)->controller(PluginAdminController::class, 'show');
Route::post('/plugins/{slug}', null)->controller(PluginAdminController::class, 'save');

Route::get('/comments', null)->controller(CommentController::class, 'comments');
Route::get('/comments/deleted', null)->controller(CommentController::class, 'commentsDeleted');
Route::post('/comments/restore', null)->controller(CommentController::class, 'commentRestore');
Route::post('/comments/status', null)->controller(CommentController::class, 'commentStatus');
Route::post('/comments/update', null)->controller(CommentController::class, 'commentUpdate');
Route::post('/comments/delete', null)->controller(CommentController::class, 'commentDelete');

Route::get('/webmentions', null)->controller(WebmentionAdminController::class, 'index');
Route::post('/webmentions/status', null)->controller(WebmentionAdminController::class, 'status');
Route::post('/webmentions/delete', null)->controller(WebmentionAdminController::class, 'delete');

Route::get('/messages', null)->controller(MessageController::class, 'index');
Route::post('/messages/read', null)->controller(MessageController::class, 'read');
Route::post('/messages/read-all', null)->controller(MessageController::class, 'readAll');
Route::post('/messages/delete', null)->controller(MessageController::class, 'delete');

Route::get('/media', null)->controller(MediaController::class, 'media');
Route::get('/media/picker', null)->controller(MediaController::class, 'mediaPicker');
Route::post('/media/upload', null)->controller(MediaController::class, 'uploadMedia');
Route::post('/media/delete', null)->controller(MediaActionsController::class, 'deleteMedia');
Route::post('/media/bulk-delete', null)->controller(MediaActionsController::class, 'bulkDeleteMedia');
Route::post('/media/alt', null)->controller(MediaActionsController::class, 'updateMediaAlt');
Route::post('/media/cover', null)->controller(MediaActionsController::class, 'setMediaCover');

Route::get('/import', null)->controller(ImportController::class, 'index');
Route::post('/import', null)->controller(ImportController::class, 'upload');
Route::post('/import/export', null)->controller(ImportController::class, 'importExport');

Route::get('/settings', null)->controller(SettingsController::class, 'settingsPage');
Route::post('/settings', null)->controller(SettingsController::class, 'saveSettings');
Route::post('/settings/indexing', null)->controller(SeoIndexingController::class, 'indexingAction');

Route::get('/menu', null)->controller(MenuController::class, 'menu');
Route::post('/menu', null)->controller(MenuController::class, 'menuStore');
Route::post('/menu/{id}/move', null)->controller(MenuController::class, 'menuMove');
Route::post('/menu/{id}/delete', null)->controller(MenuController::class, 'menuDelete');
Route::post('/menu/{id}', null)->controller(MenuController::class, 'menuUpdate');

Route::get('/categories', null)->controller(CategoryController::class, 'categories');
Route::get('/categories/create', null)->controller(CategoryController::class, 'categoryCreate');
Route::post('/categories', null)->controller(CategoryController::class, 'categoryStore');
Route::get('/categories/{id}/edit', null)->controller(CategoryController::class, 'categoryEdit');
Route::post('/categories/{id}', null)->controller(CategoryController::class, 'categoryUpdate');
Route::post('/categories/{id}/delete', null)->controller(CategoryController::class, 'categoryDelete');

Route::get('/coauthors/suggest', null)->controller(UserController::class, 'coauthorsSuggest');

Route::get('/tags', null)->controller(TagController::class, 'tags');
Route::get('/tags/suggest', null)->controller(TagController::class, 'tagsSuggest');
Route::get('/tags/create', null)->controller(TagController::class, 'tagCreate');
Route::post('/tags', null)->controller(TagController::class, 'tagStore');
Route::get('/tags/{id}/edit', null)->controller(TagController::class, 'tagEdit');
Route::post('/tags/{id}', null)->controller(TagController::class, 'tagUpdate');
Route::post('/tags/{id}/delete', null)->controller(TagController::class, 'tagDelete');

Route::get('/audit', null)->controller(SystemController::class, 'audit');
Route::get('/theme-preview/{slug}', null)->controller(SystemController::class, 'themePreview');
Route::get('/themes', null)->controller(ThemeController::class, 'themes');
Route::post('/themes/activate', null)->controller(ThemeController::class, 'activate');
Route::post('/themes/design', null)->controller(ThemeController::class, 'saveDesign');
Route::post('/themes/design/reset', null)->controller(ThemeController::class, 'resetDesign');
Route::post('/themes/install', null)->controller(ThemeController::class, 'install');
Route::post('/themes/delete', null)->controller(ThemeController::class, 'delete');
Route::get('/questions', null)->controller(QuestionController::class, 'index');
Route::post('/questions/{id}/approve', null)->controller(QuestionController::class, 'approve');
Route::post('/questions/{id}/reject', null)->controller(QuestionController::class, 'reject');
Route::post('/questions/{id}/fields', null)->controller(QuestionController::class, 'saveFields');
Route::post('/questions/{id}/delete', null)->controller(QuestionController::class, 'destroy');
Route::post('/questions/{id}/restore', null)->controller(QuestionController::class, 'restore');
Route::post('/questions/{id}/purge', null)->controller(QuestionController::class, 'purge');

Route::get('/payments', null)->controller(PaymentController::class, 'index');
Route::get('/payments/{id}', null)->controller(PaymentController::class, 'show');

Route::get('/pages', null)->controller(PageController::class, 'pagesList');
Route::get('/pages/create', null)->controller(PageController::class, 'pageCreate');
Route::post('/pages', null)->controller(PageController::class, 'pageStore');
Route::get('/pages/{id}/edit', null)->controller(PageController::class, 'pageEdit');
Route::post('/pages/{id}', null)->controller(PageController::class, 'pageUpdate');
Route::post('/pages/{id}/delete', null)->controller(PageController::class, 'pageDestroy');
Route::get('/content', null)->controller(SystemController::class, 'content');
Route::get('/status', null)->controller(SystemController::class, 'status');
Route::post('/status/backup', null)->controller(BackupController::class, 'backupNow');
Route::post('/status/backup/s3', null)->controller(BackupController::class, 'sendBackupS3');
Route::post('/status/cache', null)->controller(SystemController::class, 'clearCache');
Route::get('/status/schema', null)->controller(SystemController::class, 'schema');
Route::post('/status/schema/migrate', null)->controller(SystemController::class, 'migrateSchema');
Route::post('/status/update', null)->controller(SystemController::class, 'updatePackage');
Route::post('/status/cron', null)->controller(SystemController::class, 'cronTest');

Route::get('/status/backup/{file}', null)->controller(BackupController::class, 'downloadBackup');
Route::post('/status/restore', null)->controller(BackupController::class, 'restoreBackup');
Route::get('/status/export', null)->controller(BackupController::class, 'exportContent');
Route::post('/settings/mail-test', null)->controller(SettingsController::class, 'mailTest');

Route::get('/users', null)->controller(UserController::class, 'users');
Route::get('/users/profile-fields', null)->controller(ProfileFieldController::class, 'profileFields');
Route::post('/users/profile-fields', null)->controller(ProfileFieldController::class, 'profileFieldSave');
Route::post('/users/profile-fields/delete', null)->controller(ProfileFieldController::class, 'profileFieldDelete');
Route::post('/users/role-caps', null)->controller(RoleController::class, 'saveRoleCaps');
Route::post('/users/roles', null)->controller(RoleController::class, 'saveCustomRole');
Route::post('/users/roles/delete', null)->controller(RoleController::class, 'deleteCustomRole');
Route::post('/users/{id}/role', null)->controller(UserController::class, 'userRole');
Route::get('/users/{id}/edit', null)->controller(UserController::class, 'userEdit');
Route::post('/users/{id}', null)->controller(UserController::class, 'userUpdate');
Route::post('/users/{id}/ban', null)->controller(UserController::class, 'userBan');
Route::post('/users/{id}/unban', null)->controller(UserController::class, 'userUnban');
Route::post('/users/{id}/delete', null)->controller(UserController::class, 'userDelete');

Route::endGroup();

// Маршруты активных плагинов (префикс /plugin/{slug}).
require __DIR__ . '/plugins.php';

// Read-only API (публичные данные, без сессии и записи).
Route::get('/api/posts', null)->controller(ApiController::class, 'posts');
Route::get('/api/post/{slug}', null)->controller(ApiController::class, 'post');
Route::get('/api/taxonomies', null)->controller(ApiController::class, 'taxonomies');

// Отдельный пост — корневой путь /{slug}. Должен быть последним,
// чтобы фиксированные маршруты обрабатывались с приоритетом.
Route::get('/{slug}', null)->controller(PublicPostController::class, 'post')->name('post');
Route::post('/{slug}/unlock', null)->controller(PublicPostController::class, 'unlock')->name('post.unlock');
Route::post('/{slug}/lock', null)->controller(PublicPostController::class, 'lock')->name('post.lock');

// Несовпавшие адреса: статика плагинов с любой вложенностью или 404.
Route::fallback()->controller(PluginAssetController::class, 'fallback');
