<?php

declare(strict_types=1);

use App\Models\Db;
use App\Repositories\SettingsLocator;
use App\Services\Content\EntryTypes;
use PHPUnit\Framework\TestCase;

/**
 * Возможности типа записи: значения из конфига и переопределение из админки.
 */
final class EntryTypeCapabilityTest extends TestCase
{
    protected function tearDown(): void
    {
        Db::setAdapter(null);
        SettingsLocator::reset();
        EntryTypes::forget();
    }

    public function testConfigDefaultsApplyWithoutSettings(): void
    {
        Db::setAdapter(new MockDatabase());
        SettingsLocator::reset();
        EntryTypes::forget();

        $this->assertTrue(EntryTypes::inFeed('post'));
        $this->assertTrue(EntryTypes::hasComments('post'));
        $this->assertTrue(EntryTypes::inFeed('question'));
        $this->assertTrue(EntryTypes::hasComments('question'));
        $this->assertFalse(EntryTypes::hasComments('page'));
        $this->assertTrue(EntryTypes::hasBestAnswer('question'));
        $this->assertFalse(EntryTypes::hasBestAnswer('post'));
        $this->assertTrue(EntryTypes::notifyFirstComment('question'));
        $this->assertFalse(EntryTypes::notifyFirstComment('post'));
        $this->assertSame('question_email', EntryTypes::authorEmailMeta('question'));
        $this->assertSame('questions.answers_title', EntryTypes::commentsTitleKey('question'));
        $this->assertSame('comment.title', EntryTypes::commentsTitleKey('post'));
        $this->assertSame('questions.answers_empty', EntryTypes::commentsEmptyKey('question'));
        $this->assertSame('comment.empty_min', EntryTypes::commentsEmptyKey('post'));
        $this->assertSame('questions.reply', EntryTypes::commentsReplyKey('question'));
        $this->assertSame('comment.reply', EntryTypes::commentsReplyKey('post'));
        $this->assertSame('questions.answer_submit', EntryTypes::commentsSubmitKey('question'));
        $this->assertSame('comment.leave', EntryTypes::commentsSubmitKey('post'));
        $this->assertSame('new', EntryTypes::commentsSort('question'));
        $this->assertSame('new', EntryTypes::commentsSort('post'));
        $this->assertSame('questions.answer_mail_subject', EntryTypes::notifyMailSubjectKey('question'));
        $this->assertSame('questions.answer_mail_intro', EntryTypes::notifyMailIntroKey('question'));
        $this->assertSame('questions.answer_mail_button', EntryTypes::notifyMailButtonKey('question'));
        $this->assertSame('comment.answer_mail_subject', EntryTypes::notifyMailSubjectKey('post'));
        $this->assertSame('comment.answer_mail_intro', EntryTypes::notifyMailIntroKey('post'));
        $this->assertSame('comment.answer_mail_button', EntryTypes::notifyMailButtonKey('post'));
    }

    public function testAdminOverrideChangesCapability(): void
    {
        Db::setAdapter(new MockDatabase([
            'SELECT `setting_key`' => [
                ['setting_key' => 'questions.public', 'setting_value' => '1'],
                ['setting_key' => 'types.question.public', 'setting_value' => '1'],
                ['setting_key' => 'types.question.feed', 'setting_value' => '0'],
                ['setting_key' => 'types.question.best_answer', 'setting_value' => '0'],
                ['setting_key' => 'types.post.comments', 'setting_value' => '0'],
            ],
        ]));
        SettingsLocator::reset();
        EntryTypes::forget();

        $this->assertFalse(EntryTypes::inFeed('question'));
        $this->assertNotContains('question', EntryTypes::feedTypes());
        $this->assertFalse(EntryTypes::hasComments('post'));
        $this->assertTrue(EntryTypes::hasComments('question'));
        $this->assertFalse(EntryTypes::hasBestAnswer('question'));
    }

    public function testPublicOverrideFromAdmin(): void
    {
        Db::setAdapter(new MockDatabase([
            'SELECT `setting_key`' => [
                ['setting_key' => 'types.question.public', 'setting_value' => '1'],
            ],
        ]));
        SettingsLocator::reset();
        EntryTypes::forget();

        $this->assertTrue(EntryTypes::isPublic('question'));
    }

    public function testAdminOverrideChangesCommentsSort(): void
    {
        Db::setAdapter(new MockDatabase([
            'SELECT `setting_key`' => [
                ['setting_key' => 'types.question.comments_sort', 'setting_value' => 'best'],
            ],
        ]));
        SettingsLocator::reset();
        EntryTypes::forget();

        $this->assertSame('best', EntryTypes::commentsSort('question'));
        $this->assertSame('new', EntryTypes::commentsSort('post'));
    }

    public function testTypeCanDeclareCommentLabelsSortAndMailKeys(): void
    {
        EntryTypes::useTypes([
            'review' => EntryTypes::normalizeType('review', [
                'comments_reply' => 'review.reply',
                'comments_submit' => 'review.submit',
                'comments_sort' => 'best',
                'notify_mail_prefix' => 'review',
                'notify_mail_intro' => 'review.mail_intro',
            ]),
        ]);

        $this->assertSame('review.reply', EntryTypes::commentsReplyKey('review'));
        $this->assertSame('review.submit', EntryTypes::commentsSubmitKey('review'));
        $this->assertSame('best', EntryTypes::commentsSort('review'));
        $this->assertSame('review.mail_intro', EntryTypes::notifyMailIntroKey('review'));
        // Незаданные ключи письма берутся по префиксу типа.
        $this->assertSame('review.answer_mail_subject', EntryTypes::notifyMailSubjectKey('review'));
        $this->assertSame('review.answer_mail_button', EntryTypes::notifyMailButtonKey('review'));
    }
}
