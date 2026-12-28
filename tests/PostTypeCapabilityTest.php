<?php

declare(strict_types=1);

use App\Models\Db;
use App\Repositories\SettingsLocator;
use App\Services\Content\PostTypes;
use PHPUnit\Framework\TestCase;

/**
 * Возможности типа записи: значения из конфига и переопределение из админки.
 */
final class PostTypeCapabilityTest extends TestCase
{
    protected function tearDown(): void
    {
        Db::setAdapter(null);
        SettingsLocator::reset();
        PostTypes::forget();
    }

    public function testConfigDefaultsApplyWithoutSettings(): void
    {
        Db::setAdapter(new MockDatabase());
        SettingsLocator::reset();
        PostTypes::forget();

        $this->assertTrue(PostTypes::inFeed('post'));
        $this->assertTrue(PostTypes::hasComments('post'));
        $this->assertTrue(PostTypes::inFeed('question'));
        $this->assertTrue(PostTypes::hasComments('question'));
        $this->assertFalse(PostTypes::hasComments('page'));
        $this->assertTrue(PostTypes::hasBestAnswer('question'));
        $this->assertFalse(PostTypes::hasBestAnswer('post'));
        $this->assertTrue(PostTypes::notifyFirstComment('question'));
        $this->assertFalse(PostTypes::notifyFirstComment('post'));
        $this->assertSame('question_email', PostTypes::authorEmailMeta('question'));
        $this->assertSame('questions.answers_title', PostTypes::commentsTitleKey('question'));
        $this->assertSame('comment.title', PostTypes::commentsTitleKey('post'));
        $this->assertSame('questions.answers_empty', PostTypes::commentsEmptyKey('question'));
        $this->assertSame('comment.empty_min', PostTypes::commentsEmptyKey('post'));
        $this->assertSame('questions.reply', PostTypes::commentsReplyKey('question'));
        $this->assertSame('comment.reply', PostTypes::commentsReplyKey('post'));
        $this->assertSame('questions.answer_submit', PostTypes::commentsSubmitKey('question'));
        $this->assertSame('comment.leave', PostTypes::commentsSubmitKey('post'));
        $this->assertSame('new', PostTypes::commentsSort('question'));
        $this->assertSame('new', PostTypes::commentsSort('post'));
        $this->assertSame('questions.answer_mail_subject', PostTypes::notifyMailSubjectKey('question'));
        $this->assertSame('questions.answer_mail_intro', PostTypes::notifyMailIntroKey('question'));
        $this->assertSame('questions.answer_mail_button', PostTypes::notifyMailButtonKey('question'));
        $this->assertSame('comment.answer_mail_subject', PostTypes::notifyMailSubjectKey('post'));
        $this->assertSame('comment.answer_mail_intro', PostTypes::notifyMailIntroKey('post'));
        $this->assertSame('comment.answer_mail_button', PostTypes::notifyMailButtonKey('post'));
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
        PostTypes::forget();

        $this->assertFalse(PostTypes::inFeed('question'));
        $this->assertNotContains('question', PostTypes::feedTypes());
        $this->assertFalse(PostTypes::hasComments('post'));
        $this->assertTrue(PostTypes::hasComments('question'));
        $this->assertFalse(PostTypes::hasBestAnswer('question'));
    }

    public function testPublicOverrideFromAdmin(): void
    {
        Db::setAdapter(new MockDatabase([
            'SELECT `setting_key`' => [
                ['setting_key' => 'types.question.public', 'setting_value' => '1'],
            ],
        ]));
        SettingsLocator::reset();
        PostTypes::forget();

        $this->assertTrue(PostTypes::isPublic('question'));
    }

    public function testAdminOverrideChangesCommentsSort(): void
    {
        Db::setAdapter(new MockDatabase([
            'SELECT `setting_key`' => [
                ['setting_key' => 'types.question.comments_sort', 'setting_value' => 'best'],
            ],
        ]));
        SettingsLocator::reset();
        PostTypes::forget();

        $this->assertSame('best', PostTypes::commentsSort('question'));
        $this->assertSame('new', PostTypes::commentsSort('post'));
    }

    public function testTypeCanDeclareCommentLabelsSortAndMailKeys(): void
    {
        PostTypes::useTypes([
            'review' => PostTypes::normalizeType('review', [
                'comments_reply' => 'review.reply',
                'comments_submit' => 'review.submit',
                'comments_sort' => 'best',
                'notify_mail_prefix' => 'review',
                'notify_mail_intro' => 'review.mail_intro',
            ]),
        ]);

        $this->assertSame('review.reply', PostTypes::commentsReplyKey('review'));
        $this->assertSame('review.submit', PostTypes::commentsSubmitKey('review'));
        $this->assertSame('best', PostTypes::commentsSort('review'));
        $this->assertSame('review.mail_intro', PostTypes::notifyMailIntroKey('review'));
        // Незаданные ключи письма берутся по префиксу типа.
        $this->assertSame('review.answer_mail_subject', PostTypes::notifyMailSubjectKey('review'));
        $this->assertSame('review.answer_mail_button', PostTypes::notifyMailButtonKey('review'));
    }
}
