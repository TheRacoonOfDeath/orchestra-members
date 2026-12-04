<?php

declare(strict_types=1);

namespace Orchestra\Members\Deletion;

/**
 * Stores open deletion requests as user meta of the account to delete. The meta goes away with the
 * account.
 */
final class DeletionRequestRepository
{
    public const META_KEY = 'orchestra_members_deletion_request';

    public function find(int $userId): ?DeletionRequest
    {
        $stored = $userId > 0 ? \get_user_meta($userId, self::META_KEY, true) : '';

        return \is_string($stored) && $stored !== '' ? DeletionRequest::fromJson($stored) : null;
    }

    public function save(int $userId, DeletionRequest $request): void
    {
        // update_user_meta() removes slashes, e.g. those of quotes in the JSON.
        \update_user_meta($userId, self::META_KEY, \wp_slash($request->toJson()));
    }

    public function delete(int $userId): void
    {
        \delete_user_meta($userId, self::META_KEY);
    }

    /**
     * @return list<int>
     */
    public function pendingUserIds(): array
    {
        $ids = \get_users([
            'meta_key' => self::META_KEY,
            'meta_compare' => 'EXISTS',
            'fields' => 'ID',
        ]);

        return \array_values(\array_map('intval', $ids));
    }

    /**
     * Keeps the requests of a deleted account without its user ID.
     *
     * @internal Hooked to `deleted_user`.
     */
    public function forgetRequester(int $userId): void
    {
        foreach ($this->pendingUserIds() as $targetId) {
            $request = $this->find($targetId);
            if ($request !== null && $request->requestedBy === $userId) {
                $this->save($targetId, $request->withRequester(0));
            }
        }
    }
}
