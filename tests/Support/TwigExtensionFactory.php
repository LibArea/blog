<?php

declare(strict_types=1);

use App\Models\Comment;
use App\Models\ContactMessage;
use App\Models\EntryAdminQuery;
use App\Models\EntryAuthor;
use App\Models\EntryMeta;
use App\Models\EntryQuery;
use App\Models\HlebConfigAdapter;
use App\Models\MenuItem;
use App\Models\Notification;
use App\Models\SectionModerator;
use App\Models\Taxonomy;
use App\Models\User;
use App\Models\UserQuery;
use App\Models\Webmention;
use App\Repositories\DbSettingsRepository;
use App\Services\Admin\LegalPages;
use App\Services\Auth\AuthService;
use App\Services\Hooks\HookManager;
use App\Services\Plugins\PluginManager;
use App\Services\Security\ContentPolicy;
use App\Services\Security\Gate;
use App\Services\Security\SectionModerators;
use App\Services\Settings\SettingsSchema;
use App\Services\Settings\TypedSettings;
use App\Services\Themes\MyBlogTwigExtension;
use App\Services\Themes\ThemeManager;
use App\Services\Themes\ThemeVars;

require_once __DIR__ . '/FakeStatement.php';
require_once __DIR__ . '/MockDatabase.php';
require_once __DIR__ . '/SessionMock.php';

/**
 * Собирает Twig-расширение с тестовыми зависимостями для проверки компиляции шаблонов.
 */
final class TwigExtensionFactory
{
    public static function make(): MyBlogTwigExtension
    {
        $db = new MockDatabase();
        $session = new SessionMock();
        $hooks = new HookManager();
        $moderators = new SectionModerators(new SectionModerator($db));
        $gate = new Gate(new UserQuery($db), new User($db), $moderators);
        $contentPolicy = new ContentPolicy($gate, new Taxonomy($db), new EntryAuthor($db), $moderators);
        $settings = new TypedSettings(new DbSettingsRepository($db), new SettingsSchema());
        $auth = new AuthService($session, new UserQuery($db), new User($db), $hooks, $gate, $settings);
        $visibility = new \App\Services\Feed\FeedVisibility($auth, $hooks, $contentPolicy);

        return new MyBlogTwigExtension(
            $settings,
            $auth,
            new HlebConfigAdapter(),
            new ThemeManager($settings),
            new Taxonomy($db),
            new EntryQuery($db),
            new Comment($db),
            new PluginManager($hooks, $settings),
            new EntryMeta($db),
            new UserQuery($db),
            new MenuItem($db),
            $hooks,
            $session,
            new EntryAdminQuery($db),
            new Webmention($db),
            new ContactMessage($db),
            new Notification($db),
            new ThemeVars(new ThemeManager($settings), $settings),
            new LegalPages(new EntryQuery($db), $settings, new \App\Services\Security\Captcha($settings)),
            $contentPolicy,
            $visibility,
            new \App\Services\Consent\Consent(
                new LegalPages(new EntryQuery($db), $settings, new \App\Services\Security\Captcha($settings)),
                $settings,
                new \App\Services\Analytics\Analytics($settings),
            ),
            new \App\Services\Security\Captcha($settings),
        );
    }
}
