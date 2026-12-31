<?php

declare(strict_types=1);

use App\Models\EntryAuthor;
use App\Models\SectionModerator;
use App\Models\User;
use App\Models\UserQuery;
use App\Services\Comments\CommentPolicy;
use App\Services\Security\Gate;
use App\Services\Security\SectionModerators;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/FakeStatement.php';
require_once __DIR__ . '/Support/MockDatabase.php';

final class CommentPolicyTest extends TestCase
{
    /** @param array<string, mixed> $overrides */
    private function comment(array $overrides = []): array
    {
        return array_merge([
            'id' => 10,
            'user_id' => 5,
            'parent_id' => null,
            'created_at' => date('Y-m-d H:i:s'),
            'deleted_at' => null,
        ], $overrides);
    }

    private function policy(?array $viewer): CommentPolicy
    {
        $db = new MockDatabase();

        $gate = new Gate(new UserQuery($db), new User($db), new SectionModerators(new SectionModerator($db)));

        return new CommentPolicy($viewer, new User($db), new EntryAuthor($db), $gate);
    }

    /** @return array<string, mixed> */
    private function viewer(int $id, string $role = 'user'): array
    {
        return ['id' => $id, 'role' => $role, 'username' => 'u' . $id, 'is_active' => 1, 'deleted_at' => null];
    }

    public function testGuestCannotEditOrDelete(): void
    {
        $policy = $this->policy(null);
        $comment = $this->comment();

        $this->assertFalse($policy->canEdit($comment));
        $this->assertFalse($policy->canDelete($comment));
        $this->assertFalse($policy->canModerate());
        $this->assertFalse($policy->isAuthor($comment));
    }

    public function testAuthorCanEditWithinWindow(): void
    {
        $policy = $this->policy($this->viewer(5));
        $comment = $this->comment(['created_at' => date('Y-m-d H:i:s', time() - 60)]);

        $this->assertTrue($policy->isAuthor($comment));
        $this->assertTrue($policy->canEdit($comment));
        $this->assertTrue($policy->canDelete($comment));
    }

    public function testAuthorEditExpiresAfterWindow(): void
    {
        $policy = $this->policy($this->viewer(5));
        $late = CommentPolicy::EDIT_MINUTES + 1;
        $comment = $this->comment(['created_at' => date('Y-m-d H:i:s', time() - $late * 60)]);

        $this->assertTrue($policy->isAuthor($comment));
        $this->assertFalse($policy->canEdit($comment));
        $this->assertFalse($policy->canDelete($comment));
    }

    public function testEditWindowBoundaryIsFifteenMinutes(): void
    {
        $this->assertSame(15, CommentPolicy::EDIT_MINUTES);

        $policy = $this->policy($this->viewer(5));
        $inside = $this->comment([
            'created_at' => date('Y-m-d H:i:s', time() - CommentPolicy::EDIT_MINUTES * 60 + 5),
        ]);
        $outside = $this->comment([
            'created_at' => date('Y-m-d H:i:s', time() - CommentPolicy::EDIT_MINUTES * 60 - 5),
        ]);

        $this->assertTrue($policy->canEdit($inside));
        $this->assertFalse($policy->canEdit($outside));
    }

    public function testOtherUserCannotEdit(): void
    {
        $policy = $this->policy($this->viewer(7));
        $comment = $this->comment();

        $this->assertFalse($policy->isAuthor($comment));
        $this->assertFalse($policy->canEdit($comment));
        $this->assertFalse($policy->canDelete($comment));
    }

    public function testGuestCommentWithoutUserIdIsNotEditable(): void
    {
        $policy = $this->policy($this->viewer(5));
        $comment = $this->comment(['user_id' => null]);

        $this->assertFalse($policy->isAuthor($comment));
        $this->assertFalse($policy->canEdit($comment));
        $this->assertFalse($policy->canDelete($comment));
    }

    public function testModeratorEditsAnyCommentAtAnyTime(): void
    {
        $policy = $this->policy($this->viewer(1, 'moderator'));
        $comment = $this->comment(['created_at' => date('Y-m-d H:i:s', time() - 86400)]);

        $this->assertTrue($policy->canModerate());
        $this->assertFalse($policy->isAdmin());
        $this->assertTrue($policy->canEdit($comment));
        $this->assertTrue($policy->canDelete($comment));
    }

    public function testAdminEditsAnyCommentAtAnyTime(): void
    {
        $policy = $this->policy($this->viewer(1, 'admin'));
        $comment = $this->comment(['created_at' => date('Y-m-d H:i:s', time() - 86400)]);

        $this->assertTrue($policy->canModerate());
        $this->assertTrue($policy->isAdmin());
        $this->assertTrue($policy->canEdit($comment));
        $this->assertTrue($policy->canDelete($comment));
    }

    public function testDeletedCommentIsReadOnlyForEveryone(): void
    {
        $comment = $this->comment(['deleted_at' => date('Y-m-d H:i:s')]);

        foreach ([null, $this->viewer(5), $this->viewer(1, 'moderator'), $this->viewer(1, 'admin')] as $viewer) {
            $policy = $this->policy($viewer);
            $this->assertFalse($policy->canEdit($comment));
            $this->assertFalse($policy->canDelete($comment));
        }
    }

    public function testAuthorCannotDeleteCommentWithReplies(): void
    {
        $policy = $this->policy($this->viewer(5));
        $comment = $this->comment();
        $all = [$comment, $this->comment(['id' => 11, 'parent_id' => 10, 'user_id' => 6])];

        $this->assertTrue($policy->authorDeleteBlockedByReplies($comment, $all));
    }

    public function testAuthorCanDeleteWhenRepliesWereDeleted(): void
    {
        $policy = $this->policy($this->viewer(5));
        $comment = $this->comment();
        $all = [$comment, $this->comment([
            'id' => 11,
            'parent_id' => 10,
            'user_id' => 6,
            'deleted_at' => date('Y-m-d H:i:s'),
        ])];

        $this->assertFalse($policy->authorDeleteBlockedByReplies($comment, $all));
    }

    public function testModeratorDeletionIsNotBlockedByReplies(): void
    {
        $comment = $this->comment();
        $all = [$comment, $this->comment(['id' => 11, 'parent_id' => 10, 'user_id' => 6])];

        foreach ([$this->viewer(1, 'moderator'), $this->viewer(1, 'admin')] as $viewer) {
            $policy = $this->policy($viewer);
            $this->assertFalse($policy->authorDeleteBlockedByReplies($comment, $all));
        }
    }
}
