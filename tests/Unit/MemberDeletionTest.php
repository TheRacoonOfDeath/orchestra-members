<?php

declare(strict_types=1);

namespace Orchestra\Members\Tests\Unit;

use Orchestra\Core\Authorization\Roles;
use Orchestra\Members\Deletion\DeletionRequest;
use Orchestra\Members\Deletion\DeletionRequestRepository;
use Orchestra\Members\Deletion\MemberDeletion;
use Orchestra\Members\Tests\Fakes\WordPress;
use PHPUnit\Framework\TestCase;

final class MemberDeletionTest extends TestCase
{
    private const ORGANIZER = 1;

    private DeletionRequestRepository $requests;
    private MemberDeletion $deletion;

    protected function setUp(): void
    {
        WordPress::reset();
        WordPress::addUser(self::ORGANIZER, [Roles::ORGANIZER], 'Olga');
        $this->requests = new DeletionRequestRepository();
        $this->deletion = new MemberDeletion($this->requests);
    }

    public function testOrganizersDeleteMembersWithoutHistoryDirectly(): void
    {
        WordPress::addUser(5, [Roles::MEMBER]);

        $this->assertNull($this->deletion->directRefusal(self::ORGANIZER, 5));
    }

    public function testHistoryBlocksDirectDeletion(): void
    {
        WordPress::addUser(5, [Roles::MEMBER]);
        WordPress::$filters[MemberDeletion::BLOCKERS_FILTER][] = static fn (array $blockers, int $userId): array =>
            $userId === 5 ? [...$blockers, 'Has responded to the project "Spring".', 42] : $blockers;

        $this->assertSame(['Has responded to the project "Spring".'], $this->deletion->blockers(5));
        $this->assertNotNull($this->deletion->directRefusal(self::ORGANIZER, 5));
    }

    public function testOnlyPlainMembersAreDeletedDirectly(): void
    {
        WordPress::addUser(5, [Roles::LIBRARIAN]);
        WordPress::addUser(6, [Roles::CONDUCTOR]);
        // An editor of the website who plays: deleting would delete their posts.
        WordPress::addUser(7, ['editor', Roles::MEMBER]);
        WordPress::addUser(8, ['administrator', Roles::MEMBER]);

        foreach ([5, 6, 7, 8, 99] as $userId) {
            $this->assertNotNull($this->deletion->directRefusal(self::ORGANIZER, $userId), "user $userId");
        }
    }

    public function testNobodyDeletesTheirOwnAccount(): void
    {
        WordPress::addUser(5, [Roles::MEMBER]);

        $this->assertNotNull($this->deletion->directRefusal(5, 5));
        $this->assertNotNull($this->deletion->requestRefusal(self::ORGANIZER, self::ORGANIZER));
        $this->assertNotNull($this->deletion->confirmRefusal(self::ORGANIZER, self::ORGANIZER));
    }

    public function testDeletionCanBeRequestedForEveryOrchestraAccountButAdministrators(): void
    {
        WordPress::addUser(5, [Roles::MEMBER]);
        WordPress::addUser(6, [Roles::CONDUCTOR]);
        WordPress::addUser(7, [Roles::ORGANIZER]);
        WordPress::addUser(8, ['administrator', Roles::MEMBER]);
        WordPress::addUser(9, ['subscriber']);

        $this->assertNull($this->deletion->requestRefusal(self::ORGANIZER, 5));
        $this->assertNull($this->deletion->requestRefusal(self::ORGANIZER, 6));
        $this->assertNull($this->deletion->requestRefusal(self::ORGANIZER, 7));
        $this->assertNotNull($this->deletion->requestRefusal(self::ORGANIZER, 8));
        $this->assertNotNull($this->deletion->requestRefusal(self::ORGANIZER, 9));
    }

    public function testRequestIsStoredOnceAndAnnounced(): void
    {
        WordPress::addUser(5, [Roles::MEMBER]);

        $this->deletion->request(5, self::ORGANIZER, "  Left in 2026 and asked\nfor \"erasure\" <b>now</b> ");

        $request = $this->deletion->find(5);
        $this->assertNotNull($request);
        $this->assertSame(self::ORGANIZER, $request->requestedBy);
        $this->assertSame('Left in 2026 and asked for "erasure" now', $request->reason);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $request->requestedAt);
        $this->assertSame([[MemberDeletion::ACTION_REQUESTED, [5, self::ORGANIZER]]], WordPress::$actions);
        $this->assertSame([5], $this->deletion->pendingUserIds());
        $this->assertNotNull($this->deletion->requestRefusal(self::ORGANIZER, 5));

        $this->deletion->cancel(5);
        $this->assertNull($this->deletion->find(5));
        $this->assertSame([], $this->deletion->pendingUserIds());
    }

    public function testReasonIsShortened(): void
    {
        $this->assertSame(
            DeletionRequest::REASON_MAX_LENGTH,
            \mb_strlen(DeletionRequest::cleanReason(\str_repeat('ä', 600)))
        );
    }

    public function testAdministratorsDeleteOnlyAccountsWithOrchestraRolesOnly(): void
    {
        WordPress::addUser(5, [Roles::MEMBER]);
        WordPress::addUser(6, [Roles::CONDUCTOR]);
        WordPress::addUser(7, ['editor', Roles::MEMBER]);
        WordPress::addUser(8, ['administrator', Roles::MEMBER]);

        $this->assertNull($this->deletion->confirmRefusal(self::ORGANIZER, 5));
        $this->assertNull($this->deletion->confirmRefusal(self::ORGANIZER, 6));
        $this->assertNotNull($this->deletion->confirmRefusal(self::ORGANIZER, 7));
        $this->assertNotNull($this->deletion->confirmRefusal(self::ORGANIZER, 8));
    }

    public function testRequestsOfADeletedOrganizerAreKeptWithoutThem(): void
    {
        WordPress::addUser(5, [Roles::MEMBER]);
        WordPress::addUser(6, [Roles::MEMBER]);
        $this->deletion->request(5, self::ORGANIZER, 'Left');
        $this->deletion->request(6, 2, '');

        $this->requests->forgetRequester(self::ORGANIZER);

        $this->assertSame(0, $this->deletion->find(5)?->requestedBy);
        $this->assertSame('Left', $this->deletion->find(5)?->reason);
        $this->assertSame(2, $this->deletion->find(6)?->requestedBy);
    }
}
