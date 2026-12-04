<?php

declare(strict_types=1);

namespace Orchestra\Members;

/**
 * Narrows the member list: a search in names (and email addresses, for those who see them), and
 * filters by status and role.
 */
final class MemberFilter
{
    public const ACTIVE = 'active';
    public const INACTIVE = 'inactive';
    public const DELETION_REQUESTED = 'deletion_requested';

    /**
     * @param string $status '', {@see ACTIVE}, {@see INACTIVE} or {@see DELETION_REQUESTED}
     * @param string $role '' or an orchestra role
     * @param list<int> $deletionRequested IDs of the members whose deletion was requested
     */
    public function __construct(
        public readonly string $search = '',
        public readonly string $status = '',
        public readonly string $role = '',
        private readonly bool $searchEmail = false,
        private readonly array $deletionRequested = [],
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->search === '' && $this->status === '' && $this->role === '';
    }

    /**
     * @param list<Member> $members
     * @return list<Member>
     */
    public function apply(array $members): array
    {
        $search = \mb_strtolower(\trim($this->search));
        $requested = \array_flip($this->deletionRequested);

        return \array_values(\array_filter($members, function (Member $member) use ($search, $requested): bool {
            $haystack = $member->displayName . ' ' . $member->firstName . ' ' . $member->lastName
                . ($this->searchEmail ? ' ' . $member->email : '');

            return ($search === '' || \str_contains(\mb_strtolower($haystack), $search))
                && match ($this->status) {
                    '' => true,
                    self::DELETION_REQUESTED => isset($requested[$member->id]),
                    default => $member->active === ($this->status === self::ACTIVE),
                }
                && ($this->role === '' || \in_array($this->role, $member->roles, true));
        }));
    }
}
