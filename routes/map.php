<?php

declare(strict_types=1);

use App\Controllers\Admin\PluginListController;
use App\Controllers\Admin\PageController;
use App\Controllers\Admin\QuestionController;
use App\Controllers\Admin\DashboardController;
use App\Controllers\Admin\EntryController;
use App\Controllers\Admin\EntryActionsController;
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
use App\Controllers\SupportController;
use App\Controllers\Content\ListingController;
use App\Controllers\Content\EntryController as PublicPostController;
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
Route::get('/sitemap.xml', null)->controller(SeoController::class, 'sitemap')->name('sitemap');
Route::get('/feed', null)->controller(SeoController::class, 'feed')->name('feed');
Route::get('/feed.json', null)->controller(SeoController::class, 'feedJson')->name('feed.json');
Route::get('/robots.txt', null)->controller(SeoController::class, 'robots')->name('robots');
Route::get('/webmention', null)->controller(WebmentionController::class, 'endpoint')->name('webmention.endpoint');
Route::post('/webmention', null)->controller(WebmentionController::class, 'endpoint')->name('webmention.endpoint.post');

Route::get('/maintenance', null)->controller(HomeController::class, 'maintenance')->name('maintenance');

// Служебные адреса.
Route::get('/healthz', null)->controller(HealthController::class, 'index')->name('health');
Route::get('/cron/{token}', null)->controller(CronController::class, 'maintenance')->where(['token' => '[A-Za-z0-9_-]+'])->name('cron');
Route::get('/preview/{id}/{token}', null)->controller(PublicPostController::class, 'preview')->where(['id' => '[0-9]+'])->name('preview');

Route::get('/lang/{code}', null)->controller(HomeController::class, 'switchLanguage')->where(['code' => '[A-Za-z_-]+'])->name('lang');

// Статика плагинов: plugins/ вне DocumentRoot, отдаём только объявленную папку assets.
// Путь может быть любой вложенности (js/modules/app.js, img/deep/.../pixel.png) —
// его разбирает fallback-маршрут, остальные несовпавшие адреса получают 404.

// Статика темы: themes/{slug}/assets, чтобы тема была одной папкой.
Route::get('/theme-asset', null)->controller(ThemeAssetController::class, 'file')->name('theme.asset');

// CSS переменных активной темы: вынесен из шаблонов для строгой CSP.
Route::get('/theme.css', null)->controller(ThemeVarsController::class, 'css')->name('theme.css');

Route::get('/forgot', null)->controller(PasswordResetController::class, 'forgotForm')->name('forgot');
Route::post('/forgot', null)->controller(PasswordResetController::class, 'forgot')->name('forgot.submit');
Route::get('/reset/{token}', null)->controller(PasswordResetController::class, 'resetForm')->where(['token' => '[A-Za-z0-9_-]+'])->name('reset');
Route::post('/reset/{token}', null)->controller(PasswordResetController::class, 'reset')->where(['token' => '[A-Za-z0-9_-]+'])->name('reset.submit');

Route::get('/search', null)->controller(ListingController::class, 'search')->name('search');
Route::get('/archive', null)->controller(ListingController::class, 'archive')->name('archive');
Route::get('/archive/{year}/{month?}', null)->controller(ListingController::class, 'archive')->where(['year' => '[0-9]{4}', 'month' => '[0-9]{1,2}'])->name('archive.show');
Route::get('/contact', null)->controller(ContactController::class, 'show')->name('contact');
Route::post('/contact', null)->controller(ContactController::class, 'submit')->name('contact.submit');
Route::get('/subscribe', null)->controller(SubscribeController::class, 'show')->name('subscribe');

// Вопросы автору: форма раньше страницы, иначе /questions/ask уйдёт в slug.
Route::get('/questions', null)->controller(QuestionsController::class, 'index')->name('questions.index');
Route::get('/questions/ask', null)->controller(QuestionsController::class, 'askForm')->name('questions.ask');
Route::post('/questions/ask', null)->controller(QuestionsController::class, 'ask')->name('questions.ask.submit');
Route::get('/questions/{slug}', null)->controller(QuestionsController::class, 'show')->name('questions.show');
Route::get('/categories', null)->controller(ListingController::class, 'categories')->name('categories');
Route::get('/category/{slug}/feed', null)->controller(SeoController::class, 'categoryFeed')->name('category.feed');
Route::get('/category/{slug}', null)->controller(ListingController::class, 'category')->name('category.show');
Route::get('/author/{username}', null)->controller(ListingController::class, 'author')->name('author.show');
Route::post('/author/{username}/subscribe', null)->controller(ListingController::class, 'toggleAuthorSubscription')->name('author.subscribe');
Route::get('/@{username}', null)->controller(ListingController::class, 'author')->name('author.at');
Route::get('/tag/{slug}', null)->controller(ListingController::class, 'tag')->name('tag.show');
Route::post('/comment', null)->controller(PublicCommentController::class, 'storeComment')->name('comment.store');
Route::post('/comment/{id}/edit', null)->controller(PublicCommentController::class, 'updateComment')->where(['id' => '[0-9]+'])->name('comment.edit');
Route::post('/comment/{id}/delete', null)->controller(PublicCommentController::class, 'deleteComment')->where(['id' => '[0-9]+'])->name('comment.delete');
Route::post('/comment/{id}/subscribe', null)->controller(PublicCommentController::class, 'toggleSubscription')->where(['id' => '[0-9]+'])->name('comment.subscribe');
Route::post('/comment/{id}/best', null)->controller(PublicCommentController::class, 'bestComment')->where(['id' => '[0-9]+'])->name('comment.best');
Route::post('/reactions/toggle', null)->controller(ReactionController::class, 'toggle')->name('reactions.toggle');

// Загрузка изображений для редакторов плагинов (право проверяется в контроллере).
Route::post('/media/upload', null)->controller(\App\Controllers\MediaController::class, 'upload')->name('media.upload');

// Аутентификация.
Route::get('/access', null)->controller(AccessController::class, 'form')->name('site.access');
Route::post('/access', null)->controller(AccessController::class, 'submit')->name('site.access.submit');

// Оплата платных записей и статус заказа.
Route::post('/pay/post/{id}', null)->controller(PaymentCheckoutController::class, 'startPostPayment')->where(['id' => '[0-9]+'])->name('pay.start');
Route::get('/pay/return', null)->controller(PaymentCheckoutController::class, 'returnFromPayment')->name('pay.return');
Route::post('/pay/return', null)->controller(PaymentCheckoutController::class, 'returnFromPayment')->name('pay.return.submit');
Route::get('/pay/order/{id}', null)->controller(PaymentCheckoutController::class, 'showOrder')->where(['id' => '[0-9]+'])->name('pay.order');
Route::post('/support/pay', null)->controller(SupportController::class, 'pay')->name('support.pay');
Route::get('/support/return', null)->controller(SupportController::class, 'result')->name('support.return');
Route::get('/login', null)->controller(LoginController::class, 'loginForm')->name('login');
Route::post('/login', null)->controller(LoginController::class, 'login')->name('login.submit');
Route::post('/logout', null)->controller(LoginController::class, 'logout')->name('logout');
Route::get('/oauth/{provider}', null)->controller(OAuthController::class, 'start')->where(['provider' => '[a-z0-9_-]+'])->name('oauth.start');
Route::get('/oauth/{provider}/callback', null)->controller(OAuthController::class, 'callback')->where(['provider' => '[a-z0-9_-]+'])->name('oauth.callback');
Route::get('/register', null)->controller(RegisterController::class, 'registerForm')->name('register');
Route::post('/register', null)->controller(RegisterController::class, 'register')->name('register.submit');
Route::get('/account', null)->controller(ProfileController::class, 'account')->name('account.index');
Route::post('/account/oauth/{provider}/unlink', null)->controller(ProfileController::class, 'oauthUnlink')->where(['provider' => '[a-z0-9_-]+'])->name('account.oauth.unlink');
Route::get('/notifications', null)->controller(NotificationsController::class, 'index')->name('notifications.index');
Route::get('/notifications/open/{id}', null)->controller(NotificationsController::class, 'open')->where(['id' => '[0-9]+'])->name('notifications.open');
Route::post('/notifications/read', null)->controller(NotificationsController::class, 'read')->name('notifications.read');
Route::post('/notifications/read-all', null)->controller(NotificationsController::class, 'readAll')->name('notifications.read-all');
Route::post('/account/profile', null)->controller(ProfileController::class, 'profileUpdate')->name('account.profile');
Route::post('/account/password', null)->controller(ProfileController::class, 'passwordUpdate')->name('account.password');
Route::post('/account/author-page', null)->controller(ProfileController::class, 'authorPageUpdate')->name('account.author-page');
Route::get('/account/comments', null)->controller(CommentsController::class, 'accountComments')->name('account.comments');
Route::post('/account/comments/{id}/edit', null)->controller(CommentsController::class, 'commentEdit')->where(['id' => '[0-9]+'])->name('account.comments.edit');
Route::post('/account/comments/{id}/delete', null)->controller(CommentsController::class, 'commentDelete')->where(['id' => '[0-9]+'])->name('account.comments.delete');
Route::get('/verify-email/{id}/{token}', null)->controller(RegisterController::class, 'verifyEmail')->where(['id' => '[0-9]+'])->name('verify.email');
Route::post('/account/verify/resend', null)->controller(RegisterController::class, 'resendVerification')->name('account.verify.resend');
Route::post('/account/avatar', null)->controller(ProfileController::class, 'avatarUpload')->name('account.avatar');
Route::post('/account/avatar/remove', null)->controller(ProfileController::class, 'avatarRemove')->name('account.avatar.remove');
Route::get('/account/totp/setup', null)->controller(TwoFactorController::class, 'twoFactorSetup')->name('account.totp.setup');
Route::post('/account/totp/confirm', null)->controller(TwoFactorController::class, 'twoFactorConfirm')->name('account.totp.confirm');
Route::post('/account/totp/disable', null)->controller(TwoFactorController::class, 'twoFactorDisable')->name('account.totp.disable');
Route::get('/login/2fa', null)->controller(LoginController::class, 'twoFactorForm')->name('login.2fa');
Route::post('/login/2fa', null)->controller(LoginController::class, 'twoFactor')->name('login.2fa.submit');

// Админ-панель (только администратор). Вся группа под префиксом /admin
// и одним middleware доступа.
Route::toGroup()
    ->prefix('/admin')
    ->middleware(AdminMiddleware::class);

Route::get('/', null)->controller(DashboardController::class, 'index')->name('admin.dashboard');
Route::get('/entries', null)->controller(EntryController::class, 'index')->name('admin.entries.index');
Route::get('/entries/create', null)->controller(EntryController::class, 'create')->name('admin.entries.create');
Route::post('/entries', null)->controller(EntryController::class, 'store')->name('admin.entries.store');
Route::post('/entries/spellcheck', null)->controller(\App\Controllers\Admin\SpellerController::class, 'check')->name('admin.entries.spellcheck');
Route::get('/entries/link-preview', null)->controller(EntryController::class, 'linkPreview')->name('admin.entries.link-preview');
Route::get('/entries/embed-preview', null)->controller(EntryController::class, 'embedPreview')->name('admin.entries.embed-preview');
Route::get('/entries/{id}/edit', null)->controller(EntryController::class, 'edit')->where(['id' => '[0-9]+'])->name('admin.entries.edit');
Route::post('/entries/bulk', null)->controller(EntryActionsController::class, 'bulk')->name('admin.entries.bulk');
Route::post('/entries/{id}', null)->controller(EntryController::class, 'update')->where(['id' => '[0-9]+'])->name('admin.entries.update');
Route::post('/entries/{id}/translate', null)->controller(EntryController::class, 'translate')->where(['id' => '[0-9]+'])->name('admin.entries.translate');
Route::post('/entries/{id}/preview-rotate', null)->controller(EntryController::class, 'rotatePreview')->where(['id' => '[0-9]+'])->name('admin.entries.preview-rotate');
Route::post('/entries/{id}/autosave', null)->controller(EntryController::class, 'autosave')->where(['id' => '[0-9]+'])->name('admin.entries.autosave');
Route::get('/entries/{id}/revisions/{revisionId}/preview', null)->controller(RevisionController::class, 'revisionPreview')->where(['id' => '[0-9]+', 'revisionId' => '[0-9]+'])->name('admin.entries.revision.preview');
Route::get('/entries/{id}/revisions/{revisionId}/diff', null)->controller(RevisionController::class, 'revisionDiff')->where(['id' => '[0-9]+', 'revisionId' => '[0-9]+'])->name('admin.entries.revision.diff');
Route::post('/entries/{id}/revisions/{revisionId}/restore', null)->controller(RevisionController::class, 'restoreRevision')->where(['id' => '[0-9]+', 'revisionId' => '[0-9]+'])->name('admin.entries.revision.restore');
Route::post('/entries/{id}/delete', null)->controller(EntryActionsController::class, 'destroy')->where(['id' => '[0-9]+'])->name('admin.entries.delete');
Route::get('/entries/{id}/markdown', null)->controller(EntryActionsController::class, 'exportMarkdown')->where(['id' => '[0-9]+'])->name('admin.entries.markdown');

Route::post('/entries/{id}/restore', null)->controller(EntryActionsController::class, 'restorePost')->where(['id' => '[0-9]+'])->name('admin.entries.restore');

// Универсальная админка для типов из конфига и плагинов.
Route::get('/type/{type}', null)->controller(TypeRecordsController::class, 'index')->where(['type' => '[a-z0-9._-]+'])->name('admin.type.index');
Route::get('/type/{type}/create', null)->controller(TypeRecordsController::class, 'create')->where(['type' => '[a-z0-9._-]+'])->name('admin.type.create');
Route::post('/type/{type}', null)->controller(TypeRecordsController::class, 'store')->where(['type' => '[a-z0-9._-]+'])->name('admin.type.store');
Route::get('/type/{type}/{id}/edit', null)->controller(TypeRecordsController::class, 'edit')->where(['type' => '[a-z0-9._-]+', 'id' => '[0-9]+'])->name('admin.type.edit');
Route::post('/type/{type}/{id}', null)->controller(TypeRecordsController::class, 'update')->where(['type' => '[a-z0-9._-]+', 'id' => '[0-9]+'])->name('admin.type.update');
Route::post('/type/{type}/{id}/autosave', null)->controller(TypeRecordsController::class, 'autosave')->where(['type' => '[a-z0-9._-]+', 'id' => '[0-9]+'])->name('admin.type.autosave');
Route::post('/type/{type}/{id}/approve', null)->controller(TypeActionsController::class, 'approve')->where(['type' => '[a-z0-9._-]+', 'id' => '[0-9]+'])->name('admin.type.approve');
Route::post('/type/{type}/{id}/reject', null)->controller(TypeActionsController::class, 'reject')->where(['type' => '[a-z0-9._-]+', 'id' => '[0-9]+'])->name('admin.type.reject');
Route::get('/type/{type}/{id}/revisions/{revisionId}/preview', null)->controller(RevisionController::class, 'typeRevisionPreview')->where(['type' => '[a-z0-9._-]+', 'id' => '[0-9]+', 'revisionId' => '[0-9]+'])->name('admin.type.revision.preview');
Route::get('/type/{type}/{id}/revisions/{revisionId}/diff', null)->controller(RevisionController::class, 'typeRevisionDiff')->where(['type' => '[a-z0-9._-]+', 'id' => '[0-9]+', 'revisionId' => '[0-9]+'])->name('admin.type.revision.diff');
Route::post('/type/{type}/{id}/revisions/{revisionId}/restore', null)->controller(RevisionController::class, 'typeRestoreRevision')->where(['type' => '[a-z0-9._-]+', 'id' => '[0-9]+', 'revisionId' => '[0-9]+'])->name('admin.type.revision.restore');
Route::post('/type/{type}/{id}/delete', null)->controller(TypeActionsController::class, 'destroy')->where(['type' => '[a-z0-9._-]+', 'id' => '[0-9]+'])->name('admin.type.delete');
Route::post('/type/{type}/{id}/restore', null)->controller(TypeActionsController::class, 'restore')->where(['type' => '[a-z0-9._-]+', 'id' => '[0-9]+'])->name('admin.type.restore');
Route::get('/plugins', null)->controller(PluginListController::class, 'plugins')->name('admin.plugins.index');
Route::post('/plugins/activate', null)->controller(PluginListController::class, 'activatePlugin')->name('admin.plugins.activate');
Route::post('/plugins/deactivate', null)->controller(PluginListController::class, 'deactivatePlugin')->name('admin.plugins.deactivate');
Route::post('/plugins/install', null)->controller(PluginListController::class, 'installPlugin')->name('admin.plugins.install');
Route::post('/plugins/delete', null)->controller(PluginListController::class, 'deletePlugin')->name('admin.plugins.delete');
// Настройки плагина: общая страница для любого плагина с секцией settings.
Route::get('/plugins/{slug}', null)->controller(PluginAdminController::class, 'show')->where(['slug' => '[a-z0-9._-]+'])->name('admin.plugins.show');
Route::post('/plugins/{slug}', null)->controller(PluginAdminController::class, 'save')->where(['slug' => '[a-z0-9._-]+'])->name('admin.plugins.save');

Route::get('/comments', null)->controller(CommentController::class, 'comments')->name('admin.comments.index');
Route::get('/comments/deleted', null)->controller(CommentController::class, 'commentsDeleted')->name('admin.comments.deleted');
Route::post('/comments/restore', null)->controller(CommentController::class, 'commentRestore')->name('admin.comments.restore');
Route::post('/comments/status', null)->controller(CommentController::class, 'commentStatus')->name('admin.comments.status');
Route::post('/comments/update', null)->controller(CommentController::class, 'commentUpdate')->name('admin.comments.update');
Route::post('/comments/delete', null)->controller(CommentController::class, 'commentDelete')->name('admin.comments.delete');

Route::get('/webmentions', null)->controller(WebmentionAdminController::class, 'index')->name('admin.webmentions.index');
Route::post('/webmentions/status', null)->controller(WebmentionAdminController::class, 'status')->name('admin.webmentions.status');
Route::post('/webmentions/delete', null)->controller(WebmentionAdminController::class, 'delete')->name('admin.webmentions.delete');

Route::get('/messages', null)->controller(MessageController::class, 'index')->name('admin.messages.index');
Route::post('/messages/read', null)->controller(MessageController::class, 'read')->name('admin.messages.read');
Route::post('/messages/read-all', null)->controller(MessageController::class, 'readAll')->name('admin.messages.read-all');
Route::post('/messages/delete', null)->controller(MessageController::class, 'delete')->name('admin.messages.delete');

Route::get('/media', null)->controller(MediaController::class, 'media')->name('admin.media.index');
Route::get('/media/picker', null)->controller(MediaController::class, 'mediaPicker')->name('admin.media.picker');
Route::post('/media/upload', null)->controller(MediaController::class, 'uploadMedia')->name('admin.media.upload');
Route::post('/media/delete', null)->controller(MediaActionsController::class, 'deleteMedia')->name('admin.media.delete');
Route::post('/media/bulk-delete', null)->controller(MediaActionsController::class, 'bulkDeleteMedia')->name('admin.media.bulk-delete');
Route::post('/media/alt', null)->controller(MediaActionsController::class, 'updateMediaAlt')->name('admin.media.alt');
Route::post('/media/cover', null)->controller(MediaActionsController::class, 'setMediaCover')->name('admin.media.cover');

Route::get('/import', null)->controller(ImportController::class, 'index')->name('admin.import.index');
Route::post('/import', null)->controller(ImportController::class, 'upload')->name('admin.import.upload');
Route::post('/import/export', null)->controller(ImportController::class, 'importExport')->name('admin.import.export');

Route::get('/settings', null)->controller(SettingsController::class, 'settingsPage')->name('admin.settings.index');
Route::post('/settings', null)->controller(SettingsController::class, 'saveSettings')->name('admin.settings.save');
Route::post('/settings/indexing', null)->controller(SeoIndexingController::class, 'indexingAction')->name('admin.settings.indexing');

Route::get('/menu', null)->controller(MenuController::class, 'menu')->name('admin.menu.index');
Route::post('/menu', null)->controller(MenuController::class, 'menuStore')->name('admin.menu.store');
Route::post('/menu/{id}/move', null)->controller(MenuController::class, 'menuMove')->where(['id' => '[0-9]+'])->name('admin.menu.move');
Route::post('/menu/{id}/delete', null)->controller(MenuController::class, 'menuDelete')->where(['id' => '[0-9]+'])->name('admin.menu.delete');
Route::post('/menu/{id}', null)->controller(MenuController::class, 'menuUpdate')->where(['id' => '[0-9]+'])->name('admin.menu.update');

Route::get('/categories', null)->controller(CategoryController::class, 'categories')->name('admin.categories.index');
Route::get('/categories/create', null)->controller(CategoryController::class, 'categoryCreate')->name('admin.categories.create');
Route::post('/categories', null)->controller(CategoryController::class, 'categoryStore')->name('admin.categories.store');
Route::get('/categories/{id}/edit', null)->controller(CategoryController::class, 'categoryEdit')->where(['id' => '[0-9]+'])->name('admin.categories.edit');
Route::post('/categories/{id}', null)->controller(CategoryController::class, 'categoryUpdate')->where(['id' => '[0-9]+'])->name('admin.categories.update');
Route::post('/categories/{id}/translate', null)->controller(CategoryController::class, 'categoryTranslate')->where(['id' => '[0-9]+'])->name('admin.categories.translate');
Route::post('/categories/{id}/delete', null)->controller(CategoryController::class, 'categoryDelete')->where(['id' => '[0-9]+'])->name('admin.categories.delete');

Route::get('/coauthors/suggest', null)->controller(UserController::class, 'coauthorsSuggest')->name('admin.coauthors.suggest');

Route::get('/tags', null)->controller(TagController::class, 'tags')->name('admin.tags.index');
Route::get('/tags/suggest', null)->controller(TagController::class, 'tagsSuggest')->name('admin.tags.suggest');
Route::get('/tags/create', null)->controller(TagController::class, 'tagCreate')->name('admin.tags.create');
Route::post('/tags', null)->controller(TagController::class, 'tagStore')->name('admin.tags.store');
Route::get('/tags/{id}/edit', null)->controller(TagController::class, 'tagEdit')->where(['id' => '[0-9]+'])->name('admin.tags.edit');
Route::post('/tags/{id}', null)->controller(TagController::class, 'tagUpdate')->where(['id' => '[0-9]+'])->name('admin.tags.update');
Route::post('/tags/{id}/translate', null)->controller(TagController::class, 'tagTranslate')->where(['id' => '[0-9]+'])->name('admin.tags.translate');
Route::post('/tags/{id}/delete', null)->controller(TagController::class, 'tagDelete')->where(['id' => '[0-9]+'])->name('admin.tags.delete');

Route::get('/audit', null)->controller(SystemController::class, 'audit')->name('admin.audit');
Route::get('/theme-preview/{slug}', null)->controller(SystemController::class, 'themePreview')->where(['slug' => '[a-z0-9._-]+'])->name('admin.theme.preview');
Route::get('/themes', null)->controller(ThemeController::class, 'themes')->name('admin.themes.index');
Route::post('/themes/activate', null)->controller(ThemeController::class, 'activate')->name('admin.themes.activate');
Route::post('/themes/design', null)->controller(ThemeController::class, 'saveDesign')->name('admin.themes.design');
Route::post('/themes/design/reset', null)->controller(ThemeController::class, 'resetDesign')->name('admin.themes.design.reset');
Route::post('/themes/install', null)->controller(ThemeController::class, 'install')->name('admin.themes.install');
Route::post('/themes/delete', null)->controller(ThemeController::class, 'delete')->name('admin.themes.delete');
Route::get('/questions', null)->controller(QuestionController::class, 'index')->name('admin.questions.index');
Route::post('/questions/{id}/approve', null)->controller(QuestionController::class, 'approve')->where(['id' => '[0-9]+'])->name('admin.questions.approve');
Route::post('/questions/{id}/reject', null)->controller(QuestionController::class, 'reject')->where(['id' => '[0-9]+'])->name('admin.questions.reject');
Route::post('/questions/{id}/delete', null)->controller(QuestionController::class, 'destroy')->where(['id' => '[0-9]+'])->name('admin.questions.delete');
Route::post('/questions/{id}/restore', null)->controller(QuestionController::class, 'restore')->where(['id' => '[0-9]+'])->name('admin.questions.restore');
Route::post('/questions/{id}/purge', null)->controller(QuestionController::class, 'purge')->where(['id' => '[0-9]+'])->name('admin.questions.purge');

Route::get('/payments', null)->controller(PaymentController::class, 'index')->name('admin.payments.index');
Route::get('/payments/{id}', null)->controller(PaymentController::class, 'show')->where(['id' => '[0-9]+'])->name('admin.payments.show');

Route::get('/pages', null)->controller(PageController::class, 'pagesList')->name('admin.pages.index');
Route::get('/pages/create', null)->controller(PageController::class, 'pageCreate')->name('admin.pages.create');
Route::post('/pages', null)->controller(PageController::class, 'pageStore')->name('admin.pages.store');
Route::get('/pages/{id}/edit', null)->controller(PageController::class, 'pageEdit')->where(['id' => '[0-9]+'])->name('admin.pages.edit');
Route::post('/pages/{id}', null)->controller(PageController::class, 'pageUpdate')->where(['id' => '[0-9]+'])->name('admin.pages.update');
Route::post('/pages/{id}/translate', null)->controller(PageController::class, 'pageTranslate')->where(['id' => '[0-9]+'])->name('admin.pages.translate');
Route::post('/pages/{id}/delete', null)->controller(PageController::class, 'pageDestroy')->where(['id' => '[0-9]+'])->name('admin.pages.delete');
Route::post('/pages/{id}/restore', null)->controller(PageController::class, 'pageRestore')->where(['id' => '[0-9]+'])->name('admin.pages.restore');
Route::get('/content', null)->controller(SystemController::class, 'content')->name('admin.content');
Route::get('/status', null)->controller(SystemController::class, 'status')->name('admin.status.index');
Route::post('/status/backup', null)->controller(BackupController::class, 'backupNow')->name('admin.status.backup');
Route::post('/status/backup/s3', null)->controller(BackupController::class, 'sendBackupS3')->name('admin.status.backup.s3');
Route::post('/status/cache', null)->controller(SystemController::class, 'clearCache')->name('admin.status.cache');
Route::get('/status/schema', null)->controller(SystemController::class, 'schema')->name('admin.status.schema');
Route::post('/status/schema/migrate', null)->controller(SystemController::class, 'migrateSchema')->name('admin.status.schema.migrate');
Route::post('/status/update', null)->controller(SystemController::class, 'updatePackage')->name('admin.status.update');
Route::post('/status/cron', null)->controller(SystemController::class, 'cronTest')->name('admin.status.cron');

Route::get('/status/backup/{file}', null)->controller(BackupController::class, 'downloadBackup')->where(['file' => '[A-Za-z0-9._-]+'])->name('admin.status.backup.download');
Route::post('/status/restore', null)->controller(BackupController::class, 'restoreBackup')->name('admin.status.restore');
Route::get('/status/export', null)->controller(BackupController::class, 'exportContent')->name('admin.status.export');
Route::post('/settings/mail-test', null)->controller(SettingsController::class, 'mailTest')->name('admin.settings.mail-test');

Route::get('/users', null)->controller(UserController::class, 'users')->name('admin.users.index');
Route::get('/users/profile-fields', null)->controller(ProfileFieldController::class, 'profileFields')->name('admin.users.profile-fields.index');
Route::post('/users/profile-fields', null)->controller(ProfileFieldController::class, 'profileFieldSave')->name('admin.users.profile-fields.save');
Route::post('/users/profile-fields/delete', null)->controller(ProfileFieldController::class, 'profileFieldDelete')->name('admin.users.profile-fields.delete');
Route::post('/users/role-caps', null)->controller(RoleController::class, 'saveRoleCaps')->name('admin.users.role-caps.save');
Route::post('/users/roles', null)->controller(RoleController::class, 'saveCustomRole')->name('admin.users.roles.save');
Route::post('/users/roles/delete', null)->controller(RoleController::class, 'deleteCustomRole')->name('admin.users.roles.delete');
Route::post('/users/{id}/role', null)->controller(UserController::class, 'userRole')->where(['id' => '[0-9]+'])->name('admin.users.role');
Route::get('/users/{id}/edit', null)->controller(UserController::class, 'userEdit')->where(['id' => '[0-9]+'])->name('admin.users.edit');
Route::post('/users/{id}', null)->controller(UserController::class, 'userUpdate')->where(['id' => '[0-9]+'])->name('admin.users.update');
Route::post('/users/{id}/ban', null)->controller(UserController::class, 'userBan')->where(['id' => '[0-9]+'])->name('admin.users.ban');
Route::post('/users/{id}/unban', null)->controller(UserController::class, 'userUnban')->where(['id' => '[0-9]+'])->name('admin.users.unban');
Route::post('/users/{id}/delete', null)->controller(UserController::class, 'userDelete')->where(['id' => '[0-9]+'])->name('admin.users.delete');

Route::endGroup();

// Маршруты активных плагинов (префикс /plugin/{slug}).
require __DIR__ . '/plugins.php';

// Read-only API (публичные данные, без сессии и записи).
Route::get('/api/posts', null)->controller(ApiController::class, 'posts')->name('api.posts');
Route::get('/api/entries', null)->controller(ApiController::class, 'posts')->name('api.entries');
Route::get('/api/post/{slug}', null)->controller(ApiController::class, 'post')->name('api.post');
Route::get('/api/entry/{slug}', null)->controller(ApiController::class, 'post')->name('api.entry');
Route::get('/api/taxonomies', null)->controller(ApiController::class, 'taxonomies')->name('api.taxonomies');

// Публичные адреса для языков с префиксом (/en, /en/search, /en/{slug}).
// Язык по умолчанию при default_locale_prefix=false живёт без префикса.
foreach (\App\Services\I18n\ContentLocale::prefixedLocales() as $contentLocale) {
    $contentPrefix = $contentLocale . '.';
    Route::toGroup()->prefix('/' . $contentLocale);

    Route::get('/', null)->controller(HomeController::class, 'index')->name($contentPrefix . 'homepage');
    Route::get('/search', null)->controller(ListingController::class, 'search')->name($contentPrefix . 'search');
    Route::get('/archive', null)->controller(ListingController::class, 'archive')->name($contentPrefix . 'archive');
    Route::get('/archive/{year}/{month?}', null)->controller(ListingController::class, 'archive')->where(['year' => '[0-9]{4}', 'month' => '[0-9]{1,2}'])->name($contentPrefix . 'archive.show');
    Route::get('/categories', null)->controller(ListingController::class, 'categories')->name($contentPrefix . 'categories');
    Route::get('/contact', null)->controller(ContactController::class, 'show')->name($contentPrefix . 'contact');
    Route::post('/contact', null)->controller(ContactController::class, 'submit')->name($contentPrefix . 'contact.submit');
    Route::get('/subscribe', null)->controller(SubscribeController::class, 'show')->name($contentPrefix . 'subscribe');
    Route::get('/questions', null)->controller(QuestionsController::class, 'index')->name($contentPrefix . 'questions.index');
    Route::get('/questions/ask', null)->controller(QuestionsController::class, 'askForm')->name($contentPrefix . 'questions.ask');
    Route::post('/questions/ask', null)->controller(QuestionsController::class, 'ask')->name($contentPrefix . 'questions.ask.submit');
    Route::get('/questions/{slug}', null)->controller(QuestionsController::class, 'show')->name($contentPrefix . 'questions.show');
    Route::get('/feed', null)->controller(SeoController::class, 'feed')->name($contentPrefix . 'feed');
    Route::get('/feed.json', null)->controller(SeoController::class, 'feedJson')->name($contentPrefix . 'feed.json');
    Route::get('/category/{slug}/feed', null)->controller(SeoController::class, 'categoryFeed')->name($contentPrefix . 'category.feed');
    Route::get('/category/{slug}', null)->controller(ListingController::class, 'category')->name($contentPrefix . 'category.show');
    Route::get('/author/{username}', null)->controller(ListingController::class, 'author')->name($contentPrefix . 'author.show');
    Route::post('/author/{username}/subscribe', null)->controller(ListingController::class, 'toggleAuthorSubscription')->name($contentPrefix . 'author.subscribe');
    Route::get('/@{username}', null)->controller(ListingController::class, 'author')->name($contentPrefix . 'author.at');
    Route::get('/tag/{slug}', null)->controller(ListingController::class, 'tag')->name($contentPrefix . 'tag.show');

    Route::get('/{slug}', null)->controller(PublicPostController::class, 'post')->name($contentPrefix . 'post');
    Route::post('/{slug}/unlock', null)->controller(PublicPostController::class, 'unlock')->name($contentPrefix . 'post.unlock');
    Route::post('/{slug}/lock', null)->controller(PublicPostController::class, 'lock')->name($contentPrefix . 'post.lock');

    Route::endGroup();
}

// Отдельный пост — корневой путь /{slug}. Должен быть последним,
// чтобы фиксированные маршруты обрабатывались с приоритетом.
Route::get('/{slug}', null)->controller(PublicPostController::class, 'post')->name('post');
Route::post('/{slug}/unlock', null)->controller(PublicPostController::class, 'unlock')->name('post.unlock');
Route::post('/{slug}/lock', null)->controller(PublicPostController::class, 'lock')->name('post.lock');

// Несовпавшие адреса: статика плагинов с любой вложенностью или 404.
Route::fallback()->controller(PluginAssetController::class, 'fallback');
