<?php

declare(strict_types=1);

namespace Orchestra\Members\Deletion;

use Orchestra\Members\Admin\MembersPage;
use Orchestra\Members\Capabilities;
use Orchestra\Members\MemberFilter;
use Orchestra\Members\Ui\MembersView;

/**
 * Tells administrators in wp-admin that deletion requests are waiting for them.
 */
final class DeletionNotice
{
    public function __construct(private readonly DeletionRequestRepository $requests)
    {
    }

    public function register(): void
    {
        \add_action('admin_notices', [$this, 'render']);
    }

    /**
     * @internal Hooked to `admin_notices`.
     */
    public function render(): void
    {
        if (!\current_user_can(Capabilities::MEMBER_DELETE_ANY)) {
            return;
        }
        $count = \count($this->requests->pendingUserIds());
        if ($count === 0) {
            return;
        }

        $url = \add_query_arg(MembersView::STATUS_PARAMETER, MemberFilter::DELETION_REQUESTED, MembersPage::url());
        echo '<div class="notice notice-warning"><p>' . \esc_html(\sprintf(
            /* translators: %d: number of deletion requests */
            \_n(
                'Orchestra: %d account is waiting for you to confirm or reject its deletion.',
                'Orchestra: %d accounts are waiting for you to confirm or reject their deletion.',
                $count,
                'orchestra-members'
            ),
            $count
        )) . ' <a href="' . \esc_url($url) . '">' . \esc_html__('Show requests', 'orchestra-members')
            . '</a></p></div>';
    }
}
