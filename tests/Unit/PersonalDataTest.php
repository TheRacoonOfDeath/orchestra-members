<?php

declare(strict_types=1);

namespace Orchestra\Members\Tests\Unit;

use Orchestra\Core\Authorization\Roles;
use Orchestra\Members\Deletion\DeletionRequest;
use Orchestra\Members\Deletion\DeletionRequestRepository;
use Orchestra\Members\Privacy\PersonalData;
use Orchestra\Members\Profile\ProfileFields;
use Orchestra\Members\Profile\ProfileRepository;
use Orchestra\Members\Tests\Fakes\WordPress;
use PHPUnit\Framework\TestCase;

final class PersonalDataTest extends TestCase
{
    private ProfileRepository $profiles;
    private PersonalData $privacy;
    private DeletionRequestRepository $requests;

    protected function setUp(): void
    {
        WordPress::reset();
        $fields = new ProfileFields();
        $fields->save(ProfileFields::earlierDefaults());
        $this->profiles = new ProfileRepository($fields);
        $this->requests = new DeletionRequestRepository();
        $this->privacy = new PersonalData($this->profiles, $fields, $this->requests);
        WordPress::addUser(5, [Roles::MEMBER]);
        $this->profiles->saveSensitiveData(
            5,
            ['financial_support' => '1', 'dietary_restrictions' => 'Vegan'],
            '1990-05-08'
        );
    }

    public function testExportsTheProfile(): void
    {
        $export = $this->privacy->export('user5@example.com');

        $this->assertTrue($export['done']);
        $this->assertCount(1, $export['data']);
        $this->assertSame([
            ['name' => 'Status', 'value' => 'Active'],
            ['name' => 'Automatic emails', 'value' => 'Yes'],
            ['name' => 'Birth date', 'value' => '1990-05-08'],
            ['name' => 'Financial support', 'value' => 'Yes'],
            ['name' => 'Dietary restrictions', 'value' => 'Vegan'],
        ], $export['data'][0]['data']);
        $this->assertSame([], $this->privacy->export('unknown@example.com')['data']);
    }

    public function testErasesTheSensitiveData(): void
    {
        $result = $this->privacy->erase('user5@example.com');

        $this->assertTrue($result['items_removed']);
        $this->assertFalse($result['items_retained']);
        $profile = $this->profiles->find(5);
        $this->assertNotNull($profile);
        $this->assertSame(['financial_support' => '', 'dietary_restrictions' => ''], $profile->values);
        $this->assertSame('', $profile->birthDate);
    }

    public function testKeepsTheInactiveStatus(): void
    {
        $this->profiles->setActive(5, false);

        $result = $this->privacy->erase('user5@example.com');

        $this->assertTrue($result['items_retained']);
        $this->assertCount(1, $result['messages']);
        $this->assertFalse($this->profiles->isActive(5));
    }

    public function testKeepsTheChoiceAgainstAutomaticEmails(): void
    {
        $this->profiles->setReceivesAutomaticEmails(5, false);

        $result = $this->privacy->erase('user5@example.com');

        $this->assertTrue($result['items_retained']);
        $this->assertCount(1, $result['messages']);
        $this->assertFalse($this->profiles->receivesAutomaticEmails(5));
    }

    public function testExportsAndKeepsAnOpenDeletionRequest(): void
    {
        $this->requests->save(5, new DeletionRequest(1, '2026-12-04 10:00:00', 'Asked for erasure'));

        $data = $this->privacy->export('user5@example.com')['data'][0]['data'];
        $this->assertContains(['name' => 'Deletion requested', 'value' => '2026-12-04 10:00:00 UTC'], $data);
        $this->assertContains(['name' => 'Reason for the deletion', 'value' => 'Asked for erasure'], $data);

        $result = $this->privacy->erase('user5@example.com');
        $this->assertTrue($result['items_retained']);
        $this->assertCount(1, $result['messages']);
        $this->assertNotNull($this->requests->find(5));
    }
}
