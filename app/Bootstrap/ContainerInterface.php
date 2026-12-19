<?php

declare(strict_types=1);

namespace App\Bootstrap;

use App\Bootstrap\Services\RequestIdInterface;
use App\Services\Hooks\HookManager;
use App\Services\Plugins\PluginManager;
use App\Services\Settings\TypedSettings;
use App\Services\Themes\ThemeManager;
use App\Services\Themes\ViewFinder;
use Hleb\Constructor\Attributes\Dependency;
use Hleb\Constructor\Containers\CoreContainerInterface;

#[Dependency]
interface ContainerInterface extends CoreContainerInterface
{
    /**
     * An example of a method for a container that returns a request ID.
     *
     * Пример метода для контейнера, который возвращает идентификатор запроса.
     */
    public function requestId(): RequestIdInterface;

    /** Сервис управления темами. */
    public function themes(): ThemeManager;

    /** Рендер шаблонов тем через Twig. */
    public function viewFinder(): ViewFinder;

    /** Менеджер хуков (Hook API). */
    public function hooks(): HookManager;

    /** Менеджер плагинов. */
    public function plugins(): PluginManager;

    /** Типизированные настройки сайта. */
    public function typedSettings(): TypedSettings;

    // ... //
}
