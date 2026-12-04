<?php

declare(strict_types=1);

namespace Orchestra\Members\Email;

use Orchestra\Core\Authorization\Roles;
use Orchestra\Core\Ui\Pages;
use Orchestra\Email\Automatic\AutomaticEmail;
use Orchestra\Email\Automatic\AutomaticEmailRegistry;
use Orchestra\Email\EmailService;
use Orchestra\Members\Admin\MembersPage;
use Orchestra\Members\Capabilities;
use Orchestra\Members\Deletion\DeletionRequestRepository;
use Orchestra\Members\Deletion\MemberDeletion;
use Orchestra\Members\Ui\MembersShortcode;

/**
 * The automatic email to the administrators when an organizer requests the deletion of an
 * account. Only administrators change its text.
 */
final class DeletionRequestEmail
{
    public const ID = 'orchestra_members_deletion_requested';

    public function __construct(
        private readonly EmailService $email,
        private readonly DeletionRequestRepository $requests,
    ) {
    }

    public function register(): void
    {
        \add_action(EmailService::REGISTER_AUTOMATIC_ACTION, [$this, 'registerEmail']);
        \add_action(MemberDeletion::ACTION_REQUESTED, [$this, 'send'], 10, 2);
    }

    /**
     * @internal Hooked to `orchestra_email_register_automatic`.
     */
    public function registerEmail(AutomaticEmailRegistry $registry): void
    {
        $registry->add(new AutomaticEmail(
            self::ID,
            \__('Deletion request', 'orchestra-members'),
            \__(
                'Sent to the administrators when an organizer requests the deletion of an account.',
                'orchestra-members'
            ),
            Capabilities::MEMBER_DELETE_ANY,
            \__('Deletion of the account of {member} requested', 'orchestra-members'),
            \__(
                '<p>Hello,</p><p>{requester} asks you to delete the account of {member}.</p><p>Reason: {reason}</p>'
                    . '<p>Confirm or reject the request on the member\'s page: {link}</p>',
                'orchestra-members'
            ),
            [
                'member' => \__('The name of the account to delete', 'orchestra-members'),
                'requester' => \__('The name of the organizer who requested it', 'orchestra-members'),
                'reason' => \__('The reason given, or "none"', 'orchestra-members'),
                'link' => \__('The link to the member\'s page', 'orchestra-members'),
            ]
        ));
    }

    /**
     * @internal Hooked to `orchestra_members_deletion_requested`.
     */
    public function send(int $memberId, int $requesterId): void
    {
        $member = \get_userdata($memberId);
        $requester = \get_userdata($requesterId);
        $request = $this->requests->find($memberId);
        if ($member === false || $requester === false || $request === null) {
            return;
        }

        $page = Pages::url(MembersShortcode::TAG);
        $link = $page === null
            ? MembersPage::url($memberId)
            : \add_query_arg(MembersShortcode::PARAMETER, $memberId, $page);
        $values = [
            'member' => \esc_html($member->display_name),
            'requester' => \esc_html($requester->display_name),
            'reason' => \esc_html($request->reason !== '' ? $request->reason : \__('none', 'orchestra-members')),
            'link' => '<a href="' . \esc_url($link) . '">' . \esc_html($link) . '</a>',
        ];

        $recipients = [];
        foreach (\get_users(['role' => Roles::ADMINISTRATOR, 'fields' => 'ID']) as $adminId) {
            $recipients[(int) $adminId] = $values;
        }
        $this->email->sendAutomatic(self::ID, $requesterId, \__('Deletion request', 'orchestra-members'), $recipients);
    }
}
