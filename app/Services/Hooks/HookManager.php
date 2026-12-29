<?php

declare(strict_types=1);

namespace App\Services\Hooks;

/**
 * Менеджер хуков (Hook API) по принципу WordPress.
 *
 * Поддерживает два типа хуков:
 *   - action  — действие в определённой точке (do_action), без возврата
 *   - filter  — фильтрация значения (apply_filters), с возвратом модифицированного значения
 *
 * Обработчики — callable; могут быть обёрнуты в callable-объекты из плагинов.
 */
final class HookManager
{
    /** Канонические имена хуков; старые post.* и admin.post_edit.* работают как алиасы. */
    private const ALIASES = [
        'admin.post_edit.' => 'admin.entry_edit.',
        'author.posts' => 'author.entries',
        'post.' => 'entry.',
    ];

    public static function canonicalName(string $hook): string
    {
        foreach (self::ALIASES as $legacy => $canonical) {
            if ($hook === $legacy) {
                return $canonical;
            }
            if (str_starts_with($hook, $legacy) && str_ends_with($legacy, '.')) {
                return $canonical . substr($hook, strlen($legacy));
            }
        }

        return $hook;
    }
    /** @var array<string, array<int, array{priority:int, callback:callable}>> Действия. */
    private array $actions = [];

    /** @var array<string, array<int, array{priority:int, callback:callable}>> Фильтры. */
    private array $filters = [];

    /**
     * Зарегистрировать обработчик действия.
     */
    public function addAction(string $hook, callable $callback, int $priority = 10): void
    {
        $hook = self::canonicalName($hook);
        $this->actions[$hook][] = ['priority' => $priority, 'callback' => $callback];
    }

    /**
     * Зарегистрировать обработчик фильтра.
     */
    public function addFilter(string $hook, callable $callback, int $priority = 10): void
    {
        $hook = self::canonicalName($hook);
        $this->filters[$hook][] = ['priority' => $priority, 'callback' => $callback];
    }

    /**
     * Выполнить действие: вызвать все обработчики, вернуть null.
     *
     * @param mixed ...$args аргументы, передаваемые каждому обработчику
     */
    public function doAction(string $hook, mixed ...$args): void
    {
        $this->run($this->actions, self::canonicalName($hook), $args);
    }

    /**
     * Применить фильтры: последовательно изменить переданное значение.
     */
    public function applyFilters(string $hook, mixed $value, mixed ...$args): mixed
    {
        $hook = self::canonicalName($hook);
        $list = $this->sorted($this->filters, $hook);
        foreach ($list as $handler) {
            try {
                $value = ($handler['callback'])($value, ...$args);
            } catch (\Throwable $e) {
                // Плагин упал — оставляем прежнее значение и пишем в лог.
                $this->failure($hook, $e);
            }
        }

        return $value;
    }

    /** Зарегистрирован ли хотя бы один обработчик на хук. */
    public function hasAction(string $hook): bool
    {
        return !empty($this->actions[self::canonicalName($hook)]);
    }

    public function hasFilter(string $hook): bool
    {
        return !empty($this->filters[self::canonicalName($hook)]);
    }

    /**
     * Имена зарегистрированных фильтров.
     *
     * Нужны шорткодам: расширять текст только для известных имён, чтобы
     * квадратные скобки в коде статьи не превращались в пустоту.
     *
     * @return array<int, string>
     */
    public function filterNames(): array
    {
        return array_keys($this->filters);
    }

    /** Удалить все обработчики хука (или один). Для очистки при деактивации. */
    public function removeAll(string $hook, ?callable $callback = null): void
    {
        $hook = self::canonicalName($hook);
        foreach (['actions', 'filters'] as $type) {
            if (!isset($this->{$type}[$hook])) {
                continue;
            }
            if ($callback === null) {
                unset($this->{$type}[$hook]);
                continue;
            }
            $this->{$type}[$hook] = array_values(array_filter(
                $this->{$type}[$hook],
                static fn (array $h) => $h['callback'] !== $callback
            ));
        }
    }

    /**
     * Выполнить отсортированные обработчики.
     *
     * @param array<string, array<int, array{priority:int, callback:callable}>> $store
     * @param array<int|string, mixed> $args
     */
    private function run(array &$store, string $hook, array $args): void
    {
        foreach ($this->sorted($store, $hook) as $handler) {
            try {
                ($handler['callback'])(...$args);
            } catch (\Throwable $e) {
                $this->failure($hook, $e);
            }
        }
    }

    /** Сбой обработчика: в лог, дальше страница работает без него. */
    private function failure(string $hook, \Throwable $e): void
    {
        $dir = dirname(__DIR__, 3) . '/storage/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        @file_put_contents(
            $dir . '/plugins.log',
            sprintf("[%s] хук %s: %s в %s:%d\n", date('Y-m-d H:i:s'), $hook, $e->getMessage(), $e->getFile(), $e->getLine()),
            FILE_APPEND | LOCK_EX
        );
    }

    /**
     * Обработчики хука, отсортированные по приоритету (стабильно).
     *
     * @param array<string, array<int, array{priority:int, callback:callable}>> $store
     * @return array<int, array{priority:int, callback:callable}>
     */
    private function sorted(array $store, string $hook): array
    {
        $list = $store[$hook] ?? [];
        if (count($list) < 2) {
            return array_values($list);
        }
        usort($list, static fn (array $a, array $b) => $a['priority'] <=> $b['priority']);

        return $list;
    }
}
