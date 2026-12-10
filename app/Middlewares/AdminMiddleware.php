<?php

declare(strict_types=1);

namespace App\Middlewares;

use App\Services\Auth\AuthService;
use App\Services\Security\Gate;
use Hleb\Base\Middleware;
use Hleb\Http403ForbiddenException;
use Hleb\Static\Redirect;

/**
 * Доступ в админ-панель.
 *
 * Администратор видит все разделы. Остальные роли допускаются только к
 * разделам, для которых у них есть соответствующая capability (см.
 * config/capabilities.php): модератор — комментарии, редактор — контент.
 * Неизвестный путь или роль без права — редирект на доступный раздел
 * либо 403 при прямом заходе.
 *
 * Важно: HLEB2 выводит возвращаемое значение метода-middleware как контент.
 * Поэтому при успехе метод НЕ должен ничего возвращать (иначе в ответ
 * попадёт строка "1"). Прерывание доступа — redirect + return false.
 */
final class AdminMiddleware extends Middleware
{
    /**
     * Сопоставление префикса пути админ-панели и capabilities, которой
     * он требует. Более общие пути стоят раньше: проверяется по префиксу.
     *
     * Ключ — префикс пути (без /admin). Порядок важен: `/posts` проверится
     * раньше `/posts/revisions`.
     *
     * @var array<string, string>
     */
    private const PATH_CAPABILITIES = [
        '/comments' => 'comment.moderate',
        '/posts' => 'post.edit',
        '/media' => 'media.manage',
        '/categories' => 'taxonomy.manage',
        '/tags' => 'taxonomy.manage',
        '/pages' => 'page.manage',
        '/menu' => 'menu.manage',
        '/plugins' => 'plugin.manage',
        '/themes' => 'theme.manage',
        '/webmentions' => 'webmention.moderate',
        '/messages' => 'message.manage',
        '/users' => 'user.manage',
        '/settings' => 'settings.manage',
        '/audit' => 'audit.view',
        '/import' => 'import.run',
        '/content' => 'settings.manage',
        '/status' => 'system.manage',
        '/' => 'settings.manage',
    ];

    /** Раздел, куда ведёт редирект при отсутствии доступа к запрошенному пути. */
    private const FALLBACK_PATH = '/admin/comments';

    public function index(): mixed
    {
        $auth = new AuthService();

        if (!$auth->check()) {
            Redirect::to('/login');

            return false;
        }

        $id = $auth->id();
        if ($id === null) {
            Redirect::to('/login');

            return false;
        }

        $path = rtrim((string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/'), '/');
        $adminPath = str_starts_with($path, '/admin') ? substr($path, 6) : '/';
        if ($adminPath === '') {
            $adminPath = '/';
        }

        // Корень админки и всё, что не попало в карту, требует прав настроек.
        if (!$this->pathAllowed($adminPath, $id)) {
            // Прямой заход в чужой раздел — 403. Для всех остальных — редирект
            // на доступный, чтобы не раскрывать существование раздела.
            if ($this->isDirectHit($adminPath)) {
                throw new Http403ForbiddenException('Доступ запрещён');
            }

            Redirect::to(self::FALLBACK_PATH);

            return false;
        }

        return null;
    }

    /** Путь подходит, если у пользователя есть capability для любого его префикса. */
    private function pathAllowed(string $adminPath, int $userId): bool
    {
        foreach (self::PATH_CAPABILITIES as $prefix => $cap) {
            if ($adminPath === $prefix || str_starts_with($adminPath, $prefix . '/')) {
                return Gate::allows($userId, $cap);
            }
        }

        // Неизвестный путь: считаем требующим прав настроек (безопасный дефолт).
        return Gate::allows($userId, 'settings.manage');
    }

    /** Прямой заход в раздел (не редирект с корня). */
    private function isDirectHit(string $adminPath): bool
    {
        foreach (self::PATH_CAPABILITIES as $prefix => $cap) {
            if ($adminPath === $prefix || str_starts_with($adminPath, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }
}