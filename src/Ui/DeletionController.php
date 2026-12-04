<?php

declare(strict_types=1);

namespace Orchestra\Members\Ui;

use Orchestra\Core\Ui\Notices;
use Orchestra\Core\Ui\Redirect;
use Orchestra\Members\Capabilities;
use Orchestra\Members\Deletion\MemberDeletion;

/**
 * Deletes accounts, and requests, withdraws and rejects deletions
 * (admin-post.php?action=orchestra_members_delete).
 */
final class DeletionController
{
    public const ACTION = 'orchestra_members_delete';
    public const OP_DELETE = 'delete';
    public const OP_REQUEST = 'request';
    public const OP_CANCEL = 'cancel';
    public const FIELD_REASON = 'reason';
    /** Where to go after the account has been deleted, since its profile no longer exists. */
    public const FIELD_LIST_URL = 'list_url';

    public function __construct(private readonly MemberDeletion $deletion)
    {
    }

    public function register(): void
    {
        \add_action('admin_post_' . self::ACTION, [$this, 'handle']);
    }

    public static function nonceAction(string $op, int $memberId): string
    {
        return self::ACTION . '_' . $op . '_' . $memberId;
    }

    /**
     * @internal Hooked to `admin_post_orchestra_members_delete`.
     */
    public function handle(): never
    {
        $memberId = \absint(\is_string($_POST['member'] ?? null) ? $_POST['member'] : 0);
        $op = \is_string($_POST['op'] ?? null) ? $_POST['op'] : '';
        \check_admin_referer(self::nonceAction($op, $memberId));

        match ($op) {
            self::OP_DELETE => $this->delete($memberId),
            self::OP_REQUEST => $this->request($memberId),
            self::OP_CANCEL => $this->cancel($memberId),
            default => \wp_die(\esc_html__('Unknown action.', 'orchestra-members'), 400),
        };
    }

    private function delete(int $memberId): never
    {
        $actorId = \get_current_user_id();
        if (\current_user_can(Capabilities::MEMBER_DELETE_ANY)) {
            $refusal = $this->deletion->confirmRefusal($actorId, $memberId);
        } elseif (\current_user_can(Capabilities::MEMBER_DELETE)) {
            $refusal = $this->deletion->directRefusal($actorId, $memberId);
        } else {
            \wp_die(\esc_html__('You are not allowed to delete accounts.', 'orchestra-members'), 403);
        }

        if ($refusal !== null) {
            Notices::error($refusal);
            Redirect::back();
        }

        $user = \get_userdata($memberId);
        $name = $user === false ? '' : $user->display_name;
        if (!$this->deletion->delete($memberId)) {
            Notices::error(\__('The account could not be deleted.', 'orchestra-members'));
            Redirect::back();
        }

        Notices::success(\sprintf(
            /* translators: %s: name of the deleted member */
            \__('The account of %s has been deleted.', 'orchestra-members'),
            $name
        ));
        $listUrl = \is_string($_POST[self::FIELD_LIST_URL] ?? null)
            ? \wp_validate_redirect(\wp_unslash($_POST[self::FIELD_LIST_URL]), '')
            : '';
        \wp_safe_redirect($listUrl !== '' ? $listUrl : Redirect::target());
        exit;
    }

    private function request(int $memberId): never
    {
        if (!\current_user_can(Capabilities::MEMBER_DELETE_REQUEST)) {
            \wp_die(\esc_html__('You are not allowed to request the deletion of accounts.', 'orchestra-members'), 403);
        }

        $refusal = $this->deletion->requestRefusal(\get_current_user_id(), $memberId);
        if ($refusal !== null) {
            Notices::error($refusal);
        } else {
            $reason = \is_string($_POST[self::FIELD_REASON] ?? null) ? \wp_unslash($_POST[self::FIELD_REASON]) : '';
            $this->deletion->request($memberId, \get_current_user_id(), $reason);
            Notices::success(
                \__('The deletion has been requested. An administrator decides on it.', 'orchestra-members')
            );
        }

        Redirect::back();
    }

    private function cancel(int $memberId): never
    {
        $mayDecide = \current_user_can(Capabilities::MEMBER_DELETE_ANY);
        if (!$mayDecide && !\current_user_can(Capabilities::MEMBER_DELETE_REQUEST)) {
            \wp_die(\esc_html__('You are not allowed to change deletion requests.', 'orchestra-members'), 403);
        }

        if ($this->deletion->find($memberId) !== null) {
            $this->deletion->cancel($memberId);
            Notices::success($mayDecide
                ? \__('The deletion request has been rejected.', 'orchestra-members')
                : \__('The deletion request has been withdrawn.', 'orchestra-members'));
        }

        Redirect::back();
    }
}
