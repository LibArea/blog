<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Services\Security\Audit;
use App\Services\Pagination\Paginator;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;

/**
 * Сообщения с формы обратной связи (админка).
 *
 * Список, отметка «прочитано», удаление. Писем не отправляем: ответ
 * админ пишет вручную на указанный адрес.
 */
final class MessageController extends Controller
{
    use AdminHelpers;

    private const PER_PAGE = 30;

    public function index(): string
    {
        $page = $this->pageNumber();
        $total = $this->container->contactMessage()->countAll();

        return $this->adminRender('admin/messages/index', [
            'title' => $this->t('admin.messages_title'),
            'active' => 'messages',
            'rows' => $this->container->contactMessage()->latest(self::PER_PAGE, ($page - 1) * self::PER_PAGE),
            'total' => $total,
            'unread' => $this->container->contactMessage()->countUnread(),
            'page' => $page,
            'last_page' => Paginator::lastPageFor($total, self::PER_PAGE),
        ]);
    }

    public function read(): void
    {

        $id = $this->request()->post('id')->asPositiveInt();
        $message = $id > 0 ? $this->container->contactMessage()->find($id) : null;

        if ($message === null) {
            throw new Http404NotFoundException();
        }

        $this->container->contactMessage()->markRead($id);
        $this->container->auditService()->log('contact.read', 'contact_message', $id);

        $this->container->appRedirect()->to(route('admin.messages.index'));
    }

    public function readAll(): void
    {

        $count = $this->container->contactMessage()->markAllRead();
        $this->container->auditService()->log('contact.read_all', 'contact_message', null, ['count' => $count]);

        $this->container->appSession()->setFlash('admin', $this->t('admin.messages_all_read', ['count' => $count]));
        $this->container->appRedirect()->to(route('admin.messages.index'));
    }

    public function delete(): void
    {

        $id = $this->request()->post('id')->asPositiveInt();
        $message = $id > 0 ? $this->container->contactMessage()->find($id) : null;

        if ($message === null) {
            throw new Http404NotFoundException();
        }

        $this->container->contactMessage()->delete($id);
        $this->container->auditService()->log('contact.delete', 'contact_message', $id);

        $this->container->appRedirect()->to(route('admin.messages.index'));
    }
}
