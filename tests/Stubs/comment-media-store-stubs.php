<?php
/**
 * What createComment() needs to reach the save of a comment's picture, on top
 * of comment-delete-stubs.php and comment-permission-stubs.php.
 *
 * update_post_meta() keeps WordPress's rule: update_metadata() removes one
 * level of backslashes from what it is given before it stores it.
 * AuthorBadgeResolver is the first collaborator after that save, so its double
 * ends the call there.
 *
 * Load only from #[RunTestsInSeparateProcesses] classes.
 */

declare(strict_types=1);

namespace {
    function wp_slash(string $value): string
    {
        return addslashes($value);
    }

    function update_post_meta(int $postId, string $key, mixed $value): bool
    {
        $GLOBALS['__bcc_post_meta'][$postId][$key] = is_string($value) ? stripslashes($value) : $value;

        return true;
    }
}

namespace BCC\Trust\Core\Services {
    final class CommentStoredException extends \RuntimeException
    {
    }

    final class AuthorBadgeResolver
    {
        /** @return never */
        public function resolveForUser(int $userId): array
        {
            throw new CommentStoredException();
        }
    }
}
