<?php

declare(strict_types=1);

namespace Orchestra\Members\Deletion;

use Orchestra\Core\Authorization\Roles;
use Orchestra\Members\MemberDirectory;
use WP_User;

/**
 * Deletes accounts and handles deletion requests.
 *
 * Organizers delete members without history directly, e.g. accounts added by mistake. For everyone
 * else they request the deletion, and an administrator confirms or rejects it. Deleting is
 * permanent: every plugin anonymizes or deletes its data on `deleted_user`.
 *
 * The capabilities ({@see \Orchestra\Members\Capabilities}) are checked separately.
 */
final class MemberDeletion
{
    /**
     * Asked before an organizer deletes a member: plugins add a message for every reason that the
     * member has history, e.g. an answered participation. `(list<string> $blockers, int $userId)`.
     */
    public const BLOCKERS_FILTER = 'orchestra_members_member_delete_blockers';

    /** Fires with the user ID of the account and of the requester after a deletion was requested. */
    public const ACTION_REQUESTED = 'orchestra_members_deletion_requested';

    public function __construct(private readonly DeletionRequestRepository $requests)
    {
    }

    /**
     * Why the member has history, one message each; empty if there is none.
     *
     * @return list<string>
     */
    public function blockers(int $userId): array
    {
        $blockers = \apply_filters(self::BLOCKERS_FILTER, [], $userId);

        return \is_array($blockers) ? \array_values(\array_filter($blockers, \is_string(...))) : [];
    }

    /**
     * Why an organizer may not delete the account directly, or null if they may: only members
     * (no other role on the site) without history.
     */
    public function directRefusal(int $actorId, int $targetId): ?string
    {
        $target = self::user($targetId);
        if ($target === null || \array_values($target->roles) !== [Roles::MEMBER]) {
            return \__('Only members can be deleted directly.', 'orchestra-members');
        }
        if ($actorId === $targetId) {
            return \__('You cannot delete your own account.', 'orchestra-members');
        }
        if ($this->blockers($targetId) !== []) {
            return \__(
                'This member has a history in the orchestra. Request the deletion from an administrator instead.',
                'orchestra-members'
            );
        }

        return null;
    }

    /**
     * Why the actor may not request the deletion of the account, or null if they may.
     */
    public function requestRefusal(int $actorId, int $targetId): ?string
    {
        $refusal = self::orchestraAccountRefusal($actorId, $targetId);
        if ($refusal !== null) {
            return $refusal;
        }
        if ($this->requests->find($targetId) !== null) {
            return \__('The deletion of this account has already been requested.', 'orchestra-members');
        }

        return null;
    }

    /**
     * Why an administrator may not delete the account here, or null if they may. Accounts with
     * another role on the site are deleted under Users, where their content can be given to
     * someone else.
     */
    public function confirmRefusal(int $actorId, int $targetId): ?string
    {
        $refusal = self::orchestraAccountRefusal($actorId, $targetId);
        if ($refusal !== null) {
            return $refusal;
        }
        $target = self::user($targetId);
        if ($target !== null && \array_diff($target->roles, Roles::GRANTABLE) !== []) {
            return \__(
                'This account has another role on the website. Delete it under Users, where you can attribute'
                    . ' its content to someone else.',
                'orchestra-members'
            );
        }

        return null;
    }

    public function request(int $targetId, int $actorId, string $reason): void
    {
        $this->requests->save(
            $targetId,
            new DeletionRequest($actorId, \current_time('mysql', true), DeletionRequest::cleanReason($reason))
        );

        \do_action(self::ACTION_REQUESTED, $targetId, $actorId);
    }

    /**
     * Withdraws or rejects the request.
     */
    public function cancel(int $targetId): void
    {
        $this->requests->delete($targetId);
    }

    public function find(int $targetId): ?DeletionRequest
    {
        return $this->requests->find($targetId);
    }

    /**
     * @return list<int>
     */
    public function pendingUserIds(): array
    {
        return $this->requests->pendingUserIds();
    }

    /**
     * Deletes the account. Nobody takes over its content: the account has only Orchestra roles,
     * and the plugins anonymize their history on `deleted_user`.
     */
    public function delete(int $targetId): bool
    {
        if (!\function_exists('wp_delete_user')) {
            require_once ABSPATH . 'wp-admin/includes/user.php';
        }

        return \wp_delete_user($targetId);
    }

    private static function orchestraAccountRefusal(int $actorId, int $targetId): ?string
    {
        $target = self::user($targetId);
        if ($target === null || MemberDirectory::orchestraRoles($target) === []) {
            return \__('Only accounts with an orchestra role can be deleted here.', 'orchestra-members');
        }
        if (\in_array(Roles::ADMINISTRATOR, $target->roles, true)) {
            return \__('Administrators cannot be deleted here.', 'orchestra-members');
        }
        if ($actorId === $targetId) {
            return \__('You cannot delete your own account.', 'orchestra-members');
        }

        return null;
    }

    private static function user(int $userId): ?WP_User
    {
        $user = $userId > 0 ? \get_userdata($userId) : false;

        return $user instanceof WP_User ? $user : null;
    }
}
