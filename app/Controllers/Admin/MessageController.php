<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Models\ContactMessage;
use App\Services\Security\Audit;
use App\Services\Pagination\Paginator;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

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
        $page = max(1, $this->request()->get('page')?->asPositiveInt() ?? 1);
        $total = ContactMessage::countAll();

        return $this->adminRender('admin/messages/index', [
            'title' => $this->t('admin.messages_title'),
            'active' => 'messages',
            'rows' => ContactMessage::latest(self::PER_PAGE, ($page - 1) * self::PER_PAGE),
            'total' => $total,
            'unread' => ContactMessage::countUnread(),
            'page' => $page,
            'last_page' => Paginator::lastPageFor($total, self::PER_PAGE),
        ]);
    }

    public function read(): void
    {
        if (!$this->validCsrf('/admin/messages')) {
            return;
        }

        $id = $this->request()->post('id')->asPositiveInt();
        $message = $id > 0 ? ContactMessage::find($id) : null;

        if ($message === null) {
            throw new Http404NotFoundException();
        }

        ContactMessage::markRead($id);
        Audit::log('contact.read', 'contact_message', $id);

        Redirect::to('/admin/messages');
    }

    public function readAll(): void
    {
        if (!$this->validCsrf('/admin/messages')) {
            return;
        }

        $count = ContactMessage::markAllRead();
        Audit::log('contact.read_all', 'contact_message', null, ['count' => $count]);

        Session::setFlash('admin', $this->t('admin.messages_all_read', ['count' => $count]));
        Redirect::to('/admin/messages');
    }

    public function delete(): void
    {
        if (!$this->validCsrf('/admin/messages')) {
            return;
        }

        $id = $this->request()->post('id')->asPositiveInt();
        $message = $id > 0 ? ContactMessage::find($id) : null;

        if ($message === null) {
            throw new Http404NotFoundException();
        }

        ContactMessage::delete($id);
        Audit::log('contact.delete', 'contact_message', $id);

        Redirect::to('/admin/messages');
    }
}
