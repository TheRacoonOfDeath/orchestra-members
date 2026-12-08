<?php

declare(strict_types=1);

namespace Orchestra\Members\Ui;

use Closure;
use Orchestra\Core\Authorization\Roles;
use Orchestra\Core\Ui\Form;
use Orchestra\Core\Ui\Html;
use Orchestra\Core\Ui\Pages;
use Orchestra\Members\Admin\StatusLabel;
use Orchestra\Email\Plugin as EmailPlugin;
use Orchestra\Members\Capabilities;
use Orchestra\Members\Deletion\DeletionRequest;
use Orchestra\Members\Deletion\MemberDeletion;
use Orchestra\Members\Email\MemberEmailGroups;
use Orchestra\Members\Member;
use Orchestra\Members\MemberDirectory;
use Orchestra\Members\MemberFilter;
use Orchestra\Members\Profile\ProfileFields;
use Orchestra\Members\Profile\ProfileRepository;
use Orchestra\Members\Status\StatusHints;
use Orchestra\Members\Status\StatusService;

/**
 * The member list and a member's profile. Shown by `[orchestra_members]` and in wp-admin.
 */
final class MembersView
{
    public const SEARCH_PARAMETER = 'orchestra_members_q';
    public const STATUS_PARAMETER = 'orchestra_members_status';
    public const ROLE_PARAMETER = 'orchestra_members_role';

    public function __construct(
        private readonly MemberDirectory $directory,
        private readonly ProfileRepository $profiles,
        private readonly StatusService $status,
        private readonly ProfileFields $fields,
        private readonly MemberDeletion $deletion,
        private readonly StatusHints $hints,
    ) {
    }

    public function canView(int $memberId): bool
    {
        return $this->directory->member($memberId) !== null && \current_user_can(Capabilities::PROFILE_READ, $memberId);
    }

    /**
     * Whether the current user may see the member's contact details (name and email address). Only
     * of active members, like the list and the email groups of those without the full profile.
     */
    public function canViewContact(int $memberId): bool
    {
        $member = $this->directory->member($memberId);

        return $member !== null && self::seesContact($member);
    }

    private static function seesContact(Member $member): bool
    {
        return $member->active && \current_user_can(Capabilities::CONTACT_READ);
    }

    /**
     * @param Closure(?int $memberId): string $url The list (null) or a member's profile
     * @param string|null $fieldsUrl The profile fields, linked for those who may change them
     * @param string|null $newUrl The form for adding a member, linked for those who may add members
     */
    public function list(Closure $url, ?string $fieldsUrl = null, ?string $newUrl = null): string
    {
        $privileged = \current_user_can(Capabilities::PROFILE_READ_OTHERS)
            || \current_user_can(Capabilities::STATUS_EDIT);
        $all = $this->directory->members([], $privileged);
        $seesRequests = self::seesDeletionRequests();
        $requested = $seesRequests ? $this->deletion->pendingUserIds() : [];
        $filter = self::filter($privileged, $seesRequests, $requested);
        $members = $filter->apply($all);
        $hints = $this->hints->for($members, \get_current_user_id(), \current_user_can(Capabilities::STATUS_EDIT));

        $headings = [\__('Name', 'orchestra-members')];
        if ($privileged) {
            $headings[] = \__('Email', 'orchestra-members');
            $headings[] = \__('Role', 'orchestra-members');
            $headings[] = \__('Status', 'orchestra-members');
        }

        $rows = [];
        foreach ($members as $member) {
            $name = \esc_html($member->displayName);
            if (\current_user_can(Capabilities::PROFILE_READ, $member->id) || self::seesContact($member)) {
                $name = '<a href="' . \esc_url($url($member->id)) . '">' . $name . '</a>';
            }
            $row = ['<strong class="orchestra-compact-title">' . $name . '</strong>'];
            if ($privileged) {
                // Long addresses end with "…" instead of running out of the row; the title shows all.
                $row[] = self::emailLink($member->email, 'orchestra-ellipsis orchestra-compact-line');
                $row[] = '<span class="orchestra-compact-meta">' . \esc_html(self::roleNames($member)) . '</span>';
                $row[] = self::statusBadge($member->active)
                    . (isset($hints[$member->id]) ? ' ' . self::statusHint($hints[$member->id]) : '')
                    . (\in_array($member->id, $requested, true) ? ' ' . self::deletionRequestedBadge() : '');
            }
            $rows[] = $row;
        }

        $count = $filter->isEmpty()
            // "People", not "members": the list also contains conductors and organizers.
            /* translators: %d: number of people in the list */
            ? \sprintf(\_n('%d person', '%d people', \count($all), 'orchestra-members'), \count($all))
            : \sprintf(
                /* translators: 1: number of people found, 2: number of all people in the list */
                \_n('%1$d of %2$d person', '%1$d of %2$d people', \count($all), 'orchestra-members'),
                \count($members),
                \count($all)
            );

        $actions = '';
        if ($newUrl !== null && \current_user_can(Capabilities::MEMBER_CREATE)) {
            $actions .= Form::link($newUrl, \__('Add member', 'orchestra-members'), 'primary small');
        }
        if ($fieldsUrl !== null && \current_user_can(Capabilities::FIELDS_MANAGE)) {
            $actions .= Form::link($fieldsUrl, \__('Profile fields', 'orchestra-members'), 'small');
        }
        $toolbar = '<p class="orchestra-muted">' . \esc_html($count) . '</p>';
        if ($actions !== '') {
            $toolbar = '<div class="orchestra-toolbar">' . $toolbar . '<div class="orchestra-actions">' . $actions
                . '</div></div>';
        }

        return $toolbar . self::filterForm($url(null), $filter, $privileged, $seesRequests)
            . Html::table($headings, $rows, \__('No members found.', 'orchestra-members'), false, true);
    }

    /**
     * Organizers and administrators see which deletions were requested.
     */
    private static function seesDeletionRequests(): bool
    {
        return \current_user_can(Capabilities::MEMBER_DELETE_ANY)
            || \current_user_can(Capabilities::MEMBER_DELETE_REQUEST);
    }

    /**
     * @param list<int> $requested IDs of the members whose deletion was requested
     */
    private static function filter(bool $privileged, bool $seesRequests, array $requested): MemberFilter
    {
        $value = static fn (string $key): string => \is_string($_GET[$key] ?? null)
            ? \sanitize_text_field(\wp_unslash($_GET[$key]))
            : '';
        $status = $value(self::STATUS_PARAMETER);
        $role = $value(self::ROLE_PARAMETER);

        $statuses = [MemberFilter::ACTIVE, MemberFilter::INACTIVE];
        if ($seesRequests) {
            $statuses[] = MemberFilter::DELETION_REQUESTED;
        }

        return new MemberFilter(
            $value(self::SEARCH_PARAMETER),
            $privileged && \in_array($status, $statuses, true) ? $status : '',
            $privileged && isset(Roles::displayNames()[$role]) ? $role : '',
            $privileged,
            $requested
        );
    }

    /**
     * Search for everyone who sees the list; status and role filters for those who see them.
     */
    private static function filterForm(
        string $listUrl,
        MemberFilter $filter,
        bool $privileged,
        bool $seesRequests,
    ): string {
        $base = \remove_query_arg([self::SEARCH_PARAMETER, self::STATUS_PARAMETER, self::ROLE_PARAMETER], $listUrl);
        // The page's own query, e.g. ?page_id=5 or ?page=orchestra-members, survives the GET form.
        $hidden = '';
        \parse_str((string) \wp_parse_url($base, PHP_URL_QUERY), $query);
        foreach ($query as $key => $value) {
            if (\is_string($value)) {
                $hidden .= Form::hidden((string) $key, $value);
            }
        }

        $html = '<form method="get" action="' . \esc_url($base) . '" class="orchestra-actions">' . $hidden
            . '<input type="search" name="' . self::SEARCH_PARAMETER . '" value="' . \esc_attr($filter->search) . '"'
            . ' aria-label="' . \esc_attr__('Search members', 'orchestra-members') . '" placeholder="'
            . \esc_attr($privileged
                ? \__('Name or email address', 'orchestra-members')
                : \__('Name', 'orchestra-members'))
            . '" style="width:auto;min-width:14rem">';
        if ($privileged) {
            $statuses = [
                '' => \__('All statuses', 'orchestra-members'),
                MemberFilter::ACTIVE => \__('Active', 'orchestra-members'),
                MemberFilter::INACTIVE => \__('Inactive', 'orchestra-members'),
            ];
            if ($seesRequests) {
                $statuses[MemberFilter::DELETION_REQUESTED] = \__('Deletion requested', 'orchestra-members');
            }
            $html .= self::select(
                self::STATUS_PARAMETER,
                \__('Status', 'orchestra-members'),
                $statuses,
                $filter->status
            );
            $html .= self::select(
                self::ROLE_PARAMETER,
                \__('Role', 'orchestra-members'),
                ['' => \__('All roles', 'orchestra-members')] + Roles::displayNames(),
                $filter->role
            );
        }
        // As high as the fields next to it.
        $html .= Form::submit(\__('Filter', 'orchestra-members'));
        if (!$filter->isEmpty()) {
            $html .= Form::link($base, \__('Show all', 'orchestra-members'), 'link');
        }

        return $html . '</form>';
    }

    /**
     * @param array<string, string> $options
     */
    private static function select(string $name, string $label, array $options, string $selected): string
    {
        $html = '<select name="' . \esc_attr($name) . '" aria-label="' . \esc_attr($label) . '" style="width:auto">';
        foreach ($options as $value => $optionLabel) {
            $html .= '<option value="' . \esc_attr((string) $value) . '"' . \selected((string) $value, $selected, false)
                . '>' . \esc_html($optionLabel) . '</option>';
        }

        return $html . '</select>';
    }

    /**
     * @param Closure(?int $memberId): string $url The list (null) or a member's profile
     */
    public function member(int $memberId, Closure $url): string
    {
        $member = $this->directory->member($memberId);
        $profile = $this->profiles->find($memberId);
        if ($member !== null && !$this->canView($memberId) && self::seesContact($member)) {
            return self::contact($member, $url(null));
        }
        if ($member === null || $profile === null || !$this->canView($memberId)) {
            return Html::empty(\__('You are not allowed to view this profile.', 'orchestra-members'));
        }

        $details = [
            [\__('Email', 'orchestra-members'), self::emailLink($member->email)],
            [\__('Role', 'orchestra-members'), \esc_html(self::roleNames($member))],
            [\__('Birth date', 'orchestra-members'), ProfileFieldControl::birthDateValue($profile->birthDate)],
        ];
        foreach ($this->fields->all() as $field) {
            $details[] = [$field->label, ProfileFieldControl::value($field, $profile->value($field->id))];
        }

        $html = '<p class="orchestra-back"><a href="' . \esc_url($url(null)) . '">&larr; '
            . \esc_html__('All members', 'orchestra-members') . '</a></p>'
            . '<div class="orchestra-card"><div class="orchestra-toolbar"><h2 class="orchestra-card__title">'
            . \esc_html($member->displayName) . '</h2>' . self::statusWithHint($member, $profile->active) . '</div>'
            . Html::details($details);

        if ($memberId === \get_current_user_id() && \current_user_can(Capabilities::PROFILE_EDIT, $memberId)) {
            $editUrl = Pages::url(ProfileShortcode::TAG) ?? \admin_url('profile.php');
            $html .= '<div class="orchestra-card__actions">'
                . Form::link($editUrl, \__('Edit your profile', 'orchestra-members')) . '</div>';
        } elseif (
            $profile->active
            && \current_user_can(Capabilities::EMAIL_MEMBER)
            && MemberEmailGroups::singleMemberAvailable()
        ) {
            $composeUrl = EmailPlugin::instance()->email()->composeUrl([MemberEmailGroups::memberGroupId($memberId)]);
            $html .= '<div class="orchestra-card__actions">'
                . Form::link($composeUrl, \__('Write an email', 'orchestra-members'), 'small') . '</div>';
        }
        $html .= '</div>';

        if (
            \current_user_can(Capabilities::STATUS_EDIT)
            && $this->status->refusal(\get_current_user_id(), $memberId) === null
        ) {
            $html .= $this->statusForm($memberId, $profile->active);
        }

        return $html . $this->deletionCard($memberId, $url(null));
    }

    /**
     * A member's contact details for those who may not read the profile (conductors).
     */
    private static function contact(Member $member, string $listUrl): string
    {
        return '<p class="orchestra-back"><a href="' . \esc_url($listUrl) . '">&larr; '
            . \esc_html__('All members', 'orchestra-members') . '</a></p>'
            . '<div class="orchestra-card"><h2 class="orchestra-card__title">' . \esc_html($member->displayName)
            . '</h2>' . Html::details([[\__('Email', 'orchestra-members'), self::emailLink($member->email)]])
            . '<p class="orchestra-muted">' . \esc_html__('Only the contact details are shown.', 'orchestra-members')
            . '</p></div>';
    }

    /**
     * A mailto link; long addresses can end with "…" (class), the title shows them in full.
     */
    private static function emailLink(string $email, string $class = ''): string
    {
        return '<a' . ($class === '' ? '' : ' class="' . \esc_attr($class) . '"') . ' href="mailto:'
            . \esc_attr($email) . '" title="' . \esc_attr($email) . '">' . \esc_html($email) . '</a>';
    }

    /**
     * Deleting the account, or requesting, withdrawing, confirming or rejecting its deletion.
     */
    private function deletionCard(int $memberId, string $listUrl): string
    {
        $actorId = \get_current_user_id();
        $mayDecide = \current_user_can(Capabilities::MEMBER_DELETE_ANY);
        $mayRequest = \current_user_can(Capabilities::MEMBER_DELETE_REQUEST);
        $request = $this->deletion->find($memberId);
        $deleteConfirm = \__(
            'Delete this account permanently? This cannot be undone. Their history in the orchestra no longer'
                . ' shows their name.',
            'orchestra-members'
        );

        if ($request !== null && ($mayDecide || $mayRequest)) {
            $content = '<p>' . \esc_html(self::requestSummary($request)) . '</p>';
            if ($request->reason !== '') {
                $content .= '<p><strong>' . \esc_html__('Reason:', 'orchestra-members') . '</strong> '
                    . \esc_html($request->reason) . '</p>';
            }
            $actions = '';
            if ($mayDecide) {
                $refusal = $this->deletion->confirmRefusal($actorId, $memberId);
                if ($refusal === null) {
                    $actions .= $this->deleteButton($memberId, $listUrl, $deleteConfirm);
                } else {
                    $content .= '<p class="orchestra-muted">' . \esc_html($refusal) . '</p>';
                }
                $actions .= self::cancelButton($memberId, \__('Reject request', 'orchestra-members'));
            } else {
                $actions .= self::cancelButton($memberId, \__('Withdraw request', 'orchestra-members'));
            }

            return self::card(\__('Deletion requested', 'orchestra-members'), $content, $actions);
        }

        if ($mayDecide) {
            if ($this->deletion->confirmRefusal($actorId, $memberId) !== null) {
                return '';
            }

            return self::card(
                \__('Delete account', 'orchestra-members'),
                '<p class="orchestra-muted">' . \esc_html__(
                    'Deleting is permanent. Their history in the orchestra (decisions, payments, parts) is kept as'
                        . ' "Former member"; everything else about them is deleted.',
                    'orchestra-members'
                ) . '</p>',
                $this->deleteButton($memberId, $listUrl, $deleteConfirm)
            );
        }

        if (
            \current_user_can(Capabilities::MEMBER_DELETE)
            && $this->deletion->directRefusal($actorId, $memberId) === null
        ) {
            return self::card(
                \__('Delete account', 'orchestra-members'),
                '<p class="orchestra-muted">' . \esc_html__(
                    'This member has no history in the orchestra yet, e.g. because they were added by mistake. Their'
                        . ' account can be deleted permanently.',
                    'orchestra-members'
                ) . '</p>',
                $this->deleteButton($memberId, $listUrl, \__(
                    'Delete this account permanently? This cannot be undone.',
                    'orchestra-members'
                ))
            );
        }

        if (!$mayRequest || $this->deletion->requestRefusal($actorId, $memberId) !== null) {
            return '';
        }

        $content = '<p class="orchestra-muted">' . \esc_html__(
            'Only an administrator can delete this account. Request the deletion, e.g. when a former member asks for'
                . ' it; their history is then kept as "Former member".',
            'orchestra-members'
        ) . '</p>';
        $blockers = $this->deletion->blockers($memberId);
        if ($blockers !== []) {
            $content .= '<ul>' . \implode('', \array_map(
                static fn (string $blocker): string => '<li>' . \esc_html($blocker) . '</li>',
                $blockers
            )) . '</ul>';
        }

        return '<div class="orchestra-card"><h3 class="orchestra-card__title">'
            . \esc_html__('Delete account', 'orchestra-members') . '</h3>' . $content
            . Form::open(
                DeletionController::ACTION,
                DeletionController::nonceAction(DeletionController::OP_REQUEST, $memberId),
                ['op' => DeletionController::OP_REQUEST, 'member' => $memberId],
                [
                    'class' => 'orchestra-form',
                    'data-orchestra-confirm' => \__(
                        'Request the deletion of this account from the administrators?',
                        'orchestra-members'
                    ),
                ]
            )
            . Html::field(
                'orchestra-members-deletion-reason',
                \__('Reason (optional)', 'orchestra-members'),
                '<input type="text" id="orchestra-members-deletion-reason" name="' . DeletionController::FIELD_REASON
                    . '" maxlength="' . DeletionRequest::REASON_MAX_LENGTH . '" autocomplete="off">',
                \__('The administrators see it with the request.', 'orchestra-members')
            )
            . '<div class="orchestra-actions">'
            . Form::submit(\__('Request deletion', 'orchestra-members'), 'danger') . '</div></form></div>';
    }

    private static function requestSummary(DeletionRequest $request): string
    {
        $requester = $request->requestedBy > 0 ? \get_userdata($request->requestedBy) : false;
        $timestamp = \strtotime($request->requestedAt . ' UTC');
        $format = \get_option('date_format');
        $date = $timestamp === false
            ? $request->requestedAt
            : (string) \wp_date(\is_string($format) && $format !== '' ? $format : 'Y-m-d', $timestamp);

        return $requester === false
            /* translators: %s: date */
            ? \sprintf(\__('The deletion of this account was requested on %s.', 'orchestra-members'), $date)
            : \sprintf(
                /* translators: 1: name of the organizer, 2: date */
                \__('%1$s requested the deletion of this account on %2$s.', 'orchestra-members'),
                $requester->display_name,
                $date
            );
    }

    private function deleteButton(int $memberId, string $listUrl, string $confirm): string
    {
        return Form::button(
            DeletionController::ACTION,
            DeletionController::nonceAction(DeletionController::OP_DELETE, $memberId),
            \__('Delete account', 'orchestra-members'),
            [
                'op' => DeletionController::OP_DELETE,
                'member' => $memberId,
                DeletionController::FIELD_LIST_URL => $listUrl,
            ],
            $confirm,
            'danger'
        );
    }

    private static function cancelButton(int $memberId, string $label): string
    {
        return Form::button(
            DeletionController::ACTION,
            DeletionController::nonceAction(DeletionController::OP_CANCEL, $memberId),
            $label,
            ['op' => DeletionController::OP_CANCEL, 'member' => $memberId]
        );
    }

    /**
     * @param string $content HTML, already escaped
     * @param string $actions HTML, already escaped
     */
    private static function card(string $title, string $content, string $actions): string
    {
        return '<div class="orchestra-card"><h3 class="orchestra-card__title">' . \esc_html($title) . '</h3>'
            . $content . '<div class="orchestra-actions">' . $actions . '</div></div>';
    }

    public static function deletionRequestedBadge(): string
    {
        return Html::badge(\__('Deletion requested', 'orchestra-members'), 'danger');
    }

    private function statusForm(int $memberId, bool $active): string
    {
        $confirm = $active
            ? \__(
                'Set this member inactive? They can no longer log in, and their sensitive profile data is deleted.',
                'orchestra-members'
            )
            : \__('Reactivate this member? They can log in again.', 'orchestra-members');
        $explanation = $active
            ? \__(
                'Inactive members cannot log in and receive no emails. Their history is kept.',
                'orchestra-members'
            )
            : \__('Reactivated members can log in again and respond to open projects.', 'orchestra-members');

        return '<div class="orchestra-card"><h3 class="orchestra-card__title">'
            . \esc_html__('Status', 'orchestra-members') . '</h3>'
            . '<p class="orchestra-muted">' . \esc_html($explanation) . '</p>'
            . Form::button(
                StatusController::ACTION,
                StatusController::nonceAction($memberId),
                $active ? \__('Set inactive', 'orchestra-members') : \__('Reactivate', 'orchestra-members'),
                ['member' => $memberId, 'status' => $active ? 'inactive' : 'active'],
                $confirm,
                $active ? 'danger' : 'primary'
            ) . '</div>';
    }

    /**
     * The status badge of a member's page, with the hint for those who may change the status.
     */
    private function statusWithHint(Member $member, bool $active): string
    {
        $hint = $this->hints->for([$member], \get_current_user_id(), \current_user_can(Capabilities::STATUS_EDIT));

        return isset($hint[$member->id])
            ? '<span>' . self::statusBadge($active) . ' ' . self::statusHint($hint[$member->id]) . '</span>'
            : self::statusBadge($active);
    }

    /**
     * A "?" whose text explains the hint (orchestra-core 0.23).
     */
    private static function statusHint(string $hint): string
    {
        return Html::hint($hint, \__('Status hint', 'orchestra-members'));
    }

    public static function statusBadge(bool $active): string
    {
        return Html::badge(StatusLabel::of($active), $active ? 'success' : 'warning');
    }

    private static function roleNames(Member $member): string
    {
        $names = Roles::displayNames();

        return \implode(', ', \array_map(static fn (string $role): string => $names[$role] ?? $role, $member->roles));
    }
}
