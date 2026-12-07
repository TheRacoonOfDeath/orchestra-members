<?php

declare(strict_types=1);

namespace Orchestra\Members\Status;

use Orchestra\Members\Member;

/**
 * Hints next to the status of active members for those who may change it, e.g. that a member has
 * not taken part in a project for a long time (orchestra-projects). Other plugins give them through
 * the filter {@see self::FILTER}; nothing is stored.
 */
final class StatusHints
{
    /**
     * Filter: `array<int, string> $hints, list<int> $userIds` => user ID => hint (plain text).
     */
    public const FILTER = 'orchestra_members_status_hints';

    public function __construct(private readonly StatusService $status)
    {
    }

    /**
     * The hints for the active members whose status the viewer may change.
     *
     * @param list<Member> $members
     * @param bool $mayEditStatus Whether the viewer has {@see \Orchestra\Members\Capabilities::STATUS_EDIT}
     * @return array<int, string> user ID => hint
     */
    public function for(array $members, int $viewerId, bool $mayEditStatus): array
    {
        if (!$mayEditStatus) {
            return [];
        }

        $userIds = [];
        foreach ($members as $member) {
            if ($member->active && $this->status->refusal($viewerId, $member->id) === null) {
                $userIds[] = $member->id;
            }
        }
        if ($userIds === []) {
            return [];
        }

        $filtered = \apply_filters(self::FILTER, [], $userIds);
        $hints = [];
        foreach (\is_array($filtered) ? $filtered : [] as $userId => $hint) {
            if (\is_int($userId) && \in_array($userId, $userIds, true) && \is_string($hint) && \trim($hint) !== '') {
                $hints[$userId] = \trim($hint);
            }
        }

        return $hints;
    }
}
