<?php

declare(strict_types=1);

use App\Models\Notification;
use PHPUnit\Framework\TestCase;

/**
 * Вопросы читателей: ответы — комментарии, уведомление о первом ответе и стили.
 */
final class QuestionPagesTest extends TestCase
{
    private function root(): string
    {
        return dirname(__DIR__);
    }

    public function testAnswerNotificationIsWiredOnce(): void
    {
        $this->assertSame('question.answered', Notification::QUESTION_ANSWERED);

        $notify = (string) file_get_contents($this->root() . '/app/Services/Notifications/Notify.php');
        $this->assertStringContainsString('public function firstComment(int $postId, array $comment = []): void', $notify);
        $this->assertStringContainsString("'question_notified_at'", $notify);
        $this->assertStringContainsString('Notification::QUESTION_ANSWERED', $notify);
        $this->assertStringContainsString('mailer->send', $notify);
        $this->assertStringContainsString('EntryTypes::notifyFirstComment', $notify);
        $this->assertStringContainsString('EntryTypes::authorEmailMeta', $notify);

        // Уведомление вызывает приём комментариев, а не отдельное сохранение ответа.
        $comments = (string) file_get_contents($this->root() . '/app/Services/Comments/CommentService.php');
        $this->assertStringContainsString('->firstComment(', $comments);
        $this->assertStringNotContainsString("=== 'question'", $comments);

        $types = (string) file_get_contents($this->root() . '/config/post_types.php');
        $this->assertStringContainsString("'notify_first_comment' => true", $types);
        $this->assertStringContainsString("'author_email_meta' => 'question_email'", $types);
        $this->assertStringContainsString("'comments_reply' => 'questions.reply'", $types);
        $this->assertStringContainsString("'comments_submit' => 'questions.answer_submit'", $types);
        $this->assertStringContainsString("'comments_sort' => 'new'", $types);
        $this->assertStringContainsString("'notify_mail_subject' => 'questions.answer_mail_subject'", $types);
        $this->assertStringContainsString("'notify_mail_intro' => 'questions.answer_mail_intro'", $types);
        $this->assertStringContainsString("'notify_mail_button' => 'questions.answer_mail_button'", $types);

        $template = (string) file_get_contents($this->root() . '/themes/default/blog/parts/notification.twig');
        $this->assertStringContainsString("n.type == 'question.answered'", $template);
        $this->assertStringContainsString("n.type == 'comment.best'", $template);

        foreach (['ru', 'en'] as $locale) {
            $account = (string) file_get_contents($this->root() . "/app/Lang/{$locale}/account.php");
            $content = (string) file_get_contents($this->root() . "/app/Lang/{$locale}/content.php");
            $this->assertStringContainsString("'notify.question_answered'", $account);
            $this->assertStringContainsString("'notify.comment_best'", $account);
            $this->assertStringContainsString("'questions.answer_mail_subject'", $content);
            $this->assertStringContainsString("'questions.answer_mail_intro'", $content);
            $this->assertStringContainsString("'questions.answer_mail_button'", $content);
            $this->assertStringContainsString("'comment.answer_mail_subject'", $content);
            $this->assertStringContainsString("'questions.answers_title'", $content);
            $this->assertStringContainsString("'questions.answers_empty'", $content);
            $this->assertStringContainsString("'questions.reply'", $content);
            $this->assertStringContainsString("'questions.answer_submit'", $content);
            $this->assertStringContainsString("'questions.has_best_answer'", $content);
        }

        $notify = (string) file_get_contents($this->root() . '/app/Services/Notifications/Notify.php');
        $this->assertStringContainsString('EntryTypes::notifyMailSubjectKey($type)', $notify);
        $this->assertStringContainsString('EntryTypes::notifyMailIntroKey($type)', $notify);
        $this->assertStringContainsString('EntryTypes::notifyMailButtonKey($type)', $notify);

        foreach (['default', 'habra'] as $theme) {
            $comments = (string) file_get_contents($this->root() . "/themes/{$theme}/blog/parts/comments.twig");
            $this->assertStringContainsString("comments_reply_key|default('comment.reply')", $comments);
            $this->assertStringContainsString("comments_submit_key|default('comment.leave')", $comments);
        }
    }

    public function testTypeCommentSettingsAreEditableInAdmin(): void
    {
        $controller = (string) file_get_contents($this->root() . '/app/Controllers/Admin/SettingsController.php');
        $service = (string) file_get_contents($this->root() . '/app/Services/Admin/SettingsService.php');
        $template = (string) file_get_contents($this->root() . '/themes/default/admin/settings/parts/types.twig');

        $this->assertStringContainsString("'best_answer' => \$this->container->entryTypes()->hasBestAnswer(\$type)", $controller);
        $this->assertStringContainsString("'commentsSort' => \$this->container->entryTypes()->commentsSort(\$type)", $controller);
        $this->assertStringContainsString("types.' . \$type . '.comments_sort", $service);
        $this->assertStringContainsString('name="type_flags[', $template);
        $this->assertStringContainsString('[comments_sort]', $template);

        foreach (['ru', 'en'] as $locale) {
            $admin = (string) file_get_contents($this->root() . "/app/Lang/{$locale}/admin.php");
            $this->assertStringContainsString("'settings.types_comments_sort'", $admin);
        }
    }

    public function testQuestionPagesUseSharedStyles(): void
    {
        $base = (string) file_get_contents($this->root() . '/public/assets/css/public-base.css');

        foreach ([
            '.post-type-label {',
            '.question-best-marker {',
            '.question-form {',
            '.question-form__input,',
            '.question-actions {',
            '.question-meta {',
        ] as $selector) {
            $this->assertStringContainsString($selector, $base, "Нет общего стиля {$selector}");
        }

        $ask = (string) file_get_contents($this->root() . '/themes/default/questions/ask.twig');
        $index = (string) file_get_contents($this->root() . '/themes/default/questions/index.twig');
        $post = (string) file_get_contents($this->root() . '/themes/default/questions/post.twig');
        $badge = (string) file_get_contents($this->root() . '/themes/default/blog/parts/type-badge.twig');
        $marker = (string) file_get_contents($this->root() . '/themes/default/blog/parts/best-answer-marker.twig');
        $postList = (string) file_get_contents($this->root() . '/themes/habra/blog/parts/post-list.twig');
        $this->assertStringContainsString('question-best-marker', $marker);
        $this->assertStringContainsString('show_best_marker: true', $postList);

        $this->assertStringContainsString('class="question-form"', $ask);
        $this->assertStringContainsString('question-form__input', $ask);
        // Список вопросов оформляется карточками ленты активной темы, без пометки типа.
        $this->assertStringContainsString("include 'blog/parts/post-list.twig'", $index);
        $this->assertStringNotContainsString('question-list__item', $index);
        $this->assertStringContainsString('post-type-label', $badge);
        $this->assertStringContainsString("include 'blog/parts/comments.twig'", $post);
        $this->assertStringContainsString('question-meta', $post);

        $habraLayout = (string) file_get_contents($this->root() . '/themes/habra/layout.twig');
        $this->assertStringContainsString("setting('questions.enabled', '0') == '1'", $habraLayout);
        $this->assertStringContainsString("content_url('/questions/ask')", $habraLayout);
        $this->assertStringContainsString("__('questions.ask_button')", $habraLayout);
    }
}
