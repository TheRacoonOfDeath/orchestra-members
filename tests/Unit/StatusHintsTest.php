<?php

declare(strict_types=1);

namespace Orchestra\Members\Tests\Unit;

use Orchestra\Core\Authorization\Roles;
use Orchestra\Members\Member;
use Orchestra\Members\Profile\ProfileFields;
use Orchestra\Members\Profile\ProfileRepository;
use Orchestra\Members\Status\StatusHints;
use Orchestra\Members\Status\StatusService;
use Orchestra\Members\Tests\Fakes\WordPress;
use PHPUnit\Framework\TestCase;

final class StatusHintsTest extends TestCase
{
    private const ORGANIZER = 1;

    private StatusHints $hints;

    /** @var list<list<int>> The user IDs the filter was asked for */
    private array $asked = [];

    protected function setUp(): void
    {
        WordPress::reset();
        $this->hints = new StatusHints(new StatusService(new ProfileRepository(new ProfileFields())));
        $this->asked = [];
        WordPress::$filters[StatusHints::FILTER][] = function (array $hints, array $userIds): array {
            $this->asked[] = $userIds;
            foreach ($userIds as $userId) {
                $hints[$userId] = "Hint for {$userId}";
            }

            return $hints;
        };
        WordPress::addUser(self::ORGANIZER, [Roles::ORGANIZER]);
    }

    public function testAsksOnceForTheActiveMembersWhoseStatusTheViewerMayChange(): void
    {
        WordPress::addUser(5, [Roles::MEMBER]);
        WordPress::addUser(6, [Roles::MEMBER]);
        WordPress::addUser(7, [Roles::ADMINISTRATOR, Roles::MEMBER]);

        $hints = $this->hints->for(
            [self::member(5), self::member(6, false), self::member(7), self::member(self::ORGANIZER)],
            self::ORGANIZER,
            true
        );

        $this->assertSame([[5]], $this->asked);
        $this->assertSame([5 => 'Hint for 5'], $hints);
    }

    public function testNoHintsWithoutTheCapability(): void
    {
        WordPress::addUser(5, [Roles::MEMBER]);

        $this->assertSame([], $this->hints->for([self::member(5)], self::ORGANIZER, false));
        $this->assertSame([], $this->asked);
    }

    public function testDoesNotAskWithoutCandidates(): void
    {
        $this->assertSame([], $this->hints->for([self::member(self::ORGANIZER)], self::ORGANIZER, true));
        $this->assertSame([], $this->asked);
    }

    public function testKeepsOnlyTextHintsForTheMembersAskedFor(): void
    {
        WordPress::addUser(5, [Roles::MEMBER]);
        WordPress::addUser(6, [Roles::MEMBER]);
        WordPress::$filters[StatusHints::FILTER][] = static fn (): array => [
            5 => '  Long ago  ',
            6 => '',
            9 => 'Other',
            'x' => 'y',
        ];

        $this->assertSame(
            [5 => 'Long ago'],
            $this->hints->for([self::member(5), self::member(6)], self::ORGANIZER, true)
        );
    }

    private static function member(int $id, bool $active = true): Member
    {
        return new Member($id, "Member {$id}", "user{$id}@example.com", [Roles::MEMBER], $active);
    }
}
