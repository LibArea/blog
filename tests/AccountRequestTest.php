<?php

declare(strict_types=1);

use App\Services\Auth\Requests\AccountRequest;
use App\Services\Auth\Requests\PasswordChangeRequest;
use PHPUnit\Framework\TestCase;

/**
 * Формы личного кабинета: профиль (ник, адрес, уведомления) и смена пароля.
 */
final class AccountRequestTest extends TestCase
{
    public function testProfileValidDataHasNoErrors(): void
    {
        $form = AccountRequest::fromArray([
            'username' => 'author',
            'email' => 'author@example.com',
        ]);

        $this->assertNull($form->firstError());
        $this->assertSame('author', $form->username());
        $this->assertSame('author@example.com', $form->email());
    }

    public function testProfileTrimsNameAndEmailButNotPassword(): void
    {
        $form = AccountRequest::fromArray([
            'username' => '  author ',
            'email' => ' author@example.com ',
            'current_password' => ' pass ',
        ]);

        $this->assertSame('author', $form->username());
        $this->assertSame('author@example.com', $form->email());
        $this->assertSame(' pass ', $form->currentPassword());
    }

    public function testShortUsernameIsReportedFirst(): void
    {
        $error = AccountRequest::fromArray(['username' => 'ab', 'email' => 'плохой'])->firstError();

        $this->assertSame('username', $error['field'] ?? null);
    }

    public function testInvalidEmailIsReported(): void
    {
        $error = AccountRequest::fromArray([
            'username' => 'author',
            'email' => 'плохой',
        ])->firstError();

        $this->assertSame('email', $error['field'] ?? null);
        $this->assertSame('Некорректный email.', $error['message'] ?? null);
    }

    public function testNotificationFlagsAcceptOnlyOne(): void
    {
        $on = AccountRequest::fromArray(['notify_replies' => '1', 'notify_activity' => '1']);
        $this->assertTrue($on->notifyReplies());
        $this->assertTrue($on->notifyActivity());

        $off = AccountRequest::fromArray(['notify_replies' => 'on', 'notify_activity' => '']);
        $this->assertFalse($off->notifyReplies());
        $this->assertFalse($off->notifyActivity());
    }

    public function testPasswordChangeValidDataHasNoErrors(): void
    {
        $form = PasswordChangeRequest::fromArray([
            'current_password' => 'old-pass',
            'password' => 'NewStrongPass123',
            'password_confirmation' => 'NewStrongPass123',
        ]);

        $this->assertSame('old-pass', $form->current());
        $this->assertNull($form->firstError('user@example.com', 'author'));
    }

    public function testWeakPasswordIsReportedBeforeMismatch(): void
    {
        $form = PasswordChangeRequest::fromArray([
            'password' => 'short',
            'password_confirmation' => 'other',
        ]);

        $error = $form->firstError('user@example.com', 'author');

        $this->assertSame('password', $error['field'] ?? null);
        $this->assertNotSame('', $error['message'] ?? '');
    }

    public function testMismatchIsReportedForValidPassword(): void
    {
        $form = PasswordChangeRequest::fromArray([
            'password' => 'NewStrongPass123',
            'password_confirmation' => 'NewStrongPass124',
        ]);

        $error = $form->firstError('user@example.com', 'author');

        $this->assertSame('password_confirmation', $error['field'] ?? null);
    }

    public function testPasswordMatchingEmailIsRejectedByPolicy(): void
    {
        $form = PasswordChangeRequest::fromArray([
            'password' => 'UserMail2026',
            'password_confirmation' => 'UserMail2026',
        ]);

        $this->assertNotNull($form->firstError('usermail2026@example.com', 'author'));
    }
}
